<?php
/*
Copyright (C) 2026 Velocité Montpellier

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 3 of the License, or
any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.    See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program; if not, write to the Free Software
Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA    02111-1307    USA
*/

/*
 * Two-factor authentication of the signed-in account (optional): activation with a QR code and a
 * first code, recovery codes shown once, deactivation with a code.
 */
if (!isset($page_name) || !isset($_SESSION['role']) || !in_array($_SESSION['role'], $menu[$page_name]['access'])) {
    exit('Not allowed');
}

require_once(__DIR__ . '/../../includes/totp.php');

$own_id    = intval($_SESSION['role_id']);
$own_query = mysqli_query($db, "SELECT * FROM obs_roles WHERE role_id = " . $own_id . " LIMIT 1");
$own       = $own_query ? mysqli_fetch_assoc($own_query) : null;
$messages  = array();
$codes     = null;

if (!$own || !array_key_exists('role_totp_secret', $own)) {
    echo '<div class="alert alert-warning" role="alert">La base de données n\'est pas à jour : terminer d\'abord la mise à jour de l\'instance.</div>';
    return;
}
$enabled = (string) $own['role_totp_secret'] !== '';
$code    = isset($_POST['totp_code']) && is_string($_POST['totp_code']) ? $_POST['totp_code'] : '';

if (isset($_POST['totp_action'])) {
    if (login_is_throttled($db, $own['role_login'])) {
        $messages[] = array('danger', 'Trop de tentatives. Merci de réessayer dans quelques minutes.');
    } elseif ($_POST['totp_action'] === 'enable' && !$enabled && !empty($_SESSION['totp_new'])) {
        $step = totp_check($_SESSION['totp_new'], $code);
        if (!$step) {
            $messages[] = array('danger', 'Code incorrect. Vérifier que l\'heure du téléphone est réglée automatiquement, puis saisir le code affiché.');
        } else {
            list($codes, $hashes) = totp_recovery_codes();
            mysqli_query($db, "UPDATE obs_roles SET role_totp_secret = '" . mysqli_real_escape_string($db, $_SESSION['totp_new']) . "', role_totp_last = " . intval($step) . ",
                               role_totp_recovery = '" . mysqli_real_escape_string($db, $hashes) . "' WHERE role_id = " . $own_id);
            unset($_SESSION['totp_new']);
            audit_log('totp_enable', 'role:' . $own_id);
            $enabled    = true;
            $messages[] = array('success', 'Double authentification activée : un code sera demandé à chaque connexion.');
        }
    } elseif ($enabled && in_array($_POST['totp_action'], array('disable', 'recovery'), true)) {
        if (totp_verify_role($db, $own, $code) === '') {
            login_record_failure($db, $own['role_login']);
            $messages[] = array('danger', 'Code incorrect ou déjà utilisé : attendre le code suivant de l\'application.');
        } elseif ($_POST['totp_action'] === 'disable') {
            totp_disable($db, $own_id);
            audit_log('totp_disable', 'role:' . $own_id);
            $enabled    = false;
            $messages[] = array('success', 'Double authentification désactivée.');
        } else {
            list($codes, $hashes) = totp_recovery_codes();
            mysqli_query($db, "UPDATE obs_roles SET role_totp_recovery = '" . mysqli_real_escape_string($db, $hashes) . "' WHERE role_id = " . $own_id);
            audit_log('totp_recovery_codes', 'role:' . $own_id);
            $messages[] = array('success', 'Nouveaux codes de secours créés : les précédents ne fonctionnent plus.');
        }
    }
}

foreach ($messages as $message) {
    echo '<div class="alert alert-' . h($message[0]) . '" role="alert">' . h($message[1]) . '</div>';
}
if ($codes !== null) {
?>
<div class="card border-warning shadow-sm mb-4">
  <div class="card-body">
    <h2 class="h5"><i class="bi bi-life-preserver"></i> Codes de secours</h2>
    <p>À conserver en lieu sûr : chacun permet de se connecter une fois sans le téléphone. Ils ne seront plus affichés.</p>
    <textarea class="form-control font-monospace mb-2" id="recovery-codes" rows="<?= count($codes) ?>" readonly aria-label="Codes de secours"><?= h(implode("\n", $codes)) ?></textarea>
    <button class="btn btn-sm btn-outline-secondary" type="button" data-copy="#recovery-codes"><i class="bi bi-clipboard"></i> Copier</button>
  </div>
</div>
<?php
}
$form = function ($action, $label, $class, $icon) use ($page_name) {
?>
    <form method="POST" action="?page=<?= h($page_name) ?>" class="d-flex flex-wrap align-items-end gap-2" autocomplete="off">
      <?= csrf_field() ?>
      <input type="hidden" name="totp_action" value="<?= h($action) ?>" />
      <div>
        <label class="form-label small mb-1" for="totp-<?= h($action) ?>">Code de l'application</label>
        <input type="text" class="form-control" id="totp-<?= h($action) ?>" name="totp_code" required autocomplete="one-time-code" maxlength="25" style="max-width: 14rem;" />
      </div>
      <button class="btn btn-<?= h($class) ?>" type="submit"><i class="bi bi-<?= h($icon) ?>"></i> <?= h($label) ?></button>
    </form>
<?php
};
?>
<div class="card shadow-sm" style="max-width: 48rem;">
  <div class="card-body">
    <p>Facultative, la double authentification demande à la connexion, après le mot de passe, un code à 6 chiffres affiché par une application du
      téléphone (Aegis, FreeOTP, Google Authenticator, gestionnaire de mots de passe…). Un mot de passe volé ne suffit alors plus. Elle ne concerne que
      votre compte, <strong><?= h($own['role_login']) ?></strong>.</p>
<?php if ($enabled) { ?>
    <p><span class="badge text-bg-success"><i class="bi bi-shield-check"></i> Activée</span></p>
    <h2 class="h6 mt-4">Nouveaux codes de secours</h2>
    <?php $form('recovery', 'Remplacer les codes', 'outline-primary', 'arrow-repeat'); ?>
    <h2 class="h6 mt-4">Désactiver</h2>
    <?php $form('disable', 'Désactiver', 'outline-danger', 'shield-x'); ?>
    <p class="form-text mt-3 mb-0">Un code de secours est aussi accepté. Téléphone et codes perdus : un autre compte admin peut désactiver la double authentification dans la page Comptes.</p>
<?php
} else {
    if (empty($_SESSION['totp_new'])) {
        $_SESSION['totp_new'] = totp_new_secret();
    }
    $issuer = 'Vigilo ' . (isset($config['VIGILO_NAME']) ? $config['VIGILO_NAME'] : '');
?>
    <p><span class="badge text-bg-secondary">Désactivée</span></p>
    <ol class="mb-0">
      <li class="mb-3">Scanner ce QR code avec l'application :
        <div class="mt-2 bg-white d-inline-block rounded border" data-qrcode="<?= h(totp_uri($_SESSION['totp_new'], $own['role_login'], trim($issuer))) ?>"></div>
        <div class="form-text">Ou saisir la clé : <code class="text-break"><?= h(implode(' ', str_split($_SESSION['totp_new'], 4))) ?></code></div>
      </li>
      <li>Saisir le code affiché par l'application :
        <div class="mt-2"><?php $form('enable', 'Activer', 'primary', 'shield-check'); ?></div>
      </li>
    </ol>
<?php } ?>
  </div>
</div>
<script src="assets/vendor/qrcode-generator/qrcode.js"></script>
