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
 * \file    htdocs/custom/webshopsync/class/webshopsyncstock.class.php
 * \ingroup webshopsync
 * \brief   Sellable stock -> shop (dolisync "stock").
 *
 * Sellable = physical stock in the webshop warehouse (WEBSHOPSYNC_WAREHOUSE, Kecskemét) − reserved, where reserved =
 * product quantity of validated / in-shipment customer orders (manual and webshop) minus what validated delivery notes
 * already shipped of them. No safety stock, incoming supplier orders do not count (user's decision). Rounded down to a
 * whole unit. Sent with orders_imported_up_to = the order cursor, moved before the first order whose import failed
 * (that order is not reserved in Dolibarr, so the shop must still deduct it). Only changed products are sent, plus
 * one full round a day; nothing before WEBSHOPSYNC_STOCK_FROM (the opening inventory, 2027-01-01).
 */

require_once __DIR__.'/../lib/webshopsync.lib.php';
require_once __DIR__.'/webshopsyncorders.class.php';
require_once __DIR__.'/webshopsyncprices.class.php';

/**
 * Stock push
 */
class WebshopSyncStock
{
	const S_SENT = 1;
	const S_ERROR = -1;

	/** @var DoliDB */
	public $db;

	/** @var string */
	public $runId = '';

	/** @var array<string,int> */
	public $stat = array('sent' => 0, 'updated' => 0, 'unchanged' => 0, 'error' => 0);

	/** @var WebshopSyncOrders */
	private $links;

	/**
	 * @param DoliDB $db    Database handler
	 * @param string $runId Run id
	 */
	public function __construct($db, $runId = '')
	{
		$this->db = $db;
		$this->runId = $runId;
		$this->links = new WebshopSyncOrders($db);
	}

	/**
	 * First day of the stock push (the opening inventory of the go-live).
	 *
	 * @return string Y-m-d
	 */
	public static function fromDate()
	{
		$d = getDolGlobalString('WEBSHOPSYNC_STOCK_FROM', '2027-01-01');
		return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '2027-01-01';
	}

	/**
	 * Sellable quantity of the webshop products.
	 *
	 * @return array<string,array{qty:int,physical:float,reserved:float}>
	 */
	public function current()
	{
		$P = $this->db->prefix();
		$wh = getDolGlobalInt('WEBSHOPSYNC_WAREHOUSE', 3);
		$refs = array_keys((new WebshopSyncPrices($this->db))->current());	// the webshop products: priced on all three levels
		if (!$refs) {
			return array();
		}
		$in = "'".implode("','", array_map(array($this->db, 'escape'), $refs))."'";
		$sql = 'SELECT p.ref, COALESCE(ps.reel, 0) AS physical,';
		$sql .= ' COALESCE((SELECT SUM(cd.qty - COALESCE((SELECT SUM(ed.qty) FROM '.$P.'expeditiondet ed JOIN '.$P.'expedition e ON e.rowid = ed.fk_expedition AND e.fk_statut > 0';
		$sql .= " WHERE ed.fk_elementdet = cd.rowid), 0)) FROM ".$P.'commandedet cd JOIN '.$P.'commande c ON c.rowid = cd.fk_commande';
		$sql .= ' WHERE cd.fk_product = p.rowid AND c.fk_statut IN (1, 2) AND c.entity IN ('.getEntity('commande').')), 0) AS reserved';
		$sql .= ' FROM '.$P.'product p LEFT JOIN '.$P.'product_stock ps ON ps.fk_product = p.rowid AND ps.fk_entrepot = '.((int) $wh);
		$sql .= ' WHERE p.entity IN ('.getEntity('product').') AND p.ref IN ('.$in.') ORDER BY p.ref';
		$res = $this->db->query($sql);
		$out = array();
		while ($res && ($o = $this->db->fetch_object($res))) {
			$reserved = max(0, (float) $o->reserved);
			$out[(string) $o->ref] = array('qty' => (int) floor((float) $o->physical - $reserved + 1e-9), 'physical' => (float) $o->physical, 'reserved' => $reserved);
		}
		return $out;
	}

	/**
	 * Order cursor for the shop: the orders up to it are reserved in Dolibarr.
	 *
	 * @return int
	 */
	public function importedUpTo()
	{
		$cursor = (int) webshopsyncGetState($this->db, 'orders_after_id', '0');
		$failed = $this->links->failedOrderIds(1);
		if ($failed && $failed[0] - 1 < $cursor) {
			$cursor = max(0, $failed[0] - 1);
		}
		return $cursor;
	}

	/**
	 * Items to send now.
	 *
	 * @param bool $full Send all (daily full round)
	 * @return array<int,array{reference:string,quantity:int}>
	 */
	public function plan($full)
	{
		$items = array();
		foreach ($this->current() as $ref => $c) {
			if (!$full) {
				$row = $this->links->findLink('stock', $ref);
				if ($row && (int) $row->status === self::S_SENT) {
					$d = (array) json_decode((string) $this->db->getRow('SELECT data FROM '.$this->db->prefix().'webshopsync_link WHERE rowid = '.((int) $row->rowid))->data, true);
					if (isset($d['qty']) && (int) $d['qty'] === $c['qty']) {
						continue;
					}
				}
			}
			$items[] = array('reference' => (string) $ref, 'quantity' => $c['qty']);
		}
		return $items;
	}

	/**
	 * Store the answer of the shop.
	 *
	 * @param array<int,array{reference:string,quantity:int}> $items Sent
	 * @param array<string,mixed>                             $resp  Response
	 * @return void
	 */
	public function remember(array $items, array $resp)
	{
		$err = array();
		foreach ((array) ($resp['errors'] ?? array()) as $e) {
			$err[(string) ($e['reference'] ?? ($items[(int) ($e['index'] ?? -1)]['reference'] ?? ''))] = (string) ($e['error'] ?? 'error');
		}
		foreach ($items as $it) {
			$ref = $it['reference'];
			if (isset($err[$ref])) {
				$this->links->saveLink('stock', $ref, $ref, 'product', 0, self::S_ERROR, 'a bolt elutasította: '.$err[$ref]);
				webshopsyncLog($this->db, 'stock', 'error', $ref.': a bolt elutasította ('.$err[$ref].')', $this->runId, $ref);
				$this->stat['error']++;
				continue;
			}
			$this->links->saveLink('stock', $ref, $ref, 'product', 0, self::S_SENT, 'elküldve: '.$it['quantity']);
			global $conf;
			$this->db->query('UPDATE '.$this->db->prefix()."webshopsync_link SET data = '".$this->db->escape(json_encode(array('qty' => $it['quantity'], 'at' => dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S'))))."' WHERE objtype = 'stock' AND remote_id = '".$this->db->escape($ref)."' AND entity = ".((int) $conf->entity).' AND shop = '.webshopsyncShopId());
			$this->stat['sent']++;
		}
		$this->stat['updated'] += (int) ($resp['updated'] ?? 0);
		$this->stat['unchanged'] += (int) ($resp['unchanged'] ?? 0);
	}
}
