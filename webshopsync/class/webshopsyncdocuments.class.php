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
 * \file    htdocs/custom/webshopsync/class/webshopsyncdocuments.class.php
 * \ingroup webshopsync
 * \brief   Documents of webshop orders -> shop (dolisync "document"): the shop stores them and e-mails them.
 *
 * Found through the order link: validated deposit invoices and invoices made from a webshop order, credit notes of
 * those invoices (made by hand), validated delivery notes of the order. Each is sent once (link row objtype
 * 'document', remote_id = element:id); an error or a failed e-mail is retried by the next run. The PDF is generated
 * with the document's own template in the partner's language if it is missing. Delivery notes never get an e-mail.
 */

require_once __DIR__.'/../lib/webshopsync.lib.php';
require_once __DIR__.'/webshopsyncorders.class.php';

/**
 * Document transfer
 */
class WebshopSyncDocuments
{
	const DOC_SENT = 1;
	const DOC_ERROR = -1;

	/** @var DoliDB */
	public $db;

	/** @var string */
	public $runId = '';

	/** @var array<string,int> */
	public $stat = array('sent' => 0, 'error' => 0, 'pending' => 0);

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
	 * Documents still to send, oldest first.
	 *
	 * @return array<int,array<string,mixed>> element, id, ref, type, date, total, currency, id_order
	 */
	public function pending()
	{
		global $conf;
		$P = $this->db->prefix();
		$link = 'JOIN '.$P."webshopsync_link l ON l.objtype = 'order' AND l.status = 1 AND l.entity = ".((int) $conf->entity).' AND l.shop = '.webshopsyncShopId();
		$sent = ' AND NOT EXISTS (SELECT 1 FROM '.$P."webshopsync_link d WHERE d.objtype = 'document' AND d.status = ".self::DOC_SENT.' AND d.entity = l.entity AND d.shop = l.shop AND d.remote_id = ';

		$rows = array();
		// Deposit invoices and invoices made from the order
		$sql = "SELECT 'facture' AS element, f.rowid AS id, f.ref, f.type, f.datef AS d, f.multicurrency_total_ttc AS mttc, f.total_ttc, f.multicurrency_code AS cur, l.remote_id AS id_order";
		$sql .= ' FROM '.$P.'facture f JOIN '.$P."element_element ee ON ee.fk_target = f.rowid AND ee.targettype = 'facture' AND ee.sourcetype = 'commande' ".$link.' AND l.fk_object = ee.fk_source';
		$sql .= ' WHERE f.fk_statut > 0 AND f.type IN (0, 3)'.$sent."CONCAT('facture:', f.rowid))";
		// Credit notes of those invoices
		$sql .= " UNION SELECT 'facture', c.rowid, c.ref, c.type, c.datef, c.multicurrency_total_ttc, c.total_ttc, c.multicurrency_code, l.remote_id";
		$sql .= ' FROM '.$P.'facture c JOIN '.$P.'facture f ON f.rowid = c.fk_facture_source JOIN '.$P."element_element ee ON ee.fk_target = f.rowid AND ee.targettype = 'facture' AND ee.sourcetype = 'commande' ".$link.' AND l.fk_object = ee.fk_source';
		$sql .= ' WHERE c.fk_statut > 0 AND c.type = 2'.$sent."CONCAT('facture:', c.rowid))";
		// Delivery notes
		$sql .= " UNION SELECT 'shipping', e.rowid, e.ref, -1, e.date_expedition, 0, 0, '', l.remote_id";
		$sql .= ' FROM '.$P.'expedition e JOIN '.$P."element_element ee ON ee.fk_target = e.rowid AND ee.targettype = 'shipping' AND ee.sourcetype = 'commande' ".$link.' AND l.fk_object = ee.fk_source';
		$sql .= ' WHERE e.fk_statut > 0'.$sent."CONCAT('shipping:', e.rowid))";
		$sql .= ' ORDER BY d, id';
		$res = $this->db->query($sql);
		if (!$res) {
			webshopsyncLog($this->db, 'documents', 'error', 'documents query: '.$this->db->lasterror(), $this->runId);
			return array();
		}
		while ($o = $this->db->fetch_object($res)) {
			$rows[] = array('element' => $o->element, 'id' => (int) $o->id, 'ref' => (string) $o->ref, 'type' => (int) $o->type, 'date' => dol_print_date($this->db->jdate($o->d), '%Y-%m-%d'),
				'total' => (float) ($o->cur !== '' && $o->cur !== null ? $o->mttc : $o->total_ttc), 'currency' => (string) ($o->cur ?: 'HUF'), 'id_order' => (int) $o->id_order);
		}
		return $rows;
	}

	/**
	 * Request body of one document (PDF generated if missing).
	 *
	 * @param array<string,mixed> $d pending() row
	 * @return array<string,mixed> Body, or array('error' => ...)
	 */
	public function payload(array $d)
	{
		global $conf;
		$file = $this->pdfPath($d);
		if (!is_readable($file)) {
			$r = $this->generate($d);
			if ($r !== '') {
				return array('error' => 'PDF: '.$r);
			}
		}
		if (!is_readable($file)) {
			return array('error' => 'a PDF nem található: '.basename($file));
		}
		$pdf = file_get_contents($file);
		if ($pdf === false || substr($pdf, 0, 5) !== '%PDF-') {
			return array('error' => 'hibás PDF: '.basename($file));
		}
		$type = $d['element'] === 'shipping' ? 'delivery_note' : ($d['type'] === 3 ? 'deposit_invoice' : ($d['type'] === 2 ? 'credit_note' : 'invoice'));
		return array(
			'id_order' => (int) $d['id_order'],
			'type' => $type,
			'ref' => $d['ref'],
			'date' => $d['date'],
			'currency' => strtoupper($d['currency']),
			'total_tax_incl' => number_format((float) $d['total'], 2, '.', ''),
			'filename' => dol_sanitizeFileName($d['ref']).'.pdf',
			'pdf_base64' => base64_encode($pdf),
			'send_email' => $type !== 'delivery_note',
		);
	}

	/**
	 * Remember the result of a transfer.
	 *
	 * @param array<string,mixed>       $d      pending() row
	 * @param array<string,mixed>|false $resp   Response, false on error
	 * @param string                    $error  Error text
	 * @return void
	 */
	public function remember(array $d, $resp, $error = '')
	{
		$orders = new WebshopSyncOrders($this->db);
		$key = $d['element'].':'.$d['id'];
		$el = $d['element'] === 'shipping' ? 'shipping' : 'facture';
		if ($resp !== false && ($resp['email'] ?? '') !== 'failed') {
			$orders->saveLink('document', $key, $d['ref'], $el, $d['id'], self::DOC_SENT, 'e-mail: '.((string) ($resp['email'] ?? '?')).(!empty($resp['replaced']) ? ', felülírva' : ''));
			webshopsyncLog($this->db, 'documents', 'info', $d['ref'].' → bolt (rendelés '.$d['id_order'].'), e-mail: '.((string) ($resp['email'] ?? '?')), $this->runId, (string) $d['id_order'], $el, $d['id']);
			$this->stat['sent']++;
			return;
		}
		$msg = $resp !== false ? 'a bizonylat átment, de az e-mail nem (következő futásnál újra)' : $error;
		$orders->saveLink('document', $key, $d['ref'], $el, $d['id'], self::DOC_ERROR, $msg);
		webshopsyncLog($this->db, 'documents', 'error', $d['ref'].': '.$msg, $this->runId, (string) $d['id_order'], $el, $d['id']);
		$this->stat['error']++;
	}

	/**
	 * @param array<string,mixed> $d pending() row
	 * @return string PDF path
	 */
	public function pdfPath(array $d)
	{
		global $conf;
		$ref = dol_sanitizeFileName($d['ref']);
		if ($d['element'] === 'shipping') {
			return $conf->expedition->dir_output.'/sending/'.$ref.'/'.$ref.'.pdf';
		}
		$dir = !empty($conf->facture->multidir_output[$conf->entity]) ? $conf->facture->multidir_output[$conf->entity] : $conf->facture->dir_output;
		return $dir.'/'.$ref.'/'.$ref.'.pdf';
	}

	/**
	 * Generate the PDF with the document's own template, in the partner's language.
	 *
	 * @param array<string,mixed> $d pending() row
	 * @return string '' or error
	 */
	private function generate(array $d)
	{
		global $conf, $langs;
		if ($d['element'] === 'shipping') {
			require_once DOL_DOCUMENT_ROOT.'/expedition/class/expedition.class.php';
			$obj = new Expedition($this->db);
			$model = getDolGlobalString('EXPEDITION_ADDON_PDF', 'espadon');
		} else {
			require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
			$obj = new Facture($this->db);
			$model = getDolGlobalString('FACTURE_ADDON_PDF', 'sponge');
		}
		if ($obj->fetch($d['id']) <= 0) {
			return 'nem tölthető be';
		}
		$obj->fetch_thirdparty();
		$model = !empty($obj->model_pdf) ? $obj->model_pdf : $model;
		$out = new Translate('', $conf);
		$out->setDefaultLang(!empty($obj->thirdparty->default_lang) ? $obj->thirdparty->default_lang : $langs->defaultlang);
		$out->loadLangs(array('main', 'bills', 'products', 'sendings', 'orders', 'companies'));
		$r = $obj->generateDocument($model, $out);
		return $r > 0 ? '' : trim($obj->error.' '.implode(', ', (array) $obj->errors));
	}
}
