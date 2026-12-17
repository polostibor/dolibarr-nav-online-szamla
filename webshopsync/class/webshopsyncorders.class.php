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
 * \file    htdocs/custom/webshopsync/class/webshopsyncorders.class.php
 * \ingroup webshopsync
 * \brief   Webshop order -> Dolibarr customer order: the plan (what would be created) and its checks.
 *
 * plan() turns one order of the dolisync "orders" endpoint into a plan without writing anything: partner (stored
 * link -> tax number -> e-mail -> new), lines (by product ref, original price + shop discount percent so that the
 * NavOnline pallet discount does not add a second discount), VAT code per country (domestic, OSS, intra-EU 0%,
 * export), shipping and COD fee lines, payment mode / term / deposit, shipping method, currency, and a totals check
 * against the shop. The dry run logs the plan; the live creation uses the same plan (next step).
 */

require_once __DIR__.'/../lib/webshopsync.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/price.lib.php';

/**
 * Order plan builder
 */
class WebshopSyncOrders
{
	/** Payment module of the shop -> Dolibarr payment mode, payment term, deposit invoice on payment (plan, section 4) */
	const PAYMENT_MAP = array(
		'kplevbarionpayment' => array('mode' => 'CB', 'term' => 'PT_ORDER', 'deposit' => true, 'label' => 'Barion'),
		'ps_wirepayment' => array('mode' => 'VIR', 'term' => 'PT_ORDER', 'deposit' => true, 'label' => 'Előre utalás'),
		'pshucodwithfee' => array('mode' => 'UTV', 'term' => 'PT_DELIVERY', 'deposit' => false, 'label' => 'Utánvét'),
		'aluboxdeferredpayment' => array('mode' => 'VIR', 'term' => '30D', 'deposit' => false, 'label' => '30 napos átutalás'),
	);

	/** Carrier id_reference of the shop -> Dolibarr shipping method code */
	const CARRIER_MAP = array(1 => 'CATCH', 2 => 'GLS', 3 => 'MPL', 4 => 'EGYEDI');

	/** EU member states (OSS / intra-EU supply); others are export */
	const EU = array('AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK');

	/** @var DoliDB */
	public $db;

	/** @var array<string,int|false> Product id cache by ref */
	private $productCache = array();

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Cutover date: orders placed before it stay in Naturasoft (plan, decision 13).
	 *
	 * @return string Y-m-d
	 */
	public static function cutoverDate()
	{
		$d = getDolGlobalString('WEBSHOPSYNC_ORDERS_FROM', '2027-01-01');
		return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '2027-01-01';
	}

	/**
	 * Plan for one shop order. Writes nothing.
	 *
	 * @param array<string,mixed> $o     Order from the endpoint
	 * @param bool                $force Manual import of an order placed before the cutover
	 * @return array{status:string,errors:string[],warnings:string[],partner:array<string,mixed>,lines:array<int,array<string,mixed>>,head:array<string,mixed>,totals:array<string,mixed>}
	 */
	public function plan(array $o, $force = false)
	{
		$p = array('status' => 'create', 'errors' => array(), 'warnings' => array(), 'partner' => array(), 'lines' => array(), 'head' => array(), 'totals' => array());
		$idOrder = (int) ($o['id_order'] ?? 0);
		$ref = (string) ($o['reference'] ?? '');
		if ($idOrder <= 0 || $ref === '') {
			$p['status'] = 'error';
			$p['errors'][] = 'hiányzó rendelésazonosító';
			return $p;
		}

		// Already imported or skipped (duplicate guard); an error row is retried
		$link = $this->findLink('order', (string) $idOrder);
		if ($link && (int) $link->status !== self::LINK_ERROR) {
			$p['status'] = 'already';
			$p['head']['fk_commande'] = (int) $link->fk_object;
			return $p;
		}

		// Cutover by order date ($force: manual import, or the dry run evaluating it anyway)
		$day = substr((string) ($o['date_add'] ?? ''), 0, 10);
		if ($day !== '' && $day < self::cutoverDate()) {
			if (!$force) {
				$p['status'] = 'before_cutover';
				return $p;
			}
			$p['warnings'][] = 'az átállás ('.self::cutoverDate().') előtti rendelés: élesben nem jönne át automatikusan';
		}
		if (array_key_exists('valid', $o) && !$o['valid'] && (int) ($o['current_state']['id'] ?? 0) === 6) {
			$p['warnings'][] = 'a boltban már törölt rendelés';
		}

		$currency = strtoupper((string) ($o['currency'] ?? 'HUF'));
		$prec = $currency === 'HUF' ? 0 : 2;
		$inv = (array) ($o['address_invoice'] ?? array());
		$del = (array) ($o['address_delivery'] ?? array());
		$country = strtoupper((string) ($del['country_iso'] ?? ($inv['country_iso'] ?? 'HU')));
		$carrierRef = (int) ($o['shipping']['carrier_id_reference'] ?? ($o['shipping']['id_reference'] ?? 0));

		// Head: payment, shipping method, currency
		$pm = (string) ($o['payment_module'] ?? '');
		if (!isset(self::PAYMENT_MAP[$pm])) {
			$p['errors'][] = 'ismeretlen fizetési modul: '.$pm;
		} else {
			$map = self::PAYMENT_MAP[$pm];
			$p['head']['mode'] = $map['mode'];
			$p['head']['term'] = $map['term'];
			$p['head']['deposit'] = $map['deposit'];
			$p['head']['payment_label'] = $map['label'];
			if (!$this->dictId('c_paiement', 'code', $map['mode']) || !$this->dictId('c_payment_term', 'code', $map['term'])) {
				$p['errors'][] = 'hiányzó fizetési mód vagy feltétel a szótárban: '.$map['mode'].' / '.$map['term'];
			}
		}
		$shipCode = self::CARRIER_MAP[$carrierRef] ?? '';
		if ($shipCode === '') {
			$p['errors'][] = 'ismeretlen szállító (id_reference '.$carrierRef.')';
		} elseif (!$this->dictId('c_shipment_mode', 'code', $shipCode)) {
			$p['errors'][] = 'hiányzó szállítási mód: '.$shipCode;
		}
		$p['head']['shipping_method'] = $shipCode;
		$p['head']['currency'] = $currency;
		if ($currency !== 'HUF') {
			$res = $this->db->query("SELECT rowid FROM ".$this->db->prefix()."multicurrency WHERE code = '".$this->db->escape($currency)."' AND entity IN (".getEntity('multicurrency').")");
			if (!$res || !$this->db->num_rows($res)) {
				$p['errors'][] = 'a pénznem nincs a Dolibarrban: '.$currency;
			}
		}
		$p['head']['ref_client'] = $ref;
		$p['head']['date'] = $day;
		$p['head']['lang'] = (string) ($o['lang_iso'] ?? 'hu');

		// Partner
		$p['partner'] = $this->resolvePartner($o);
		if ($p['partner']['match'] === 'ambiguous') {
			$p['errors'][] = 'bizonytalan partner: '.$p['partner']['note'];
		}

		// Is the buyer an EU company with a valid VAT number (0% from the shop)?
		$vatNo = strtoupper(preg_replace('/\s+/', '', (string) ($inv['vat_number'] ?? '')));

		// Product lines
		$shopNet = 0.0;
		foreach ((array) ($o['lines'] ?? array()) as $l) {
			$pref = (string) ($l['product_reference'] ?? '');
			$fk = $this->productId($pref);
			$line = array('ref' => $pref, 'qty' => (float) $l['product_quantity']);
			if ($pref === '' || $fk === false) {
				$p['errors'][] = 'ismeretlen cikkszám: "'.$pref.'" ('.((string) ($l['product_name'] ?? '')).')';
				continue;
			}
			$line['fk_product'] = $fk;
			// Original price + shop discount percent (not the reduced price at 0%: the NavOnline pallet discount would add its own)
			$orig = (float) ($l['product_price_tax_excl'] ?? $l['original_unit_price_tax_excl'] ?? $l['unit_price_tax_excl']);
			$unit = (float) $l['unit_price_tax_excl'];
			$disc = (float) ($l['reduction_percent'] ?? 0);
			if ((float) ($l['reduction_amount_tax_excl'] ?? 0) != 0 || ($disc == 0 && abs($orig - $unit) > 0.000001)) {
				// Amount discount or a price difference without percent: take the reduced price, no percent
				$orig = $unit;
				$disc = 0;
				$p['warnings'][] = $pref.': összegszerű vagy százalék nélküli kedvezmény, a csökkentett egységár megy át';
			}
			$vat = $this->mapVat((float) $l['tax_rate'], $country, $vatNo, $carrierRef);
			if (!empty($vat['error'])) {
				$p['errors'][] = $pref.': '.$vat['error'];
			}
			// Gross basis (user's decision 2026-12-01): the shop rounds every line's net and gross to the currency precision
			// separately; the Dolibarr line is built from the shop's gross line total, so the gross equals what the customer
			// pays, net and VAT follow from it. The discount percent stays on the line (pallet discount, see above).
			$line = array_merge($line, $this->grossLine($line['qty'], (float) $l['total_price_tax_incl'], $disc, $vat, $orig));
			if (abs($line['total_ht'] - (float) $l['total_price_tax_excl']) >= 1) {
				$p['warnings'][] = $pref.': sor nettó '.$line['total_ht'].' ≠ bolti '.((float) $l['total_price_tax_excl']).' (több mint 1 egység)';
			}
			$shopNet += (float) $l['total_price_tax_excl'];
			$p['lines'][] = $line;
		}
		if (!empty($o['discounts'])) {
			foreach ((array) $o['discounts'] as $d) {
				if ((float) ($d['value_tax_excl'] ?? 0) != 0) {
					$p['errors'][] = 'kosárkedvezmény ("'.((string) ($d['name'] ?? '')).'") még nincs kezelve';
				}
			}
		}

		// Shipping and COD fee as service lines
		foreach (array('shipping' => getDolGlobalString('WEBSHOPSYNC_PRODUCT_SHIPPING', '12200001'), 'cod_fee' => getDolGlobalString('WEBSHOPSYNC_PRODUCT_COD', '12200003')) as $k => $svcRef) {
			$net = (float) ($o[$k]['total_tax_excl'] ?? 0);
			if ($net == 0) {
				continue;
			}
			$fk = $this->productId($svcRef);
			if ($fk === false) {
				$p['errors'][] = 'hiányzó szolgáltatás-termék: '.$svcRef;
				continue;
			}
			$vat = $this->mapVat((float) ($o[$k]['tax_rate'] ?? 27), $country, $vatNo, $carrierRef);
			if (!empty($vat['error'])) {
				$p['errors'][] = $k.': '.$vat['error'];
			}
			$line = array_merge(array('ref' => $svcRef, 'fk_product' => $fk, 'qty' => 1, 'service' => $k), $this->grossLine(1, (float) ($o[$k]['total_tax_incl'] ?? 0), 0, $vat, $net));
			if (in_array($vat['code'], array('KBAET', 'EAM'), true)) {
				// Intra-EU supply / export of goods: the fee charged to the buyer is an accessory cost of the goods (Áfa tv. 70. §,
				// user's decision 2026-12-01): a free product line with the goods' exemption code (these codes are for goods only)
				$line['accessory'] = 1;
				$line['label'] = (string) $this->db->getRow('SELECT label FROM '.$this->db->prefix().'product WHERE rowid = '.((int) $fk))->label;
				$line['fk_product'] = 0;
			}
			$p['lines'][] = $line;
		}

		// Totals check (in the order currency, at the currency precision)
		$ht = 0.0;
		$ttc = 0.0;
		foreach ($p['lines'] as $l) {
			$ht += $l['total_ht'];
			$ttc += $l['total_ttc'];
		}
		$shopHt = (float) ($o['totals']['total_tax_excl'] ?? 0);
		$shopTtc = (float) ($o['totals']['total_tax_incl'] ?? 0);
		$p['totals'] = array('ht' => round($ht, 2), 'ttc' => round($ttc, 2), 'shop_ht' => $shopHt, 'shop_ttc' => $shopTtc, 'precision' => $prec);
		// The gross must be exact (it is what the customer pays); the net may differ by the shop's per-line rounding
		if (abs(round($ttc, 2) - $shopTtc) >= 0.005) {
			$p['errors'][] = 'bruttó végösszeg-eltérés: Dolibarr '.round($ttc, 2).' ≠ bolt '.$shopTtc.' '.$currency;
		}
		if (abs($ht - $shopHt) >= max(1, count($p['lines']))) {
			$p['warnings'][] = 'nettó végösszeg: Dolibarr '.round($ht, 2).', bolt '.$shopHt.' '.$currency;
		}

		if ($p['errors']) {
			$p['status'] = 'error';
		}
		return $p;
	}

	/**
	 * Line on gross basis: the gross unit price is chosen so that qty × unit × (1 − discount) gives the shop's gross line
	 * total exactly; net and VAT are computed by Dolibarr from it (price_base_type TTC).
	 *
	 * @param float                $qty      Quantity
	 * @param float                $grossTot Shop gross line total
	 * @param float                $disc     Discount percent
	 * @param array<string,mixed>  $vat      mapVat() result
	 * @param float                $netUnit  Shop net unit price before discount (only for the log)
	 * @return array<string,mixed>
	 */
	private function grossLine($qty, $grossTot, $disc, array $vat, $netUnit)
	{
		$factor = $qty * (1 - $disc / 100);
		$puTtc = $factor != 0 ? round($grossTot / $factor, 8) : 0.0;
		$t = calcul_price_total($qty, $puTtc, $disc, $vat['rate'], 0, 0, 0, 'TTC', 0, 0);
		return array(
			'price_base_type' => 'TTC',
			'pu_ttc' => $puTtc,
			'subprice' => (float) $t[3],
			'remise_percent' => $disc,
			'tva_tx' => $vat['rate'],
			'vat_src_code' => $vat['code'],
			'total_ht' => (float) $t[0],
			'total_tva' => (float) $t[1],
			'total_ttc' => (float) $t[2],
			'shop_net_unit' => $netUnit,
		);
	}

	/**
	 * VAT rate and code of a line: domestic, OSS (destination rate, HU OSS code), intra-EU 0% (KBAET) or export 0% (EAM).
	 *
	 * @param float  $rate       Shop line VAT rate
	 * @param string $country    Delivery country ISO
	 * @param string $vatNo      Buyer VAT number (billing address)
	 * @param int    $carrierRef Carrier id_reference (1 = personal pickup: always domestic)
	 * @return array{rate:float,code:string,error?:string}
	 */
	public function mapVat($rate, $country, $vatNo, $carrierRef)
	{
		$hu = $this->huCountryId();
		$find = function ($r, $code) use ($hu) {
			$sql = 'SELECT code FROM '.$this->db->prefix().'c_tva WHERE active = 1 AND fk_pays = '.((int) $hu).' AND taux = '.((float) $r);
			$sql .= $code === null ? '' : " AND COALESCE(code, '') = '".$this->db->escape($code)."'";
			$res = $this->db->query($sql);
			$rows = array();
			while ($res && ($o = $this->db->fetch_object($res))) {
				$rows[] = (string) $o->code;
			}
			return $rows;
		};
		if ($country === 'HU' || $carrierRef === 1) {
			if ($rate == 0) {
				return array('rate' => 0.0, 'code' => '', 'error' => '0%-os belföldi sor: az áfakódot (pl. TAM, AAM) a boltnak meg kell adnia');
			}
			return $find($rate, '') ? array('rate' => (float) $rate, 'code' => '') : array('rate' => (float) $rate, 'code' => '', 'error' => 'nincs ilyen belföldi áfakulcs: '.$rate.'%');
		}
		if (!in_array($country, self::EU, true)) {
			return $rate == 0 ? array('rate' => 0.0, 'code' => 'EAM') : array('rate' => (float) $rate, 'code' => '', 'error' => 'harmadik országba nem 0%-os áfa: '.$rate.'%');
		}
		if ($rate == 0) {
			if ($vatNo === '') {
				return array('rate' => 0.0, 'code' => 'KBAET', 'error' => 'közösségen belüli 0% közösségi adószám nélkül');
			}
			return array('rate' => 0.0, 'code' => 'KBAET');
		}
		// OSS: HU dictionary rows with code <prefix>-<country> at the destination rate
		$sql = 'SELECT code FROM '.$this->db->prefix().'c_tva WHERE active = 1 AND fk_pays = '.((int) $hu).' AND taux = '.((float) $rate)." AND code LIKE '%-".$this->db->escape($country)."'";
		$res = $this->db->query($sql);
		if ($res && ($o = $this->db->fetch_object($res))) {
			return array('rate' => (float) $rate, 'code' => (string) $o->code);
		}
		return array('rate' => (float) $rate, 'code' => '', 'error' => 'nincs OSS-áfakód: '.$country.' '.$rate.'%');
	}

	/**
	 * Partner of the order: stored link -> tax number -> e-mail -> new. Several hits = ambiguous (manual decision).
	 *
	 * @param array<string,mixed> $o Order
	 * @return array{match:string,socid:int,note:string,name:string}
	 */
	public function resolvePartner(array $o)
	{
		$c = (array) ($o['customer'] ?? array());
		$inv = (array) ($o['address_invoice'] ?? array());
		$name = trim((string) ($inv['company'] ?? '')) !== '' ? trim((string) $inv['company']) : trim(((string) ($inv['lastname'] ?? $c['lastname'] ?? '')).' '.((string) ($inv['firstname'] ?? $c['firstname'] ?? '')));
		$out = array('match' => 'new', 'socid' => 0, 'note' => '', 'name' => $name);
		$P = $this->db->prefix();

		$link = $this->findLink('customer', (string) ((int) ($c['id_customer'] ?? 0)));
		if ($link && (int) $link->fk_object > 0) {
			return array('match' => 'link', 'socid' => (int) $link->fk_object, 'note' => '', 'name' => $name);
		}

		$ids = array();
		$vat = strtoupper(preg_replace('/\s+/', '', (string) ($inv['vat_number'] ?? '')));
		if ($vat !== '') {
			if (preg_match('/^(?:HU)?(\d{8})-?(\d)-?(\d{2})$/', $vat, $m)) {
				$sql = 'SELECT rowid FROM '.$P."societe WHERE entity IN (".getEntity('societe').") AND (REPLACE(REPLACE(siren, '-', ''), ' ', '') = '".$m[1].$m[2].$m[3]."' OR REPLACE(tva_intra, ' ', '') = 'HU".$m[1]."')";
			} elseif (preg_match('/^HU(\d{8})$/', $vat, $m)) {
				$sql = 'SELECT rowid FROM '.$P."societe WHERE entity IN (".getEntity('societe').") AND (REPLACE(tva_intra, ' ', '') = 'HU".$m[1]."' OR LEFT(REPLACE(siren, '-', ''), 8) = '".$m[1]."')";
			} else {
				$sql = 'SELECT rowid FROM '.$P."societe WHERE entity IN (".getEntity('societe').") AND REPLACE(tva_intra, ' ', '') = '".$this->db->escape($vat)."'";
			}
			$ids = $this->ids($sql);
			if (count($ids) === 1) {
				return array('match' => 'taxno', 'socid' => $ids[0], 'note' => '', 'name' => $name);
			}
			if (count($ids) > 1) {
				return array('match' => 'ambiguous', 'socid' => 0, 'note' => count($ids).' partner ugyanazzal az adószámmal', 'name' => $name);
			}
		}

		$email = strtolower(trim((string) ($c['email'] ?? '')));
		if ($email !== '') {
			$e = $this->db->escape($email);
			$ids = $this->ids('SELECT rowid FROM '.$P."societe WHERE entity IN (".getEntity('societe').") AND LOWER(email) = '".$e."' UNION SELECT fk_soc FROM ".$P."socpeople WHERE fk_soc > 0 AND LOWER(email) = '".$e."'");
			if (count($ids) === 1) {
				// A company order must not land on a private partner with the same e-mail and vice versa: tax number wins above
				return array('match' => 'email', 'socid' => $ids[0], 'note' => '', 'name' => $name);
			}
			if (count($ids) > 1) {
				return array('match' => 'ambiguous', 'socid' => 0, 'note' => count($ids).' partner ugyanazzal az e-mail-címmel', 'name' => $name);
			}
		}

		return $out;
	}

	/** Link status values (llx_webshopsync_link.status) */
	const LINK_ERROR = -1;
	const LINK_SKIPPED = 0;
	const LINK_IMPORTED = 1;

	/** Shop language -> Dolibarr language */
	const LANG_MAP = array('hu' => 'hu_HU', 'de' => 'de_DE', 'en' => 'en_US', 'cs' => 'cs_CZ', 'sk' => 'sk_SK', 'pl' => 'pl_PL', 'ro' => 'ro_RO');

	/** @var string Error of the last create() */
	public $error = '';

	/**
	 * Create the validated customer order of a planned shop order, in one transaction: partner (found or created, with
	 * its link), billing / shipping contacts, order lines (gross basis), validation (NavOnline checks run), order link.
	 * On any error everything is rolled back and an error link row is written (retried by the next run).
	 *
	 * @param array<string,mixed> $o    Shop order
	 * @param array<string,mixed> $plan plan() result with status 'create'
	 * @param User                $user   User
	 * @param bool                $manual Manual import from the admin page (an order placed before the cutover too)
	 * @return int Order id, <0 on error ($this->error)
	 */
	public function create(array $o, array $plan, User $user, $manual = false)
	{
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
		require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
		require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';

		$this->error = '';
		if ($plan['status'] !== 'create') {
			$this->error = 'nem létrehozható terv ('.$plan['status'].')';
			return -1;
		}
		global $conf;
		$cur = $plan['head']['currency'];
		$foreign = $cur !== $conf->currency;
		$fkCur = 0;
		$tx = 1.0;

		$this->db->begin();
		try {
			$socid = $this->ensurePartner($o, $plan['partner'], $user);
			$soc = new Societe($this->db);
			$soc->fetch($socid);

			$cmd = new Commande($this->db);
			$cmd->socid = $socid;
			$cmd->ref_client = $plan['head']['ref_client'];
			$dp = explode('-', $plan['head']['date']);
			$cmd->date = $cmd->date_commande = dol_mktime(12, 0, 0, (int) ($dp[1] ?? 1), (int) ($dp[2] ?? 1), (int) ($dp[0] ?? 2027), 'tzserver');
			$cmd->cond_reglement_id = $this->dictId('c_payment_term', 'code', $plan['head']['term']);
			$cmd->mode_reglement_id = $this->dictId('c_paiement', 'code', $plan['head']['mode']);
			$cmd->shipping_method_id = $this->dictId('c_shipment_mode', 'code', $plan['head']['shipping_method']);
			if ($foreign) {
				// Rate of the order day (MULTICURRENCY_USE_RATE_ON_DOCUMENT_DATE); the invoice gets the rate of its tax point later (NavOnline)
				require_once DOL_DOCUMENT_ROOT.'/multicurrency/class/multicurrency.class.php';
				list($fkCur, $tx) = MultiCurrency::getIdAndTxFromCode($this->db, $cur, $cmd->date);
				if ((int) $fkCur <= 0 || (float) $tx <= 0) {
					throw new Exception('nincs árfolyam: '.$cur);
				}
				$cmd->fk_multicurrency = (int) $fkCur;
				$cmd->multicurrency_tx = (float) $tx;
			}
			$cmd->multicurrency_code = $cur;
			$cmd->note_public = trim((string) ($o['note'] ?? ''));
			$cmd->note_private = 'Webshop: '.$o['reference'].' (id_order '.((int) $o['id_order']).', '.$plan['head']['payment_label'].')';
			$cmd->module_source = 'webshopsync';
			if ($cmd->create($user) <= 0) {
				throw new Exception('megrendelés: '.$cmd->error.' '.implode(', ', (array) $cmd->errors));
			}
			foreach ($plan['lines'] as $l) {
				$txtva = $l['vat_src_code'] !== '' ? $l['tva_tx'].' ('.$l['vat_src_code'].')' : $l['tva_tx'];
				$desc = !empty($l['accessory']) ? $l['label'] : '';
				$ltype = !empty($l['accessory']) ? 0 : (!empty($l['service']) ? 1 : 0);
				if ($foreign) {
					// Gross basis in the order currency: Dolibarr recomputes the currency amounts from the currency unit price
					// with the same price base (TTC), so the currency gross equals the shop's; HUF = currency / rate
					$r = $cmd->addline($desc, 0, $l['qty'], $txtva, 0, 0, $l['fk_product'], $l['remise_percent'], 0, 0, 'TTC', $l['pu_ttc'] / (float) $tx, '', '', $ltype, -1, 0, 0, null, 0, '', array(), null, '', 0, $l['pu_ttc']);
				} else {
					$r = $cmd->addline($desc, $l['subprice'], $l['qty'], $txtva, 0, 0, $l['fk_product'], $l['remise_percent'], 0, 0, 'TTC', $l['pu_ttc'], '', '', $ltype);
				}
				if ($r <= 0) {
					throw new Exception('sor '.$l['ref'].': '.$cmd->error);
				}
			}
			$cmd->fetch($cmd->id);
			$gross = $foreign ? (float) $cmd->multicurrency_total_ttc : (float) $cmd->total_ttc;
			if (abs($gross - (float) $plan['totals']['shop_ttc']) >= 0.005) {
				throw new Exception('a megrendelés bruttója '.price2num($gross, 'MT').' '.$cur.' ≠ bolt '.$plan['totals']['shop_ttc']);
			}
			// The delivery address of the shop order counts: the partner's default shipping contact (Naturasoft postal
			// address, added by the core ContactRoles trigger on create) is removed first
			foreach ((array) $cmd->liste_contact(-1, 'external', 0, 'SHIPPING') as $c) {
				$cmd->delete_contact((int) $c['rowid'], 1);
			}
			// Billing / shipping contact when the address differs from the partner's
			foreach (array('BILLING' => 'address_invoice', 'SHIPPING' => 'address_delivery') as $type => $k) {
				$cid = $this->ensureContact($soc, (array) ($o[$k] ?? array()), $user);
				if ($cid > 0 && $cmd->add_contact($cid, $type, 'external') < 0 && $cmd->error !== 'DB_ERROR_RECORD_ALREADY_EXISTS') {
					throw new Exception('kapcsolattartó ('.$type.'): '.$cmd->error);
				}
			}
			if ($cmd->valid($user) <= 0) {
				throw new Exception('véglegesítés: '.$cmd->error.' '.implode(', ', (array) $cmd->errors));
			}
			$this->saveLink('order', (string) ((int) $o['id_order']), (string) $o['reference'], 'commande', (int) $cmd->id, self::LINK_IMPORTED, $cmd->ref.($manual ? ' (kézi átvétel)' : ''));
			if ($manual) {
				// A payment of such an order made before the cutover was invoiced in Naturasoft (see WebshopSyncEvents)
				$this->setLinkData('order', (string) ((int) $o['id_order']), array('manual' => 1, 'before_cutover' => $plan['head']['date'] < self::cutoverDate() ? 1 : 0, 'by' => (int) $user->id));
			}
			$this->db->commit();
			return (int) $cmd->id;
		} catch (Exception $e) {
			$this->db->rollback();
			$this->error = $e->getMessage();
			$this->saveLink('order', (string) ((int) $o['id_order']), (string) $o['reference'], 'commande', 0, self::LINK_ERROR, dol_trunc($this->error, 250));
			return -1;
		}
	}

	/**
	 * Partner of the order: the matched one, or a new one (private person = TE_PRIVATE; HU tax number in siren, EU VAT
	 * number in tva_intra). Existing master data is never overwritten. Stores the customer link.
	 *
	 * @param array<string,mixed> $o       Shop order
	 * @param array<string,mixed> $partner resolvePartner() result
	 * @param User                $user    User
	 * @return int Partner id
	 */
	private function ensurePartner(array $o, array $partner, User $user)
	{
		$c = (array) ($o['customer'] ?? array());
		$idCustomer = (string) ((int) ($c['id_customer'] ?? 0));
		if (in_array($partner['match'], array('link', 'taxno', 'email'), true) && $partner['socid'] > 0) {
			if ($partner['match'] !== 'link' && (int) $idCustomer > 0) {
				$this->saveLink('customer', $idCustomer, (string) ($c['email'] ?? ''), 'societe', $partner['socid'], self::LINK_IMPORTED, 'párosítva: '.$partner['match']);
			}
			return (int) $partner['socid'];
		}
		if ($partner['match'] !== 'new') {
			throw new Exception('bizonytalan partner: '.$partner['note']);
		}

		$inv = (array) ($o['address_invoice'] ?? array());
		$vat = strtoupper(preg_replace('/\s+/', '', (string) ($inv['vat_number'] ?? '')));
		$company = trim((string) ($inv['company'] ?? ''));
		$soc = new Societe($this->db);
		$soc->name = $partner['name'] !== '' ? $partner['name'] : (string) ($c['email'] ?? 'Webshop vevő');
		$soc->client = 1;
		$soc->code_client = -1;
		$soc->email = (string) ($c['email'] ?? '');
		$soc->phone = (string) ($inv['phone'] ?? '');
		$soc->address = trim(((string) ($inv['address1'] ?? '')).' '.((string) ($inv['address2'] ?? '')));
		$soc->zip = (string) ($inv['postcode'] ?? '');
		$soc->town = (string) ($inv['city'] ?? '');
		$soc->country_id = $this->countryId((string) ($inv['country_iso'] ?? 'HU'));
		$soc->default_lang = self::LANG_MAP[strtolower((string) ($o['lang_iso'] ?? 'hu'))] ?? 'hu_HU';
		if ($company === '' && $vat === '') {
			$soc->typent_id = $this->dictId('c_typent', 'code', 'TE_PRIVATE');
		} elseif (preg_match('/^(?:HU)?(\d{8})-?(\d)-?(\d{2})$/', $vat, $m)) {
			$soc->idprof1 = $m[1].'-'.$m[2].'-'.$m[3];
			$soc->tva_assuj = 1;
		} elseif ($vat !== '') {
			$soc->tva_intra = $vat;
			$soc->tva_assuj = 1;
		}
		$soc->note_private = 'Webshopból létrehozva: '.$o['reference'].' (id_customer '.$idCustomer.')';
		if ($soc->create($user) <= 0) {
			throw new Exception('partner: '.$soc->error.' '.implode(', ', (array) $soc->errors));
		}
		// Price group tag from the shop customer group (the shop is the master; the customers job keeps it in step)
		$tag = $this->priceGroupTag((int) ($c['id_default_group'] ?? 3));
		if ($tag > 0) {
			require_once dirname(__DIR__, 2).'/navonline/lib/navonline.lib.php';
			navonlineSetPriceGroup($this->db, (int) $soc->id, $tag);	// tag + partner price level, other price group tags removed
		}
		if ((int) $idCustomer > 0) {
			$this->saveLink('customer', $idCustomer, (string) ($c['email'] ?? ''), 'societe', (int) $soc->id, self::LINK_IMPORTED, 'új partner');
		}
		return (int) $soc->id;
	}

	/**
	 * Contact for an order address that differs from the partner's address (found by name + address, or created).
	 *
	 * @param Societe              $soc  Partner
	 * @param array<string,mixed>  $a    Shop address
	 * @param User                 $user User
	 * @return int Contact id, 0 if the address is the partner's own
	 */
	private function ensureContact(Societe $soc, array $a, User $user)
	{
		$addr = trim(((string) ($a['address1'] ?? '')).' '.((string) ($a['address2'] ?? '')));
		if ($addr === '' || (trim((string) $soc->address) === $addr && trim((string) $soc->zip) === trim((string) ($a['postcode'] ?? '')))) {
			return 0;
		}
		$first = trim((string) ($a['firstname'] ?? ''));
		$last = trim((string) ($a['lastname'] ?? ''));
		$sql = 'SELECT rowid FROM '.$this->db->prefix().'socpeople WHERE fk_soc = '.((int) $soc->id);
		$sql .= " AND lastname = '".$this->db->escape($last)."' AND firstname = '".$this->db->escape($first)."' AND address = '".$this->db->escape($addr)."' AND zip = '".$this->db->escape((string) ($a['postcode'] ?? ''))."'";
		$ids = $this->ids($sql);
		if ($ids) {
			return $ids[0];
		}
		$ct = new Contact($this->db);
		$ct->socid = (int) $soc->id;
		$ct->lastname = $last !== '' ? $last : (string) $soc->name;
		$ct->firstname = $first;
		$ct->address = $addr;
		$ct->zip = (string) ($a['postcode'] ?? '');
		$ct->town = (string) ($a['city'] ?? '');
		$ct->country_id = $this->countryId((string) ($a['country_iso'] ?? 'HU'));
		$ct->phone_pro = (string) ($a['phone'] ?? '');
		$ct->note_private = trim((string) ($a['company'] ?? ''));
		if ($ct->create($user) <= 0) {
			throw new Exception('kapcsolattartó: '.$ct->error);
		}
		return (int) $ct->id;
	}

	/**
	 * Price group tag of a shop customer group: 1, 2, 3 -> Listaár (B2C), 4 -> Üzleti partner, 5 -> Viszonteladó.
	 *
	 * @param int $group id_default_group
	 * @return int Category id
	 */
	public function priceGroupTag($group)
	{
		$const = $group === 4 ? 'NAVONLINE_PRICEGROUP_PARTNER' : ($group === 5 ? 'NAVONLINE_PRICEGROUP_RESELLER' : 'NAVONLINE_PRICEGROUP_LIST');
		return getDolGlobalInt($const);
	}

	/**
	 * Insert or update a link row (duplicate guard and retry list).
	 *
	 * @param string $objtype  Object type (order, customer)
	 * @param string $remoteId Remote id
	 * @param string $remoteRef Remote ref
	 * @param string $element  Dolibarr element
	 * @param int    $fkObject Dolibarr id
	 * @param int    $status   LINK_*
	 * @param string $note     Note
	 * @return void
	 */
	public function saveLink($objtype, $remoteId, $remoteRef, $element, $fkObject, $status, $note = '')
	{
		global $conf;
		$sql = 'INSERT INTO '.$this->db->prefix().'webshopsync_link (entity, shop, objtype, remote_id, remote_ref, element, fk_object, status, note, datec) VALUES (';
		$sql .= ((int) $conf->entity).', '.webshopsyncShopId().", '".$this->db->escape($objtype)."', '".$this->db->escape($remoteId)."', '".$this->db->escape(dol_trunc($remoteRef, 120, 'right', 'UTF-8', 1))."', ";
		$sql .= "'".$this->db->escape($element)."', ".($fkObject > 0 ? (int) $fkObject : 'NULL').', '.((int) $status).", '".$this->db->escape(dol_trunc($note, 250, 'right', 'UTF-8', 1))."', '".$this->db->idate(dol_now())."')";
		$sql .= ' ON DUPLICATE KEY UPDATE remote_ref = VALUES(remote_ref), element = VALUES(element), fk_object = VALUES(fk_object), status = VALUES(status), note = VALUES(note)';
		if (!$this->db->query($sql)) {
			dol_syslog('webshopsync saveLink: '.$this->db->lasterror(), LOG_ERR);
		}
	}

	/**
	 * Data (JSON) of a link row.
	 *
	 * @param string $objtype  Object type
	 * @param string $remoteId Remote id
	 * @return array<string,mixed>
	 */
	public function getLinkData($objtype, $remoteId)
	{
		global $conf;
		$o = $this->db->getRow('SELECT data FROM '.$this->db->prefix().'webshopsync_link WHERE entity = '.((int) $conf->entity).' AND shop = '.webshopsyncShopId()." AND objtype = '".$this->db->escape($objtype)."' AND remote_id = '".$this->db->escape($remoteId)."'");
		$d = $o ? json_decode((string) $o->data, true) : null;
		return is_array($d) ? $d : array();
	}

	/**
	 * Replace the data (JSON) of a link row.
	 *
	 * @param string              $objtype  Object type
	 * @param string              $remoteId Remote id
	 * @param array<string,mixed> $data     Data
	 * @return void
	 */
	public function setLinkData($objtype, $remoteId, array $data)
	{
		global $conf;
		$this->db->query('UPDATE '.$this->db->prefix()."webshopsync_link SET data = '".$this->db->escape(json_encode($data, JSON_UNESCAPED_UNICODE))."' WHERE entity = ".((int) $conf->entity).' AND shop = '.webshopsyncShopId()." AND objtype = '".$this->db->escape($objtype)."' AND remote_id = '".$this->db->escape($remoteId)."'");
	}

	/**
	 * Shop order ids whose import failed before (retried by the next run).
	 *
	 * @param int $limit Max
	 * @return int[]
	 */
	public function failedOrderIds($limit = 50)
	{
		global $conf;
		return $this->ids('SELECT CAST(remote_id AS UNSIGNED) FROM '.$this->db->prefix()."webshopsync_link WHERE entity = ".((int) $conf->entity).' AND shop = '.webshopsyncShopId()." AND objtype = 'order' AND status = ".self::LINK_ERROR.' ORDER BY rowid LIMIT '.((int) $limit));
	}

	/**
	 * @param string $iso Country ISO code
	 * @return int
	 */
	private function countryId($iso)
	{
		$ids = $this->ids('SELECT rowid FROM '.$this->db->prefix()."c_country WHERE code = '".$this->db->escape(strtoupper($iso))."'");
		return $ids ? $ids[0] : 0;
	}

	/**
	 * One-line summary of a plan for the log.
	 *
	 * @param array<string,mixed> $o Order
	 * @param array<string,mixed> $p Plan
	 * @return string
	 */
	public function summary(array $o, array $p)
	{
		$ref = (string) ($o['reference'] ?? '');
		switch ($p['status']) {
			case 'already':
				return $ref.': már átvéve (megrendelés #'.$p['head']['fk_commande'].')';
			case 'before_cutover':
				return $ref.': '.substr((string) $o['date_add'], 0, 10).' – az átállás ('.self::cutoverDate().') előtti rendelés, a Naturasoftban marad';
		}
		$partner = array('link' => 'kapcsolt partner #', 'taxno' => 'adószám alapján #', 'email' => 'e-mail alapján #', 'new' => 'új partner: ', 'ambiguous' => 'bizonytalan partner')[$p['partner']['match']] ?? '';
		$partner .= in_array($p['partner']['match'], array('link', 'taxno', 'email'), true) ? $p['partner']['socid'] : ($p['partner']['match'] === 'new' ? '„'.$p['partner']['name'].'”' : '');
		$txt = $ref.': '.($p['status'] === 'error' ? 'NEM vehető át' : 'átvehető').' – '.$partner;
		$txt .= ', '.count($p['lines']).' sor, '.($p['head']['payment_label'] ?? '?').' ('.($p['head']['mode'] ?? '?').'/'.($p['head']['term'] ?? '?').($p['head']['deposit'] ?? false ? ', előleges' : '').')';
		$txt .= ', '.($p['head']['shipping_method'] ?? '?').', '.$p['totals']['ttc'].' '.$p['head']['currency'].' (bolt '.$p['totals']['shop_ttc'].')';
		if ($p['errors']) {
			$txt .= '. Hibák: '.implode('; ', $p['errors']);
		}
		if ($p['warnings']) {
			$txt .= '. Figyelmeztetés: '.implode('; ', $p['warnings']);
		}
		return $txt;
	}

	/**
	 * @param string $objtype  Object type
	 * @param string $remoteId Remote id
	 * @return object|null
	 */
	public function findLink($objtype, $remoteId)
	{
		global $conf;
		$sql = 'SELECT rowid, fk_object, element, status FROM '.$this->db->prefix().'webshopsync_link WHERE entity = '.((int) $conf->entity).' AND shop = '.webshopsyncShopId();
		$sql .= " AND objtype = '".$this->db->escape($objtype)."' AND remote_id = '".$this->db->escape($remoteId)."'";
		$res = $this->db->query($sql);
		return ($res && ($o = $this->db->fetch_object($res))) ? $o : null;
	}

	/**
	 * @param string $ref Product ref
	 * @return int|false
	 */
	private function productId($ref)
	{
		if (!array_key_exists($ref, $this->productCache)) {
			$ids = $this->ids('SELECT rowid FROM '.$this->db->prefix()."product WHERE entity IN (".getEntity('product').") AND ref = '".$this->db->escape($ref)."'");
			$this->productCache[$ref] = count($ids) === 1 ? $ids[0] : false;
		}
		return $this->productCache[$ref];
	}

	/**
	 * @param string $table  Dictionary table without prefix
	 * @param string $field  Field
	 * @param string $value  Value
	 * @return int
	 */
	private function dictId($table, $field, $value)
	{
		$ids = $this->ids('SELECT '.(in_array($table, array('c_paiement', 'c_typent'), true) ? 'id' : 'rowid').' FROM '.$this->db->prefix().$table." WHERE ".$field." = '".$this->db->escape($value)."' AND active = 1");
		return $ids ? $ids[0] : 0;
	}

	/**
	 * @return int
	 */
	private function huCountryId()
	{
		static $id = null;
		if ($id === null) {
			$ids = $this->ids('SELECT rowid FROM '.$this->db->prefix()."c_country WHERE code = 'HU'");
			$id = $ids ? $ids[0] : 0;
		}
		return $id;
	}

	/**
	 * @param string $sql SQL returning one int column
	 * @return int[]
	 */
	private function ids($sql)
	{
		$out = array();
		$res = $this->db->query($sql);
		while ($res && ($r = $this->db->fetch_row($res))) {
			$out[] = (int) $r[0];
		}
		return array_values(array_unique($out));
	}
}
