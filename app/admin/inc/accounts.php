<?php
/*
Copyright (C) 2020 Velocité Montpellier

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 3 of the License, or
any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program; if not, write to the Free Software
Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA  02111-1307  USA
*/

if (!isset($page_name) || !isset($_SESSION['role']) || !in_array($_SESSION['role'], $menu[$page_name]['access'])) {
    exit('Not allowed');
}

require_once(__DIR__ . '/../../includes/password_links.php');
require_once(__DIR__ . '/../../includes/totp.php');

define('ACCOUNT_PASSWORD_MIN_LENGTH', VIGILO_PASSWORD_MIN_LENGTH);
define('ACCOUNT_ROLE_CITY_MAX_LENGTH', 255);

$account_roles = array('guest', 'admin', 'citystaff', 'moderator');

/*
 * Reads obs_roles.role_city: a JSON array of city names, or the legacy
 * comma separated format. Returns a clean list (trimmed, no empty value, no duplicate).
 */
if (!function_exists('account_parse_role_cities')) {
    function account_parse_role_cities($raw)
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return array();
        }
        $items   = null;
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $items = $decoded;
        } elseif (is_string($decoded)) {
            $items = explode(',', $decoded);
        } else {
            $items = explode(',', $raw);
        }
        return account_clean_city_list($items);
    }
}

if (!function_exists('account_clean_city_list')) {
    function account_clean_city_list($items)
    {
        $clean = array();
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $item = trim((string) $item);
            if ($item !== '' && !in_array($item, $clean, true)) {
                $clean[] = $item;
            }
        }
        return $clean;
    }
}

if (!function_exists('account_new_key')) {
    function account_new_key()
    {
        return strtoupper(bin2hex(random_bytes(20)));
    }
}

/* Message with a link to set the password: shown once (the token is not stored) */
if (!function_exists('account_link_message')) {
    function account_link_message($db, $role_id, $login)
    {
        $token = password_link_create($db, $role_id, $login);
        if ($token === null) {
            return array('danger', 'Impossible de créer le lien du compte <strong>#' . intval($role_id) . '</strong>.');
        }
        audit_log('account_password_link', 'role:' . intval($role_id), array('hours' => VIGILO_PASSWORD_LINK_HOURS));
        $url = password_link_url($token);
        return array('success', 'Lien pour choisir le mot de passe du compte <strong>#' . intval($role_id) . '</strong>, à transmettre à la personne
            (valable ' . VIGILO_PASSWORD_LINK_HOURS . ' heures, une seule fois ; il ne sera plus affiché) :
            <div class="input-group input-group-sm mt-2"><input class="form-control font-monospace" type="text" readonly value="' . h($url) . '" id="password-link-' . intval($role_id) . '" aria-label="Lien">
            <button class="btn btn-outline-secondary" type="button" data-copy="#password-link-' . intval($role_id) . '"><i class="bi bi-clipboard"></i> Copier</button></div>');
    }
}

/* Message with a new key: shown once (only its hash is stored) */
if (!function_exists('account_key_message')) {
    function account_key_message($role_id, $key)
    {
        return array('success', 'Clé API du compte <strong>#' . intval($role_id) . '</strong>, à transmettre à la personne (elle ne sera plus affichée) :
            <div class="input-group input-group-sm mt-2"><input class="form-control font-monospace" type="text" readonly value="' . h($key) . '" id="account-key-' . intval($role_id) . '" aria-label="Clé API">
            <button class="btn btn-outline-secondary" type="button" data-copy="#account-key-' . intval($role_id) . '"><i class="bi bi-clipboard"></i> Copier</button></div>');
    }
}

$messages      = array();
$reopen        = null;
$current_login = isset($_SESSION['login']) ? (string) $_SESSION['login'] : '';

/* Existing cities, used to validate the citystaff selection */
$city_names  = array();
$city_query  = mysqli_query($db, "SELECT city_name FROM obs_cities ORDER BY city_name");
if ($city_query) {
    while ($city_row = mysqli_fetch_array($city_query)) {
        $city_names[] = trim((string) $city_row['city_name']);
    }
}

/* Action link: delete */
if (isset($_GET['action']) && !isset($_POST['role_id'])) {
    if ($_GET['action'] == 'delete' && isset($_GET['roleid']) && is_numeric($_GET['roleid'])) {
        $roleid      = intval($_GET['roleid']);
        $query_check = mysqli_query($db, "SELECT role_id, role_login, role_name FROM obs_roles WHERE role_id = " . $roleid . " LIMIT 1");
        $check       = $query_check ? mysqli_fetch_array($query_check) : null;
        if (!$check) {
            $messages[] = array('warning', 'Compte <strong>#' . $roleid . '</strong> introuvable.');
        } elseif ($current_login !== '' && (string) $check['role_login'] === $current_login) {
            $messages[] = array('danger', 'Vous ne pouvez pas supprimer votre propre compte.');
        } elseif (mysqli_query($db, "DELETE FROM obs_roles WHERE role_id = " . $roleid)) {
            audit_log('account_delete', 'role:' . $roleid, array('role_login' => $check['role_login'], 'role_name' => $check['role_name']));
            $messages[] = array('success', 'Compte <strong>#' . $roleid . '</strong> supprimé.');
        } else {
            $messages[] = array('danger', 'Impossible de supprimer le compte <strong>#' . $roleid . '</strong>.');
        }
    }
}

/* POST: new link to set the password (accounts with a login that sign in to the panel) */
if (isset($_POST['role_id']) && isset($_POST['password_link'])) {
    $roleid      = intval($_POST['role_id']);
    $query_check = mysqli_query($db, "SELECT role_id, role_login, role_name FROM obs_roles WHERE role_id = " . $roleid . " LIMIT 1");
    $check       = $query_check ? mysqli_fetch_array($query_check) : null;
    if (!$check) {
        $messages[] = array('warning', 'Compte <strong>#' . $roleid . '</strong> introuvable.');
    } elseif ((string) $check['role_login'] === '' || !in_array($check['role_name'], array('admin', 'citystaff'), true)) {
        $messages[] = array('warning', 'Le lien ne sert qu\'aux comptes admin et citystaff qui ont un login.');
    } else {
        $messages[] = account_link_message($db, $roleid, $current_login);
    }
} elseif (isset($_POST['role_id']) && isset($_POST['key_regenerate'])) {
    $roleid      = intval($_POST['role_id']);
    $query_check = mysqli_query($db, "SELECT role_id FROM obs_roles WHERE role_id = " . $roleid . " LIMIT 1");
    if ($query_check && mysqli_fetch_array($query_check)) {
        $new_key = account_new_key();
        // An expired date would make the new key useless
        if (mysqli_query($db, "UPDATE obs_roles SET role_key = '" . role_key_hash($new_key) . "', role_key_hint = '" . role_key_hint($new_key) . "',
                               role_key_expires = IF(role_key_expires < " . time() . ", 0, role_key_expires) WHERE role_id = " . $roleid)) {
            audit_log('account_key_regenerate', 'role:' . $roleid);
            $messages[] = account_key_message($roleid, $new_key);
        } else {
            $messages[] = array('danger', 'Impossible de régénérer la clé du compte <strong>#' . $roleid . '</strong>.');
        }
    } else {
        $messages[] = array('warning', 'Compte <strong>#' . $roleid . '</strong> introuvable.');
    }
} elseif (isset($_POST['role_id']) && isset($_POST['totp_reset'])) {
    $roleid = intval($_POST['role_id']);
    if (totp_disable($db, $roleid) && mysqli_affected_rows($db) > 0) {
        audit_log('totp_reset', 'role:' . $roleid);
        $messages[] = array('success', 'Double authentification désactivée pour le compte <strong>#' . $roleid . '</strong>.');
    } else {
        $messages[] = array('warning', 'Double authentification déjà désactivée pour le compte <strong>#' . $roleid . '</strong>.');
    }
} elseif (isset($_POST['role_id'])) {
    /* POST: create (role_id 0) or edit an account. Only the columns below can be changed. */
    $roleid      = intval($_POST['role_id']);
    $creating    = ($roleid === 0);
    if ($creating) {
        $old = array('role_name' => '', 'role_owner' => '', 'role_login' => '', 'role_password' => '', 'role_city' => '');
    } else {
        $query_check = mysqli_query($db, "SELECT * FROM obs_roles WHERE role_id = " . $roleid . " LIMIT 1");
        $old         = $query_check ? mysqli_fetch_array($query_check) : null;
    }
    $errors      = array();
    $set         = array();
    $changes     = array();

    if (!$old) {
        $errors[] = 'Compte <strong>#' . $roleid . '</strong> introuvable.';
    } else {
        $is_self = $current_login !== '' && (string) $old['role_login'] === $current_login;

        // Role
        if (isset($_POST['role_name']) && is_string($_POST['role_name'])) {
            $role_name = $_POST['role_name'];
            if (!in_array($role_name, $account_roles, true)) {
                $errors[] = 'Rôle inconnu.';
            } elseif ($is_self && $role_name !== 'admin') {
                $errors[] = 'Vous ne pouvez pas retirer le rôle admin de votre propre compte.';
            } elseif ($role_name !== (string) $old['role_name']) {
                $set['role_name']     = $role_name;
                $changes['role_name'] = $role_name;
            }
        }

        // Owner (user name)
        if (isset($_POST['role_owner']) && is_string($_POST['role_owner'])) {
            $role_owner = trim($_POST['role_owner']);
            if (strlen($role_owner) > 255) {
                $errors[] = 'Le nom d\'utilisateur est trop long (255 caractères maximum).';
            } elseif ($role_owner !== (string) $old['role_owner']) {
                $set['role_owner']     = $role_owner;
                $changes['role_owner'] = $role_owner;
            }
        }

        // Login, password and password link are only meaningful for admin / citystaff accounts
        // (who sign in). A moderator / guest uses its API key only, so these fields are ignored
        // for them (no login/password stored, no blocking "password required" / "link" error).
        $final_role_name = isset($set['role_name']) ? $set['role_name'] : (string) $old['role_name'];
        $uses_login      = in_array($final_role_name, array('admin', 'citystaff'), true);

        // Login
        if ($uses_login && isset($_POST['role_login']) && is_string($_POST['role_login'])) {
            $role_login = trim($_POST['role_login']);
            if (strlen($role_login) > 60) {
                $errors[] = 'Le login est trop long (60 caractères maximum).';
            } elseif ($role_login !== (string) $old['role_login']) {
                if ($role_login !== '') {
                    $query_dup = mysqli_query($db, "SELECT role_id FROM obs_roles WHERE role_login = '" . mysqli_real_escape_string($db, $role_login) . "' AND role_id <> " . $roleid . " LIMIT 1");
                    if ($query_dup && mysqli_fetch_array($query_dup)) {
                        $errors[] = 'Le login <strong>' . h($role_login) . '</strong> est déjà utilisé par un autre compte.';
                    }
                }
                $set['role_login']     = $role_login;
                $changes['role_login'] = $role_login;
            }
        }

        // Password: empty field keeps the current password
        if ($uses_login && isset($_POST['role_password']) && is_string($_POST['role_password']) && $_POST['role_password'] !== '') {
            $password = $_POST['role_password'];
            $length   = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : strlen($password);
            if ($length < ACCOUNT_PASSWORD_MIN_LENGTH) {
                $errors[] = 'Le mot de passe doit contenir au moins ' . ACCOUNT_PASSWORD_MIN_LENGTH . ' caractères.';
            } else {
                $set['role_password']     = password_hash($password, PASSWORD_DEFAULT);
                $changes['role_password'] = '(modifié)';
            }
        }

        if ($creating && !isset($set['role_name'])) {
            $errors[] = 'Le rôle est obligatoire.';
        }
        // A login without password could not sign in, unless a link lets the person choose it.
        // Only for admin / citystaff: ignored (never blocking) for a moderator / guest.
        $final_login = isset($set['role_login']) ? $set['role_login'] : (string) $old['role_login'];
        $want_link   = $uses_login && !empty($_POST['password_link_new']);
        if ($uses_login) {
            if (!empty($_POST['password_link_new']) && $final_login === '') {
                $errors[] = 'Le lien pour choisir le mot de passe ne sert qu\'aux comptes admin et citystaff qui ont un login.';
            }
            if (!$want_link && $final_login !== '' && ($creating || isset($set['role_login'])) && !isset($set['role_password']) && (string) $old['role_password'] === '') {
                $errors[] = 'Un mot de passe est obligatoire pour un compte avec login (ou cocher « Envoyer un lien pour choisir le mot de passe »).';
            }
        }

        // Cities of a citystaff (#237, #270): clean JSON array of city names
        $final_role = isset($set['role_name']) ? $set['role_name'] : (string) $old['role_name'];
        if (isset($_POST['role_city_present']) && $final_role === 'citystaff') {
            $posted_cities = (isset($_POST['role_city']) && is_array($_POST['role_city'])) ? $_POST['role_city'] : array();
            $allowed       = array_merge($city_names, account_parse_role_cities($old['role_city']));
            $selected      = array();
            foreach (account_clean_city_list($posted_cities) as $city) {
                if (in_array($city, $allowed, true)) {
                    $selected[] = $city;
                }
            }
            $role_city = json_encode(array_values($selected));
            if ($role_city === false) {
                $errors[] = 'Liste de villes invalide.';
            } elseif (strlen($role_city) > ACCOUNT_ROLE_CITY_MAX_LENGTH) {
                $errors[] = 'Trop de villes sélectionnées : la liste enregistrée dépasse ' . ACCOUNT_ROLE_CITY_MAX_LENGTH . ' caractères. Merci de réduire la sélection.';
            } elseif ($selected !== account_parse_role_cities($old['role_city']) || $role_city !== (string) $old['role_city']) {
                $set['role_city']     = $role_city;
                $changes['role_city'] = $selected;
            }
        }
    }

    // Key provided by the person (generated by the web app, "Devenir modérateur"), else generated
    // (creation) or unchanged
    $provided_key = (isset($_POST['role_key']) && is_string($_POST['role_key'])) ? trim($_POST['role_key']) : '';
    if ($old && $provided_key !== '') {
        if (!preg_match('/^[A-Za-z0-9]{20,64}$/', $provided_key)) {
            $errors[] = 'La clé fournie doit contenir de 20 à 64 lettres ou chiffres.';
        } else {
            $query_key = mysqli_query($db, "SELECT role_id, role_login, role_name FROM obs_roles WHERE " . role_key_sql($db, $provided_key) . " AND role_id <> " . $roleid . " LIMIT 1");
            if (!$query_key) {
                $errors[] = 'Impossible de vérifier la clé fournie, merci de réessayer.';
            } elseif ($dup_key = mysqli_fetch_array($query_key)) {
                // Name the conflicting account so the admin can see which one already holds the key
                $dup_who   = (string) $dup_key['role_login'] !== '' ? 'login <strong>' . h($dup_key['role_login']) . '</strong>' : 'rôle ' . h($dup_key['role_name']);
                $errors[]  = 'Cette clé est déjà utilisée par le compte <strong>#' . intval($dup_key['role_id']) . '</strong> (' . $dup_who . ').';
            } elseif ($creating || !role_key_matches($provided_key, $old['role_key'])) {
                $set['role_key']      = role_key_hash($provided_key);
                $set['role_key_hint'] = role_key_hint($provided_key);
                $changes['role_key'] = '(clé fournie)';
            }
        }
    }

    // Optional last day of the key (empty: no expiry)
    if ($old && isset($_POST['role_key_expires']) && is_string($_POST['role_key_expires'])) {
        $expires_text = trim($_POST['role_key_expires']);
        $expires_day  = DateTime::createFromFormat('!Y-m-d', $expires_text);
        if ($expires_text !== '' && (!$expires_day || $expires_day->format('Y-m-d') !== $expires_text)) {
            $errors[] = 'Date de fin de la clé invalide.';
        } else {
            $expires = $expires_text === '' ? 0 : $expires_day->setTime(23, 59, 59)->getTimestamp();
            if ($expires !== intval(isset($old['role_key_expires']) ? $old['role_key_expires'] : 0)) {
                $set['role_key_expires']     = (string) $expires;
                $changes['role_key_expires'] = $expires_text === '' ? '(aucune)' : $expires_text;
            }
        }
    }

    if (!empty($errors)) {
        foreach ($errors as $error) {
            $messages[] = array('danger', $error);
        }
        $messages[] = array('warning', $creating ? 'Le compte n\'a pas été ajouté.' : 'Le compte <strong>#' . $roleid . '</strong> n\'a pas été modifié.');
        // Reopens the window with what was typed (never the password)
        $reopen = array('role_id' => $roleid, 'role_password' => '', 'role_city' => array());
        foreach (array('role_name', 'role_owner', 'role_login', 'role_key', 'role_key_expires') as $field) {
            $reopen[$field] = isset($_POST[$field]) && is_string($_POST[$field]) ? $_POST[$field] : '';
        }
        $reopen['password_link_new'] = !empty($_POST['password_link_new']);
        if (isset($_POST['role_city']) && is_array($_POST['role_city'])) {
            $reopen['role_city'] = account_clean_city_list($_POST['role_city']);
        }
        if (!$creating) {
            $reopen['is_self'] = $is_self;
            if ($is_self) {
                $reopen['role_name'] = (string) $old['role_name'];
            }
        }
    } elseif ($creating) {
        if (!isset($set['role_key'])) {
            $new_key              = account_new_key();
            $set['role_key']      = role_key_hash($new_key);
            $set['role_key_hint'] = role_key_hint($new_key);
        }
        $columns = array();
        $inserts = array();
        foreach (array_merge($old, $set) as $column => $value) {
            // $column comes from the allowlist above, never from the POST keys
            $columns[] = $column;
            $inserts[] = "'" . mysqli_real_escape_string($db, $value) . "'";
        }
        if (mysqli_query($db, "INSERT INTO obs_roles (" . implode(', ', $columns) . ") VALUES (" . implode(', ', $inserts) . ")")) {
            $new_id = intval(mysqli_insert_id($db));
            audit_log('account_create', 'role:' . $new_id, $changes);
            $messages[] = array('success', 'Compte <strong>#' . $new_id . '</strong> (' . h($set['role_name']) . ') ajouté.');
            if (isset($new_key)) {
                $messages[] = account_key_message($new_id, $new_key);
            }
            if ($want_link) {
                $messages[] = account_link_message($db, $new_id, $current_login);
            }
        } else {
            $messages[] = array('danger', 'Impossible d\'ajouter le compte.');
        }
    } elseif (empty($set)) {
        $messages[] = array('info', 'Aucune modification pour le compte <strong>#' . $roleid . '</strong>.');
        if ($want_link) {
            $messages[] = account_link_message($db, $roleid, $current_login);
        }
    } else {
        $parts = array();
        foreach ($set as $column => $value) {
            // $column comes from the allowlist above, never from the POST keys
            $parts[] = $column . " = '" . mysqli_real_escape_string($db, $value) . "'";
        }
        if (mysqli_query($db, "UPDATE obs_roles SET " . implode(', ', $parts) . " WHERE role_id = " . $roleid)) {
            audit_log('account_edit', 'role:' . $roleid, $changes);
            if ($is_self && isset($set['role_login'])) {
                $_SESSION['login'] = $set['role_login'];
                $current_login     = $set['role_login'];
            }
            if ($is_self && isset($set['role_password'])) {
                // The other sessions of the account stop, not this one
                $_SESSION['auth'] = vigilo_session_fingerprint($set['role_password']);
            }
            $messages[] = array('success', 'Compte <strong>#' . $roleid . '</strong> mis à jour.');
            if ($want_link) {
                $messages[] = account_link_message($db, $roleid, $current_login);
            }
        } else {
            $messages[] = array('danger', 'Impossible de mettre à jour le compte <strong>#' . $roleid . '</strong>.');
        }
    }
}

if (isset($_GET['ask_pwd_update'])) {
    echo '<div class="alert alert-info d-flex gap-2" role="alert"><i class="bi bi-info-circle"></i><div>Votre mot de passe utilise un ancien format. Il a été converti automatiquement, mais il est recommandé d\'en définir un nouveau (au moins ' . ACCOUNT_PASSWORD_MIN_LENGTH . ' caractères) avec le bouton « Modifier » de votre compte ci-dessous.</div></div>';
}

foreach ($messages as $message) {
    // Messages are built above from escaped / integer values only
    echo '<div class="alert alert-' . h($message[0]) . '" role="alert">' . $message[1] . '</div>';
}

$query_role = mysqli_query($db, "SELECT * FROM obs_roles ORDER BY role_id");
$self_url   = '?page=' . urlencode($page_name);
?>
<div class="card shadow-sm">
  <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <h2 class="h5 mb-0"><i class="bi bi-people"></i> Comptes</h2>
    <button class="btn btn-sm btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#accountModal" data-title="Ajouter un compte"
            data-fill="<?= h(json_encode(array('role_id' => 0, 'role_name' => 'moderator', 'role_owner' => '', 'role_login' => '', 'role_password' => '', 'role_key' => '', 'role_key_expires' => '', 'role_city' => array(), 'is_self' => false))) ?>"><i class="bi bi-person-plus"></i> Ajouter un compte</button>
  </div>
  <div class="table-responsive">
    <table class="table table-hover align-middle table-admin mb-0">
      <thead>
        <tr>
          <th scope="col" class="d-none d-md-table-cell">#</th>
          <th scope="col">Rôle</th>
          <th scope="col">Nom utilisateur</th>
          <th scope="col" class="d-none d-sm-table-cell">Login</th>
          <th scope="col" class="d-none d-lg-table-cell">Villes</th>
          <th scope="col" class="d-none d-xl-table-cell">Clé API</th>
          <th scope="col" class="text-end">Actions</th>
        </tr>
      </thead>
      <tbody>
<?php
$forms         = '';
$role_badges   = array('admin' => 'danger', 'moderator' => 'primary', 'citystaff' => 'success', 'guest' => 'secondary');
$city_options  = $city_names;
while ($query_role && ($result_role = mysqli_fetch_array($query_role))) {
    $role_id     = intval($result_role['role_id']);
    $key_form    = 'role' . $role_id . 'keyform';
    $is_self     = $current_login !== '' && (string) $result_role['role_login'] === $current_login;
    $role_key    = (string) $result_role['role_key'];
    $role_name   = (string) $result_role['role_name'];
    $key_hint    = !empty($result_role['role_key_hint']) ? $result_role['role_key_hint'] : '';
    $key_expires = !empty($result_role['role_key_expires']) ? intval($result_role['role_key_expires']) : 0;
    $has_totp    = !empty($result_role['role_totp_secret']);
    $role_cities = $role_name === 'citystaff' ? account_parse_role_cities($result_role['role_city']) : array();
    foreach ($role_cities as $role_city) {
        if (!in_array($role_city, $city_options, true)) {
            $city_options[] = $role_city;
        }
    }
    $role_fill   = array('role_id' => $role_id, 'role_name' => $role_name, 'role_owner' => (string) $result_role['role_owner'],
                         'role_login' => (string) $result_role['role_login'], 'role_password' => '', 'role_key' => '',
                         'role_key_expires' => $key_expires ? date('Y-m-d', $key_expires) : '', 'role_city' => $role_cities, 'is_self' => $is_self);

    $forms .= '<form method="POST" action="' . h($self_url) . '" id="' . h($key_form) . '">'
            . csrf_field()
            . '<input type="hidden" name="role_id" value="' . $role_id . '" />'
            . '<input type="hidden" name="key_regenerate" value="1" /></form>'
            . '<form method="POST" action="' . h($self_url) . '" id="role' . $role_id . 'linkform">'
            . csrf_field()
            . '<input type="hidden" name="role_id" value="' . $role_id . '" />'
            . '<input type="hidden" name="password_link" value="1" /></form>'
            . ($has_totp ? '<form method="POST" action="' . h($self_url) . '" id="role' . $role_id . 'totpform">' . csrf_field()
            . '<input type="hidden" name="role_id" value="' . $role_id . '" /><input type="hidden" name="totp_reset" value="1" /></form>' : '');
    $can_link    = (string) $result_role['role_login'] !== '' && in_array($role_name, array('admin', 'citystaff'), true);
?>
        <tr<?= $is_self ? ' class="table-active"' : '' ?>>
          <td class="d-none d-md-table-cell text-body-secondary">#<?= $role_id ?></td>
          <td class="text-nowrap">
            <span class="badge text-bg-<?= h(isset($role_badges[$role_name]) ? $role_badges[$role_name] : 'warning') ?>"><?= h($role_name) ?></span>
            <?php if ($is_self) { ?><span class="badge text-bg-light border ms-1">vous</span><?php } ?>
          </td>
          <td><?= h($result_role['role_owner']) ?></td>
          <td class="d-none d-sm-table-cell"><?= $result_role['role_login'] !== '' ? '<code>' . h($result_role['role_login']) . '</code>' : '<span class="text-body-secondary small">clé API seule</span>' ?>
            <?php if ($has_totp) { ?><span class="badge text-bg-success" title="Double authentification activée"><i class="bi bi-shield-check"></i> 2FA</span><?php } ?></td>
          <td class="d-none d-lg-table-cell small">
            <?php if ($role_name === 'citystaff') { echo $role_cities ? h(implode(', ', $role_cities)) : '<span class="badge text-bg-warning">aucune ville</span>'; } else { echo '<span class="text-body-secondary">—</span>'; } ?>
          </td>
          <td class="d-none d-xl-table-cell text-nowrap">
<?php if ($role_key === '') { ?>
            <span class="badge text-bg-warning">aucune clé</span>
<?php } else { ?>
            <?= $key_hint !== '' ? '<code>' . h(str_replace('...', '…', $key_hint)) . '</code>' : '<span class="text-body-secondary small">enregistrée</span>' ?>
<?php   if ($key_expires) { ?>
            <span class="badge text-bg-<?= $key_expires < time() ? 'danger' : 'light border' ?>"><?= $key_expires < time() ? 'expirée le ' : 'jusqu\'au ' ?><?= h(date('d/m/Y', $key_expires)) ?></span>
<?php   } ?>
<?php } ?>
            <button type="submit" class="btn btn-sm btn-outline-warning ms-1" form="<?= h($key_form) ?>" title="Générer une nouvelle clé" aria-label="Générer une nouvelle clé" data-confirm="Générer une nouvelle clé API pour le compte #<?= $role_id ?> ? L'ancienne clé ne fonctionnera plus."><i class="bi bi-arrow-repeat"></i></button>
          </td>
          <td class="text-end text-nowrap">
            <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#accountModal"
                    data-title="Modifier le compte #<?= $role_id ?>" data-fill="<?= h(json_encode($role_fill)) ?>"><i class="bi bi-pencil"></i><span class="d-none d-lg-inline"> Modifier</span></button>
<?php if ($can_link) { ?>
            <button type="submit" class="btn btn-sm btn-outline-secondary" form="role<?= $role_id ?>linkform" title="Lien pour choisir le mot de passe" data-confirm="Créer un lien pour que le compte #<?= $role_id ?> choisisse son mot de passe ? Les liens précédents de ce compte ne fonctionneront plus."><i class="bi bi-link-45deg"></i><span class="d-none d-lg-inline"> Lien</span></button>
<?php } ?>
<?php if ($has_totp && !$is_self) { ?>
            <button type="submit" class="btn btn-sm btn-outline-secondary" form="role<?= $role_id ?>totpform" title="Désactiver la double authentification (téléphone perdu)" data-confirm="Désactiver la double authentification du compte #<?= $role_id ?> ? Vérifier d'abord que la demande vient bien de cette personne."><i class="bi bi-shield-x"></i><span class="visually-hidden">Désactiver la double authentification</span></button>
<?php } ?>
<?php if (!$is_self) { ?>
            <a class="btn btn-sm btn-outline-danger" href="<?= h($self_url) ?>&amp;action=delete&amp;roleid=<?= $role_id ?><?= h(csrf_query()) ?>" data-confirm="Merci de valider la suppression du compte #<?= $role_id ?>" title="Supprimer"><i class="bi bi-trash"></i><span class="d-none d-lg-inline"> Supprimer</span></a>
<?php } ?>
          </td>
        </tr>
<?php
}
?>
      </tbody>
    </table>
  </div>
  <div class="card-body py-2">
    <p class="small text-body-secondary mb-0 d-xl-none">Le début et la fin de la clé API de chaque compte s'affichent sur un écran plus large.</p>
  </div>
</div>
<?= $forms ?>

<div class="modal fade" id="accountModal" tabindex="-1" aria-labelledby="accountModalTitle" aria-hidden="true">
  <div class="modal-dialog modal-lg">
    <form class="modal-content" method="POST" action="<?= h($self_url) ?>" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="role_id" value="0" />
      <input type="hidden" name="role_city_present" value="1" />
      <div class="modal-header">
        <h2 class="modal-title h5" id="accountModalTitle">Compte</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
      </div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-5">
            <label class="form-label" for="role_name">Rôle</label>
            <select class="form-select" id="role_name" name="role_name" required>
              <?php foreach ($account_roles as $value) { ?><option value="<?= h($value) ?>"><?= h($value) ?></option><?php } ?>
            </select>
            <div class="form-text" data-account-self hidden>Votre propre rôle admin ne peut pas être retiré.</div>
          </div>
          <div class="col-md-7">
            <label class="form-label" for="role_owner">Nom utilisateur</label>
            <input type="text" class="form-control" id="role_owner" name="role_owner" maxlength="255" />
          </div>
          <div class="col-md-5" data-account-credentials>
            <label class="form-label" for="role_login">Login</label>
            <input type="text" class="form-control" id="role_login" name="role_login" maxlength="60" autocomplete="off" />
            <div class="form-text">Vide : compte utilisable seulement avec sa clé API.</div>
          </div>
          <div class="col-md-7" data-account-credentials>
            <label class="form-label" for="role_password">Mot de passe</label>
            <input type="password" class="form-control" id="role_password" name="role_password" minlength="<?= intval(ACCOUNT_PASSWORD_MIN_LENGTH) ?>" autocomplete="new-password" />
            <div class="form-text" data-account-password></div>
            <div class="form-check mt-1">
              <input class="form-check-input" type="checkbox" name="password_link_new" value="1" id="password_link_new">
              <label class="form-check-label" for="password_link_new">Envoyer un lien pour choisir le mot de passe</label>
            </div>
            <div class="form-text">Comptes admin et citystaff avec login : un lien à usage unique, valable <?= intval(VIGILO_PASSWORD_LINK_HOURS) ?> heures, s'affiche après l'enregistrement ; le mot de passe peut alors rester vide.</div>
          </div>
          <div class="col-12">
            <label class="form-label" for="role_key">Clé fournie par la personne <span class="text-body-secondary small">(facultatif)</span></label>
            <input type="text" class="form-control font-monospace" id="role_key" name="role_key" maxlength="64" pattern="[A-Za-z0-9]{20,64}" autocomplete="off" spellcheck="false" />
            <div class="form-text" data-account-key></div>
          </div>
          <div class="col-12">
            <label class="form-label" for="role_key_expires">Dernier jour de validité de la clé <span class="text-body-secondary small">(facultatif)</span></label>
            <input type="date" class="form-control w-auto" id="role_key_expires" name="role_key_expires" />
            <div class="form-text">Vide : la clé n'expire pas.</div>
          </div>
          <div class="col-12" data-account-cities>
            <label class="form-label" for="role_city">Villes du compte citystaff</label>
            <select class="form-select" id="role_city" name="role_city[]" multiple size="<?= intval(min(8, max(3, count($city_options)))) ?>">
              <?php foreach ($city_options as $city) { ?>
                <option value="<?= h($city) ?>"><?= h(in_array($city, $city_names, true) ? $city : $city . ' (ville inconnue)') ?></option>
              <?php } ?>
            </select>
            <div class="form-text">Ctrl / Cmd + clic pour une sélection multiple.</div>
          </div>
        </div>
        <p class="small text-body-secondary mt-3 mb-0" data-account-new>Une clé API est générée à la création du compte et affichée une seule fois.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annuler</button>
        <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Enregistrer</button>
      </div>
    </form>
  </div>
</div>
<?php if ($reopen !== null) { ?>
<div hidden data-reopen-modal="#accountModal" data-title="<?= $reopen['role_id'] ? 'Modifier le compte #' . intval($reopen['role_id']) : 'Ajouter un compte' ?>" data-fill="<?= h(json_encode($reopen)) ?>"></div>
<?php } ?>

<script nonce="<?= h(csp_nonce()) ?>">
  // Account window: cities only for a citystaff, own role locked, password hint
  (function () {
    var form = document.querySelector('#accountModal form');
    var role = form.elements['role_name'];
    var cities = form.querySelector('[data-account-cities]');
    var creds = form.querySelectorAll('[data-account-credentials]');
    function sync() {
      // Login / password / link only for admin & citystaff (who sign in); a moderator uses its key
      var usesLogin = role.value === 'admin' || role.value === 'citystaff';
      creds.forEach(function (el) { el.hidden = !usesLogin; });
      cities.hidden = role.value !== 'citystaff';
    }
    role.addEventListener('change', sync);
    form.addEventListener('vigilo:filled', function (event) {
      var values = event.detail;
      var creating = String(values.role_id) === '0';
      role.disabled = values.is_self === true;
      form.querySelector('[data-account-self]').hidden = values.is_self !== true;
      form.querySelector('[data-account-new]').hidden = !creating;
      form.elements['role_password'].placeholder = creating ? '' : 'Inchangé';
      form.elements['password_link_new'].checked = values.password_link_new === true;
      form.querySelector('[data-account-password]').textContent = (creating ? 'Obligatoire avec un login, sauf lien ci-dessous' : 'Vide : mot de passe inchangé')
        + ', au moins <?= intval(ACCOUNT_PASSWORD_MIN_LENGTH) ?> caractères.';
      form.querySelector('[data-account-key]').textContent = 'Clé générée par la personne dans l\'application web (« Devenir modérateur »), 20 à 64 lettres ou chiffres. '
        + (creating ? 'Vide : une clé est générée.' : 'Vide : clé inchangée.');
      sync();
    });
  })();
</script>
