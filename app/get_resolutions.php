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
 * Resolutions of a published observation (#388): status, history of the statuses, other
 * observations of the resolution. The photo is only given once the resolution is validated
 * (status 1), and the comment once a member of the staff has handled it (not for status 4,
 * "reported as resolved", which anybody can send).
 */

$cwd = dirname(__FILE__);

require_once("{$cwd}/includes/common.php");
require_once("{$cwd}/includes/functions.php");

header('BACKEND_VERSION: ' . BACKEND_VERSION);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

$error_prefix = 'GET_RESOLUTIONS';

if (!isset($_GET['token']) || !is_string($_GET['token']) || $_GET['token'] === '') {
    jsonError($error_prefix, "Missing token", "MISSINGARGUMENT", 400);
}

$obs_query = mysqli_query($db, "SELECT obs_id, obs_token FROM obs_list WHERE obs_token = '" . mysqli_real_escape_string($db, $_GET['token']) . "' AND obs_approved = 1 AND obs_complete = 1 LIMIT 1");
$obs       = $obs_query ? mysqli_fetch_assoc($obs_query) : null;
if (!$obs) {
    // Same answer for an unknown observation and for one that is not published
    jsonError($error_prefix, "Observation not found", "TOKENNOTFOUND", 404);
}

$resolutions = array();
$query = mysqli_query($db, "SELECT obs_resolutions.* FROM obs_resolutions
                            INNER JOIN obs_resolutions_tokens ON restok_resolutionid = resolution_id
                            WHERE restok_observationid = " . intval($obs['obs_id']) . " AND resolution_status <> 0
                            ORDER BY " . resolution_rank_sql('resolution_status') . " DESC, resolution_time DESC");
while ($query && $row = mysqli_fetch_assoc($query)) {
    $id     = intval($row['resolution_id']);
    $status = intval($row['resolution_status']);

    $history       = array();
    $history_query = mysqli_query($db, "SELECT history_status, history_time FROM obs_resolutions_history WHERE history_resolutionid = " . $id . " ORDER BY history_time, history_id");
    while ($history_query && $step = mysqli_fetch_assoc($history_query)) {
        $history[] = array('status' => intval($step['history_status']), 'time' => intval($step['history_time']));
    }

    $observations = array();
    $others_query = mysqli_query($db, "SELECT obs_token FROM obs_list INNER JOIN obs_resolutions_tokens ON restok_observationid = obs_id
                                       WHERE restok_resolutionid = " . $id . " AND obs_approved = 1 AND obs_complete = 1 ORDER BY obs_time DESC, obs_id DESC");
    while ($others_query && $other = mysqli_fetch_assoc($others_query)) {
        $observations[] = $other['obs_token'];
    }

    $resolutions[] = array(
        'status' => $status,
        'time' => intval($row['resolution_time']),
        'comment' => $status != 4 ? (string) $row['resolution_comment'] : '',
        // Token for get_photo.php?type=resolution&token=, null when there is no public photo
        'photo' => ($status == 1 && $row['resolution_withphoto'] == 1) ? $row['resolution_token'] : null,
        'history' => $history,
        'observations' => $observations
    );
}

echo json_encode(array('token' => $obs['obs_token'], 'resolutions' => $resolutions));
