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

try {
    require_once dirname(__FILE__) . '/../../../../core/php/core.inc.php';
    include_file('core', 'authentification', 'php');

    if (!isConnect('admin')) {
        throw new Exception(__('401 - Accès non autorisé', __FILE__));
    }

    if (init('action') == 'searchCity') {
    	$city = init('city');
    	log::add('vigilancemeteo', 'debug', 'Ajax: searchCity - city = ' . $city);
    	$res = vigilancemeteo::searchCity($city);
		if ($res === null) {
			throw new Exception("Impossible d'obtenir le résultat de la recherche");
		}
		ajax::success(json_encode($res));
    }

    if (init('action') == 'getVigilancemeteo') {
        // Tuiles visibles, regroupées par type pour le panneau mobile
        $return = array_fill_keys(array('vigilance', 'pluie1h', 'pollen', 'air', 'crue', 'maree', 'plage', 'seisme', 'surf', 'gdacs'), array());
        foreach (eqLogic::byType('vigilancemeteo', true) as $eqLogic) {
            $type = $eqLogic->getConfiguration('type');
            if ($eqLogic->getIsVisible() == 1 && isset($return[$type])) {
                $return[$type][] = $eqLogic->toHtml(init('version'));
            }
        }
        ajax::success($return);
    }

    throw new Exception(__('Aucune methode correspondante à : ', __FILE__) . init('action'));
    /*     * *********Catch exeption*************** */
} catch (Exception $e) {
    ajax::error(displayException($e), $e->getCode());
}
?>
