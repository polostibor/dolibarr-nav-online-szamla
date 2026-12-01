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
 * \file    htdocs/custom/webshopsync/admin/import.php
 * \ingroup webshopsync
 * \brief   Webshop összekötő: manual import of shop orders by id (e.g. the open December 2026 orders at the cutover).
 *
 * Preview (read only): the shop orders by id (dolisync orders?ids=), each with its plan (partner, lines, totals,
 * errors). Import: only the ticked, importable orders, after confirmation, with the run lock of the scheduled job;
 * the order is created even if placed before the cutover and is flagged as a manual import (a payment before the
 * cutover was invoiced in Naturasoft: its Dolibarr invoice stays a draft for the manual deposit deduction).
 */

$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once __DIR__.'/../lib/webshopsync.lib.php';
require_once __DIR__.'/../class/webshopsyncclient.class.php';
require_once __DIR__.'/../class/webshopsyncorders.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('admin', 'orders', 'webshopsync@webshopsync'));

if (!$user->admin && !$user->hasRight('webshopsync', 'sync', 'run')) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$idsRaw = GETPOST('ids', 'alphanohtml');
$ids = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;]+/', (string) $idsRaw)))));
$ids = array_slice($ids, 0, 20);
$selected = array_map('intval', (array) GETPOST('sel', 'array'));

$orders = new WebshopSyncOrders($db);
$client = new WebshopSyncClient();
$rows = array();
$errors = array();
$done = array();

/**
 * @param WebshopSyncClient $client Client
 * @param int[]             $ids    Shop order ids
 * @param string[]          $errors Errors (out)
 * @return array{orders:array<int,array<string,mixed>>,not_found:int[]}
 */
function webshopsyncFetchOrders($client, $ids, &$errors)
{
	if (!$ids) {
		return array('orders' => array(), 'not_found' => array());
	}
	$r = $client->request('GET', 'orders', array('ids' => implode(',', $ids)));
	if ($r === false) {
		$errors = array_merge($errors, $client->errors);
		return array('orders' => array(), 'not_found' => array());
	}
	return array('orders' => (array) ($r['orders'] ?? array()), 'not_found' => array_map('intval', (array) ($r['not_found'] ?? array())));
}

if ($action === 'import' && $selected) {
	if (!GETPOST('confirm', 'alpha')) {
		setEventMessages($langs->trans('WebshopSyncImportConfirmMissing'), null, 'errors');
		$action = 'preview';
	} else {
		// Same lock as the scheduled run: no import while a run is in progress
		$lock = 'webshopsync_run_'.((int) $conf->entity).'_'.webshopsyncShopId();
		$o = $db->getRow("SELECT GET_LOCK('".$db->escape($lock)."', 0) AS l");
		if (!$o || (int) $o->l !== 1) {
			setEventMessages($langs->trans('WebshopSyncLocked'), null, 'warnings');
		} else {
			$runId = 'manual-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
			$got = webshopsyncFetchOrders($client, $selected, $errors);
			$links = array();
			foreach ($got['orders'] as $ord) {
				$plan = $orders->plan($ord, true);
				if ($plan['status'] !== 'create') {
					$done[] = array('ref' => $ord['reference'], 'ok' => false, 'text' => $plan['status'] === 'already' ? $langs->trans('WebshopSyncAlreadyImported') : implode('; ', $plan['errors']));
					continue;
				}
				$fk = $orders->create($ord, $plan, $user, true);
				if ($fk > 0) {
					$ref = (string) $db->getRow('SELECT ref FROM '.$db->prefix().'commande WHERE rowid = '.((int) $fk))->ref;
					webshopsyncLog($db, 'orders', 'info', '[kézi] '.$ref.' ← '.$orders->summary($ord, $plan), $runId, (string) $ord['id_order'], 'commande', $fk);
					$links[] = array('id_order' => (int) $ord['id_order'], 'dolibarr_order' => $ref, 'dolibarr_status' => 'imported', 'message' => 'kézi átvétel');
					$done[] = array('ref' => $ord['reference'], 'ok' => true, 'text' => $ref, 'fk' => $fk);
				} else {
					webshopsyncLog($db, 'orders', 'error', '[kézi] '.$ord['reference'].': '.$orders->error, $runId, (string) $ord['id_order']);
					$done[] = array('ref' => $ord['reference'], 'ok' => false, 'text' => $orders->error);
				}
			}
			if ($links && getDolGlobalString('WEBSHOPSYNC_LINK_PUSH', '1') !== '0') {
				if ($client->request('POST', 'link', array(), array('links' => $links)) === false) {
					$errors = array_merge($errors, $client->errors);
				}
			}
			$db->query("SELECT RELEASE_LOCK('".$db->escape($lock)."')");
		}
	}
}

if ($action === 'preview' && $ids) {
	$got = webshopsyncFetchOrders($client, $ids, $errors);
	foreach ($got['orders'] as $ord) {
		$rows[] = array('o' => $ord, 'plan' => $orders->plan($ord, true));
	}
	foreach ($got['not_found'] as $nf) {
		$errors[] = $langs->trans('WebshopSyncOrderNotFound', $nf);
	}
}

/*
 * View
 */

$title = 'WebshopSyncSetup';
llxHeader('', $langs->trans('WebshopSyncImportTab'), '', '', 0, 0, '', '', '', 'mod-webshopsync page-import');
print load_fiche_titre($langs->trans($title), '', 'title_setup');
print dol_get_fiche_head(webshopsyncAdminPrepareHead(), 'import', $langs->trans($title), -1, 'globe');

print '<div class="opacitymedium">'.$langs->trans('WebshopSyncImportHelp', WebshopSyncOrders::cutoverDate()).'</div><br>';

foreach ($errors as $e) {
	print '<div class="error">'.dol_escape_htmltag($langs->transnoentities($e)).'</div>';
}

if ($done) {
	print '<table class="noborder centpercent"><tr class="liste_titre"><td>'.$langs->trans('WebshopSyncRemote').'</td><td>'.$langs->trans('Status').'</td><td>'.$langs->trans('Description').'</td></tr>';
	foreach ($done as $d) {
		$txt = dol_escape_htmltag($d['text']);
		if (!empty($d['fk'])) {
			$txt = '<a href="'.DOL_URL_ROOT.'/commande/card.php?id='.((int) $d['fk']).'">'.$txt.'</a>';
		}
		print '<tr class="oddeven"><td>'.dol_escape_htmltag($d['ref']).'</td><td>'.($d['ok'] ? img_picto('', 'tick').' '.$langs->trans('WebshopSyncImported') : img_warning().' '.$langs->trans('Error')).'</td><td>'.$txt.'</td></tr>';
	}
	print '</table><br>';
}

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="preview">';
print $langs->trans('WebshopSyncImportIds').': <input type="text" name="ids" class="minwidth300" value="'.dol_escape_htmltag(implode(', ', $ids)).'" placeholder="16, 20"> ';
print '<input type="submit" class="button" value="'.$langs->trans('WebshopSyncImportPreview').'"></form><br>';

if ($rows) {
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="import"><input type="hidden" name="ids" value="'.dol_escape_htmltag(implode(',', $ids)).'">';
	print '<div class="div-table-responsive"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><td></td><td>'.$langs->trans('WebshopSyncRemote').'</td><td>'.$langs->trans('Date').'</td><td>'.$langs->trans('Status').'</td><td>'.$langs->trans('Description').'</td></tr>';
	$any = false;
	foreach ($rows as $row) {
		$o = $row['o'];
		$plan = $row['plan'];
		$ok = $plan['status'] === 'create';
		$any = $any || $ok;
		// Shop state already closed (shipped, delivered, cancelled, refunded, payment error): most likely handled in
		// Naturasoft; importing it would ship and invoice it a second time. Not ticked by default, with a warning.
		$closed = in_array((int) ($o['current_state']['id'] ?? 0), array(4, 5, 6, 7, 8, 22), true);
		$st = array('create' => $langs->trans('WebshopSyncImportable'), 'already' => $langs->trans('WebshopSyncAlreadyImported'), 'error' => $langs->trans('Error'))[$plan['status']] ?? $plan['status'];
		print '<tr class="oddeven"><td>'.($ok ? '<input type="checkbox" name="sel[]" value="'.((int) $o['id_order']).'"'.($closed ? '' : ' checked').'>' : '').'</td>';
		print '<td class="nowraponall">'.dol_escape_htmltag($o['reference']).' <span class="opacitymedium">(#'.((int) $o['id_order']).')</span><br><span class="opacitymedium small">'.dol_escape_htmltag((string) ($o['current_state']['name'] ?? '')).'</span></td>';
		print '<td class="nowraponall">'.dol_escape_htmltag(substr((string) $o['date_add'], 0, 16)).'</td>';
		print '<td>'.($ok ? img_picto('', 'tick').' ' : ($plan['status'] === 'error' ? img_warning().' ' : '')).dol_escape_htmltag($st).'</td>';
		print '<td>'.($ok && $closed ? '<span class="warning">'.img_warning().' '.$langs->trans('WebshopSyncImportClosedWarning').'</span><br>' : '').dol_escape_htmltag($orders->summary($o, $plan)).'</td></tr>';
	}
	print '</table></div>';
	if ($any) {
		print '<br><label><input type="checkbox" name="confirm" value="1"> '.$langs->trans('WebshopSyncImportConfirm').'</label><br><br>';
		print '<input type="submit" class="button" value="'.$langs->trans('WebshopSyncImportDo').'">';
	}
	print '</form>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();
