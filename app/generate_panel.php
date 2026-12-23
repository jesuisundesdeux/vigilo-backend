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
ini_set('memory_limit', '256M');

/*
 * Image of an observation. This endpoint used to build a "panel" (photo, map, texts);
 * it now serves the photo itself, with the same parameters and the same rules:
 * pixelated until a moderator approves it, except for its author (secretid) and for
 * admins/moderators (key). "s" is the requested width (max 1024).
 */

$error_prefix = 'GENERATE_PANEL';
$cwd          = dirname(__FILE__);

require_once("$cwd/includes/common.php");

header('BACKEND_VERSION: ' . BACKEND_VERSION);
header("Content-type: image/jpeg");

require_once("$cwd/includes/functions.php");
require_once("$cwd/includes/images.php");
require_once("$cwd/includes/handle.php");
require_once("$cwd/includes/security.php");

$caches_path  = "$cwd" . '/' . $config['DATA_PATH'] . "caches/";
$images_path  = "$cwd" . '/' . $config['DATA_PATH'] . "images/";
$MAX_IMG_SIZE = 1024; // For limit attack
$resize_width = $MAX_IMG_SIZE; // default width

$key = vigilo_request_key();

/* Token is mandatory */
if (!isset($_GET['token'])) {
    jsonError($error_prefix, "Token :  not provided.", "TOKENNOTPROVIDED", 400);
}

$token = mysqli_real_escape_string($db, $_GET['token']);

if (isset($_GET['secretid'])) {
    $secretid = mysqli_real_escape_string($db, $_GET['secretid']);
} else {
    $secretid = Null;
}

if (isset($_GET["s"]) && is_numeric($_GET["s"]) && intval($_GET["s"]) > 0 && intval($_GET["s"]) <= $MAX_IMG_SIZE) {
    $resize_width = intval($_GET["s"]);
}

# Optional (setting vigilo_panel_fixed_sizes): a few sizes only, so that the cache stays small
if (vigilo_config_int($db, 'vigilo_panel_fixed_sizes') === 1) {
    $resize_width = panel_fixed_width($resize_width);
}

# Public display mode of a non-approved photo (pixelated or substitute, vigilo_shownonapproved)
$nonapproved_mode = vigilo_nonapproved_photo_mode($db);

# The cache only holds the public rendering (pixelated or substitute until approved).
# "_p3" prefix: ignore the panels cached by older versions. The mode is part of the name
# so changing it never serves a stale rendering.
$img_filename = $caches_path . $token . '_p3_' . $nonapproved_mode . '_w' . $resize_width . '.jpg';

$role       = getrole($key, $acls);
$privileged = ($role == "admin" || $role == "moderator" || (isset($_GET['pkey']) && photo_pass_valid($db, $_GET['pkey'])));

# Too many wrong secretid from this address: the public rendering, without checking it
if ($secretid !== Null && auth_blocked($db, 'bad_secret')) {
    $secretid = Null;
}

## Use caches if available (public rendering only)
if (!$privileged && $secretid === Null && file_exists($img_filename)) {
    readfile($img_filename);
    return;
}

# Get issue information
$query = mysqli_query($db, "SELECT obs_token, obs_approved, obs_secretid FROM obs_list WHERE obs_token = '$token' LIMIT 1");

if (mysqli_num_rows($query) != 1) {
    jsonError($error_prefix, "Token : " . $token . " not found.", "TOKENNOTFOUND", 404);
}

$result        = mysqli_fetch_array($query);
$approved      = $result['obs_approved'];
$AdminOrAuthor = ($privileged || ($secretid !== Null && hash_equals((string) $result['obs_secretid'], $secretid)));
if ($secretid !== Null && !$AdminOrAuthor) {
    auth_failed($db, 'bad_secret');
}

$filepath = $images_path . basename($token) . '.jpg';
$found    = file_exists($filepath);
// No photo (not sent yet, or deleted): 404, the applications show their own placeholder
if (!$found) {
    header('Content-Type: application/json; charset=utf-8');
    jsonError($error_prefix, "Token : " . $token . " has no photo.", "PHOTONOTFOUND", 404);
}

# Until approved by a moderator, the public gets a pixelated photo or a substitute image
# (vigilo_shownonapproved); the author (secretid) and admins/moderators get the real photo.
if ($found && $approved != 1 && !$AdminOrAuthor) {
    if ($nonapproved_mode === 'substitute') {
        $substitute = "$cwd/style/image_404.jpg";
        $image = file_exists($substitute) ? @imagecreatefromjpeg($substitute) : pixalize($filepath);
    } else {
        $image = pixalize($filepath);
    }
} else {
    $image = @imagecreatefromjpeg($filepath);
}

if (!$image) {
    jsonError($error_prefix, "Image for : " . $token . " can not be read.", "IMAGENOTREADABLE", 500);
}

if (imagesx($image) > $resize_width || imagesy($image) > $MAX_IMG_SIZE) {
    $resized = resizeImage($image, $resize_width, $MAX_IMG_SIZE);
    if ($resized !== false) {
        $image = $resized;
    }
}

# Never cache a rendering made for an admin or the author: it may not be pixelated
if (!$AdminOrAuthor && $found) {
    imagejpeg($image, $img_filename, 90);
}
imagejpeg($image, null, 90);
