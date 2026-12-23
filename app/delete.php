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

$images_path = "{$cwd}/" . $config['DATA_PATH'] . "images/";

header('BACKEND_VERSION: ' . BACKEND_VERSION);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

$error_prefix = 'DELETE_OBS';

$token = $_GET['token'];

$key = vigilo_request_key();

if (isset($_GET['secretid'])) {
    $secretid = mysqli_real_escape_string($db, $_GET['secretid']);
} else {
    $secretid = 0;
}
$status    = 0;
$token_raw = $token;
$token     = mysqli_real_escape_string($db, $token);

auth_guard($db, 'bad_secret', $error_prefix);
$role        = getrole($key, $acls);
$by_moderator = ($role == "admin" OR $role == "moderator");
if ($by_moderator) {
    $checktoken_query = mysqli_query($db, "SELECT obs_token FROM obs_list WHERE obs_token='" . $token . "' LIMIT 1");
} else {
    $checktoken_query = mysqli_query($db, "SELECT obs_token FROM obs_list WHERE obs_token='" . $token . "' AND obs_secretid='" . $secretid . "' LIMIT 1");
}

if (mysqli_num_rows($checktoken_query) == 1) {
    mysqli_query($db, "DELETE FROM obs_list WHERE obs_token='" . $token . "' LIMIT 1");
    if (file_exists($images_path . basename($token) . '.jpg')) {
        unlink($images_path . basename($token) . '.jpg');
    }
    delete_token_cache($token);
    /* Journal (#75): a moderator deleting from the web app (by key). Author self-deletes
       (by secretid) are not moderation actions and are not logged. */
    if ($by_moderator) {
        audit_log('observation_delete', $token_raw, array('via' => 'api'), role_login_for_key($db, $key), $role);
    }
} else {
    auth_failed($db, 'bad_secret');
    jsonError($error_prefix, "Token : " . $token . " and/or secretid do not exist.", "TOKENNOTPROVIDED", 400);
}

echo json_encode(array(
    'status' => 0
));

?>
