<?php

/* This file is part of Jeedom.
*
* Jeedom is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* Jeedom is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with Jeedom. If not, see <http://www.gnu.org/licenses/>.
*/
require_once __DIR__ . '/../../../../core/php/core.inc.php';

class vigilancemeteo extends eqLogic {
  const LEVEL = array('vert', 'vert', 'jaune', 'orange', 'rouge');

  // Service de l'application Météo-France et son jeton public (non officiel, peut changer sans préavis).
  // Même accès que le plugin meteofrance et que l'intégration Home Assistant.
  const MF_URL = 'https://webservice.meteofrance.com/';
  const MF_TOKEN = '__Wj7dVSTjV9YGu1guveLyDq0g7S7TfTjaHBTPTpO0kj8__';

  // Phénomènes de la vigilance Météo-France (phenomenon_id)
  const MF_PHENOMENES = array(
    1 => 'vent', 2 => 'pluie-inondation', 3 => 'orages', 4 => 'inondations', 5 => 'neige-verglas',
    6 => 'canicule', 7 => 'grand-froid', 8 => 'avalanches', 9 => 'vagues-submersion',
  );

  // Départements ayant un bulletin littoral séparé (domaine : département suivi de 10)
  const MF_LITTORAL = array('06', '11', '13', '14', '17', '22', '29', '2A', '2B', '30', '33', '34', '35',
    '40', '44', '50', '56', '59', '62', '64', '66', '76', '80', '83', '85');

  public static $_widgetPossibility = array('custom' => true);

  public static function cron() {
    $heure = date('G'); $minute = date('i');
    foreach (eqLogic::byType(__CLASS__, true) as $vigilancemeteo) {
      if ($vigilancemeteo->getConfiguration('type') == 'maree') {
        if($vigilancemeteo->getMaree(0) != 0) $vigilancemeteo->refreshWidget();
      }
      else if ($vigilancemeteo->getConfiguration('type') == 'pollen') {
        if($heure > 7 && $heure < 20) {
          $pollenMinute = $vigilancemeteo->getConfiguration('pollenMinute', -1);
          if ($pollenMinute == -1) {
            $pollenMinute = rand(1,59);
            $vigilancemeteo->setConfiguration('pollenMinute', $pollenMinute);
            $vigilancemeteo->save(true);
          }
          if($minute == $pollenMinute) {
            log::add(__CLASS__, 'debug', "Updating: Pollen [" .$vigilancemeteo->getName() ."]");
            $vigilancemeteo->getPollen();
            $vigilancemeteo->refreshWidget();
          }
        }
      }
    }
  }
  
  public static function cron15() {
    foreach (eqLogic::byType(__CLASS__, true) as $vigilancemeteo) {
      if ($vigilancemeteo->getConfiguration('type') == 'vigilance') {
        $vigilancemeteo->getVigilance();
      }
      else if ($vigilancemeteo->getConfiguration('type') == 'crue') {
        $vigilancemeteo->getCrue();
      }
      $vigilancemeteo->refreshWidget();
    }
  }

  public static function cron5() {
    foreach (eqLogic::byType(__CLASS__, true) as $vigilancemeteo) {
      if ($vigilancemeteo->getConfiguration('type') == 'pluie1h') {
        $vigilancemeteo->getPluie();
      }
      $vigilancemeteo->refreshWidget();
    }
  }

  public static function cronHourly() {
    $dat = date('G');
    foreach (eqLogic::byType(__CLASS__, true) as $vigilancemeteo) {
      if ($vigilancemeteo->getConfiguration('type') == 'air') {
        $vigilancemeteo->getAir();
      }
      else if ($vigilancemeteo->getConfiguration('type') == 'seisme') {
        $vigilancemeteo->getSeisme();
      }
      else if ($vigilancemeteo->getConfiguration('type') == 'surf') {
        $vigilancemeteo->getSurf();
      }
      else if ($vigilancemeteo->getConfiguration('type') == 'plage') {
        $vigilancemeteo->getPlage();
      }
      else if ($vigilancemeteo->getConfiguration('type') == 'gdacs') {
        $vigilancemeteo->getGDACS();
      }
      $vigilancemeteo->refreshWidget();
    }
  }

  /**
  * Appelle le service Météo-France
  *
  * @return array|null réponse décodée, null en cas d'erreur
  */
  public static function getMeteoFrance($_path, $_params) {
    $ch = curl_init(self::MF_URL . $_path . '?' . http_build_query(array_merge($_params, array('token' => self::MF_TOKEN))));
    curl_setopt_array($ch, array(
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_FOLLOWLOCATION => true,
      CURLOPT_ENCODING => '',
      CURLOPT_CONNECTTIMEOUT => 5,
      CURLOPT_TIMEOUT => 10,
    ));
    $content = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($content === false || $httpCode != 200) {
      log::add(__CLASS__, 'warning', "Météo-France $_path : HTTP $httpCode $error");
      return null;
    }
    $json = json_decode($content, true);
    if (!is_array($json)) {
      log::add(__CLASS__, 'warning', "Météo-France $_path : réponse illisible");
      return null;
    }
    return $json;
  }

  /**
  * Recherche une commune par nom ou code postal
  *
  * @return array|null liste au format attendu par la modale searchCity
  */
  public static function searchCity($_search) {
    $places = self::getMeteoFrance('places', array('q' => trim($_search)));
    if ($places === null) {
      return null;
    }
    $result = array();
    foreach ($places as $place) {
      if (!isset($place['insee']) || $place['country'] != 'FR' || strlen($place['insee']) != 5) {
        continue;
      }
      $result[] = array(
        'id' => $place['insee'] . '0', // identifiant Météo-France, déjà utilisé par les équipements existants
        'nomAffiche' => $place['name'] . ' (' . $place['postCode'] . ')',
        'pluieAvalaible' => true,
      );
    }
    return $result;
  }

  /**
  * Coordonnées de la localisation choisie (Jeedom ou geotrav)
  *
  * @return array|null lat, lon
  */
  public function getCoordinates() {
    $geoloc = $this->getConfiguration('geoloc', 'none');
    if ($geoloc == 'jeedom') {
      $coordinates = array(config::byKey('info::latitude'), config::byKey('info::longitude'));
    } else {
      $geotrav = eqLogic::byId($geoloc);
      if (!is_object($geotrav) || $geotrav->getEqType_name() != 'geotrav') {
        return null;
      }
      $cmd = geotravCmd::byEqLogicIdAndLogicalId($geoloc, 'location:coordinate');
      $coordinates = is_object($cmd) ? array_map('trim', explode(',', $cmd->execCmd())) : array();
    }
    if (count($coordinates) != 2 || !is_numeric($coordinates[0]) || !is_numeric($coordinates[1])) {
      return null;
    }
    return array('lat' => $coordinates[0], 'lon' => $coordinates[1]);
  }

  /**
  * Prévision marine en cours pour le point du littoral le plus proche
  *
  * @return array|null
  */
  public static function getMarine($_coordinates) {
    $data = self::getMeteoFrance('v2/forecast/marine', $_coordinates);
    $current = null;
    if (isset($data['properties']['marine'])) {
      foreach ($data['properties']['marine'] as $marine) {
        if ($current !== null && strtotime($marine['time']) > time()) {
          break;
        }
        $current = $marine;
      }
    }
    return $current;
  }

  public static function getJsonTabInfo($cmd_id, $request) {
      $id = cmd::humanReadableToCmd('#' .$cmd_id .'#');
      $owmCmd = cmd::byId(trim(str_replace('#', '', $id)));
      if(is_object($owmCmd)) {
        $owmJson = $owmCmd->execCmd();
        $json =json_decode($owmJson,true);
        if($json === null)
          log::add(__CLASS__, 'debug', "Unable to decode json: " .substr($owmJson,0,50));
        else {
          $tags = explode('>', $request);
          foreach ($tags as $tag) {
            $tag = trim($tag);
            if (isset($json[$tag])) {
              $json = $json[$tag];
            } elseif (is_numeric(intval($tag)) && isset($json[intval($tag)])) {
              $json = $json[intval($tag)];
            } elseif (is_numeric(intval($tag)) && intval($tag) < 0 && isset($json[count($json) + intval($tag)])) {
              $json = $json[count($json) + intval($tag)];
            } else {
              $json = "Request error: tag[$tag] not found in " .json_encode($json);
              break;
            }
          }
          return (is_array($json)) ? json_encode($json) : $json;
        }
      }
      else log::add(__CLASS__, 'debug', "Command not found: $cmd");
      return(null);
    }

  public function getInformations() {
      if ($this->getConfiguration('type') == 'maree') {
        $this->getMaree(0);
      }
      else if ($this->getConfiguration('type') == 'air') {
        $this->getAir();
      }
      else if ($this->getConfiguration('type') == 'seisme') {
        $this->getSeisme();
      }
      else if ($this->getConfiguration('type') == 'surf') {
        $this->getSurf();
      }
      else if ($this->getConfiguration('type') == 'pollen') {
        $this->getPollen();
      }
      else if ($this->getConfiguration('type') == 'plage') {
        $this->getPlage();
      }
      else if ($this->getConfiguration('type') == 'pluie1h') {
        $this->getPluie();
      }
      else if ($this->getConfiguration('type') == 'vigilance') {
        $this->getVigilance();
      }
      else if ($this->getConfiguration('type') == 'crue') {
        $this->getCrue();
      }
      else if ($this->getConfiguration('type') == 'gdacs') {
        $this->getGDACS();
      }
      $this->refreshWidget();
  }

public function loadCmdFromConf($_update = false) {

  if (!is_file(__DIR__ . '/../config/devices/' . $this->getConfiguration('type') . '.json')) {
    return;
  }
  $content = file_get_contents(__DIR__ . '/../config/devices/' . $this->getConfiguration('type') . '.json');
  if (!is_json($content)) {
    return;
  }
  $device = json_decode($content, true);
  if (!is_array($device) || !isset($device['commands'])) {
    return true;
  }
  //$this->import($device);
  foreach ($device['commands'] as $command) {
    $cmd = null;
    foreach ($this->getCmd() as $liste_cmd) {
      if ((isset($command['logicalId']) && $liste_cmd->getLogicalId() == $command['logicalId'])
      || (isset($command['name']) && $liste_cmd->getName() == $command['name'])) {
        $cmd = $liste_cmd;
        break;
      }
    }
    try {
      if ($cmd == null || !is_object($cmd)) {
        $cmd = new vigilancemeteoCmd();
        $cmd->setEqLogic_id($this->getId());
      } else {
        $command['name'] = $cmd->getName();
        if (isset($command['display'])) {
          unset($command['display']);
        }
      }
      utils::a2o($cmd, $command);
      $cmd->setConfiguration('logicalId', $cmd->getLogicalId());
      $cmd->save();
      if (isset($command['value'])) {
        $link_cmds[$cmd->getId()] = $command['value'];
      }
      if (isset($command['configuration']) && isset($command['configuration']['updateCmdId'])) {
        $link_actions[$cmd->getId()] = $command['configuration']['updateCmdId'];
      }
    } catch (Exception $exc) {

    }
  }
}

public function postAjax() {
  $this->loadCmdFromConf();
}

public function postUpdate() {
  $depmer = array("06","11","13","14","17","2A","2B","22","29","30","33","34","35","40","44","50","56","59","62","64","66","76","80","83","85");
  if ($this->getConfiguration('type') == 'vigilance') {
    if ($this->getConfiguration('geoloc', 'none') == 'none') {
      return;
    }
    if ($this->getConfiguration('geoloc') == "jeedom") {
    $postal = config::byKey('info::postalCode');
    $departement = substr($postal, 0, 2);
    if ($departement == '20') {
      if (substr($postal, 2, 1) <= '1') {
        $departement = '2A';
      } else {
        $departement = '2B';
      }
    }
  } else {
    $departement = geotravCmd::byEqLogicIdAndLogicalId($this->getConfiguration('geoloc'),'location:department')->execCmd();
  }
    if (in_array($departement, $depmer)) {
      $cmdlogic = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'mer');
      if (!is_object($cmdlogic)) {
        $cmdlogic = new vigilancemeteoCmd();
        $cmdlogic->setName(__('Mer', __FILE__));
        $cmdlogic->setEqLogic_id($this->getId());
        $cmdlogic->setLogicalId('mer');
        $cmdlogic->setConfiguration('data', 'mer');
        $cmdlogic->setType('info');
        $cmdlogic->setSubType('string');
        $cmdlogic->save();
      }
    }
    $this->getVigilance();
  }
  if ($this->getConfiguration('type') == 'maree') {
    $this->getMaree(1);
  }
  if ($this->getConfiguration('type') == 'crue') {
    $this->getCrue();
  }
  if ($this->getConfiguration('type') == 'air') {
    $this->getAir();
  }
  if ($this->getConfiguration('type') == 'pollen') {
    $this->getPollen();
  }
  if ($this->getConfiguration('type') == 'surf') {
    $this->getSurf();
  }
  if ($this->getConfiguration('type') == 'seisme') {
    $this->getSeisme();
  }
  if ($this->getConfiguration('type') == 'plage') {
    $this->getPlage();
  }
  if ($this->getConfiguration('type') == 'gdacs') {
        $this->getGDACS();
      }
  if ($this->getConfiguration('type') == 'pluie1h') {
    for($i=0; $i <= 11; $i++){
      $vigilancemeteoCmd = $this->getCmd(null, 'prev' . $i*5);
      if (!is_object($vigilancemeteoCmd)) {
        $vigilancemeteoCmd = new vigilancemeteoCmd();
        $vigilancemeteoCmd->setName(__('Prévision à ' . ($i*5) . '-' . ($i*5+5), __FILE__));
        $vigilancemeteoCmd->setEqLogic_id($this->id);
        $vigilancemeteoCmd->setLogicalId('prev' . $i*5);
        $vigilancemeteoCmd->setType('info');
        $vigilancemeteoCmd->setSubType('numeric');
        $vigilancemeteoCmd->save();
      }
    }
    $this->getPluie();
  }
}

public function getVigilance() {
  if ($this->getConfiguration('geoloc', 'none') == 'none') {
    return;
  }
  if ($this->getConfiguration('geoloc') == "jeedom") {
    $postal = config::byKey('info::postalCode');
    $departement = substr($postal, 0, 2);
    if ($departement == '20') {
      $departement = (substr($postal, 2, 1) <= '1') ? '2A' : '2B';
    }
  } else {
    $departement = geotravCmd::byEqLogicIdAndLogicalId($this->getConfiguration('geoloc'),'location:department')->execCmd();
  }
  if ($departement == '92' || $departement == '93' || $departement == '94') {
    $departement = '75';
  }
  if (!preg_match('/^(0[1-9]|[1-8][0-9]|9[0-5]|2[AB])$/', $departement)) {
    // Ne pas annoncer "vert" pour un département non couvert
    log::add(__CLASS__, 'warning', "Vigilance : département '$departement' absent ou non couvert (métropole uniquement)");
    return;
  }

  $domains = array($departement);
  if (in_array($departement, self::MF_LITTORAL)) {
    $domains[] = $departement . '10';
  }
  $niveau = $crue = $mer = 1;
  $lrisque = array();
  foreach ($domains as $domain) {
    $data = self::getMeteoFrance('v3/warning/currentphenomenons', array('domain' => $domain, 'depth' => 0));
    if (empty($data['phenomenons_max_colors']) || !isset($data['end_validity_time']) || $data['end_validity_time'] < time()) {
      log::add(__CLASS__, 'warning', "Vigilance indisponible ou périmée pour le domaine $domain, valeurs précédentes conservées");
      return;
    }
    foreach ($data['phenomenons_max_colors'] as $phenomenon) {
      $id = intval($phenomenon['phenomenon_id']);
      $couleur = max(1, min(4, intval($phenomenon['phenomenon_max_color_id'])));
      if ($domain == $departement) {
        $niveau = max($niveau, $couleur);
      } else {
        $mer = max($mer, $couleur); // vigilance du littoral, distincte de celle du département
      }
      if ($id == 4) {
        $crue = $couleur;
      }
      if ($couleur > 1 && isset(self::MF_PHENOMENES[$id])) {
        $lrisque[] = self::MF_PHENOMENES[$id] . ' ' . self::LEVEL[$couleur];
      }
    }
  }
  $lvigilance = self::LEVEL[$niveau];
  $lcrue = self::LEVEL[$crue];
  $lrisque = (count($lrisque) > 0) ? implode(', ', $lrisque) : 'RAS';

  log::add(__CLASS__, 'debug', 'Vigilance ' . $lvigilance);
  log::add(__CLASS__, 'debug', 'Crue ' . $lcrue);
  log::add(__CLASS__, 'debug', 'Risque ' . $lrisque);

  $this->checkAndUpdateCmd('vigilance', $lvigilance);
  $this->checkAndUpdateCmd('crue', $lcrue);
  $this->checkAndUpdateCmd('risque', $lrisque);
  $this->checkAndUpdateCmd('mer', self::LEVEL[$mer]);
}

  public function getGDACS() {
  $feed = @file_get_contents('https://www.gdacs.org/xml/rss.xml');
  $xml = ($feed === false) ? false : @simplexml_load_string($feed);
  $array = ($xml === false) ? null : json_decode(json_encode($xml), true);
  if (!isset($array['channel']['item'])) {
    log::add(__CLASS__, 'warning', 'GDACS : flux indisponible ou illisible');
    return;
  }

  foreach ($array['channel']['item'] as $item) {
    $type = substr($item['guid'],0,2);
    if (isset($title[$type])) {
      continue;
    }
    $title[$type] = $item['title'];
    $link[$type] = $item['link'];
    $date[$type] = $item['pubDate'];
    if ($type == 'DR') {
      $desc = explode(' ',$item['description']);
      $level[$type] = strtolower(str_replace('.','',end($desc)));
    } else {
      $desc = explode(' ',$item['title']);
      $level[$type] = strtolower(reset($desc));
    }
  }
  if (isset($title['EQ'])) {
    $this->checkAndUpdateCmd('EQ::title', $title['EQ']);
    $this->checkAndUpdateCmd('EQ::link', $link['EQ']);
    $this->checkAndUpdateCmd('EQ::level', $level['EQ']);
    $this->checkAndUpdateCmd('EQ::date', $date['EQ']);
  }
  if (isset($title['TC'])) {
    $this->checkAndUpdateCmd('TC::title', $title['TC']);
    $this->checkAndUpdateCmd('TC::link', $link['TC']);
    $this->checkAndUpdateCmd('TC::level', $level['TC']);
    $this->checkAndUpdateCmd('TC::date', $date['TC']);
  }
  if (isset($title['FL'])) {
    $this->checkAndUpdateCmd('FL::title', $title['FL']);
    $this->checkAndUpdateCmd('FL::link', $link['FL']);
    $this->checkAndUpdateCmd('FL::level', $level['FL']);
    $this->checkAndUpdateCmd('FL::date', $date['FL']);
  }
  if (isset($title['VO'])) {
    $this->checkAndUpdateCmd('VO::title', $title['VO']);
    $this->checkAndUpdateCmd('VO::link', $link['VO']);
    $this->checkAndUpdateCmd('VO::level', $level['VO']);
    $this->checkAndUpdateCmd('VO::date', $date['VO']);
  }
  if (isset($title['DR'])) {
    $this->checkAndUpdateCmd('DR::title', $title['DR']);
    $this->checkAndUpdateCmd('DR::link', $link['DR']);
    $this->checkAndUpdateCmd('DR::level', $level['DR']);
    $this->checkAndUpdateCmd('DR::date', $date['DR']);
  }
  return ;
}

  /* apiMaree idem HA
   * info maree:
   * http://ws.meteoconsult.fr/meteoconsultmarine/androidtab/115/fr/v30/previsionsSpot.php?lat=48.64&lon=-2.02833
   * */

public static function cmpHarbor($a, $b) {
  return(strcmp($a['name'], $b['name']));
}
public static function mareeListHarbors() {
  $file = __DIR__ ."/../config/PortsMareeInfo.json";
  $json = file_get_contents($file);
  if($json === false) {
    log::add(__CLASS__, 'warning', "Unable to get content of file: $file");
    return(null);
  }
  else {
    $harbors = json_decode($json,true);
    if($harbors === false) {
      log::add(__CLASS__, 'warning', "Unable to decode Json file: $file");
      return(null);
    }
    else {
      uasort($harbors,array('self','cmpHarbor'));
      return($harbors);
    }
  }
}

public function emptyMaree($harborName,$_error='') {
    $this->checkAndUpdateCmd('maree', 0);
    $this->checkAndUpdateCmd('pleine', 0);
    $this->checkAndUpdateCmd('basse', 0);
    $this->checkAndUpdateCmd('harborName', $harborName);
    $this->checkAndUpdateCmd('prevTide', 'NA');
    $this->checkAndUpdateCmd('nextTide', 'NA');
    $this->checkAndUpdateCmd('tidesTable', $_error);
    $this->checkAndUpdateCmd('TSnextTide', 0);
}

public function getMaree($_clean=0) {
  $t0 = microtime(true);
  $port = $this->getConfiguration('port');
  // log::add(__CLASS__, 'debug', "Port: $port Clean = $_clean");
  if ($port == '') {
    $this->emptyMaree('', "Marée : Port non saisi; Equipement: " .$this->getName());
    return(-1);
  }
  $JsonFile = __DIR__ ."/../../data/" .__FUNCTION__."-" .$this->getId() .".json";
  // log::add(__CLASS__, 'debug', "Data will be stored in file: $JsonFile");
  if($_clean == 0) { // Sans nettoyage
    $nextTideCmd = $this->getCmd(null, 'TSnextTide'); 
    if(is_object($nextTideCmd)) {
      $TS = $nextTideCmd->execCmd();
      $now = time();
      if($TS > $now) return(0); // Pas de MAJ avant prochain chgt maree
    }
    else log::add(__CLASS__, 'warning', 'Missing cmd TSnextTide. Equipment [' .$this->getName() .'] should be resaved');
  }
  else {
    @unlink($JsonFile); // Avec nettoyage ancien fichier ex: Chgt de port
  }

  $harbors = self::mareeListHarbors();
  $lat = 200;
  if($harbors !== null) {
    foreach($harbors as $harbor) {
      if($harbor['id'] == $port && isset($harbor['latitude'])) {
        $harborName = $harbor['name'];
        $lat = $harbor['latitude'];
        $lon = $harbor['longitude'];
        break;
      }
    }
    unset($harbors);
  }
  if ($lat == 200) {
    log::add(__CLASS__, 'warning', "Coordonnées du port non trouvées. Port: $port Equipement: " .$this->getName());
    $this->emptyMaree('', "Harbor coordinate not found Port: $port");
    return(-1);
  }
  log::add(__CLASS__, 'debug', "Port: $port Name $harborName $lat,$lon");

  // fichier cache retour de MeteoConsult
  if(!is_dir(__DIR__ ."/../../data"))
    @mkdir(__DIR__ ."/../../data",0777,true);
  if(!file_exists($JsonFile)) {
    $lastcallTxt = config::byKey('lastcall-meteoconsult', __CLASS__, '0');
    if($lastcallTxt != '0') $lastcall = strtotime($lastcallTxt);
    else $lastcall = 0;
    $delay = 180; // 3 minutes entre requetes
    if($lastcall == 0 || (time() - $lastcall) > $delay) {
      $url = "https://ws.meteoconsult.fr/meteoconsultmarine/androidtab/115/fr/v30/previsionsSpot.php?lat=$lat&lon=$lon";
      log::add(__CLASS__, 'debug', "  Retreiving data for harbor $port from: $url");
      $ch = curl_init($url);
      curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:158.0) Gecko/20100101 Firefox/158.0',
      ]);

      $content = curl_exec($ch);
      $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
      $error = curl_error($ch);
      curl_close($ch);

      if($content === false || $httpCode !== 200) {
        // message::add(__CLASS__, " Meteoconsult HTTP $httpCode, cURL error : $error, answer : " . substr((string) $content, 0, 200));
        log::add(__CLASS__, 'warning', " Meteoconsult HTTP $httpCode, cURL error : $error, answer : " . substr((string) $content, 0, 200));
        return -1;
      } else {
        config::save('lastcall-meteoconsult', date('Y-m-d H:i:s'), __CLASS__);
        log::add(__CLASS__, 'debug', "Creating new cache file $JsonFile");
        $hdle = fopen($JsonFile, "wb");
        if($hdle !== FALSE) { fwrite($hdle, $content); fclose($hdle); }
      }
    }
    else {
      $this->emptyMaree($harborName, "Data for $harborName($port) $lat,$lon will be available after ".date('H:i:s',$lastcall+$delay) ." ($delay seconds betweeen requests)");
      return(-1);
    }
  }
  else {
    log::add(__CLASS__, 'debug', "File: $JsonFile exists");
    $content = file_get_contents($JsonFile);
  }
  $dec = json_decode($content,true);
  if($dec === null) {
    log::add(__CLASS__, 'warning', "Unable to decode json file: $JsonFile");
    @unlink($JsonFile); // Suppression fichier non décodable
    $this->emptyMaree($harborName, "Unable to decode json file: $JsonFile");
    return(-1);
  }

  $nbdays = count($dec['contenu']['marees']);
  $now = time();
  $datetimeTSprev = $datetimeTSnext = 0;
  for($i=0;$i<$nbdays;$i++) {
    $nbEtales = count($dec['contenu']['marees'][$i]['etales']);
    for($j=0;$j<$nbEtales;$j++) {
      $datetimeTS = strtotime($dec['contenu']['marees'][$i]['etales'][$j]['datetime']);
      if($datetimeTS < $now) {
        $datetimeTSprev = $datetimeTS;
      }
      if($datetimeTSnext == 0 && $datetimeTS > $now) {
        $datetimeTSnext = $datetimeTS;
        if(isset($dec['contenu']['marees'][$i]['lieu'])) {
          $harbor = $dec['contenu']['marees'][$i]['lieu'];
          $pos = stripos($harbor,'Heures Locales'); // suppression de: Heures locales
          if($pos !== false) $harborName = trim(substr($harbor,0,$pos));
          else $harborName = trim($harbor);
        }
        break;
      }
    }
    if($datetimeTSnext != 0) break;
  }
  $tidesTable = array();
  $maree = -99;
  $nbmaree = 0;
  $prevTide = $nextTide = array();
  for($i=0;$i<$nbdays;$i++) {
    $nbEtales = count($dec['contenu']['marees'][$i]['etales']);
    for($j=0;$j<$nbEtales;$j++) {
      $datetimeTS = strtotime($dec['contenu']['marees'][$i]['etales'][$j]['datetime']);
      if($datetimeTS < $datetimeTSprev) continue;
      $nbmaree++;
      $hauteur = $dec['contenu']['marees'][$i]['etales'][$j]['hauteur'];
      $type = $dec['contenu']['marees'][$i]['etales'][$j]['type_etale'];
      if(isset($dec['contenu']['marees'][$i]['etales'][$j]['coef']))
        $coef = $dec['contenu']['marees'][$i]['etales'][$j]['coef'];
      else $coef = -99;
      if($datetimeTSprev == $datetimeTS) {
        $prevTide = array("type" => $type, "hauteur" => $hauteur, "datetime" => $datetimeTS, "coef" => $coef);
        $datetimeTSprev = $datetimeTS;
        if($type == 'PM') {
          $pleine = date('Hi',$datetimeTS);
          $maree = $coef;
        }
        else $basse = date('Hi',$datetimeTS);
      }
      if($datetimeTSnext == $datetimeTS) {
        $nextTide = array("type" => $type, "hauteur" => $hauteur, "datetime" => $datetimeTS, "coef" => $coef);
        if($type == 'PM') {
          $pleine = date('Hi',$datetimeTS);
          $maree = $coef;
        }
        else $basse = date('Hi',$datetimeTS);
      }
      $tidesTable[] = array("type" => $type, "hauteur" => $hauteur, "datetime" => $datetimeTS, "coef" => $coef);
    }
  }
  if($nbmaree < 10) { // reste moins de 10 marées. Sera regénéré à la prochaine requete
    @unlink($JsonFile);
    log::add(__CLASS__, 'debug', "Suppression $JsonFile Nb maree = $nbmaree");
    $nbmaree = 0;
  }

  log::add(__CLASS__, 'debug', "Port: $harborName Marée: $maree Pleine: $pleine Basse: $basse");
  $changed = $this->checkAndUpdateCmd('maree', $maree);
  $changed += $this->checkAndUpdateCmd('pleine', $pleine);
  $changed += $this->checkAndUpdateCmd('basse', $basse);
  $changed += $this->checkAndUpdateCmd('harborName', $harborName);
  $changed += $this->checkAndUpdateCmd('prevTide', json_encode($prevTide));
  $changed += $this->checkAndUpdateCmd('nextTide', json_encode($nextTide));
  $changed += $this->checkAndUpdateCmd('tidesTable', json_encode($tidesTable));
  $changed += $this->checkAndUpdateCmd('TSnextTide', $datetimeTSnext);
  $t1 = microtime(true);
  log::add(__CLASS__, 'debug', __FUNCTION__ ." $harborName Durée: " .round($t1-$t0,1) .'s. Prochaine MAJ: '.date('Y-m-d H:i',$datetimeTSnext) .(($nbmaree)?" Reste $nbmaree marées":''));
  return($changed);
}

public function getPlage() {
  $coordinates = $this->getCoordinates();
  if ($coordinates === null) {
    log::add(__CLASS__, 'error', 'Plage : localisation absente, choisissez-la puis sauvegardez [' . $this->getName() . ']');
    return;
  }
  $data = self::getMeteoFrance('forecast', $coordinates + array('lang' => 'fr'));
  if (isset($data['forecast'][0])) {
    $current = $data['forecast'][0];
    foreach ($data['forecast'] as $forecast) {
      if ($forecast['dt'] > time()) {
        break;
      }
      $current = $forecast;
    }
    $this->checkAndUpdateCmd('tempAir', $current['T']['value']);
    $this->checkAndUpdateCmd('tempFeel', $current['T']['windchill']);
    $this->checkAndUpdateCmd('condition', $current['weather']['desc']);
    if (isset($data['daily_forecast'][0]['uv'])) {
      $this->checkAndUpdateCmd('UVI', $data['daily_forecast'][0]['uv']);
    }
  }
  $marine = self::getMarine($coordinates);
  if (isset($marine['T_sea'])) {
    $this->checkAndUpdateCmd('tempWater', $marine['T_sea']);
  }
  if (isset($marine['sea_condition_description'])) {
    $this->checkAndUpdateCmd('seaState', $marine['sea_condition_description']);
  }
}

public function getCrue() {
  $station = $this->getConfiguration('station');
  if($station == '') {
    log::add(__CLASS__, 'error', 'Station non saisie');
    return;
  }
  // Niveau with vigicrues
  $niveauOK = 0;
  $url = "https://www.vigicrues.gouv.fr/services/observations.json/?CdStationHydro=$station&FormatDate=iso";
  $niveauData = file_get_contents($url);
  if($niveauData !== false) {
    $niveauData = json_decode($niveauData, true);
    if(isset($niveauData["Serie"]["ObssHydro"]) && count($niveauData["Serie"]["ObssHydro"])) {
      $niveauLastValue = end($niveauData["Serie"]["ObssHydro"])['ResObsHydro'];
      $niveauLastDate = end($niveauData["Serie"]["ObssHydro"])['DtObsHydro'];
      $niveauCollectDate = date('Y-m-d H:i:s', strtotime($niveauLastDate));
      $niveauOK = 1;
    }
  }
  else { // Trying with hubeau
    log::add(__CLASS__, 'warning', __FUNCTION__ ." Unable to get river height from vigicrues.gouv.fr. Trying hubeau.eaufrance.fr");
    $url = "https://hubeau.eaufrance.fr/api/v2/hydrometrie/observations_tr?code_entite=$station&size=1&pretty&grandeur_hydro=H&fields=date_obs,resultat_obs,continuite_obs_hydro";
    $niveauData = file_get_contents($url);
    if($niveauData !== false) {
      $niveauData = json_decode($niveauData, true);
      if(isset($niveauData["data"]) && count($niveauData["data"])) {
        $niveauLastValue = end($niveauData["data"])["resultat_obs"] / 1000; // conversion en mètres
        $niveauLastDate = end($niveauData["data"])["date_obs"];
        $niveauCollectDate = date('Y-m-d H:i:s', strtotime($niveauLastDate));
        $niveauOK = 1;
      }
    }
  }
  if($niveauOK ) {
    log::add(__CLASS__, 'debug', "Valeur Niveau JSON (value): $niveauLastValue (date):  $niveauCollectDate");
    $this->checkAndUpdateCmd('niveau', $niveauLastValue, $niveauCollectDate);
    $this->checkAndUpdateCmd('dateniveau', $niveauCollectDate, $niveauCollectDate);
  }
  else log::add(__CLASS__, 'info', __FUNCTION__ ." Unable to get water height. Station: $station");


  // Débit with vigicrues
  $debitOK = 0;
  $url = "https://www.vigicrues.gouv.fr/services/observations.json/?CdStationHydro=$station&GrdSerie=Q&FormatDate=iso";
  $debitData = file_get_contents($url);
  if($debitData !== false) {
    $debitData = json_decode($debitData, true);
    if(isset($debitData["Serie"]["ObssHydro"]) && count($debitData["Serie"]["ObssHydro"])) {
      $debitLastValue = end($debitData["Serie"]["ObssHydro"])['ResObsHydro'];
      $debitLastDate = end($debitData["Serie"]["ObssHydro"])['DtObsHydro'];
      $debitCollectDate = date('Y-m-d H:i:s', strtotime($debitLastDate));
      $debitOK = 1;
    }
  }
  else { // Trying with hubeau
    log::add(__CLASS__, 'warning', __FUNCTION__ ." Unable to get streamflow from vigicrues.gouv.fr. Trying hubeau.eaufrance.fr");
    $url = "https://hubeau.eaufrance.fr/api/v2/hydrometrie/observations_tr?code_entite=$station&size=1&pretty&grandeur_hydro=Q&fields=date_obs,resultat_obs,continuite_obs_hydro";
    $debitData = file_get_contents($url);
    if($debitData !== false) {
      $debitData = json_decode($debitData, true);
      if(isset($debitData["data"]) && count($debitData["data"])) {
        $debitLastValue = end($debitData["data"])['resultat_obs'] / 1000; // Conversion en m3/s
        $debitLastDate = end($debitData["data"])['date_obs'];
        $debitCollectDate = date('Y-m-d H:i:s', strtotime($debitLastDate));
        $debitOK = 1;
      }
    }
  }
  if($debitOK ) {
    log::add(__CLASS__, 'debug', "Valeur Débit JSON (value): $debitLastValue (date): $debitCollectDate");
    $this->checkAndUpdateCmd('debit', $debitLastValue, $debitCollectDate);
    $this->checkAndUpdateCmd('datedebit', $debitCollectDate, $debitCollectDate);
  }
  else log::add(__CLASS__, 'info', __FUNCTION__ ." Unable to get water flow. Station: $station");
}

public function getSeisme() {
  log::add(__CLASS__, 'debug', 'API Seisme removed, no result anymore');
  return;
  if ($this->getConfiguration('geoloc', 'none') == 'none') {
    return;
  }
  if ($this->getConfiguration('geoloc') == 'jeedom') {
            $city = config::byKey('info::city');
        } else {
            $geotrav = eqLogic::byId($this->getConfiguration('geoloc'));
            if (!(is_object($geotrav) && $geotrav->getEqType_name() == 'geotrav')) {
                return;
            }
            $city = geotravCmd::byEqLogicIdAndLogicalId($this->getConfiguration('geoloc'),'location:city')->execCmd();
        }
  $city = geotravCmd::byEqLogicIdAndLogicalId($this->getConfiguration('geoloc'),'location:city')->execCmd();
  $url = 'http://api.openhazards.com/GetEarthquakeProbability?q=' . $city . '&m=5&r=100&w=3';
  $result = file($url);
  if ($result === false) {
    return;
  }
  $doc = new DOMDocument();
  $doc->load($url);

  $result = 0;
  foreach($doc->getElementsByTagName('prob') as $data) {
    $result = str_replace("%", "", $data->nodeValue);
  }

  $this->checkAndUpdateCmd('risk', $result);

  log::add(__CLASS__, 'debug', 'Seisme ' . $result);

  return ;
}

public function getAir() {
  $apikey = $this->getConfiguration('aqicn');
  if ($apikey == '') {
    log::add(__CLASS__, 'error', 'API non saisie');
    return;
  }
  if ($this->getConfiguration('geoloc') == 'jeedom') {
            $latitude = config::byKey('info::latitude');
            $longitude = config::byKey('info::longitude');
        } else {
            $geotrav = eqLogic::byId($this->getConfiguration('geoloc'));
            if (!(is_object($geotrav) && $geotrav->getEqType_name() == 'geotrav')) {
                return;
            }
            $geolocval = geotravCmd::byEqLogicIdAndLogicalId($this->getConfiguration('geoloc'),'location:coordinate')->execCmd();
            $geoloctab = explode(',', trim($geolocval));
            $latitude = trim($geoloctab[0]);
            $longitude = trim($geoloctab[1]);
        }
  $url = 'http://api.waqi.info/feed/geo:' . $latitude . ';' . $longitude . '/?token=' . $apikey;
  log::add(__CLASS__, 'debug', 'AQI URL ' . $url);
  $request_http = new com_http($url);
  $content = $request_http->exec(30);
  //$content = file_get_contents($url);
  if ($content === false) {
    return;
  }
  $json = json_decode($content, true);
  if (!isset($json['data']['aqi'])) {
    log::add(__CLASS__, 'error', 'Error in API call ' . $url);
    return;
  }
  log::add(__CLASS__, 'debug', 'Air ' . $json['data']['aqi'] . ' ' . $json['data']['city']['name']);
  if ($json['data']['aqi'] <= 50) {
    $color = 'green';
  } else if ($json['data']['aqi'] <= 100) {
    $color = 'yellow';
  } else if ($json['data']['aqi'] <= 150) {
    $color = 'orange';
  } else if ($json['data']['aqi'] <= 200) {
    $color = 'red';     // 204 0 51
  } else if ($json['data']['aqi'] <= 300) {
    $color = 'magenta'; // 102 0 53
  } else {
    $color = 'brown';
  }
  $this->checkAndUpdateCmd('color', $color);
  $this->checkAndUpdateCmd('aqi', $json['data']['aqi']);
  $this->checkAndUpdateCmd('dominentpol', $json['data']['dominentpol']);
  $this->checkAndUpdateCmd('no2', $json['data']['iaqi']['no2']['v']);
  if (isset($json['data']['iaqi']['o3']['v'])) {
    $this->checkAndUpdateCmd('o3', $json['data']['iaqi']['o3']['v']);
  }
  if (isset($json['data']['iaqi']['pm10']['v'])) {
    $this->checkAndUpdateCmd('pm10', $json['data']['iaqi']['pm10']['v']);
  }
  $this->checkAndUpdateCmd('pm25', $json['data']['iaqi']['pm25']['v']);
  $this->checkAndUpdateCmd('t', $json['data']['iaqi']['t']['v']);
  $this->checkAndUpdateCmd('h', $json['data']['iaqi']['h']['v']);
  $this->checkAndUpdateCmd('p', $json['data']['iaqi']['p']['v']);
  return ;
}

public function getSurf() {
  $coordinates = $this->getCoordinates();
  if ($coordinates === null) {
    log::add(__CLASS__, 'error', 'Surf : localisation absente, choisissez-la puis sauvegardez [' . $this->getName() . ']');
    return;
  }
  $marine = self::getMarine($coordinates);
  // Hauteur significative des vagues, puis hauteur maximale
  $values = array('minimum' => 'wave_height', 'maximum' => 'max_wave_height', 'primaryHeight' => 'primary_swell_height',
    'primaryPeriod' => 'primary_swell_period', 'compassDirection' => 'primary_swell_direction');
  foreach ($values as $logicalId => $key) {
    if (isset($marine[$key])) {
      $this->checkAndUpdateCmd($logicalId, $marine[$key]);
    }
  }
}

public function getPollen() {
  // pollens.fr a fermé et Météo-France ne diffuse pas de données polliniques : niveaux inconnus
  log::add(__CLASS__, 'debug', 'Pollens : la source pollens.fr a fermé, aucune donnée');
  $this->checkAndUpdateCmd('general', -1);
  for ($i = 1; $i < 20; $i++) {
    $this->checkAndUpdateCmd('pollen' . $i, -1);
  }
}

  /**
  * Répartit la prévision de pluie sur 12 pas de 5 minutes
  *
  * Météo-France fournit 6 pas de 5 minutes puis 3 pas de 10 minutes, "dt" étant la fin de chaque pas.
  *
  * @return array|null start (timestamp) et levels (0 inconnu, 1 sec, 2 faible, 3 modérée, 4 forte)
  */
  public static function extractPluie($_data, $_now) {
    if (!isset($_data['forecast'][0]['dt'])) {
      return null;
    }
    $last = end($_data['forecast']);
    if ($last['dt'] <= $_now) {
      return null; // prévision périmée
    }
    $start = $_data['forecast'][0]['dt'] - 300;
    $levels = array_fill(0, 12, 0);
    for ($i = 0; $i < 12; $i++) {
      foreach ($_data['forecast'] as $step) {
        if ($step['dt'] >= $start + ($i + 1) * 300) {
          $levels[$i] = max(0, min(4, intval($step['rain'])));
          break;
        }
      }
    }
    return array('start' => $start, 'levels' => $levels);
  }

  /**
  * Coordonnées de la ville configurée, gardées en cache
  *
  * @return array|null lat, lon
  */
  public function getVilleCoordinates() {
    $ville = $this->getConfiguration('ville');
    $cache = $this->getCache('coordinates');
    if (is_array($cache) && isset($cache['ville']) && $cache['ville'] == $ville) {
      return array('lat' => $cache['lat'], 'lon' => $cache['lon']);
    }
    $data = self::getMeteoFrance('forecast', array('id' => $ville));
    if (!isset($data['position']['lat']) || !isset($data['position']['lon'])) {
      return null;
    }
    $coordinates = array('lat' => $data['position']['lat'], 'lon' => $data['position']['lon']);
    $this->setCache('coordinates', $coordinates + array('ville' => $ville));
    return $coordinates;
  }

  /**
  * Retrieve weather forecast for the next hour
  *
  * @return boolean True if success, false otherwise
  */
  public function getPluie() {
    $ville = $this->getConfiguration('ville');
    if(empty($ville)) {
      log::add(__CLASS__, 'error', __('La ville n\'est pas configurée', __FILE__));
      return false;
    }

    $coordinates = $this->getVilleCoordinates();
    $pluie = null;
    if ($coordinates !== null) {
      $pluie = self::extractPluie(self::getMeteoFrance('rain', $coordinates + array('lang' => 'fr')), time());
    }
    if ($pluie === null) {
      for($i=0; $i <= 11; $i++) {
        $this->checkAndUpdateCmd('prev' . ($i * 5), 0);
      }
      $this->checkAndUpdateCmd('prevTexte', 'Données indisponibles. Problème liaison Météo France');
      $this->checkAndUpdateCmd('echeance', date('Hi'));
      return false;
    }

    $start = $pluie['start'];
    $levels = $pluie['levels'];
    $texts = array('Données indisponibles', 'Pas de pluie', 'Pluie faible', 'Pluie modérée', 'Pluie forte');
    $prevTexte = '';
    $minutesAvantPluie = null;
    $from = 0;
    for ($i = 0; $i <= 11; $i++) {
      $this->checkAndUpdateCmd('prev' . ($i * 5), $levels[$i]);
      if ($levels[$i] > 1 && is_null($minutesAvantPluie)) {
        $minutesAvantPluie = $i * 5;
      }
      // Une ligne par période de même intensité
      if ($i == 11 || $levels[$i + 1] != $levels[$i]) {
        $prevTexte .= date('H:i', $start + $from * 300) . ' - ' . date('H:i', $start + ($i + 1) * 300) . ' : ' . $texts[$levels[$i]] . "\n";
        $from = $i + 1;
      }
    }
    $this->checkAndUpdateCmd('prevTexte', $prevTexte);
    $this->checkAndUpdateCmd('lastUpdate', date('H:i'));
    $this->checkAndUpdateCmd('minutesAvantPluie', $minutesAvantPluie);
    $this->checkAndUpdateCmd('pluieDanslHeure', array_sum($levels));
    $this->checkAndUpdateCmd('echeance', date('Hi', $start));
    log::add(__CLASS__, 'info', sprintf("%s '%s' %s '%s'",
    __('VigilanceMeteo de type', __FILE__),
    $this->getConfiguration('type'),
    __('mise a jour pour la ville', __FILE__),
    $this->getConfiguration('villeNom')));
    return true;
  }

  public function getLink() {
    $link = '';
    if (strpos(network::getNetworkAccess('external'),'https') !== false) {
      $protocole='https://';
    } else {
      $protocole='http://';
    }
    if ($this->getConfiguration('type') == 'maree') {
      $link = $protocole . 'maree.info/' . $this->getConfiguration('port');
    }
    if ($this->getConfiguration('type') == 'air') {
      if ($this->getConfiguration('geoloc') == 'jeedom') {
                $latitude = config::byKey('info::latitude');
                $longitude = config::byKey('info::longitude');
            } else {
                $geotrav = eqLogic::byId($this->getConfiguration('geoloc'));
                if (!(is_object($geotrav) && $geotrav->getEqType_name() == 'geotrav')) {
                    return;
                }
                $geolocval = geotravCmd::byEqLogicIdAndLogicalId($this->getConfiguration('geoloc'),'location:coordinate')->execCmd();
                $geoloctab = explode(',', trim($geolocval));
                $latitude = trim($geoloctab[0]);
                $longitude = trim($geoloctab[1]);
            }
      $link = $protocole . 'waqi.info/#/c/' . $latitude . '/' . $longitude . '/9.2z';
    }
    if (in_array($this->getConfiguration('type'), array('surf', 'plage', 'pluie1h'))) {
      $link = 'https://meteofrance.com/';
    }
    if ($this->getConfiguration('type') == 'pollen') {
      $link = 'https://www.atmo-france.org/';
    }
    if ($this->getConfiguration('type') == 'gdacs') {
      $link = $protocole . 'gdacs.org';
    }
    if ($this->getConfiguration('type') == 'vigilance') {
      $link = 'https://vigilance.meteofrance.fr/';
    }
    if ($this->getConfiguration('type') == 'crue') {
      $link = $protocole . 'www.vigicrues.gouv.fr/niv3-station.php?CdStationHydro=' . $this->getConfiguration('station') . '&CdEntVigiCru=9&GrdSerie=H&ZoomInitial=3&CdStationsSecondaires=';
    }
    log::add(__CLASS__, 'debug', 'Link value : ' . $link);
    return $link;
  }

  public function tideColor($maree,&$bgcolor,&$txtcolor) {
      if($maree < 41) {
        $bgcolor='#E9F2F8'; $txtcolor='black';
      }
      else if($maree < 61) {
        $bgcolor='#8DC1E4'; $txtcolor='black';
      }
      else if($maree < 81) {
        $bgcolor='#2E87C8'; $txtcolor='white';
      }
      else if($maree < 101) {
        $bgcolor='#0664AC'; $txtcolor='white';
      }
      else {
        $bgcolor='#024376'; $txtcolor='white';
      }
  }

  public function toHtml($_version = 'dashboard') {
    $type = $this->getConfiguration('type');
    if (($type == 'maree' && $this->getConfiguration('useTideTemplate','1') == '0') ||
        ($type == 'crue') && $this->getConfiguration('useFloodTemplate','1') == '0')
      return parent::toHtml($_version);
    $replace = $this->preToHtml($_version);
    if (!is_array($replace)) {
      return $replace;
    }
    $version = jeedom::versionAlias($_version);
    if ($this->getDisplay('hideOn' . $version) == 1) {
      return '';
    }
    setlocale(LC_TIME, config::byKey('language','core','fr_FR') .'.utf8');
    $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'refresh');
    if(is_object($cmd)) { $replace['#refresh#'] = $cmd->getId();}
    if ($this->getConfiguration('type') == 'vigilance') {
      foreach ($this->getCmd('info') as $cmd) {
        $replace['#' . $cmd->getLogicalId() . '_history#'] = '';
        $replace['#' . $cmd->getLogicalId() . '_id#'] = $cmd->getId();
        $valeur=ucfirst($cmd->execCmd());
        switch ($valeur) {
          case 'Vert': $valeur = "#00ff1e"; break;
          case 'Jaune': $valeur = "#FFFF00"; break;
          case 'Orange': $valeur = "#FFA500"; break;
          case 'Rouge': $valeur = "#E50000"; break;
        }

        $replace['#' . $cmd->getLogicalId() . '#'] = $valeur;
        $replace['#' . $cmd->getLogicalId() . '_collect#'] = $cmd->getCollectDate();
        if ($cmd->getIsHistorized() == 1) {
          $replace['#' . $cmd->getLogicalId() . '_history#'] = 'history cursor';
        }

      }
      $parameters = $this->getDisplay('parameters');
      if (is_array($parameters)) {
        foreach ($parameters as $key => $value) {
          $replace['#' . $key . '#'] = $value;
        }
      }
      $templatename = 'vigilancemeteo';
    }
    
    else if ($this->getConfiguration('type') == 'maree') {
      $replace['#portid#'] = $this->getConfiguration('port');

      foreach ($this->getCmd('info') as $cmd) {
        $logicalId = $cmd->getLogicalId();
        $replace['#' . $logicalId . '_history#'] = '';
        $replace['#' . $logicalId . '_id#'] = $cmd->getId();

        if ($logicalId == 'maree') {
          $replace['#' . $logicalId . '#'] = $cmd->execCmd();
        } else {
          $replace['#' . $logicalId . '#'] = substr_replace(str_pad($cmd->execCmd(), 4, '0', STR_PAD_LEFT),':',-2,0);
        }
        $replace['#' . $logicalId . '_display#'] = ($cmd->getIsVisible()) ? "visible" : "none";
        $replace['#' . $logicalId . '_collect#'] = $cmd->getCollectDate();
        if ($cmd->getIsHistorized() == 1) {
          $replace['#' . $logicalId . '_history#'] = 'history cursor';
        }
      }
      $replace['#harborName#'] = '';
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'harborName');
      if(is_object($cmd)) $harborName = $cmd->execCmd();
      $replace['#harborName#'] = $harborName;
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'basse');
      $txt = trim($cmd->execCmd());
      if(strlen($txt) == 3) $txt = '0'.$txt;
      $replace['#basse#'] = substr($txt,0,2) .':' .substr($txt,-2);
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'pleine');
      $txt = trim($cmd->execCmd());
      if(strlen($txt) == 3) $txt = '0'.$txt;
      $replace['#pleine#'] = substr($txt,0,2) .':' .substr($txt,-2);
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'maree');
      $maree = $cmd->execCmd();
      self::tideColor($maree,$bgcolor,$txtcolor);
      $replace['#maree#'] = "<div class=\"tideGeneral\" style=\"background-color:$bgcolor; color:$txtcolor\"><center>$maree</center></div>";;
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'prevTide');
      if(is_object($cmd)) {
        $prevTide = $cmd->execCmd();
         if(is_json($prevTide)) {
          $dec =json_decode($prevTide,true);
          if(isset($dec['type'])) {
            $prevTxt = (($dec['type'] == 'PM')?
              '<i class="wi wi-direction-up" style="font-size : 2em;"></i>':
              '<i class="wi wi-direction-down" style="font-size : 2em;"></i>');
            $prevTxt .=  " &nbsp;" .$dec['hauteur'] ."m à " .strftime('%Hh%M',$dec['datetime']);
            if($dec['type'] == 'PM' && $dec['coef'] != -99) {
              self::tideColor($dec['coef'],$bgcolor,$txtcolor);
              $prevTxt .= " <div class=\"tidesTableFactor\" style=\"background-color:$bgcolor; color:$txtcolor\"><center>" .$dec['coef'] ."</center></div>";
            }
            $replace['#prevTide#'] = $prevTxt;
          }
          else $replace['#prevTide#'] = 'NA';
        }
        else {
          $replace['#prevTide#'] = $prevTide;
        }
      }
      else $replace['#prevTide#'] = 'Missing cmd prevTide';

      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'nextTide');
      if(is_object($cmd)) {
        $nextTide = $cmd->execCmd();
        if(is_json($nextTide)) {
          $dec =json_decode($nextTide,true);
          if(isset($dec['type'])) {
            $nextTxt = (($dec['type'] == 'PM')?
              '<i class="wi wi-direction-up" style="font-size : 2em;"></i>':
              '<i class="wi wi-direction-down" style="font-size : 2em;"></i>');
            $nextTxt .=  " &nbsp;" .$dec['hauteur'] ."m à " .strftime('%Hh%M',$dec['datetime']);
            if($dec['type'] == 'PM' && $dec['coef'] != -99) {
              self::tideColor($dec['coef'],$bgcolor,$txtcolor);
              $nextTxt .= " <div class=\"tidesTableFactor\" style=\"background-color:$bgcolor; color:$txtcolor\"><center>" .$dec['coef'] ."</center></div>";
            }
            $replace['#nextTide#'] = $nextTxt;
          }
          else $replace['#nextTide#'] = 'NA';
        }
        else {
          $replace['#nextTide#'] = $nextTide;
        }
      }
      else $replace['#nextTide#'] = 'Missing cmd nextTide';

      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'tidesTable');
      if(is_object($cmd)) {
        $tidesTable = $cmd->execCmd();
        if(is_json($tidesTable)) {
          $dec =json_decode($tidesTable,true);
          $tidesTableTxt = '<table border=0 width=100%><tr><th></th><th>Hauteur</th><th>Heure</th><th>Coefficient</th></tr>';
          $nb = count($dec);
          $jour = 0;
          for($i=0; $i<$nb; $i++) {
            if(isset($dec[$i]['type'])) {
              $datetimeTS = $dec[$i]['datetime'];
              $jour2 = date('z',$datetimeTS);
              if($jour != $jour2) {
                $tidesTableTxt .=  "<tr><td colspan=4><b>" .ucfirst(strftime('%A %e %B',$datetimeTS)) ."</b></td></tr>";
                $jour = $jour2;
              }
              $tidesTableTxt .= "<tr>";
              $type = $dec[$i]['type'];
              $hauteur = $dec[$i]['hauteur'];
              $coef = $dec[$i]['coef'];
              $tidesTableTxt .= "<td>&nbsp;" .(($type=='PM')?
                '<i class="wi wi-direction-up" style="font-size : 1.5em;"></i>':
                '<i class="wi wi-direction-down" style="font-size : 1.5em;"></i>') ."&nbsp;</td>";
              $tidesTableTxt .=  "<td>{$hauteur}m</td><td>" .strftime('%Hh%M',$datetimeTS) ."</td>";
              if($type == 'PM' && $coef != -99) {
                self::tideColor($coef,$bgcolor,$txtcolor);
                $tidesTableTxt .= "<td><span class=\"tidesTableFactor\" style=\"background-color:$bgcolor; color:$txtcolor\"><center>$coef</center></span></td>";
              }
              else $tidesTableTxt .= "<td></td>";
              $tidesTableTxt .= "</tr>";
            }
          }
          $tidesTableTxt .= '</table>';
          $replace['#tidesTable#'] = $tidesTableTxt;
        }
        else {
          $replace['#tidesTable#'] = $tidesTable;
        }
      }
      else $replace['#tidesTable#'] = 'Missing cmd tidesTable. Equipment should be resaved';
      $replace['#url_src#'] = "https://marine.meteoconsult.fr";
      $templatename = 'maree';
    }

    else if ($this->getConfiguration('type') == 'surf') {
      foreach ($this->getCmd('info') as $cmd) {
        $replace['#' . $cmd->getLogicalId() . '_history#'] = '';
        $replace['#' . $cmd->getLogicalId() . '_id#'] = $cmd->getId();
        $replace['#' . $cmd->getLogicalId() . '#'] = $cmd->execCmd();
        $replace['#' . $cmd->getLogicalId() . '_collect#'] = $cmd->getCollectDate();
        if ($cmd->getIsHistorized() == 1) {
          $replace['#' . $cmd->getLogicalId() . '_history#'] = 'history cursor';
        }
      }
      $templatename = 'surf';
    }
    else if ($this->getConfiguration('type') == 'plage') {
      foreach ($this->getCmd('info') as $cmd) {
        $replace['#' . $cmd->getLogicalId() . '_history#'] = '';
        $replace['#' . $cmd->getLogicalId() . '_id#'] = $cmd->getId();
        $replace['#' . $cmd->getLogicalId() . '#'] = $cmd->execCmd();
        $replace['#' . $cmd->getLogicalId() . '_collect#'] = $cmd->getCollectDate();
        if ($cmd->getIsHistorized() == 1) {
          $replace['#' . $cmd->getLogicalId() . '_history#'] = 'history cursor';
        }

      }

      $templatename = 'plage';
    } else if ($this->getConfiguration('type') == 'uvi') {
      foreach ($this->getCmd('info') as $cmd) {
        $replace['#' . $cmd->getLogicalId() . '_history#'] = '';
        $replace['#' . $cmd->getLogicalId() . '_id#'] = $cmd->getId();
        $replace['#' . $cmd->getLogicalId() . '#'] = $cmd->execCmd();
        $replace['#' . $cmd->getLogicalId() . '_collect#'] = $cmd->getCollectDate();
        if ($cmd->getIsHistorized() == 1) {
          $replace['#' . $cmd->getLogicalId() . '_history#'] = 'history cursor';
        }

      }

      $templatename = 'uvi';
    } else if ($this->getConfiguration('type') == 'gdacs') {
      foreach ($this->getCmd('info') as $cmd) {
        $replace['#' . $cmd->getLogicalId() . '_id#'] = $cmd->getId();
        $replace['#' . $cmd->getLogicalId() . '#'] = $cmd->execCmd();
      }

      $yesterday = new DateTime("yesterday");
      $EQ = new DateTime(vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'EQ::date')->execCmd());
      $TC = new DateTime(vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'TC::date')->execCmd());
      $FL = new DateTime(vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'FL::date')->execCmd());
      $VO = new DateTime(vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'VO::date')->execCmd());
      $DR = new DateTime(vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'DR::date')->execCmd());
      if ($EQ > $yesterday) {
        $replace['#EQ_color#'] = "color:" . vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'EQ::level')->execCmd();
      }
      if ($TC > $yesterday) {
        $replace['#TC_color#'] = "color:" . vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'TC::level')->execCmd();
      }
      if ($FL > $yesterday) {
        $replace['#FL_color#'] = "color:" . vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'FL::level')->execCmd();
      }
      if ($VO > $yesterday) {
        $replace['#VO_color#'] = "color:" . vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'VO::level')->execCmd();
      }
      if ($DR > $yesterday) {
        $replace['#DR_color#'] = "color:" . vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'DR::level')->execCmd();
      }

      $templatename = 'gdacs';
    } else if ($this->getConfiguration('type') == 'pollen') {
      $onetemplate = getTemplate('core', $version, '1pollen', 'vigilancemeteo');
      $replace['#background-color#'] = '#262626';
      $chkDisplay0 = $this->getConfiguration('displayNullPollen');
      $sort = array();
      foreach ($this->getCmd('info') as $cmd) {
        $val = $cmd->execCmd();
        switch ($val) {
          case '-1': $color = 'black'; break;
          case '0':  $color = 'black'; break;
          case '1':  $color = 'green'; break;
          case '2':  $color = 'yellow'; break;
          case '3':  $color = 'red';    break;
          default : $color = 'blue';
            log::add(__CLASS__, 'info', "Unprocessed pollen value: $val");
            break;
          /*
          case '1':  $color = 'lime';  break;
          case '2':  $color = 'green'; break;
          case '3':  $color = 'yellow'; break;
          case '4':  $color = 'orange'; break;
          case '5':  $color = 'red';    break;
           */
        }
        if ($cmd->getLogicalId() == 'general') {
          $replace['#general_color#'] = $color;
          if ($replace['#general_color#'] == "yellow" || $replace['#general_color#'] == "lime") {
            $replace['#general_font#'] = "black";
          } else {
            $replace['#general_font#'] = "white";
          }
          $replace['#' . $cmd->getLogicalId() . '_id#'] = $cmd->getId();
          $replace['#id#'] = $this->getId();
          $general = $cmd->execCmd();
          $replace['#' . $cmd->getLogicalId() . '#'] = (($general==-1)?"?":$general);
          $replace['#' . $cmd->getLogicalId() . '_collect#'] = $cmd->getCollectDate();
        } else {
          $value =  $cmd->execCmd();
          if($cmd->getIsVisible() &&
            (($version == 'dashboard' && ($value >0 || ($value == 0 && $chkDisplay0 == 1))) ||
            ($version == 'mobile' && $value >0))) {
            $sort[$cmd->getLogicalId()] = $cmd->execCmd();
            $unitreplace['#id#'] = $this->getId();
            $unitreplace['#value#'] = $value;
            $unitreplace['#name#'] = $cmd->getName();
            $unitreplace['#width#'] = $cmd->execCmd() * 20;
            $unitreplace['#color#'] = $color;
            $unitreplace['#background-color#'] = $replace['#background-color#'];
            $slide[$cmd->getLogicalId()] = template_replace($unitreplace, $onetemplate);
          }
        }
      }
      arsort($sort);
      $i=0;
      $repl[0] = $repl[1] = $repl[2] = $repl[3] =$repl[4] = '';
      foreach ($sort as $key => $value) {
        if ($i < 5) $repl[0] .= $slide[$key];
        else if ($i < 10) $repl[1] .= $slide[$key];
        else if ($i < 15) $repl[2] .= $slide[$key];
        else if ($i < 20) $repl[3] .= $slide[$key];
        else $repl[4] .= $slide[$key];
        $i++;
      }
      if ($version == 'dashboard' ) {
        $replace['#slide#'] = '<div class="item active"> ' .$repl[0] .'</div>';
        for($i=1;$i<5;$i++) if($repl[$i] != '')
          $replace['#slide#'] .= '<div class="item"> ' .$repl[$i] .'</div>';
        if (count($sort) <= 5) {
          $replace['#hiding#'] = 'style="display: none;"';
        } else {
          $replace['#hiding#'] = '';
        }
      }
      else {
        $replace['#slide#'] = '';
        for($i=0;$i<5;$i++) if($repl[$i] != '')
          $replace['#slide#'] .= $repl[$i];
      }
      $templatename = 'pollen';
    }
    else if ($this->getConfiguration('type') == 'crue') {
      $replace['#crue_history#'] = '';
      $station = $this->getConfiguration('station');
      $replace['#station#'] = $station;
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'niveau');
      if(is_object($cmd)) {
        $replace['#crue#'] = $cmd->execCmd();
        $replace['#crue_id#'] = $cmd->getId();
        $replace['#crue_collect#'] = $cmd->getCollectDate();
        if ($cmd->getIsHistorized() == 1) {
          $replace['#crue_history#'] = 'history cursor';
        }
      }
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'dateniveau');
      $replace['#dateniveau#'] = '';
      if(is_object($cmd)) {
        $date = strtotime($cmd->execCmd());
        $dateniveau = strftime("%A %e %b à %H:%M", $date);
        $replace['#dateniveau#'] = $dateniveau;
      }
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'debit');
      if(is_object($cmd)) {
        if ($cmd->execCmd() == 0) {
          $replace['#debit#'] = '';
        } else {
          $cmddeb = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'datedebit');
          $datedebit = '';
          if(is_object($cmddeb)) {
            $date = strtotime($cmddeb->execCmd());
            $datedebit = strftime("%A %e %b à %H:%M", $date);
          }
          $history = '';
          if ($cmd->getIsHistorized() == 1) {
            $history = 'history cursor';
          }
          $replace['#debit#'] = '<span style="margin-left: 30px;" class="debit ' .$history .'" data-cmd_id="' .$cmd->getId() .'" title="Débit mesuré le ' .$datedebit .'">D=' .$cmd->execCmd() .' m³/s</span>';
        }
      }
      $templatename = 'crue';
    } else if ($this->getConfiguration('type') == 'air') {
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'aqi');
      $cmdcolor = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'color');
      $replace['#aqifont#'] = "white";
      switch ($cmdcolor->execCmd()) {
        case 'green':
        $replace['#aqicolor#'] = "#00ff1e";
        $replace['#aqilevel#'] = "Bon";
        $replace['#aqifont#'] = "black";
        break;
        case 'yellow':
        $replace['#aqicolor#'] = "#FFde33";
        $replace['#aqilevel#'] = "Modéré";
        $replace['#aqifont#'] = "black";
        break;
        case 'orange':
        $replace['#aqicolor#'] = "#FF9933";
        $replace['#aqilevel#'] = "Mauvais pour les groupes sensibles";
        break;
        case 'red':
        $replace['#aqicolor#'] = "#CC0033";
        $replace['#aqilevel#'] = "Mauvais";
        break;
        case 'magenta':
        $replace['#aqicolor#'] = "#660035";
        $replace['#aqilevel#'] = "Trés mauvais";
        break;
        case 'brown':
        $replace['#aqicolor#'] = "#7E0023";
        $replace['#aqilevel#'] = "Dangereux";
        break;
      }

      $replace['#aqi_history#'] = '';
      $replace['#aqi#'] = $cmd->execCmd();
      $replace['#aqi_id#'] = $cmd->getId();

      $replace['#aqi_collect#'] = $cmd->getCollectDate();
      if ($cmd->getIsHistorized() == 1) {
        $replace['#aqi_history#'] = 'history cursor';
      }

      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'pm25');
      if(is_object($cmd)) $replace['#pm25#'] = $cmd->execCmd();
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'pm10');
      if(is_object($cmd)) $replace['#pm10#'] = $cmd->execCmd();
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'no2');
      if(is_object($cmd)) $replace['#no2#'] = $cmd->execCmd();
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'o3');
      if(is_object($cmd)) $replace['#o3#'] = $cmd->execCmd();

      $templatename = 'air';
    } else if ($this->getConfiguration('type') == 'seisme') {
      $cmd = vigilancemeteoCmd::byEqLogicIdAndLogicalId($this->getId(),'risk');
      $replace['#seisme_history#'] = '';
      if(is_object($cmd)) {
        $replace['#seisme#'] = $cmd->getConfiguration('value');
        $replace['#seisme_id#'] = $cmd->getId();
        $replace['#seisme_collect#'] = $cmd->getCollectDate();
      }
      if ($cmd->getIsHistorized() == 1) {
        $replace['#seisme_history#'] = 'history cursor';
      }

      $templatename = 'seisme';
    } else if ($this->getConfiguration('type') == 'pluie1h') {
      $replace['#ville#'] = $this->getConfiguration('ville');
      $prevTexte = $this->getCmd(null,'prevTexte');
      $replace['#prevTexte#'] = (is_object($prevTexte)) ? nl2br($prevTexte->execCmd()) : '';
      $replace['#prevTexte_display#'] = (is_object($prevTexte) && $prevTexte->getIsVisible()) ? "#prevTexte_display#" : "none";

      $echeance = $this->getCmd(null,'echeance');
      if (is_object($echeance)) {
        $heure = substr_replace($echeance->execCmd(),':',-2,0);
        $replace['#heure#'] = $heure;
        $replace['#h30#'] = date('H:i',strtotime('+ 30 minutes', mktime($heure[0] . $heure[1], $heure[3] . $heure[4])));
        $replace['#h1h#'] = date('H:i',strtotime('+ 1 hour', mktime($heure[0] . $heure[1], $heure[3] . $heure[4])));
      }

      $color = Array();
      $color[0] = '';
      $color[1] = '';
      $color[2] = ' background: #AAE8FF';
      $color[3] = ' background: #48BFEA';
      $color[4] = ' background: #0094CE';

      $text = Array();
      $text[0] = 'Données indisponibles';
      $text[1] = 'Pas de pluie';
      $text[2] = 'Pluie faible';
      $text[3] = 'Pluie modérée';
      $text[4] = 'Pluie forte';

      for($i=0; $i <= 11; $i++){
        $prev = $this->getCmd(null,'prev' . $i*5);
        if(is_object($prev)){
          $prevision = $prev->execCmd();
          $replace['#prev' . ($i*5) . '#'] = $prevision;
          $replace['#prev' . ($i*5) . 'Color#'] = $color[$prevision];
          $replace['#prev' . ($i*5) . 'Text#'] = $text[$prevision];
        }
      }
      $parameters = $this->getDisplay('parameters');
      if (is_array($parameters)) {
        foreach ($parameters as $key => $value) {
          $replace['#' . $key . '#'] = $value;
        }
      }
      $templatename = 'previsionpluie';
    }
    if (file_exists( __DIR__ ."/../template/$_version/custom.{$templatename}.html")) {
      return $this->postToHtml($_version, template_replace($replace, getTemplate('core', $version, "custom." .$templatename, __CLASS__)));
    }
    else {
      return $this->postToHtml($_version, template_replace($replace, getTemplate('core', $version, $templatename, __CLASS__)));
    }
  }

}

class vigilancemeteoCmd extends cmd {
  public function execute($_options = null) {
    if ($this->getLogicalId() == 'refresh') {
      $this->getEqLogic()->getInformations();
    }
  }
}
