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
 * \file    htdocs/custom/navonline/inventory_sheet.php
 * \ingroup navonline
 * \brief   Leltárív (inventory count sheet) of a Dolibarr inventory (Products > Inventory) as PDF, for the physical
 *          count (mennyiségi leltárfelvétel): by warehouse, product code, name, unit, counted quantity column (empty),
 *          remark; blank rows for items not on the list; signatures (counter, checker, person in charge, head of the
 *          inventory) and page numbers on every page.
 *          expected=1: with the recorded quantity (otherwise a blind sheet: the counter does not see it);
 *          counted=1: with the counted quantity and the difference (a closed / counted inventory, for the records);
 *          all=1: every line, also those with no recorded and no counted quantity.
 *          Lines: the inventory lines; a draft inventory has none yet - then the current stock of its warehouse
 *          (and product) is listed.
 */

$res = 0;
if (!$res && file_exists(__DIR__.'/../main.inc.php')) {
	$res = @include __DIR__.'/../main.inc.php';
}
if (!$res && file_exists(__DIR__.'/../../main.inc.php')) {
	$res = @include __DIR__.'/../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}
require_once DOL_DOCUMENT_ROOT.'/product/inventory/class/inventory.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/pdf.lib.php';
require_once __DIR__.'/lib/navonline.lib.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 * @var Societe $mysoc
 */

$langs->loadLangs(array('main', 'products', 'stocks'));
if (!isModEnabled('navonline') || !isModEnabled('stock')) {
	accessforbidden();
}
$canRead = getDolGlobalString('MAIN_USE_ADVANCED_PERMS') ? $user->hasRight('stock', 'inventory_advance', 'read') : $user->hasRight('stock', 'lire');
if (!$canRead) {
	accessforbidden();
}
$id = GETPOSTINT('id');
$withExpected = GETPOSTINT('expected') ? 1 : 0;
$withCounted = GETPOSTINT('counted') ? 1 : 0;
$all = GETPOSTINT('all') ? 1 : 0;
$inv = new Inventory($db);
if ($id <= 0 || $inv->fetch($id) <= 0 || !in_array((int) $inv->entity, explode(',', getEntity('inventory')), false)) {
	accessforbidden();
}
if ($withCounted) {
	$withExpected = 1;
}

// --- Lines: warehouse => rows
$p = $db->prefix();
$lines = array();
$res = $db->query('SELECT COUNT(*) AS n FROM '.$p.'inventorydet WHERE fk_inventory = '.((int) $inv->id));
$fromLines = $res && (int) $db->fetch_object($res)->n > 0;
if ($fromLines) {
	$sql = 'SELECT d.fk_warehouse, d.fk_product, d.batch, d.qty_stock AS expected, d.qty_view AS counted, p.ref, p.label, p.fk_unit';
	$sql .= ' FROM '.$p.'inventorydet d JOIN '.$p.'product p ON p.rowid = d.fk_product WHERE d.fk_inventory = '.((int) $inv->id);
} else {
	$sql = 'SELECT ps.fk_entrepot AS fk_warehouse, ps.fk_product, NULL AS batch, ps.reel AS expected, NULL AS counted, p.ref, p.label, p.fk_unit';
	$sql .= ' FROM '.$p.'product_stock ps JOIN '.$p.'product p ON p.rowid = ps.fk_product JOIN '.$p.'entrepot e ON e.rowid = ps.fk_entrepot';
	$sql .= ' WHERE e.entity IN ('.getEntity('stock').')';
	if ((int) $inv->fk_warehouse > 0) {
		$sql .= ' AND ps.fk_entrepot = '.((int) $inv->fk_warehouse);
	}
	if ((int) $inv->fk_product > 0) {
		$sql .= ' AND ps.fk_product = '.((int) $inv->fk_product);
	}
}
$sql .= ' ORDER BY p.ref';
$res = $db->query($sql);
$units = array();
while ($res && ($o = $db->fetch_object($res))) {
	$exp = (float) $o->expected;
	$cnt = $o->counted === null ? null : (float) $o->counted;
	if (!$all && abs($exp) < 0.0000001 && ($cnt === null || abs($cnt) < 0.0000001)) {
		continue;
	}
	$uk = (int) $o->fk_unit;
	if (!isset($units[$uk])) {
		$units[$uk] = 'db';
		if ($uk > 0) {
			$u = $db->fetch_object($db->query('SELECT short_label, code FROM '.$p.'c_units WHERE rowid = '.$uk));
			if ($u) {
				$hu = array('P' => 'db', 'PR' => 'pár', 'SET' => 'szett', 'L' => 'l', 'KG' => 'kg', 'G' => 'g', 'M' => 'm', 'M2' => 'm²', 'M3' => 'm³', 'H' => 'óra');
				$units[$uk] = $hu[$u->code] ?? ($u->short_label ?: $u->code);
			}
		}
	}
	$lines[(int) $o->fk_warehouse][] = array('ref' => (string) $o->ref, 'label' => (string) $o->label.($o->batch ? ' (tétel: '.$o->batch.')' : ''), 'unit' => $units[$uk], 'expected' => $exp, 'counted' => $cnt);
}
if (!$lines && (int) $inv->fk_warehouse > 0) {
	$lines[(int) $inv->fk_warehouse] = array();
}
$warehouses = array();
foreach (array_keys($lines) as $wid) {
	$o = $db->fetch_object($db->query('SELECT ref, lieu, address, zip, town FROM '.$p.'entrepot WHERE rowid = '.((int) $wid)));
	$warehouses[$wid] = $o ? trim($o->ref.($o->lieu && $o->lieu !== $o->ref ? ' – '.$o->lieu : '')) : '#'.$wid;
}

// --- PDF
$fmtQty = function ($q) {
	if ($q === null) {
		return '';
	}
	$t = number_format((float) $q, 3, ',', ' ');	// pieces without decimals, 1,5 / 0,25 kept
	return rtrim(rtrim($t, '0'), ',');
};
$pdf = pdf_getInstance('A4');
$pdf->SetAutoPageBreak(false, 0);
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(false);
$font = pdf_getPDFFont($langs);
$pdf->SetFont($font, '', 9);
$pdf->SetTitle('Leltárív '.$inv->ref);
$pdf->SetCreator('Dolibarr '.DOL_VERSION);
$pdf->SetAuthor($mysoc->name);
$pdf->SetMargins(10, 10, 10);
$W = 210;
$H = 297;
$ml = 10;
$mr = 10;
$cols = $withCounted
	? array('n' => array('Ssz.', 9, 'C'), 'ref' => array('Cikkszám', 26, 'L'), 'label' => array('Megnevezés', 63, 'L'), 'unit' => array('Mee.', 11, 'C'), 'expected' => array('Nyilvántartás szerint', 20, 'R'), 'counted' => array('Talált', 20, 'R'), 'diff' => array('Eltérés', 17, 'R'), 'note' => array('Megjegyzés', 24, 'L'))
	: ($withExpected
		? array('n' => array('Ssz.', 9, 'C'), 'ref' => array('Cikkszám', 26, 'L'), 'label' => array('Megnevezés', 70, 'L'), 'unit' => array('Mee.', 11, 'C'), 'expected' => array('Nyilvántartás szerint', 22, 'R'), 'counted' => array('Talált mennyiség', 24, 'R'), 'note' => array('Megjegyzés', 28, 'L'))
		: array('n' => array('Ssz.', 9, 'C'), 'ref' => array('Cikkszám', 28, 'L'), 'label' => array('Megnevezés', 82, 'L'), 'unit' => array('Mee.', 11, 'C'), 'counted' => array('Talált mennyiség', 28, 'R'), 'note' => array('Megjegyzés', 32, 'L'))
	);
$footTop = $H - 34;	// signatures + page number below this
$variant = $withCounted ? 'a felvett mennyiségekkel' : ($withExpected ? 'nyilvántartás szerinti mennyiséggel' : 'számláláshoz (vak leltár)');
$dateInv = $inv->date_inventory ? dol_print_date($inv->date_inventory, 'day', 'tzuserrel') : '';

$head = function ($wid, $first) use ($pdf, $font, $mysoc, $inv, $warehouses, $dateInv, $variant, $ml, $mr, $W, $conf, $langs) {
	$pdf->AddPage();
	$y = 10;
	// Company (left)
	navonlinePdfColor($pdf, 'text');
	$pdf->SetFont($font, 'B', 11);
	$pdf->SetXY($ml, $y);
	$pdf->MultiCell(90, 5, $mysoc->name, 0, 'L');
	$pdf->SetFont($font, '', 8);
	navonlinePdfColor($pdf, 'muted');
	$addr = trim($mysoc->zip.' '.$mysoc->town.', '.$mysoc->address, ' ,');
	$pdf->SetX($ml);
	$pdf->MultiCell(90, 4, $addr.($mysoc->idprof1 ? "\nAdószám: ".$mysoc->idprof1 : ''), 0, 'L');
	// Title and data (right)
	$x = $W - $mr - 100;
	$pdf->SetFont($font, 'B', 16);
	navonlinePdfColor($pdf, 'accent');
	$pdf->SetXY($x, $y);
	$pdf->MultiCell(100, 7, 'LELTÁRÍV', 0, 'R');
	$pdf->SetFont($font, '', 8);
	navonlinePdfColor($pdf, 'muted');
	$pdf->SetX($x);
	$pdf->MultiCell(100, 4, $variant, 0, 'R');
	$rows = array(
		'Leltár' => $inv->ref.($inv->title ? ' – '.$inv->title : ''),
		'Raktár' => $warehouses[$wid] ?? '',
		'Fordulónap' => $dateInv,
	);
	$yy = $pdf->GetY() + 1;
	foreach ($rows as $k => $v) {
		$pdf->SetFont($font, '', 8);
		navonlinePdfColor($pdf, 'muted');
		$pdf->SetXY($x, $yy);
		$pdf->Cell(28, 4.5, $k.':', 0, 0, 'R');
		$pdf->SetFont($font, 'B', 8.5);
		navonlinePdfColor($pdf, 'text');
		$pdf->MultiCell(72, 4.5, $v, 0, 'L');
		$yy = $pdf->GetY();
	}
	// Count data to fill in
	$pdf->SetFont($font, '', 8);
	navonlinePdfColor($pdf, 'muted');
	$pdf->SetXY($x, $yy);
	$pdf->Cell(28, 6, 'Felvétel ideje:', 0, 0, 'R');
	navonlinePdfThinLine($pdf);
	$pdf->Line($x + 30, $yy + 5, $W - $mr, $yy + 5);
	navonlinePdfLineReset($pdf);
	return max($pdf->GetY(), $yy + 7) + 4;
};
$tableHead = function ($y) use ($pdf, $font, $cols, $ml) {
	navonlinePdfColor($pdf, 'head', 'fill');
	navonlinePdfThinLine($pdf);
	$pdf->SetFont($font, 'B', 7.5);
	navonlinePdfColor($pdf, 'text');
	$x = $ml;
	foreach ($cols as $c) {
		$pdf->SetXY($x, $y);
		$pdf->MultiCell($c[1], 8, $c[0], 1, $c[2] === 'L' ? 'L' : 'C', true, 0, '', '', true, 0, false, true, 8, 'M');
		$x += $c[1];
	}
	navonlinePdfLineReset($pdf);
	return $y + 8;
};
$foot = function () use ($pdf, $font, $footTop, $ml, $mr, $W, $inv) {
	$w = ($W - $ml - $mr) / 4;
	$pdf->SetFont($font, '', 7.5);
	navonlinePdfColor($pdf, 'muted');
	foreach (array('Leltározó', 'Ellenőr', 'Anyagilag felelős (raktárkezelő)', 'Leltárvezető') as $i => $t) {
		$x = $ml + $i * $w;
		navonlinePdfThinLine($pdf);
		$pdf->Line($x + 3, $footTop + 14, $x + $w - 3, $footTop + 14);
		navonlinePdfLineReset($pdf);
		$pdf->SetXY($x, $footTop + 15);
		$pdf->MultiCell($w, 4, $t, 0, 'C');
		$pdf->SetXY($x, $footTop + 19);
		$pdf->MultiCell($w, 4, 'név, aláírás', 0, 'C');
	}
	$pdf->SetFont($font, '', 7);
	$pdf->SetXY($ml, $footTop + 26);
	$pdf->Cell(($W - $ml - $mr) / 2, 4, 'Leltárív – '.$inv->ref.' – készült: '.dol_print_date(dol_now(), 'dayhour', 'tzuserrel'), 0, 0, 'L');
	$pdf->Cell(($W - $ml - $mr) / 2, 4, $pdf->getAliasNumPage().' / '.$pdf->getAliasNbPages().'. oldal', 0, 0, 'R');
};
$row = function ($y, $vals, $h) use ($pdf, $font, $cols, $ml) {
	navonlinePdfThinLine($pdf);
	navonlinePdfColor($pdf, 'text');
	$x = $ml;
	foreach ($cols as $k => $c) {
		$pdf->SetFont($font, $k === 'ref' ? 'B' : '', 8);
		$pdf->SetXY($x, $y);
		$pdf->MultiCell($c[1], $h, (string) ($vals[$k] ?? ''), 1, $c[2], false, 0, '', '', true, 0, false, true, $h, 'M');
		$x += $c[1];
	}
	navonlinePdfLineReset($pdf);
};

$total = 0;
foreach ($lines as $wid => $list) {
	$y = $tableHead($head($wid, true));
	$n = 0;
	$blankLeft = null;	// blank rows for items found but not on the list, decided after the last listed item
	$queue = $list;
	while ($queue || $blankLeft === null || $blankLeft > 0) {
		if (!$queue && $blankLeft === null) {
			$fit = (int) floor(($footTop - 2 - 14 - $y) / 7);
			if ($fit < 4) {
				$foot();
				$y = $tableHead($head($wid, false));
				$fit = 8;
			}
			$blankLeft = min(8, $fit);
			continue;
		}
		if ($queue) {
			$l = array_shift($queue);
		} else {
			$l = null;
			$blankLeft--;
		}
		$pdf->SetFont($font, '', 8);
		$h = $l === null ? 7 : max(7, $pdf->getNumLines($l['label'], $cols['label'][1]) * 3.6 + 2);
		if ($y + $h > $footTop - 2) {
			$foot();
			$y = $tableHead($head($wid, false));
		}
		if ($l === null) {
			$row($y, array('n' => ''), $h);
		} else {
			$n++;
			$vals = array('n' => $n, 'ref' => $l['ref'], 'label' => $l['label'], 'unit' => $l['unit']);
			if (isset($cols['expected'])) {
				$vals['expected'] = $fmtQty($l['expected']);
			}
			if ($withCounted) {
				$vals['counted'] = $fmtQty($l['counted']);
				$vals['diff'] = $l['counted'] === null ? '' : $fmtQty($l['counted'] - $l['expected']);
			}
			$row($y, $vals, $h);
		}
		$y += $h;
	}
	$total += $n;
	// Closing statement
	if ($y + 12 > $footTop - 2) {
		$foot();
		$y = $head($wid, false);
	}
	$pdf->SetFont($font, '', 8);
	navonlinePdfColor($pdf, 'text');
	$pdf->SetXY($ml, $y + 3);
	$pdf->MultiCell($W - $ml - $mr, 4, 'A leltárív '.$n.' nyilvántartott tételt tartalmaz'.($all ? '' : ' (a nyilvántartás szerint nulla készletű tételek nélkül)').'. A listán nem szereplő, de megtalált tételeket az üres sorokba kell felvenni. Aláírásunkkal igazoljuk, hogy a felvett mennyiségek a valóságnak megfelelnek.', 0, 'L');
	$foot();
}
if (!$lines) {
	$head(0, true);
	$pdf->SetFont($font, '', 9);
	$pdf->SetXY($ml, 50);
	$pdf->MultiCell($W - $ml - $mr, 5, 'A leltárnak nincs sora, és nincs raktára sem.', 0, 'L');
	$foot();
}

$pdf->Output(dol_sanitizeFileName('leltariv_'.$inv->ref.'.pdf'), 'I');
