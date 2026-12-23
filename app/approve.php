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
require_once("{$cwd}/includes/security.php");
require_once("{$cwd}/includes/webhooks.php");
require_once("{$cwd}/includes/problems.php");

header('BACKEND_VERSION: ' . BACKEND_VERSION);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

$error_prefix = "APPROVE";
$token        = $_GET['token'];

$key = vigilo_request_key();

$status    = 0;
$token_raw = $token;
$token     = mysqli_real_escape_string($db, $token);

/* Only admin and moderators can approve an observation */
auth_guard($db, 'bad_key', $error_prefix);
$role = getrole($key, $acls);
if ($role != "admin" && $role != "moderator") {
    auth_failed($db, 'bad_key');
    jsonError($error_prefix, "Unauthorized access.", "ACCESSDENIED", 403);
}

$approved = 1;
if (isset($_GET['approved']) and is_numeric($_GET['approved'])) {
    $approved = intval($_GET['approved']);
}

/* Check existence of token database */
$checktoken_query = mysqli_query($db, "SELECT obs_id,obs_token,obs_scope,obs_comment,obs_time,obs_coordinates_lat,obs_coordinates_lon,obs_categorie,obs_city,obs_cityname,obs_address_string,obs_end_estimated FROM obs_list WHERE obs_token='" . $token . "' LIMIT 1");
if (mysqli_num_rows($checktoken_query) != 1) {
    jsonError($error_prefix, "Token : " . $token . " does not exist.", "TOKENNOTEXISTS", 400);
}
$obs_row = mysqli_fetch_assoc($checktoken_query);

/* Set the observation to approved */
$approved_before = webhook_approval_state($db, $token);
$query = mysqli_query($db, "UPDATE obs_list set obs_approved=" . $approved . " WHERE obs_token='" . $token . "'");

/* Estimated end date (#383): materialize the "from publication" default at approval time */
if (intval($approved) === 1 && intval($approved_before) !== 1 && intval($obs_row['obs_end_estimated']) === 0) {
    $enddate_default = category_enddate_default($db, intval($obs_row['obs_categorie']));
    if ($enddate_default['mode'] === 'pub' && $enddate_default['days'] > 0) {
        mysqli_query($db, "UPDATE obs_list SET obs_end_estimated = " . (time() + $enddate_default['days'] * 86400) . " WHERE obs_id = " . intval($obs_row['obs_id']));
    }
}

/* Journal (#75): moderation done from the web app (by key, no admin session) */
audit_log('observation_approve', $token_raw, array('approved' => $approved, 'via' => 'api'), role_login_for_key($db, $key), $role);

/* Now remove the cache for this observation to remove blurring or add */
delete_token_cache($token);

/* The application gets its answer now, the webhooks of a publication run after */
vigilo_send_response_and_continue(json_encode(array(
    'status' => '0'
)));
// Published: attached to the matching active problem, if only one (#327)
if (intval($approved) === 1 && $approved_before !== 1) {
    problems_on_publication($db, $token, '', 'api');
}
webhooks_on_approval($db, $token, $approved_before, $approved);

?>
