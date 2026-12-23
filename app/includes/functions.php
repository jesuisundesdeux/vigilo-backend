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


/* First $length characters of a UTF-8 string (mbstring is not always installed) */
function vigilo_truncate($text, $length)
{
    $text = (string) $text;
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $length, 'UTF-8');
    }
    return preg_match('/^.{0,' . intval($length) . '}/us', $text, $m) ? $m[0] : substr($text, 0, $length);
}

/*
 * Date sent by an application (Unix timestamp, in seconds or in ms) in seconds; null when it is
 * not a number, before 2000 or more than one day ahead (time zones, clock of the phone).
 */
function vigilo_posted_time($value)
{
    if (!is_scalar($value) || !is_numeric($value)) {
        return null;
    }
    $time = floatval($value);
    if ($time >= 100000000000) { // ms
        $time = $time / 1000;
    }
    return ($time >= 946684800 && $time <= time() + 86400) ? (int) floor($time) : null;
}

/*
 * Does this category exist, disabled ones included (applications not up to date)? True as well
 * when the national list can not be read: an observation is not lost for that.
 */
function category_exists($id)
{
    if (!is_scalar($id) || !preg_match('/^\d{1,5}$/', trim((string) $id))) {
        return false;
    }
    foreach (getCategoriesList() as $category) {
        if (intval($category['catid']) === intval($id)) {
            return true;
        }
    }
    return !getNationalCategoriesList();
}

function tokenGenerator($length)
{
    $bytes = random_bytes($length);
    return strtoupper(bin2hex($bytes));
}

// https://numa-bord.com/miniblog/php-calcul-de-distance-entre-2-coordonnees-gps-latitude-longitude/
function distance($lat1, $lng1, $lat2, $lng2, $unit = 'k')
{
    $earth_radius = 6378137; // Terre = sphère de 6378km de rayon
    $rlo1         = deg2rad($lng1);
    $rla1         = deg2rad($lat1);
    $rlo2         = deg2rad($lng2);
    $rla2         = deg2rad($lat2);
    $dlo          = ($rlo2 - $rlo1) / 2;
    $dla          = ($rla2 - $rla1) / 2;
    $a            = (sin($dla) * sin($dla)) + cos($rla1) * cos($rla2) * (sin($dlo) * sin($dlo));
    $d            = 2 * atan2(sqrt($a), sqrt(1 - $a));
    //
    $meter        = ($earth_radius * $d);
    if ($unit == 'k') {
        return $meter / 1000;
    }
    return $meter;
}

function get_data_from_gps_coordinates($lat, $lon)
{
    // MAX 1 request per second
    // https://operations.osmfoundation.org/policies/nominatim/
    $url       = 'https://nominatim.openstreetmap.org/reverse?format=json&lat=' . $lat . '&lon=' . $lon;
    $resp_json = getWebContent($url);
    $resp      = json_decode($resp_json, true);
    return $resp;
}

/*
 * Status of an observation linked to several resolutions: the most advanced one wins
 * (1 resolved > 4 reported resolved > 3 in progress > 2 taken into account; 0 without resolution).
 * resolution_rank_sql() ranks a resolution status (to aggregate with MAX()), resolution_status_from_rank() decodes it.
 */
function resolution_rank_sql($column)
{
    return "CASE " . $column . " WHEN 1 THEN 4 WHEN 4 THEN 3 WHEN 3 THEN 2 WHEN 2 THEN 1 ELSE 0 END";
}

function resolution_status_from_rank($rank)
{
    $statuses = array(0 => 0, 1 => 2, 2 => 3, 3 => 4, 4 => 1);
    return isset($statuses[intval($rank)]) ? $statuses[intval($rank)] : 0;
}

function delete_token_cache($token)
{
    global $config;
   
    foreach (glob(__DIR__ . "/../" . $config['DATA_PATH'] . "/caches/" . $token . "*") as $file) {
        unlink($file);
    }
}
/* Timestamp from the admin date (dd/mm/yyyy) and time (hh:mm) fields, False if invalid */
function parseAdminDateTime($date, $time)
{
    $datetime = DateTime::createFromFormat('!d/m/Y H:i', trim($date) . ' ' . trim($time));
    $errors   = DateTime::getLastErrors();
    if ($datetime === false || ($errors && ($errors['warning_count'] || $errors['error_count']))) {
        return False;
    }
    return $datetime->getTimestamp();
}

function getrole($privatekey, $acls)
{
    if (!is_string($privatekey) || $privatekey === '') {
        return False;
    }
    foreach ($acls as $role => $stored_keys) {
        foreach ($stored_keys as $stored) {
            if (role_key_matches($privatekey, $stored)) {
                return $role;
            }
        }
    }
    return False;
}

/*
 * API keys: only their SHA-256 is stored since 0.0.44 ("sha256:<hash>"; the keys are long and
 * random, no slow hash needed). A key inserted by hand in clear text still works.
 */
define('VIGILO_KEY_PREFIX', 'sha256:');

function role_key_hash($key)
{
    return VIGILO_KEY_PREFIX . hash('sha256', (string) $key);
}

/* First and last characters of a key, to recognize it in the admin */
function role_key_hint($key)
{
    return strlen((string) $key) >= 20 ? substr($key, 0, 4) . '...' . substr($key, -4) : '';
}

function role_key_matches($key, $stored)
{
    $stored = (string) $stored;
    if ($stored === '') {
        return false;
    }
    if (strpos($stored, VIGILO_KEY_PREFIX) === 0) {
        return hash_equals($stored, role_key_hash($key));
    }
    return hash_equals($stored, (string) $key);
}

/* Condition on role_key finding the account of a key */
function role_key_sql($db, $key)
{
    // The stored hash itself must never work as a key
    $clear = strpos((string) $key, VIGILO_KEY_PREFIX) === 0 ? '' : (string) $key;
    return "role_key <> '' AND role_key IN ('" . mysqli_real_escape_string($db, role_key_hash($key)) . "', '" . mysqli_real_escape_string($db, $clear) . "')";
}

/* Key of the request: X-Vigilo-Key header (never in the logs), else the historical ?key= */
function vigilo_request_key()
{
    if (isset($_SERVER['HTTP_X_VIGILO_KEY']) && $_SERVER['HTTP_X_VIGILO_KEY'] !== '') {
        return (string) $_SERVER['HTTP_X_VIGILO_KEY'];
    }
    return isset($_GET['key']) && is_string($_GET['key']) ? $_GET['key'] : null;
}

/*
 * Photo pass: an <img> cannot send a header, so acl.php gives the moderators a temporary pass
 * for the photos ("<role_id>-<expiry>-<signature>", parameter "pkey" of get_photo.php and
 * generate_panel.php). It stops with its expiry, or as soon as the key or the role changes.
 */
define('VIGILO_PHOTO_PASS_HOURS', 24);

function photo_pass_signature($db, $role, $exp)
{
    return hash_hmac('sha256', 'pass|' . intval($role['role_id']) . '|' . intval($exp) . '|' . $role['role_name'] . '|' . $role['role_key'], photo_link_secret($db));
}

function photo_pass_create($db, $key)
{
    $query = mysqli_query($db, "SELECT role_id, role_name, role_key FROM obs_roles WHERE " . role_key_sql($db, $key) . " AND role_name IN ('admin', 'moderator') LIMIT 1");
    $role  = $query ? mysqli_fetch_assoc($query) : null;
    if (!$role) {
        return null;
    }
    $exp = time() + VIGILO_PHOTO_PASS_HOURS * 3600;
    return array('pass' => intval($role['role_id']) . '-' . $exp . '-' . photo_pass_signature($db, $role, $exp), 'expires' => $exp);
}

function photo_pass_valid($db, $pass)
{
    if (!is_string($pass) || !preg_match('/^(\d{1,10})-(\d{1,12})-([0-9a-f]{64})$/', $pass, $m) || intval($m[2]) < time()) {
        return false;
    }
    $query = mysqli_query($db, "SELECT * FROM obs_roles WHERE role_id = " . intval($m[1]) . " AND role_name IN ('admin', 'moderator') LIMIT 1");
    $role  = $query ? mysqli_fetch_assoc($query) : null;
    if (!$role || (string) $role['role_key'] === '' || (!empty($role['role_key_expires']) && $role['role_key_expires'] < time())) {
        return false;
    }
    return hash_equals(photo_pass_signature($db, $role, $m[2]), $m[3]);
}

/* Secret of the author of an observation or of a resolution (128 random bits) */
function vigilo_secret_id()
{
    return bin2hex(random_bytes(16));
}

/* Integer setting (obs_config), $default if missing */
function vigilo_config_int($db, $param, $default = 0)
{
    $query = mysqli_query($db, "SELECT config_value FROM obs_config WHERE config_param = '" . mysqli_real_escape_string($db, $param) . "' LIMIT 1");
    $row   = $query ? mysqli_fetch_assoc($query) : null;
    return $row && is_numeric($row['config_value']) ? intval($row['config_value']) : $default;
}

/* Redirects never leave https (an http address, e.g. an internal one, can still redirect to http) */
function vigilo_curl_protocols($ch, $url)
{
    curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
    curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, stripos((string) $url, 'https://') === 0 ? CURLPROTO_HTTPS : (CURLPROTO_HTTP | CURLPROTO_HTTPS));
}

/* Login of the account owning an API key (for the audit log of the public routes); '' if none */
function role_login_for_key($db, $key)
{
    if ($key === null || $key === '') {
        return '';
    }
    $query = mysqli_query($db, "SELECT role_login FROM obs_roles WHERE " . role_key_sql($db, $key) . " LIMIT 1");
    if ($query && $row = mysqli_fetch_assoc($query)) {
        return (string) $row['role_login'];
    }
    return '';
}

/*
 * Street of an address without its house number ("5 bis, Avenue de Lodève" => "Avenue de Lodève"),
 * spaces collapsed. vigilo_street_key() is the key to compare streets: without case, accents,
 * spaces nor punctuation ("avenue de lodève" = "Avenue De Lodeve" = "5 avenue de lodeve").
 */
function vigilo_street_name($address)
{
    $street = preg_replace('/^\s*\d+\s*(?:[-\/]\s*\d+\s*)?(?:bis|ter|quater|[a-d](?![\p{L}\x{2019}\x27]))?\s*,?\s*/iu', '', (string) $address);
    return trim(preg_replace('/\s+/u', ' ', $street));
}

/* Lowercase text without accents (comparisons of streets and cities) */
function vigilo_ascii_lower($text)
{
    $name = function_exists('mb_strtolower') ? mb_strtolower((string) $text, 'UTF-8') : strtolower((string) $text);
    return strtr($name, array('à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e',
                               'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ó' => 'o', 'ò' => 'o',
                               'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
                               'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss', 'À' => 'a', 'Â' => 'a', 'Ç' => 'c', 'É' => 'e', 'È' => 'e',
                               'Ê' => 'e', 'Î' => 'i', 'Ï' => 'i', 'Ô' => 'o', 'Û' => 'u', 'Ù' => 'u', 'Œ' => 'oe'));
}

/* Types of streets: abbreviation or lowercase form (without accents) => full name */
function vigilo_street_types()
{
    return array('rue' => 'Rue', 'r' => 'Rue', 'avenue' => 'Avenue', 'av' => 'Avenue', 'ave' => 'Avenue', 'avn' => 'Avenue',
                 'boulevard' => 'Boulevard', 'bd' => 'Boulevard', 'bld' => 'Boulevard', 'blvd' => 'Boulevard', 'bvd' => 'Boulevard', 'boul' => 'Boulevard',
                 'place' => 'Place', 'pl' => 'Place', 'chemin' => 'Chemin', 'ch' => 'Chemin', 'chem' => 'Chemin', 'che' => 'Chemin',
                 'route' => 'Route', 'rte' => 'Route', 'impasse' => 'Impasse', 'imp' => 'Impasse', 'allee' => 'Allée', 'all' => 'Allée',
                 'cours' => 'Cours', 'crs' => 'Cours', 'quai' => 'Quai', 'qu' => 'Quai', 'square' => 'Square', 'sq' => 'Square',
                 'faubourg' => 'Faubourg', 'fg' => 'Faubourg', 'fbg' => 'Faubourg', 'passage' => 'Passage', 'pass' => 'Passage',
                 'esplanade' => 'Esplanade', 'esp' => 'Esplanade', 'promenade' => 'Promenade', 'prom' => 'Promenade',
                 'rond-point' => 'Rond-point', 'rpt' => 'Rond-point', 'carrefour' => 'Carrefour', 'carr' => 'Carrefour',
                 'ruelle' => 'Ruelle', 'sentier' => 'Sentier', 'sente' => 'Sente', 'voie' => 'Voie', 'parvis' => 'Parvis',
                 'traverse' => 'Traverse', 'tra' => 'Traverse', 'montee' => 'Montée', 'mte' => 'Montée', 'rampe' => 'Rampe',
                 'pont' => 'Pont', 'port' => 'Port', 'parc' => 'Parc', 'jardin' => 'Jardin', 'cite' => 'Cité', 'residence' => 'Résidence',
                 'res' => 'Résidence', 'lotissement' => 'Lotissement', 'lot' => 'Lotissement', 'hameau' => 'Hameau', 'ham' => 'Hameau',
                 'mail' => 'Mail', 'piste' => 'Piste', 'zone' => 'Zone', 'za' => 'ZA', 'zi' => 'ZI', 'zac' => 'ZAC');
}

/* Type of the street written in full with a capital ("bd Victor Hugo" -> "Boulevard Victor Hugo"), the rest kept */
function vigilo_street_type_normalize($street)
{
    $street = (string) $street;
    if (!preg_match('/^\s*([\p{L}]+(?:-[\p{L}]+)?)(\.?)(?=\s|$)(.*)$/su', $street, $m)) {
        return $street;
    }
    $types = vigilo_street_types();
    $key   = vigilo_ascii_lower($m[1]);
    // A one-letter abbreviation needs its dot or a following word ("r. X", "r X"), never alone
    if (!isset($types[$key]) || trim($m[3]) === '') {
        return $street;
    }
    return $types[$key] . ' ' . ltrim($m[3]);
}

function vigilo_street_key($address)
{
    $name = vigilo_ascii_lower(vigilo_street_type_normalize(vigilo_street_name($address)));
    return preg_replace('/[^a-z0-9]+/', '', $name);
}

/*
 * Observations per street: street name => count, the same street written differently grouped
 * (vigilo_street_key()), shown with its most frequent spelling; sorted by count.
 */
function vigilo_count_streets($addresses)
{
    $groups = array();
    foreach ($addresses as $address) {
        $name = vigilo_street_name($address);
        $key  = vigilo_street_key($name);
        if ($key === '') {
            continue;
        }
        if (!isset($groups[$key])) {
            $groups[$key] = array('count' => 0, 'names' => array());
        }
        $groups[$key]['count']++;
        $groups[$key]['names'][$name] = (isset($groups[$key]['names'][$name]) ? $groups[$key]['names'][$name] : 0) + 1;
    }
    $streets = array();
    foreach ($groups as $group) {
        arsort($group['names']);
        reset($group['names']);
        $streets[(string) key($group['names'])] = $group['count'];
    }
    arsort($streets);
    return $streets;
}

function flatstring($string)
{
    return str_replace(' ', '', str_replace('-', '', strtolower(trim($string))));
}

function generategroups($filter = array('distance' => 500, 'fdistance' => 0, 'fcategorie' => 0, 'faddress' => 0))
{
    global $db;
    $query  = mysqli_query($db, "SELECT * FROM obs_list");
    $groups = array();
    while ($result = mysqli_fetch_array($query)) {
        $in_group        = 0;
        $token           = $result['obs_token'];
        $categorie       = $result['obs_categorie'];
        $coordinates_lat = $result['obs_coordinates_lat'];
        $coordinates_lon = $result['obs_coordinates_lon'];
        $address         = $result['obs_address_string'];
        $cityid          = $result['obs_city'];
        $citycondition   = True;
        
        foreach ($groups as $key => $value) {
            if ($cityid != "0") {
                if ($cityid == $value['cityid']) {
                    $citycondition = True;
                } else {
                    $citycondition = False;
                }
            }
            
            if ($value['categorie'] == $categorie OR $filter['fcategorie'] == 0) {
                if (((flatstring($value['address_string']) == flatstring($address) && $citycondition) OR $filter['faddress'] == 0) OR (distance($value['coordinates_lat'], $value['coordinates_lon'], $coordinates_lat, $coordinates_lon, $unit = 'm') < $filter['distance'] OR $filter['fdistance'] == 0)) {
                    $groups[$key]['tokens'][] = $token;
                    $groups[$key]['count']++;
                    $in_group = 1;
                    break;
                }
            }
        }
        if ($in_group == 0) {
            $groups[] = array(
                "cityid" => $cityid,
                "categorie" => $categorie,
                'address_string' => $address,
                'coordinates_lat' => $coordinates_lat,
                'coordinates_lon' => $coordinates_lon,
                'tokens' => array(
                    $token
                ),
                'count' => 1
            );
        }
    }
    return $groups;
}

function sameas($token, $filter = array())
{
    global $db;

    $token       = mysqli_real_escape_string($db, $token);
    $tokenquery  = mysqli_query($db, "SELECT obs_categorie,obs_address_string,obs_city,obs_coordinates_lat,obs_coordinates_lon FROM obs_list WHERE obs_token='" . $token . "' LIMIT 1");
    $tokenresult = mysqli_fetch_array($tokenquery);
    
    $similar = array();
    if (!$tokenresult) {
        return $similar;
    }
    
    $where = '';
    if ($filter['fcategorie'] == 1) {
        $where .= "obs_categorie='" . intval($tokenresult['obs_categorie']) . "' AND ";
    }
    if ($filter['faddress'] == 1) {
        $where .= "obs_city='" . intval($tokenresult['obs_city']) . "' AND ";
    }
    $where .= "1";
    
    $tokenfilterquery = mysqli_query($db, "SELECT obs_token,obs_categorie,obs_address_string,obs_coordinates_lat,obs_coordinates_lon FROM obs_list WHERE " . $where);
    
    while ($tokenfilterresult = mysqli_fetch_array($tokenfilterquery)) {
        if ((flatstring($tokenresult['obs_address_string']) == flatstring($tokenfilterresult['obs_address_string']) AND $filter['faddress']) OR (distance($tokenresult['obs_coordinates_lat'], $tokenresult['obs_coordinates_lon'], $tokenfilterresult['obs_coordinates_lat'], $tokenfilterresult['obs_coordinates_lon'], $unit = 'm') < $filter['distance'] AND $filter['fdistance'])) {
            $similar[] = $tokenfilterresult['obs_token'];
        }
    }
    return $similar;
}

/* https://www.drupal.org/forum/support/post-installation/2013-07-16/removing-emoji-code */
function removeEmoji($text)
{
    
    $clean_text = "";
    
    // Match Emoticons
    $regexEmoticons = '/[\x{1F600}-\x{1F64F}]/u';
    $clean_text     = preg_replace($regexEmoticons, '', $text);
    
    // Match Miscellaneous Symbols and Pictographs
    $regexSymbols = '/[\x{1F300}-\x{1F5FF}]/u';
    $clean_text   = preg_replace($regexSymbols, '', $clean_text);
    
    // Match Transport And Map Symbols
    $regexTransport = '/[\x{1F680}-\x{1F6FF}]/u';
    $clean_text     = preg_replace($regexTransport, '', $clean_text);
    
    // Match flags (iOS)
    $regexFlag  = '/[\x{1F1E0}-\x{1F1FF}]/u';
    $clean_text = preg_replace($regexFlag, '', $clean_text);
    
    
    return $clean_text;
}

function jsonError($prefix, $error_msg, $internal_code = "Unknown", $http_status_code = 500, $severity = "FATAL")
{
    error_log('[' . $severity . '] ' . $prefix . ': ' . $internal_code . ' - ' . $error_msg);
    if ($severity == "FATAL") {
        $json = array(
            "error" => array(
                'status' => $http_status_code,
                "code" => $internal_code,
                "message" => $error_msg
            )
        );
        http_response_code($http_status_code);
        echo json_encode($json, JSON_PRETTY_PRINT);
        exit();
    }
}

/*
 * JSON document from a remote URL, cached on disk for $ttl seconds.
 * When the remote is unreachable, the last cached copy is used (even if older), so
 * that a GitHub outage does not break the panels.
 */
function getCachedRemoteJson($url, $cache_name, $ttl = 86400)
{
    global $config;

    $cache_dir  = dirname(__FILE__) . '/../' . $config['DATA_PATH'] . 'caches/';
    $cache_file = $cache_dir . 'remote_' . preg_replace('/[^a-z0-9_]/', '', $cache_name) . '.json';

    if (file_exists($cache_file) && filemtime($cache_file) > time() - $ttl) {
        $data = json_decode(file_get_contents($cache_file), true);
        if (is_array($data)) {
            return $data;
        }
    }

    $content = getWebContent($url);
    $data    = $content ? json_decode($content, true) : null;
    if (is_array($data)) {
        @file_put_contents($cache_file, $content, LOCK_EX);
        return $data;
    }

    if (file_exists($cache_file)) {
        $data = json_decode(file_get_contents($cache_file), true);
        if (is_array($data)) {
            return $data;
        }
    }
    return array();
}

/* Categories shared by every instance (vigilo-conf, categorielist.json) */
function getNationalCategoriesList()
{
    global $config;
    return getCachedRemoteJson($config['CATEGORIES_NATIONAL_URL'], 'categories', 3600);
}

/*
 * Categories of this instance, same format as categorielist.json: the national ones,
 * those disabled by the admin having "catdisable": true (still listed: the existing
 * observations keep their name), then the categories added by the instance
 * ("catcustom": true). See admin page "Catégories" and get_categories.php.
 */
function getCategoriesList()
{
    global $db;
    $local = array();
    $query = mysqli_query($db, "SELECT * FROM obs_categories ORDER BY cat_id");
    while ($query && ($row = mysqli_fetch_assoc($query))) {
        $local[intval($row['cat_id'])] = $row;
    }
    // Allowed user types per category of the instance (#382, since 0.0.43), empty = all
    $cat_usertypes = array();
    $query = mysqli_query($db, "SELECT cat_id, ut_id FROM obs_category_usertypes ORDER BY cat_id, ut_id");
    while ($query && ($row = mysqli_fetch_assoc($query))) {
        $cat_usertypes[intval($row['cat_id'])][] = intval($row['ut_id']);
    }
    $list = array();
    foreach (getNationalCategoriesList() as $category) {
        if (!is_array($category) || !isset($category['catid'])) {
            continue;
        }
        $id = intval($category['catid']);
        if (isset($local[$id]) && !$local[$id]['cat_custom'] && $local[$id]['cat_disabled']) {
            $category['catdisable'] = true;
        }
        if (isset($local[$id])) {
            category_enddate_fields($category, $local[$id]);
        }
        $list[] = $category;
        if (isset($local[$id]) && !$local[$id]['cat_custom']) {
            unset($local[$id]);
        }
    }
    foreach ($local as $id => $row) {
        if (!$row['cat_custom']) {
            continue;
        }
        $category = array(
            'catcolor'       => (string) $row['cat_color'],
            'catid'          => $id,
            'catname'        => (string) $row['cat_name'],
            'catresolvable'  => (bool) $row['cat_resolvable'],
            'catcustom'      => true,
        );
        if ((string) $row['cat_name_en'] !== '') {
            $category['catname_en_US'] = (string) $row['cat_name_en'];
        }
        if ($row['cat_disabled']) {
            $category['catdisable'] = true;
        }
        category_enddate_fields($category, $row);
        if (!empty($cat_usertypes[$id])) {
            $category['catusertypes'] = $cat_usertypes[$id];
        }
        $list[] = $category;
    }
    return $list;
}

/*
 * Attach the estimated end-date default of a category (#383, exposed since 0.0.43) to its
 * get_categories entry, from its obs_categories row. Additive: added only when enabled
 * ('obs' or 'pub'); absent means disabled, the web app then greys / hides the field.
 */
function category_enddate_fields(&$category, $row)
{
    if (!isset($row['cat_enddate_mode'])) {
        return;
    }
    $mode = (string) $row['cat_enddate_mode'];
    if ($mode !== 'obs' && $mode !== 'pub') {
        return;
    }
    $category['catenddatemode'] = $mode;
    $category['catenddatedays'] = isset($row['cat_enddate_days']) ? intval($row['cat_enddate_days']) : 0;
}

/* User types shared by every instance (vigilo-conf, usertypelist.json), since 0.0.43 */
function getNationalUsertypesList()
{
    global $config;
    return getCachedRemoteJson($config['USERTYPES_NATIONAL_URL'], 'usertypes', 3600);
}

/* Subtype ids disabled by this instance (obs_usersubtypes), as a set stid => true. */
function usersubtype_disabled_ids($db)
{
    $ids   = array();
    $query = mysqli_query($db, "SELECT st_id FROM obs_usersubtypes WHERE st_disabled = 1");
    while ($query && ($row = mysqli_fetch_assoc($query))) {
        $ids[intval($row['st_id'])] = true;
    }
    return $ids;
}

/*
 * User types of an observation (#382). Since 0.0.43 the list comes from the national file
 * (vigilo-conf, usertypelist.json) merged with this instance's disables: obs_usertypes for a type,
 * obs_usersubtypes for a subtype. Each type carries its subtypes. Types propres to the instance
 * created before 0.0.43 (ut_custom = 1) stay listed. Read by the applications through
 * get_usertypes.php, same spirit as get_categories.php.
 */
function getUsertypesList()
{
    global $db;
    // Instance overrides: disabled flag per type id, and any legacy custom type (ut_custom = 1)
    $local = array();
    $q     = mysqli_query($db, "SELECT * FROM obs_usertypes ORDER BY ut_order, ut_id");
    while ($q && ($row = mysqli_fetch_assoc($q))) {
        $local[intval($row['ut_id'])] = $row;
    }
    $sub_off = usersubtype_disabled_ids($db);
    // Configured default user type (since 0.0.43): the web app pre-checks it at creation. 0 = none.
    $default_ut = 0;
    $dq = mysqli_query($db, "SELECT config_value FROM obs_config WHERE config_param = 'vigilo_usertype_default' LIMIT 1");
    $dr = $dq ? mysqli_fetch_assoc($dq) : null;
    if ($dr && is_numeric($dr['config_value'])) {
        $default_ut = intval($dr['config_value']);
    }
    $list  = array();
    $order = 0;
    foreach (getNationalUsertypesList() as $type) {
        if (!is_array($type) || !isset($type['utid'])) {
            continue;
        }
        $id       = intval($type['utid']);
        $order++;
        $disabled = !empty($type['utdisable']) || (isset($local[$id]) && !empty($local[$id]['ut_disabled']));
        $usertype = array(
            'utid'     => $id,
            'utname'   => (string) $type['utname'],
            'utorder'  => $order,
            'utcustom' => false,
        );
        if (isset($type['utname_en_US']) && (string) $type['utname_en_US'] !== '') {
            $usertype['utname_en_US'] = (string) $type['utname_en_US'];
        }
        if ($disabled) {
            $usertype['utdisable'] = true;
        }
        if ($default_ut > 0 && $id === $default_ut && !$disabled) {
            $usertype['utdefault'] = true;
        }
        $out_sub  = array();
        $subtypes = (isset($type['utsubtypes']) && is_array($type['utsubtypes'])) ? $type['utsubtypes'] : array();
        foreach ($subtypes as $sub) {
            if (!is_array($sub) || !isset($sub['stid'])) {
                continue;
            }
            $sid   = intval($sub['stid']);
            $entry = array('stid' => $sid, 'stname' => (string) $sub['stname']);
            if (isset($sub['stname_en_US']) && (string) $sub['stname_en_US'] !== '') {
                $entry['stname_en_US'] = (string) $sub['stname_en_US'];
            }
            if (!empty($sub['stdisable']) || isset($sub_off[$sid])) {
                $entry['stdisable'] = true;
            }
            $out_sub[] = $entry;
        }
        if (count($out_sub) > 0) {
            $usertype['utsubtypes'] = $out_sub;
        }
        $list[] = $usertype;
        unset($local[$id]);
    }
    // Legacy types propres to the instance (created before 0.0.43), still listed
    foreach ($local as $id => $row) {
        if (empty($row['ut_custom'])) {
            continue; // a disable override row with no matching national type: ignored
        }
        $order++;
        $usertype = array(
            'utid'     => intval($id),
            'utname'   => (string) $row['ut_name'],
            'utorder'  => $order,
            'utcustom' => true,
        );
        if ((string) $row['ut_name_en'] !== '') {
            $usertype['utname_en_US'] = (string) $row['ut_name_en'];
        }
        if (!empty($row['ut_disabled'])) {
            $usertype['utdisable'] = true;
        } elseif ($default_ut > 0 && intval($id) === $default_ut) {
            $usertype['utdefault'] = true;
        }
        $list[] = $usertype;
    }
    return $list;
}

/* Ids of the user types active for this instance (not disabled), ordered. */
function usertype_active_ids($db)
{
    $ids = array();
    foreach (getUsertypesList() as $type) {
        if (empty($type['utdisable'])) {
            $ids[] = intval($type['utid']);
        }
    }
    return $ids;
}

/* stid => utid for the active subtypes of active types (to validate an observation / the admin). */
function usersubtype_active_map($db)
{
    $map = array();
    foreach (getUsertypesList() as $type) {
        if (!empty($type['utdisable']) || empty($type['utsubtypes'])) {
            continue;
        }
        foreach ($type['utsubtypes'] as $sub) {
            if (empty($sub['stdisable'])) {
                $map[intval($sub['stid'])] = intval($type['utid']);
            }
        }
    }
    return $map;
}

/*
 * User types allowed for a category (#382, since 0.0.43): list of utid, empty = all allowed.
 * National categories: from catusertypes of the national list. Categories propres to the instance:
 * from obs_category_usertypes (set in the admin).
 */
function category_allowed_usertypes($db, $catid)
{
    $catid = intval($catid);
    foreach (getNationalCategoriesList() as $category) {
        if (is_array($category) && isset($category['catid']) && intval($category['catid']) === $catid) {
            if (isset($category['catusertypes']) && is_array($category['catusertypes'])) {
                return array_values(array_unique(array_map('intval', $category['catusertypes'])));
            }
            return array();
        }
    }
    $ids   = array();
    $query = mysqli_query($db, "SELECT ut_id FROM obs_category_usertypes WHERE cat_id = " . $catid);
    while ($query && ($row = mysqli_fetch_assoc($query))) {
        $ids[] = intval($row['ut_id']);
    }
    return $ids;
}

/* User type ids of one observation (join table), ordered by id. */
function usertypes_of_observation($db, $obsid)
{
    $ids   = array();
    $query = mysqli_query($db, "SELECT ut_id FROM obs_observation_usertypes WHERE obs_id = " . intval($obsid) . " ORDER BY ut_id");
    while ($query && ($row = mysqli_fetch_assoc($query))) {
        $ids[] = intval($row['ut_id']);
    }
    return $ids;
}

/* Subtype ids of one observation (#382 subtypes, join table), since 0.0.43. */
function usersubtypes_of_observation($db, $obsid)
{
    $ids   = array();
    $query = mysqli_query($db, "SELECT st_id FROM obs_observation_usersubtypes WHERE obs_id = " . intval($obsid) . " ORDER BY st_id");
    while ($query && ($row = mysqli_fetch_assoc($query))) {
        $ids[] = intval($row['st_id']);
    }
    return $ids;
}

/*
 * Replace the user types of an observation by the given ids (kept only if active). Used by
 * create_issue.php and the admin.
 */
function set_usertypes_of_observation($db, $obsid, $ids)
{
    $obsid  = intval($obsid);
    $active = usertype_active_ids($db);
    mysqli_query($db, "DELETE FROM obs_observation_usertypes WHERE obs_id = " . $obsid);
    foreach (array_unique(array_map('intval', (array) $ids)) as $utid) {
        if (in_array($utid, $active, true)) {
            mysqli_query($db, "INSERT IGNORE INTO obs_observation_usertypes (obs_id, ut_id) VALUES (" . $obsid . ", " . intval($utid) . ")");
        }
    }
}

/*
 * Replace the subtypes of an observation by the given ids. A subtype is kept only if it is active
 * and its parent type is among the given (active) type ids. Used by create_issue and the admin.
 */
function set_usersubtypes_of_observation($db, $obsid, $subtype_ids, $type_ids)
{
    $obsid = intval($obsid);
    $map   = usersubtype_active_map($db); // stid => utid (active)
    $types = array_map('intval', (array) $type_ids);
    mysqli_query($db, "DELETE FROM obs_observation_usersubtypes WHERE obs_id = " . $obsid);
    foreach (array_unique(array_map('intval', (array) $subtype_ids)) as $sid) {
        if (isset($map[$sid]) && in_array($map[$sid], $types, true)) {
            mysqli_query($db, "INSERT IGNORE INTO obs_observation_usersubtypes (obs_id, st_id) VALUES (" . $obsid . ", " . $sid . ")");
        }
    }
}

/*
 * Per-category default for the estimated end date (#383): array('mode' => 'none'|'obs'|'pub',
 * 'days' => int). A category without a row defaults to 'none'.
 */
function category_enddate_default($db, $catid)
{
    $query = mysqli_query($db, "SELECT cat_enddate_mode, cat_enddate_days FROM obs_categories WHERE cat_id = " . intval($catid) . " LIMIT 1");
    $row   = $query ? mysqli_fetch_assoc($query) : null;
    $mode  = ($row && in_array($row['cat_enddate_mode'], array('obs', 'pub'), true)) ? $row['cat_enddate_mode'] : 'none';
    $days  = ($row && is_numeric($row['cat_enddate_days'])) ? max(0, intval($row['cat_enddate_days'])) : 0;
    return array('mode' => $mode, 'days' => $days);
}

/* Is the shared configuration another one than vigilo-conf (VIGILO_CONF_URL)? */
function vigilo_conf_is_custom()
{
    global $config;
    return $config['VIGILO_CONF_URL'] !== VIGILO_CONF_DEFAULT_URL;
}

/* Name of the instance in vigilo-conf (citylist.json) for a scope, used for links to the web app */
function getInstanceNameFromFirebase($scope)
{
    global $config;
    // A custom configuration (demo) lists a new scope within minutes
    $citylist_list = getCachedRemoteJson($config['VIGILO_CONF_URL'] . '/citylist.json', 'citylist', vigilo_conf_is_custom() ? 300 : 86400);
    foreach ($citylist_list as $key => $value) {
        if (isset($value['scope']) && $value['scope'] == $scope) {
            return $key;
        }
    }
    return False;
}

function getWebContent($url) {

  $curl = curl_init($url);
  curl_setopt($curl, CURLOPT_USERAGENT, "Vigilo-Backend/" . BACKEND_VERSION . " (+https://github.com/jesuisundesdeux/vigilo-backend)");
  curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
  // A slow remote (GitHub, categories) must not hang the API or the admin
  curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 5);
  curl_setopt($curl, CURLOPT_TIMEOUT, 10);
  curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
  vigilo_curl_protocols($curl, $url);
  curl_setopt($curl, CURLOPT_MAXREDIRS, 3);
  $data = curl_exec($curl);
  $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
  if (PHP_VERSION_ID < 80000) {
      curl_close($curl); // no-op since PHP 8.0, deprecated in 8.5
  }
  if ($data === false || $code >= 400) {
      return false;
  }
  return $data;
}

/*
 * Signed links to the original photo of an observation (not pixelated, even before
 * moderation), for the webhooks sent to the moderators: get_photo.php?token=&exp=&sig=,
 * sig = HMAC-SHA256(token|exp) with a secret of the instance (obs_config
 * vigilo_photo_link_secret, created on first use). A link stops working at "exp"
 * (Unix time) or when the secret is deleted.
 */
define('VIGILO_PHOTO_LINK_DAYS', 7);

function photo_link_secret($db)
{
    $query = mysqli_query($db, "SELECT config_value FROM obs_config WHERE config_param = 'vigilo_photo_link_secret' ORDER BY config_id LIMIT 1");
    $row   = $query ? mysqli_fetch_assoc($query) : null;
    if ($row && strlen((string) $row['config_value']) >= 32) {
        return (string) $row['config_value'];
    }
    $secret = bin2hex(random_bytes(32));
    mysqli_query($db, "DELETE FROM obs_config WHERE config_param = 'vigilo_photo_link_secret'");
    mysqli_query($db, "INSERT INTO obs_config (config_param, config_value) VALUES ('vigilo_photo_link_secret', '" . $secret . "')");
    return $secret;
}

function photo_link_signature($db, $token, $exp)
{
    return hash_hmac('sha256', (string) $token . '|' . intval($exp), photo_link_secret($db));
}

/* Query string of a signed link to the original photo, valid VIGILO_PHOTO_LINK_DAYS days */
function photo_signed_query($db, $token)
{
    $exp = time() + VIGILO_PHOTO_LINK_DAYS * 86400;
    return 'token=' . rawurlencode($token) . '&exp=' . $exp . '&sig=' . photo_link_signature($db, $token, $exp);
}

/* Is this signed link valid (right signature, not expired)? */
function photo_signed_valid($db, $token, $exp, $sig)
{
    if (!is_string($sig) || !preg_match('/^[0-9a-f]{64}$/', $sig) || !is_numeric($exp) || intval($exp) < time()) {
        return false;
    }
    return hash_equals(photo_link_signature($db, $token, $exp), $sig);
}

/*
 * Public display mode of the photo of a non-approved observation (vigilo_shownonapproved):
 * 'substitute' = a generic substitute image instead of the real photo; anything else
 * (empty, '0' = not shown but a direct hit is still pixelated, legacy '1', 'pixelated') = the
 * real photo, pixelated. Admins/moderators and the author always get the real photo (caller side).
 */
function vigilo_nonapproved_photo_mode($db)
{
    $query = mysqli_query($db, "SELECT config_value FROM obs_config WHERE config_param='vigilo_shownonapproved' LIMIT 1");
    $row   = $query ? mysqli_fetch_assoc($query) : null;
    return ($row && isset($row['config_value']) && (string) $row['config_value'] === 'substitute') ? 'substitute' : 'pixelated';
}

/*
 * Banner (announcement) configured in the admin and shown by the web app.
 * Types a banner can have (severity): add one here and a matching style in the web app
 * (theme.scss / dark.scss) to offer a new type. The first one is the default.
 */
function vigilo_banner_types()
{
    return array('info', 'success', 'warning', 'alert');
}

/* Display modes a banner can have */
function vigilo_banner_displays()
{
    return array('banner', 'modal', 'both');
}

/* All the banners (obs_banners), newest first, for the admin page */
function vigilo_banners_all($db)
{
    $banners = array();
    $query   = mysqli_query($db, "SELECT * FROM obs_banners ORDER BY banner_created DESC, banner_id DESC");
    while ($query && $row = mysqli_fetch_assoc($query)) {
        $banners[] = $row;
    }
    return $banners;
}

/* A banner row formatted for the web app (get_banner.php response) */
function vigilo_banner_format($row)
{
    $types   = vigilo_banner_types();
    $type    = in_array($row['banner_type'], $types, true) ? $row['banner_type'] : $types[0];
    $display = in_array($row['banner_display'], vigilo_banner_displays(), true) ? $row['banner_display'] : 'banner';
    $start   = intval($row['banner_start']) ? date('Y-m-d\TH:i', intval($row['banner_start'])) : '';
    $end     = intval($row['banner_end']) ? date('Y-m-d\TH:i', intval($row['banner_end'])) : '';
    $persistent = intval($row['banner_persistent']) ? 1 : 0;   // shown again on every start even after being closed
    $title      = (string) $row['banner_title'];               // optional bold title shown above the message
    return array(
        // content hash: changes when the admin edits the banner, so a dismissed banner shows again
        'id'         => substr(md5($row['banner_id'] . '|' . $title . '|' . $row['banner_message'] . '|' . $type . '|' . $row['banner_start'] . '|' . $row['banner_end'] . '|' . $display . '|' . $persistent), 0, 12),
        'type'       => $type,
        'title'      => $title,
        'message'    => (string) $row['banner_message'],
        'display'    => $display,
        'start'      => $start,
        'end'        => $end,
        'persistent' => $persistent,
    );
}

/*
 * All the banners to show right now for a given scope (obs_scopes id, 0/none = only banners that
 * target every scope), most recently started first. Active = enabled, within its optional start/end
 * window, and targeting this scope (banner_scopes empty = all scopes). The web app can show several at
 * once (e.g. a bar and a window from two different banners); it picks one per display channel.
 */
function vigilo_banners_active($db, $scope_id = 0)
{
    $now      = time();
    $scope_id = intval($scope_id);
    $query    = mysqli_query($db, "SELECT * FROM obs_banners
        WHERE banner_enabled = 1
          AND (banner_start = 0 OR banner_start <= $now)
          AND (banner_end = 0 OR banner_end >= $now)
          AND (banner_scopes = '' OR FIND_IN_SET($scope_id, banner_scopes))
        ORDER BY banner_start DESC, banner_id DESC");
    $banners = array();
    while ($query && $row = mysqli_fetch_assoc($query)) {
        if (trim($row['banner_message']) === '') {
            continue;
        }
        $banners[] = vigilo_banner_format($row);
    }
    return $banners;
}
