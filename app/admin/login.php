<?php
/*
Copyright (C) 2019 Velocité Montpellier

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
require_once('../includes/security.php');

vigilo_session_start();
vigilo_admin_headers();

// Instance not installed yet (configuration, database, first admin account): install assistant
require_once('../includes/version.php');
require_once('../includes/migrations.php');
require_once('../includes/setup.php');
if (vigilo_setup_needed()) {
  header('Location: setup.php');
  exit;
}

require_once('../includes/common.php');
require_once('../includes/totp.php');

$error = '';

/* Second step (accounts with two-factor authentication): password already checked, less than 10 minutes ago */
$pending = null;
if (isset($_SESSION['totp_role_id'], $_SESSION['totp_auth'], $_SESSION['totp_time']) && time() - $_SESSION['totp_time'] < 600 && empty($_GET['restart'])) {
  $pending_query = mysqli_query($db, "SELECT * FROM obs_roles WHERE role_id = " . intval($_SESSION['totp_role_id']) . " AND role_name IN ('admin', 'citystaff') LIMIT 1");
  $pending = $pending_query ? mysqli_fetch_assoc($pending_query) : null;
  if ($pending && !hash_equals($_SESSION['totp_auth'], vigilo_session_fingerprint($pending['role_password']))) {
    $pending = null;
  }
}
if (!$pending) {
  unset($_SESSION['totp_role_id'], $_SESSION['totp_auth'], $_SESSION['totp_time']);
}

if ($pending && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['totp_code'])) {
  if (!csrf_valid()) {
    $error = 'Session expirée, merci de réessayer.';
  } elseif (login_is_throttled($db, $pending['role_login'])) {
    $error = 'Trop de tentatives. Merci de réessayer dans quelques minutes.';
  } else {
    // Turned off meanwhile by an administrator: the password is enough
    $second = (string) $pending['role_totp_secret'] === '' ? 'off' : totp_verify_role($db, $pending, is_string($_POST['totp_code']) ? $_POST['totp_code'] : '');
    if ($second !== '') {
      login_clear_failures($db, $pending['role_login']);
      vigilo_session_open($pending);
      audit_log('login', '', array('second_factor' => $second));
      header('Location: index.php');
      exit;
    }
    login_record_failure($db, $pending['role_login']);
    $error = 'Code incorrect ou déjà utilisé.';
  }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
  $login = trim((string) $_POST['login']);
  $password = isset($_POST['password']) ? (string) $_POST['password'] : '';

  if (!csrf_valid()) {
    $error = 'Session expirée, merci de réessayer.';
  } elseif (login_is_throttled($db, $login)) {
    $error = 'Trop de tentatives. Merci de réessayer dans quelques minutes.';
  } else {
    $login_query = mysqli_query($db, "SELECT * FROM obs_roles WHERE role_login = '" . mysqli_real_escape_string($db, $login) . "' AND (role_name='admin' OR role_name='citystaff') LIMIT 1");
    $login_result = $login_query ? mysqli_fetch_array($login_query) : null;
    $stored = $login_result ? (string) $login_result['role_password'] : '';

    $valid = false;
    $legacy = false;
    if ($stored !== '' && password_verify($password, $stored)) {
      $valid = true;
    } elseif ($stored !== '' && $password !== '' && hash_equals($stored, hash('sha256', $password))) {
      // Old unsalted SHA-256 hashes: accepted once, then replaced below
      $valid = true;
      $legacy = true;
    } else {
      // Same cost as a real check, so that unknown logins can not be told apart
      password_verify($password, '$2y$10$lROXUgN32msBEOanDWcY0u.Fi/EINxrDJaXi/JbTAL7pipZ42YLOO');
    }

    if ($valid) {
      if ($legacy || password_needs_rehash($stored, PASSWORD_DEFAULT)) {
        $login_result['role_password'] = password_hash($password, PASSWORD_DEFAULT);
        mysqli_query($db, "UPDATE obs_roles SET role_password='" . mysqli_real_escape_string($db, $login_result['role_password']) . "' WHERE role_id='" . intval($login_result['role_id']) . "'");
      }
      if (!empty($login_result['role_totp_secret'])) {
        // The failures are kept until the code is right: the codes can not be guessed
        session_regenerate_id(true);
        $_SESSION = array(
          'totp_role_id' => intval($login_result['role_id']),
          'totp_auth' => vigilo_session_fingerprint($login_result['role_password']),
          'totp_time' => time()
        );
        header('Location: login.php');
        exit;
      }
      login_clear_failures($db, $login);
      vigilo_session_open($login_result);
      audit_log('login');
      header('Location: index.php');
      exit;
    }

    login_record_failure($db, $login);
    $error = 'Login ou mot de passe incorrect.';
  }
}

$instance_name = isset($config['VIGILO_NAME']) && $config['VIGILO_NAME'] !== '' ? $config['VIGILO_NAME'] : 'Vigilo';
?>
<!doctype html>
<html lang="fr" data-bs-theme="light">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Connexion · <?= h($instance_name) ?> admin</title>
    <link rel="icon" href="vigilo.png">
    <link href="assets/vendor/bootstrap/bootstrap.min.css" rel="stylesheet">
    <link href="assets/admin.css?v=<?= intval(@filemtime(__DIR__ . '/assets/admin.css')) ?>" rel="stylesheet">
    <script nonce="<?= h(csp_nonce()) ?>">
      (function () {
        var stored = null;
        try { stored = localStorage.getItem('vigilo-admin-theme'); } catch (e) {}
        document.documentElement.setAttribute('data-bs-theme', stored || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'));
      })();
    </script>
  </head>

  <body class="d-flex align-items-center py-4 bg-body-tertiary min-vh-100">
    <main class="form-signin w-100 m-auto">
      <form method="POST" action="login.php" autocomplete="on">
        <?= csrf_field() ?>
        <img class="mb-3" src="vigilo.png" alt="" width="64" height="64">
        <h1 class="h4 mb-1 fw-normal">Administration</h1>
        <p class="text-body-secondary mb-4"><?= h($instance_name) ?></p>
<?php if ($error) { ?>
        <div class="alert alert-danger" role="alert"><?= h($error) ?></div>
<?php } ?>
<?php if ($pending) { ?>
        <div class="form-floating mb-3">
          <input id="inputCode" type="text" name="totp_code" class="form-control" placeholder="Code" required autofocus autocomplete="one-time-code" maxlength="25">
          <label for="inputCode">Code de l'application</label>
        </div>
        <p class="form-text">Code à 6 chiffres de l'application du téléphone, ou un code de secours.</p>
        <button class="btn btn-primary w-100 py-2" type="submit">Valider</button>
        <p class="mt-3 mb-0"><a href="login.php?restart=1">Changer de compte</a></p>
<?php } else { ?>
        <div class="form-floating">
          <input id="inputLogin" type="text" name="login" class="form-control rounded-bottom-0" placeholder="Login" required autofocus autocomplete="username" value="<?= isset($_POST['login']) ? h($_POST['login']) : '' ?>">
          <label for="inputLogin">Login</label>
        </div>
        <div class="form-floating mb-3">
          <input id="inputPassword" type="password" name="password" class="form-control rounded-top-0" placeholder="Mot de passe" required autocomplete="current-password">
          <label for="inputPassword">Mot de passe</label>
        </div>
        <button class="btn btn-primary w-100 py-2" type="submit">Se connecter</button>
<?php } ?>
        <p class="mt-5 mb-3 text-body-secondary small">Vigilo <?= h(BACKEND_VERSION) ?> · &copy; 2017-<?= date('Y') ?></p>
      </form>
    </main>
  </body>
</html>
