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
 * \file    htdocs/custom/webshopsync/class/webshopsyncprices.class.php
 * \ingroup webshopsync
 * \brief   HUF net prices (levels 1-3) -> shop (dolisync "prices").
 *
 * The webshop products are the products with a price on all three levels (Listaár, Üzleti partner ár, Viszonteladói
 * ár). The last sent prices are kept per product (link objtype 'price', data JSON); only changed products are sent,
 * the first time all of them (expected answer: unchanged = both sides agree). A change above 20% on any level waits
 * for approval on the setup page (Geizhals must be told in advance); above 50% it is sent with confirm_large_change
 * once approved. Invalid prices (missing, 0, wrong order) are never sent.
 */

require_once __DIR__.'/../lib/webshopsync.lib.php';
require_once __DIR__.'/webshopsyncorders.class.php';

/**
 * Price push
 */
class WebshopSyncPrices
{
	const P_SENT = 1;
	const P_WAITING = 2;
	const P_ERROR = -1;

	/** Relative change that needs approval, and the one the shop refuses without confirm_large_change */
	const APPROVAL_LIMIT = 0.20;
	const SHOP_LIMIT = 0.50;

	/** @var DoliDB */
	public $db;

	/** @var string */
	public $runId = '';

	/** @var array<string,int> */
	public $stat = array('sent' => 0, 'unchanged' => 0, 'updated' => 0, 'waiting' => 0, 'invalid' => 0, 'error' => 0);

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
	 * Current Dolibarr prices of the webshop products.
	 *
	 * @return array<string,array{l:string,p:string,r:string}> ref => list / partner / reseller net HUF
	 */
	public function current()
	{
		$P = $this->db->prefix();
		$sql = 'SELECT p.ref, pp.price_level, pp.price FROM '.$P.'product p JOIN '.$P.'product_price pp ON pp.fk_product = p.rowid';
		$sql .= ' WHERE p.entity IN ('.getEntity('product').') AND p.tosell = 1 AND pp.price_level IN (1, 2, 3)';
		$sql .= ' AND pp.rowid = (SELECT pp2.rowid FROM '.$P.'product_price pp2 WHERE pp2.fk_product = pp.fk_product AND pp2.price_level = pp.price_level ORDER BY pp2.date_price DESC, pp2.rowid DESC LIMIT 1)';
		$res = $this->db->query($sql);
		$by = array();
		while ($res && ($o = $this->db->fetch_object($res))) {
			$by[(string) $o->ref][(int) $o->price_level] = (float) $o->price;
		}
		$out = array();
		foreach ($by as $ref => $lv) {
			if (!empty($lv[1]) && !empty($lv[2]) && !empty($lv[3])) {
				$out[$ref] = array('l' => $this->num($lv[1]), 'p' => $this->num($lv[2]), 'r' => $this->num($lv[3]));
			}
		}
		ksort($out);
		return $out;
	}

	/**
	 * What to send now: changed products, minus the ones waiting for approval.
	 *
	 * @param bool $dry Dry run (no state written)
	 * @return array{items:array<int,array<string,mixed>>,refs:string[],waiting:array<string,string>,invalid:array<string,string>}
	 */
	public function plan($dry)
	{
		$items = array();
		$refs = array();
		$waiting = array();
		$invalid = array();
		foreach ($this->current() as $ref => $c) {
			$hash = md5($c['l'].'|'.$c['p'].'|'.$c['r']);
			$row = $this->links->findLink('price', $ref);
			$data = $row ? (array) json_decode((string) $this->db->getRow('SELECT data FROM '.$this->db->prefix().'webshopsync_link WHERE rowid = '.((int) $row->rowid))->data, true) : array();
			if (!((float) $c['r'] <= (float) $c['p'] && (float) $c['p'] <= (float) $c['l'])) {
				// Reported once per wrong price (not every 5 minutes)
				if (!$row || (int) $row->status !== self::P_ERROR || ($data['invalid'] ?? '') !== $hash) {
					$invalid[$ref] = 'rossz sorrend: viszonteladói '.$c['r'].' / partneri '.$c['p'].' / lista '.$c['l'];
					if (!$dry) {
						$this->save($ref, self::P_ERROR, array_merge($data, array('invalid' => $hash)), $invalid[$ref]);
					}
				}
				continue;
			}
			$last = isset($data['sent']) ? (array) $data['sent'] : null;
			if ($last && md5($last['l'].'|'.$last['p'].'|'.$last['r']) === $hash && (int) $row->status === self::P_SENT) {
				continue;	// unchanged since the last successful send
			}
			if ($row && (int) $row->status === self::P_ERROR && ($data['tried'] ?? '') === $hash) {
				continue;	// refused by the shop at these prices: only a new price is tried again
			}
			$change = 0.0;
			if ($last) {
				foreach (array('l', 'p', 'r') as $k) {
					if ((float) $last[$k] > 0) {
						$change = max($change, abs((float) $c[$k] - (float) $last[$k]) / (float) $last[$k]);
					}
				}
			}
			$approved = ($data['approved'] ?? '') === $hash;
			if ($change > self::APPROVAL_LIMIT && !$approved) {
				$waiting[$ref] = $this->fmtChange($last, $c, $change);
				if (!$dry) {
					$this->save($ref, self::P_WAITING, array_merge($data, array('pending' => $c)), 'jóváhagyásra vár: '.$waiting[$ref]);
				}
				continue;
			}
			$item = array('reference' => (string) $ref, 'list_net' => $c['l'], 'partner_net' => $c['p'], 'reseller_net' => $c['r']);
			if ($change > self::SHOP_LIMIT) {
				$item['confirm_large_change'] = true;
			}
			$items[] = $item;
			$refs[] = (string) $ref;
		}
		return array('items' => $items, 'refs' => $refs, 'waiting' => $waiting, 'invalid' => $invalid);
	}

	/**
	 * Store the answer of the shop.
	 *
	 * @param array<int,array<string,mixed>> $items Sent items
	 * @param array<string,mixed>            $resp  Response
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
			$c = array('l' => $it['list_net'], 'p' => $it['partner_net'], 'r' => $it['reseller_net']);
			$row = $this->links->findLink('price', $ref);
			$data = $row ? (array) json_decode((string) $this->db->getRow('SELECT data FROM '.$this->db->prefix().'webshopsync_link WHERE rowid = '.((int) $row->rowid))->data, true) : array();
			if (isset($err[$ref])) {
				$this->save($ref, self::P_ERROR, array_merge($data, array('tried' => md5($c['l'].'|'.$c['p'].'|'.$c['r']))), 'a bolt elutasította: '.$err[$ref]);
				webshopsyncLog($this->db, 'prices', 'error', $ref.': a bolt elutasította ('.$err[$ref].')', $this->runId, $ref);
				$this->stat['error']++;
				continue;
			}
			unset($data['pending'], $data['tried']);
			$data['sent'] = $c;
			$data['sent_at'] = dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S');
			$this->save($ref, self::P_SENT, $data, 'elküldve');
			$this->stat['sent']++;
		}
		$this->stat['updated'] += (int) ($resp['updated'] ?? 0);
		$this->stat['unchanged'] += (int) ($resp['unchanged'] ?? 0);
		foreach ((array) ($resp['warnings'] ?? array()) as $w) {
			webshopsyncLog($this->db, 'prices', 'warning', 'bolt: '.(is_array($w) ? json_encode($w, JSON_UNESCAPED_UNICODE) : (string) $w), $this->runId);
		}
	}

	/**
	 * Approve a waiting change (setup page): the next run sends it.
	 *
	 * @param string $ref Product ref
	 * @return bool
	 */
	public function approve($ref)
	{
		$cur = $this->current();
		$row = $this->links->findLink('price', $ref);
		if (!isset($cur[$ref]) || !$row) {
			return false;
		}
		$data = (array) json_decode((string) $this->db->getRow('SELECT data FROM '.$this->db->prefix().'webshopsync_link WHERE rowid = '.((int) $row->rowid))->data, true);
		$c = $cur[$ref];
		$data['approved'] = md5($c['l'].'|'.$c['p'].'|'.$c['r']);
		$this->save($ref, self::P_PENDING_APPROVED, $data, 'jóváhagyva, a következő futás küldi');
		return true;
	}

	/** Status of an approved change waiting for the next run */
	const P_PENDING_APPROVED = 0;

	/**
	 * Changes waiting for approval.
	 *
	 * @return array<int,array{ref:string,note:string}>
	 */
	public function waitingList()
	{
		global $conf;
		$out = array();
		$res = $this->db->query('SELECT remote_id, note FROM '.$this->db->prefix()."webshopsync_link WHERE objtype = 'price' AND status = ".self::P_WAITING.' AND entity = '.((int) $conf->entity).' AND shop = '.webshopsyncShopId().' ORDER BY remote_id');
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = array('ref' => (string) $o->remote_id, 'note' => (string) $o->note);
		}
		return $out;
	}

	/**
	 * @param array<string,string>|null $last   Last sent
	 * @param array<string,string>      $c      Current
	 * @param float                     $change Max relative change
	 * @return string
	 */
	private function fmtChange($last, array $c, $change)
	{
		$t = array();
		foreach (array('l' => 'lista', 'p' => 'partner', 'r' => 'viszonteladó') as $k => $label) {
			if ($last && (float) $last[$k] != (float) $c[$k]) {
				$t[] = $label.' '.price((float) $last[$k]).' → '.price((float) $c[$k]);
			}
		}
		return implode(', ', $t).' (legnagyobb változás '.round($change * 100).'%)';
	}

	/**
	 * @param string              $ref    Product ref
	 * @param int                 $status Status
	 * @param array<string,mixed> $data   Data
	 * @param string              $note   Note
	 * @return void
	 */
	private function save($ref, $status, array $data, $note)
	{
		$this->links->saveLink('price', $ref, $ref, 'product', 0, $status, $note);
		global $conf;
		$this->db->query('UPDATE '.$this->db->prefix()."webshopsync_link SET data = '".$this->db->escape(json_encode($data, JSON_UNESCAPED_UNICODE))."' WHERE objtype = 'price' AND remote_id = '".$this->db->escape($ref)."' AND entity = ".((int) $conf->entity).' AND shop = '.webshopsyncShopId());
	}

	/**
	 * @param float $v Value
	 * @return string Decimal string, at most 6 decimals
	 */
	private function num($v)
	{
		$s = rtrim(rtrim(number_format((float) $v, 6, '.', ''), '0'), '.');
		return $s === '' ? '0' : $s;
	}
}
