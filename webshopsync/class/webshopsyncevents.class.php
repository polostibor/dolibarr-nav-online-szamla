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
 * \file    htdocs/custom/webshopsync/class/webshopsyncevents.class.php
 * \ingroup webshopsync
 * \brief   Order state events of the webshop -> Dolibarr documents (plan, section 4; accountant's rules 2026-12-01).
 *
 * Events (dolisync "events", kind paid / shipped / delivered / canceled / refunded) are first queued in
 * llx_webshopsync_link (objtype 'event', status 0 = pending, data = the event JSON), so an event of an order that is
 * not imported yet is not lost. Then the queue is worked off in event order:
 *  - paid: waits until the payment day is over (same-day shipping -> one invoice, no deposit: simplification approved
 *    by the accountant), then a 100% deposit invoice: one line per VAT rate on gross basis (= what was paid), issue date
 *    = today, teljesítés (date_pointoftax) = payment day, more than 8 days later -> warning; payment on the bank account
 *    of the payment mode.
 *  - shipped: an earlier, still pending payment gets its deposit invoice first; then delivery note (all product lines,
 *    GLS parcel numbers, stock decrease) and the invoice from the order, linked to the delivery note (teljesítés = its
 *    date), the deposit deducted per VAT rate; a same-day payment is recorded on the invoice instead.
 *  - canceled: order cancelled if nothing was shipped or invoiced, otherwise left for a manual decision.
 *  - refunded / delivered: logged (credit notes are made by hand in Dolibarr).
 */

require_once __DIR__.'/../lib/webshopsync.lib.php';
require_once __DIR__.'/webshopsyncorders.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

/**
 * Event processing
 */
class WebshopSyncEvents
{
	const EV_PENDING = 0;
	const EV_DONE = 1;
	const EV_WAITING = 2;	// paid on the current day: waits for shipping or the next day
	const EV_ERROR = -1;

	/** @var DoliDB */
	public $db;

	/** @var string Run id (log) */
	public $runId = '';

	/** @var array<int,array<string,mixed>> Shop link updates for the batch "link" call */
	public $links = array();

	/** @var array<string,int> Counters */
	public $stat = array('deposit' => 0, 'shipment' => 0, 'invoice' => 0, 'canceled' => 0, 'waiting' => 0, 'error' => 0, 'ignored' => 0);

	/** @var WebshopSyncOrders */
	private $orders;

	/**
	 * @param DoliDB $db    Database handler
	 * @param string $runId Run id
	 */
	public function __construct($db, $runId = '')
	{
		$this->db = $db;
		$this->runId = $runId;
		$this->orders = new WebshopSyncOrders($db);
	}

	/**
	 * Queue events read from the shop (idempotent: an event already queued is not changed).
	 *
	 * @param array<int,array<string,mixed>> $events Events
	 * @return int Queued
	 */
	public function queue(array $events)
	{
		$n = 0;
		foreach ($events as $e) {
			$id = (string) ((int) ($e['id_order_history'] ?? 0));
			if ($id === '0' || $this->orders->findLink('event', $id)) {
				continue;
			}
			$kind = (string) ($e['kind'] ?? 'other');
			$status = in_array($kind, array('paid', 'shipped', 'canceled', 'refunded', 'delivered'), true) ? self::EV_PENDING : self::EV_DONE;
			$this->saveEvent($id, $e, $status, $kind === 'other' ? 'egyéb állapot: '.((string) ($e['state_name'] ?? '')) : '');
			$n++;
		}
		return $n;
	}

	/**
	 * Work off the queue in event order.
	 *
	 * @param User $user  User
	 * @param int  $limit Max events per run
	 * @return int Processed
	 */
	public function process(User $user, $limit = 200)
	{
		global $conf;
		$sql = 'SELECT rowid, remote_id, status, data FROM '.$this->db->prefix().'webshopsync_link WHERE entity = '.((int) $conf->entity).' AND shop = '.webshopsyncShopId();
		$sql .= " AND objtype = 'event' AND status IN (".self::EV_PENDING.', '.self::EV_WAITING.', '.self::EV_ERROR.') ORDER BY CAST(remote_id AS UNSIGNED) LIMIT '.((int) $limit);
		$res = $this->db->query($sql);
		$rows = array();
		while ($res && ($o = $this->db->fetch_object($res))) {
			$rows[] = $o;
		}
		$n = 0;
		foreach ($rows as $row) {
			$e = json_decode((string) $row->data, true);
			if (!is_array($e)) {
				$this->setEventStatus($row->remote_id, self::EV_ERROR, 'hibás eseményadat');
				continue;
			}
			// A paid event already handled by a shipment of the same run is not processed again
			$cur = $this->orders->findLink('event', (string) $row->remote_id);
			if ($cur && (int) $cur->status === self::EV_DONE) {
				continue;
			}
			$this->processOne($e, $user);
			$n++;
		}
		return $n;
	}

	/**
	 * @param array<string,mixed> $e    Event
	 * @param User                $user User
	 * @return void
	 */
	private function processOne(array $e, User $user)
	{
		$evId = (string) ((int) $e['id_order_history']);
		$idOrder = (int) ($e['id_order'] ?? 0);
		$link = $this->orders->findLink('order', (string) $idOrder);
		if (!$link || (int) $link->status === WebshopSyncOrders::LINK_SKIPPED) {
			// Order not taken over (before the cutover, or cancelled before import): nothing to do in Dolibarr
			$this->setEventStatus($evId, self::EV_DONE, 'a rendelés nincs a Dolibarrban');
			$this->stat['ignored']++;
			return;
		}
		if ((int) $link->status !== WebshopSyncOrders::LINK_IMPORTED || (int) $link->fk_object <= 0) {
			$this->setEventStatus($evId, self::EV_PENDING, 'a rendelés átvétele még hibás, várakozik');
			return;
		}
		$fkOrder = (int) $link->fk_object;

		switch ((string) $e['kind']) {
			case 'paid':
				$this->onPaid($e, $fkOrder, $user);
				return;
			case 'shipped':
				$this->onShipped($e, $fkOrder, $user);
				return;
			case 'canceled':
				$this->onCanceled($e, $fkOrder, $user);
				return;
			case 'refunded':
				$this->log('warning', ($e['reference'] ?? '').': visszatérítés a boltban – a jóváírást a Dolibarrban kézzel kell elkészíteni', $idOrder, 'commande', $fkOrder);
				$this->setEventStatus($evId, self::EV_DONE, 'visszatérítés: kézi jóváírás');
				return;
			default:
				$this->setEventStatus($evId, self::EV_DONE, (string) $e['kind']);
		}
	}

	/**
	 * Payment: deposit invoice once the payment day is over (or immediately when same-day simplification is off).
	 *
	 * @param array<string,mixed> $e       Event
	 * @param int                 $fkOrder Order id
	 * @param User                $user    User
	 * @return void
	 */
	private function onPaid(array $e, $fkOrder, User $user)
	{
		$evId = (string) ((int) $e['id_order_history']);
		$map = WebshopSyncOrders::PAYMENT_MAP[(string) ($e['payment_module'] ?? '')] ?? null;
		if (!$map || empty($map['deposit'])) {
			// Payment of a non-prepaid order (should not come as paid): logged only
			$this->setEventStatus($evId, self::EV_DONE, 'fizetés nem előleges fizetési módnál');
			return;
		}
		if ($this->invoiceOfOrder($fkOrder, Facture::TYPE_STANDARD) > 0 || $this->depositOfOrder($fkOrder) > 0) {
			$this->setEventStatus($evId, self::EV_DONE, 'már számlázva');
			return;
		}
		$payDay = (string) ($e['payment_date'] ?? substr((string) $e['date_add'], 0, 10));
		$od = $this->orders->getLinkData('order', (string) ((int) $e['id_order']));
		if (!empty($od['manual']) && $payDay < WebshopSyncOrders::cutoverDate()) {
			// Manually taken over December order paid before the cutover: the payment was invoiced in Naturasoft; the
			// Dolibarr invoice will need the Naturasoft deposit deducted by hand (plan, decision 13)
			$od['prepaid_before_cutover'] = $payDay;
			$this->orders->setLinkData('order', (string) ((int) $e['id_order']), $od);
			$this->log('warning', ((string) ($e['reference'] ?? '')).': fizetés a fordulónap előtt ('.$payDay.'), a Naturasoftban számlázva – a Dolibarr-számla piszkozat marad a kézi előleglevonáshoz', (int) $e['id_order'], 'commande', $fkOrder);
			$this->setEventStatus($evId, self::EV_DONE, 'fordulónap előtti fizetés (Naturasoft)');
			return;
		}
		$simplify = getDolGlobalString('WEBSHOPSYNC_SAME_DAY_SINGLE_INVOICE', '1') !== '0';
		if ($simplify && $this->queuedShipDay((int) $e['id_order']) === $payDay) {
			// Shipped on the payment day (already in the queue): the shipment makes one invoice with this payment
			$this->setEventStatus($evId, self::EV_WAITING, 'azonos napi szállítás: egy számla lesz');
			return;
		}
		if ($simplify && $payDay >= dol_print_date(dol_now(), '%Y-%m-%d')) {
			$this->setEventStatus($evId, self::EV_WAITING, 'a fizetés napja még tart: szállítás esetén egy számla lesz');
			$this->stat['waiting']++;
			return;
		}
		$this->createDeposit($e, $fkOrder, $user);
	}

	/**
	 * @param array<string,mixed> $e       Paid event
	 * @param int                 $fkOrder Order id
	 * @param User                $user    User
	 * @return int Deposit invoice id, <0 on error
	 */
	private function createDeposit(array $e, $fkOrder, User $user)
	{
		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		$evId = (string) ((int) $e['id_order_history']);
		$cmd = new Commande($this->db);
		$cmd->fetch($fkOrder);
		$payTs = $this->dayTs((string) ($e['payment_date'] ?? substr((string) $e['date_add'], 0, 10)));
		global $conf;
		$foreign = $cmd->multicurrency_code && $cmd->multicurrency_code !== $conf->currency;
		$orderGross = $foreign ? (float) $cmd->multicurrency_total_ttc : (float) $cmd->total_ttc;
		$amount = (float) ($e['payment_amount'] ?? 0);
		if ($amount > 0 && abs($amount - $orderGross) >= 0.005) {
			$this->failEvent($e, $fkOrder, 'a befizetés ('.$amount.') nem egyezik a megrendelés bruttójával ('.price2num($orderGross, 'MT').' '.$cmd->multicurrency_code.'): részfizetés, kézi döntés kell');
			return -1;
		}

		$this->db->begin();
		try {
			$dep = new Facture($this->db);
			$dep->socid = $cmd->socid;
			$dep->type = Facture::TYPE_DEPOSIT;
			$dep->date = dol_now();
			$dep->date_pointoftax = $payTs;
			$dep->cond_reglement_id = $cmd->cond_reglement_id;
			$dep->mode_reglement_id = $cmd->mode_reglement_id;
			$dep->ref_client = $cmd->ref_client;
			$dep->module_source = 'webshopsync';
			$dep->multicurrency_code = $cmd->multicurrency_code;
			$dep->fk_multicurrency = $cmd->fk_multicurrency;
			$dep->multicurrency_tx = $cmd->multicurrency_tx;
			$dep->note_private = 'Webshop előleg: '.$cmd->ref_client.' ('.$cmd->ref.')';
			$dep->origin = $dep->origin_type = 'commande';
			$dep->origin_id = $cmd->id;
			$dep->linked_objects = array('commande' => $cmd->id);
			if ($dep->create($user) <= 0) {
				throw new Exception('előlegszámla: '.$dep->error.' '.implode(', ', (array) $dep->errors));
			}
			// One line per VAT rate, gross basis: the deposit equals what was paid
			$byVat = array();
			foreach ($cmd->lines as $l) {
				$key = $l->tva_tx.($l->vat_src_code ? ' ('.$l->vat_src_code.')' : '');
				$byVat[$key] = ($byVat[$key] ?? 0) + (float) ($foreign ? $l->multicurrency_total_ttc : $l->total_ttc);
			}
			foreach ($byVat as $key => $ttc) {
				$ttc = (float) price2num($ttc, 'MT');
				if ($foreign) {
					// Gross in the order currency (= what was paid), HUF = currency / rate
					$r = $dep->addline('(DEPOSIT) (100%) - '.$cmd->ref, 0, 1, $key, 0, 0, 0, 0, '', '', 0, 0, 0, 'TTC', $ttc / (float) $cmd->multicurrency_tx, 0, -1, 0, '', 0, 0, null, 0, '', array(), 100, 0, null, $ttc);
				} else {
					$r = $dep->addline('(DEPOSIT) (100%) - '.$cmd->ref, 0, 1, $key, 0, 0, 0, 0, '', '', 0, 0, 0, 'TTC', $ttc, 0);
				}
				if ($r <= 0) {
					throw new Exception('előlegsor: '.$dep->error);
				}
			}
			$dep->fetch($dep->id);
			if ($dep->validate($user) <= 0) {
				throw new Exception('előleg véglegesítése: '.$dep->error.' '.implode(', ', (array) $dep->errors));
			}
			$dep->fetch($dep->id);
			$this->addPayment($dep, $e, $payTs, $user);
			$this->db->commit();
		} catch (Exception $ex) {
			$this->db->rollback();
			$this->failEvent($e, $fkOrder, $ex->getMessage());
			return -1;
		}
		$late = (int) floor((dol_now() - $payTs) / 86400);
		$this->log($late > 8 ? 'warning' : 'info', $dep->ref.' előlegszámla ← '.$cmd->ref.' ('.$cmd->ref_client.'), teljesítés '.dol_print_date($payTs, '%Y-%m-%d').($late > 8 ? ' – a kiállítás '.$late.' nappal később, a 8 napos határidőn túl' : ''), (int) $e['id_order'], 'facture', (int) $dep->id);
		$this->setEventStatus($evId, self::EV_DONE, $dep->ref);
		$this->stat['deposit']++;
		return (int) $dep->id;
	}

	/**
	 * Shipment: pending earlier payment -> its deposit first; delivery note; invoice (deposit deducted, or same-day payment).
	 *
	 * @param array<string,mixed> $e       Event
	 * @param int                 $fkOrder Order id
	 * @param User                $user    User
	 * @return void
	 */
	private function onShipped(array $e, $fkOrder, User $user)
	{
		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
		require_once DOL_DOCUMENT_ROOT.'/expedition/class/expedition.class.php';
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
		$evId = (string) ((int) $e['id_order_history']);
		$shipTs = $this->dayTs(substr((string) $e['date_add'], 0, 10));
		$shipDay = dol_print_date($shipTs, '%Y-%m-%d');

		if ($this->invoiceOfOrder($fkOrder, Facture::TYPE_STANDARD) > 0) {
			$this->setEventStatus($evId, self::EV_DONE, 'már számlázva');
			return;
		}
		// Payment of the order still waiting: same day -> paid on the invoice; earlier day -> deposit first
		$payEv = $this->pendingPayment((int) $e['id_order']);
		$sameDayPay = null;
		if ($payEv) {
			$payDay = (string) ($payEv['payment_date'] ?? substr((string) $payEv['date_add'], 0, 10));
			if ($payDay === $shipDay && getDolGlobalString('WEBSHOPSYNC_SAME_DAY_SINGLE_INVOICE', '1') !== '0') {
				$sameDayPay = $payEv;
			} elseif ($this->createDeposit($payEv, $fkOrder, $user) < 0) {
				$this->setEventStatus($evId, self::EV_PENDING, 'az előlegszámla hibája miatt várakozik');
				return;
			}
		}

		$cmd = new Commande($this->db);
		$cmd->fetch($fkOrder);
		$this->db->begin();
		try {
			$expId = $this->createShipment($cmd, $e, $shipTs, $user);
			$inv = new Facture($this->db);
			// createFromOrder() copies the currency amounts of the lines but not the currency of the invoice itself
			$inv->fk_multicurrency = $cmd->fk_multicurrency;
			$inv->multicurrency_code = $cmd->multicurrency_code;
			$inv->multicurrency_tx = $cmd->multicurrency_tx;
			if ($inv->createFromOrder($cmd, $user) <= 0) {
				throw new Exception('számla: '.$inv->error.' '.implode(', ', (array) $inv->errors));
			}
			$inv->add_object_linked('shipping', $expId);
			$depId = $this->depositOfOrder($fkOrder);
			if ($depId > 0) {
				foreach ($this->depositToDiscounts($depId, $user) as $discId) {
					if ($inv->insert_discount($discId) <= 0) {
						throw new Exception('előleg levonása: '.$inv->error);
					}
				}
			}
			$inv->fetch($inv->id);
			$od = $this->orders->getLinkData('order', (string) ((int) $e['id_order']));
			if (!empty($od['prepaid_before_cutover'])) {
				// Paid before the cutover (Naturasoft deposit): the invoice stays a draft for the manual deduction line
				$this->db->commit();
				$exp = new Expedition($this->db);
				$exp->fetch($expId);
				$this->log('warning', $exp->ref.' + számlapiszkozat '.$inv->ref.' ← '.$cmd->ref.' ('.$cmd->ref_client.'): a fordulónap előtti fizetés ('.$od['prepaid_before_cutover'].') Naturasoft-előlegét kézzel kell levonni a számlán (a Naturasoft-előlegszámla számával), utána véglegesíteni', (int) $e['id_order'], 'facture', (int) $inv->id);
				$this->setEventStatus($evId, self::EV_DONE, $exp->ref.' / piszkozat '.$inv->ref.' (kézi előleglevonás)');
				$this->links[] = array('id_order' => (int) $e['id_order'], 'dolibarr_order' => $cmd->ref, 'dolibarr_status' => 'updated', 'message' => $exp->ref.'; a számla kézi előleglevonásra vár');
				$this->stat['shipment']++;
				return;
			}
			if ($inv->validate($user) <= 0) {
				throw new Exception('számla véglegesítése: '.$inv->error.' '.implode(', ', (array) $inv->errors));
			}
			$inv->fetch($inv->id);
			if ($sameDayPay) {
				$this->addPayment($inv, $sameDayPay, $shipTs, $user);
				$this->setEventStatus((string) ((int) $sameDayPay['id_order_history']), self::EV_DONE, $inv->ref.' (azonos napi fizetés)');
			} elseif ($depId > 0 && abs((float) $inv->total_ttc) < 0.005) {
				$inv->setPaid($user);
			}
			$this->db->commit();
		} catch (Exception $ex) {
			$this->db->rollback();
			$this->failEvent($e, $fkOrder, $ex->getMessage());
			return;
		}
		$exp = new Expedition($this->db);
		$exp->fetch($expId);
		$this->log('info', $exp->ref.' + '.$inv->ref.' ← '.$cmd->ref.' ('.$cmd->ref_client.')'.($depId > 0 ? ', előleg levonva' : '').($sameDayPay ? ', azonos napi fizetés a számlán' : ''), (int) $e['id_order'], 'facture', (int) $inv->id);
		$this->setEventStatus($evId, self::EV_DONE, $exp->ref.' / '.$inv->ref);
		$this->links[] = array('id_order' => (int) $e['id_order'], 'dolibarr_order' => $cmd->ref, 'dolibarr_status' => 'closed', 'message' => $exp->ref.', '.$inv->ref);
		$this->stat['shipment']++;
		$this->stat['invoice']++;
	}

	/**
	 * Delivery note of all product lines of the order, validated (stock decrease), with the GLS parcel numbers.
	 *
	 * @param Commande            $cmd    Order
	 * @param array<string,mixed> $e      Shipped event
	 * @param int                 $shipTs Shipping day
	 * @param User                $user   User
	 * @return int Shipment id
	 */
	private function createShipment(Commande $cmd, array $e, $shipTs, User $user)
	{
		$wh = getDolGlobalInt('WEBSHOPSYNC_WAREHOUSE', 3);
		$exp = new Expedition($this->db);
		$exp->origin = $exp->origin_type = 'commande';
		$exp->origin_id = $cmd->id;
		$exp->socid = $cmd->socid;
		$exp->ref_customer = $cmd->ref_client;
		$exp->date_shipping = $exp->date_expedition = $shipTs;
		$exp->date_delivery = $shipTs;
		$exp->shipping_method_id = $cmd->shipping_method_id;
		$exp->tracking_number = implode(', ', array_map('strval', (array) ($e['gls_parcels'] ?? array())));
		$exp->entrepot_id = $wh;
		$exp->module_source = 'webshopsync';
		foreach ($cmd->lines as $l) {
			if ((int) $l->product_type === 0 && (int) $l->fk_product > 0 && (float) $l->qty > 0) {
				$exp->addline($wh, $l->id, $l->qty);
			}
		}
		if (empty($exp->lines)) {
			throw new Exception('a megrendelésben nincs szállítható termék');
		}
		if ($exp->create($user) <= 0) {
			throw new Exception('szállítólevél: '.$exp->error.' '.implode(', ', (array) $exp->errors));
		}
		if ($exp->valid($user) <= 0) {
			throw new Exception('szállítólevél véglegesítése: '.$exp->error.' '.implode(', ', (array) $exp->errors));
		}
		return (int) $exp->id;
	}

	/**
	 * Deposit invoice -> one absolute discount per VAT rate (as "Convert into discount" on the invoice card), for the
	 * final invoice. Already converted -> its existing discounts.
	 *
	 * @param int  $depId Deposit invoice id
	 * @param User $user  User
	 * @return int[] Discount ids
	 */
	private function depositToDiscounts($depId, User $user)
	{
		$P = $this->db->prefix();
		$ids = array();
		$res = $this->db->query('SELECT rowid FROM '.$P.'societe_remise_except WHERE fk_facture_source = '.((int) $depId).' AND fk_facture IS NULL AND fk_facture_line IS NULL');
		while ($res && ($o = $this->db->fetch_object($res))) {
			$ids[] = (int) $o->rowid;
		}
		if ($ids) {
			return $ids;
		}
		$dep = new Facture($this->db);
		$dep->fetch($depId);
		$sum = array();
		foreach ($dep->lines as $l) {
			if ($l->product_type < 9 && $l->total_ht != 0) {
				$k = $l->tva_tx.'|'.$l->vat_src_code;
				if (!isset($sum[$k])) {
					$sum[$k] = array('ht' => 0, 'tva' => 0, 'ttc' => 0, 'mht' => 0, 'mtva' => 0, 'mttc' => 0, 'tx' => $l->tva_tx, 'code' => $l->vat_src_code);
				}
				$sum[$k]['ht'] += $l->total_ht;
				$sum[$k]['tva'] += $l->total_tva;
				$sum[$k]['ttc'] += $l->total_ttc;
				$sum[$k]['mht'] += $l->multicurrency_total_ht;
				$sum[$k]['mtva'] += $l->multicurrency_total_tva;
				$sum[$k]['mttc'] += $l->multicurrency_total_ttc;
			}
		}
		foreach ($sum as $s) {
			$d = new DiscountAbsolute($this->db);
			$d->description = '(DEPOSIT)';
			$d->fk_soc = $d->socid = $dep->socid;
			$d->fk_facture_source = $dep->id;
			$d->amount_ht = price2num($s['ht'], 'MT');
			$d->amount_tva = price2num($s['tva'], 'MT');
			$d->amount_ttc = price2num($s['ttc'], 'MT');
			$d->multicurrency_amount_ht = price2num($s['mht'], 'MT');
			$d->multicurrency_amount_tva = price2num($s['mtva'], 'MT');
			$d->multicurrency_amount_ttc = price2num($s['mttc'], 'MT');
			$d->tva_tx = $s['tx'];
			$d->vat_src_code = $s['code'];
			if ($d->create($user) <= 0) {
				throw new Exception('előleg-kedvezmény: '.$d->error);
			}
			$ids[] = (int) $d->id;
		}
		return $ids;
	}

	/**
	 * Payment of an invoice on the bank account of the payment mode.
	 *
	 * @param Facture             $inv   Invoice
	 * @param array<string,mixed> $e     Paid event
	 * @param int                 $payTs Payment day
	 * @param User                $user  User
	 * @return void
	 */
	private function addPayment(Facture $inv, array $e, $payTs, User $user)
	{
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
		$pm = (string) ($e['payment_module'] ?? '');
		$map = WebshopSyncOrders::PAYMENT_MAP[$pm] ?? null;
		global $conf;
		$cur = $inv->multicurrency_code ?: $conf->currency;
		$foreign = $cur !== $conf->currency;
		// Bank account by payment mode and currency: Barion -> WEBSHOPSYNC_BANK_BARION_<CUR> (HUF: also WEBSHOPSYNC_BANK_BARION),
		// transfer -> WEBSHOPSYNC_BANK_<CUR> (default OTP-HUF 1, OTP-EUR 2)
		if ($pm === 'kplevbarionpayment') {
			$account = getDolGlobalInt('WEBSHOPSYNC_BANK_BARION_'.$cur, $cur === 'HUF' ? getDolGlobalInt('WEBSHOPSYNC_BANK_BARION') : 0);
		} else {
			$account = getDolGlobalInt('WEBSHOPSYNC_BANK_'.$cur, array('HUF' => 1, 'EUR' => 2)[$cur] ?? 0);
		}
		if ($account <= 0) {
			throw new Exception('nincs beállítva '.$cur.' pénzforgalmi számla ehhez a fizetési módhoz ('.$pm.')');
		}
		$acc = $this->db->getRow('SELECT currency_code FROM '.$this->db->prefix().'bank_account WHERE rowid = '.((int) $account));
		if (!$acc || (string) $acc->currency_code !== $cur) {
			throw new Exception('a(z) #'.$account.' pénzforgalmi számla pénzneme nem '.$cur);
		}
		$res = $this->db->query('SELECT id FROM '.$this->db->prefix()."c_paiement WHERE code = '".$this->db->escape($map ? $map['mode'] : 'VIR')."' AND active = 1");
		$o = $res ? $this->db->fetch_object($res) : null;
		$p = new Paiement($this->db);
		$p->datepaye = $payTs;
		if ($foreign) {
			$p->multicurrency_amounts = array($inv->id => price2num($inv->getRemainToPay(1), 'MT'));	// in the invoice currency; HUF from the invoice rate
			$p->multicurrency_code = array($inv->id => $cur);
			$p->multicurrency_tx = array($inv->id => (float) $inv->multicurrency_tx);
		} else {
			$p->amounts = array($inv->id => price2num($inv->getRemainToPay(0), 'MT'));
		}
		$p->paiementid = $o ? (int) $o->id : 0;
		$p->num_payment = dol_trunc((string) ($e['transaction_id'] ?? ''), 50, 'right', 'UTF-8', 1);
		$p->note_private = 'Webshop: '.((string) ($e['reference'] ?? '')).' ('.((string) ($e['payment_date_source'] ?? '')).')';
		if ($p->create($user, 1) <= 0) {
			throw new Exception('befizetés: '.$p->error);
		}
		if ($p->addPaymentToBank($user, 'payment', '(CustomerInvoicePayment)', $account, '', '') <= 0) {
			throw new Exception('banki tétel: '.$p->error);
		}
	}

	/**
	 * Cancel: order cancelled when nothing was shipped or invoiced; otherwise a manual decision.
	 *
	 * @param array<string,mixed> $e       Event
	 * @param int                 $fkOrder Order id
	 * @param User                $user    User
	 * @return void
	 */
	private function onCanceled(array $e, $fkOrder, User $user)
	{
		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
		$evId = (string) ((int) $e['id_order_history']);
		$cmd = new Commande($this->db);
		$cmd->fetch($fkOrder);
		if ($this->depositOfOrder($fkOrder) > 0 || $this->invoiceOfOrder($fkOrder, Facture::TYPE_STANDARD) > 0 || $this->shipmentOfOrder($fkOrder) > 0) {
			$this->failEvent($e, $fkOrder, 'a boltban törölték, de már van előlegszámla, számla vagy szállítólevél: kézi jóváírás vagy döntés kell');
			return;
		}
		if ((int) $cmd->statut !== Commande::STATUS_CANCELED && $cmd->cancel($user) <= 0) {
			$this->failEvent($e, $fkOrder, 'lemondás: '.$cmd->error);
			return;
		}
		// A payment still waiting for this order is void
		$pay = $this->pendingPayment((int) $e['id_order']);
		if ($pay) {
			$this->setEventStatus((string) ((int) $pay['id_order_history']), self::EV_DONE, 'a rendelést törölték');
		}
		$this->log('info', $cmd->ref.' lemondva (a boltban törölték: '.$cmd->ref_client.')', (int) $e['id_order'], 'commande', $fkOrder);
		$this->setEventStatus($evId, self::EV_DONE, 'lemondva');
		$this->links[] = array('id_order' => (int) $e['id_order'], 'dolibarr_order' => $cmd->ref, 'dolibarr_status' => 'canceled', 'message' => '');
		$this->stat['canceled']++;
	}

	/*
	 * Helpers
	 */

	/**
	 * @param array<string,mixed> $e       Event
	 * @param int                 $fkOrder Order id
	 * @param string              $msg     Error
	 * @return void
	 */
	private function failEvent(array $e, $fkOrder, $msg)
	{
		$this->setEventStatus((string) ((int) $e['id_order_history']), self::EV_ERROR, dol_trunc($msg, 250, 'right', 'UTF-8', 1));
		$this->log('error', ((string) ($e['reference'] ?? '')).' ('.((string) $e['kind']).'): '.$msg, (int) $e['id_order'], 'commande', $fkOrder);
		$this->links[] = array('id_order' => (int) $e['id_order'], 'dolibarr_order' => '', 'dolibarr_status' => 'error', 'message' => dol_trunc($msg, 250, 'right', 'UTF-8', 1));
		$this->stat['error']++;
	}

	/**
	 * Waiting / pending paid event of an order.
	 *
	 * @param int $idOrder Shop order id
	 * @return array<string,mixed>|null
	 */
	private function pendingPayment($idOrder)
	{
		global $conf;
		$sql = 'SELECT data FROM '.$this->db->prefix().'webshopsync_link WHERE entity = '.((int) $conf->entity).' AND shop = '.webshopsyncShopId();
		$sql .= " AND objtype = 'event' AND status IN (".self::EV_PENDING.', '.self::EV_WAITING.', '.self::EV_ERROR.') ORDER BY CAST(remote_id AS UNSIGNED)';
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$e = json_decode((string) $o->data, true);
			if (is_array($e) && (int) ($e['id_order'] ?? 0) === (int) $idOrder && ($e['kind'] ?? '') === 'paid') {
				return $e;
			}
		}
		return null;
	}

	/**
	 * Day of a shipped event of the order still in the queue, or ''.
	 *
	 * @param int $idOrder Shop order id
	 * @return string Y-m-d
	 */
	private function queuedShipDay($idOrder)
	{
		global $conf;
		$sql = 'SELECT data FROM '.$this->db->prefix().'webshopsync_link WHERE entity = '.((int) $conf->entity).' AND shop = '.webshopsyncShopId();
		$sql .= " AND objtype = 'event' AND status IN (".self::EV_PENDING.', '.self::EV_ERROR.')';
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$e = json_decode((string) $o->data, true);
			if (is_array($e) && (int) ($e['id_order'] ?? 0) === (int) $idOrder && ($e['kind'] ?? '') === 'shipped') {
				return substr((string) $e['date_add'], 0, 10);
			}
		}
		return '';
	}

	/**
	 * @param int $fkOrder Order id
	 * @return int Validated deposit invoice linked to the order
	 */
	private function depositOfOrder($fkOrder)
	{
		return $this->linkedInvoice($fkOrder, 3);
	}

	/**
	 * @param int $fkOrder Order id
	 * @param int $type    Invoice type
	 * @return int Invoice id
	 */
	private function invoiceOfOrder($fkOrder, $type)
	{
		return $this->linkedInvoice($fkOrder, $type);
	}

	/**
	 * @param int $fkOrder Order id
	 * @param int $type    Invoice type
	 * @return int
	 */
	private function linkedInvoice($fkOrder, $type)
	{
		$P = $this->db->prefix();
		$sql = 'SELECT f.rowid FROM '.$P.'element_element ee JOIN '.$P."facture f ON f.rowid = ee.fk_target AND ee.targettype = 'facture'";
		$sql .= " WHERE ee.sourcetype = 'commande' AND ee.fk_source = ".((int) $fkOrder).' AND f.type = '.((int) $type).' AND f.fk_statut > 0 LIMIT 1';
		$res = $this->db->query($sql);
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ? (int) $o->rowid : 0;
	}

	/**
	 * @param int $fkOrder Order id
	 * @return int
	 */
	private function shipmentOfOrder($fkOrder)
	{
		$P = $this->db->prefix();
		$res = $this->db->query('SELECT e.rowid FROM '.$P.'element_element ee JOIN '.$P."expedition e ON e.rowid = ee.fk_target AND ee.targettype = 'shipping' WHERE ee.sourcetype = 'commande' AND ee.fk_source = ".((int) $fkOrder).' LIMIT 1');
		$o = $res ? $this->db->fetch_object($res) : null;
		return $o ? (int) $o->rowid : 0;
	}

	/**
	 * @param string $day Y-m-d
	 * @return int Timestamp (noon, server time zone)
	 */
	private function dayTs($day)
	{
		$p = explode('-', $day);
		return dol_mktime(12, 0, 0, (int) ($p[1] ?? 1), (int) ($p[2] ?? 1), (int) ($p[0] ?? 2027), 'tzserver');
	}

	/**
	 * @param string              $id     Event id
	 * @param array<string,mixed> $e      Event
	 * @param int                 $status Status
	 * @param string              $note   Note
	 * @return void
	 */
	private function saveEvent($id, array $e, $status, $note)
	{
		global $conf;
		$sql = 'INSERT INTO '.$this->db->prefix().'webshopsync_link (entity, shop, objtype, remote_id, remote_ref, element, fk_object, status, note, data, datec) VALUES (';
		$sql .= ((int) $conf->entity).', '.webshopsyncShopId().", 'event', '".$this->db->escape($id)."', '".$this->db->escape(dol_trunc(((string) ($e['reference'] ?? '')).' '.((string) ($e['kind'] ?? '')), 120, 'right', 'UTF-8', 1))."', NULL, NULL, ".((int) $status).', ';
		$sql .= "'".$this->db->escape($note)."', '".$this->db->escape(json_encode($e, JSON_UNESCAPED_UNICODE))."', '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			dol_syslog('webshopsync saveEvent: '.$this->db->lasterror(), LOG_ERR);
		}
	}

	/**
	 * @param string $id     Event id
	 * @param int    $status Status
	 * @param string $note   Note
	 * @return void
	 */
	private function setEventStatus($id, $status, $note)
	{
		global $conf;
		$sql = 'UPDATE '.$this->db->prefix().'webshopsync_link SET status = '.((int) $status).", note = '".$this->db->escape(dol_trunc($note, 250, 'right', 'UTF-8', 1))."'";
		$sql .= ' WHERE entity = '.((int) $conf->entity).' AND shop = '.webshopsyncShopId()." AND objtype = 'event' AND remote_id = '".$this->db->escape($id)."'";
		$this->db->query($sql);
	}

	/**
	 * @param string $level    Level
	 * @param string $msg      Message
	 * @param int    $idOrder  Shop order id
	 * @param string $element  Element
	 * @param int    $fkObject Object id
	 * @return void
	 */
	private function log($level, $msg, $idOrder, $element, $fkObject)
	{
		webshopsyncLog($this->db, 'events', $level, $msg, $this->runId, (string) $idOrder, $element, $fkObject);
	}
}
