<?php
/*
Copyright (C) 2026 Velocité Montpellier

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

/*
 * Admin security helpers: session, CSRF tokens, login throttling, audit log,
 * HTML escaping and rate limiting of the public API.
 */

/* HTML escaping for templates */
function h($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function vigilo_is_https()
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
}

/* Admin session with hardened cookie */
function vigilo_session_start()
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $params = array(
        'lifetime' => 0,
        'path' => '/',
        'secure' => vigilo_is_https(),
        'httponly' => true,
        'samesite' => 'Lax'
    );
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params($params);
    } else {
        session_set_cookie_params(0, '/; samesite=Lax', '', $params['secure'], true);
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('VIGILOADMIN');
    session_start();

    // Idle sessions expire after 8 hours, every session 24 hours after the login
    if ((isset($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > 8 * 3600)
        || (isset($_SESSION['login_time']) && time() - $_SESSION['login_time'] > VIGILO_SESSION_MAX_HOURS * 3600)) {
        $_SESSION = array();
        session_regenerate_id(true);
    }
    $_SESSION['last_activity'] = time();
}

/*
 * Session of a signed-in account. It is tied to the account as it was at the login: deleted, role or
 * login changed, new password => the session stops at its next request (vigilo_session_valid()).
 */
function vigilo_session_fingerprint($stored_password)
{
    return hash('sha256', 'session|' . $stored_password);
}

function vigilo_session_open($role)
{
    session_regenerate_id(true);
    $_SESSION = array(
        'login' => (string) $role['role_login'],
        'role' => (string) $role['role_name'],
        'role_id' => intval($role['role_id']),
        'auth' => vigilo_session_fingerprint($role['role_password']),
        'login_time' => time(),
        'last_activity' => time()
    );
}

function vigilo_session_valid($db)
{
    // Session opened by a version before 0.0.44: tied to its account now
    if (!isset($_SESSION['role_id']) && isset($_SESSION['login'], $_SESSION['role']) && $_SESSION['login'] !== '') {
        $query = mysqli_query($db, "SELECT role_id, role_password FROM obs_roles WHERE role_login = '" . mysqli_real_escape_string($db, $_SESSION['login']) . "' AND role_name = '" . mysqli_real_escape_string($db, $_SESSION['role']) . "' LIMIT 1");
        if ($query && $role = mysqli_fetch_assoc($query)) {
            $_SESSION['role_id']    = intval($role['role_id']);
            $_SESSION['auth']       = vigilo_session_fingerprint($role['role_password']);
            $_SESSION['login_time'] = time();
        }
    }
    if (isset($_SESSION['role_id'], $_SESSION['auth'], $_SESSION['login'], $_SESSION['role'])) {
        $query = mysqli_query($db, "SELECT role_login, role_name, role_password FROM obs_roles WHERE role_id = " . intval($_SESSION['role_id']) . " LIMIT 1");
        $role  = $query ? mysqli_fetch_assoc($query) : null;
        if ($role && (string) $role['role_login'] === (string) $_SESSION['login'] && (string) $role['role_name'] === (string) $_SESSION['role']
            && hash_equals((string) $_SESSION['auth'], vigilo_session_fingerprint($role['role_password']))) {
            return true;
        }
    }
    $_SESSION = array();
    session_regenerate_id(true);
    return false;
}

/* Nonce of the inline scripts of the page (Content-Security-Policy) */
function csp_nonce()
{
    static $nonce = null;
    if ($nonce === null) {
        $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
    }
    return $nonce;
}

function vigilo_admin_headers()
{
    // https only for the next 180 days, once the admin is opened with https
    if (vigilo_is_https()) {
        header('Strict-Transport-Security: max-age=15552000');
    }
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    // Scripts: files of the admin and inline ones with the nonce. Maps, Panoramax and the open data
    // used by the pages are on other sites (images, requests, frames).
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-" . csp_nonce() . "'; style-src 'self' 'unsafe-inline'; "
        . "img-src 'self' data: blob: https: http:; connect-src 'self' https:; frame-src 'self' https:; object-src 'none'; "
        . "frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
}

/* CSRF */
function csrf_token()
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field()
{
    return '<input type="hidden" name="csrf_token" value="' . h(csrf_token()) . '" />';
}

/*
 * To append to the URL of an action link: marks it to be sent as a POST with the token
 * (assets/admin.js). The token is never in an address.
 */
function csrf_query()
{
    return '&_post=1';
}

function csrf_valid()
{
    $sent = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    return !empty($_SESSION['csrf_token']) && $sent !== '' && hash_equals($_SESSION['csrf_token'], $sent);
}

/*
 * Every admin request that changes something is a POST carrying the session CSRF token
 * (a GET with an "action" is refused). Otherwise the request is neutralized: the
 * action and the posted fields are dropped and the page is displayed as is.
 */
function csrf_protect_request()
{
    $changes = $_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['action']);
    if (!$changes || ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_valid())) {
        return true;
    }
    $_POST = array();
    unset($_GET['action']);
    return false;
}

/*
 * Behind a reverse proxy not declared to the instance (VIGILO_TRUSTED_PROXIES), every visitor has the
 * address of the proxy: the limits per address then apply to everybody at once. True if this
 * request shows it: it comes from a private address, for a visitor with a public one.
 */
function vigilo_ip_is_public($ip)
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

function vigilo_proxy_undeclared()
{
    $remote = vigilo_client_ip();
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && vigilo_ip_is_public($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        return $_SERVER['HTTP_CF_CONNECTING_IP'] !== $remote;
    }
    if (vigilo_ip_is_public($remote) || empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return false;
    }
    foreach (explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']) as $ip) {
        if (vigilo_ip_is_public(trim($ip))) {
            return true;
        }
    }
    return false;
}

/* Login throttling: 5 failures per login and IP in 15 minutes */
define('VIGILO_LOGIN_MAX_FAILURES', 5);
define('VIGILO_LOGIN_WINDOW', 900);
define('VIGILO_SESSION_MAX_HOURS', 24);

function vigilo_client_ip()
{
    return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
}

function login_is_throttled($db, $login)
{
    $query = mysqli_query($db, "SELECT COUNT(*) FROM obs_login_attempts
                                WHERE attempt_time > " . (time() - VIGILO_LOGIN_WINDOW) . "
                                AND (attempt_login = '" . mysqli_real_escape_string($db, $login) . "'
                                     OR attempt_ip = '" . mysqli_real_escape_string($db, vigilo_client_ip()) . "')");
    if (!$query) {
        return false;
    }
    return mysqli_fetch_array($query)[0] >= VIGILO_LOGIN_MAX_FAILURES * 2
        || login_failures($db, $login) >= VIGILO_LOGIN_MAX_FAILURES;
}

function login_failures($db, $login)
{
    $query = mysqli_query($db, "SELECT COUNT(*) FROM obs_login_attempts
                                WHERE attempt_time > " . (time() - VIGILO_LOGIN_WINDOW) . "
                                AND attempt_login = '" . mysqli_real_escape_string($db, $login) . "'
                                AND attempt_ip = '" . mysqli_real_escape_string($db, vigilo_client_ip()) . "'");
    return $query ? mysqli_fetch_array($query)[0] : 0;
}

function login_record_failure($db, $login)
{
    mysqli_query($db, "INSERT INTO obs_login_attempts (attempt_login, attempt_ip, attempt_time)
                       VALUES ('" . mysqli_real_escape_string($db, $login) . "',
                               '" . mysqli_real_escape_string($db, vigilo_client_ip()) . "', " . time() . ")");
    mysqli_query($db, "DELETE FROM obs_login_attempts WHERE attempt_time < " . (time() - 86400));
}

function login_clear_failures($db, $login)
{
    mysqli_query($db, "DELETE FROM obs_login_attempts
                       WHERE attempt_login = '" . mysqli_real_escape_string($db, $login) . "'
                       AND attempt_ip = '" . mysqli_real_escape_string($db, vigilo_client_ip()) . "'");
}

/* Audit log of privileged actions (#75) */
// $login / $role override the session actor: used by the public API routes (approve.php,
// delete.php), which authenticate by key and have no admin session.
function audit_log($action, $target = '', $details = '', $login = null, $role = null)
{
    global $db;
    if ($login === null) {
        $login = isset($_SESSION['login']) ? $_SESSION['login'] : '';
    }
    if ($role === null) {
        $role = isset($_SESSION['role']) ? $_SESSION['role'] : '';
    }
    if (is_array($details)) {
        $details = json_encode($details, JSON_UNESCAPED_UNICODE);
    }
    mysqli_query($db, "INSERT INTO obs_audit_log (audit_time, audit_login, audit_role, audit_ip, audit_action, audit_target, audit_details)
                       VALUES (" . time() . ",
                               '" . mysqli_real_escape_string($db, $login) . "',
                               '" . mysqli_real_escape_string($db, $role) . "',
                               '" . mysqli_real_escape_string($db, vigilo_client_ip()) . "',
                               '" . mysqli_real_escape_string($db, $action) . "',
                               '" . mysqli_real_escape_string($db, $target) . "',
                               '" . mysqli_real_escape_string($db, function_exists('vigilo_truncate') ? vigilo_truncate($details, 2000) : substr((string) $details, 0, 2000)) . "')");
}

/*
 * Rate limiting of the public API (#139): at most $max requests of a kind per IP in
 * $window seconds. Uses a table so that it works with several PHP workers.
 */
function api_rate_limited($db, $kind, $max, $window)
{
    $ip  = mysqli_real_escape_string($db, vigilo_client_ip());
    $now = time();
    if (mt_rand(1, 50) === 1) {
        mysqli_query($db, "DELETE FROM obs_rate_limit WHERE rl_time < " . ($now - 86400));
    }
    $query = mysqli_query($db, "SELECT COUNT(*) FROM obs_rate_limit
                                WHERE rl_kind = '" . mysqli_real_escape_string($db, $kind) . "'
                                AND rl_ip = '" . $ip . "' AND rl_time > " . ($now - $window));
    if (!$query) {
        return false;
    }
    if (mysqli_fetch_array($query)[0] >= $max) {
        return true;
    }
    mysqli_query($db, "INSERT INTO obs_rate_limit (rl_kind, rl_ip, rl_time)
                       VALUES ('" . mysqli_real_escape_string($db, $kind) . "', '" . $ip . "', " . $now . ")");
    return false;
}

/*
 * Wrong keys and secretid of the public API: after VIGILO_AUTH_MAX_FAILURES failures from an address
 * in 10 minutes, nothing more is checked for it (no guessing).
 */
define('VIGILO_AUTH_MAX_FAILURES', 30);

function auth_blocked($db, $kind)
{
    // Undeclared proxy: everybody has the same address, a few errors would block all the moderators
    if (!vigilo_ip_is_public(vigilo_client_ip()) && vigilo_proxy_undeclared()) {
        return false;
    }
    $query = mysqli_query($db, "SELECT COUNT(*) FROM obs_rate_limit
                                WHERE rl_kind = '" . mysqli_real_escape_string($db, $kind) . "'
                                AND rl_ip = '" . mysqli_real_escape_string($db, vigilo_client_ip()) . "' AND rl_time > " . (time() - 600));
    return $query && mysqli_fetch_array($query)[0] >= VIGILO_AUTH_MAX_FAILURES;
}

function auth_failed($db, $kind)
{
    api_rate_limited($db, $kind, VIGILO_AUTH_MAX_FAILURES, 600);
}

function auth_guard($db, $kind, $error_prefix)
{
    if (auth_blocked($db, $kind)) {
        header('Retry-After: 600');
        jsonError($error_prefix, "Too many failures, please retry later", "RATELIMITED", 429);
    }
}
