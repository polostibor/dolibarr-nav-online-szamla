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
 * \file    htdocs/custom/webshopsync/lib/webshopsync.lib.php
 * \ingroup webshopsync
 * \brief   Webshop összekötő: shared helpers (settings, shared key file, state values, log).
 */

/** Shortest allowed time between two runs that change data (user's rule: nothing more often than every 5 minutes) */
const WEBSHOPSYNC_MIN_INTERVAL = 300;

/** Jobs of one run, in the order they run (see the plan, section 3) */
const WEBSHOPSYNC_JOBS = array('customers', 'orders', 'events', 'documents', 'stock', 'prices');

/**
 * Shop id of this Dolibarr (the tables carry it, so a second webshop can be added later).
 *
 * @return int
 */
function webshopsyncShopId()
{
	return max(1, getDolGlobalInt('WEBSHOPSYNC_SHOP_ID', 1));
}

/**
 * Path of the shared key file. It is filled in by hand by the user and is never shown, logged or committed.
 *
 * @return string
 */
function webshopsyncCredentialsPath()
{
	return dirname(__DIR__).'/config/credentials.php';
}

/**
 * Whether the shared key of the shop is set (the value itself is not returned).
 *
 * @param int $shop Shop id
 * @return bool
 */
function webshopsyncKeyIsSet($shop = 0)
{
	return webshopsyncGetKey($shop) !== '';
}

/**
 * Shared HMAC key of a shop, from config/credentials.php. Internal use only (signing): never print or log it.
 *
 * @param int $shop Shop id (0 = current)
 * @return string
 */
function webshopsyncGetKey($shop = 0)
{
	$shop = $shop > 0 ? (int) $shop : webshopsyncShopId();
	$path = webshopsyncCredentialsPath();
	if (!is_readable($path)) {
		return '';
	}
	$cfg = include $path;
	if (!is_array($cfg) || empty($cfg['shops'][$shop]['key']) || !is_string($cfg['shops'][$shop]['key'])) {
		return '';
	}
	return trim($cfg['shops'][$shop]['key']);
}

/**
 * Whether a job is switched on in the setup (all off by default).
 *
 * @param string $job Job name (WEBSHOPSYNC_JOBS)
 * @return bool
 */
function webshopsyncJobEnabled($job)
{
	return getDolGlobalInt('WEBSHOPSYNC_JOB_'.strtoupper($job)) > 0;
}

/**
 * Dry run: the run reads the shop and reports what it would do, but changes nothing on either side. On by default.
 *
 * @return bool
 */
function webshopsyncIsDryRun()
{
	return getDolGlobalString('WEBSHOPSYNC_DRY_RUN', '1') !== '0';
}

/**
 * Read a state value (cursor, last run time) of the current shop.
 *
 * @param DoliDB $db      Database handler
 * @param string $name    Name
 * @param string $default Default
 * @return string
 */
function webshopsyncGetState($db, $name, $default = '')
{
	global $conf;

	$sql = 'SELECT value FROM '.$db->prefix().'webshopsync_state WHERE entity = '.((int) $conf->entity).' AND shop = '.webshopsyncShopId();
	$sql .= " AND name = '".$db->escape($name)."'";
	$res = $db->query($sql);
	if ($res && ($o = $db->fetch_object($res))) {
		return (string) $o->value;
	}
	return $default;
}

/**
 * Write a state value of the current shop.
 *
 * @param DoliDB $db    Database handler
 * @param string $name  Name
 * @param string $value Value
 * @return bool
 */
function webshopsyncSetState($db, $name, $value)
{
	global $conf;

	$sql = 'INSERT INTO '.$db->prefix().'webshopsync_state (entity, shop, name, value) VALUES ('.((int) $conf->entity).', '.webshopsyncShopId();
	$sql .= ", '".$db->escape($name)."', '".$db->escape((string) $value)."') ON DUPLICATE KEY UPDATE value = VALUES(value)";
	return (bool) $db->query($sql);
}

/**
 * Write a log row (admin page "Napló").
 *
 * @param DoliDB      $db       Database handler
 * @param string      $job      Job name (run, health, orders, ...)
 * @param string      $level    info | warning | error
 * @param string      $message  Message (never a secret)
 * @param string      $runId    Run id
 * @param string|null $remoteId Remote id (e.g. webshop order id)
 * @param string|null $element  Dolibarr element
 * @param int|null    $fkObject Dolibarr object id
 * @return void
 */
function webshopsyncLog($db, $job, $level, $message, $runId = '', $remoteId = null, $element = null, $fkObject = null)
{
	global $conf;

	$level = in_array($level, array('info', 'warning', 'error'), true) ? $level : 'info';
	$sql = 'INSERT INTO '.$db->prefix().'webshopsync_log (entity, shop, run_id, job, level, remote_id, element, fk_object, message, datec) VALUES (';
	$sql .= ((int) $conf->entity).', '.webshopsyncShopId().', '.($runId !== '' ? "'".$db->escape($runId)."'" : 'NULL').", '".$db->escape($job)."', '".$level."', ";
	$sql .= ($remoteId !== null ? "'".$db->escape((string) $remoteId)."'" : 'NULL').', '.($element !== null ? "'".$db->escape($element)."'" : 'NULL').', ';
	$sql .= ($fkObject !== null ? (int) $fkObject : 'NULL').", '".$db->escape(dol_trunc((string) $message, 2000, 'right', 'UTF-8', 1))."', '".$db->idate(dol_now())."')";
	if (!$db->query($sql)) {
		dol_syslog('webshopsync log failed: '.$db->lasterror(), LOG_ERR);
	}
	dol_syslog('webshopsync '.$job.' '.$level.': '.$message, $level === 'error' ? LOG_ERR : ($level === 'warning' ? LOG_WARNING : LOG_INFO));
}

/**
 * Tabs of the admin pages.
 *
 * @return array<int,array<int,string>>
 */
function webshopsyncAdminPrepareHead()
{
	global $langs;

	$langs->load('webshopsync@webshopsync');
	$h = 0;
	$head = array();
	$head[$h][0] = dol_buildpath('/webshopsync/admin/setup.php', 1);
	$head[$h][1] = $langs->trans('Settings');
	$head[$h][2] = 'settings';
	$h++;
	$head[$h][0] = dol_buildpath('/webshopsync/admin/import.php', 1);
	$head[$h][1] = $langs->trans('WebshopSyncImportTab');
	$head[$h][2] = 'import';
	$h++;
	$head[$h][0] = dol_buildpath('/webshopsync/admin/log.php', 1);
	$head[$h][1] = $langs->trans('WebshopSyncLogTab');
	$head[$h][2] = 'log';
	$h++;

	return $head;
}
