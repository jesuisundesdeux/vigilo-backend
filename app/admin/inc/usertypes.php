<?php
/*
Copyright (C) 2026 Velocité Montpellier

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

/*
 * User types of an observation (#382). Since 0.0.43 the list comes from the shared configuration
 * (vigilo-conf, usertypelist.json) with subtypes; the instance only disables / re-enables a type
 * or a subtype (always keeping at least one active type) and sets a default for legacy clients.
 * Types propres to the instance created before 0.0.43 stay listed (disable or delete only).
 */
$messages = array();
$self_url = '?page=' . urlencode($page_name);

function usertypes_active_count($list)
{
    $n = 0;
    foreach ($list as $type) {
        if (empty($type['utdisable'])) {
            $n++;
        }
    }
    return $n;
}

$types = getUsertypesList();
function usertypes_find($list, $utid)
{
    foreach ($list as $type) {
        if (intval($type['utid']) === intval($utid)) {
            return $type;
        }
    }
    return null;
}

/* Disable / enable a user type for this instance (keep at least one active) */
if (isset($_GET['action']) && in_array($_GET['action'], array('disable', 'enable'), true) && isset($_GET['utid'])) {
    $utid = intval($_GET['utid']);
    $type = usertypes_find($types, $utid);
    if ($type === null) {
        $messages[] = array('warning', 'Type d\'usager <strong>#' . $utid . '</strong> introuvable.');
    } else {
        $disabled = $_GET['action'] == 'disable' ? 1 : 0;
        if ($disabled && empty($type['utdisable']) && usertypes_active_count($types) <= 1) {
            $messages[] = array('warning', 'Impossible de désactiver le dernier type d\'usager actif : il en faut au moins un.');
        } else {
            // Upsert the override row (national types have no row until disabled here)
            $custom = !empty($type['utcustom']) ? 1 : 0;
            mysqli_query($db, "INSERT INTO obs_usertypes (ut_id, ut_custom, ut_disabled) VALUES (" . $utid . ", " . $custom . ", " . $disabled . ")
                               ON DUPLICATE KEY UPDATE ut_disabled = " . $disabled);
            audit_log($disabled ? 'usertype_disable' : 'usertype_enable', 'usertype:' . $utid, array('name' => $type['utname']));
            $messages[] = array('success', 'Type d\'usager <strong>' . h($type['utname']) . '</strong> ' . ($disabled ? 'désactivé' : 'réactivé') . '.');
            $types = getUsertypesList();
        }
    }
}

/* Disable / enable a subtype of a national type */
if (isset($_GET['action']) && in_array($_GET['action'], array('disable_sub', 'enable_sub'), true) && isset($_GET['stid'])) {
    $stid = intval($_GET['stid']);
    $found = null;
    $parent = 0;
    foreach ($types as $type) {
        foreach (isset($type['utsubtypes']) ? $type['utsubtypes'] : array() as $sub) {
            if (intval($sub['stid']) === $stid) {
                $found  = $sub;
                $parent = intval($type['utid']);
            }
        }
    }
    if ($found === null) {
        $messages[] = array('warning', 'Sous-type <strong>#' . $stid . '</strong> introuvable.');
    } else {
        $disabled = $_GET['action'] == 'disable_sub' ? 1 : 0;
        mysqli_query($db, "INSERT INTO obs_usersubtypes (st_id, ut_id, st_disabled) VALUES (" . $stid . ", " . $parent . ", " . $disabled . ")
                           ON DUPLICATE KEY UPDATE st_disabled = " . $disabled . ", ut_id = " . $parent);
        audit_log($disabled ? 'usersubtype_disable' : 'usersubtype_enable', 'usersubtype:' . $stid, array('name' => $found['stname']));
        $messages[] = array('success', 'Sous-type <strong>' . h($found['stname']) . '</strong> ' . ($disabled ? 'désactivé' : 'réactivé') . '.');
        $types = getUsertypesList();
    }
}

/* Delete a legacy user type propre to the instance (removed from the observations that carried it) */
if (isset($_POST['usertype_delete'])) {
    $utid = isset($_POST['ut_id']) ? intval($_POST['ut_id']) : 0;
    $type = usertypes_find($types, $utid);
    if ($type === null || empty($type['utcustom'])) {
        $messages[] = array('warning', 'Type d\'usager <strong>#' . $utid . '</strong> introuvable (seuls les types propres à l\'instance sont supprimables).');
    } elseif (empty($type['utdisable']) && usertypes_active_count($types) <= 1) {
        $messages[] = array('warning', 'Impossible de supprimer le dernier type d\'usager actif : il en faut au moins un.');
    } else {
        $name = $type['utname'];
        mysqli_query($db, "DELETE FROM obs_observation_usertypes WHERE ut_id = " . $utid);
        mysqli_query($db, "DELETE FROM obs_usertypes WHERE ut_id = " . $utid . " AND ut_custom = 1");
        audit_log('usertype_delete', 'usertype:' . $utid, array('name' => $name));
        $messages[] = array('success', 'Type d\'usager <strong>' . h($name) . '</strong> supprimé.');
        $types = getUsertypesList();
    }
}

/* Default user type for clients that do not send the field (legacy apps) */
if (isset($_POST['usertype_default_save'])) {
    $utid = isset($_POST['ut_default']) ? intval($_POST['ut_default']) : 0;
    if ($utid === 0) {
        // "Aucun": clear the configured default (0 = no default)
        mysqli_query($db, "INSERT INTO obs_config (config_param, config_value) VALUES ('vigilo_usertype_default', '0')
                           ON DUPLICATE KEY UPDATE config_value = '0'");
        audit_log('usertype_default', 'usertype:0', array('name' => 'Aucun'));
        $messages[] = array('success', 'Type d\'usager par défaut : <strong>aucun</strong>.');
    } else {
        $type = usertypes_find($types, $utid);
        if ($type === null || !empty($type['utdisable'])) {
            $messages[] = array('warning', 'Choisir un type d\'usager actif comme type par défaut.');
        } else {
            mysqli_query($db, "INSERT INTO obs_config (config_param, config_value) VALUES ('vigilo_usertype_default', '" . $utid . "')
                               ON DUPLICATE KEY UPDATE config_value = '" . $utid . "'");
            audit_log('usertype_default', 'usertype:' . $utid, array('name' => $type['utname']));
            $messages[] = array('success', 'Type d\'usager par défaut : <strong>' . h($type['utname']) . '</strong>.');
        }
    }
}

foreach ($messages as $message) {
    echo '<div class="alert alert-' . h($message[0]) . '" role="alert">' . $message[1] . '</div>';
}

$counts = array();
$query  = mysqli_query($db, "SELECT ut_id, COUNT(*) AS nb FROM obs_observation_usertypes GROUP BY ut_id");
while ($query && ($row = mysqli_fetch_assoc($query))) {
    $counts[intval($row['ut_id'])] = intval($row['nb']);
}
$sub_counts = array();
$query = mysqli_query($db, "SELECT st_id, COUNT(*) AS nb FROM obs_observation_usersubtypes GROUP BY st_id");
while ($query && ($row = mysqli_fetch_assoc($query))) {
    $sub_counts[intval($row['st_id'])] = intval($row['nb']);
}
$default_query = mysqli_query($db, "SELECT config_value FROM obs_config WHERE config_param = 'vigilo_usertype_default' LIMIT 1");
$default_row   = $default_query ? mysqli_fetch_array($default_query) : null;
$default_ut    = $default_row && is_numeric($default_row['config_value']) ? intval($default_row['config_value']) : 0;
?>
<p class="text-body-secondary small">
  Le type d'usager précise quel profil de déplacement est concerné par une observation (piéton, cycliste…), avec des
  sous-types facultatifs (ex. piéton en fauteuil roulant). La liste nationale est commune à toutes les instances
  (<a href="https://github.com/jesuisundesdeux/vigilo-conf/blob/main/main/usertypelist.json" target="_blank" rel="noopener noreferrer">vigilo-conf</a>) ;
  cette instance peut désactiver un type ou un sous-type (il faut toujours au moins un type actif). Une catégorie peut
  restreindre les types proposés (page « Catégories »). L'application web lit la liste de l'instance
  (<code>get_usertypes.php</code>) ; les applications qui ne la lisent pas encore n'affichent pas le champ.
</p>

<div class="card shadow-sm mb-4">
  <div class="card-header fw-semibold"><i class="bi bi-person-walking"></i> Types d'usager</div>
  <?php if (empty($types)) { ?>
    <div class="card-body"><p class="text-body-secondary mb-0">Liste nationale indisponible (GitHub injoignable) : réessayer plus tard.</p></div>
  <?php } else { ?>
  <div class="table-responsive">
    <table class="table table-hover align-middle table-admin table-stack-md mb-0">
      <thead><tr><th scope="col" class="d-none d-sm-table-cell">N°</th><th scope="col">Nom</th><th scope="col" class="d-none d-lg-table-cell">Nom (anglais)</th><th scope="col" class="d-none d-md-table-cell">Observations</th><th scope="col">État</th><th scope="col"></th></tr></thead>
      <tbody>
      <?php foreach ($types as $type) {
          $utid = intval($type['utid']);
          $off  = !empty($type['utdisable']); ?>
        <tr<?= $off ? ' class="text-body-secondary"' : '' ?>>
          <td class="d-none d-sm-table-cell"><?= $utid ?></td>
          <td><?= h($type['utname']) ?><?= empty($type['utcustom']) ? ' <span class="badge text-bg-light">national</span>' : ' <span class="badge text-bg-secondary">instance</span>' ?></td>
          <td class="d-none d-lg-table-cell"><?= isset($type['utname_en_US']) ? h($type['utname_en_US']) : '' ?></td>
          <td class="d-none d-md-table-cell"><?= isset($counts[$utid]) ? intval($counts[$utid]) : 0 ?></td>
          <td><?= $off ? '<span class="badge text-bg-warning">Désactivé</span>' : '<span class="badge text-bg-success">Actif</span>' ?></td>
          <td class="text-end text-nowrap">
            <?php if ($off) { ?>
              <a class="btn btn-sm btn-outline-success" href="<?= h($self_url) ?>&amp;action=enable&amp;utid=<?= $utid ?><?= h(csrf_query()) ?>">Réactiver</a>
            <?php } else { ?>
              <a class="btn btn-sm btn-outline-warning" href="<?= h($self_url) ?>&amp;action=disable&amp;utid=<?= $utid ?><?= h(csrf_query()) ?>">Désactiver</a>
            <?php } ?>
            <?php if (!empty($type['utcustom'])) { ?>
              <button class="btn btn-sm btn-outline-danger" type="button" data-bs-toggle="modal" data-bs-target="#usertypeDeleteModal" title="Supprimer"
                      data-title="Supprimer le type « <?= h($type['utname']) ?> »"
                      data-fill="<?= h(json_encode(array('ut_id' => $utid, 'obs_count' => isset($counts[$utid]) ? intval($counts[$utid]) : 0))) ?>"><i class="bi bi-trash"></i><span class="visually-hidden">Supprimer</span></button>
            <?php } ?>
          </td>
        </tr>
        <?php foreach (isset($type['utsubtypes']) ? $type['utsubtypes'] : array() as $sub) {
            $stid   = intval($sub['stid']);
            $sub_off = !empty($sub['stdisable']) || $off; ?>
        <tr class="<?= $sub_off ? 'text-body-secondary' : '' ?>">
          <td class="d-none d-sm-table-cell"></td>
          <td><span class="ms-3 text-body-secondary">↳</span> <?= h($sub['stname']) ?> <span class="badge text-bg-light">sous-type</span></td>
          <td class="d-none d-lg-table-cell"><?= isset($sub['stname_en_US']) ? h($sub['stname_en_US']) : '' ?></td>
          <td class="d-none d-md-table-cell"><?= isset($sub_counts[$stid]) ? intval($sub_counts[$stid]) : 0 ?></td>
          <td><?= !empty($sub['stdisable']) ? '<span class="badge text-bg-warning">Désactivé</span>' : '<span class="badge text-bg-success">Actif</span>' ?></td>
          <td class="text-end text-nowrap">
            <?php if (!empty($sub['stdisable'])) { ?>
              <a class="btn btn-sm btn-outline-success" href="<?= h($self_url) ?>&amp;action=enable_sub&amp;stid=<?= $stid ?><?= h(csrf_query()) ?>">Réactiver</a>
            <?php } else { ?>
              <a class="btn btn-sm btn-outline-warning" href="<?= h($self_url) ?>&amp;action=disable_sub&amp;stid=<?= $stid ?><?= h(csrf_query()) ?>">Désactiver</a>
            <?php } ?>
          </td>
        </tr>
        <?php } ?>
      <?php } ?>
      </tbody>
    </table>
  </div>
  <div class="card-body small text-body-secondary">
    Désactiver un type ou un sous-type le retire des applications (les observations existantes le conservent). Il faut
    toujours au moins un type actif. Pour ajouter ou renommer un type national, proposer une modification de
    <a href="https://github.com/jesuisundesdeux/vigilo-conf/blob/main/main/usertypelist.json" target="_blank" rel="noopener noreferrer">vigilo-conf</a>.
  </div>
  <?php } ?>
</div>

<div class="card shadow-sm mb-4">
  <div class="card-header fw-semibold"><i class="bi bi-gear"></i> Type par défaut</div>
  <form method="POST" action="<?= h($self_url) ?>" class="card-body">
    <?= csrf_field() ?>
    <input type="hidden" name="usertype_default_save" value="1" />
    <p class="small text-body-secondary">Type attribué aux observations reçues d'anciennes applications qui n'envoient pas encore le champ, et pré-coché dans l'application web.</p>
    <div class="d-flex flex-wrap gap-2 align-items-end">
      <div>
        <label class="form-label" for="ut_default">Type par défaut</label>
        <select class="form-select" id="ut_default" name="ut_default">
          <option value="0"<?= $default_ut === 0 ? ' selected' : '' ?>>Aucun</option>
          <?php foreach ($types as $type) {
              if (!empty($type['utdisable'])) { continue; } ?>
          <option value="<?= intval($type['utid']) ?>"<?= intval($type['utid']) === $default_ut ? ' selected' : '' ?>><?= h($type['utname']) ?></option>
          <?php } ?>
        </select>
      </div>
      <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Enregistrer</button>
    </div>
  </form>
</div>

<div class="modal fade" id="usertypeDeleteModal" tabindex="-1" aria-labelledby="usertypeDeleteModalTitle" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" method="POST" action="<?= h($self_url) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="usertype_delete" value="1" />
      <input type="hidden" name="ut_id" value="0" />
      <div class="modal-header">
        <h2 class="modal-title h5" id="usertypeDeleteModalTitle">Supprimer le type d'usager</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
      </div>
      <div class="modal-body">
        <p>Ce type sera retiré de <strong data-obs-count>0</strong> observation(s) qui le portent encore. Cette action est irréversible.</p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annuler</button>
        <button type="submit" class="btn btn-danger"><i class="bi bi-trash"></i> Supprimer le type</button>
      </div>
    </form>
  </div>
</div>
<script nonce="<?= h(csp_nonce()) ?>">
  (function () {
    var form = document.querySelector('#usertypeDeleteModal form');
    if (!form) { return; }
    form.addEventListener('vigilo:filled', function (event) {
      var count = form.querySelector('[data-obs-count]');
      if (count) { count.textContent = (event.detail && event.detail.obs_count) || 0; }
    });
  })();
</script>
