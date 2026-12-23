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

/*
 * Categories of the instance: the national ones (vigilo-conf) can be disabled for this
 * instance, and the instance can add its own (ids from 1000, never used by vigilo-conf).
 * The applications read the result with get_categories.php.
 */
define('VIGILO_CUSTOM_CATEGORY_FIRST_ID', 1000);

$messages = array();
$reopen   = null;
$self_url = '?page=' . urlencode($page_name);

if (!function_exists('category_color')) {
    /* A CSS color name or #rrggbb, nothing else (used in a style attribute) */
    function category_color($value)
    {
        $value = strtolower(trim((string) $value));
        return preg_match('/^(#[0-9a-f]{6}|[a-z]{3,20})$/', $value) ? $value : '#9e9e9e';
    }
}

/* Human label for an estimated-end-date default (#383) */
if (!function_exists('enddate_label')) {
    function enddate_label($mode, $days)
    {
        if ($mode === 'obs') {
            return 'Date d\'observation + ' . intval($days) . ' jour(s)';
        }
        if ($mode === 'pub') {
            return 'Date de publication + ' . intval($days) . ' jour(s)';
        }
        return 'Aucune';
    }
}

/* data-fill for the end-date modal from an obs_categories row (or null) */
if (!function_exists('category_enddate_fill')) {
    function category_enddate_fill($catid, $row)
    {
        $mode = (is_array($row) && isset($row['cat_enddate_mode']) && in_array($row['cat_enddate_mode'], array('obs', 'pub'), true)) ? $row['cat_enddate_mode'] : 'none';
        $days = (is_array($row) && isset($row['cat_enddate_days'])) ? intval($row['cat_enddate_days']) : 0;
        return array('cat_id' => intval($catid), 'enddate_mode' => $mode, 'enddate_days' => $days);
    }
}

$national = array();
foreach (getNationalCategoriesList() as $category) {
    if (is_array($category) && isset($category['catid'])) {
        $national[intval($category['catid'])] = $category;
    }
}
$local = array();
$query = mysqli_query($db, "SELECT * FROM obs_categories ORDER BY cat_id");
while ($query && ($row = mysqli_fetch_assoc($query))) {
    $local[intval($row['cat_id'])] = $row;
}

/* Disable / enable a national category for this instance */
if (isset($_GET['action']) && in_array($_GET['action'], array('disable', 'enable'), true) && isset($_GET['catid'])) {
    $catid = intval($_GET['catid']);
    if (!isset($national[$catid])) {
        $messages[] = array('warning', 'Catégorie nationale <strong>#' . $catid . '</strong> introuvable.');
    } else {
        $disabled = $_GET['action'] == 'disable' ? 1 : 0;
        mysqli_query($db, "INSERT INTO obs_categories (cat_id, cat_custom, cat_disabled) VALUES (" . $catid . ", 0, " . $disabled . ")
                           ON DUPLICATE KEY UPDATE cat_disabled = " . $disabled);
        audit_log($disabled ? 'category_disable' : 'category_enable', 'category:' . $catid, array('name' => $national[$catid]['catname']));
        $messages[] = array('success', 'Catégorie <strong>' . h($national[$catid]['catname']) . '</strong> ' . ($disabled ? 'désactivée' : 'réactivée') . ' pour cette instance.');
        $local[$catid] = array('cat_id' => $catid, 'cat_custom' => 0, 'cat_disabled' => $disabled);
    }
}

/*
 * Delete a category of the instance. Its observations are first moved to another category
 * (obs_action=move, target_catid) or deleted with their photos (obs_action=delete).
 */
if (isset($_POST['category_delete'])) {
    $catid   = isset($_POST['cat_id']) ? intval($_POST['cat_id']) : 0;
    $mode    = isset($_POST['obs_action']) && in_array($_POST['obs_action'], array('move', 'delete'), true) ? $_POST['obs_action'] : '';
    $target  = isset($_POST['target_catid']) ? intval($_POST['target_catid']) : 0;
    $targets = array();
    foreach (getCategoriesList() as $category) {
        if (isset($category['catid']) && empty($category['catdisable'])) {
            $targets[intval($category['catid'])] = (string) $category['catname'];
        }
    }
    $obs   = array();
    $query = mysqli_query($db, "SELECT obs_id, obs_token FROM obs_list WHERE obs_categorie = " . $catid);
    while ($query && ($row = mysqli_fetch_assoc($query))) {
        $obs[intval($row['obs_id'])] = (string) $row['obs_token'];
    }
    if (!isset($local[$catid]) || !$local[$catid]['cat_custom']) {
        $messages[] = array('warning', 'Catégorie <strong>#' . $catid . '</strong> introuvable.');
    } elseif (count($obs) > 0 && $mode === '') {
        $messages[] = array('warning', 'La catégorie <strong>' . h($local[$catid]['cat_name']) . '</strong> est utilisée par ' . count($obs) . ' observation(s) : choisir de les déplacer ou de les supprimer.');
    } elseif (count($obs) > 0 && $mode === 'move' && ($target == $catid || !isset($targets[$target]))) {
        $messages[] = array('warning', 'Choisir une catégorie active vers laquelle déplacer les observations.');
    } else {
        $details = array('name' => $local[$catid]['cat_name'], 'observations' => count($obs));
        if (count($obs) > 0 && $mode === 'move') {
            mysqli_query($db, "UPDATE obs_list SET obs_categorie = " . $target . " WHERE obs_categorie = " . $catid);
            foreach ($obs as $token) {
                delete_token_cache($token);
            }
            $details['moved_to'] = $target;
        } elseif (count($obs) > 0) {
            foreach ($obs as $obsid => $token) {
                deleteObs($obsid);
                audit_log('observation_delete', $token, array('obs_id' => $obsid, 'category' => $catid));
            }
            $details['deleted_observations'] = array_values($obs);
        }
        if (mysqli_query($db, "DELETE FROM obs_categories WHERE cat_id = " . $catid . " AND cat_custom = 1")) {
            audit_log('category_delete', 'category:' . $catid, $details);
            $done = '';
            if (isset($details['moved_to'])) {
                $done = ' ; ' . count($obs) . ' observation(s) déplacée(s) vers <strong>' . h($targets[$target]) . '</strong>';
            } elseif (isset($details['deleted_observations'])) {
                $done = ' ; ' . count($obs) . ' observation(s) supprimée(s)';
            }
            $messages[] = array('success', 'Catégorie <strong>' . h($local[$catid]['cat_name']) . '</strong> supprimée' . $done . '.');
            unset($local[$catid]);
        }
    }
}

/* Create / update a category of the instance */
if (isset($_POST['category_save'])) {
    $catid = isset($_POST['cat_id']) ? intval($_POST['cat_id']) : 0;
    $name  = trim(isset($_POST['cat_name']) ? (string) $_POST['cat_name'] : '');
    $name_en = trim(isset($_POST['cat_name_en']) ? (string) $_POST['cat_name_en'] : '');
    $color = category_color(isset($_POST['cat_color']) ? $_POST['cat_color'] : '');
    $resolvable = !empty($_POST['cat_resolvable']) ? 1 : 0;
    $disabled   = empty($_POST['cat_active']) ? 1 : 0;
    if ($name === '' || mb_strlen($name) > 100 || mb_strlen($name_en) > 100) {
        $messages[] = array('danger', 'Le nom est obligatoire (100 caractères au plus).');
        $reopen = array('cat_id' => $catid, 'cat_name' => $name, 'cat_name_en' => $name_en, 'cat_color' => preg_match('/^#[0-9a-f]{6}$/', $color) ? $color : '#9e9e9e',
                        'cat_resolvable' => $resolvable, 'cat_active' => !$disabled);
    } else {
        $values = "'" . mysqli_real_escape_string($db, $name) . "', '" . mysqli_real_escape_string($db, $name_en) . "', '"
                . mysqli_real_escape_string($db, $color) . "', " . $resolvable . ", " . $disabled;
        if ($catid > 0) {
            if (!isset($local[$catid]) || !$local[$catid]['cat_custom']) {
                $messages[] = array('warning', 'Catégorie <strong>#' . $catid . '</strong> introuvable.');
            } elseif (mysqli_query($db, "UPDATE obs_categories SET cat_name = '" . mysqli_real_escape_string($db, $name) . "', cat_name_en = '"
                       . mysqli_real_escape_string($db, $name_en) . "', cat_color = '" . mysqli_real_escape_string($db, $color) . "', cat_resolvable = "
                       . $resolvable . ", cat_disabled = " . $disabled . " WHERE cat_id = " . $catid . " AND cat_custom = 1")) {
                audit_log('category_edit', 'category:' . $catid, array('name' => $name, 'active' => !$disabled));
                $messages[] = array('success', 'Catégorie <strong>' . h($name) . '</strong> enregistrée.');
            }
        } else {
            $next  = VIGILO_CUSTOM_CATEGORY_FIRST_ID;
            $query = mysqli_query($db, "SELECT MAX(cat_id) FROM obs_categories WHERE cat_custom = 1");
            $max   = $query ? intval(mysqli_fetch_array($query)[0]) : 0;
            $catid = max($next, $max + 1);
            if (mysqli_query($db, "INSERT INTO obs_categories (cat_id, cat_custom, cat_name, cat_name_en, cat_color, cat_resolvable, cat_disabled)
                                   VALUES (" . $catid . ", 1, " . $values . ")")) {
                audit_log('category_create', 'category:' . $catid, array('name' => $name));
                $messages[] = array('success', 'Catégorie <strong>' . h($name) . '</strong> ajoutée (n° ' . $catid . ').');
            } else {
                $messages[] = array('danger', 'Impossible d\'ajouter la catégorie.');
            }
        }
    }
    $local = array();
    $query = mysqli_query($db, "SELECT * FROM obs_categories ORDER BY cat_id");
    while ($query && ($row = mysqli_fetch_assoc($query))) {
        $local[intval($row['cat_id'])] = $row;
    }
}

/* Per-category default for the estimated end date (#383) */
if (isset($_POST['category_enddate_save'])) {
    $catid = isset($_POST['cat_id']) ? intval($_POST['cat_id']) : 0;
    $mode  = (isset($_POST['enddate_mode']) && in_array($_POST['enddate_mode'], array('none', 'obs', 'pub'), true)) ? $_POST['enddate_mode'] : 'none';
    $days  = isset($_POST['enddate_days']) && is_numeric($_POST['enddate_days']) ? max(0, min(36500, intval($_POST['enddate_days']))) : 0;
    if ($mode === 'none') {
        $days = 0;
    }
    $all_categories = array();
    foreach (getCategoriesList() as $category) {
        if (isset($category['catid'])) {
            $all_categories[intval($category['catid'])] = (string) $category['catname'];
        }
    }
    if (!isset($all_categories[$catid])) {
        $messages[] = array('warning', 'Catégorie <strong>#' . $catid . '</strong> introuvable.');
    } elseif ($mode !== 'none' && $days <= 0) {
        $messages[] = array('danger', 'Indiquer un délai (en jours) supérieur à 0.');
    } else {
        // Upsert the override row (national categories have no row until configured here)
        mysqli_query($db, "INSERT INTO obs_categories (cat_id, cat_custom, cat_disabled, cat_enddate_mode, cat_enddate_days)
                           VALUES (" . $catid . ", 0, 0, '" . mysqli_real_escape_string($db, $mode) . "', " . $days . ")
                           ON DUPLICATE KEY UPDATE cat_enddate_mode = '" . mysqli_real_escape_string($db, $mode) . "', cat_enddate_days = " . $days);
        audit_log('category_enddate', 'category:' . $catid, array('mode' => $mode, 'days' => $days));
        $messages[] = array('success', 'Date de fin par défaut de <strong>' . h($all_categories[$catid]) . '</strong> enregistrée.');
    }
    $local = array();
    $query = mysqli_query($db, "SELECT * FROM obs_categories ORDER BY cat_id");
    while ($query && ($row = mysqli_fetch_assoc($query))) {
        $local[intval($row['cat_id'])] = $row;
    }
}

/* Allowed user types of a category of the instance (#382, since 0.0.43): list of ut_id, none = all */
if (isset($_POST['category_usertypes_save'])) {
    $catid = isset($_POST['cat_id']) ? intval($_POST['cat_id']) : 0;
    $active_ut = usertype_active_ids($db);
    $chosen    = array();
    if (isset($_POST['cat_usertypes']) && is_array($_POST['cat_usertypes'])) {
        foreach ($_POST['cat_usertypes'] as $v) {
            if (is_numeric($v) && in_array(intval($v), $active_ut, true)) {
                $chosen[intval($v)] = true;
            }
        }
    }
    if (!isset($local[$catid]) || !$local[$catid]['cat_custom']) {
        $messages[] = array('warning', 'Catégorie <strong>#' . $catid . '</strong> introuvable (seules les catégories de l\'instance ont des types réglables ici ; les catégories nationales se règlent dans vigilo-conf).');
    } else {
        mysqli_query($db, "DELETE FROM obs_category_usertypes WHERE cat_id = " . $catid);
        foreach (array_keys($chosen) as $utid) {
            mysqli_query($db, "INSERT IGNORE INTO obs_category_usertypes (cat_id, ut_id) VALUES (" . $catid . ", " . intval($utid) . ")");
        }
        audit_log('category_usertypes', 'category:' . $catid, array('usertypes' => array_keys($chosen)));
        $messages[] = array('success', 'Types d\'usager de <strong>' . h($local[$catid]['cat_name']) . '</strong> enregistrés (' . (count($chosen) > 0 ? count($chosen) . ' type(s)' : 'tous') . ').');
    }
}

foreach ($messages as $message) {
    // Messages are built above from escaped / integer values only
    echo '<div class="alert alert-' . h($message[0]) . '" role="alert">' . $message[1] . '</div>';
}

$counts = array();
$query  = mysqli_query($db, "SELECT obs_categorie, COUNT(*) AS nb FROM obs_list GROUP BY obs_categorie");
while ($query && ($row = mysqli_fetch_assoc($query))) {
    $counts[intval($row['obs_categorie'])] = intval($row['nb']);
}
$custom = array_filter($local, function ($row) { return (bool) $row['cat_custom']; });

// Active user types (for the per-category restriction modal) and the current restriction of each category
$active_usertypes = array();
foreach (getUsertypesList() as $ut) {
    if (empty($ut['utdisable'])) {
        $active_usertypes[intval($ut['utid'])] = (string) $ut['utname'];
    }
}
$cat_usertypes = array();
$query = mysqli_query($db, "SELECT cat_id, ut_id FROM obs_category_usertypes ORDER BY cat_id, ut_id");
while ($query && ($row = mysqli_fetch_assoc($query))) {
    $cat_usertypes[intval($row['cat_id'])][] = intval($row['ut_id']);
}
?>
<p class="text-body-secondary small">
  Les catégories nationales sont communes à toutes les instances (<a href="https://github.com/jesuisundesdeux/vigilo-conf/blob/main/main/categorielist.json" target="_blank" rel="noopener noreferrer">vigilo-conf</a>).
  Cette instance peut en désactiver (elles ne sont plus proposées dans l'application, les observations existantes gardent
  leur catégorie) et ajouter les siennes. L'application web lit la liste de l'instance (<code>get_categories.php</code>) ;
  les applications qui ne la lisent pas encore continuent d'utiliser la liste nationale.
</p>

<div class="card shadow-sm mb-4">
  <div class="card-header fw-semibold"><i class="bi bi-globe-europe-africa"></i> Catégories nationales</div>
  <?php if (empty($national)) { ?>
    <div class="card-body"><p class="text-body-secondary mb-0">Liste nationale indisponible (GitHub injoignable) : réessayer plus tard.</p></div>
  <?php } else { ?>
  <div class="table-responsive">
    <table class="table table-hover align-middle table-admin table-stack-md mb-0">
      <thead><tr><th scope="col" class="d-none d-sm-table-cell">N°</th><th scope="col">Nom</th><th scope="col" class="d-none d-md-table-cell">Résolvable</th><th scope="col" class="d-none d-md-table-cell">Observations</th><th scope="col">État</th><th scope="col"></th></tr></thead>
      <tbody>
      <?php foreach ($national as $catid => $category) {
          $national_off = !empty($category['catdisable']);
          $local_off    = isset($local[$catid]) && !$local[$catid]['cat_custom'] && $local[$catid]['cat_disabled']; ?>
        <tr<?= ($national_off || $local_off) ? ' class="text-body-secondary"' : '' ?>>
          <td class="d-none d-sm-table-cell"><?= intval($catid) ?></td>
          <td><span class="d-inline-block rounded-circle me-2 align-middle" style="width: .8rem; height: .8rem; background: <?= h(category_color(isset($category['catcolor']) ? $category['catcolor'] : '')) ?>;"></span><?= h($category['catname']) ?></td>
          <td class="d-none d-md-table-cell"><?= !empty($category['catresolvable']) ? 'oui' : 'non' ?></td>
          <td class="d-none d-md-table-cell"><?= isset($counts[$catid]) ? intval($counts[$catid]) : 0 ?></td>
          <td>
            <?php if ($national_off) { ?><span class="badge text-bg-secondary">Désactivée nationalement</span>
            <?php } elseif ($local_off) { ?><span class="badge text-bg-warning">Désactivée sur l'instance</span>
            <?php } else { ?><span class="badge text-bg-success">Active</span><?php } ?>
          </td>
          <td class="text-end text-nowrap">
            <?php if (!$national_off && !$local_off) {
                $ed = category_enddate_fill($catid, isset($local[$catid]) ? $local[$catid] : null); ?>
              <button class="btn btn-sm <?= $ed['enddate_mode'] === 'none' ? 'btn-outline-secondary' : 'btn-outline-primary' ?>" type="button"
                      data-bs-toggle="modal" data-bs-target="#categoryEnddateModal" title="Date de fin estimée par défaut : <?= h(enddate_label($ed['enddate_mode'], $ed['enddate_days'])) ?>"
                      data-title="Date de fin par défaut — <?= h($category['catname']) ?>" data-fill="<?= h(json_encode($ed)) ?>"><i class="bi bi-calendar-check"></i><span class="d-none d-lg-inline"> <?= $ed['enddate_mode'] === 'none' ? 'Date de fin' : h(enddate_label($ed['enddate_mode'], $ed['enddate_days'])) ?></span></button>
              <a class="btn btn-sm btn-outline-warning" href="<?= h($self_url) ?>&amp;action=disable&amp;catid=<?= intval($catid) ?><?= h(csrf_query()) ?>">Désactiver</a>
            <?php } elseif ($local_off) { ?>
              <a class="btn btn-sm btn-outline-success" href="<?= h($self_url) ?>&amp;action=enable&amp;catid=<?= intval($catid) ?><?= h(csrf_query()) ?>">Réactiver</a>
            <?php } ?>
          </td>
        </tr>
      <?php } ?>
      </tbody>
    </table>
  </div>
  <?php } ?>
</div>

<div class="card shadow-sm mb-4">
  <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <span class="fw-semibold"><i class="bi bi-tags"></i> Catégories de l'instance</span>
    <button class="btn btn-sm btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#categoryModal" data-title="Ajouter une catégorie"
            data-fill="<?= h(json_encode(array('cat_id' => 0, 'cat_name' => '', 'cat_name_en' => '', 'cat_color' => '#e67e22', 'cat_resolvable' => 1, 'cat_active' => 1))) ?>"><i class="bi bi-plus-lg"></i> Ajouter une catégorie</button>
  </div>
  <?php if (empty($custom)) { ?>
    <div class="card-body"><p class="text-body-secondary mb-0">Aucune catégorie propre à cette instance.</p></div>
  <?php } else { ?>
  <div class="table-responsive">
    <table class="table table-hover align-middle table-admin table-stack-md mb-0">
      <thead><tr><th scope="col" class="d-none d-sm-table-cell">N°</th><th scope="col">Nom</th><th scope="col" class="d-none d-lg-table-cell">Nom (anglais)</th><th scope="col" class="d-none d-md-table-cell">Résolvable</th><th scope="col" class="d-none d-md-table-cell">Observations</th><th scope="col">État</th><th scope="col"></th></tr></thead>
      <tbody>
      <?php foreach ($custom as $catid => $row) {
          $color = category_color($row['cat_color']);
          $fill  = array('cat_id' => intval($catid), 'cat_name' => (string) $row['cat_name'], 'cat_name_en' => (string) $row['cat_name_en'],
                         'cat_color' => preg_match('/^#[0-9a-f]{6}$/', $color) ? $color : '#9e9e9e', 'cat_resolvable' => intval($row['cat_resolvable']),
                         'cat_active' => $row['cat_disabled'] ? 0 : 1); ?>
        <tr<?= $row['cat_disabled'] ? ' class="text-body-secondary"' : '' ?>>
          <td class="d-none d-sm-table-cell"><?= intval($catid) ?></td>
          <td><span class="d-inline-block rounded-circle me-2 align-middle" style="width: .8rem; height: .8rem; background: <?= h($color) ?>;"></span><?= h($row['cat_name']) ?></td>
          <td class="d-none d-lg-table-cell"><?= h($row['cat_name_en']) ?></td>
          <td class="d-none d-md-table-cell"><?= $row['cat_resolvable'] ? 'oui' : 'non' ?></td>
          <td class="d-none d-md-table-cell"><?= isset($counts[$catid]) ? intval($counts[$catid]) : 0 ?></td>
          <td><?= $row['cat_disabled'] ? '<span class="badge text-bg-warning">Désactivée</span>' : '<span class="badge text-bg-success">Active</span>' ?></td>
          <td class="text-end text-nowrap">
            <?php if (!$row['cat_disabled']) {
                $ed     = category_enddate_fill($catid, $row);
                $ut_sel = isset($cat_usertypes[$catid]) ? $cat_usertypes[$catid] : array(); ?>
              <button class="btn btn-sm <?= $ed['enddate_mode'] === 'none' ? 'btn-outline-secondary' : 'btn-outline-primary' ?>" type="button"
                      data-bs-toggle="modal" data-bs-target="#categoryEnddateModal" title="Date de fin estimée par défaut : <?= h(enddate_label($ed['enddate_mode'], $ed['enddate_days'])) ?>"
                      data-title="Date de fin par défaut — <?= h($row['cat_name']) ?>" data-fill="<?= h(json_encode($ed)) ?>"><i class="bi bi-calendar-check"></i><span class="visually-hidden">Date de fin estimée</span></button>
              <button class="btn btn-sm <?= count($ut_sel) > 0 ? 'btn-outline-primary' : 'btn-outline-secondary' ?>" type="button"
                      data-bs-toggle="modal" data-bs-target="#categoryUsertypesModal" title="Types d'usager concernés<?= count($ut_sel) > 0 ? ' : ' . intval(count($ut_sel)) . ' sélectionné(s)' : ' : tous' ?>"
                      data-title="Types d'usager — <?= h($row['cat_name']) ?>" data-fill="<?= h(json_encode(array('cat_id' => intval($catid), 'ut_selected' => array_values($ut_sel)))) ?>"><i class="bi bi-person-walking"></i><span class="visually-hidden">Types d'usager</span></button>
            <?php } ?>
            <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="modal" data-bs-target="#categoryModal"
                    data-title="Modifier la catégorie n° <?= intval($catid) ?>" data-fill="<?= h(json_encode($fill)) ?>"><i class="bi bi-pencil"></i><span class="d-none d-lg-inline"> Modifier</span></button>
            <button class="btn btn-sm btn-outline-danger" type="button" data-bs-toggle="modal" data-bs-target="#categoryDeleteModal" title="Supprimer"
                    data-title="Supprimer la catégorie « <?= h($row['cat_name']) ?> »"
                    data-fill="<?= h(json_encode(array('cat_id' => intval($catid), 'obs_count' => isset($counts[$catid]) ? intval($counts[$catid]) : 0, 'obs_action' => 'move', 'target_catid' => ''))) ?>"><i class="bi bi-trash"></i><span class="visually-hidden">Supprimer</span></button>
          </td>
        </tr>
      <?php } ?>
      </tbody>
    </table>
  </div>
  <?php } ?>
  <div class="card-body small text-body-secondary">
    Les catégories de l'instance sont numérotées à partir de <?= VIGILO_CUSTOM_CATEGORY_FIRST_ID ?> (numéros jamais utilisés par la liste nationale).
    « Résolvable » : les citoyens peuvent déclarer l'observation résolue. À la suppression d'une catégorie utilisée, ses
    observations sont déplacées vers une autre catégorie ou supprimées ; pour seulement ne plus la proposer, la désactiver.
    Une catégorie utile à d'autres instances peut être proposée dans la liste nationale par une pull request sur
    <a href="https://github.com/jesuisundesdeux/vigilo-conf/blob/main/main/categorielist.json" target="_blank" rel="noopener noreferrer">vigilo-conf</a>.
  </div>
</div>

<div class="modal fade" id="categoryEnddateModal" tabindex="-1" aria-labelledby="categoryEnddateModalTitle" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" method="POST" action="<?= h($self_url) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="category_enddate_save" value="1" />
      <input type="hidden" name="cat_id" value="0" />
      <div class="modal-header">
        <h2 class="modal-title h5" id="categoryEnddateModalTitle">Date de fin par défaut</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
      </div>
      <div class="modal-body">
        <p class="small text-body-secondary">
          Quand une observation est créée sans date de fin, cette valeur par défaut s'applique selon sa catégorie :
          aucune, un délai à partir de la date d'observation, ou à partir de la date de publication (appliqué à
          l'approbation). Dans l'éditeur web, le champ « date de fin » est masqué si aucune catégorie n'a de date par
          défaut ; sinon il est pré-rempli pour les catégories qui en ont une, et grisé pour les autres. L'administrateur
          peut toujours saisir ou corriger la date d'une observation.
        </p>
        <div class="mb-3">
          <label class="form-label" for="enddate_mode">Mode</label>
          <select class="form-select" id="enddate_mode" name="enddate_mode">
            <option value="none">Aucune date par défaut</option>
            <option value="obs">Délai après la date d'observation</option>
            <option value="pub">Délai après la date de publication</option>
          </select>
        </div>
        <div class="mb-3" data-enddate-days>
          <label class="form-label" for="enddate_days">Délai (jours)</label>
          <input class="form-control" type="number" min="0" max="36500" id="enddate_days" name="enddate_days" value="0" />
          <div class="form-text">Exemple : 180 pour environ 6 mois.</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annuler</button>
        <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Enregistrer</button>
      </div>
    </form>
  </div>
</div>
<script nonce="<?= h(csp_nonce()) ?>">
  (function () {
    var form = document.querySelector('#categoryEnddateModal form');
    if (!form) { return; }
    var mode = form.querySelector('[name="enddate_mode"]');
    var days = form.querySelector('[data-enddate-days]');
    function sync() {
      var show = mode.value !== 'none';
      days.hidden = !show;
      days.querySelectorAll('input').forEach(function (el) { el.disabled = !show; });
    }
    mode.addEventListener('change', sync);
    form.addEventListener('vigilo:filled', sync);
    sync();
  })();
</script>

<div class="modal fade" id="categoryUsertypesModal" tabindex="-1" aria-labelledby="categoryUsertypesModalTitle" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" method="POST" action="<?= h($self_url) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="category_usertypes_save" value="1" />
      <input type="hidden" name="cat_id" value="0" />
      <div class="modal-header">
        <h2 class="modal-title h5" id="categoryUsertypesModalTitle">Types d'usager concernés</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
      </div>
      <div class="modal-body">
        <p class="small text-body-secondary">
          Cochez les types d'usager concernés par cette catégorie. Si aucun n'est coché, <strong>tous</strong> les types
          sont proposés. Dans l'application, le choix de la catégorie met à jour la liste des types ; l'API refuse un
          type non autorisé. Les catégories nationales se règlent dans vigilo-conf (<code>catusertypes</code>).
        </p>
        <?php if (empty($active_usertypes)) { ?>
          <p class="text-body-secondary mb-0">Aucun type d'usager actif.</p>
        <?php } else { foreach ($active_usertypes as $utid => $utname) { ?>
          <div class="form-check">
            <input class="form-check-input" type="checkbox" name="cat_usertypes[]" value="<?= intval($utid) ?>" id="cat_ut_<?= intval($utid) ?>" data-cat-usertype="<?= intval($utid) ?>" />
            <label class="form-check-label" for="cat_ut_<?= intval($utid) ?>"><?= h($utname) ?></label>
          </div>
        <?php } } ?>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annuler</button>
        <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Enregistrer</button>
      </div>
    </form>
  </div>
</div>
<script nonce="<?= h(csp_nonce()) ?>">
  (function () {
    var form = document.querySelector('#categoryUsertypesModal form');
    if (!form) { return; }
    form.addEventListener('vigilo:filled', function (event) {
      var selected = (event.detail && event.detail.ut_selected) || [];
      form.querySelectorAll('[data-cat-usertype]').forEach(function (el) {
        el.checked = selected.map(String).indexOf(el.getAttribute('data-cat-usertype')) >= 0;
      });
    });
  })();
</script>

<div class="modal fade" id="categoryModal" tabindex="-1" aria-labelledby="categoryModalTitle" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" method="POST" action="<?= h($self_url) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="category_save" value="1" />
      <input type="hidden" name="cat_id" value="0" />
      <div class="modal-header">
        <h2 class="modal-title h5" id="categoryModalTitle">Catégorie</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
      </div>
      <div class="modal-body">
        <div class="alert alert-info small py-2" role="note">
          <i class="bi bi-share"></i> Cette catégorie pourrait servir à d'autres instances ? Proposez-la aussi dans la
          liste nationale en ouvrant une pull request sur
          <a href="https://github.com/jesuisundesdeux/vigilo-conf/blob/main/main/categorielist.json" target="_blank" rel="noopener noreferrer">vigilo-conf (<code>main/categorielist.json</code>)</a> :
          elle sera alors proposée par toutes les instances et comptée dans les statistiques communes.
        </div>
        <div class="mb-3">
          <label class="form-label" for="cat_name">Nom</label>
          <input class="form-control" id="cat_name" name="cat_name" maxlength="100" required />
        </div>
        <div class="mb-3">
          <label class="form-label" for="cat_name_en">Nom en anglais <span class="text-body-secondary small">(facultatif)</span></label>
          <input class="form-control" id="cat_name_en" name="cat_name_en" maxlength="100" />
        </div>
        <div class="mb-3">
          <label class="form-label" for="cat_color">Couleur</label>
          <input class="form-control form-control-color" type="color" id="cat_color" name="cat_color" value="#e67e22" />
        </div>
        <div class="form-check">
          <input class="form-check-input" type="checkbox" id="cat_resolvable" name="cat_resolvable" value="1" />
          <label class="form-check-label" for="cat_resolvable">Résolvable (les citoyens peuvent déclarer l'observation résolue)</label>
        </div>
        <div class="form-check">
          <input class="form-check-input" type="checkbox" id="cat_active" name="cat_active" value="1" />
          <label class="form-check-label" for="cat_active">Active (proposée dans les applications)</label>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annuler</button>
        <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg"></i> Enregistrer</button>
      </div>
    </form>
  </div>
</div>
<div class="modal fade" id="categoryDeleteModal" tabindex="-1" aria-labelledby="categoryDeleteModalTitle" aria-hidden="true">
  <div class="modal-dialog">
    <form class="modal-content" method="POST" action="<?= h($self_url) ?>" data-category-delete>
      <?= csrf_field() ?>
      <input type="hidden" name="category_delete" value="1" />
      <input type="hidden" name="cat_id" value="0" />
      <input type="hidden" name="obs_count" value="0" />
      <div class="modal-header">
        <h2 class="modal-title h5" id="categoryDeleteModalTitle">Supprimer la catégorie</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
      </div>
      <div class="modal-body">
        <p data-when-unused>Aucune observation n'utilise cette catégorie.</p>
        <div data-when-used>
          <p>Cette catégorie est utilisée par <strong data-obs-count>0</strong> observation(s). Que faire de ces observations ?</p>
          <div class="form-check mb-2">
            <input class="form-check-input" type="radio" name="obs_action" id="obs_action_move" value="move" checked />
            <label class="form-check-label" for="obs_action_move">Les déplacer vers la catégorie</label>
            <select class="form-select form-select-sm mt-1" name="target_catid" aria-label="Catégorie de destination">
              <option value="">— choisir —</option>
              <?php foreach (getCategoriesList() as $category) {
                  if (!isset($category['catid']) || !empty($category['catdisable'])) {
                      continue;
                  } ?>
              <option value="<?= intval($category['catid']) ?>"><?= h($category['catname']) ?></option>
              <?php } ?>
            </select>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="radio" name="obs_action" id="obs_action_delete" value="delete" />
            <label class="form-check-label" for="obs_action_delete">Les supprimer, avec leurs photos <span class="text-danger">(irréversible)</span></label>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annuler</button>
        <button type="submit" class="btn btn-danger"><i class="bi bi-trash"></i> Supprimer la catégorie</button>
      </div>
    </form>
  </div>
</div>
<?php if ($reopen !== null) { ?>
<div hidden data-reopen-modal="#categoryModal" data-title="<?= $reopen['cat_id'] ? 'Modifier la catégorie n° ' . intval($reopen['cat_id']) : 'Ajouter une catégorie' ?>" data-fill="<?= h(json_encode($reopen)) ?>"></div>
<?php } ?>
