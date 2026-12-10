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
 * User types of an observation (#382): a mobility profile concerned by the problem. The instance
 * can add its own (ids from 1000) and disable any of them, keeping at least one active type. An
 * observation can carry several user types. Read by the applications through get_usertypes.php.
 */
define('VIGILO_CUSTOM_USERTYPE_FIRST_ID', 1000);

$messages = array();
$reopen   = null;
$self_url = '?page=' . urlencode($page_name);

function usertypes_load($db)
{
    $types = array();
    $query = mysqli_query($db, "SELECT * FROM obs_usertypes ORDER BY ut_order, ut_id");
    while ($query && ($row = mysqli_fetch_assoc($query))) {
        $types[intval($row['ut_id'])] = $row;
    }
    return $types;
}

function usertypes_active_count($types)
{
    $n = 0;
    foreach ($types as $row) {
        if (empty($row['ut_disabled'])) {
            $n++;
        }
    }
    return $n;
}

$types = usertypes_load($db);

/* Disable / enable a user type (keep at least one active) */
if (isset($_GET['action']) && in_array($_GET['action'], array('disable', 'enable'), true) && isset($_GET['utid'])) {
    $utid = intval($_GET['utid']);
    if (!isset($types[$utid])) {
        $messages[] = array('warning', 'Type d\'usager <strong>#' . $utid . '</strong> introuvable.');
    } else {
        $disabled = $_GET['action'] == 'disable' ? 1 : 0;
        if ($disabled && empty($types[$utid]['ut_disabled']) && usertypes_active_count($types) <= 1) {
            $messages[] = array('warning', 'Impossible de désactiver le dernier type d\'usager actif : il en faut au moins un.');
        } else {
            mysqli_query($db, "UPDATE obs_usertypes SET ut_disabled = " . $disabled . " WHERE ut_id = " . $utid);
            audit_log($disabled ? 'usertype_disable' : 'usertype_enable', 'usertype:' . $utid, array('name' => $types[$utid]['ut_name']));
            $messages[] = array('success', 'Type d\'usager <strong>' . h($types[$utid]['ut_name']) . '</strong> ' . ($disabled ? 'désactivé' : 'réactivé') . '.');
            $types = usertypes_load($db);
        }
    }
}

/* Create / update a user type */
if (isset($_POST['usertype_save'])) {
    $utid    = isset($_POST['ut_id']) ? intval($_POST['ut_id']) : 0;
    $name    = trim(isset($_POST['ut_name']) ? (string) $_POST['ut_name'] : '');
    $name_en = trim(isset($_POST['ut_name_en']) ? (string) $_POST['ut_name_en'] : '');
    $order   = isset($_POST['ut_order']) && is_numeric($_POST['ut_order']) ? intval($_POST['ut_order']) : 0;
    $disabled = empty($_POST['ut_active']) ? 1 : 0;
    if ($name === '' || mb_strlen($name) > 100 || mb_strlen($name_en) > 100) {
        $messages[] = array('danger', 'Le nom est obligatoire (100 caractères au plus).');
        $reopen = array('ut_id' => $utid, 'ut_name' => $name, 'ut_name_en' => $name_en, 'ut_order' => $order, 'ut_active' => !$disabled);
    } elseif ($utid > 0 && $disabled && empty($types[$utid]['ut_disabled']) && usertypes_active_count($types) <= 1) {
        $messages[] = array('warning', 'Impossible de désactiver le dernier type d\'usager actif : il en faut au moins un.');
    } else {
        if ($utid > 0) {
            if (!isset($types[$utid])) {
                $messages[] = array('warning', 'Type d\'usager <strong>#' . $utid . '</strong> introuvable.');
            } elseif (mysqli_query($db, "UPDATE obs_usertypes SET ut_name = '" . mysqli_real_escape_string($db, $name) . "', ut_name_en = '"
                       . mysqli_real_escape_string($db, $name_en) . "', ut_order = " . $order . ", ut_disabled = " . $disabled . " WHERE ut_id = " . $utid)) {
                audit_log('usertype_edit', 'usertype:' . $utid, array('name' => $name, 'active' => !$disabled));
                $messages[] = array('success', 'Type d\'usager <strong>' . h($name) . '</strong> enregistré.');
            }
        } else {
            $query = mysqli_query($db, "SELECT MAX(ut_id) FROM obs_usertypes WHERE ut_custom = 1");
            $max   = $query ? intval(mysqli_fetch_array($query)[0]) : 0;
            $utid  = max(VIGILO_CUSTOM_USERTYPE_FIRST_ID, $max + 1);
            if (mysqli_query($db, "INSERT INTO obs_usertypes (ut_id, ut_custom, ut_disabled, ut_name, ut_name_en, ut_order)
                                   VALUES (" . $utid . ", 1, " . $disabled . ", '" . mysqli_real_escape_string($db, $name) . "', '"
                                   . mysqli_real_escape_string($db, $name_en) . "', " . $order . ")")) {
                audit_log('usertype_create', 'usertype:' . $utid, array('name' => $name));
                $messages[] = array('success', 'Type d\'usager <strong>' . h($name) . '</strong> ajouté (n° ' . $utid . ').');
            } else {
                $messages[] = array('danger', 'Impossible d\'ajouter le type d\'usager.');
            }
        }
    }
    $types = usertypes_load($db);
}

/* Delete a user type of the instance (removed from the observations that carried it) */
if (isset($_POST['usertype_delete'])) {
    $utid = isset($_POST['ut_id']) ? intval($_POST['ut_id']) : 0;
    if (!isset($types[$utid]) || !$types[$utid]['ut_custom']) {
        $messages[] = array('warning', 'Type d\'usager <strong>#' . $utid . '</strong> introuvable (seuls les types propres à l\'instance sont supprimables).');
    } elseif (empty($types[$utid]['ut_disabled']) && usertypes_active_count($types) <= 1) {
        $messages[] = array('warning', 'Impossible de supprimer le dernier type d\'usager actif : il en faut au moins un.');
    } else {
        $name = $types[$utid]['ut_name'];
        mysqli_query($db, "DELETE FROM obs_observation_usertypes WHERE ut_id = " . $utid);
        mysqli_query($db, "DELETE FROM obs_usertypes WHERE ut_id = " . $utid . " AND ut_custom = 1");
        audit_log('usertype_delete', 'usertype:' . $utid, array('name' => $name));
        $messages[] = array('success', 'Type d\'usager <strong>' . h($name) . '</strong> supprimé.');
        $types = usertypes_load($db);
    }
}

/* Default user type for clients that do not send the field (legacy apps) */
if (isset($_POST['usertype_default_save'])) {
    $utid = isset($_POST['ut_default']) ? intval($_POST['ut_default']) : 0;
    if (!isset($types[$utid]) || !empty($types[$utid]['ut_disabled'])) {
        $messages[] = array('warning', 'Choisir un type d\'usager actif comme type par défaut.');
    } else {
        mysqli_query($db, "INSERT INTO obs_config (config_param, config_value) VALUES ('vigilo_usertype_default', '" . $utid . "')
                           ON DUPLICATE KEY UPDATE config_value = '" . $utid . "'");
        audit_log('usertype_default', 'usertype:' . $utid, array('name' => $types[$utid]['ut_name']));
        $messages[] = array('success', 'Type d\'usager par défaut : <strong>' . h($types[$utid]['ut_name']) . '</strong>.');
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
$default_query = mysqli_query($db, "SELECT config_value FROM obs_config WHERE config_param = 'vigilo_usertype_default' LIMIT 1");
$default_row   = $default_query ? mysqli_fetch_array($default_query) : null;
$default_ut    = $default_row && is_numeric($default_row['config_value']) ? intval($default_row['config_value']) : 0;
?>
<p class="text-body-secondary small">
  Le type d'usager précise quel profil de déplacement est concerné par une observation (piéton, cycliste…). Une
  observation peut en porter plusieurs, et la saisie est obligatoire dans l'application (le champ est masqué et attribué
  d'office quand un seul type est actif). L'application web lit la liste de l'instance (<code>get_usertypes.php</code>) ;
  les applications qui ne la lisent pas encore n'affichent pas le champ.
</p>

<div class="card shadow-sm mb-4">
  <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span class="fw-semibold"><i class="bi bi-person-walking"></i> Types d'usager</span>
    <button class="btn btn-sm btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#usertypeModal" data-title="Ajouter un type d'usager"
            data-fill="<?= h(json_encode(array('ut_id' => 0, 'ut_name' => '', 'ut_name_en' => '', 'ut_order' => 0, 'ut_active' => 1))) ?>"><i class="bi bi-plus-lg"></i> Ajouter un type</button>
  </div>
  <div class="table-responsive">
    <table class="table table-hover align-middle table-admin table-stack-md mb-0">
      <thead><tr><th scope="col" class="d-none d-sm-table-cell">N°</th><th scope="col">Nom</th><th scope="col" class="d-none d-lg-table-cell">Nom (anglais)</th><th scope="col" class="d-none d-md-table-cell">Ordre</th><th scope="col" class="d-none d-md-table-cell">Observations</th><th scope="col">État</th><th scope="col"></th></tr></thead>
      <tbody>
      <?php foreach ($types as $utid => $row) {
          $fill = array('ut_id' => intval($utid), 'ut_name' => (string) $row['ut_name'], 'ut_name_en' => (string) $row['ut_name_en'],
                        'ut_order' => intval($row['ut_order']), 'ut_active' => $row['ut_disabled'] ? 0 : 1); ?>
        <tr<?= $row['ut_disabled'] ? ' class="text-body-secondary"' : '' ?>>
          <td class="d-none d-sm-table-cell"><?= intval($utid) ?></td>
          <td><?= h($row['ut_name']) ?><?= $row['ut_custom'] ? '' : ' <span class="badge text-bg-light">national</span>' ?></td>
          <td class="d-none d-lg-table-cell"><?= h($row['ut_name_en']) ?></td>
          <td class="d-none d-md-table-cell"><?= intval($row['ut_order']) ?></td>
          <td class="d-none d-md-table-cell"><?= isset($counts[$utid]) ? intval($counts[$utid]) : 0 ?></td>
          <td><?= $row['ut_disabled'] ? '<span class="badge text-bg-warning">Désactivé</span>' : '<span class="badge text-bg-success">Actif</span>' ?></td>
          <td class="text-end text-nowrap">
            <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#usertypeModal"
                    data-title="Modifier le type n° <?= intval($utid) ?>" data-fill="<?= h(json_encode($fill)) ?>"><i class="bi bi-pencil"></i><span class="d-none d-lg-inline"> Modifier</span></button>
            <?php if ($row['ut_disabled']) { ?>
              <a class="btn btn-sm btn-outline-success" href="<?= h($self_url) ?>&amp;action=enable&amp;utid=<?= intval($utid) ?><?= h(csrf_query()) ?>">Réactiver</a>
            <?php } else { ?>
              <a class="btn btn-sm btn-outline-warning" href="<?= h($self_url) ?>&amp;action=disable&amp;utid=<?= intval($utid) ?><?= h(csrf_query()) ?>">Désactiver</a>
            <?php } ?>
            <?php if ($row['ut_custom']) { ?>
              <button class="btn btn-sm btn-outline-danger" type="button" data-bs-toggle="modal" data-bs-target="#usertypeDeleteModal" title="Supprimer"
                      data-title="Supprimer le type « <?= h($row['ut_name']) ?> »"
                      data-fill="<?= h(json_encode(array('ut_id' => intval($utid), 'obs_count' => isset($counts[$utid]) ? intval($counts[$utid]) : 0))) ?>"><i class="bi bi-trash"></i><span class="visually-hidden">Supprimer</span></button>
            <?php } ?>
          </td>
        </tr>
      <?php } ?>
      </tbody>
    </table>
  </div>
  <div class="card-body small text-body-secondary">
    Les types propres à l'instance sont numérotés à partir de <?= VIGILO_CUSTOM_USERTYPE_FIRST_ID ?>. Désactiver un type le
    retire des applications (les observations existantes le conservent). Il faut toujours au moins un type actif.
  </div>
</div>

<div class="card shadow-sm mb-4">
  <div class="card-header fw-semibold"><i class="bi bi-gear"></i> Type par défaut</div>
  <form method="POST" action="<?= h($self_url) ?>" class="card-body">
    <?= csrf_field() ?>
    <input type="hidden" name="usertype_default_save" value="1" />
    <p class="small text-body-secondary">Type attribué aux observations reçues d'anciennes applications qui n'envoient pas encore le champ.</p>
    <div class="d-flex flex-wrap gap-2 align-items-end">
      <div>
        <label class="form-label" for="ut_default">Type par défaut</label>
        <select class="form-select" id="ut_default" name="ut_default">
          <?php foreach ($types as $utid => $row) {
              if (!empty($row['ut_disabled'])) { continue; } ?>
          <option value="<?= intval($utid) ?>"<?= $utid === $default_ut ? ' selected' : '' ?>><?= h($row['ut_name']) ?></option>
          <?php } ?>
        </select>
      </div>
      <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Enregistrer</button>
    </div>
  </form>
</div>

<div class="modal fade" id="usertypeModal" tabindex="-1" aria-labelledby="usertypeModalTitle" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" method="POST" action="<?= h($self_url) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="usertype_save" value="1" />
      <input type="hidden" name="ut_id" value="0" />
      <div class="modal-header">
        <h2 class="modal-title h5" id="usertypeModalTitle">Type d'usager</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
      </div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label" for="ut_name">Nom</label>
          <input class="form-control" id="ut_name" name="ut_name" maxlength="100" required />
        </div>
        <div class="mb-3">
          <label class="form-label" for="ut_name_en">Nom en anglais <span class="text-body-secondary small">(facultatif)</span></label>
          <input class="form-control" id="ut_name_en" name="ut_name_en" maxlength="100" />
        </div>
        <div class="mb-3">
          <label class="form-label" for="ut_order">Ordre d'affichage</label>
          <input class="form-control" type="number" id="ut_order" name="ut_order" value="0" />
        </div>
        <div class="form-check">
          <input class="form-check-input" type="checkbox" id="ut_active" name="ut_active" value="1" />
          <label class="form-check-label" for="ut_active">Actif (proposé dans les applications)</label>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annuler</button>
        <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Enregistrer</button>
      </div>
    </form>
  </div>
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
<script>
  (function () {
    var form = document.querySelector('#usertypeDeleteModal form');
    if (!form) { return; }
    form.addEventListener('vigilo:filled', function (event) {
      var count = form.querySelector('[data-obs-count]');
      if (count) { count.textContent = (event.detail && event.detail.obs_count) || 0; }
    });
  })();
</script>
<?php if ($reopen !== null) { ?>
<div hidden data-reopen-modal="#usertypeModal" data-title="<?= $reopen['ut_id'] ? 'Modifier le type n° ' . intval($reopen['ut_id']) : 'Ajouter un type d\'usager' ?>" data-fill="<?= h(json_encode($reopen)) ?>"></div>
<?php } ?>
