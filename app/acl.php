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


header('BACKEND_VERSION: '.BACKEND_VERSION);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

$error_prefix = 'ACL';

$role = Null;

$key = vigilo_request_key();
if ($key !== null) {
  auth_guard($db, 'bad_key', $error_prefix);
  $role = getrole($key, $acls);
  if ($role === False) {
    auth_failed($db, 'bad_key');
  }
} else{
  jsonError($error_prefix, "Private key not provided", "KEYNOTPROVIDED", 400);
}

$answer = array('role'=>$role);
// Key sent in the header (since 0.0.44): pass for the photos, instead of the key in their address
if (!empty($_SERVER['HTTP_X_VIGILO_KEY']) && ($role == "admin" || $role == "moderator") && ($pass = photo_pass_create($db, $key))) {
  $answer['photo_pass'] = $pass['pass'];
  $answer['photo_pass_expires'] = $pass['expires'];
}
echo json_encode($answer);
