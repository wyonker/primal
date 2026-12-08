<?php
	//License GPLv3
	//Version 1.03.00
	//2026-12-08
	//The study list: one line per study and destination it was sent to (a study not sent yet has one line).
	//A study is a group of receives (receive.group_puid): a sender that sends each series of a study in its
	//own association makes one receive (PUID) per series, and prim_server puts those of one study that arrive
	//close together (config study_group_minutes) in one group.  index.php?g=<group> lists the group's receives
	//one by one, with every send of each.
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

require_once('config.php');
require_once('functions.php');
//The database must have the layout these pages are written for (else error.php says how to upgrade it).
Check_DB_Version();

//One group's receives (index.php?g=<group PUID>), or the study list.
$strGroupView = (isset($_GET['g']) && preg_match('/^[A-Za-z0-9._-]{1,32}$/', (string)$_GET['g'])) ? (string)$_GET['g'] : '';

//The page reloads itself every Refresh Delay seconds (the user's setting on the Options page; 0 turns it off).
//Default 10: a user with none set, or an AD user with no row in the user table.
$intRefresh = fRefreshDelay($conn, isset($_SESSION['loginid']) ? $_SESSION['loginid'] : '');
if($intRefresh > 0) {
	//Reload the same page (relative, so the Host header isn't echoed back).
	$arrReload = array('c' => isset($_GET['c']) ? (int)$_GET['c'] : 0, 'o' => isset($_GET['o']) ? (int)$_GET['o'] : 0, 'p' => isset($_GET['p']) ? (int)$_GET['p'] : 0);
	if($strGroupView !== '') {
		$arrReload = array('g' => $strGroupView);
	}
	header("Refresh: " . $intRefresh . "; URL=index.php?" . http_build_query($arrReload));
}

function fH($strValue) {
	return htmlspecialchars((string)$strValue, ENT_QUOTES);
}
function fQ($strValue) {
	global $conn;
	return "'" . $conn->real_escape_string((string)$strValue) . "'";
}
//A receive's group: its group_puid, or itself (a receive recorded before grouping, or not grouped).
define('GROUP_SQL', 'COALESCE(r.group_puid, r.puid)');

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

//Sorting: c is the sort column, o=1 ascending (default descending).  Each column's sort key for a group
//(the receives of one study): the first start, the last end, the total images, ...
$arrSortColumns = array(0 => 'MIN(r.tstartrec)', 1 => 'MIN(a.pname)', 2 => 'MIN(a.pid)', 3 => 'MIN(t.AccessionNum)', 4 => 'MIN(a.dob)',
	5 => "MIN((SELECT GROUP_CONCAT(DISTINCT e.Modality ORDER BY e.Modality SEPARATOR ' ') FROM series AS e WHERE e.puid = r.puid))",
	6 => 'MIN(t.StudyDate)', 7 => 'MAX(r.tendrec)', 8 => 'SUM(r.rec_images)',
	9 => 'MIN((SELECT MIN(s.tstartsend) FROM send AS s WHERE s.puid = r.puid AND s.servername = r.servername))',
	10 => 'MIN(r.senderAET)');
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
$studies = array();
$intTotal = 0;
$intPages = 1;
if($strGroupView !== '') {
	//One group's receives, oldest first, one line per receive and send (every send, resends included).
	$arrWhere[] = GROUP_SQL . ' = ' . fQ($strGroupView);
	$strQuery = 'SELECT r.puid, 1 AS parts, r.tstartrec, r.tendrec, r.rec_images, r.rerror, r.senderAET, a.pname, a.pid, a.dob AS pdob,'
		. ' p.tstartproc, p.tendproc, p.perror, s.tdest, s.tstartsend, s.tendsend, s.timages, s.serror,'
		. ' t.AccessionNum AS paccn, t.StudyDate AS sdatetime,'
		. " (SELECT GROUP_CONCAT(DISTINCT e.Modality ORDER BY e.Modality SEPARATOR ' ') FROM series AS e WHERE e.puid = r.puid) AS pmod"
		. ' FROM receive AS r'
		. ' LEFT JOIN patient AS a ON a.id = r.upid'
		. ' LEFT JOIN study AS t ON t.ID = r.studyID'
		. ' LEFT JOIN process AS p ON p.puid = r.puid AND p.servername = r.servername'
		. ' LEFT JOIN send AS s ON s.puid = r.puid AND s.servername = r.servername'
		. ' WHERE ' . implode(' AND ', $arrWhere)
		. ' ORDER BY r.tstartrec, r.id, s.id LIMIT 1000';
	$result = $conn->query($strQuery);
	if($result) {
		while($row = $result->fetch_assoc()) {
			$studies[] = $row;
		}
	} else {
		$err_msg = 'The study could not be read from the database.';
		error_log('PRIMAL index.php: ' . $conn->error);
	}
} else {
	$arrMatch = array('input_pname' => 'a.pname', 'input_pid' => 'a.pid', 'input_accn' => 't.AccessionNum');
	foreach($arrMatch as $strKey => $strColumn) {
		if(!empty($_SESSION[$strKey])) {
			$arrWhere[] = $strColumn . (strpos($_SESSION[$strKey], '%') === false ? ' = ' : ' LIKE ') . fQ($_SESSION[$strKey]);
		}
	}
	if(!empty($_SESSION['input_puid'])) {
		//A PRIMAL ID finds the whole study it is part of.
		$arrWhere[] = GROUP_SQL . ' IN (SELECT COALESCE(r2.group_puid, r2.puid) FROM receive AS r2 WHERE r2.puid'
			. (strpos($_SESSION['input_puid'], '%') === false ? ' = ' : ' LIKE ') . fQ($_SESSION['input_puid']) . ')';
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
		. (count($arrWhere) > 0 ? ' WHERE ' . implode(' AND ', $arrWhere) : '');

	//1. The studies (groups) on this page.
	$result = $conn->query('SELECT COUNT(DISTINCT ' . GROUP_SQL . ') AS total' . $strFrom);
	if($result && ($row = $result->fetch_assoc())) {
		$intTotal = (int)$row['total'];
	}
	$intPages = max(1, (int)ceil($intTotal / $intPageSize));
	if($intPage >= $intPages) {
		$intPage = $intPages - 1;
	}
	$arrGroups = array();
	$result = $conn->query('SELECT ' . GROUP_SQL . ' AS gpuid' . $strFrom . ' GROUP BY gpuid'
		. ' ORDER BY ' . $arrSortColumns[$intSortColumn] . ($intSortAsc ? ' ASC' : ' DESC') . ', MIN(r.tstartrec) DESC, gpuid'
		. ' LIMIT ' . ($intPage * $intPageSize) . ', ' . $intPageSize);
	if($result) {
		while($row = $result->fetch_assoc()) {
			$arrGroups[] = $row['gpuid'];
		}
	} else {
		$err_msg = 'The study list could not be read from the database.';
		error_log('PRIMAL index.php: ' . $conn->error);
	}

	if(count($arrGroups) > 0) {
		$strIn = GROUP_SQL . ' IN (' . implode(',', array_map('fQ', $arrGroups)) . ')';
		//2. Each study's receives and processing, all of its receives together.  An end is only shown when
		//every receive (or processing) has ended.
		$arrSummary = array();
		$result = $conn->query('SELECT ' . GROUP_SQL . ' AS gpuid, COUNT(*) AS parts, MIN(r.tstartrec) AS tstartrec,'
			. ' SUBSTRING_INDEX(GROUP_CONCAT(r.puid ORDER BY r.tstartrec, r.id), \',\', 1) AS puid,'
			. ' IF(SUM(r.tendrec IS NULL) > 0, NULL, MAX(r.tendrec)) AS tendrec, SUM(r.rec_images) AS rec_images, MAX(r.rerror) AS rerror,'
			. " GROUP_CONCAT(DISTINCT r.senderAET ORDER BY r.senderAET SEPARATOR ' ') AS senderAET,"
			. ' MIN(a.pname) AS pname, MIN(a.pid) AS pid, MIN(a.dob) AS pdob, MIN(t.AccessionNum) AS paccn, MIN(t.StudyDate) AS sdatetime,'
			. ' MIN(p.tstartproc) AS tstartproc, IF(COUNT(p.id) < COUNT(*) OR SUM(p.tendproc IS NULL) > 0, NULL, MAX(p.tendproc)) AS tendproc,'
			. ' MAX(p.perror) AS perror'
			. ' FROM receive AS r'
			. ' LEFT JOIN patient AS a ON a.id = r.upid'
			. ' LEFT JOIN study AS t ON t.ID = r.studyID'
			. ' LEFT JOIN process AS p ON p.puid = r.puid AND p.servername = r.servername'
			. ' WHERE ' . $strIn . ' GROUP BY gpuid');
		while($result && ($row = $result->fetch_assoc())) {
			$row['pmod'] = '';
			$arrSummary[$row['gpuid']] = $row;
		}
		$result = $conn->query('SELECT ' . GROUP_SQL . " AS gpuid, GROUP_CONCAT(DISTINCT e.Modality ORDER BY e.Modality SEPARATOR ' ') AS pmod"
			. ' FROM receive AS r JOIN series AS e ON e.puid = r.puid WHERE ' . $strIn . ' GROUP BY gpuid');
		while($result && ($row = $result->fetch_assoc())) {
			if(isset($arrSummary[$row['gpuid']])) {
				$arrSummary[$row['gpuid']]['pmod'] = $row['pmod'];
			}
		}
		//3. Each study's sends, one line per destination: each receive's latest send to it (a resend
		//replaces the send before it).  sparts receives were sent there, sdone of them without error.
		$arrSends = array();
		$result = $conn->query('SELECT ' . GROUP_SQL . ' AS gpuid, s.tdestnum, MIN(s.tdest) AS tdest, COUNT(*) AS sparts,'
			. ' SUM(s.complete = 1 AND s.serror = 0) AS sdone, MIN(s.tstartsend) AS tstartsend,'
			. ' IF(SUM(s.complete = 1) < COUNT(*), NULL, MAX(s.tendsend)) AS tendsend, SUM(s.timages) AS timages, MAX(s.serror) AS serror'
			. ' FROM receive AS r JOIN send AS s ON s.puid = r.puid AND s.servername = r.servername'
			. ' WHERE ' . $strIn
			. ' AND NOT EXISTS (SELECT 1 FROM send AS s2 WHERE s2.puid = s.puid AND s2.servername = s.servername AND s2.tdestnum <=> s.tdestnum AND s2.tdest = s.tdest AND s2.id > s.id)'
			. ' GROUP BY gpuid, s.tdestnum, s.tdest ORDER BY gpuid, MIN(s.id)');
		while($result && ($row = $result->fetch_assoc())) {
			$arrSends[$row['gpuid']][] = $row;
		}
		foreach($arrGroups as $strGroup) {
			if(!isset($arrSummary[$strGroup])) {
				continue;
			}
			if(empty($arrSends[$strGroup])) {
				$studies[] = $arrSummary[$strGroup];
			}
			else {
				foreach($arrSends[$strGroup] as $arrSend) {
					$studies[] = array_merge($arrSummary[$strGroup], $arrSend);
				}
			}
		}
	}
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
if($strGroupView !== '') {
	echo '<div><b>The receives of study ' . fH($strGroupView) . '</b>, one line for each receive and each of its sends.  <a href="index.php">Back to the study list</a></div><br>';
}

echo '<table border="1">';
echo '<tr>';
foreach($arrShown as $intID => $intOrder) {
	Show_Header($intID, $intSortColumn, $intSortAsc, $intPage, $strGroupView === '');
}
echo '</tr>';
foreach($studies as $arrStudy) {
	echo '<tr>';
	foreach($arrShown as $intID => $intOrder) {
		Show_Cell($intID, $arrStudy, $strGroupView === '');
	}
	echo '</tr>';
}
echo '</table>';
if($strGroupView !== '') {
	$intParts = count(array_unique(array_column($studies, 'puid')));
	echo '<div>' . $intParts . ' receive' . ($intParts == 1 ? '' : 's') . '</div><br>';
} else {
	echo '<div>' . $intTotal . ' stud' . ($intTotal == 1 ? 'y' : 'ies') . '</div><br>';
	echo '<button type="submit" name="reset">Clear</button>';
	echo '<button type="submit" name="submit">Query</button>';
	echo '<br><br>';
}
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
//A group's own page ($bList false) has neither.
function Show_Header($intID, $intSortColumn, $intSortAsc, $intPage, $bList) {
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
	if($intSort >= 0 && $bList) {
		$intNext = ($intSort == $intSortColumn && $intSortAsc == 1) ? 0 : 1;
		echo '<a href="index.php?' . fH(http_build_query(array('c' => $intSort, 'o' => $intNext, 'p' => $intPage))) . '">' . $strTitle . '</a>';
	} else {
		echo $strTitle;
	}
	if(!$bList) {
		$strFilter = '';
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

//A cell: red when the step it belongs to (receive, process or send) failed.  In the study list ($bList), a study
//received in several parts (receives) says so, and links to its own page, which lists them.
function Show_Cell($intID, $arrStudy, $bList) {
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
	$intParts = isset($arrStudy['parts']) ? (int)$arrStudy['parts'] : 1;
	//The study's first receive (puid) opens resend.php; the group (gpuid) opens the group's page.
	$strGroupLink = 'index.php?' . http_build_query(array('g' => isset($arrStudy['gpuid']) ? $arrStudy['gpuid'] : $arrStudy['puid']));
	if($intID == 2) {
		//The patient name opens the study: resend.php for one receive, the group's page for several.
		$strText = ($strValue === '') ? '(no name)' : $strValue;
		$strHref = ($bList && $intParts > 1) ? $strGroupLink : 'resend.php?' . http_build_query(array('p' => $arrStudy['puid']));
		$strValue = '<a href="' . fH($strHref) . '">' . $strText . '</a>';
	} elseif($bList && $intParts > 1 && ($intID == 9 || $intID == 16)) {
		$strValue .= '<br><small><a href="' . fH($strGroupLink) . '">' . $intParts . ' parts</a></small>';
	} elseif($bList && $intID == 15 && isset($arrStudy['sparts']) && ($intParts > 1 || (int)$arrStudy['sparts'] > 1)) {
		//Sent: how many of the parts sent to this destination are done.
		$strValue .= '<br><small>' . (int)$arrStudy['sdone'] . ' of ' . (int)$arrStudy['sparts'] . ' parts</small>';
	}
	if($strError != '' && !empty($arrStudy[$strError])) {
		echo '<td bgcolor="#FF0000"><font color="#FFFFFF">' . $strValue . '</font></td>';
	} else {
		echo '<td>' . $strValue . '</td>';
	}
}
?>
