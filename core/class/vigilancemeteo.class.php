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

  // Vigilance outre-mer : domaine du service, qui n'est pas le numéro de département
  const MF_OUTREMER = array('971' => 'VIGI971', '972' => 'VIGI972', '973' => 'VIGI973', '974' => 'VIGI974',
    '976' => 'VIGI976', '977' => 'VIGI978-977', '978' => 'VIGI978-977');

  // Phénomènes outre-mer, numérotés autrement qu'en métropole
  const MF_PHENOMENES_OUTREMER = array(
    1 => 'vent', 2 => 'pluie-orages', 6 => 'canicule', 9 => 'vagues-submersion', 10 => 'cyclone', 12 => 'pluie-orages',
  );

  // Couleurs outre-mer : niveau équivalent dans LEVEL, et nom affiché. -1 et 0 : rien à signaler
  const MF_COULEURS_ANTILLES = array(
    -1 => array(1, 'vert'), 0 => array(1, 'vert'), 1 => array(1, 'vert'), 2 => array(2, 'jaune'), 3 => array(3, 'orange'),
    4 => array(4, 'rouge'), 5 => array(4, 'violet'), 6 => array(2, 'gris'),
  );
  // La Réunion et Mayotte : 6 à 10 sont les niveaux de l'alerte cyclonique
  const MF_COULEURS_INDIEN = array(
    -1 => array(1, 'vert'), 0 => array(1, 'vert'), 1 => array(1, 'vert'), 2 => array(2, 'jaune'), 3 => array(3, 'orange'),
    4 => array(4, 'rouge'), 6 => array(2, 'bleu-gris'), 7 => array(2, 'pré-alerte'), 8 => array(3, 'orange'),
    9 => array(4, 'rouge'), 10 => array(4, 'violet'),
  );

  // Méthode de mise à jour et cron de chaque type d'équipement
  // La marée est gérée à part, dans cron() : elle change à l'heure de chaque étale
  const TYPES = array(
    'vigilance' => array('update' => 'getVigilance', 'cron' => 'cron15'),
    'pluie1h' => array('update' => 'getPluie', 'cron' => 'cron5'),
    'crue' => array('update' => 'getCrue', 'cron' => 'cron15'),
    'maree' => array('update' => 'getMaree', 'cron' => ''),
    'plage' => array('update' => 'getPlage', 'cron' => 'cronHourly'),
    'surf' => array('update' => 'getSurf', 'cron' => 'cronHourly'),
    'air' => array('update' => 'getAir', 'cron' => 'cronHourly'),
    'gdacs' => array('update' => 'getGDACS', 'cron' => 'cronHourly'),
    'pollen' => array('update' => 'getPollen', 'cron' => 'cronHourly'),
  );

  // Couleurs de l'indice de qualité de l'air : fond, libellé, texte
  const AIR_COLORS = array(
    'green' => array('#00ff1e', 'Bon', 'black'),
    'yellow' => array('#FFde33', 'Modéré', 'black'),
    'orange' => array('#FF9933', 'Mauvais pour les groupes sensibles', 'white'),
    'red' => array('#CC0033', 'Mauvais', 'white'),
    'magenta' => array('#660035', 'Très mauvais', 'white'),
    'brown' => array('#7E0023', 'Dangereux', 'white'),
  );

  // Indice pollen d'Atmo France et des associations agréées de surveillance de la qualité de l'air, licence ODbL
  // https://www.data.gouv.fr/datasets/indice-pollen
  const POLLEN_URL = 'https://data.atmo-france.org/geoserver/ind_pol/ows';
  const GEO_URL = 'https://geo.api.gouv.fr/communes';
  const POLLEN_FIELDS = array(
    'general' => 'code_qual',
    'pollen3' => 'code_aul', // aulne
    'pollen8' => 'code_boul', // bouleau
    'pollen11' => 'code_oliv', // olivier
    'pollen15' => 'code_gram', // graminées
    'pollen18' => 'code_arm', // armoise
    'pollen19' => 'code_ambr', // ambroisie
  );

  const GDACS_TYPES = array('EQ', 'TC', 'FL', 'VO', 'DR');

  public static $_widgetPossibility = array('custom' => true);

  /* ---------- Planification ---------- */

  public static function cron() {
    foreach (eqLogic::byType(__CLASS__, true) as $eqLogic) {
      if ($eqLogic->getConfiguration('type') == 'maree') {
        $eqLogic->updateData();
      }
    }
  }

  public static function cron5() {
    self::updateByCron(__FUNCTION__);
  }

  public static function cron15() {
    self::updateByCron(__FUNCTION__);
  }

  public static function cronHourly() {
    self::updateByCron(__FUNCTION__);
  }

  private static function updateByCron($_cron) {
    foreach (eqLogic::byType(__CLASS__, true) as $eqLogic) {
      $type = $eqLogic->getConfiguration('type');
      if (isset(self::TYPES[$type]) && self::TYPES[$type]['cron'] == $_cron) {
        $eqLogic->updateData();
      }
    }
  }

  /**
  * Met à jour l'équipement. Une erreur est journalisée sans bloquer les autres équipements.
  */
  public function updateData() {
    $type = $this->getConfiguration('type');
    if (!isset(self::TYPES[$type])) {
      return;
    }
    try {
      $changed = $this->{self::TYPES[$type]['update']}();
      if ($type != 'maree' || $changed != 0) {
        $this->refreshWidget();
      }
    } catch (Throwable $e) {
      log::add(__CLASS__, 'error', "Mise à jour de [" . $this->getName() . "] : " . $e->getMessage());
    }
  }

  public function getInformations() {
    $this->updateData();
    $this->refreshWidget();
  }

  /* ---------- Accès réseau ---------- */

  /**
  * Adresse à journaliser, sans paramètres ni coordonnées
  */
  private static function logUrl($_url) {
    return parse_url($_url, PHP_URL_HOST) . preg_replace('#/geo:.*$#', '', parse_url($_url, PHP_URL_PATH));
  }

  /**
  * Lit une URL. Les paramètres ne sont jamais journalisés : ils peuvent contenir une clé.
  *
  * @return string|null contenu, null en cas d'erreur
  */
  private static function fetch($_url, $_options = array()) {
    $ch = curl_init($_url);
    curl_setopt_array($ch, $_options + array(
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
      log::add(__CLASS__, 'warning', self::logUrl($_url) . " : HTTP $httpCode $error");
      return null;
    }
    return $content;
  }

  /**
  * @return array|null réponse décodée, null en cas d'erreur
  */
  private static function fetchJson($_url) {
    $content = self::fetch($_url);
    if ($content === null) {
      return null;
    }
    $json = json_decode($content, true);
    if (!is_array($json)) {
      log::add(__CLASS__, 'warning', self::logUrl($_url) . ' : réponse illisible');
      return null;
    }
    return $json;
  }

  /**
  * Appelle le service Météo-France
  */
  public static function getMeteoFrance($_path, $_params) {
    return self::fetchJson(self::MF_URL . $_path . '?' . http_build_query($_params + array('token' => self::MF_TOKEN)));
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

  /* ---------- Localisation ---------- */

  /**
  * Valeur d'une commande de la localisation geotrav choisie
  */
  private function getGeotravValue($_logicalId) {
    $geoloc = $this->getConfiguration('geoloc', 'none');
    $geotrav = is_numeric($geoloc) ? eqLogic::byId($geoloc) : null;
    if (!is_object($geotrav) || $geotrav->getEqType_name() != 'geotrav') {
      return '';
    }
    $cmd = geotravCmd::byEqLogicIdAndLogicalId($geoloc, $_logicalId);
    return is_object($cmd) ? trim($cmd->execCmd()) : '';
  }

  /**
  * Coordonnées de la localisation choisie (Jeedom ou geotrav)
  *
  * @return array|null lat, lon
  */
  public function getCoordinates() {
    if ($this->getConfiguration('geoloc') == 'jeedom') {
      $coordinates = array(config::byKey('info::latitude'), config::byKey('info::longitude'));
    } else {
      $coordinates = array_map('trim', explode(',', $this->getGeotravValue('location:coordinate')));
    }
    if (count($coordinates) != 2 || !is_numeric($coordinates[0]) || !is_numeric($coordinates[1])) {
      return null;
    }
    return array('lat' => $coordinates[0], 'lon' => $coordinates[1]);
  }

  /**
  * Département de la localisation choisie, au sens de la vigilance
  *
  * @return string vide si absent ou non couvert
  */
  public function getDepartement() {
    if ($this->getConfiguration('geoloc') == 'jeedom') {
      $postal = config::byKey('info::postalCode');
      $departement = substr($postal, 0, 2);
      if ($departement == '20') {
        $departement = (substr($postal, 2, 1) <= '1') ? '2A' : '2B';
      } elseif ($departement == '97') {
        $departement = substr($postal, 0, 3);
      }
    } else {
      $departement = $this->getGeotravValue('location:department');
      $postal = ($departement == '971') ? $this->getGeotravValue('location:zip') : '';
    }
    // Saint-Barthélemy et Saint-Martin ont gardé un code postal en 971
    if ($postal == '97133') {
      return '977';
    }
    if ($postal == '97150') {
      return '978';
    }
    if (isset(self::MF_OUTREMER[$departement])) {
      return $departement;
    }
    if (in_array($departement, array('92', '93', '94'))) {
      return '75'; // Paris et la petite couronne forment une seule zone
    }
    return preg_match('/^(0[1-9]|[1-8][0-9]|9[0-5]|2[AB])$/', $departement) ? $departement : '';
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

  /* ---------- Cycle de vie ---------- */

  public function loadCmdFromConf($_update = false) {
    $file = __DIR__ . '/../config/devices/' . $this->getConfiguration('type') . '.json';
    if (!is_file($file)) {
      return;
    }
    $device = json_decode(file_get_contents($file), true);
    if (!isset($device['commands'])) {
      return;
    }
    foreach ($device['commands'] as $command) {
      $cmd = null;
      foreach ($this->getCmd() as $existing) {
        if ((isset($command['logicalId']) && $existing->getLogicalId() == $command['logicalId'])
        || (isset($command['name']) && $existing->getName() == $command['name'])) {
          $cmd = $existing;
          break;
        }
      }
      try {
        if ($cmd === null) {
          $cmd = new vigilancemeteoCmd();
          $cmd->setEqLogic_id($this->getId());
        } else {
          // Conserver le nom et l'affichage choisis par l'utilisateur
          $command['name'] = $cmd->getName();
          unset($command['display']);
        }
        utils::a2o($cmd, $command);
        $cmd->setConfiguration('logicalId', $cmd->getLogicalId());
        $cmd->save();
      } catch (Exception $e) {
        log::add(__CLASS__, 'error', 'Commande ' . $command['logicalId'] . ' de [' . $this->getName() . '] : ' . $e->getMessage());
      }
    }
  }

  private function createCmd($_logicalId, $_name, $_subType) {
    if (is_object($this->getCmd(null, $_logicalId))) {
      return;
    }
    $cmd = new vigilancemeteoCmd();
    $cmd->setName($_name);
    $cmd->setEqLogic_id($this->getId());
    $cmd->setLogicalId($_logicalId);
    $cmd->setType('info');
    $cmd->setSubType($_subType);
    $cmd->save();
  }

  public function postUpdate() {
    $type = $this->getConfiguration('type');
    if ($type == 'vigilance') {
      $departement = $this->getDepartement();
      if (in_array($departement, self::MF_LITTORAL) || isset(self::MF_OUTREMER[$departement])) {
        $this->createCmd('mer', __('Mer', __FILE__), 'string');
      }
    }
    if ($type == 'pluie1h') {
      for ($i = 0; $i < 60; $i += 5) {
        $this->createCmd('prev' . $i, __('Prévision à ' . $i . '-' . ($i + 5), __FILE__), 'numeric');
      }
    }
  }

  /**
  * Appelée par Jeedom après une sauvegarde depuis l'interface, une fois les commandes enregistrées
  */
  public function postAjax() {
    $this->loadCmdFromConf();
    if ($this->getIsEnable() == 0) {
      return;
    }
    if ($this->getConfiguration('type') == 'maree') {
      $this->resetMaree(); // le port a pu changer
    }
    $this->updateData();
  }

  public function preRemove() {
    $this->deleteMareeFile();
  }

  /* ---------- Météo-France ---------- */

  public function getVigilance() {
    if ($this->getConfiguration('geoloc', 'none') == 'none') {
      return;
    }
    $departement = $this->getDepartement();
    if ($departement == '') {
      // Ne pas annoncer "vert" pour un département non couvert
      log::add(__CLASS__, 'warning', 'Vigilance : département absent ou non couvert [' . $this->getName() . ']');
      return;
    }
    if (isset(self::MF_OUTREMER[$departement])) {
      $this->getVigilanceOutremer($departement);
      return;
    }

    $domains = array($departement);
    if (in_array($departement, self::MF_LITTORAL)) {
      $domains[] = $departement . '10';
    }
    $niveau = $crue = $mer = 1;
    $risques = array();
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
          $risques[] = self::MF_PHENOMENES[$id] . ' ' . self::LEVEL[$couleur];
        }
      }
    }
    $risque = (count($risques) > 0) ? implode(', ', $risques) : 'RAS';
    log::add(__CLASS__, 'debug', "Vigilance $departement : " . self::LEVEL[$niveau] . ', ' . $risque);

    $this->checkAndUpdateCmd('vigilance', self::LEVEL[$niveau]);
    $this->checkAndUpdateCmd('crue', self::LEVEL[$crue]);
    $this->checkAndUpdateCmd('risque', $risque);
    $this->checkAndUpdateCmd('mer', self::LEVEL[$mer]);
  }

  /**
  * Vigilance outre-mer : même service, mais autre route, autres phénomènes et autres couleurs
  *
  * La commande crue n'est pas mise à jour, ces bulletins n'ont pas de phénomène inondation.
  */
  private function getVigilanceOutremer($_departement) {
    $params = array('domain' => self::MF_OUTREMER[$_departement]);
    if ($_departement == '974') {
      $params['warning_type'] = 'vigilance4colors'; // sans ce type, La Réunion n'a pas de bulletin
    }
    $vigilance = self::extractVigilanceOutremer(self::getMeteoFrance('warning/full', $params), $_departement, time());
    if ($vigilance === null) {
      log::add(__CLASS__, 'warning', "Vigilance indisponible, périmée ou illisible pour le département $_departement, valeurs précédentes conservées");
      return;
    }
    log::add(__CLASS__, 'debug', "Vigilance $_departement : " . $vigilance['vigilance'] . ', ' . $vigilance['risque']);
    foreach ($vigilance as $logicalId => $value) {
      $this->checkAndUpdateCmd($logicalId, $value);
    }
  }

  /**
  * Valeurs des commandes d'après un bulletin outre-mer
  *
  * @param array|null $_data réponse de warning/full
  * @param string $_departement
  * @param int $_now
  * @return array|null null si le bulletin est inutilisable : une couleur inconnue ne doit pas passer pour du vert
  */
  public static function extractVigilanceOutremer($_data, $_departement, $_now) {
    // Ces bulletins n'ont pas de fin de validité : au-delà de 48 h sans mise à jour, ils sont jugés périmés
    if (empty($_data['phenomenons_items']) || !isset($_data['update_time']) || $_data['update_time'] < $_now - 172800) {
      return null;
    }
    $couleurs = in_array($_departement, array('974', '976')) ? self::MF_COULEURS_INDIEN : self::MF_COULEURS_ANTILLES;
    $max = isset($_data['color_max']) ? intval($_data['color_max']) : 1;
    if (!isset($couleurs[$max])) {
      return null;
    }
    $niveau = $couleurs[$max][0];
    $mer = 1;
    $risques = array();
    foreach ($_data['phenomenons_items'] as $phenomenon) {
      $id = isset($phenomenon['phenomenon_id']) ? intval($phenomenon['phenomenon_id']) : 0;
      if (!isset($phenomenon['phenomenon_max_color_id']) || !isset($couleurs[intval($phenomenon['phenomenon_max_color_id'])])) {
        return null;
      }
      list($couleur, $nom) = $couleurs[intval($phenomenon['phenomenon_max_color_id'])];
      $niveau = max($niveau, $couleur);
      if ($id == 9) {
        $mer = $couleur;
      }
      if ($couleur > 1) {
        $risques[] = (isset(self::MF_PHENOMENES_OUTREMER[$id]) ? self::MF_PHENOMENES_OUTREMER[$id] : 'autre') . ' ' . $nom;
      }
    }
    return array(
      'vigilance' => self::LEVEL[$niveau],
      'risque' => (count($risques) > 0) ? implode(', ', $risques) : 'RAS',
      'mer' => self::LEVEL[$mer],
    );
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
  * Pluie dans l'heure
  *
  * @return boolean
  */
  public function getPluie() {
    $ville = $this->getConfiguration('ville');
    if (empty($ville)) {
      log::add(__CLASS__, 'error', __('La ville n\'est pas configurée', __FILE__));
      return false;
    }

    $coordinates = $this->getVilleCoordinates();
    $pluie = null;
    if ($coordinates !== null) {
      $pluie = self::extractPluie(self::getMeteoFrance('rain', $coordinates + array('lang' => 'fr')), time());
    }
    if ($pluie === null) {
      for ($i = 0; $i <= 11; $i++) {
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

  /* ---------- Autres sources ---------- */

  /**
  * Code INSEE de la commune de la localisation choisie, gardé en cache
  *
  * @return string|null vide si aucune commune française, null si la localisation ou le service manque
  */
  private function getInseeCode() {
    $coordinates = $this->getCoordinates();
    if ($coordinates === null) {
      log::add(__CLASS__, 'warning', 'Pollens [' . $this->getName() . '] : latitude et longitude absentes de la localisation choisie');
      return null;
    }
    $key = $coordinates['lat'] . ',' . $coordinates['lon'];
    $cache = $this->getCache('insee');
    if (is_array($cache) && isset($cache['key']) && $cache['key'] == $key) {
      return $cache['code'];
    }
    $data = self::fetchJson(self::GEO_URL . '?' . http_build_query($coordinates + array('fields' => 'code')));
    if ($data === null) {
      return null;
    }
    $code = isset($data[0]['code']) ? $data[0]['code'] : '';
    if ($code != '') {
      $this->setCache('insee', array('key' => $key, 'code' => $code));
    }
    return $code;
  }

  /**
  * Niveau du plugin pour une classe de l'indice pollen d'Atmo France
  *
  * L'échelle 0 à 3 de pollens.fr est gardée, les scénarios existants l'utilisent.
  * Atmo France : 0 indisponible, 1 très faible, 2 faible, 3 modéré, 4 élevé (seuil d'alerte), 5 très élevé, 6 extrêmement élevé
  *
  * @return int -1 si inconnu
  */
  public static function pollenLevel($_class) {
    $class = is_numeric($_class) ? intval($_class) : 0;
    return ($class < 1 || $class > 6) ? -1 : min($class - 1, 3);
  }

  /**
  * Niveaux du jour demandé dans la réponse d'Atmo France
  *
  * @param array $_data réponse GeoJSON
  * @param string $_date Y-m-d
  * @return array|null logicalId => niveau, null si le jour est absent
  */
  public static function extractPollen($_data, $_date) {
    foreach (isset($_data['features']) ? $_data['features'] : array() as $feature) {
      $properties = isset($feature['properties']) ? $feature['properties'] : array();
      if (!isset($properties['date_ech']) || substr($properties['date_ech'], 0, 10) != $_date) {
        continue;
      }
      $levels = array();
      foreach (self::POLLEN_FIELDS as $logicalId => $field) {
        $levels[$logicalId] = self::pollenLevel(isset($properties[$field]) ? $properties[$field] : 0);
      }
      return $levels;
    }
    return null;
  }

  /**
  * Indice pollen d'Atmo France (données ouvertes, sans clé). En cas de panne, les derniers niveaux sont gardés.
  */
  public function getPollen() {
    $code = $this->getInseeCode();
    if ($code === null) {
      return;
    }
    $levels = null;
    if (preg_match('/^[0-9][0-9AB][0-9]{3}$/', $code)) {
      $data = self::fetchJson(self::POLLEN_URL . '?' . http_build_query(array(
        'service' => 'WFS',
        'version' => '2.0.0',
        'request' => 'GetFeature',
        'typeNames' => 'ind_pol:ind_pol',
        'outputFormat' => 'application/json',
        'CQL_FILTER' => "code_zone='" . $code . "'",
      )));
      if ($data === null) {
        return;
      }
      $levels = self::extractPollen($data, date('Y-m-d'));
    }
    if ($levels === null) {
      log::add(__CLASS__, 'info', 'Pollens [' . $this->getName() . '] : pas d\'indice aujourd\'hui pour la commune ' . $code
        . (substr($code, 0, 2) == '97' ? ' (outre-mer non couvert par Atmo France)' : ''));
      $levels = array();
    }
    // Les espèces que l'indice ne couvre pas restent inconnues
    $this->checkAndUpdateCmd('general', isset($levels['general']) ? $levels['general'] : -1);
    for ($i = 1; $i < 20; $i++) {
      $this->checkAndUpdateCmd('pollen' . $i, isset($levels['pollen' . $i]) ? $levels['pollen' . $i] : -1);
    }
  }

  public function getGDACS() {
    $feed = self::fetch('https://www.gdacs.org/xml/rss.xml');
    $xml = ($feed === null) ? false : @simplexml_load_string($feed);
    if ($xml === false || !isset($xml->channel->item)) {
      log::add(__CLASS__, 'warning', 'GDACS : flux indisponible ou illisible');
      return;
    }
    $done = array();
    foreach ($xml->channel->item as $item) {
      // Seul l'événement le plus récent de chaque type est gardé
      $type = substr((string) $item->guid, 0, 2);
      if (!in_array($type, self::GDACS_TYPES) || isset($done[$type])) {
        continue;
      }
      $done[$type] = true;
      if ($type == 'DR') {
        $words = explode(' ', (string) $item->description);
        $level = str_replace('.', '', end($words));
      } else {
        $words = explode(' ', (string) $item->title);
        $level = reset($words);
      }
      $this->checkAndUpdateCmd($type . '::title', (string) $item->title);
      $this->checkAndUpdateCmd($type . '::link', (string) $item->link);
      $this->checkAndUpdateCmd($type . '::level', strtolower($level));
      $this->checkAndUpdateCmd($type . '::date', (string) $item->pubDate);
    }
  }

  /**
  * Dernière mesure d'une station : Vigicrues, sinon Hub'Eau
  *
  * @param string $_grandeur H (hauteur en m) ou Q (débit en m³/s)
  * @return array|null value, date
  */
  private static function getHydro($_station, $_grandeur) {
    $station = rawurlencode($_station);
    $data = self::fetchJson("https://www.vigicrues.gouv.fr/services/observations.json/?CdStationHydro=$station&GrdSerie=$_grandeur&FormatDate=iso");
    if (!empty($data['Serie']['ObssHydro'])) {
      $last = end($data['Serie']['ObssHydro']);
      return array('value' => $last['ResObsHydro'], 'date' => date('Y-m-d H:i:s', strtotime($last['DtObsHydro'])));
    }
    $data = self::fetchJson("https://hubeau.eaufrance.fr/api/v2/hydrometrie/observations_tr?code_entite=$station&size=1&grandeur_hydro=$_grandeur&fields=date_obs,resultat_obs,continuite_obs_hydro");
    if (!empty($data['data'])) {
      $last = end($data['data']);
      // Hub'Eau fournit des mm et des l/s
      return array('value' => $last['resultat_obs'] / 1000, 'date' => date('Y-m-d H:i:s', strtotime($last['date_obs'])));
    }
    return null;
  }

  public function getCrue() {
    $station = $this->getConfiguration('station');
    if ($station == '') {
      log::add(__CLASS__, 'error', 'Station non saisie');
      return;
    }
    foreach (array('H' => array('niveau', 'dateniveau'), 'Q' => array('debit', 'datedebit')) as $grandeur => $cmds) {
      $mesure = self::getHydro($station, $grandeur);
      if ($mesure === null) {
        log::add(__CLASS__, 'info', "Aucune mesure ($cmds[0]) pour la station $station");
        continue;
      }
      $this->checkAndUpdateCmd($cmds[0], $mesure['value'], $mesure['date']);
      $this->checkAndUpdateCmd($cmds[1], $mesure['date'], $mesure['date']);
    }
  }

  public function getAir() {
    $apikey = $this->getConfiguration('aqicn');
    if ($apikey == '') {
      log::add(__CLASS__, 'error', 'API non saisie');
      return;
    }
    $coordinates = $this->getCoordinates();
    if ($coordinates === null) {
      return;
    }
    $json = self::fetchJson('https://api.waqi.info/feed/geo:' . $coordinates['lat'] . ';' . $coordinates['lon'] . '/?token=' . rawurlencode($apikey));
    if ($json === null) {
      return;
    }
    if (!isset($json['data']['aqi'])) {
      log::add(__CLASS__, 'error', "Qualité de l'air : réponse invalide, vérifiez la clé AQICN");
      return;
    }
    $data = $json['data'];
    $color = 'brown';
    foreach (array(50 => 'green', 100 => 'yellow', 150 => 'orange', 200 => 'red', 300 => 'magenta') as $max => $name) {
      if ($data['aqi'] <= $max) {
        $color = $name;
        break;
      }
    }
    $this->checkAndUpdateCmd('color', $color);
    $this->checkAndUpdateCmd('aqi', $data['aqi']);
    if (isset($data['dominentpol'])) {
      $this->checkAndUpdateCmd('dominentpol', $data['dominentpol']);
    }
    // Toutes les stations ne mesurent pas tout
    foreach (array('no2', 'o3', 'pm10', 'pm25', 't', 'h', 'p') as $key) {
      if (isset($data['iaqi'][$key]['v'])) {
        $this->checkAndUpdateCmd($key, $data['iaqi'][$key]['v']);
      }
    }
  }

  /* ---------- Marées (Météo Consult, même source que Home Assistant) ---------- */

  public static function mareeListHarbors() {
    $file = __DIR__ . '/../config/PortsMareeInfo.json';
    $harbors = json_decode(file_get_contents($file), true);
    if (!is_array($harbors)) {
      log::add(__CLASS__, 'warning', "Liste des ports illisible : $file");
      return null;
    }
    uasort($harbors, function ($a, $b) {
      return strcmp($a['name'], $b['name']);
    });
    return $harbors;
  }

  private function getMareeFile() {
    return __DIR__ . '/../../data/getMaree-' . $this->getId() . '.json';
  }

  private function deleteMareeFile() {
    if (is_file($this->getMareeFile())) {
      unlink($this->getMareeFile());
    }
  }

  private function resetMaree() {
    $this->deleteMareeFile();
    $this->emptyMaree('', 'Données en attente');
  }

  public function emptyMaree($_harborName, $_error = '') {
    $values = array('maree' => 0, 'pleine' => 0, 'basse' => 0, 'harborName' => $_harborName,
      'prevTide' => 'NA', 'nextTide' => 'NA', 'tidesTable' => $_error, 'TSnextTide' => 0);
    foreach ($values as $logicalId => $value) {
      $this->checkAndUpdateCmd($logicalId, $value);
    }
  }

  /**
  * Contenu du fichier de marées de l'équipement, téléchargé si besoin (au plus une requête toutes les 3 minutes)
  *
  * @return array|null liste des jours
  */
  private function loadMarees($_harbor) {
    $file = $this->getMareeFile();
    if (!is_file($file)) {
      $delay = 180;
      $lastcall = strtotime(config::byKey('lastcall-meteoconsult', __CLASS__, '2000-01-01'));
      if (time() - $lastcall <= $delay) {
        $cmd = $this->getCmd(null, 'TSnextTide');
        if (is_object($cmd) && $cmd->execCmd() == 0) {
          $this->checkAndUpdateCmd('tidesTable', 'Données disponibles après ' . date('H:i:s', $lastcall + $delay));
        }
        return null;
      }
      config::save('lastcall-meteoconsult', date('Y-m-d H:i:s'), __CLASS__);
      $content = self::fetch('https://ws.meteoconsult.fr/meteoconsultmarine/androidtab/115/fr/v30/previsionsSpot.php?lat=' . $_harbor['latitude'] . '&lon=' . $_harbor['longitude'],
        array(CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:158.0) Gecko/20100101 Firefox/158.0'));
      if ($content === null) {
        return null;
      }
      if (!is_dir(dirname($file))) {
        @mkdir(dirname($file), 0775, true);
      }
      file_put_contents($file, $content);
    }
    $data = json_decode(file_get_contents($file), true);
    if (empty($data['contenu']['marees'])) {
      log::add(__CLASS__, 'warning', 'Marées : réponse illisible [' . $this->getName() . ']');
      $this->deleteMareeFile();
      return null;
    }
    return $data['contenu']['marees'];
  }

  /**
  * @return int nombre de commandes modifiées, -1 en cas d'erreur
  */
  public function getMaree() {
    $port = $this->getConfiguration('port');
    if ($port == '') {
      $this->emptyMaree('', 'Marée : Port non saisi; Equipement: ' . $this->getName());
      return -1;
    }
    $cmd = $this->getCmd(null, 'TSnextTide');
    if (is_object($cmd) && $cmd->execCmd() > time()) {
      return 0; // rien ne change avant la prochaine étale
    }
    $harbor = null;
    foreach ((array) self::mareeListHarbors() as $candidate) {
      if ($candidate['id'] == $port && isset($candidate['latitude'])) {
        $harbor = $candidate;
        break;
      }
    }
    if ($harbor === null) {
      log::add(__CLASS__, 'warning', "Coordonnées du port non trouvées. Port: $port Equipement: " . $this->getName());
      $this->emptyMaree('', "Harbor coordinate not found Port: $port");
      return -1;
    }
    $days = $this->loadMarees($harbor);
    if ($days === null) {
      return -1;
    }

    $now = time();
    $harborName = $harbor['name'];
    $tides = array();
    $prev = $next = null; // positions dans $tides
    foreach ($days as $day) {
      foreach ($day['etales'] as $etale) {
        $datetime = strtotime($etale['datetime']);
        $tides[] = array('type' => $etale['type_etale'], 'hauteur' => $etale['hauteur'], 'datetime' => $datetime,
          'coef' => isset($etale['coef']) ? $etale['coef'] : -99);
        if ($datetime < $now) {
          $prev = count($tides) - 1;
        } else if ($next === null && $datetime > $now) {
          $next = count($tides) - 1;
          if (isset($day['lieu'])) {
            $harborName = trim(preg_replace('/Heures Locales.*$/is', '', $day['lieu']));
          }
        }
      }
    }
    $table = array_slice($tides, ($prev === null) ? 0 : $prev);
    $prevTide = ($prev === null) ? array() : $tides[$prev];
    $nextTide = ($next === null) ? array() : $tides[$next];
    $maree = -99;
    $pleine = $basse = 0;
    foreach (array($prevTide, $nextTide) as $tide) {
      if (!isset($tide['type'])) {
        continue;
      }
      if ($tide['type'] == 'PM') {
        $pleine = date('Hi', $tide['datetime']);
        $maree = $tide['coef'];
      } else {
        $basse = date('Hi', $tide['datetime']);
      }
    }
    if (count($table) < 10) {
      $this->deleteMareeFile(); // sera téléchargé à nouveau à la prochaine étale
    }
    log::add(__CLASS__, 'debug', "Port: $harborName Marée: $maree Pleine: $pleine Basse: $basse");

    $values = array('maree' => $maree, 'pleine' => $pleine, 'basse' => $basse, 'harborName' => $harborName,
      'prevTide' => json_encode($prevTide), 'nextTide' => json_encode($nextTide), 'tidesTable' => json_encode($table),
      'TSnextTide' => isset($nextTide['datetime']) ? $nextTide['datetime'] : 0);
    $changed = 0;
    foreach ($values as $logicalId => $value) {
      $changed += $this->checkAndUpdateCmd($logicalId, $value) ? 1 : 0;
    }
    return $changed;
  }

  /* ---------- Fonction utilisable dans les scénarios ---------- */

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
      else log::add(__CLASS__, 'debug', "Command not found: $cmd_id");
      return(null);
    }

  /* ---------- Affichage ---------- */

  public function getLink() {
    switch ($this->getConfiguration('type')) {
      case 'vigilance':
        return 'https://vigilance.meteofrance.fr/';
      case 'pluie1h':
      case 'plage':
      case 'surf':
        return 'https://meteofrance.com/';
      case 'pollen':
        return 'https://www.atmo-france.org/';
      case 'gdacs':
        return 'https://www.gdacs.org';
      case 'maree':
        return 'https://maree.info/' . $this->getConfiguration('port');
      case 'crue':
        return 'https://www.vigicrues.gouv.fr/niv3-station.php?CdStationHydro=' . $this->getConfiguration('station') . '&CdEntVigiCru=9&GrdSerie=H&ZoomInitial=3&CdStationsSecondaires=';
      case 'air':
        $coordinates = $this->getCoordinates();
        return ($coordinates === null) ? '' : 'https://waqi.info/#/c/' . $coordinates['lat'] . '/' . $coordinates['lon'] . '/9.2z';
    }
    return '';
  }

  /**
  * Couleurs de fond et de texte d'un coefficient de marée
  */
  private static function tideStyle($_coef) {
    foreach (array(41 => '#E9F2F8; color:black', 61 => '#8DC1E4; color:black', 81 => '#2E87C8; color:white', 101 => '#0664AC; color:white') as $max => $style) {
      if ($_coef < $max) {
        return 'background-color:' . $style;
      }
    }
    return 'background-color:#024376; color:white';
  }

  private static function tideIcon($_type, $_size) {
    return '<i class="wi wi-direction-' . (($_type == 'PM') ? 'up' : 'down') . '" style="font-size : ' . $_size . 'em;"></i>';
  }

  /**
  * Date en toutes lettres, dans la langue de Jeedom
  */
  private static function longDate($_timestamp) {
    return date_fr(date('l j F', $_timestamp));
  }

  /**
  * Balises communes d'une commande : valeur, identifiant, date de collecte et historique
  */
  private static function cmdTags($_cmd, $_tag = null) {
    $tag = ($_tag === null) ? $_cmd->getLogicalId() : $_tag;
    return array(
      '#' . $tag . '#' => $_cmd->execCmd(),
      '#' . $tag . '_id#' => $_cmd->getId(),
      '#' . $tag . '_collect#' => $_cmd->getCollectDate(),
      '#' . $tag . '_history#' => ($_cmd->getIsHistorized() == 1) ? 'history cursor' : '',
    );
  }

  private function infoTags() {
    $tags = array();
    foreach ($this->getCmd('info') as $cmd) {
      $tags = array_merge($tags, self::cmdTags($cmd));
    }
    return $tags;
  }

  /**
  * Valeur d'une commande, ou valeur par défaut si elle n'existe pas
  */
  private function cmdValue($_logicalId, $_default = '') {
    $cmd = $this->getCmd(null, $_logicalId);
    return is_object($cmd) ? $cmd->execCmd() : $_default;
  }

  private function vigilanceTags() {
    $colors = array('vert' => '#00ff1e', 'jaune' => '#FFFF00', 'orange' => '#FFA500', 'rouge' => '#E50000');
    $tags = $this->infoTags();
    foreach ($this->getCmd('info') as $cmd) {
      $value = $cmd->execCmd();
      $tags['#' . $cmd->getLogicalId() . '#'] = isset($colors[$value]) ? $colors[$value] : ucfirst($value);
    }
    return $tags;
  }

  private function tideTag($_logicalId) {
    $value = $this->cmdValue($_logicalId, "Missing cmd $_logicalId");
    $tide = is_json($value) ? json_decode($value, true) : null;
    if (!is_array($tide)) {
      return $value;
    }
    if (!isset($tide['type'])) {
      return 'NA';
    }
    $html = self::tideIcon($tide['type'], 2) . ' &nbsp;' . $tide['hauteur'] . 'm à ' . date('H\hi', $tide['datetime']);
    if ($tide['type'] == 'PM' && $tide['coef'] != -99) {
      $html .= ' <div class="tidesTableFactor" style="' . self::tideStyle($tide['coef']) . '"><center>' . $tide['coef'] . '</center></div>';
    }
    return $html;
  }

  private function tidesTableTag() {
    $value = $this->cmdValue('tidesTable', 'Missing cmd tidesTable. Equipment should be resaved');
    $tides = is_json($value) ? json_decode($value, true) : null;
    if (!is_array($tides)) {
      return $value;
    }
    $html = '<table border=0 width=100%><tr><th></th><th>Hauteur</th><th>Heure</th><th>Coefficient</th></tr>';
    $day = '';
    foreach ($tides as $tide) {
      if (!isset($tide['type'])) {
        continue;
      }
      if ($day != date('Ymd', $tide['datetime'])) {
        $day = date('Ymd', $tide['datetime']);
        $html .= '<tr><td colspan=4><b>' . ucfirst(self::longDate($tide['datetime'])) . '</b></td></tr>';
      }
      $coef = '';
      if ($tide['type'] == 'PM' && $tide['coef'] != -99) {
        $coef = '<span class="tidesTableFactor" style="' . self::tideStyle($tide['coef']) . '"><center>' . $tide['coef'] . '</center></span>';
      }
      $html .= '<tr><td>&nbsp;' . self::tideIcon($tide['type'], 1.5) . '&nbsp;</td><td>' . $tide['hauteur'] . 'm</td><td>'
        . date('H\hi', $tide['datetime']) . '</td><td>' . $coef . '</td></tr>';
    }
    return $html . '</table>';
  }

  private function mareeTags() {
    $tags = $this->infoTags();
    foreach ($this->getCmd('info') as $cmd) {
      $tags['#' . $cmd->getLogicalId() . '_display#'] = ($cmd->getIsVisible()) ? 'visible' : 'none';
    }
    foreach (array('basse', 'pleine') as $logicalId) {
      $tags['#' . $logicalId . '#'] = substr_replace(str_pad($this->cmdValue($logicalId, 0), 4, '0', STR_PAD_LEFT), ':', -2, 0);
    }
    $maree = $this->cmdValue('maree', 0);
    $cmd = $this->getCmd(null, 'maree');
    $tags['#risque_id#'] = is_object($cmd) ? $cmd->getId() : '';
    $tags['#risque_history#'] = isset($tags['#maree_history#']) ? $tags['#maree_history#'] : '';
    $tags['#maree#'] = '<div class="tideGeneral" style="' . self::tideStyle($maree) . '"><center>' . $maree . '</center></div>';
    $tags['#portid#'] = $this->getConfiguration('port');
    $tags['#prevTide#'] = $this->tideTag('prevTide');
    $tags['#nextTide#'] = $this->tideTag('nextTide');
    $tags['#tidesTable#'] = $this->tidesTableTag();
    $tags['#url_src#'] = 'https://marine.meteoconsult.fr';
    return $tags;
  }

  private function gdacsTags() {
    $tags = $this->infoTags();
    foreach (self::GDACS_TYPES as $type) {
      // Seuls les événements récents sont colorés
      $recent = strtotime($this->cmdValue($type . '::date')) > strtotime('yesterday');
      $tags['#' . $type . '_color#'] = $recent ? 'color:' . $this->cmdValue($type . '::level') : '';
    }
    return $tags;
  }

  private function pollenTags($_version) {
    $colors = array('-1' => 'black', '0' => 'black', '1' => 'green', '2' => 'yellow', '3' => 'red');
    $background = '#262626';
    $itemTemplate = getTemplate('core', $_version, '1pollen', __CLASS__);
    $showNull = ($_version == 'dashboard' && $this->getConfiguration('displayNullPollen') == 1);
    $tags = array('#background-color#' => $background);
    $levels = $items = array();
    foreach ($this->getCmd('info') as $cmd) {
      $logicalId = $cmd->getLogicalId();
      $value = $cmd->execCmd();
      $color = isset($colors[$value]) ? $colors[$value] : 'blue';
      if ($logicalId == 'general') {
        $tags = array_merge($tags, self::cmdTags($cmd));
        $tags['#general_color#'] = $color;
        $tags['#general_font#'] = ($color == 'yellow') ? 'black' : 'white';
        $tags['#general#'] = ($value == -1) ? '?' : $value;
      } else if ($cmd->getIsVisible() && is_numeric($value) && ($value > 0 || ($value == 0 && $showNull))) {
        $levels[$logicalId] = $value;
        $items[$logicalId] = template_replace(array('#id#' => $this->getId(), '#value#' => $value, '#name#' => $cmd->getName(),
          '#width#' => $value * 20, '#color#' => $color, '#background-color#' => $background), $itemTemplate);
      }
    }
    arsort($levels);
    $slides = array();
    foreach (array_chunk(array_keys($levels), 5) as $chunk) {
      $slides[] = implode('', array_map(function ($logicalId) use ($items) {
        return $items[$logicalId];
      }, $chunk));
    }
    if ($_version == 'dashboard') {
      $tags['#slide#'] = '<div class="item active"> ' . implode('</div><div class="item"> ', $slides) . '</div>';
      $tags['#hiding#'] = (count($levels) <= 5) ? 'style="display: none;"' : '';
    } else {
      $tags['#slide#'] = implode('', $slides);
    }
    return $tags;
  }

  private function crueTags() {
    $tags = array('#crue#' => '', '#crue_id#' => '', '#crue_collect#' => '', '#crue_history#' => '', '#dateniveau#' => '', '#debit#' => '');
    $tags['#station#'] = $this->getConfiguration('station');
    $niveau = $this->getCmd(null, 'niveau');
    if (is_object($niveau)) {
      $tags = array_merge($tags, self::cmdTags($niveau, 'crue'));
    }
    $time = strtotime($this->cmdValue('dateniveau'));
    if ($time) {
      $tags['#dateniveau#'] = self::longDate($time) . ' à ' . date('H:i', $time);
    }
    $debit = $this->getCmd(null, 'debit');
    if (is_object($debit) && $debit->execCmd() != 0) {
      $time = strtotime($this->cmdValue('datedebit'));
      $history = ($debit->getIsHistorized() == 1) ? 'history cursor' : '';
      $tags['#debit#'] = '<span style="margin-left: 30px;" class="debit ' . $history . '" data-cmd_id="' . $debit->getId() . '" title="Débit mesuré le '
        . ($time ? self::longDate($time) . ' à ' . date('H:i', $time) : '') . '">D=' . $debit->execCmd() . ' m³/s</span>';
    }
    return $tags;
  }

  private function airTags() {
    $color = $this->cmdValue('color');
    list($background, $level, $font) = isset(self::AIR_COLORS[$color]) ? self::AIR_COLORS[$color] : array('transparent', '', 'inherit');
    $tags = $this->infoTags();
    unset($tags['#color#']); // réservée à la couleur de texte de la tuile
    return array_merge($tags, array('#aqicolor#' => $background, '#aqilevel#' => $level, '#aqifont#' => $font));
  }

  private function pluieTags() {
    $colors = array('', '', ' background: #AAE8FF', ' background: #48BFEA', ' background: #0094CE');
    $texts = array('Données indisponibles', 'Pas de pluie', 'Pluie faible', 'Pluie modérée', 'Pluie forte');
    $prevTexte = $this->getCmd(null, 'prevTexte');
    $visible = (is_object($prevTexte) && $prevTexte->getIsVisible());
    $tags = array(
      '#ville#' => $this->getConfiguration('ville'),
      '#prevTexte#' => is_object($prevTexte) ? nl2br($prevTexte->execCmd()) : '',
      '#prevTexte_display#' => $visible ? 'block' : 'none',
    );
    $echeance = str_pad($this->cmdValue('echeance', '0'), 4, '0', STR_PAD_LEFT);
    $time = mktime(intval(substr($echeance, 0, 2)), intval(substr($echeance, -2)), 0);
    $tags['#heure#'] = date('H:i', $time);
    $tags['#h30#'] = date('H:i', $time + 1800);
    $tags['#h1h#'] = date('H:i', $time + 3600);
    for ($i = 0; $i < 60; $i += 5) {
      $level = max(0, min(4, intval($this->cmdValue('prev' . $i, 0))));
      $tags['#prev' . $i . '#'] = $level;
      $tags['#prev' . $i . 'Color#'] = $colors[$level];
      $tags['#prev' . $i . 'Text#'] = $texts[$level];
    }
    return $tags;
  }

  private function seismeTags() {
    $cmd = $this->getCmd(null, 'risk');
    return is_object($cmd) ? self::cmdTags($cmd, 'seisme') : array('#seisme#' => '', '#seisme_id#' => '', '#seisme_collect#' => '', '#seisme_history#' => '');
  }

  public function toHtml($_version = 'dashboard') {
    $type = $this->getConfiguration('type');
    $templates = array('vigilance' => 'vigilancemeteo', 'pluie1h' => 'previsionpluie');
    $template = isset($templates[$type]) ? $templates[$type] : $type;
    if (!is_file(__DIR__ . "/../template/dashboard/$template.html") || $type == ''
    || ($type == 'maree' && $this->getConfiguration('useTideTemplate', '1') == '0')
    || ($type == 'crue' && $this->getConfiguration('useFloodTemplate', '1') == '0')) {
      return parent::toHtml($_version);
    }
    $replace = $this->preToHtml($_version);
    if (!is_array($replace)) {
      return $replace;
    }
    $version = jeedom::versionAlias($_version);
    if ($this->getDisplay('hideOn' . $version) == 1) {
      return '';
    }
    $refresh = $this->getCmd(null, 'refresh');
    if (is_object($refresh)) {
      $replace['#refresh#'] = $refresh->getId();
    }
    switch ($type) {
      case 'vigilance': $tags = $this->vigilanceTags(); break;
      case 'pluie1h': $tags = $this->pluieTags(); break;
      case 'maree': $tags = $this->mareeTags(); break;
      case 'crue': $tags = $this->crueTags(); break;
      case 'air': $tags = $this->airTags(); break;
      case 'gdacs': $tags = $this->gdacsTags(); break;
      case 'pollen': $tags = $this->pollenTags($version); break;
      case 'seisme': $tags = $this->seismeTags(); break;
      default: $tags = $this->infoTags(); // plage, surf
    }
    $replace = array_merge($replace, $tags);
    $parameters = $this->getDisplay('parameters');
    if (is_array($parameters)) {
      foreach ($parameters as $key => $value) {
        $replace['#' . $key . '#'] = $value;
      }
    }
    if (file_exists(__DIR__ . "/../template/$version/custom.$template.html")) {
      $template = 'custom.' . $template;
    }
    return $this->postToHtml($_version, template_replace($replace, getTemplate('core', $version, $template, __CLASS__)));
  }

}

class vigilancemeteoCmd extends cmd {
  public function execute($_options = null) {
    if ($this->getLogicalId() == 'refresh') {
      $this->getEqLogic()->getInformations();
    }
  }
}
