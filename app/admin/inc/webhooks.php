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

$messages = array();
$self_url = '?page=' . urlencode($page_name);
$formats  = array('json' => 'JSON', 'form' => 'Formulaire (x-www-form-urlencoded)', 'text' => 'Texte brut');
$methods  = array('POST', 'PUT', 'PATCH', 'GET');

/*
 * Templates of the form ("Modèle"): they fill the fields, the values in CAPITALS are to
 * be replaced. Same settings as doc/WEBHOOKS.md.
 */
$webhook_templates = array(
    'empty' => array('label' => 'Vide', 'name' => '', 'method' => 'POST', 'url' => '', 'format' => 'json', 'headers' => '', 'body' => ''),
    'json' => array('label' => 'JSON générique', 'name' => '', 'method' => 'POST', 'url' => '', 'format' => 'json', 'headers' => '',
        'body' => "{\n  \"event\": \"{{event}}\",\n  \"event_label\": \"{{event_label}}\",\n  \"description\": \"{{event_description}}\",\n  \"token\": \"{{token}}\",\n  \"url\": \"{{observation_url}}\",\n  \"photo\": \"{{photo_url}}\",\n"
                . "  \"categorie\": \"{{categorie_name}}\",\n  \"comment\": \"{{comment}}\",\n  \"address\": \"{{address}}\",\n"
                . "  \"city\": \"{{cityname}}\",\n  \"lat\": {{lat}},\n  \"lon\": {{lon}},\n  \"date\": \"{{date}}\"\n}"),
    'mastodon' => array('label' => 'Mastodon', 'name' => 'Mastodon', 'method' => 'POST', 'url' => 'https://MASTODON.EXEMPLE/api/v1/statuses', 'format' => 'json',
        'headers' => "Authorization: Bearer JETON_D_ACCES\nIdempotency-Key: vigilo-{{token}}",
        'body' => "{\n  \"status\": \"📍 Nouvelle observation à {{cityname}} : {{categorie_name}}\\n« {{comment}} »\\n{{address}}\\n\\n{{observation_url}}\\n\\n#Vigilo #vélo\",\n"
                . "  \"visibility\": \"public\",\n  \"language\": \"fr\"\n}"),
    'slack' => array('label' => 'Slack / Mattermost', 'name' => 'Slack', 'method' => 'POST', 'url' => 'https://hooks.slack.com/services/T000/B000/XXXX', 'format' => 'json', 'headers' => '',
        'body' => "{\n  \"text\": \"{{event_description}}\",\n  \"blocks\": [\n"
                . "    {\"type\": \"section\", \"text\": {\"type\": \"mrkdwn\",\n      \"text\": \"*{{event_label}}* : {{categorie_name}} à {{cityname}}\\n{{comment}}\\n_{{address}}_\\n<{{observation_url}}|Voir l'observation {{token}}>\"}},\n"
                . "    {\"type\": \"image\", \"image_url\": \"{{photo_url}}\", \"alt_text\": \"Photo de l'observation {{token}}\"}\n  ]\n}"),
    'discord' => array('label' => 'Discord', 'name' => 'Discord', 'method' => 'POST', 'url' => 'https://discord.com/api/webhooks/ID/JETON', 'format' => 'json', 'headers' => '',
        'body' => "{\"content\": \"📍 {{categorie_name}} à {{cityname}} : {{comment}}\\n{{observation_url}}\"}"),
    'bluesky' => array('label' => 'Bluesky (via le relais)', 'name' => 'Bluesky', 'method' => 'POST', 'url' => 'http://ADRESSE_DU_RELAIS:8080/', 'format' => 'json',
        'headers' => 'X-Relay-Secret: UNE_LONGUE_CHAINE_ALEATOIRE',
        'body' => "{\n  \"text\": \"📍 {{categorie_name}} à {{cityname}} : « {{comment}} » #Vigilo\",\n  \"url\": \"{{observation_url}}\",\n"
                . "  \"title\": \"Observation {{token}} – {{categorie_name}}\",\n  \"description\": \"{{address}}\"\n}"),
    'open311' => array('label' => 'Ticketing de collectivité (Open311)', 'name' => 'Open311', 'method' => 'POST', 'url' => 'https://ENDPOINT/requests.json', 'format' => 'form', 'headers' => '',
        'body' => 'api_key=CLE_API&service_code={{categorie_code}}&lat={{lat}}&long={{lon}}&address_string={{address}}&description=Vigilo {{token}} - {{categorie_name}} : {{comment}} {{explanation}}&media_url={{photo_url}}'),
    'redmine' => array('label' => 'Redmine', 'name' => 'Redmine', 'method' => 'POST', 'url' => 'https://REDMINE.EXEMPLE/issues.json', 'format' => 'json',
        'headers' => 'X-Redmine-API-Key: CLE_API',
        'body' => "{\n  \"issue\": {\n    \"project_id\": \"IDENTIFIANT_DU_PROJET\",\n    \"subject\": \"Vigilo {{token}} : {{categorie_name}} - {{address}}\",\n"
                . "    \"description\": \"{{comment}}\\n\\n{{explanation}}\\n\\nAdresse : {{address}}, {{cityname}}\\nPosition : {{lat}}, {{lon}}\\nDate : {{date}}\\n\\nObservation : {{observation_url}}\\nPhoto : {{photo_url}}\"\n  }\n}"),
);

$empty_hook = array('webhook_id' => 0, 'webhook_name' => '', 'webhook_enabled' => 1, 'webhook_event' => VIGILO_WEBHOOK_EVENT_APPROVED, 'webhook_method' => 'POST',
                    'webhook_url' => '', 'webhook_format' => 'json', 'webhook_headers' => '', 'webhook_body' => $webhook_templates['json']['body']);

function webhook_admin_load($db, $id)
{
    $query = mysqli_query($db, "SELECT * FROM obs_webhooks WHERE webhook_id = " . intval($id) . " LIMIT 1");
    return $query ? mysqli_fetch_assoc($query) : null;
}

/*
 * Values used to test a webhook for an event: the last resolution for the resolution
 * events, the last problem for problem.broadcast, the last observation in the state of the event (new, refused), else the last
 * published observation, or an example
 */
function webhook_admin_test_values($db, $event = VIGILO_WEBHOOK_EVENT_APPROVED)
{
    global $config;
    $values = null;
    if ($event == VIGILO_WEBHOOK_EVENT_PROBLEM_BROADCAST) {
        $query  = mysqli_query($db, "SELECT problem_id FROM obs_problems ORDER BY problem_id DESC LIMIT 1");
        $row    = $query ? mysqli_fetch_assoc($query) : null;
        $values = $row ? webhook_problem_values($db, $row['problem_id'], $event) : null;
    }
    if (strpos($event, 'resolution.') === 0) {
        $query  = mysqli_query($db, "SELECT resolution_id, resolution_status FROM obs_resolutions ORDER BY resolution_id DESC LIMIT 1");
        $row    = $query ? mysqli_fetch_assoc($query) : null;
        $values = $row ? webhook_resolution_values($db, $row['resolution_id'], $event, $event == VIGILO_WEBHOOK_EVENT_RESOLUTION_STATUS ? 2 : null) : null;
    }
    // New or refused observation: the last one in this state, as in a real call (photo not public yet)
    $states = array(VIGILO_WEBHOOK_EVENT_CREATED => 0, VIGILO_WEBHOOK_EVENT_DISAPPROVED => 2);
    if (!$values && isset($states[$event])) {
        $query  = mysqli_query($db, "SELECT obs_token FROM obs_list WHERE obs_approved = " . $states[$event] . " AND obs_complete = 1 ORDER BY obs_time DESC LIMIT 1");
        $row    = $query ? mysqli_fetch_assoc($query) : null;
        $values = $row ? webhook_observation_values($db, $row['obs_token'], $event) : null;
    }
    if (!$values) {
        $query  = mysqli_query($db, "SELECT obs_token FROM obs_list WHERE obs_approved = 1 AND obs_complete = 1 ORDER BY obs_time DESC LIMIT 1");
        $row    = $query ? mysqli_fetch_assoc($query) : null;
        $values = $row ? webhook_observation_values($db, $row['obs_token'], $event) : null;
    }
    if (!$values) {
        $values = array_fill_keys(array_keys(webhook_variables()), '');
        $values = array_merge($values, array('event' => $event, 'token' => 'EXEMPLE1', 'observation_url' => $config['VIGILO_WEBAPP_URL'] . '?token=EXEMPLE1',
                        'photo_url' => '', 'comment' => 'Voiture "garée" sur la piste', 'explanation' => '', 'categorie' => '2',
                        'categorie_name' => 'Stationnement', 'address' => '1 rue de l\'Exemple', 'cityname' => 'Exempleville', 'scope' => '',
                        'lat' => '43.6', 'lon' => '3.88', 'time' => (string) time(), 'date' => date('c'), 'status' => '0',
                        'approved' => '1', 'instance_name' => '', 'instance_url' => '',
                        'event_label' => webhook_event_label($event), 'event_description' => null));
    }
    return $values;
}

/* Choices of the filters: categories (id => name, disabled ones included) and cities (0 = no known city) */
$filter_categories = array();
foreach ((array) getCategoriesList() as $category) {
    if (isset($category['catid'], $category['catname'])) {
        $filter_categories[intval($category['catid'])] = array((string) $category['catname'], !empty($category['catdisable']));
    }
}
$filter_cities = array(0 => 'Sans ville référencée');
$query = mysqli_query($db, "SELECT city_id, city_name FROM obs_cities ORDER BY city_name");
while ($query && ($row = mysqli_fetch_assoc($query))) {
    $filter_cities[intval($row['city_id'])] = (string) $row['city_name'];
}

/* Ids of a filter posted by the form, among the known ones (comma-separated) */
function webhook_admin_posted_ids($name, $known)
{
    $ids = array();
    if (isset($_POST[$name]) && is_array($_POST[$name])) {
        foreach ($_POST[$name] as $id) {
            if (is_scalar($id) && ctype_digit((string) $id) && array_key_exists(intval($id), $known)) {
                $ids[] = intval($id);
            }
        }
    }
    return implode(',', array_unique($ids));
}

/* Summary of the filters of a webhook (list of the webhooks) */
function webhook_admin_filter_summary($hook, $filter_categories, $filter_cities)
{
    $parts = array();
    foreach (array('webhook_categories' => $filter_categories, 'webhook_cities' => $filter_cities) as $field => $known) {
        $names = array();
        foreach (webhook_filter_ids($hook, $field) as $id) {
            $name    = isset($known[$id]) ? $known[$id] : '#' . $id;
            $names[] = is_array($name) ? $name[0] : $name;
        }
        if ($names) {
            $parts[] = implode(', ', $names);
        }
    }
    return $parts;
}

$edit = null;

/* Delete */
if (isset($_GET['action']) && $_GET['action'] == 'delete' && isset($_GET['webhookid'])) {
    $hook = webhook_admin_load($db, $_GET['webhookid']);
    if ($hook && mysqli_query($db, "DELETE FROM obs_webhooks WHERE webhook_id = " . intval($hook['webhook_id']))) {
        mysqli_query($db, "DELETE FROM obs_webhook_deliveries WHERE delivery_webhookid = " . intval($hook['webhook_id']));
        audit_log('webhook_delete', 'webhook:' . intval($hook['webhook_id']), array('name' => $hook['webhook_name']));
        $messages[] = array('success', 'Webhook <strong>' . h($hook['webhook_name']) . '</strong> supprimé.');
    }
}

/* Create / update */
if (isset($_POST['webhook_save']) || isset($_POST['webhook_test'])) {
    $edit = array(
        'webhook_id'      => isset($_POST['webhook_id']) ? intval($_POST['webhook_id']) : 0,
        'webhook_name'    => trim(isset($_POST['webhook_name']) ? (string) $_POST['webhook_name'] : ''),
        'webhook_enabled' => !empty($_POST['webhook_enabled']) ? 1 : 0,
        'webhook_method'  => (isset($_POST['webhook_method']) && in_array($_POST['webhook_method'], $methods, true)) ? $_POST['webhook_method'] : 'POST',
        'webhook_url'     => trim(isset($_POST['webhook_url']) ? (string) $_POST['webhook_url'] : ''),
        'webhook_format'  => (isset($_POST['webhook_format']) && isset($formats[$_POST['webhook_format']])) ? $_POST['webhook_format'] : 'json',
        'webhook_headers' => isset($_POST['webhook_headers']) ? str_replace("\r\n", "\n", (string) $_POST['webhook_headers']) : '',
        'webhook_body'    => isset($_POST['webhook_body']) ? str_replace("\r\n", "\n", (string) $_POST['webhook_body']) : '',
        'webhook_category_only' => !empty($_POST['webhook_category_only']) ? 1 : 0,
        'webhook_categories'    => webhook_admin_posted_ids('webhook_categories', $filter_categories),
        'webhook_cities'        => webhook_admin_posted_ids('webhook_cities', $filter_cities),
    );
    // One known event per webhook: the variables and the body depend on it (a resolution
    // has no observation comment, for instance)
    $events = array();
    if (isset($_POST['webhook_event']) && is_string($_POST['webhook_event']) && isset(webhook_events()[$_POST['webhook_event']])) {
        $events[] = $_POST['webhook_event'];
    }
    $edit['webhook_event'] = implode(',', $events);
    // Correspondence of the categories: only the filled codes are kept
    $map = array();
    if (isset($_POST['category_map']) && is_array($_POST['category_map'])) {
        foreach ($_POST['category_map'] as $catid => $code) {
            if (is_scalar($code) && trim((string) $code) !== '' && preg_match('/^[0-9]+$/', (string) $catid)) {
                $map[(string) intval($catid)] = mb_substr(trim((string) $code), 0, 200);
            }
        }
    }
    $edit['webhook_category_map'] = json_encode($map, JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT);
    $errors = array();
    if (empty($events)) {
        $errors[] = 'Choisir un événement.';
    }
    if ($edit['webhook_name'] === '' || strlen($edit['webhook_name']) > 100) {
        $errors[] = 'Le nom est obligatoire (100 caractères au plus).';
    }
    if (!preg_match('#^https?://[^\s"\'<>]+$#i', $edit['webhook_url']) || strlen($edit['webhook_url']) > 1000) {
        $errors[] = 'L\'URL doit commencer par http:// ou https://.';
    }
    if (strlen($edit['webhook_headers']) > 5000 || strlen($edit['webhook_body']) > 20000) {
        $errors[] = 'En-têtes ou corps trop longs.';
    }
    if ($edit['webhook_format'] == 'json' && $edit['webhook_method'] != 'GET' && trim($edit['webhook_body']) !== '') {
        $invalid = false;
        foreach ($events ? $events : array(VIGILO_WEBHOOK_EVENT_APPROVED) as $event) {
            $sample = webhook_admin_test_values($db, $event);
            json_decode(webhook_render($edit['webhook_body'], $sample, 'json'));
            $invalid = $invalid || json_last_error() !== JSON_ERROR_NONE;
        }
        if ($invalid) {
            $errors[] = 'Le corps ne donne pas un JSON valide une fois les variables remplacées (mettre les variables de texte entre guillemets : "{{comment}}").';
        }
    }

    if ($errors) {
        $messages[] = array('danger', 'Webhook non enregistré :<ul class="mb-0"><li>' . implode('</li><li>', array_map('h', $errors)) . '</li></ul>');
    } else {
        $fields = array();
        foreach (array('webhook_name', 'webhook_event', 'webhook_method', 'webhook_url', 'webhook_format', 'webhook_headers', 'webhook_body', 'webhook_category_map', 'webhook_categories', 'webhook_cities') as $field) {
            $fields[$field] = "'" . mysqli_real_escape_string($db, $edit[$field]) . "'";
        }
        $fields['webhook_enabled'] = intval($edit['webhook_enabled']);
        $fields['webhook_category_only'] = intval($edit['webhook_category_only']);
        if ($edit['webhook_id'] > 0 && webhook_admin_load($db, $edit['webhook_id'])) {
            $sets = array();
            foreach ($fields as $field => $value) {
                $sets[] = $field . ' = ' . $value;
            }
            $ok = mysqli_query($db, "UPDATE obs_webhooks SET " . implode(', ', $sets) . " WHERE webhook_id = " . intval($edit['webhook_id']));
            audit_log('webhook_edit', 'webhook:' . intval($edit['webhook_id']), array('name' => $edit['webhook_name'], 'url' => $edit['webhook_url'], 'enabled' => $edit['webhook_enabled'], 'events' => $edit['webhook_event'],
                                                                          'categories' => $edit['webhook_categories'], 'cities' => $edit['webhook_cities']));
        } else {
            $ok = mysqli_query($db, "INSERT INTO obs_webhooks (" . implode(', ', array_keys($fields)) . ") VALUES (" . implode(', ', $fields) . ")");
            $edit['webhook_id'] = intval(mysqli_insert_id($db));
            audit_log('webhook_create', 'webhook:' . $edit['webhook_id'], array('name' => $edit['webhook_name'], 'url' => $edit['webhook_url'], 'events' => $edit['webhook_event'],
                                                                         'categories' => $edit['webhook_categories'], 'cities' => $edit['webhook_cities']));
        }
        if ($ok) {
            $messages[] = array('success', 'Webhook <strong>' . h($edit['webhook_name']) . '</strong> enregistré.');
            if (isset($_POST['webhook_test'])) {
                $values  = webhook_admin_test_values($db, $events[0]);
                $request = webhook_build_request($edit, $values);
                $hook    = webhook_admin_load($db, $edit['webhook_id']);
                $result  = webhooks_deliver($db, array($hook), $values);
                $result  = isset($result[$edit['webhook_id']]) ? $result[$edit['webhook_id']]
                    : array(0, webhook_matches($hook, $values) ? 'non envoyé' : 'non envoyé, hors des filtres du webhook (catégories, villes ou catégories avec un code)', 0, '');
                $level   = $result[1] === '' ? 'success' : 'danger';
                $messages[] = array($level, 'Test de l\'événement <code>' . h($values['event']) . '</code> avec '
                    . ($values['resolution_token'] !== '' ? 'la résolution <strong>' . h($values['resolution_token']) . '</strong>' : 'l\'observation <strong>' . h($values['token']) . '</strong>') . ' : '
                    . ($result[1] === '' ? 'HTTP ' . intval($result[0]) : h($result[1])) . ' en ' . intval($result[2]) . ' ms.'
                    . '<details class="mt-2"><summary>Requête envoyée</summary><pre class="small mb-0 mt-2">'
                    . h($request['method'] . ' ' . $request['url'] . "\n" . implode("\n", $request['headers']) . "\n\n" . $request['body'])
                    . '</pre></details>'
                    . ($result[3] !== '' ? '<details class="mt-2"><summary>Réponse</summary><pre class="small mb-0 mt-2">' . h(mb_substr($result[3], 0, 500)) . '</pre></details>' : ''));
            }
            $edit = null;
        } else {
            $messages[] = array('danger', 'Impossible d\'enregistrer le webhook.');
        }
    }
}

/* Form to show */
if ($edit === null && isset($_GET['edit'])) {
    $edit = ($_GET['edit'] === 'new') ? $empty_hook : webhook_admin_load($db, $_GET['edit']);
}

foreach ($messages as $message) {
    // Messages are built above from escaped / integer values only
    echo '<div class="alert alert-' . h($message[0]) . '" role="alert">' . $message[1] . '</div>';
}

$hooks = array();
$query = mysqli_query($db, "SELECT w.*, (SELECT CONCAT(delivery_time, '|', delivery_http_code, '|', delivery_error) FROM obs_webhook_deliveries d
                                         WHERE d.delivery_webhookid = w.webhook_id ORDER BY delivery_id DESC LIMIT 1) AS last_delivery
                            FROM obs_webhooks w ORDER BY webhook_id");
while ($query && ($row = mysqli_fetch_assoc($query))) {
    $hooks[] = $row;
}
?>
<div class="card shadow-sm mb-4">
  <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
    <h2 class="h5 mb-0"><i class="bi bi-broadcast"></i> Webhooks</h2>
    <a class="btn btn-sm btn-primary" href="<?= h($self_url) ?>&amp;edit=new"><i class="bi bi-plus-lg"></i> Ajouter un webhook</a>
  </div>
  <div class="card-body pb-0">
    <p class="small text-body-secondary">
      À chaque événement choisi (nouvelle observation, publication ou refus d'une observation, nouvelle résolution,
      changement d'état d'une résolution), chaque webhook actif appelle son adresse avec les en-têtes et le corps définis,
      où les <code>{{variables}}</code> sont remplacées par les champs de l'observation ou de la résolution. Les appels sont faits en parallèle (5 secondes au plus) ; un échec
      n'empêche pas la publication et apparaît dans le journal ci-dessous.
      <a href="https://github.com/jesuisundesdeux/vigilo-backend/blob/master/doc/WEBHOOKS.md" target="_blank" rel="noopener noreferrer">Exemples : Mastodon, Slack, Bluesky, ticketing de collectivité <i class="bi bi-box-arrow-up-right"></i></a>
    </p>
  </div>
  <?php if (empty($hooks)) { ?>
    <div class="card-body pt-0"><p class="text-body-secondary mb-0">Aucun webhook.</p></div>
  <?php } else { ?>
  <div class="table-responsive">
    <table class="table table-hover align-middle table-admin mb-0">
      <thead>
        <tr><th scope="col">Nom</th><th scope="col">Événement</th><th scope="col">Appel</th><th scope="col">État</th><th scope="col">Dernier envoi</th><th scope="col"></th></tr>
      </thead>
      <tbody>
      <?php foreach ($hooks as $hook) {
        $last = $hook['last_delivery'] ? explode('|', $hook['last_delivery'], 3) : null; ?>
        <tr>
          <td class="fw-semibold"><?= h($hook['webhook_name']) ?></td>
          <td class="small"><?php $hook_events = webhook_hook_events($hook);
            foreach ($hook_events as $event) { ?><span class="badge text-bg-light border me-1" title="<?= h(webhook_events()[$event]) ?>"><?= h($event) ?></span><?php } ?>
            <?php if (count($hook_events) > 1) { ?><div class="text-warning-emphasis mt-1"><i class="bi bi-exclamation-triangle"></i> Plusieurs événements (ancienne version) : à modifier, un seul événement par webhook</div><?php } ?>
            <?php foreach (webhook_admin_filter_summary($hook, $filter_categories, $filter_cities) as $summary) { ?><div class="text-body-secondary mt-1"><i class="bi bi-funnel"></i> <?= h($summary) ?></div><?php } ?></td>
          <td class="text-break small"><span class="badge text-bg-secondary"><?= h($hook['webhook_method']) ?></span> <?= h($hook['webhook_url']) ?></td>
          <td><?= $hook['webhook_enabled'] ? '<span class="badge text-bg-success">Actif</span>' : '<span class="badge text-bg-secondary">Désactivé</span>' ?></td>
          <td class="small">
            <?php if ($last) { ?>
              <?= h(date('d/m/Y H:i', intval($last[0]))) ?>
              <?= $last[2] === '' ? '<span class="badge text-bg-success">HTTP ' . h($last[1]) . '</span>' : '<span class="badge text-bg-danger">' . h($last[2]) . '</span>' ?>
            <?php } else { ?>—<?php } ?>
          </td>
          <td class="text-end text-nowrap">
            <a class="btn btn-sm btn-outline-primary" href="<?= h($self_url) ?>&amp;edit=<?= intval($hook['webhook_id']) ?>"><i class="bi bi-pencil"></i> Modifier</a>
            <a class="btn btn-sm btn-outline-danger" href="<?= h($self_url) ?>&amp;action=delete&amp;webhookid=<?= intval($hook['webhook_id']) ?><?= h(csrf_query()) ?>" data-confirm="Supprimer le webhook « <?= h($hook['webhook_name']) ?> » ?"><i class="bi bi-trash"></i></a>
          </td>
        </tr>
      <?php } ?>
      </tbody>
    </table>
  </div>
  <?php } ?>
</div>

<?php if ($edit) { ?>
<div class="row g-4 mb-4">
  <div class="col-12 col-xl-7">
    <form class="card shadow-sm" method="POST" action="<?= h($self_url) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="webhook_id" value="<?= intval($edit['webhook_id']) ?>">
      <div class="card-header fw-semibold"><?= $edit['webhook_id'] ? 'Modifier le webhook' : 'Nouveau webhook' ?></div>
      <div class="card-body">
        <div class="row g-3">
          <div class="col-12">
            <label class="form-label" for="webhook_template">Modèle</label>
            <select class="form-select" id="webhook_template" aria-describedby="webhook_template_help">
              <option value="">— Choisir un modèle pour préremplir les champs —</option>
              <?php foreach ($webhook_templates as $key => $template) { ?>
                <option value="<?= h($key) ?>"><?= h($template['label']) ?></option>
              <?php } ?>
            </select>
            <div class="form-text" id="webhook_template_help">
              Remplace les champs ci-dessous ; remplacer ensuite les valeurs en MAJUSCULES (adresse, jeton…).
              <a href="https://github.com/jesuisundesdeux/vigilo-backend/blob/master/doc/WEBHOOKS.md" target="_blank" rel="noopener noreferrer">Détails de chaque modèle <i class="bi bi-box-arrow-up-right"></i></a>
            </div>
          </div>
          <div class="col-md-8">
            <label class="form-label" for="webhook_name">Nom</label>
            <input class="form-control" id="webhook_name" name="webhook_name" maxlength="100" required value="<?= h($edit['webhook_name']) ?>" placeholder="Carte de l'association">
          </div>
          <div class="col-md-4 d-flex align-items-end">
            <div class="form-check form-switch mb-2">
              <input class="form-check-input" type="checkbox" role="switch" id="webhook_enabled" name="webhook_enabled" value="1"<?= $edit['webhook_enabled'] ? ' checked' : '' ?>>
              <label class="form-check-label" for="webhook_enabled">Actif</label>
            </div>
          </div>
          <div class="col-12">
            <fieldset>
              <legend class="form-label fs-6 mb-1">Événement</legend>
              <?php $hook_events = webhook_hook_events($edit);
              if (count($hook_events) > 1) { ?>
              <div class="alert alert-warning small py-2" role="alert">
                Ce webhook était abonné à plusieurs événements (<?= h(implode(', ', $hook_events)) ?>). Un webhook n'en suit plus
                qu'un : le corps et les variables dépendent de l'événement. Choisissez-le ici et créez un webhook pour chacun des autres.
              </div>
              <?php }
              foreach (webhook_events() as $event => $label) { ?>
              <div class="form-check">
                <input class="form-check-input" type="radio" name="webhook_event" id="event_<?= h(str_replace('.', '_', $event)) ?>" value="<?= h($event) ?>"<?= $hook_events && $hook_events[0] === $event ? ' checked' : '' ?>>
                <label class="form-check-label" for="event_<?= h(str_replace('.', '_', $event)) ?>"><?= h($label) ?> <code class="small"><?= h($event) ?></code></label>
              </div>
              <?php } ?>
            </fieldset>
          </div>
          <?php
          $selected_filters = array('webhook_categories' => webhook_filter_ids($edit, 'webhook_categories'), 'webhook_cities' => webhook_filter_ids($edit, 'webhook_cities'));
          $filter_boxes     = array('webhook_categories' => array('Catégories', $filter_categories), 'webhook_cities' => array('Villes', $filter_cities));
          foreach ($filter_boxes as $field => $box) { ?>
          <div class="col-md-6">
            <fieldset>
              <legend class="form-label fs-6 mb-1"><?= h($box[0]) ?> <span class="text-body-secondary small">(aucune cochée : toutes)</span></legend>
              <div class="border rounded px-2 py-1 overflow-auto" style="max-height: 12rem;">
              <?php foreach ($box[1] as $id => $label) {
                  $checked = in_array($id, $selected_filters[$field], true);
                  $name    = is_array($label) ? $label[0] : $label;
                  // Disabled categories: only listed when already chosen
                  if (is_array($label) && $label[1] && !$checked) { continue; } ?>
                <div class="form-check">
                  <input class="form-check-input" type="checkbox" name="<?= h($field) ?>[]" id="<?= h($field . '_' . $id) ?>" value="<?= intval($id) ?>"<?= $checked ? ' checked' : '' ?>>
                  <label class="form-check-label<?= $id === 0 && $field == 'webhook_cities' ? ' fst-italic' : '' ?>" for="<?= h($field . '_' . $id) ?>"><?= h($name) ?><?= is_array($label) && $label[1] ? ' <span class="text-body-secondary">(désactivée)</span>' : '' ?></label>
                </div>
              <?php } ?>
              </div>
            </fieldset>
          </div>
          <?php } ?>
          <div class="col-12 form-text mt-1">
            Seules les observations d'une catégorie et d'une ville cochées sont envoyées (pour une résolution : si l'une de ses
            observations correspond).
          </div>
          <div class="col-md-3">
            <label class="form-label" for="webhook_method">Méthode</label>
            <select class="form-select" id="webhook_method" name="webhook_method">
              <?php foreach ($methods as $method) { ?><option<?= $edit['webhook_method'] == $method ? ' selected' : '' ?>><?= h($method) ?></option><?php } ?>
            </select>
          </div>
          <div class="col-md-9">
            <label class="form-label" for="webhook_url">URL</label>
            <input class="form-control font-monospace" id="webhook_url" name="webhook_url" type="text" required value="<?= h($edit['webhook_url']) ?>" placeholder="https://exemple.org/api/observations?token={{token}}">
          </div>
          <div class="col-12">
            <label class="form-label" for="webhook_headers">En-têtes <span class="text-body-secondary small">(un par ligne : <code>Nom: valeur</code>)</span></label>
            <textarea class="form-control font-monospace small" id="webhook_headers" name="webhook_headers" rows="3" placeholder="Authorization: Bearer mon-jeton&#10;X-Vigilo-Token: {{token}}"><?= h($edit['webhook_headers']) ?></textarea>
          </div>
          <div class="col-md-5">
            <label class="form-label" for="webhook_format">Format du corps</label>
            <select class="form-select" id="webhook_format" name="webhook_format">
              <?php foreach ($formats as $key => $label) { ?><option value="<?= h($key) ?>"<?= $edit['webhook_format'] == $key ? ' selected' : '' ?>><?= h($label) ?></option><?php } ?>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label" for="webhook_body">Corps</label>
            <textarea class="form-control font-monospace small" id="webhook_body" name="webhook_body" rows="12"><?= h($edit['webhook_body']) ?></textarea>
            <div class="form-text">
              JSON : les valeurs sont échappées, mettre les variables de texte entre guillemets (<code>"{{comment}}"</code>).
              Formulaire : <code>token={{token}}&amp;comment={{comment}}</code>, valeurs encodées. Ignoré pour GET.
            </div>
          </div>
          <div class="col-12">
            <details<?= webhook_category_map($edit) ? ' open' : '' ?>>
              <summary class="fw-semibold">Correspondance des catégories</summary>
              <p class="form-text mt-2">
                Code de chaque catégorie Vigilo dans l'outil appelé (par exemple le <code>service_code</code> Open311, un
                identifiant de projet ou de type de ticket), disponible dans la variable <code>{{categorie_code}}</code>.
              </p>
              <?php $current_map = webhook_category_map($edit); ?>
              <div class="table-responsive border rounded mb-2" style="max-height: 18rem;">
                <table class="table table-sm align-middle mb-0 small">
                  <tbody>
                  <?php foreach (getCategoriesList() as $category) {
                      if (!isset($category['catid']) || !empty($category['catdisable'])) { continue; }
                      $catid = (string) intval($category['catid']); ?>
                    <tr>
                      <td class="text-nowrap"><label for="category_map_<?= h($catid) ?>"><?= h($category['catname']) ?></label> <span class="text-body-secondary">(<?= h($catid) ?>)</span></td>
                      <td style="width: 45%;"><input class="form-control form-control-sm font-monospace" id="category_map_<?= h($catid) ?>" name="category_map[<?= h($catid) ?>]" maxlength="200" value="<?= h(isset($current_map[$catid]) ? $current_map[$catid] : '') ?>"></td>
                    </tr>
                  <?php } ?>
                  </tbody>
                </table>
              </div>
              <div class="form-check">
                <input class="form-check-input" type="checkbox" id="webhook_category_only" name="webhook_category_only" value="1"<?= !empty($edit['webhook_category_only']) ? ' checked' : '' ?>>
                <label class="form-check-label" for="webhook_category_only">N'envoyer que les observations des catégories qui ont un code</label>
              </div>
            </details>
          </div>
        </div>
      </div>
      <div class="card-footer d-flex flex-wrap gap-2">
        <button class="btn btn-primary" type="submit" name="webhook_save" value="1"><i class="bi bi-save"></i> Enregistrer</button>
        <button class="btn btn-outline-primary" type="submit" name="webhook_test" value="1"><i class="bi bi-send"></i> Enregistrer et tester</button>
        <a class="btn btn-outline-secondary" href="<?= h($self_url) ?>">Annuler</a>
      </div>
    </form>
  </div>
  <div class="col-12 col-xl-5">
    <div class="card shadow-sm">
      <div class="card-header fw-semibold"><i class="bi bi-braces"></i> Variables <span class="fw-normal text-body-secondary small" data-variables-event></span></div>
      <div class="table-responsive">
        <table class="table table-sm mb-0 small" data-webhook-variables>
          <tbody>
          <?php $selected_event = $hook_events ? $hook_events[0] : VIGILO_WEBHOOK_EVENT_APPROVED;
          foreach (webhook_variables() as $name => $description) {
              // Variables of the chosen event only (the others are shown when it changes)
              $var_events = webhook_variable_events($name); ?>
            <tr<?= $var_events ? ' data-events="' . h(implode(' ', $var_events)) . '"' . (in_array($selected_event, $var_events, true) ? '' : ' hidden') : '' ?>><td class="font-monospace text-nowrap">{{<?= h($name) ?>}}</td><td><?= h($description) ?></td></tr>
          <?php } ?>
          </tbody>
        </table>
      </div>
      <div class="card-body small text-body-secondary">
        Utilisables dans l'URL, les en-têtes et le corps.
        <span data-variables-note="observation"<?= strpos($selected_event, 'observation.') === 0 ? '' : ' hidden' ?>>Variables de l'observation concernée.</span>
        <span data-variables-note="resolution"<?= strpos($selected_event, 'resolution.') === 0 ? '' : ' hidden' ?>>Les variables de l'observation sont celles de la première observation de la résolution.</span>
        <span data-variables-note="problem"<?= strpos($selected_event, 'problem.') === 0 ? '' : ' hidden' ?>>Les variables de l'observation sont celles de la dernière observation du problème.</span>
        « Enregistrer et tester » envoie la requête de l'événement choisi avec la dernière observation publiée (la dernière
        résolution, le dernier problème).
      </div>
    </div>
  </div>
</div>
<?php } ?>
<?php if ($edit) { ?>
<script type="application/json" id="webhook_templates_data"><?= json_encode($webhook_templates, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
<script nonce="<?= h(csp_nonce()) ?>">
  // Variables: those of the chosen event
  (function () {
    var table = document.querySelector('[data-webhook-variables]');
    var title = document.querySelector('[data-variables-event]');
    if (!table) {
      return;
    }
    function sync() {
      var checked = document.querySelector('input[name="webhook_event"]:checked');
      var event = checked ? checked.value : '';
      table.querySelectorAll('tr[data-events]').forEach(function (row) {
        row.hidden = row.getAttribute('data-events').split(' ').indexOf(event) < 0;
      });
      document.querySelectorAll('[data-variables-note]').forEach(function (note) {
        note.hidden = event.indexOf(note.getAttribute('data-variables-note') + '.') !== 0;
      });
      var label = checked ? document.querySelector('label[for="' + checked.id + '"]') : null;
      title.textContent = label ? '— ' + label.firstChild.textContent.trim() : '';
    }
    document.querySelectorAll('input[name="webhook_event"]').forEach(function (radio) {
      radio.addEventListener('change', sync);
    });
    sync();
  })();

  (function () {
    var select = document.getElementById('webhook_template');
    var templates = JSON.parse(document.getElementById('webhook_templates_data').textContent);
    var fields = {name: 'webhook_name', method: 'webhook_method', url: 'webhook_url', format: 'webhook_format', headers: 'webhook_headers', body: 'webhook_body'};
    var changed = false;
    Object.keys(fields).forEach(function (key) {
      document.getElementById(fields[key]).addEventListener('input', function () { changed = true; });
    });
    select.addEventListener('change', function () {
      var template = templates[select.value];
      if (!template) {
        return;
      }
      // Fields typed by hand are only replaced after a confirmation
      if (changed && !window.confirm('Remplacer les champs par le modèle « ' + template.label + ' » ?')) {
        select.value = '';
        return;
      }
      Object.keys(fields).forEach(function (key) {
        document.getElementById(fields[key]).value = template[key];
      });
      changed = false;
    });
  })();
</script>
<?php } ?>

<?php
$query = mysqli_query($db, "SELECT d.*, w.webhook_name FROM obs_webhook_deliveries d LEFT JOIN obs_webhooks w ON w.webhook_id = d.delivery_webhookid
                            ORDER BY d.delivery_id DESC LIMIT 30");
$deliveries = array();
while ($query && ($row = mysqli_fetch_assoc($query))) {
    $deliveries[] = $row;
}
if ($deliveries) { ?>
<div class="card shadow-sm">
  <div class="card-header fw-semibold"><i class="bi bi-journal-text"></i> Derniers envois</div>
  <div class="table-responsive">
    <table class="table table-sm table-hover align-middle mb-0 small">
      <thead><tr><th scope="col">Date</th><th scope="col">Webhook</th><th scope="col">Événement</th><th scope="col">Observation / résolution</th><th scope="col">Résultat</th><th scope="col">Durée</th><th scope="col">Réponse</th></tr></thead>
      <tbody>
      <?php foreach ($deliveries as $delivery) { ?>
        <tr>
          <td class="text-nowrap"><?= h(date('d/m/Y H:i:s', intval($delivery['delivery_time']))) ?></td>
          <td><?= h($delivery['webhook_name'] !== null ? $delivery['webhook_name'] : '#' . $delivery['delivery_webhookid']) ?></td>
          <td class="font-monospace"><?= h($delivery['delivery_event']) ?></td>
          <td class="font-monospace"><?= h($delivery['delivery_token']) ?></td>
          <td><?= $delivery['delivery_error'] === '' ? '<span class="badge text-bg-success">HTTP ' . h($delivery['delivery_http_code']) . '</span>' : '<span class="badge text-bg-danger">' . h($delivery['delivery_error']) . '</span>' ?></td>
          <td class="text-nowrap"><?= intval($delivery['delivery_duration_ms']) ?> ms</td>
          <td class="text-break font-monospace"><?= h(mb_substr($delivery['delivery_response'], 0, 120)) ?></td>
        </tr>
      <?php } ?>
      </tbody>
    </table>
  </div>
</div>
<?php } ?>
