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
 * \file    htdocs/custom/navonline/product_custref.php
 * \ingroup navonline
 * \brief   "Vevői cikkszámok" tab of the product card: the customer's own item number of the product, per customer,
 *          without a price (the price stays the price level / export price). Printed on the customer's invoice and
 *          delivery note lines.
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

if ($canEdit && $action === 'add') {
	$socid = GETPOSTINT('socid');
	$ref = trim(GETPOST('ref_customer', 'alphanohtml'));
	if ($socid <= 0 || $ref === '') {
		setEventMessages('Válassz vevőt és add meg a vevői cikkszámot', null, 'errors');
	} else {
		$ok = $db->query('INSERT INTO '.$P.'navonline_custref (entity, fk_product, fk_soc, ref_customer, fk_user, datec) VALUES ('.$entity.', '.$product->id.', '.$socid.", '".$db->escape(dol_trunc($ref, 128, 'right', 'UTF-8', 1))."', ".((int) $user->id).", '".$db->idate(dol_now())."')"
			.' ON DUPLICATE KEY UPDATE ref_customer = VALUES(ref_customer), fk_user = VALUES(fk_user)');
		setEventMessages($ok ? 'Mentve' : $db->lasterror(), null, $ok ? 'mesgs' : 'errors');
	}
	header('Location: '.$self);
	exit;
}
if ($canEdit && $action === 'delete') {
	$db->query('DELETE FROM '.$P.'navonline_custref WHERE rowid = '.GETPOSTINT('rowid').' AND fk_product = '.$product->id.' AND entity = '.$entity);
	setEventMessages('Törölve', null, 'mesgs');
	header('Location: '.$self);
	exit;
}

$form = new Form($db);
llxHeader('', $product->ref.' - '.$langs->trans('NavOnlineCustomerRefTab'));
print dol_get_fiche_head(product_prepare_head($product), 'navonlinecustref', $langs->trans('Product'), -1, $product->picto);
dol_banner_tab($product, 'ref', '<a href="'.DOL_URL_ROOT.'/product/list.php?restore_lastsearch_values=1">'.$langs->trans('BackToList').'</a>', 1, 'ref');
print '<div class="fichecenter"><div class="underbanner clearboth"></div>';

print '<br><div class="opacitymedium">A vevő saját cikkszáma ehhez a termékhez. Az ennek a vevőnek kiállított számla és szállítólevél tételsorában a termék cikkszáma alatt jelenik meg („Vevői cikkszám: …”, angolul „Customer item no.”, németül „Kundenartikelnummer”). Az árat nem befolyásolja.</div><br>';

$editId = ($canEdit && $action === 'edit') ? GETPOSTINT('rowid') : 0;
print '<table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('Customer').'</th><th>'.$langs->trans('NavOnlineCustomerRef').'</th><th>'.$langs->trans('DateModification').'</th><th></th></tr>';
$n = 0;
$soc = new Societe($db);
$res = $db->query('SELECT c.rowid, c.fk_soc, c.ref_customer, c.tms FROM '.$P.'navonline_custref c JOIN '.$P.'societe s ON s.rowid = c.fk_soc WHERE c.fk_product = '.$product->id.' AND c.entity = '.$entity.' ORDER BY s.nom');
while ($res && ($o = $db->fetch_object($res))) {
	$n++;
	$soc->fetch((int) $o->fk_soc);
	print '<tr class="oddeven"><td>'.$soc->getNomUrl(1).'</td>';
	if ((int) $o->rowid === $editId) {
		print '<td colspan="3"><form method="POST" action="'.$self.'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="add"><input type="hidden" name="socid" value="'.((int) $o->fk_soc).'">';
		print '<input name="ref_customer" class="flat minwidth200" maxlength="128" value="'.dol_escape_htmltag($o->ref_customer).'" autofocus> <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Save').'"> <a class="button button-cancel smallpaddingimp" href="'.$self.'">'.$langs->trans('Cancel').'</a></form></td></tr>';
		continue;
	}
	print '<td>'.dol_escape_htmltag($o->ref_customer).'</td><td>'.dol_print_date($db->jdate($o->tms), 'dayhour').'</td>';
	print '<td class="right nowraponall">'.($canEdit ? '<a class="editfielda paddingright" href="'.$self.'&action=edit&rowid='.((int) $o->rowid).'&token='.newToken().'">'.img_edit().'</a><a href="'.$self.'&action=delete&rowid='.((int) $o->rowid).'&token='.newToken().'">'.img_delete().'</a>' : '').'</td></tr>';
}
if (!$n) {
	print '<tr><td colspan="4"><span class="opacitymedium">Ehhez a termékhez nincs vevői cikkszám megadva.</span></td></tr>';
}
print '</table>';

if ($canEdit) {
	print '<br><form method="POST" action="'.$self.'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="add">';
	print '<table class="noborder centpercent"><tr class="liste_titre"><td colspan="3">Vevői cikkszám hozzáadása (ha a vevőnek már van, felülírja)</td></tr><tr class="oddeven">';
	print '<td>'.$langs->trans('Customer').': '.$form->select_company(0, 'socid', '(s.client:IN:1,2,3)', 'SelectThirdParty', 0, 0, array(), 0, 'minwidth300').'</td>';
	print '<td>'.$langs->trans('NavOnlineCustomerRef').': <input name="ref_customer" class="flat minwidth200" maxlength="128"></td>';
	print '<td class="right"><input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Add').'"></td></tr></table></form>';
}

print '</div>';
print dol_get_fiche_end();
llxFooter();
$db->close();
