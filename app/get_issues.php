<?php
/*
Copyright (C) 2019 Velocité Montpellier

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
header('Access-Control-Allow-Origin: *');

class GetIssues
{

  private $format_list = array(
    'csv' => 'text/csv',
    'json' => 'application/json; charset=utf-8',
    'geojson' => 'application/json; charset=utf-8'
  );

  private $since_unit_list = array('day', 'week', 'month', 'year');

  protected $format = 'json';
  protected $formatheader = 'application/json; charset=utf-8';
  protected $categorie = array();
  protected $usertype = array();
  protected $status = -1;
  protected $timefilter = -1;
  protected $sincefilter = null;
  protected $sinceUnitFilter = null;
  protected $token = "";
  protected $token_filters = array('distance' => 0, 'categorie' => 0, 'address' => 0);
  protected $token_filter_enabled = False;
  protected $scope = "";
  protected $count = -1;
  protected $offset = -1;
  protected $approved = -1;
  protected $cityid = -1;
  protected $authkey = -1;
  protected $returnempty = False;
  // 0: archived observations left out (default), 1: included, with their "archived" field (statistics)
  protected $archived = 0;
  // true: keep the resolved observations hidden after vigilo_resolved_hide_days (statistics)
  protected $show_resolved_hidden = False;
  protected $token_filter_distance = 0;
  protected $db;
  protected $acls;

  function __construct()
  {
    global $db;
    global $acls;
    $this->db = $db;
    $this->acls = $acls;
  }
 
  // Config value (string) of a vigilo_shownonapproved* parameter, '' if unset
  protected function configValue(string $param) : string
  {
    $query = mysqli_query($this->db, "SELECT config_value FROM obs_config WHERE config_param='" . mysqli_real_escape_string($this->db, $param) . "' LIMIT 1");
    $result = $query ? mysqli_fetch_assoc($query) : null;
    return isset($result['config_value']) ? (string) $result['config_value'] : '';
  }

  // Non-approved observations shown to the public (vigilo_shownonapproved: '0'/'' = no,
  // 'pixelated'/'substitute'/legacy '1' = yes). String comparison: safe on PHP 7 and 8.
  public function showNonApproved() : bool
  {
    $mode = $this->configValue('vigilo_shownonapproved');
    return $mode !== '' && $mode !== '0';
  }

  // Hide the text (comment, explanation) of non-approved observations shown to the public
  public function hideNonApprovedText() : bool
  {
    $v = $this->configValue('vigilo_shownonapproved_notext');
    return $v !== '' && $v !== '0';
  }

  protected function hasPhoto($token) : bool
  {
    global $config;
    return file_exists(__DIR__ . '/' . $config['DATA_PATH'] . 'images/' . basename($token) . '.jpg');
  }

  protected function isPrivileged() : bool
  {
    return isset($this->authkey) && (getrole($this->authkey, $this->acls) == "admin" || getrole($this->authkey, $this->acls) == "moderator");
  }

  public function setFormat($value) : void
  {
    if (!array_key_exists($value, $this->format_list)) {
      throw new Exception("{$value} format not available");
    }

    $this->format = $value;
    $this->formatheader = $this->format_list[$value];
  }

  public function setCategorie($value) : void
  {
    $this->categorie = explode(',', mysqli_real_escape_string($this->db, $value));
  }

  // User types (#382): filter on observations carrying at least one of these type ids
  public function setUsertype($value) : void
  {
    $this->usertype = array();
    foreach (explode(',', (string) $value) as $item) {
      if (is_numeric(trim($item)) && intval(trim($item)) > 0) {
        $this->usertype[] = intval(trim($item));
      }
    }
  }

  public function setStatus($value) : void
  {
    if (!is_numeric($value)) {
      throw new Exception("{$value} is not numeric value");
    }

    $this->status = intval($value);
  }

  public function setTimefilter($value) : void
  {
    if (!is_numeric($value)) {
      throw new Exception("{$value} is not numeric value");
    }

    $this->timefilter = intval($value);
  }

  public function setSincefilter($since, $sinceUnit) : void
  {
    if (!is_numeric($since)) {
      throw new Exception("{$since} is not numeric value");
    }
    if (!in_array($sinceUnit, $this->since_unit_list)) {
      throw new Exception("{$sinceUnit} must have one of these values : " . implode(', ', $this->since_unit_list));
    }

    $this->sincefilter = intval($since);
    $this->sinceUnitFilter = $sinceUnit;
  }

  public function setToken($value) : void
  {
    $this->token = mysqli_real_escape_string($this->db, $value);
  }

  public function setTokenFilers($filters,$fdistance=-1) {
    $filters_list = explode(',',$filters);
    foreach($filters_list as $filtername) {
      $this->token_filters[$filtername] = 1;
      $this->token_filter_enabled = True;
    }
    if(is_numeric($fdistance)) {
      $this->token_filter_distance = intval($fdistance);
    }
  }

  public function setScope($value) : void
  {
    $this->scope = mysqli_real_escape_string($this->db, $value);
  }

  public function setCount($value) : void
  {
    if (!is_numeric($value)) {
      throw new Exception("{$value} is not numeric value");
    }

    $this->count = intval($value);
  }

  public function setOffset($value) : void
  {
    if (!is_numeric($value)) {
      throw new Exception("{$value} is not numeric value");
    }

    $this->offset = intval($value);
  }

  public function setApproved($value) : void
  {
    if (!is_numeric($value)) {
      throw new Exception("{$value} is not numeric value");
    }
  
    if (isset($this->authkey) && (getrole($this->authkey, $this->acls) == "admin" OR getrole($this->authkey, $this->acls) == "moderator")) {
      $this->approved = intval($value);
    }  
    elseif (intval($value) == 0 && $this->showNonApproved()) {
      $this->approved = 0;
    }
    elseif (intval($value) == 1) {
      $this->approved = 1;
    } 
    else {
      $this->returnempty = True; 
    }
   
  }

  public function setCityid($value) : void
  {
    if (!is_numeric($value)) {
      throw new Exception("{$value} is not numeric value");
    }

    $this->cityid = intval($value);
  }

  public function setArchived($value) : void
  {
    $this->archived = ((string) $value === '1') ? 1 : 0;
  }

  // Keep the old resolved observations (otherwise hidden after vigilo_resolved_hide_days) in the
  // result, e.g. for the statistics which count every published observation (approval filter kept).
  public function setShowResolvedHidden($value) : void
  {
    $this->show_resolved_hidden = ((string) $value === '1');
  }

  public function setAuthKey($value) : void
  {
    $this->authkey = mysqli_real_escape_string($this->db, $value);
  }

  /* Days after which resolved observations leave the public list (#257), 0 = never */
  public function resolvedHideDays() : int
  {
    if ($this->show_resolved_hidden) {
      return 0;
    }
    if (isset($this->authkey) && (getrole($this->authkey, $this->acls) == "admin" OR getrole($this->authkey, $this->acls) == "moderator")) {
      return 0;
    }
    $query = mysqli_query($this->db, "SELECT config_value FROM obs_config WHERE config_param='vigilo_resolved_hide_days' LIMIT 1");
    $result = $query ? mysqli_fetch_array($query) : null;
    return ($result && is_numeric($result['config_value'])) ? max(0, intval($result['config_value'])) : 0;
  }

  public function getLimitQuery($count, $offset) : string
  {
    $limit = "";
    if ($count > -1) {
      $limit = 'LIMIT ' . $count;
      if ($offset > -1) {
        $final_offset = intval($offset);
        $limit .= ' OFFSET ' . $final_offset;
      }
    }

    return $limit;
  }

  public function getQuery() : string
  {
    $where = "";

    if (count($this->categorie) > 0) {
      $categorie_search = " AND obs_categorie IN (";
      foreach($this->categorie as $categorie_item) {
        $categorie_search .= "'" . $categorie_item . "',";
      }
      $categorie_search = rtrim($categorie_search,',');
      $where .= $categorie_search . ')';
    }

    if (count($this->usertype) > 0) {
      $where .= " AND obs_list.obs_id IN (SELECT obs_id FROM obs_observation_usertypes WHERE ut_id IN (" . implode(',', array_map('intval', $this->usertype)) . "))";
    }

    if ($this->timefilter > -1) {
      $where .= ' AND obs_time > ' . $this->timefilter;
    }

    if (!is_null($this->sincefilter) && !is_null($this->sinceUnitFilter)) {
      $datetime = '- ' . $this->sincefilter . ' ' . $this->sinceUnitFilter;
      $where .= ' AND obs_time > ' . strtotime($datetime);
    }

    if ($this->token != "" && !$this->token_filter_enabled) {
      $where .= " AND obs_token = '" . $this->token . "'";
    }
    elseif ($this->archived == 0) {
      // archived observations stay reachable by their token (links), but are no longer listed
      $where .= " AND obs_archived = 0";
    }

    if ($this->scope != "") {
      if ($this->scope != '34_montpellier') {
        $where .= " AND obs_scope = '" . $this->scope . "'";
      }
    }

    if ($this->approved != -1) {
     	$where .= " AND obs_approved = '" . $this->approved . "'";
    }
    else {
      if ($this->showNonApproved() || (isset($this->authkey) && (getrole($this->authkey, $this->acls) == "admin" OR getrole($this->authkey, $this->acls) == "moderator"))) {
        $where .= " AND (obs_approved=0 OR obs_approved=1)";
      }
      else {
        $where .= " AND obs_approved=1";
      }
    }

    if ($this->cityid != 0 && $this->cityid != -1) {
      $where .= " AND obs_city = '" . $this->cityid . "'";
    }

    $hide_days = $this->resolvedHideDays();
    if ($hide_days > 0) {
      $where .= " AND NOT (COALESCE(obs_res.resolution_rank,0) = 4 AND obs_res.resolved_time > 0 AND obs_res.resolved_time < " . (time() - $hide_days * 86400) . ")";
    }
    $limit = $this->getLimitQuery($this->count, $this->offset);

    // obs_res: one row per observation, even when it is linked to several resolutions (the most advanced status
    // wins, see resolution_rank_sql()); resolved_time: date of its resolved resolution, to hide the old ones
    $query = "SELECT obs_id,
    obs_token,
    obs_city,
    obs_cityname,
    obs_cities.city_name,
    obs_coordinates_lat,
    obs_coordinates_lon,
    obs_address_string,
    obs_comment,
    obs_explanation,
    obs_time,
    obs_status,
    obs_categorie,
    obs_approved,
    obs_archived,
    obs_end_estimated,
    obs_ut.uts usertypes_concat,
    obs_st.sts usersubtypes_concat,
    COALESCE(obs_res.resolution_rank,0) resolution_rank
    FROM obs_list
     LEFT JOIN obs_cities ON obs_list.obs_city = obs_cities.city_id
     LEFT JOIN (
       SELECT obs_id ut_obs_id, GROUP_CONCAT(ut_id ORDER BY ut_id) uts
       FROM obs_observation_usertypes
       GROUP BY obs_id
     ) obs_ut ON obs_list.obs_id = obs_ut.ut_obs_id
     LEFT JOIN (
       SELECT obs_id st_obs_id, GROUP_CONCAT(st_id ORDER BY st_id) sts
       FROM obs_observation_usersubtypes
       GROUP BY obs_id
     ) obs_st ON obs_list.obs_id = obs_st.st_obs_id
     LEFT JOIN (
       SELECT obs_resolutions_tokens.restok_observationid,
              MAX(" . resolution_rank_sql('obs_resolutions.resolution_status') . ") resolution_rank,
              MAX(CASE WHEN obs_resolutions.resolution_status = 1 THEN obs_resolutions.resolution_time ELSE 0 END) resolved_time
       FROM obs_resolutions_tokens
       INNER JOIN obs_resolutions ON obs_resolutions.resolution_id = obs_resolutions_tokens.restok_resolutionid
       GROUP BY obs_resolutions_tokens.restok_observationid
     ) obs_res ON obs_list.obs_id = obs_res.restok_observationid
    WHERE obs_complete=1
" . $where . "
ORDER BY obs_time DESC
" . $limit;
    
    return $query;
  }


  public function getIssues() : array
  {
    $json = array();

    if(!$this->returnempty) {
      if($this->token_filter_enabled) {
        $token_query = mysqli_query($this->db,"SELECT * FROM obs_list WHERE obs_token='".$this->token."' LIMIT 1");
        $token_result = mysqli_fetch_array($token_query);
      }

      // Hide the text of non-approved observations from the public (not from admins/moderators)
      $hide_nonapproved_text = $this->hideNonApprovedText() && !$this->isPrivileged();

      $rquery = mysqli_query($this->db, $this->getQuery());
      if (mysqli_num_rows($rquery) > 0) {
        while ($result = mysqli_fetch_array($rquery)) {
          $resolution_status = resolution_status_from_rank($result['resolution_rank']);
          if ($this->status > -1 && $this->status != $resolution_status) {
            continue;
          }
          if ($hide_nonapproved_text && intval($result['obs_approved']) !== 1) {
            $result['obs_comment'] = '';
            $result['obs_explanation'] = '';
          }
          $issue = array(
            "token" => $result['obs_token'],
            "coordinates_lat" => $result['obs_coordinates_lat'],
            "coordinates_lon" => $result['obs_coordinates_lon'],
            "address" => $result['obs_address_string'],
            "comment" => $result['obs_comment'],
            "explanation" => $result['obs_explanation'],
            "time" => $result['obs_time'],
            "status" => $resolution_status,
            "group" => 0,
            "categorie" => $result['obs_categorie'],
            "approved" => $result['obs_approved'],
            // User types (#382): list of type ids, empty for observations created before the field existed
            "usertypes" => ($result['usertypes_concat'] !== null && $result['usertypes_concat'] !== '')
              ? array_map('intval', explode(',', $result['usertypes_concat']))
              : array(),
            // User subtypes (#382, since 0.0.43): list of subtype ids, empty when none
            "usersubtypes" => ($result['usersubtypes_concat'] !== null && $result['usersubtypes_concat'] !== '')
              ? array_map('intval', explode(',', $result['usersubtypes_concat']))
              : array(),
            // Estimated end date (#383): unix timestamp, 0 = none
            "end_estimated" => intval($result['obs_end_estimated']),
            // 0: no photo on the server, get_photo.php and generate_panel.php would answer 404 (since 0.0.45)
            "photo" => $this->hasPhoto($result['obs_token']) ? 1 : 0
          );
          if ($this->archived == 1) {
            $issue['archived'] = intval($result['obs_archived']);
          }

          if (!empty($result['obs_city']) && $result['obs_city'] != 0) {
            $issue['cityname'] = $result['city_name'];
            $issue['address'] = preg_replace('/^([^,]*),(?:[^,]*)$/','\1',$issue['address']);
            if (!isset($_GET['cityfield']) || $_GET['cityfield'] != "1") {
              $issue['address'] = $issue['address'] . ', '. $issue['cityname'];
            }
          }
          elseif (!empty($result['obs_cityname'])) {
        	  $issue['cityname'] = $result['obs_cityname'];
        	  $issue['address'] = preg_replace('/^([^,]*),(?:[^,]*)$/','\1',$issue['address']);
        	  if (!isset($_GET['cityfield']) || $_GET['cityfield'] != "1") {
              $issue['address'] = $issue['address'] . ', '. $issue['cityname'];
            }
          }
          elseif (preg_match('/^([^,]*),([^,]*)$/',$issue['address'],$cityInadress)) {
            if(count($cityInadress) == 3) {
              $issue['cityname'] = trim($cityInadress[2]);
        	    $issue['address'] = trim($cityInadress[1]);
        	    if (!isset($_GET['cityfield']) || $_GET['cityfield'] != "1") {
                $issue['address'] = $issue['address'] . ', '. $issue['cityname'];
        	    }
            }
          }

          if (isset($_GET['lat']) && isset($_GET['lon']) && is_numeric($_GET['radius'])) {
            $lat = mysqli_real_escape_string($this->db, $_GET['lat']);
            $lon = mysqli_real_escape_string($this->db, $_GET['lon']);
            $radius = intval($_GET['radius']);
            if (distance($result['obs_coordinates_lat'], $result['obs_coordinates_lon'], $lat, $lon, $unit = 'm') <= $radius) {
              $issue['distance'] = distance($result['obs_coordinates_lat'], $result['obs_coordinates_lon'], $lat, $lon, $unit = 'm');
              $json[] = $issue;
	          }
          } 
          elseif($this->token_filter_enabled) {
        	  if($token_result['obs_categorie'] == $result['obs_categorie'] OR !$this->token_filters['categorie']) {
    	        if(((flatstring($token_result['obs_address_string']) == flatstring($result['obs_address_string'])) AND $this->token_filters['address']) OR
              (distance($token_result['obs_coordinates_lat'], $token_result['obs_coordinates_lon'], $result['obs_coordinates_lat'], $result['obs_coordinates_lon'], $unit = 'm') < $this->token_filter_distance AND $this->token_filters['distance'])) {
                $json[] = $issue;
	            }
	          }
        	}
        	else {
            $json[] = $issue;
          }
        }
      }
    }

    return $json;
  }

  public function outputToWebServer() : void
  {
    global $config;

    $json = $this->getIssues();

    header('Content-Type: ' . $this->formatheader);
    switch ($this->format) {
      case 'json':
        echo json_encode($json, JSON_PRETTY_PRINT);
        break;

      case 'csv':
        $sep = ',';
        $firstline = '';

        if (count($json) > 0) {
          foreach (array_keys($json[0]) as $column) {
            $firstline .= $column . $sep;
          }
          echo rtrim($firstline, ',');
          echo "\n";

          foreach ($json as $data) {
            $line = '';
            foreach ($data as $value) {
              if (is_array($value)) {
                $value = implode('|', $value);
              }
              $value = str_replace("\n"," ",$value);
              $value = str_replace("\r"," ",$value);
              $line .= str_replace(',', '_', $value) . $sep;
            }
            echo rtrim($line, ',') . "\n";
          }
        }
        break;
      case 'geojson':
        $features = array();
        foreach ($json as $key => $value) {
          $features[] = array(
            'type' => 'Feature',
            'geometry' => array(
              'type' => 'Point',
              'coordinates' => array(
                $value['coordinates_lon']+0,
                $value['coordinates_lat']+0
              ),
            ),
            'properties' => array(
              'name' => $value['token'].' '.$value['comment'],
              'description' => '{{'.$config['HTTP_PROTOCOL'].'://'.$config['URLBASE'].'/generate_panel.php?token='.$value['token'].'}} '.$value['explanation'],
              'token' => $value['token'],
              'address' => $value['address'],
              'comment' => $value['comment'],
              'explanation' => $value['explanation'],
              'time' => $value['time'],
              'group' => $value['group'],
              'categorie' => $value['categorie'],
              'approved' => $value['approved'],
              'usertypes' => $value['usertypes'],
              'usersubtypes' => $value['usersubtypes'],
              'end_estimated' => $value['end_estimated'],
              'photo' => $value['photo'],
            ),
          );
        }
        $new_data = array(
          'type' => "FeatureCollection",
          'features' => $features,
        );
        echo json_encode($new_data, JSON_PRETTY_PRINT);
        break;
    }
  }
}


if (!debug_backtrace()) {
  $export = new GetIssues();

  if (vigilo_request_key() !== null) {
    $export->setAuthKey(vigilo_request_key());
  }

  if (isset($_GET['format'])) {
    $export->setFormat($_GET['format']);
  }

  if (isset($_GET['c'])) {
    $export->setCategorie($_GET['c']);
  }

  if (isset($_GET['ut'])) {
    $export->setUsertype($_GET['ut']);
  }

  if (isset($_GET['t'])) {
    $export->setTimefilter($_GET['t']);
  }

  if (isset($_GET['since']) && isset($_GET['since_unit'])) {
    $export->setSincefilter($_GET['since'], $_GET['since_unit']);
  }

  if (isset($_GET['status'])) {
    $export->setStatus($_GET['status']);
  }

  if (isset($_GET['token'])) {
    $export->setToken($_GET['token']);
  }

  if (isset($_GET['token']) && isset($_GET['tokenfilters'])) {
    $export->setTokenFilers($_GET['tokenfilters']);
  }

  if (isset($_GET['token']) && isset($_GET['tokenfilters']) && isset($_GET['fdistance'])) {
    $export->setTokenFilers($_GET['tokenfilters'],$_GET['fdistance']);
  }

  if (isset($_GET['scope'])) {
    $export->setScope($_GET['scope']);
  }

  if (isset($_GET['count'])) {
    $export->setCount($_GET['count']);
  }

  if (isset($_GET['approved'])) {
    $export->setApproved($_GET['approved']);
  }

  if (isset($_GET['cityid'])) {
    $export->setCityid($_GET['cityid']);
  }

  if (isset($_GET['archived'])) {
    $export->setArchived($_GET['archived']);
  }

  if (isset($_GET['resolvedhidden'])) {
    $export->setShowResolvedHidden($_GET['resolvedhidden']);
  }

  # Export datas
  $export->outputToWebServer();
}
