<?php
/* Copyright (C) 2026
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \defgroup   webshopsync     Module WebshopSync
 * \brief      Webshop összekötő: PrestaShop (alubox.net, dolisync module) <-> Dolibarr.
 *
 * \file       htdocs/custom/webshopsync/core/modules/modWebshopSync.class.php
 * \ingroup    webshopsync
 * \brief      Module descriptor for WebshopSync
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Description and activation class for module WebshopSync
 */
class modWebshopSync extends DolibarrModules
{
	/**
	 * Constructor. Define names, constants, directories, boxes, permissions
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf;

		$this->db = $db;

		// Development-range id (500000+), next to NavOnline 500120, Mentes 500121, Kimutatások 500122
		$this->numero = 500123;
		$this->rights_class = 'webshopsync';
		$this->family = 'interface';
		$this->module_position = '91';
		$this->name = preg_replace('/^mod/i', '', get_class($this));

		$this->description = 'Webshop összekötő (PrestaShop ↔ Dolibarr): rendelések, bizonylatok, készlet és árak';
		$this->descriptionlong = $this->description;
		$this->editor_name = '';
		$this->editor_url = '';
		$this->version = 'development';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'globe';

		$this->module_parts = array(
			'triggers' => 0,
			'login' => 0,
			'substitutions' => 0,
			'menus' => 0,
			'tpl' => 0,
			'barcode' => 0,
			'models' => 0,
			'printing' => 0,
			'theme' => 0,
			'css' => array(),
			'js' => array(),
			'hooks' => array(),
			'moduleforexternal' => 0,
		);

		$this->dirs = array('/webshopsync/temp');
		$this->config_page_url = array('setup.php@webshopsync');

		$this->hidden = false;
		$this->depends = array('modNavOnline', 'modCommande', 'modExpedition', 'modFacture', 'modStock', 'modCron');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('webshopsync@webshopsync');
		$this->phpmin = array(8, 1);
		$this->need_dolibarr_version = array(19, -3);

		// Non-secret settings only; the shared key lives in config/credentials.php (filled in by hand by the user).
		// Every job is off and dry run is on until it is switched on explicitly.
		$this->const = array(
			1 => array('WEBSHOPSYNC_SHOP_ID', 'chaine', '1', 'Webshop id', 0, 'current', 0),
			2 => array('WEBSHOPSYNC_DRY_RUN', 'chaine', '1', 'Dry run: read and report only', 0, 'current', 0),
		);

		if (!isModEnabled('webshopsync')) {
			$conf->webshopsync = new stdClass();
			$conf->webshopsync->enabled = 0;
		}

		$this->tabs = array();
		$this->dictionaries = array();
		$this->boxes = array();

		// One run every 5 minutes (never more often: WEBSHOPSYNC_MIN_INTERVAL); off until enabled in Setup > Scheduled jobs
		$this->cronjobs = array(
			0 => array(
				'label' => 'WebshopSyncRun',
				'jobtype' => 'method',
				'class' => '/webshopsync/class/webshopsync.class.php',
				'objectname' => 'WebshopSync',
				'method' => 'doScheduledJob',
				'parameters' => '',
				'comment' => 'Webshop connector: orders, order states, documents, stock and prices (serial, at most every 5 minutes)',
				'frequency' => 5,
				'unitfrequency' => 60,
				'status' => 0,
				'test' => 'isModEnabled("webshopsync")',
				'priority' => 55,
			),
		);

		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = $this->numero.'01';
		$this->rights[$r][1] = 'Read webshop connector status and log';
		$this->rights[$r][4] = 'sync';
		$this->rights[$r][5] = 'read';
		$r++;
		$this->rights[$r][0] = $this->numero.'02';
		$this->rights[$r][1] = 'Run the webshop connector and resolve its errors';
		$this->rights[$r][4] = 'sync';
		$this->rights[$r][5] = 'run';
		$r++;

		$this->menu = array();
	}

	/**
	 * Function called when module is enabled.
	 *
	 * @param  string    $options Options when enabling module ('', 'noboxes')
	 * @return int<-1,1>          1 if OK, <=0 if KO
	 */
	public function init($options = '')
	{
		$result = $this->_load_tables('/webshopsync/sql/');
		if ($result < 0) {
			return -1;
		}
		$this->remove($options);
		$sql = array();
		return $this->_init($sql, $options);
	}

	/**
	 * Function called when module is disabled.
	 *
	 * @param  string    $options Options when enabling module ('', 'noboxes')
	 * @return int<-1,1>          1 if OK, <=0 if KO
	 */
	public function remove($options = '')
	{
		$sql = array();
		return $this->_remove($sql, $options);
	}
}
