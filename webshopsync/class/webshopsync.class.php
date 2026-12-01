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
 * \file    htdocs/custom/webshopsync/class/webshopsync.class.php
 * \ingroup webshopsync
 * \brief   One run of the webshop connector (scheduled job WebshopSyncRun, every 5 minutes).
 *
 * A run: lock (one run at a time) -> at least WEBSHOPSYNC_MIN_INTERVAL seconds since the previous run -> health ->
 * the switched-on jobs in a fixed order (WEBSHOPSYNC_JOBS: customers, orders, events, documents, stock, prices), so a
 * fresh order is already a reservation when the stock is sent. Requests are serial (the shop allows few MySQL
 * connections). Dry run (default) reads and reports only.
 */

require_once __DIR__.'/../lib/webshopsync.lib.php';
require_once __DIR__.'/webshopsyncclient.class.php';

/**
 * Webshop connector run
 */
class WebshopSync
{
	/** @var DoliDB */
	public $db;

	/** @var string Error message (scheduled job) */
	public $error = '';

	/** @var string[] Errors */
	public $errors = array();

	/** @var string Output (scheduled job) */
	public $output = '';

	/** @var string Id of the current run (log rows) */
	public $runId = '';

	/** @var WebshopSyncClient */
	private $client;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Entry point of the scheduled job.
	 *
	 * @return int 0 = OK, <0 = error (Dolibarr cron convention)
	 */
	public function doScheduledJob()
	{
		$res = $this->run(false);
		return $res < 0 ? -1 : 0;
	}

	/**
	 * One run.
	 *
	 * @param bool $manual Started from the setup page ("Futtatás most")
	 * @return int 1 = ran, 0 = skipped (interval, lock, nothing to do), -1 = error
	 */
	public function run($manual = false)
	{
		global $conf, $langs;

		$langs->load('webshopsync@webshopsync');
		$this->runId = dol_print_date(dol_now(), '%Y%m%d%H%M%S').'-'.substr(bin2hex(random_bytes(3)), 0, 6);

		if (!isModEnabled('webshopsync')) {
			$this->output = 'module disabled';
			return 0;
		}

		// Nothing more often than every 5 minutes, also for a manual run
		$last = (int) webshopsyncGetState($this->db, 'run_started', '0');
		$wait = WEBSHOPSYNC_MIN_INTERVAL - (dol_now() - $last);
		if ($last > 0 && $wait > 0) {
			$this->output = $langs->transnoentities('WebshopSyncTooSoon', (int) ceil($wait / 60));
			$this->error = $this->output;
			return 0;
		}

		// One run at a time (lock held by this DB connection, released at the end)
		$lockName = 'webshopsync_run_'.((int) $conf->entity).'_'.webshopsyncShopId();
		$res = $this->db->query("SELECT GET_LOCK('".$this->db->escape($lockName)."', 0) AS l");
		$o = $res ? $this->db->fetch_object($res) : null;
		if (!$o || (int) $o->l !== 1) {
			$this->output = $langs->transnoentities('WebshopSyncLocked');
			return 0;
		}

		try {
			webshopsyncSetState($this->db, 'run_started', (string) dol_now());
			$ret = $this->runLocked($manual);
		} finally {
			$this->db->query("SELECT RELEASE_LOCK('".$this->db->escape($lockName)."')");
		}

		return $ret;
	}

	/**
	 * The run itself, inside the lock.
	 *
	 * @param bool $manual Manual run
	 * @return int
	 */
	private function runLocked($manual)
	{
		global $langs;

		$this->client = new WebshopSyncClient();
		$dry = webshopsyncIsDryRun();
		$summary = array();

		$health = $this->client->health();
		if ($health === false) {
			$msg = $langs->transnoentities('WebshopSyncHealthFailed').': '.implode('; ', array_map(array($langs, 'transnoentities'), $this->client->errors));
			webshopsyncLog($this->db, 'health', 'error', $msg, $this->runId);
			$this->error = $msg;
			$this->output = $msg;
			$this->alertIfStale();
			return -1;
		}

		$failed = 0;
		foreach (WEBSHOPSYNC_JOBS as $job) {
			if (!webshopsyncJobEnabled($job)) {
				continue;
			}
			$method = 'job'.ucfirst($job);
			$r = $this->$method($dry);
			$summary[] = $job.': '.($r < 0 ? 'error' : $r);
			if ($r < 0) {
				$failed++;
			}
		}

		$text = ($dry ? '[dry run] ' : '').($manual ? '[manual] ' : '').'health ok'.($summary ? '; '.implode('; ', $summary) : '; '.$langs->transnoentities('WebshopSyncNoJobEnabled'));
		webshopsyncLog($this->db, 'run', $failed ? 'warning' : 'info', $text.' ('.$this->client->requestCount.' requests)', $this->runId);
		if (!$failed) {
			webshopsyncSetState($this->db, 'run_ok', (string) dol_now());
		}
		$this->output = $text;

		return $failed ? -1 : 1;
	}

	/**
	 * Alert e-mail when there was no successful run for WEBSHOPSYNC_ALERT_STALE_MINUTES (to be built with the jobs).
	 *
	 * @return void
	 */
	private function alertIfStale()
	{
		// Placeholder: the alert (NavOnline alert address) comes with the first live job.
	}

	/*
	 * Jobs. Each returns the number of processed items, or -1. They are switched off until the matching dolisync
	 * endpoint exists (alubox session, steps 1-5).
	 */

	/**
	 * Customer group changes -> price group tag of the partner (shop is the master of the group membership).
	 *
	 * @param bool $dry Dry run
	 * @return int
	 */
	private function jobCustomers($dry)
	{
		global $langs;

		require_once __DIR__.'/webshopsynccustomers.class.php';
		$cu = new WebshopSyncCustomers($this->db, $this->runId);
		$since = webshopsyncGetState($this->db, 'customers_changed_since', '2000-01-01T00:00:00+01:00');
		$after = (int) webshopsyncGetState($this->db, 'customers_after_id', '0');
		for ($i = 0; $i < 2; $i++) {
			$r = $this->client->request('GET', 'customers', array('changed_since' => $since, 'after_id' => (string) $after, 'limit' => '200'));
			if ($r === false) {
				webshopsyncLog($this->db, 'customers', 'error', 'customers: '.implode('; ', array_map(array($langs, 'transnoentities'), $this->client->errors)), $this->runId);
				return -1;
			}
			$cu->apply((array) $r['customers'], $dry);
			$since = (string) ($r['next_changed_since'] ?? $since);
			$after = (int) ($r['next_after_id'] ?? $after);
			if (!$dry) {
				webshopsyncSetState($this->db, 'customers_changed_since', $since);
				webshopsyncSetState($this->db, 'customers_after_id', (string) $after);
			}
			if (empty($r['has_more'])) {
				break;
			}
		}
		$s = $cu->stat;
		webshopsyncLog($this->db, 'customers', 'info', ($dry ? '[próba] ' : '').$s['read'].' vevő olvasva: '.$s['changed'].' árcsoport-változás, '.$s['same'].' változatlan, '.$s['unlinked'].' még nincs Dolibarr-partnerhez kötve, '.$s['skipped'].' kihagyva', $this->runId);
		return $s['changed'];
	}

	/**
	 * New orders -> partner, contacts, validated customer order.
	 *
	 * @param bool $dry Dry run
	 * @return int
	 */
	private function jobOrders($dry)
	{
		global $langs;

		require_once __DIR__.'/webshopsyncorders.class.php';
		if (!$dry) {
			return $this->jobOrdersLive();
		}
		$orders = new WebshopSyncOrders($this->db);
		$after = (int) webshopsyncGetState($this->db, 'orders_after_id', '0');
		$pages = max(1, min(5, getDolGlobalInt('WEBSHOPSYNC_ORDERS_PAGES', 3)));
		$count = 0;
		$stat = array('create' => 0, 'error' => 0, 'already' => 0, 'before_cutover' => 0);
		for ($i = 0; $i < $pages; $i++) {
			$r = $this->client->request('GET', 'orders', array('after_id' => (string) $after, 'limit' => '50'));
			if ($r === false) {
				webshopsyncLog($this->db, 'orders', 'error', 'orders: '.implode('; ', array_map(array($langs, 'transnoentities'), $this->client->errors)), $this->runId);
				return -1;
			}
			foreach ((array) $r['orders'] as $o) {
				$plan = $orders->plan($o, true);	// dry run: evaluate orders before the cutover too (marked as a warning)
				$stat[$plan['status']] = ($stat[$plan['status']] ?? 0) + 1;
				$level = $plan['status'] === 'error' ? 'error' : ($plan['warnings'] ? 'warning' : 'info');
				webshopsyncLog($this->db, 'orders', $level, '[próba] '.$orders->summary($o, $plan), $this->runId, (string) $o['id_order']);
				$count++;
			}
			$after = (int) ($r['next_after_id'] ?? $after);
			if (empty($r['has_more'])) {
				break;
			}
		}
		webshopsyncLog($this->db, 'orders', $stat['error'] ? 'warning' : 'info', '[próba] '.$count.' rendelés: '.$stat['create'].' átvehető, '.$stat['error'].' hibás, '.$stat['already'].' már átvett (a kurzor nem lépett: '.webshopsyncGetState($this->db, 'orders_after_id', '0').')', $this->runId);

		return $count;
	}

	/**
	 * Live order import: first the orders that failed before (ids=), then the new ones from the cursor. Each order in its
	 * own transaction; the cursor moves on after every page (a failed order stays on the retry list, it does not block
	 * the newer ones). At the end one batch "link" call tells the shop the Dolibarr refs / errors.
	 *
	 * @return int Processed orders, -1 on a request error
	 */
	private function jobOrdersLive()
	{
		global $langs, $user;

		$orders = new WebshopSyncOrders($this->db);
		$links = array();
		$stat = array('created' => 0, 'error' => 0, 'skipped' => 0, 'already' => 0);
		$handle = function (array $o, $retry) use ($orders, $user, &$links, &$stat) {
			$id = (int) $o['id_order'];
			if ((int) ($o['current_state']['id'] ?? 0) === 6) {
				// Cancelled in the shop before it reached Dolibarr: nothing to reserve or invoice
				$orders->saveLink('order', (string) $id, (string) $o['reference'], 'commande', 0, WebshopSyncOrders::LINK_SKIPPED, 'a boltban már törölt rendelés');
				$stat['skipped']++;
				return;
			}
			$plan = $orders->plan($o, $retry);
			if ($plan['status'] === 'already') {
				$stat['already']++;
				return;
			}
			if ($plan['status'] === 'before_cutover') {
				$stat['skipped']++;
				webshopsyncLog($this->db, 'orders', 'info', $orders->summary($o, $plan), $this->runId, (string) $id);
				return;
			}
			if ($plan['status'] === 'error') {
				$orders->saveLink('order', (string) $id, (string) $o['reference'], 'commande', 0, WebshopSyncOrders::LINK_ERROR, dol_trunc(implode('; ', $plan['errors']), 250));
				webshopsyncLog($this->db, 'orders', 'error', $orders->summary($o, $plan), $this->runId, (string) $id);
				$links[] = array('id_order' => $id, 'dolibarr_order' => '', 'dolibarr_status' => 'error', 'message' => dol_trunc(implode('; ', $plan['errors']), 250, 'right', 'UTF-8', 1));
				$stat['error']++;
				return;
			}
			$fk = $orders->create($o, $plan, $user);
			if ($fk > 0) {
				$ref = (string) $this->db->getRow('SELECT ref FROM '.$this->db->prefix().'commande WHERE rowid = '.((int) $fk))->ref;
				webshopsyncLog($this->db, 'orders', $plan['warnings'] ? 'warning' : 'info', $ref.' ← '.$orders->summary($o, $plan), $this->runId, (string) $id, 'commande', $fk);
				$links[] = array('id_order' => $id, 'dolibarr_order' => $ref, 'dolibarr_status' => 'imported', 'message' => '');
				$stat['created']++;
			} else {
				webshopsyncLog($this->db, 'orders', 'error', $o['reference'].': '.$orders->error, $this->runId, (string) $id);
				$links[] = array('id_order' => $id, 'dolibarr_order' => '', 'dolibarr_status' => 'error', 'message' => dol_trunc($orders->error, 250, 'right', 'UTF-8', 1));
				$stat['error']++;
			}
		};

		// 1. Retry the failed ones (one request)
		$failed = $orders->failedOrderIds(50);
		if ($failed) {
			$r = $this->client->request('GET', 'orders', array('ids' => implode(',', $failed)));
			if ($r === false) {
				webshopsyncLog($this->db, 'orders', 'error', 'orders (újrapróba): '.implode('; ', $this->client->errors), $this->runId);
				return -1;
			}
			foreach ((array) $r['orders'] as $o) {
				$handle($o, true);
			}
		}

		// 2. New orders from the cursor
		$after = (int) webshopsyncGetState($this->db, 'orders_after_id', '0');
		$pages = max(1, min(5, getDolGlobalInt('WEBSHOPSYNC_ORDERS_PAGES', 3)));
		for ($i = 0; $i < $pages; $i++) {
			$r = $this->client->request('GET', 'orders', array('after_id' => (string) $after, 'limit' => '50'));
			if ($r === false) {
				webshopsyncLog($this->db, 'orders', 'error', 'orders: '.implode('; ', $this->client->errors), $this->runId);
				break;
			}
			foreach ((array) $r['orders'] as $o) {
				$handle($o, false);
			}
			$after = (int) ($r['next_after_id'] ?? $after);
			webshopsyncSetState($this->db, 'orders_after_id', (string) $after);
			if (empty($r['has_more'])) {
				// The cursor is at the end of the list: orders_imported_up_to is above every order seen (2026 ones too)
				webshopsyncSetState($this->db, 'orders_caught_up', (string) dol_now());
				break;
			}
			webshopsyncSetState($this->db, 'orders_caught_up', '0');
		}

		// 3. Tell the shop (one batch call, ≤ 50 items per call)
		if ($links && getDolGlobalString('WEBSHOPSYNC_LINK_PUSH', '1') !== '0') {
			foreach (array_chunk($links, 50) as $chunk) {
				$r = $this->client->request('POST', 'link', array(), array('links' => $chunk));
				if ($r === false) {
					webshopsyncLog($this->db, 'orders', 'warning', 'link: '.implode('; ', $this->client->errors), $this->runId);
				} elseif (!empty($r['errors'])) {
					webshopsyncLog($this->db, 'orders', 'warning', 'link: '.json_encode($r['errors']), $this->runId);
				}
			}
		}
		webshopsyncLog($this->db, 'orders', $stat['error'] ? 'warning' : 'info', $stat['created'].' megrendelés létrehozva, '.$stat['error'].' hibás, '.$stat['skipped'].' kihagyva, '.$stat['already'].' már átvett (kurzor: '.$after.')', $this->runId);

		return $stat['created'] + $stat['error'];
	}

	/**
	 * Order state events -> deposit invoice / delivery note + invoice / cancellation.
	 *
	 * @param bool $dry Dry run
	 * @return int
	 */
	private function jobEvents($dry)
	{
		global $langs, $user;

		require_once __DIR__.'/webshopsyncevents.class.php';
		$ev = new WebshopSyncEvents($this->db, $this->runId);
		$after = (int) webshopsyncGetState($this->db, 'events_after_id', '0');
		$pages = max(1, min(5, getDolGlobalInt('WEBSHOPSYNC_EVENTS_PAGES', 2)));
		$read = 0;
		for ($i = 0; $i < $pages; $i++) {
			$r = $this->client->request('GET', 'events', array('after_id' => (string) $after, 'limit' => '200'));
			if ($r === false) {
				webshopsyncLog($this->db, 'events', 'error', 'events: '.implode('; ', array_map(array($langs, 'transnoentities'), $this->client->errors)), $this->runId);
				return -1;
			}
			$events = (array) $r['events'];
			$read += count($events);
			if ($dry) {
				foreach ($events as $e) {
					if (($e['kind'] ?? 'other') === 'other') {
						continue;
					}
					$link = (new WebshopSyncOrders($this->db))->findLink('order', (string) ((int) $e['id_order']));
					$state = !$link ? 'a rendelés nincs a Dolibarrban' : ((int) $link->status === WebshopSyncOrders::LINK_IMPORTED ? 'megrendelés #'.$link->fk_object : 'a rendelés átvétele nem sikerült / kihagyva');
					$what = array('paid' => 'előlegszámla (vagy azonos napi szállításnál egy számla)', 'shipped' => 'szállítólevél + számla', 'canceled' => 'lemondás', 'refunded' => 'kézi jóváírás', 'delivered' => 'nincs teendő')[$e['kind']] ?? '';
					webshopsyncLog($this->db, 'events', 'info', '[próba] '.$e['reference'].' '.$e['kind'].' ('.$e['date_add'].($e['kind'] === 'paid' ? ', fizetés '.($e['payment_date'] ?? '?') : '').') → '.$what.'; '.$state, $this->runId, (string) $e['id_order']);
				}
			} else {
				$ev->queue($events);
				$after = (int) ($r['next_after_id'] ?? $after);
				webshopsyncSetState($this->db, 'events_after_id', (string) $after);
			}
			if (empty($r['has_more'])) {
				break;
			}
			if ($dry) {
				$after = (int) ($r['next_after_id'] ?? $after);
			}
		}
		if ($dry) {
			webshopsyncLog($this->db, 'events', 'info', '[próba] '.$read.' esemény olvasva (a kurzor nem lépett)', $this->runId);
			return $read;
		}

		$n = $ev->process($user);
		if ($ev->links && getDolGlobalString('WEBSHOPSYNC_LINK_PUSH', '1') !== '0') {
			foreach (array_chunk($ev->links, 50) as $chunk) {
				$r = $this->client->request('POST', 'link', array(), array('links' => $chunk));
				if ($r === false) {
					webshopsyncLog($this->db, 'events', 'warning', 'link: '.implode('; ', $this->client->errors), $this->runId);
				}
			}
		}
		$s = $ev->stat;
		webshopsyncLog($this->db, 'events', $s['error'] ? 'warning' : 'info', $read.' esemény olvasva, '.$n.' feldolgozva: '.$s['deposit'].' előlegszámla, '.$s['shipment'].' szállítás + számla, '.$s['canceled'].' lemondás, '.$s['waiting'].' várakozó fizetés, '.$s['ignored'].' nem átvett rendeléshez, '.$s['error'].' hiba (kurzor: '.$after.')', $this->runId);

		return $n;
	}

	/**
	 * Document PDFs -> shop (the shop e-mails them).
	 *
	 * @param bool $dry Dry run
	 * @return int
	 */
	private function jobDocuments($dry)
	{
		require_once __DIR__.'/webshopsyncdocuments.class.php';
		$docs = new WebshopSyncDocuments($this->db, $this->runId);
		$pending = $docs->pending();
		$max = max(1, min(8, getDolGlobalInt('WEBSHOPSYNC_DOCUMENTS_PER_RUN', 5)));
		if ($dry) {
			foreach ($pending as $d) {
				webshopsyncLog($this->db, 'documents', 'info', '[próba] '.$d['ref'].' ('.$d['element'].', '.$d['date'].', '.$d['total'].' '.$d['currency'].') → bolt, rendelés '.$d['id_order'].'; PDF '.(is_readable($docs->pdfPath($d)) ? 'megvan' : 'elkészülne'), $this->runId, (string) $d['id_order']);
			}
			webshopsyncLog($this->db, 'documents', 'info', '[próba] '.count($pending).' bizonylat várna átadásra (futásonként legfeljebb '.$max.')', $this->runId);
			return count($pending);
		}
		$n = 0;
		foreach (array_slice($pending, 0, $max) as $d) {
			$body = $docs->payload($d);
			if (isset($body['error'])) {
				$docs->remember($d, false, $body['error']);
				continue;
			}
			$r = $this->client->request('POST', 'document', array(), $body);
			$docs->remember($d, $r, $r === false ? implode('; ', $this->client->errors) : '');
			$n++;
		}
		$left = count($pending) - $n;
		webshopsyncLog($this->db, 'documents', $docs->stat['error'] ? 'warning' : 'info', $docs->stat['sent'].' bizonylat átadva, '.$docs->stat['error'].' hiba'.($left > 0 ? ', '.$left.' a következő futásra marad' : ''), $this->runId);
		return $n;
	}

	/**
	 * Stock -> shop (only from the opening inventory 2027-01-01).
	 *
	 * @param bool $dry Dry run
	 * @return int
	 */
	private function jobStock($dry)
	{
		require_once __DIR__.'/webshopsyncstock.class.php';
		$st = new WebshopSyncStock($this->db, $this->runId);
		$today = dol_print_date(dol_now(), '%Y-%m-%d');
		if (!$dry && $today < WebshopSyncStock::fromDate()) {
			webshopsyncLog($this->db, 'stock', 'info', 'készletküldés csak '.WebshopSyncStock::fromDate().'-tól (nyitó leltár)', $this->runId);
			return 0;
		}
		// orders_imported_up_to must be above every order the shop has (the 2026 ones included, they are either taken over
		// by hand or deducted from the opening inventory): otherwise the shop would deduct them once more. So the stock is
		// only sent once the orders job has read the shop's order list to its end (live).
		if (!$dry && (int) webshopsyncGetState($this->db, 'orders_caught_up', '0') <= 0) {
			webshopsyncLog($this->db, 'stock', 'warning', 'készletküldés kihagyva: a rendelésátvétel még nem olvasta végig a bolt rendeléseit (orders_imported_up_to nem végleges); a rendelésátvétel bekapcsolása után a következő futás küldi', $this->runId);
			return 0;
		}
		$lastFull = (int) webshopsyncGetState($this->db, 'stock_full_at', '0');
		$full = $dry || (dol_now() - $lastFull) >= 86400;
		$items = $st->plan($full);
		$upTo = $st->importedUpTo();
		if ($dry) {
			$cur = $st->current();
			$sample = array();
			foreach (array_slice($items, 0, 12) as $it) {
				$c = $cur[$it['reference']];
				$sample[] = $it['reference'].'='.$it['quantity'].' ('.$c['physical'].' − '.$c['reserved'].')';
			}
			webshopsyncLog($this->db, 'stock', 'info', '[próba] '.count($items).' cikk készlete menne a boltba, orders_imported_up_to='.$upTo.': '.implode(', ', $sample).(count($items) > 12 ? ', …' : ''), $this->runId);
			return count($items);
		}
		foreach (array_chunk($items, 100) as $chunk) {
			$r = $this->client->request('POST', 'stock', array(), array('orders_imported_up_to' => $upTo, 'items' => $chunk));
			if ($r === false) {
				$code = $this->client->httpCode;
				webshopsyncLog($this->db, 'stock', $code === 409 || $code === 403 ? 'warning' : 'error', 'stock: '.implode('; ', $this->client->errors).($code === 409 ? ' (a bolt épp foglalt, a következő futás újra küldi)' : ''), $this->runId);
				return $code === 409 || $code === 403 ? 0 : -1;
			}
			$st->remember($chunk, $r);
		}
		if ($full) {
			webshopsyncSetState($this->db, 'stock_full_at', (string) dol_now());
		}
		$s = $st->stat;
		webshopsyncLog($this->db, 'stock', $s['error'] ? 'warning' : 'info', count($items).' cikk készlete elküldve'.($full ? ' (napi teljes kör)' : '').': '.$s['updated'].' módosult, '.$s['unchanged'].' változatlan, '.$s['error'].' elutasítva; orders_imported_up_to='.$upTo, $this->runId);
		return count($items);
	}

	/**
	 * HUF net prices (levels 1-3) -> shop.
	 *
	 * @param bool $dry Dry run
	 * @return int
	 */
	private function jobPrices($dry)
	{
		require_once __DIR__.'/webshopsyncprices.class.php';
		$pr = new WebshopSyncPrices($this->db, $this->runId);
		$plan = $pr->plan($dry);
		foreach ($plan['invalid'] as $ref => $why) {
			webshopsyncLog($this->db, 'prices', 'error', $ref.': nem küldhető ('.$why.')', $this->runId, $ref);
		}
		foreach ($plan['waiting'] as $ref => $why) {
			webshopsyncLog($this->db, 'prices', 'warning', ($dry ? '[próba] ' : '').$ref.': 20% feletti változás, jóváhagyásra vár – '.$why, $this->runId, $ref);
		}
		if ($dry) {
			webshopsyncLog($this->db, 'prices', 'info', '[próba] '.count($plan['items']).' cikk ára menne a boltba ('.implode(', ', array_slice($plan['refs'], 0, 20)).(count($plan['refs']) > 20 ? ', …' : '').'), '.count($plan['waiting']).' jóváhagyásra vár, '.count($plan['invalid']).' hibás', $this->runId);
			return count($plan['items']);
		}
		foreach (array_chunk($plan['items'], 100) as $chunk) {
			$r = $this->client->request('POST', 'prices', array(), array('currency' => 'HUF', 'items' => $chunk));
			if ($r === false) {
				webshopsyncLog($this->db, 'prices', $this->client->httpCode === 403 ? 'warning' : 'error', 'prices: '.implode('; ', $this->client->errors).($this->client->httpCode === 403 ? ' (a boltban az árak fogadása nincs bekapcsolva?)' : ''), $this->runId);
				return $this->client->httpCode === 403 ? 0 : -1;
			}
			$pr->remember($chunk, $r);
		}
		$s = $pr->stat;
		webshopsyncLog($this->db, 'prices', $s['error'] || $plan['waiting'] ? 'warning' : 'info', count($plan['items']).' cikk elküldve: '.$s['updated'].' módosult, '.$s['unchanged'].' változatlan, '.$s['error'].' elutasítva; '.count($plan['waiting']).' jóváhagyásra vár', $this->runId);
		return count($plan['items']);
	}

	/**
	 * @param string $job Job
	 * @return int
	 */
	private function notYet($job)
	{
		global $langs;
		webshopsyncLog($this->db, $job, 'warning', $langs->transnoentities('WebshopSyncJobNotYet'), $this->runId);
		return 0;
	}
}
