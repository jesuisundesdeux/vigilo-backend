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
require_once("{$cwd}/includes/addresses.php");
require_once("{$cwd}/includes/security.php");

header('BACKEND_VERSION: ' . BACKEND_VERSION);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

$error_prefix = 'CREATE_ISSUE';

// Longest explanation kept, in characters
define('VIGILO_EXPLANATION_MAX_LENGTH', 1000);

$key = vigilo_request_key();

# First we need to know if it's an new issue or an update from an admin

$update = 0;

# Check if token exists
if (isset($_POST['token']) AND !empty($_POST['token'])) {
    $token = mysqli_real_escape_string($db, $_POST['token']);
    if (getrole($key, $acls) == "admin" OR getrole($key, $acls) == "moderator") {
        # Do the query only if it's an admin
        $query_token = mysqli_query($db, "SELECT * FROM obs_list WHERE obs_token='" . $token . "' LIMIT 1");
        # If token exists and the request is from an admin : We consider it as an update
        if (mysqli_num_rows($query_token) == 1) {
            delete_token_cache($token);
            $result_token = mysqli_fetch_array($query_token);
            $secretid     = $result_token['obs_secretid'];
            $update_obsid = intval($result_token['obs_id']);
            $update       = 1;
        }
    }
}

# Anti-spam (#139): limited number of new observations per IP (setting vigilo_ratelimit_create, per 10 minutes)
if (!$update && getrole($key, $acls) != "admin" && getrole($key, $acls) != "moderator") {
    $ratelimit_query = mysqli_query($db, "SELECT config_value FROM obs_config WHERE config_param='vigilo_ratelimit_create' LIMIT 1");
    $ratelimit_row   = $ratelimit_query ? mysqli_fetch_array($ratelimit_query) : null;
    $ratelimit       = $ratelimit_row ? intval($ratelimit_row['config_value']) : 0;
    if ($ratelimit > 0 && api_rate_limited($db, 'create_issue', $ratelimit, 600)) {
        header('Retry-After: 600');
        jsonError($error_prefix, "Too many observations created, please retry later", "RATELIMITED", 429);
    }
}

# In all other cases generate secret and token
if (!$update) {
    # Generate a unique ID
    $secretid = vigilo_secret_id();
    
    # Generate a unique token
    $token = tokenGenerator(4);
}

$json = array(
    'token' => $token,
    'status' => 0,
    'secretid' => $secretid
);

# Handle mandatory fields
# Even if an admin is updating the observation, is has to send again all
# information anyway. Then, send an error if parameters are missing too.
if (!isset($_POST['coordinates_lat']) || !isset($_POST['coordinates_lon']) || !isset($_POST['categorie']) || !isset($_POST['address']) || !isset($_POST['time']) || !isset($_POST['scope'])) {
    jsonError($error_prefix, "Missing parameters", "PARAMNOTDEFINED", 400);
}

$coordinates_lat = mysqli_real_escape_string($db, $_POST['coordinates_lat']);
$coordinates_lon = mysqli_real_escape_string($db, $_POST['coordinates_lon']);
$categorie       = mysqli_real_escape_string($db, $_POST['categorie']);
$address         = mysqli_real_escape_string($db, $_POST['address']);
$scope           = (isset($_POST['scope']) ? mysqli_real_escape_string($db, $_POST['scope']) : 0);
$time            = mysqli_real_escape_string($db, $_POST['time']);

if (empty($coordinates_lat) or empty($coordinates_lon) or empty($categorie) or empty($time) or empty($address)) {
    jsonError($error_prefix, "Empty field not supported", "PARAMEMPTY", 400);
}

if (!is_numeric($coordinates_lat) || !is_numeric($coordinates_lon)) {
    jsonError($error_prefix, "Invalid coordinates", "PARAMINVALID", 400);
}

# A moderator can still edit an older observation whose date or category would be refused today
$posted_time = vigilo_posted_time($_POST['time']);
if ($posted_time !== null) {
    $time = $posted_time;
} elseif (!$update || (string) $_POST['time'] !== (string) $result_token['obs_time']) {
    jsonError($error_prefix, "Invalid date", "PARAMINVALID", 400);
}
if (!category_exists($_POST['categorie']) && !($update && (string) $_POST['categorie'] === (string) $result_token['obs_categorie'])) {
    jsonError($error_prefix, "Unknown category", "PARAMINVALID", 400);
}

# Handle optional fields
if (isset($_POST['comment'])) {
    # Truncate before escaping: cutting an escaped string can leave a dangling backslash
    $comment = vigilo_truncate(removeEmoji($_POST['comment']), 50); # Max 50 char
    $comment = mysqli_real_escape_string($db, $comment);
} else {
    $comment = Null;
}

if (isset($_POST['explanation'])) {
    $explanation = removeEmoji($_POST['explanation']);
    if (!$update) { # A moderator does not cut an older, longer text by editing the observation
        $explanation = vigilo_truncate($explanation, VIGILO_EXPLANATION_MAX_LENGTH);
    }
    $explanation = mysqli_real_escape_string($db, $explanation);
} else {
    $explanation = Null;
}

if (isset($_POST['version'])) {
    $version = (isset($_POST['version']) ? mysqli_real_escape_string($db, $_POST['version']) : 0);
} else {
    $version = Null;
}

# User types (#382): comma-separated ids. null = field not sent (legacy client, kept compatible)
if (isset($_POST['usertypes'])) {
    $usertypes_post = array();
    foreach (explode(',', (string) $_POST['usertypes']) as $ut_item) {
        if (is_numeric(trim($ut_item))) {
            $usertypes_post[] = intval(trim($ut_item));
        }
    }
} else {
    $usertypes_post = Null;
}

# User subtypes (#382, since 0.0.43): comma-separated ids. null = field not sent
if (isset($_POST['usersubtypes'])) {
    $usersubtypes_post = array();
    foreach (explode(',', (string) $_POST['usersubtypes']) as $st_item) {
        if (is_numeric(trim($st_item))) {
            $usersubtypes_post[] = intval(trim($st_item));
        }
    }
} else {
    $usersubtypes_post = Null;
}

# Estimated end date (#383): unix timestamp (0 clears it). null = field not sent
if (isset($_POST['end_estimated']) && is_numeric($_POST['end_estimated'])) {
    $end_estimated_post = intval($_POST['end_estimated']);
    if (strlen((string) $end_estimated_post) == 13) {
        $end_estimated_post = (int) floor($end_estimated_post / 1000);
    }
    if ($end_estimated_post < 0) {
        $end_estimated_post = 0;
    }
} else {
    $end_estimated_post = Null;
}

# Check scope compliancy

$query_scope  = mysqli_query($db, "SELECT * FROM obs_scopes WHERE scope_name='" . $scope . "' LIMIT 1");
$result_scope = mysqli_fetch_array($query_scope);
if (!$result_scope) {
    # No result found for this scope
    jsonError($error_prefix, "Unknow scope", "UNKNOWSCOPE", 400);
}


$cityid   = 0;
$cityname = '';

if (isset($_POST['cityid']) && is_numeric($_POST['cityid']) && $_POST['cityid'] != 0) {
    $cityid       = $_POST['cityid'];
    $query_cities = mysqli_query($db, "SELECT * FROM obs_cities WHERE city_id='" . mysqli_real_escape_string($db, $cityid) . "'");
    if (mysqli_num_rows($query_cities) == 0) {
        $cityid = 0;
        jsonError($error_prefix, "No city found withe ID " . $cityid, "CITYNOTFOUND", 200, "WARNING");
    }
}

if ($cityid == 0) {
    // City given, or taken from the address ("Rue X, Ville"), recognized without case, accents,
    // postcode nor country; the address is kept without its city (includes/addresses.php)
    $cities       = array();
    $query_cities = mysqli_query($db, "SELECT city_id, city_name, city_postcode FROM obs_cities");
    while ($query_cities && $row_city = mysqli_fetch_assoc($query_cities)) {
        $cities[intval($row_city['city_id'])] = array('name' => (string) $row_city['city_name'], 'postcode' => (string) $row_city['city_postcode']);
    }
    $posted_cityname = isset($_POST['cityname']) && is_scalar($_POST['cityname']) ? (string) $_POST['cityname'] : '';
    $fix      = address_fix(array('obs_address_string' => (string) $_POST['address'], 'obs_city' => 0, 'obs_cityname' => $posted_cityname), $cities);
    $address  = mysqli_real_escape_string($db, $fix['address']);
    $cityid   = intval($fix['city']);
    $cityname = $fix['cityname'];  // escaped in the queries below
}

# Check if observation is located inside rectangle area of the scope
if (!($coordinates_lat >= $result_scope['scope_coordinate_lat_min'] && $coordinates_lat <= $result_scope['scope_coordinate_lat_max'] && $coordinates_lon >= $result_scope['scope_coordinate_lon_min'] && $coordinates_lon <= $result_scope['scope_coordinate_lon_max'])) {
    # We are outside the area
    jsonError($error_prefix, "Coordinates out of range and not located in the scope '$scope'", "COORDINATESNOTALLOWED", 403);
}

// Never the texts written by the users
error_log("Comment: received");
error_log("Explanation: received");

# Note that we already escaped the comment and explanation fields.
# Double escaping is not necessary and will actually introduce extra "\" in the
# database that then show up in the app.
# This is true for any of the fields that have already gone through
# mysqli_real_escape_string(), but it will only really show up for the ones that
# are free text: address, comment, and explanation.
if ($update) {
    mysqli_query($db, 'UPDATE obs_list SET obs_coordinates_lat="' . mysqli_real_escape_string($db, $coordinates_lat) . '",
                                         obs_coordinates_lon="' . mysqli_real_escape_string($db, $coordinates_lon) . '",
                                         obs_city="' . mysqli_real_escape_string($db, $cityid) . '",
                                         obs_cityname="' . mysqli_real_escape_string($db, $cityname) . '",
                                         obs_comment="' . $comment . '",
                                         obs_explanation="' . $explanation . '",
                                         obs_address_string="' . $address . '",
                                         obs_categorie="' . mysqli_real_escape_string($db, $categorie) . '",
                                         obs_time="' . mysqli_real_escape_string($db, $time) . '"
                    WHERE obs_token="' . mysqli_real_escape_string($db, $token) . '" AND obs_secretid="' . mysqli_real_escape_string($db, $secretid) . '"');
} else {
    mysqli_query($db, 'INSERT INTO obs_list (
                                  `obs_scope`,
                                  `obs_city`,
                                  `obs_cityname`,
                                  `obs_coordinates_lat`,
                                  `obs_coordinates_lon`,
                                  `obs_address_string`,
                                  `obs_comment`,
                                  `obs_explanation`,
                                  `obs_categorie`,
                                  `obs_token`,
                                  `obs_time`,
                                  `obs_status`,
                                  `obs_app_version`,
                                  `obs_secretid`)
                           VALUES (
                               "' . mysqli_real_escape_string($db, $scope) . '",
                               "' . mysqli_real_escape_string($db, $cityid) . '",
                               "' . mysqli_real_escape_string($db, $cityname) . '",
                               "' . mysqli_real_escape_string($db, $coordinates_lat) . '",
                               "' . mysqli_real_escape_string($db, $coordinates_lon) . '",
                               "' . $address . '",
                               "' . $comment . '",
                               "' . $explanation . '",
                               "' . mysqli_real_escape_string($db, $categorie) . '",
                               "' . mysqli_real_escape_string($db, $token) . '",
                               "' . mysqli_real_escape_string($db, $time) . '",
                               0,
                               "' . mysqli_real_escape_string($db, (string) $version) . '",
                               "' . mysqli_real_escape_string($db, $secretid) . '")');
}

if ($mysqlerror = mysqli_error($db)) {
    jsonError($error_prefix, "Could not insert field", "MYSQLERROR", 500);
}

# Resolve the observation id (new insert or admin update)
$obsid = $update ? $update_obsid : intval(mysqli_insert_id($db));

# User types (#382)
$active_usertypes  = usertype_active_ids($db);
# Types allowed by the category (#382, since 0.0.43): empty = all allowed
$allowed_usertypes = category_allowed_usertypes($db, intval($categorie));
$allowed_active    = empty($allowed_usertypes)
    ? $active_usertypes
    : array_values(array_intersect($active_usertypes, $allowed_usertypes));
$chosen_usertypes = Null; # null = leave the observation's types unchanged
if ($usertypes_post === Null) {
    # Field not sent (legacy client, API compatibility): a new observation gets the configured
    # default type only when the admin set one (vigilo_usertype_default) and it is allowed by the
    # category; otherwise it is left without a type (admins can assign one later, in bulk). An
    # update keeps the existing types.
    if (!$update && count($allowed_active) > 0) {
        $default_query = mysqli_query($db, "SELECT config_value FROM obs_config WHERE config_param='vigilo_usertype_default' LIMIT 1");
        $default_row   = $default_query ? mysqli_fetch_array($default_query) : null;
        if ($default_row && is_numeric($default_row['config_value']) && in_array(intval($default_row['config_value']), $allowed_active, true)) {
            $chosen_usertypes = array(intval($default_row['config_value']));
        }
    }
} else {
    # Field sent: keep only active ids, and reject a type not allowed by the category
    $chosen_usertypes = array_values(array_intersect($usertypes_post, $active_usertypes));
    foreach ($chosen_usertypes as $ut_sent) {
        if (!empty($allowed_usertypes) && !in_array($ut_sent, $allowed_usertypes, true)) {
            jsonError($error_prefix, "A user type is not allowed for this category", "USERTYPENOTALLOWED", 400);
        }
    }
    if (count($chosen_usertypes) === 0) {
        if (count($allowed_active) > 1) {
            jsonError($error_prefix, "A user type is required", "USERTYPEREQUIRED", 400);
        } elseif (count($allowed_active) === 1) {
            # Single allowed active type: assigned automatically (the field is hidden in the app)
            $chosen_usertypes = $allowed_active;
        }
    }
}
if ($chosen_usertypes !== Null && $obsid > 0) {
    set_usertypes_of_observation($db, $obsid, $chosen_usertypes);
    # Subtypes (#382, since 0.0.43): kept only if active and their parent type is chosen. Reject an
    # explicitly-sent subtype whose parent type is not among the chosen types.
    if ($usersubtypes_post !== Null) {
        $submap = usersubtype_active_map($db); # stid => utid (active)
        foreach ($usersubtypes_post as $st_sent) {
            if (isset($submap[$st_sent]) && !in_array($submap[$st_sent], $chosen_usertypes, true)) {
                jsonError($error_prefix, "A user subtype does not match the chosen user types", "USERSUBTYPENOTALLOWED", 400);
            }
        }
        set_usersubtypes_of_observation($db, $obsid, $usersubtypes_post, $chosen_usertypes);
    }
}

# Estimated end date (#383)
$end_to_set = Null; # null = leave unchanged
if ($end_estimated_post !== Null) {
    $end_to_set = $end_estimated_post; # explicit value (0 clears it)
} elseif (!$update) {
    # New observation, no date sent: apply the category default
    $enddate_default = category_enddate_default($db, intval($categorie));
    if ($enddate_default['mode'] === 'obs' && $enddate_default['days'] > 0) {
        $end_to_set = intval($time) + $enddate_default['days'] * 86400;
    } else {
        # 'pub' is materialized at approval, 'none' leaves it empty
        $end_to_set = 0;
    }
}
if ($end_to_set !== Null && $obsid > 0) {
    mysqli_query($db, "UPDATE obs_list SET obs_end_estimated = " . intval($end_to_set) . " WHERE obs_id = " . intval($obsid));
}

# Return Token value
$json['group'] = 0; /// Legacy

echo json_encode($json);
?>
