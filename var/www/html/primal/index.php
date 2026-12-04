<?php
	//License GPLv3
	//Version 1.01.00
	//2026-12-04
	//The study list: one row per study received and destination sent to (a study not sent yet has one row).
	//Studies are limited to the receivers in the user's rec_sec ("ALL" for every receiver).
	session_start();
	header("Expires: Mon, 20 Dec 1998 01:00:00 GMT");
	header("Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT");
	header("Cache-Control: no-cache, must-revalidate");
	header("Pragma: no-cache");

if(!isset($_SESSION['active']) || $_SESSION['active'] != '1') {
	header("Location: login.php");
	exit();
}

foreach(array('obj', 'obj1', 'cached_query', 'HAVECONFIG', 'PRIDESTHIP', 'PRIDESTAEC', 'PRIDESTPORT', 'PRIDESTCDCR', 'PRITAG', 'PRIQRTAG', 'result') as $strKey) {
	unset($_SESSION[$strKey]);
}

if(isset($_POST['refresh'])) {
	$arrNext = array(0 => 10, 10 => 30, 30 => 300);
	$intNow = isset($_SESSION['refresh']) ? (int)$_SESSION['refresh'] : 0;
	$_SESSION['refresh'] = isset($arrNext[$intNow]) ? $arrNext[$intNow] : 0;
} elseif(!isset($_SESSION['refresh'])) {
	$_SESSION['refresh'] = 0;
}
if($_SESSION['refresh'] != 0) {
	//Reload the same page (relative, so the Host header isn't echoed back).
	header("Refresh: " . (int)$_SESSION['refresh'] . "; URL=index.php?" . http_build_query(array(
		'c' => isset($_GET['c']) ? (int)$_GET['c'] : 0, 'o' => isset($_GET['o']) ? (int)$_GET['o'] : 0, 'p' => isset($_GET['p']) ? (int)$_GET['p'] : 0)));
}

require_once('config.php');
require_once('functions.php');

function fH($strValue) {
	return htmlspecialchars((string)$strValue, ENT_QUOTES);
}
function fQ($strValue) {
	global $conn;
	return "'" . $conn->real_escape_string((string)$strValue) . "'";
}

//Filters: kept in the session until Clear.  A Query replaces all of them.
$arrFilters = array('input_pname', 'input_pid', 'input_accn', 'input_puid', 'input_startdt', 'input_enddt');
if(isset($_POST['submit'])) {
	foreach($arrFilters as $strKey) {
		$strValue = isset($_POST[$strKey]) ? trim((string)$_POST[$strKey]) : '';
		if(($strKey == 'input_startdt' || $strKey == 'input_enddt') && !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $strValue)) {
			$strValue = '';
		}
		if($strValue === '') {
			unset($_SESSION[$strKey]);
		} else {
			$_SESSION[$strKey] = substr($strValue, 0, 128);
		}
	}
}
if(isset($_POST['reset'])) {
	foreach($arrFilters as $strKey) {
		unset($_SESSION[$strKey]);
	}
}

//Sorting: c is the sort column, o=1 ascending (default descending).
$arrSortColumns = array(0 => 'r.tstartrec', 1 => 'a.pname', 2 => 'a.pid', 3 => 't.AccessionNum', 4 => 'a.dob', 5 => 'pmod',
	6 => 't.StudyDate', 7 => 'r.tendrec', 8 => 'r.rec_images', 9 => 's.tstartsend', 10 => 'r.senderAET');
$intSortColumn = (isset($_GET['c']) && ctype_digit((string)$_GET['c']) && isset($arrSortColumns[(int)$_GET['c']])) ? (int)$_GET['c'] : 0;
$intSortAsc = (isset($_GET['o']) && $_GET['o'] == '1') ? 1 : 0;

$intPageSize = (isset($_SESSION['page_size']) && ctype_digit((string)$_SESSION['page_size'])) ? (int)$_SESSION['page_size'] : 30;
if($intPageSize < 10 || $intPageSize > 100) {
	$intPageSize = 30;
}
$intPage = (isset($_GET['p']) && ctype_digit((string)$_GET['p'])) ? (int)$_GET['p'] : 0;

//Where: the user's receivers, then the filters.  A value with % is matched with LIKE.
$arrWhere = array();
$strRecSec = isset($_SESSION['rec_sec']) ? trim((string)$_SESSION['rec_sec']) : '';
if(strtoupper($strRecSec) != 'ALL') {
	$arrRecIDs = array();
	foreach(preg_split('/\s+/', $strRecSec, -1, PREG_SPLIT_NO_EMPTY) as $strID) {
		if(ctype_digit($strID)) {
			$arrRecIDs[] = (int)$strID;
		}
	}
	$arrWhere[] = count($arrRecIDs) > 0 ? 'r.rec_id IN (' . implode(',', array_unique($arrRecIDs)) . ')' : '1 = 0';
}
$arrMatch = array('input_pname' => 'a.pname', 'input_pid' => 'a.pid', 'input_accn' => 't.AccessionNum', 'input_puid' => 'r.puid');
foreach($arrMatch as $strKey => $strColumn) {
	if(!empty($_SESSION[$strKey])) {
		$arrWhere[] = $strColumn . (strpos($_SESSION[$strKey], '%') === false ? ' = ' : ' LIKE ') . fQ($_SESSION[$strKey]);
	}
}
if(!empty($_SESSION['input_startdt'])) {
	$arrWhere[] = 'r.tstartrec >= ' . fQ($_SESSION['input_startdt']);
}
if(!empty($_SESSION['input_enddt'])) {
	//The end date is the whole day.
	$arrWhere[] = 'r.tstartrec < DATE_ADD(' . fQ($_SESSION['input_enddt']) . ', INTERVAL 1 DAY)';
}
$strFrom = ' FROM receive AS r'
	. ' LEFT JOIN patient AS a ON a.id = r.upid'
	. ' LEFT JOIN study AS t ON t.ID = r.studyID'
	. ' LEFT JOIN process AS p ON p.puid = r.puid AND p.servername = r.servername'
	. ' LEFT JOIN send AS s ON s.puid = r.puid AND s.servername = r.servername'
	. (count($arrWhere) > 0 ? ' WHERE ' . implode(' AND ', $arrWhere) : '');

$intTotal = 0;
$result = $conn->query('SELECT COUNT(*) AS total' . $strFrom);
if($result && ($row = $result->fetch_assoc())) {
	$intTotal = (int)$row['total'];
}
$intPages = max(1, (int)ceil($intTotal / $intPageSize));
if($intPage >= $intPages) {
	$intPage = $intPages - 1;
}

$studies = array();
$strQuery = 'SELECT r.puid, r.tstartrec, r.tendrec, r.rec_images, r.rerror, r.senderAET, a.pname, a.pid, a.dob AS pdob,'
	. ' p.tstartproc, p.tendproc, p.perror, s.tdest, s.tstartsend, s.tendsend, s.timages, s.serror,'
	. ' t.AccessionNum AS paccn, t.StudyDate AS sdatetime,'
	. " (SELECT GROUP_CONCAT(DISTINCT e.Modality ORDER BY e.Modality SEPARATOR ' ') FROM series AS e WHERE e.puid = r.puid) AS pmod"
	. $strFrom
	. ' ORDER BY ' . $arrSortColumns[$intSortColumn] . ($intSortAsc ? ' ASC' : ' DESC') . ', r.puid, s.id'
	. ' LIMIT ' . ($intPage * $intPageSize) . ', ' . $intPageSize;
$result = $conn->query($strQuery);
if($result) {
	while($row = $result->fetch_assoc()) {
		$studies[] = $row;
	}
} else {
	$err_msg = 'The study list could not be read from the database.';
	error_log('PRIMAL index.php: ' . $conn->error);
}

//Columns: page_columns gives each one's name and default order; user_columns the user's own (Visible 1 hides it).
$ucolumns = array();
$result = $conn->query('SELECT id, name, dorder FROM page_columns ORDER BY id;');
while($result && ($row = $result->fetch_assoc())) {
	$ucolumns[(int)$row['id']] = array('name' => $row['name'], 'order' => (int)$row['dorder'], 'visible' => 0);
}
$result = $conn->query('SELECT * FROM user_columns WHERE user_id = ' . fQ(isset($_SESSION['loginid']) ? $_SESSION['loginid'] : '') . ';');
if($result && ($row = $result->fetch_assoc())) {
	foreach($ucolumns as $intID => $arrColumn) {
		if(isset($row['Column' . $intID . '_Visible'])) {
			$ucolumns[$intID]['visible'] = (int)$row['Column' . $intID . '_Visible'];
			$ucolumns[$intID]['order'] = (int)$row['Column' . $intID . '_Order'];
		}
	}
}
$arrShown = array();
foreach($ucolumns as $intID => $arrColumn) {
	if($arrColumn['visible'] == 0) {
		$arrShown[$intID] = $arrColumn['order'];
	}
}
asort($arrShown);

echo '<!DOCTYPE html>';
echo '<HTML lang="en">';
echo '<HEAD>';
echo '	<!-- Written by Will Yonker-->';
echo '	<TITLE>PRIMAL Web Interface</TITLE>';
echo '	<link rel="stylesheet" href="default.css">';
echo '</HEAD>';
echo '<BODY>';
Display_Header2();
echo '<br>';
echo '<form action="index.php?' . fH(http_build_query(array('c' => $intSortColumn, 'o' => $intSortAsc))) . '" method="post">';
if(isset($_SESSION['login_sec_level']) && $_SESSION['login_sec_level'] >= 250) {
	echo '<div id="setup"><a href="setup.php">Setup</a></div>';
}
echo '<button type="submit" name="refresh">Refresh ' . (int)$_SESSION['refresh'] . 's</button>';

echo '<table border="1">';
echo '<tr>';
foreach($arrShown as $intID => $intOrder) {
	Show_Header($intID, $intSortColumn, $intSortAsc, $intPage);
}
echo '</tr>';
foreach($studies as $arrStudy) {
	echo '<tr>';
	foreach($arrShown as $intID => $intOrder) {
		Show_Cell($intID, $arrStudy);
	}
	echo '</tr>';
}
echo '</table>';
echo '<div>' . $intTotal . ' row' . ($intTotal == 1 ? '' : 's') . '</div><br>';
echo '<button type="submit" name="reset">Clear</button>';
echo '<button type="submit" name="submit">Query</button>';
echo '<br><br>';
if($intPages > 1) {
	$fLink = function($intTo, $strText) use ($intSortColumn, $intSortAsc) {
		return '<a href="index.php?' . fH(http_build_query(array('c' => $intSortColumn, 'o' => $intSortAsc, 'p' => $intTo))) . '">' . $strText . '</a> ';
	};
	echo $fLink(0, 'First');
	if($intPage > 0) {
		echo $fLink($intPage - 1, '&lt;&lt;');
	}
	for($lc1 = max(0, $intPage - 3); $lc1 <= min($intPages - 1, $intPage + 3); $lc1++) {
		echo ($lc1 == $intPage) ? ' <b>' . ($lc1 + 1) . '</b> ' : $fLink($lc1, (string)($lc1 + 1));
	}
	if($intPage < $intPages - 1) {
		echo $fLink($intPage + 1, '&gt;&gt;');
	}
	echo $fLink($intPages - 1, 'Last');
}
if(isset($err_msg)) {
	echo '<div style="color:#FF0000;">' . fH($err_msg) . '</div><br>';
}
echo '</form>';
Display_Footer();
echo '</BODY>';
echo '</HTML>';

//A column heading: a link that sorts by it (ascending first, then descending), and its filter if it has one.
function Show_Header($intID, $intSortColumn, $intSortAsc, $intPage) {
	//Column id => array(heading, sort number or -1, filter field or '', filter type)
	$arrHeaders = array(
		1 => array('Start Receive', 0, 'dates', ''),
		2 => array('Patient Name', 1, 'input_pname', 'text'),
		3 => array('Patient ID', 2, 'input_pid', 'text'),
		4 => array('Accession #', 3, 'input_accn', 'text'),
		5 => array('DOB', 4, '', ''),
		6 => array('MOD', 5, '', ''),
		7 => array('Study Date', 6, '', ''),
		8 => array('End Receive', 7, '', ''),
		9 => array('#<br>images<br>rec', 8, '', ''),
		10 => array('Start Process Date', -1, '', ''),
		11 => array('End Process Date', -1, '', ''),
		12 => array('Destination', -1, '', ''),
		13 => array('Start Send Date', 9, '', ''),
		14 => array('End Send Date', -1, '', ''),
		15 => array('#<br>images<br>sent', -1, '', ''),
		16 => array('PRIMAL ID', -1, 'input_puid', 'text'),
		17 => array('Sender<br>AET', 10, '', ''));
	if(!isset($arrHeaders[$intID])) {
		return;
	}
	list($strTitle, $intSort, $strFilter, $strType) = $arrHeaders[$intID];
	echo '<th>';
	if($intSort >= 0) {
		$intNext = ($intSort == $intSortColumn && $intSortAsc == 1) ? 0 : 1;
		echo '<a href="index.php?' . fH(http_build_query(array('c' => $intSort, 'o' => $intNext, 'p' => $intPage))) . '">' . $strTitle . '</a>';
	} else {
		echo $strTitle;
	}
	if($strFilter == 'dates') {
		foreach(array('input_startdt', 'input_enddt') as $strKey) {
			echo '<br><input type="date" name="' . $strKey . '" value="' . fH(isset($_SESSION[$strKey]) ? $_SESSION[$strKey] : '') . '"/>';
		}
	} elseif($strFilter != '') {
		echo '<br><input type="' . $strType . '" name="' . $strFilter . '" value="' . fH(isset($_SESSION[$strFilter]) ? $_SESSION[$strFilter] : '') . '"/>';
	}
	echo '</th>';
}

//A cell: red when the step it belongs to (receive, process or send) failed.
function Show_Cell($intID, $arrStudy) {
	//Column id => array(field, error field)
	$arrCells = array(1 => array('tstartrec', 'rerror'), 2 => array('pname', ''), 3 => array('pid', ''), 4 => array('paccn', ''),
		5 => array('pdob', ''), 6 => array('pmod', ''), 7 => array('sdatetime', ''), 8 => array('tendrec', 'rerror'),
		9 => array('rec_images', 'rerror'), 10 => array('tstartproc', 'perror'), 11 => array('tendproc', 'perror'),
		12 => array('tdest', 'serror'), 13 => array('tstartsend', 'serror'), 14 => array('tendsend', 'serror'),
		15 => array('timages', 'serror'), 16 => array('puid', ''), 17 => array('senderAET', 'rerror'));
	if(!isset($arrCells[$intID])) {
		return;
	}
	list($strField, $strError) = $arrCells[$intID];
	$strValue = fH(isset($arrStudy[$strField]) ? $arrStudy[$strField] : '');
	if($intID == 2) {
		//The patient name opens the study (resend.php).
		$strText = ($strValue === '') ? '(no name)' : $strValue;
		$strValue = '<a href="resend.php?' . fH(http_build_query(array('p' => $arrStudy['puid']))) . '">' . $strText . '</a>';
	}
	if($strError != '' && !empty($arrStudy[$strError])) {
		echo '<td bgcolor="#FF0000"><font color="#FFFFFF">' . $strValue . '</font></td>';
	} else {
		echo '<td>' . $strValue . '</td>';
	}
}
?>
