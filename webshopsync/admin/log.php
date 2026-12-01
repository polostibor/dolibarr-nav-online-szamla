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
 * \file    htdocs/custom/webshopsync/admin/log.php
 * \ingroup webshopsync
 * \brief   Webshop összekötő: run and error log.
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

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('admin', 'webshopsync@webshopsync'));

if (!$user->admin && !$user->hasRight('webshopsync', 'sync', 'read')) {
	accessforbidden();
}

$level = GETPOST('level', 'aZ09');
$job = GETPOST('job', 'aZ09');
$limit = 200;

$title = 'WebshopSyncSetup';
llxHeader('', $langs->trans('WebshopSyncLogTab'), '', '', 0, 0, '', '', '', 'mod-webshopsync page-log');
print load_fiche_titre($langs->trans($title), '', 'title_setup');
print dol_get_fiche_head(webshopsyncAdminPrepareHead(), 'log', $langs->trans($title), -1, 'globe');

print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'">';
print $langs->trans('WebshopSyncLevel').': <select name="level" class="flat"><option value="">'.$langs->trans('All').'</option>';
foreach (array('info', 'warning', 'error') as $l) {
	print '<option value="'.$l.'"'.($level === $l ? ' selected' : '').'>'.$l.'</option>';
}
print '</select> ';
print $langs->trans('WebshopSyncJob').': <select name="job" class="flat"><option value="">'.$langs->trans('All').'</option>';
foreach (array_merge(array('run', 'health'), WEBSHOPSYNC_JOBS) as $j) {
	print '<option value="'.$j.'"'.($job === $j ? ' selected' : '').'>'.$j.'</option>';
}
print '</select> <input type="submit" class="button small" value="'.$langs->trans('Search').'"></form><br>';

$sql = 'SELECT rowid, run_id, job, level, remote_id, element, fk_object, message, datec FROM '.$db->prefix().'webshopsync_log';
$sql .= ' WHERE entity = '.((int) $conf->entity).' AND shop = '.webshopsyncShopId();
if ($level !== '') {
	$sql .= " AND level = '".$db->escape($level)."'";
}
if ($job !== '') {
	$sql .= " AND job = '".$db->escape($job)."'";
}
$sql .= ' ORDER BY rowid DESC LIMIT '.((int) $limit);
$resql = $db->query($sql);

print '<div class="div-table-responsive"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans('Date').'</td><td>'.$langs->trans('WebshopSyncJob').'</td><td>'.$langs->trans('WebshopSyncLevel').'</td><td>'.$langs->trans('WebshopSyncRemote').'</td><td>'.$langs->trans('Description').'</td><td>'.$langs->trans('WebshopSyncRunId').'</td></tr>';
$n = 0;
if ($resql) {
	while ($o = $db->fetch_object($resql)) {
		$n++;
		$badge = $o->level === 'error' ? 'badge-status8' : ($o->level === 'warning' ? 'badge-status1' : 'badge-status4');
		print '<tr class="oddeven"><td class="nowraponall">'.dol_print_date($db->jdate($o->datec), 'dayhoursec').'</td><td>'.dol_escape_htmltag($o->job).'</td>';
		print '<td><span class="badge '.$badge.'">'.dol_escape_htmltag($o->level).'</span></td><td>'.dol_escape_htmltag((string) $o->remote_id).'</td>';
		print '<td>'.dol_escape_htmltag((string) $o->message).'</td><td class="opacitymedium small">'.dol_escape_htmltag((string) $o->run_id).'</td></tr>';
	}
}
if (!$n) {
	print '<tr class="oddeven"><td colspan="6"><span class="opacitymedium">'.$langs->trans('None').'</span></td></tr>';
}
print '</table></div>';

print dol_get_fiche_end();
llxFooter();
$db->close();
