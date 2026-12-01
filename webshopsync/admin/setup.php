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
 * \file    htdocs/custom/webshopsync/admin/setup.php
 * \ingroup webshopsync
 * \brief   Webshop összekötő: settings, status, connection test, manual run.
 */

// Load Dolibarr environment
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

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formsetup.class.php';
require_once __DIR__.'/../lib/webshopsync.lib.php';
require_once __DIR__.'/../class/webshopsyncclient.class.php';
require_once __DIR__.'/../class/webshopsync.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('admin', 'webshopsync@webshopsync'));

if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');

$formSetup = new FormSetup($db);

$formSetup->newItem('WebshopSyncConnectionSection')->setAsTitle();
$item = $formSetup->newItem('WEBSHOPSYNC_SHOP_URL');
$item->helpText = $langs->transnoentities('WEBSHOPSYNC_SHOP_URL_Help');
$item->fieldAttr = array('placeholder' => 'https://alubox.test/module/dolisync/api', 'class' => 'minwidth500');
$item = $formSetup->newItem('WEBSHOPSYNC_CA_FILE');
$item->helpText = $langs->transnoentities('WEBSHOPSYNC_CA_FILE_Help');
$item->fieldAttr = array('placeholder' => 'C:/laragon/etc/ssl/laragon.crt', 'class' => 'minwidth400');
$item = $formSetup->newItem('WEBSHOPSYNC_TIMEOUT');
$item->helpText = $langs->transnoentities('WEBSHOPSYNC_TIMEOUT_Help');
$item->fieldAttr = array('placeholder' => '60');

$formSetup->newItem('WebshopSyncRunSection')->setAsTitle();
$item = $formSetup->newItem('WEBSHOPSYNC_DRY_RUN');
$item->setAsYesNo();
$item->helpText = $langs->transnoentities('WEBSHOPSYNC_DRY_RUN_Help');
foreach (WEBSHOPSYNC_JOBS as $job) {
	$item = $formSetup->newItem('WEBSHOPSYNC_JOB_'.strtoupper($job));
	$item->setAsYesNo();
	$item->helpText = $langs->transnoentities('WEBSHOPSYNC_JOB_'.strtoupper($job).'_Help');
}

/*
 * Actions
 */

include DOL_DOCUMENT_ROOT.'/core/actions_setmoduleoptions.inc.php';

if ($action == 'testconnection') {
	$client = new WebshopSyncClient();
	$h = $client->health();
	if ($h !== false) {
		setEventMessages($langs->trans('WebshopSyncHealthOk', dol_escape_htmltag((string) ($h['module_version'] ?? '?')), dol_escape_htmltag((string) ($h['ps_version'] ?? '?'))), null, 'mesgs');
	} else {
		setEventMessages($langs->trans('WebshopSyncHealthFailed'), array_map(function ($e) use ($langs) {
			return dol_escape_htmltag($langs->transnoentities($e));
		}, $client->errors), 'errors');
	}
}
if ($action == 'approveprice') {
	require_once __DIR__.'/../class/webshopsyncprices.class.php';
	$ref = GETPOST('ref', 'alphanohtml');
	$pr = new WebshopSyncPrices($db);
	if ($pr->approve($ref)) {
		setEventMessages($langs->trans('WebshopSyncPriceApproved', dol_escape_htmltag($ref)), null, 'mesgs');
	} else {
		setEventMessages($langs->trans('Error'), null, 'errors');
	}
}
if ($action == 'runnow') {
	$sync = new WebshopSync($db);
	$r = $sync->run(true);
	setEventMessages(dol_escape_htmltag($sync->output), null, $r > 0 ? 'mesgs' : ($r === 0 ? 'warnings' : 'errors'));
}

$action = 'edit';

/*
 * View
 */

$title = 'WebshopSyncSetup';
llxHeader('', $langs->trans($title), '', '', 0, 0, '', '', '', 'mod-webshopsync page-admin');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.img_picto($langs->trans("BackToModuleList"), 'back', 'class="pictofixedwidth"').'<span class="hideonsmartphone">'.$langs->trans("BackToModuleList").'</span></a>';
print load_fiche_titre($langs->trans($title), $linkback, 'title_setup');
print dol_get_fiche_head(webshopsyncAdminPrepareHead(), 'settings', $langs->trans($title), -1, 'globe');

// Status (read-only)
$fmt = function ($ts) use ($langs) {
	$ts = (int) $ts;
	return $ts > 0 ? dol_print_date($ts, 'dayhoursec') : '<span class="opacitymedium">'.$langs->trans('WebshopSyncNever').'</span>';
};
print load_fiche_titre($langs->trans('WebshopSyncStatus'), '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Parameter').'</td><td>'.$langs->trans('Value').'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('WebshopSyncKeyFile').'</td><td><code>config/credentials.php</code> ';
print webshopsyncKeyIsSet() ? img_picto('', 'tick', 'class="pictofixedwidth"').$langs->trans('WebshopSyncKeySet') : img_warning('', '', 'pictofixedwidth').$langs->trans('WebshopSyncKeyMissing');
print '</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('WebshopSyncMode').'</td><td>'.(webshopsyncIsDryRun() ? '<span class="badge badge-status4">'.$langs->trans('WebshopSyncDryRunBadge').'</span>' : '<span class="badge badge-status8">'.$langs->trans('WebshopSyncLiveBadge').'</span>').'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('WebshopSyncLastRun').'</td><td>'.$fmt(webshopsyncGetState($db, 'run_started')).'</td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('WebshopSyncLastOk').'</td><td>'.$fmt(webshopsyncGetState($db, 'run_ok')).'</td></tr>';
$cron = $db->query("SELECT status FROM ".$db->prefix()."cronjob WHERE label = 'WebshopSyncRun' AND entity IN (0, ".((int) $conf->entity).")");
$co = $cron ? $db->fetch_object($cron) : null;
print '<tr class="oddeven"><td>'.$langs->trans('WebshopSyncCronJob').'</td><td>'.($co ? ((int) $co->status === 1 ? $langs->trans('Enabled') : $langs->trans('Disabled')) : '?').' <span class="opacitymedium">('.$langs->trans('WebshopSyncCronHint').')</span></td></tr>';
print '</table>';
print '<div class="tabsAction">';
print '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?action=testconnection&token='.newToken().'">'.$langs->trans('WebshopSyncTestConnection').'</a>';
print '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?action=runnow&token='.newToken().'">'.$langs->trans('WebshopSyncRunNow').'</a>';
print '</div>';

// Price changes above 20% waiting for approval (Geizhals must be told in advance)
require_once __DIR__.'/../class/webshopsyncprices.class.php';
$waiting = (new WebshopSyncPrices($db))->waitingList();
if ($waiting) {
	print load_fiche_titre($langs->trans('WebshopSyncPriceWaiting'), '', '');
	print '<table class="noborder centpercent"><tr class="liste_titre"><td>'.$langs->trans('Ref').'</td><td>'.$langs->trans('Description').'</td><td></td></tr>';
	foreach ($waiting as $w) {
		print '<tr class="oddeven"><td>'.dol_escape_htmltag($w['ref']).'</td><td>'.dol_escape_htmltag($w['note']).'</td>';
		print '<td class="right"><a class="butAction small" href="'.$_SERVER['PHP_SELF'].'?action=approveprice&ref='.urlencode($w['ref']).'&token='.newToken().'">'.$langs->trans('WebshopSyncPriceApprove').'</a></td></tr>';
	}
	print '</table><br>';
}

print $formSetup->generateOutput(true);

print dol_get_fiche_end();
llxFooter();
$db->close();
