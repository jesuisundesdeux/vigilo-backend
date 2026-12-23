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

header('BACKEND_VERSION: ' . BACKEND_VERSION);
header("Content-type: image/png");
header('Access-Control-Allow-Origin: *');

$error_prefix = "GET_PHOTO";
$approved     = 0;

if (isset($_GET['type'])) {
    $type = $_GET['type'];
} else {
    $type = "obs";
}

if (!isset($_GET['token'])) {
    jsonError($error_prefix, "Missing token", "MISSINGARGUMENT", 400);
}

$token = mysqli_real_escape_string($db, $_GET['token']);

if ($type == "obs") {
    if (!isTokenExists($token)) {
        jsonError($error_prefix, "Token : " . $token . " not found", "TOKENNOTFOUND", 404);
    }
    
    $filepath          = $config['DATA_PATH'] . 'images/';
    $checktoken_query  = mysqli_query($db, "SELECT obs_token,obs_approved FROM obs_list WHERE obs_token='" . $token . "' LIMIT 1");
    $checktoken_result = mysqli_fetch_array($checktoken_query);
    if ($checktoken_result['obs_approved'] == 1) {
        $approved = 1;
    }
} elseif ($type == "resolution") {
    if (!isResolutionTokenExists($token)) {
        jsonError($error_prefix, "Token : " . $token . " not found", "TOKENNOTFOUND", 404);
    }
    
    // Public once a moderator validated the resolution (status 1)
    $filepath         = $config['DATA_PATH'] . 'images/resolutions/';
    $resolution_query = mysqli_query($db, "SELECT resolution_status FROM obs_resolutions WHERE resolution_token='" . $token . "' LIMIT 1");
    $resolution_row   = $resolution_query ? mysqli_fetch_assoc($resolution_query) : null;
    if ($resolution_row && intval($resolution_row['resolution_status']) == 1) {
        $approved = 1;
    }
}

$key = vigilo_request_key();

// No photo (not sent yet, or deleted): 404, the applications show their own placeholder
if (!file_exists($filepath . $token . '.jpg')) {
    header('Content-Type: application/json; charset=utf-8');
    jsonError($error_prefix, "Token : " . $token . " has no photo", "PHOTONOTFOUND", 404);
}
$photo_path = $filepath . $token . '.jpg';

// Signed link (webhooks to the moderators): the original photo until its expiry
$signed = $type == "obs" && isset($_GET['exp'], $_GET['sig']) && photo_signed_valid($db, $token, $_GET['exp'], $_GET['sig']);
if (getrole($key, $acls) == "admin" || getrole($key, $acls) == "moderator" || (isset($_GET['pkey']) && photo_pass_valid($db, $_GET['pkey'])) || $approved == 1 || $signed) {
    $photo = imagecreatefromjpeg($photo_path); // issue photo
    imagejpeg($photo);
} else {
    jsonError($error_prefix, "Image display is not allowed", "NOTALLOWED", 403);
}

?>
