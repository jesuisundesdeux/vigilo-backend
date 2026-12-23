<?php
/*
Copyright (C) 2026 Velocité Montpellier

This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 3 of the License, or
any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.    See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program; if not, write to the Free Software
Foundation, Inc., 59 Temple Place, Suite 330, Boston, MA    02111-1307    USA
*/

/*
 * Two-factor authentication of the accounts of the admin (optional, page "Double
 * authentification"): time-based codes (TOTP, RFC 6238: SHA-1, 6 digits, 30 seconds), as in the
 * usual applications. A code works once; the recovery codes are stored hashed.
 */
define('VIGILO_TOTP_ALPHABET', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567');

/* New secret: 160 random bits, in base32 */
function totp_new_secret()
{
    $secret = '';
    foreach (str_split(random_bytes(32)) as $byte) {
        $secret .= substr(VIGILO_TOTP_ALPHABET, ord($byte) & 31, 1);
    }
    return $secret;
}

function totp_base32_decode($text)
{
    $bits = '';
    foreach (str_split(strtoupper((string) $text)) as $char) {
        $value = strpos(VIGILO_TOTP_ALPHABET, $char);
        if ($char !== '' && $value !== false) {
            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }
    }
    $bytes = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) == 8) {
            $bytes .= chr(bindec($byte));
        }
    }
    return $bytes;
}

/* Code of a time step (30 seconds) */
function totp_code($secret, $step)
{
    $hash   = hash_hmac('sha1', pack('N2', intdiv($step, 4294967296), $step % 4294967296), totp_base32_decode($secret), true);
    $offset = ord(substr($hash, -1)) & 15;
    $number = unpack('N', substr($hash, $offset, 4));
    return str_pad((string) (($number[1] & 0x7fffffff) % 1000000), 6, '0', STR_PAD_LEFT);
}

/* Time step of a valid code (previous, current or next one, after $last_step), 0 if wrong */
function totp_check($secret, $code, $last_step = 0)
{
    $code = preg_replace('/\s+/', '', (string) $code);
    if ((string) $secret === '' || !preg_match('/^\d{6}$/', $code)) {
        return 0;
    }
    $now = intdiv(time(), 30);
    foreach (array($now, $now - 1, $now + 1) as $step) {
        if ($step > $last_step && hash_equals(totp_code($secret, $step), $code)) {
            return $step;
        }
    }
    return 0;
}

/* Address read by the applications (QR code) */
function totp_uri($secret, $login, $issuer)
{
    $issuer = str_replace(':', ' ', $issuer);
    return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($login) . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer);
}

/* Recovery codes: array(codes to show once, JSON of their hashes to store) */
function totp_recovery_codes()
{
    $codes  = array();
    $hashes = array();
    for ($i = 0; $i < 8; $i++) {
        $code     = implode('-', str_split(bin2hex(random_bytes(8)), 4));
        $codes[]  = $code;
        $hashes[] = totp_recovery_hash($code);
    }
    return array($codes, json_encode($hashes));
}

function totp_recovery_hash($code)
{
    return hash('sha256', preg_replace('/[^0-9a-f]/', '', strtolower((string) $code)));
}

/*
 * Second step of the login (row of obs_roles): a code of the application or a recovery code, used
 * at once. The conditions of the UPDATE refuse the same code sent twice at the same time.
 * Returns 'code', 'recovery' or ''.
 */
function totp_verify_role($db, $role, $code)
{
    $role_id = intval($role['role_id']);
    $step    = totp_check($role['role_totp_secret'], $code, intval($role['role_totp_last']));
    if ($step) {
        mysqli_query($db, "UPDATE obs_roles SET role_totp_last = " . $step . " WHERE role_id = " . $role_id . " AND role_totp_last < " . $step);
        return mysqli_affected_rows($db) == 1 ? 'code' : '';
    }
    $stored = (string) $role['role_totp_recovery'];
    $hashes = json_decode($stored, true);
    $hash   = totp_recovery_hash($code);
    if (is_array($hashes) && in_array($hash, $hashes, true)) {
        $left = json_encode(array_values(array_diff($hashes, array($hash))));
        mysqli_query($db, "UPDATE obs_roles SET role_totp_recovery = '" . mysqli_real_escape_string($db, $left) . "'
                           WHERE role_id = " . $role_id . " AND role_totp_recovery = '" . mysqli_real_escape_string($db, $stored) . "'");
        return mysqli_affected_rows($db) == 1 ? 'recovery' : '';
    }
    return '';
}

/* Turns the two-factor authentication of an account off */
function totp_disable($db, $role_id)
{
    return mysqli_query($db, "UPDATE obs_roles SET role_totp_secret = '', role_totp_last = 0, role_totp_recovery = NULL WHERE role_id = " . intval($role_id));
}
