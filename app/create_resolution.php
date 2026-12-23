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

$cwd = dirname(__FILE__);

require_once("{$cwd}/includes/common.php");
require_once("{$cwd}/includes/functions.php");
require_once("{$cwd}/includes/handle.php");
require_once("{$cwd}/includes/webhooks.php");
require_once("{$cwd}/includes/security.php");

header('BACKEND_VERSION: ' . BACKEND_VERSION);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

$error_prefix = 'CREATE_RESOLUTION';

// Observations resolved at once without a moderator key
define('VIGILO_RESOLUTION_MAX_OBSERVATIONS', 50);

$key = vigilo_request_key();

$update = 0;

# Anti-spam: same limit as the creation of observations
$ratelimit_query = mysqli_query($db, "SELECT config_value FROM obs_config WHERE config_param='vigilo_ratelimit_create' LIMIT 1");
$ratelimit_row   = $ratelimit_query ? mysqli_fetch_array($ratelimit_query) : null;
$ratelimit       = $ratelimit_row ? intval($ratelimit_row['config_value']) : 0;
if ($ratelimit > 0 && getrole($key, $acls) != "admin" && api_rate_limited($db, 'create_resolution', $ratelimit, 600)) {
    header('Retry-After: 600');
    jsonError($error_prefix, "Too many resolutions created, please retry later", "RATELIMITED", 429);
}

# Check if token exists
if (isset($_POST['token']) AND !empty($_POST['token'])) {
    $token = mysqli_real_escape_string($db, $_POST['token']);
}

# In all other cases generate secret and token
# FIXME : consider updates
if (!$update) {
    # Generate a unique ID
    $secretid = vigilo_secret_id();
    
    # Generate a unique token
    $token = 'R_' . tokenGenerator(4);
}

$json = array(
    'token' => $token,
    'secretid' => $secretid
);

# Handle mandatory fields
# Even if an admin is updating the observation, is has to send again all
# information anyway. Then, send an error if parameters are missing too.
if (!isset($_POST['tokenlist']) || !isset($_POST['time'])) {
    jsonError($error_prefix, "Missing parameters", "PARAMNOTDEFINED", 400);
}

$tokenlist = mysqli_real_escape_string($db, $_POST['tokenlist']);
$tokenlist = array_values(array_unique(array_filter(array_map('trim', explode(',', $tokenlist)), 'strlen')));
if (count($tokenlist) > VIGILO_RESOLUTION_MAX_OBSERVATIONS && !in_array(getrole($key, $acls), array('admin', 'moderator'), true)) {
    jsonError($error_prefix, "Too many observations (" . VIGILO_RESOLUTION_MAX_OBSERVATIONS . " at most)", "TOOMANYOBSERVATIONS", 400);
}

$time      = mysqli_real_escape_string($db, $_POST['time']);

/* If time is sent in ms */
if (strlen($time) == 13) {
    $time = floor($time / 1000);
}

# Handle optional fields
if (isset($_POST['comment'])) {
    # Truncate before escaping: cutting an escaped string can leave a dangling backslash
    $comment = vigilo_truncate(removeEmoji($_POST['comment']), 50); # Max 50 char
    $comment = mysqli_real_escape_string($db, $comment);
} else {
    $comment = Null;
}

if (isset($_POST['version'])) {
    $version = (isset($_POST['version']) ? mysqli_real_escape_string($db, $_POST['version']) : 0);
} else {
    $version = Null;
}

if ($update) {
    $fields        = array(
        'resolution_comment' => $comment,
        'resolution_time' => $time
    );
    $resolution_id = getResolutionIdByResolutionToken($token);
    /* FIXME ADD UPDATE
    updateResolution($fields,$resolution_id);
    */
} else {
    $fields = array(
        'resolution_token' => $token,
        'resolution_secretid' => $secretid,
        'resolution_app_version' => $version,
        'resolution_comment' => $comment,
        'resolution_time' => $time,
        'resolution_status' => 4
    );
    
    $obsidlist = array();
    foreach ($tokenlist as $obstoken) {
        // Unknown tokens used to be linked as observation 0
        $obsid = empty($obstoken) ? False : getObsIdByToken(trim($obstoken));
        if ($obsid !== False) {
            $obsidlist[] = intval($obsid);
        }
    }
    
    if (!addResolution($fields, $obsidlist)) {
      jsonError($error_prefix, "Could not create resolution", "FUNCTIONERROR", 500);
    }
}

if ($mysqlerror = mysqli_error($db)) {
    jsonError($error_prefix, "Could not insert field", "MYSQLERROR", 500);
}

if (!$update && webhooks_for_event($db, VIGILO_WEBHOOK_EVENT_RESOLUTION_CREATED)) {
    /* The application gets its answer now, the webhooks run after (the photo is sent later by add_image.php) */
    vigilo_send_response_and_continue(json_encode($json));
    webhooks_for_resolution($db, VIGILO_WEBHOOK_EVENT_RESOLUTION_CREATED, getResolutionIdByResolutionToken($token));
} else {
    echo json_encode($json);
}
?>
