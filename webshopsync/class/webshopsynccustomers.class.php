<?php
/* Copyright (C) 2026
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    htdocs/custom/webshopsync/class/webshopsynccustomers.class.php
 * \ingroup webshopsync
 * \brief   Shop customer group -> price group tag of the linked partner (the shop is the master, plan decision 8).
 *
 * dolisync "customers" (changed_since + after_id cursor) gives price_level 1 Listaár (B2C), 2 Üzleti partner,
 * 3 Viszonteladó. Only partners already linked to a shop customer (by an imported order) are changed; the tag is set
 * with navonlineSetPriceGroup() (the other price group tags removed, partner price level set). A partner tagged Export
 * in Dolibarr is left alone (the shop has no export group) with a warning.
 */

require_once __DIR__.'/../lib/webshopsync.lib.php';
require_once __DIR__.'/webshopsyncorders.class.php';
require_once dirname(__DIR__, 2).'/navonline/lib/navonline.lib.php';

/**
 * Customer group sync
 */
class WebshopSyncCustomers
{
	/** @var DoliDB */
	public $db;

	/** @var string */
	public $runId = '';

	/** @var array<string,int> */
	public $stat = array('read' => 0, 'changed' => 0, 'same' => 0, 'unlinked' => 0, 'skipped' => 0);

	/**
	 * @param DoliDB $db    Database handler
	 * @param string $runId Run id
	 */
	public function __construct($db, $runId = '')
	{
		$this->db = $db;
		$this->runId = $runId;
	}

	/**
	 * Price group tag of a shop price level.
	 *
	 * @param int $level 1, 2, 3
	 * @return int Category id
	 */
	public static function tagOfLevel($level)
	{
		return getDolGlobalInt($level === 2 ? 'NAVONLINE_PRICEGROUP_PARTNER' : ($level === 3 ? 'NAVONLINE_PRICEGROUP_RESELLER' : 'NAVONLINE_PRICEGROUP_LIST'));
	}

	/**
	 * Apply one page of changed customers.
	 *
	 * @param array<int,array<string,mixed>> $customers Customers
	 * @param bool                           $dry       Dry run
	 * @return void
	 */
	public function apply(array $customers, $dry)
	{
		$links = new WebshopSyncOrders($this->db);
		$names = array(getDolGlobalInt('NAVONLINE_PRICEGROUP_LIST') => 'Listaár (B2C)', getDolGlobalInt('NAVONLINE_PRICEGROUP_PARTNER') => 'Üzleti partner', getDolGlobalInt('NAVONLINE_PRICEGROUP_RESELLER') => 'Viszonteladó', getDolGlobalInt('NAVONLINE_PRICEGROUP_EXPORT') => 'Export', 0 => 'nincs címke');
		foreach ($customers as $c) {
			$this->stat['read']++;
			if (!empty($c['deleted'])) {
				$this->stat['skipped']++;
				continue;
			}
			$link = $links->findLink('customer', (string) ((int) $c['id_customer']));
			if (!$link || (int) $link->fk_object <= 0) {
				$this->stat['unlinked']++;
				continue;
			}
			$socId = (int) $link->fk_object;
			$level = (int) ($c['price_level'] ?? 1);
			$target = self::tagOfLevel(in_array($level, array(1, 2, 3), true) ? $level : 1);
			$current = navonlinePriceGroupOf($this->db, $socId);
			if ($current === $target) {
				$this->stat['same']++;
				continue;
			}
			$soc = $this->db->getRow('SELECT nom FROM '.$this->db->prefix().'societe WHERE rowid = '.$socId);
			$who = ($soc ? $soc->nom : '#'.$socId).' (bolti vevő '.((int) $c['id_customer']).')';
			if ($current > 0 && $current === getDolGlobalInt('NAVONLINE_PRICEGROUP_EXPORT')) {
				webshopsyncLog($this->db, 'customers', 'warning', $who.': a boltban '.$names[$target].', a Dolibarrban Export – nem változtattam', $this->runId, (string) $c['id_customer'], 'societe', $socId);
				$this->stat['skipped']++;
				continue;
			}
			if (!$dry && !navonlineSetPriceGroup($this->db, $socId, $target)) {
				webshopsyncLog($this->db, 'customers', 'error', $who.': az árcsoport beállítása nem sikerült ('.$this->db->lasterror().')', $this->runId, (string) $c['id_customer'], 'societe', $socId);
				continue;
			}
			webshopsyncLog($this->db, 'customers', 'info', ($dry ? '[próba] ' : '').$who.': '.($names[$current] ?? '?').' → '.$names[$target], $this->runId, (string) $c['id_customer'], 'societe', $socId);
			$this->stat['changed']++;
		}
	}
}
