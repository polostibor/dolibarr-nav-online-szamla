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
 * \file    htdocs/custom/navonline/product_eurprice.php
 * \ingroup navonline
 * \brief   "Vevői euróárak" tab of the product card: a fixed net EUR price of the product for one customer. On a EUR
 *          proposal / order / invoice of that customer it goes on the line instead of the general "Export ár (EUR)"
 *          (see navonlineFixedEurPrice()).
 */

$res = @include '../main.inc.php';
if (!$res) {
	$res = @include '../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}

require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/product.lib.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('products', 'companies', 'navonline@navonline'));

$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');
$product = new Product($db);
if ($id <= 0 || $product->fetch($id) <= 0) {
	accessforbidden();
}
if (!$user->hasRight('produit', 'lire')) {
	accessforbidden();
}
$canEdit = $user->hasRight('produit', 'creer');
$P = $db->prefix();
$entity = (int) $conf->entity;
$self = $_SERVER['PHP_SELF'].'?id='.$product->id;
$product->fetch_optionals();
$general = (float) ($product->array_options['options_export_price_eur'] ?? 0);

if ($canEdit && $action === 'add') {
	$socid = GETPOSTINT('socid');
	$price = (float) price2num(GETPOST('price_eur', 'alphanohtml'), 'MU');
	$note = trim(GETPOST('note', 'alphanohtml'));
	if ($socid <= 0 || $price <= 0) {
		setEventMessages('Válassz vevőt és adj meg 0-nál nagyobb euróárat', null, 'errors');
	} else {
		$ok = $db->query('INSERT INTO '.$P.'navonline_custprice (entity, fk_product, fk_soc, price_eur, note, fk_user, datec) VALUES ('.$entity.', '.$product->id.', '.$socid.', '.price2num($price).", '".$db->escape(dol_trunc($note, 255, 'right', 'UTF-8', 1))."', ".((int) $user->id).", '".$db->idate(dol_now())."')"
			.' ON DUPLICATE KEY UPDATE price_eur = VALUES(price_eur), note = VALUES(note), fk_user = VALUES(fk_user)');
		setEventMessages($ok ? 'Mentve' : $db->lasterror(), null, $ok ? 'mesgs' : 'errors');
		$soc = new Societe($db);
		if ($ok && $soc->fetch($socid) > 0 && strtoupper((string) $soc->multicurrency_code) !== 'EUR') {
			setEventMessages('A vevő alapértelmezett pénzneme nem EUR ('.($soc->multicurrency_code ?: 'nincs megadva').'): az euróár csak az EUR pénznemű bizonylatain érvényes', null, 'warnings');
		}
	}
	header('Location: '.$self);
	exit;
}
if ($canEdit && $action === 'delete') {
	$db->query('DELETE FROM '.$P.'navonline_custprice WHERE rowid = '.GETPOSTINT('rowid').' AND fk_product = '.$product->id.' AND entity = '.$entity);
	setEventMessages('Törölve', null, 'mesgs');
	header('Location: '.$self);
	exit;
}

$form = new Form($db);
llxHeader('', $product->ref.' - '.$langs->trans('NavOnlineCustomerEurPriceTab'));
print dol_get_fiche_head(product_prepare_head($product), 'navonlinecustprice', $langs->trans('Product'), -1, $product->picto);
dol_banner_tab($product, 'ref', '<a href="'.DOL_URL_ROOT.'/product/list.php?restore_lastsearch_values=1">'.$langs->trans('BackToList').'</a>', 1, 'ref');
print '<div class="fichecenter"><div class="underbanner clearboth"></div>';

print '<br><div class="opacitymedium">A termék fix nettó euróára egy adott vevőnek. A vevő EUR pénznemű ajánlatán, rendelésén és számláján ez kerül a sorra (árszinttől függetlenül), az általános Export ár (EUR) helyett. Forintos bizonylaton nem érvényes. Kézzel beírt eltérő árat nem ír felül.</div>';
print '<div class="paddingtop">Általános Export ár (EUR): <strong>'.($general > 0 ? price($general, 0, $langs, 1, -1, -1, 'EUR') : '<span class="opacitymedium">nincs megadva</span>').'</strong></div><br>';

$editId = ($canEdit && $action === 'edit') ? GETPOSTINT('rowid') : 0;
print '<table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('Customer').'</th><th>'.$langs->trans('Currency').'</th><th class="right">'.$langs->trans('NavOnlineCustomerEurPrice').'</th><th class="right">Eltérés az Export ártól</th><th>'.$langs->trans('Note').'</th><th>'.$langs->trans('DateModification').'</th><th></th></tr>';
$n = 0;
$soc = new Societe($db);
$res = $db->query('SELECT c.rowid, c.fk_soc, c.price_eur, c.note, c.tms FROM '.$P.'navonline_custprice c JOIN '.$P.'societe s ON s.rowid = c.fk_soc WHERE c.fk_product = '.$product->id.' AND c.entity = '.$entity.' ORDER BY s.nom');
while ($res && ($o = $db->fetch_object($res))) {
	$n++;
	$soc->fetch((int) $o->fk_soc);
	$cur = strtoupper((string) $soc->multicurrency_code);
	print '<tr class="oddeven"><td>'.$soc->getNomUrl(1).'</td><td>'.($cur === 'EUR' ? 'EUR' : '<span class="warning" title="Az euróár csak a vevő EUR pénznemű bizonylatain érvényes">'.dol_escape_htmltag($cur ?: '-').'</span>').'</td>';
	if ((int) $o->rowid === $editId) {
		print '<td colspan="5"><form method="POST" action="'.$self.'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="add"><input type="hidden" name="socid" value="'.((int) $o->fk_soc).'">';
		print '<input name="price_eur" class="flat width75 right" value="'.dol_escape_htmltag(price((float) $o->price_eur)).'" autofocus> EUR &nbsp; <input name="note" class="flat minwidth200" maxlength="255" value="'.dol_escape_htmltag((string) $o->note).'" placeholder="pl. 10 db felett, ajánlat 2026/12">';
		print ' <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Save').'"> <a class="button button-cancel smallpaddingimp" href="'.$self.'">'.$langs->trans('Cancel').'</a></form></td></tr>';
		continue;
	}
	$diff = $general > 0 ? ((float) $o->price_eur / $general - 1) * 100 : null;
	print '<td class="right nowraponall"><strong>'.price((float) $o->price_eur, 0, $langs, 1, -1, -1, 'EUR').'</strong></td>';
	print '<td class="right nowraponall">'.($diff === null ? '<span class="opacitymedium">-</span>' : ($diff > 0 ? '+' : '').price(round($diff, 1), 0, $langs, 1, 1, 1).'%').'</td>';
	print '<td>'.dol_escape_htmltag((string) $o->note).'</td><td>'.dol_print_date($db->jdate($o->tms), 'dayhour').'</td>';
	print '<td class="right nowraponall">'.($canEdit ? '<a class="editfielda paddingright" href="'.$self.'&action=edit&rowid='.((int) $o->rowid).'&token='.newToken().'">'.img_edit().'</a><a href="'.$self.'&action=delete&rowid='.((int) $o->rowid).'&token='.newToken().'">'.img_delete().'</a>' : '').'</td></tr>';
}
if (!$n) {
	print '<tr><td colspan="7"><span class="opacitymedium">Ehhez a termékhez nincs vevői euróár megadva.</span></td></tr>';
}
print '</table>';

if ($canEdit) {
	print '<br><form method="POST" action="'.$self.'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="add">';
	print '<table class="noborder centpercent"><tr class="liste_titre"><td colspan="4">Vevői euróár hozzáadása (ha a vevőnek már van, felülírja)</td></tr><tr class="oddeven">';
	print '<td>'.$langs->trans('Customer').': '.$form->select_company(0, 'socid', '(s.client:IN:1,2,3)', 'SelectThirdParty', 0, 0, array(), 0, 'minwidth300').'</td>';
	print '<td class="nowraponall">'.$langs->trans('NavOnlineCustomerEurPrice').': <input name="price_eur" class="flat width75 right"> EUR</td>';
	print '<td>'.$langs->trans('Note').': <input name="note" class="flat minwidth200" maxlength="255" placeholder="pl. 10 db felett, ajánlat 2026/12"></td>';
	print '<td class="right"><input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Add').'"></td></tr></table></form>';
}

print '</div>';
print dol_get_fiche_end();
llxFooter();
$db->close();
