<?php
	//License GPLv3
	//Version 1.04.07
	//2026-12-23
	//The study list: one line per study and destination it was sent to (a study not sent yet has one line).
	//A study is a group of receives (receive.group_puid): a sender that sends each series of a study in its
	//own association makes one receive (PUID) per series, and prim_server puts those of one study that arrive
	//close together (config study_group_minutes) in one group.  index.php?g=<group> lists the group's receives
	//one by one, with every send of each.
	//Studies are limited to the receivers in the user's rec_sec (Receiver Access on Edit User).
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
//Default 10: a user with none set, or an AD user with no row in the user table.  The reload is done by a
//script at the end of the page, which waits while the search pop-up is open.
$intRefresh = fRefreshDelay($conn, isset($_SESSION['loginid']) ? $_SESSION['loginid'] : '');
//Reload the same page (relative, so the Host header isn't echoed back).
$arrReload = array('c' => isset($_GET['c']) ? (int)$_GET['c'] : 0, 'o' => isset($_GET['o']) ? (int)$_GET['o'] : 0, 'p' => isset($_GET['p']) ? (int)$_GET['p'] : 0);
if($strGroupView !== '') {
	$arrReload = array('g' => $strGroupView);
}
//auto=1: an automatic reload, which doesn't count as activity for the logout timeout (functions.php).
$arrReload['auto'] = 1;
$strReloadUrl = 'index.php?' . http_build_query($arrReload);
if($strGroupView !== '' && ($_GET['auto'] ?? '') !== '1') {
	fAuditView('case_view', $strGroupView);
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

//The search: what can be searched.  Each field is a column of a receive (r2) and its patient (a2) and study
//(t2), or of one of its series (e2), images (i2) or sends (s2):  key => array(label, SQL, table, kind).
//The DICOM tags are the ones prim_server stores in the database when it receives a study.
function fSearchFields() {
	return array(
		'Study list' => array(
			'pname' => array('Patient Name', 'a2.pname', '', 'text'),
			'pid' => array('Patient ID', 'a2.pid', '', 'text'),
			'accn' => array('Accession #', 't2.AccessionNum', '', 'text'),
			'dob' => array('DOB', 'a2.dob', '', 'date'),
			'modality' => array('MOD (Modality)', 'e2.Modality', 'e', 'text'),
			'studydate' => array('Study Date', 't2.StudyDate', '', 'date'),
			'startrec' => array('Start Receive', 'r2.tstartrec', '', 'date'),
			'endrec' => array('End Receive', 'r2.tendrec', '', 'date'),
			'startproc' => array('Start Process', 'p2.tstartproc', 'p', 'date'),
			'dest' => array('Destination', 's2.tdest', 's', 'text'),
			'startsend' => array('Start Send', 's2.tstartsend', 's', 'date'),
			'puid' => array('PRIMAL ID', 'r2.puid', '', 'text'),
			'sender' => array('Sender AET', 'r2.senderAET', '', 'text'),
			'calling' => array('Calling AET', 'r2.callingAET', '', 'text')),
		'DICOM tags' => array(
			'studydesc' => array('(0008,1030) Study Description', 't2.StudyDesc', '', 'text'),
			'siuid' => array('(0020,000D) Study Instance UID', 'r2.SIUID', '', 'text'),
			'seriesdesc' => array('(0008,103E) Series Description', 'e2.SeriesDesc', 'e', 'text'),
			'seriuid' => array('(0020,000E) Series Instance UID', 'e2.SERIUID', 'e', 'text'),
			'sopiuid' => array('(0008,0018) SOP Instance UID', 'i2.SOPIUID', 'i', 'text'),
			'tsuid' => array('(0002,0010) Transfer Syntax UID', 'i2.TransferSyntaxUID', 'i', 'text')));
}
function fSearchField($strKey) {
	foreach(fSearchFields() as $arrGroup) {
		if(isset($arrGroup[$strKey])) {
			return $arrGroup[$strKey];
		}
	}
	return null;
}
//The search boxes, in the Search pop-up under the study list (Show_Search): Patient Name, Patient ID,
//Accession #, and "Any field" searches: a field picked from a list
//(fSearchFields) and a value.  Each Any field search is kept (input_any, up to 10) and shown as its own line
//with the field's name, under which a new Any field line adds another; emptying a line's box takes it away.
//They are kept in the session until Clear; Search replaces them all.  After either the page is loaded again
//(GET), so its reload
//doesn't post them again.  A text box must match the whole value (not case-sensitive), unless it has a * or %,
//which stands for any text (DOE* finds DOE^JANE); a date matches the whole day.
$arrSearchBoxes = array('input_pname' => 'pname', 'input_pid' => 'pid', 'input_accn' => 'accn');
$arrSearchKeys = array_keys($arrSearchBoxes);
unset($_SESSION['search'], $_SESSION['input_field'], $_SESSION['input_value'], $_SESSION['input_puid'], $_SESSION['input_startdt'], $_SESSION['input_enddt']);   //Earlier versions of the search.
//An Any field search, array(field key, value, to), checked: array(key, field, value, to), or null.  A text
//field has a value and no "to".  A date field has two dates (yyyy-mm-dd): the first alone is that day, both
//are a range (the days between them, and both of them), the "to" alone is that day or before.
function fAnyLine($arrAny) {
	if(!is_array($arrAny) || count($arrAny) < 2) {
		return null;
	}
	$strKey = (string)$arrAny[0];
	$strValue = trim((string)$arrAny[1]);
	$strTo = trim((string)($arrAny[2] ?? ''));
	$arrField = fSearchField($strKey);
	if($arrField === null) {
		return null;
	}
	if($arrField[3] != 'date') {
		return $strValue === '' ? null : array($strKey, $arrField, $strValue, '');
	}
	foreach(array($strValue, $strTo) as $strDate) {
		if($strDate !== '' && !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $strDate)) {
			return null;
		}
	}
	if($strValue === '' && $strTo === '') {
		return null;
	}
	if($strValue !== '' && $strTo !== '' && $strTo < $strValue) {
		list($strValue, $strTo) = array($strTo, $strValue);   //The dates the wrong way round.
	}
	return array($strKey, $arrField, $strValue, $strTo);
}
//An Any field search as a search line for fSearchWhere.
function fAnySearchLine($arrLine) {
	list($strKey, $arrField, $strValue, $strTo) = $arrLine;
	if($arrField[3] != 'date') {
		return array($strKey, fTextOp($strValue), $strValue);
	}
	if($strTo === '') {
		return array($strKey, 'on', $strValue);
	}
	return $strValue === '' ? array($strKey, 'before', $strTo) : array($strKey, 'range', $strValue . '|' . $strTo);
}
//An Any field search in words.
function fAnyText($arrLine) {
	list($strKey, $arrField, $strValue, $strTo) = $arrLine;
	$strText = '<b>' . fH($arrField[0]) . '</b> ';
	if($arrField[3] != 'date') {
		return $strText . 'is "' . fH($strValue) . '"';
	}
	if($strTo === '') {
		return $strText . 'on ' . fH($strValue);
	}
	return $strText . ($strValue === '' ? 'on or before ' . fH($strTo) : 'from ' . fH($strValue) . ' to ' . fH($strTo));
}
if(isset($_POST['submit']) || isset($_POST['reset'])) {
	foreach($arrSearchKeys as $strKey) {
		$strValue = isset($_POST['submit'], $_POST[$strKey]) ? trim((string)$_POST[$strKey]) : '';
		if($strValue === '') {
			unset($_SESSION[$strKey]);
		} else {
			$_SESSION[$strKey] = substr($strValue, 0, 128);
		}
	}
	//The Any field lines, in order: the ones kept from before, then the new one.
	$arrAny = array();
	if(isset($_POST['submit'], $_POST['any_field'], $_POST['any_value']) && is_array($_POST['any_field']) && is_array($_POST['any_value'])) {
		foreach($_POST['any_field'] as $intIndex => $strField) {
			$strField = (string)$strField;
			$strValue = substr(trim((string)($_POST['any_value'][$intIndex] ?? '')), 0, 128);
			$strTo = substr(trim((string)($_POST['any_value2'][$intIndex] ?? '')), 0, 10);
			$arrLine = fAnyLine(array($strField, $strValue, $strTo));
			if($arrLine !== null && count($arrAny) < 10) {
				$arrAny[] = array($arrLine[0], $arrLine[2], $arrLine[3]);
			}
		}
	}
	if(count($arrAny) > 0) {
		$_SESSION['input_any'] = $arrAny;
	} else {
		unset($_SESSION['input_any']);
	}
	//After Search in the pop-up, s=1 opens it again (Show_Search), so the results can be searched further.
	$arrBack = array('c' => isset($_GET['c']) ? (int)$_GET['c'] : 0, 'o' => isset($_GET['o']) ? (int)$_GET['o'] : 0);
	if(isset($_POST['submit'])) {
		$arrBack['s'] = 1;
		//The audit log: what was searched for.
		$arrSaid = array();
		foreach($arrSearchBoxes as $strKey => $strField) {
			if(!empty($_SESSION[$strKey])) {
				$arrSaid[] = fSearchField($strField)[0] . ' "' . $_SESSION[$strKey] . '"';
			}
		}
		foreach($arrAny as $arrOne) {
			$arrLine = fAnyLine($arrOne);
			$arrSaid[] = $arrLine[1][0] . ' "' . $arrLine[2] . ($arrLine[3] !== '' ? '" to "' . $arrLine[3] : '') . '"';
		}
		if(count($arrSaid) > 0) {
			fAudit('search', '', implode(', ', $arrSaid));
		}
	}
	header('Location: index.php?' . http_build_query($arrBack));
	exit();
}
//A text box: the whole value, or a pattern if it has a * or %.
function fTextOp($strValue) {
	return strpbrk($strValue, '*%') === false ? 'equals' : 'like';
}
//The boxes as search lines (field, operator, value) for fSearchWhere.
$arrSearch = array();
foreach($arrSearchBoxes as $strKey => $strField) {
	if(!empty($_SESSION[$strKey])) {
		$arrSearch[] = array($strField, fTextOp($_SESSION[$strKey]), $_SESSION[$strKey]);
	}
}
$arrAnySearch = (isset($_SESSION['input_any']) && is_array($_SESSION['input_any'])) ? $_SESSION['input_any'] : array();
foreach($arrAnySearch as $arrAny) {
	$arrLine = fAnyLine($arrAny);
	if($arrLine !== null) {
		$arrSearch[] = fAnySearchLine($arrLine);
	}
}

//One search line, as SQL that finds the studies (groups) that match it.  "does not contain" and "is not"
//list the studies with no receive, series, image or send that contains or is the value.  The joins are LEFT
//JOINs so that "is empty" also finds a study with no series, image or send at all.
function fSearchWhere($arrLine) {
	list($strKey, $strOp, $strValue) = $arrLine;
	$arrField = fSearchField($strKey);
	if($arrField === null) {
		return '';
	}
	list($strLabel, $strExpr, $strTable, $strKind) = $arrField;
	$bNot = ($strOp == '!contains' || $strOp == '!equals');
	$strLike = addcslashes($strValue, '\\%_');
	switch($strOp) {
		case 'contains': case '!contains': $strCond = $strExpr . ' LIKE ' . fQ('%' . $strLike . '%'); break;
		case 'equals': case '!equals': $strCond = $strExpr . ' = ' . fQ($strValue); break;
		case 'like': $strCond = $strExpr . ' LIKE ' . fQ(str_replace('*', '%', addcslashes($strValue, '\_'))); break;
		case 'begins': $strCond = $strExpr . ' LIKE ' . fQ($strLike . '%'); break;
		case 'ends': $strCond = $strExpr . ' LIKE ' . fQ('%' . $strLike); break;
		case 'empty': $strCond = '(' . $strExpr . ' IS NULL OR ' . $strExpr . ' = \'\')'; break;
		case 'range':
			list($strFrom, $strTo) = explode('|', $strValue, 2);
			$strCond = $strExpr . ' >= ' . fQ($strFrom) . ' AND ' . $strExpr . ' < DATE_ADD(' . fQ($strTo) . ', INTERVAL 1 DAY)';
			break;
		case 'on': $strCond = $strExpr . ' >= ' . fQ($strValue) . ' AND ' . $strExpr . ' < DATE_ADD(' . fQ($strValue) . ', INTERVAL 1 DAY)'; break;
		case 'after': $strCond = $strExpr . ' >= ' . fQ($strValue); break;
		case 'before': $strCond = $strExpr . ' < DATE_ADD(' . fQ($strValue) . ', INTERVAL 1 DAY)'; break;
		default: return '';
	}
	$arrJoins = array(
		'' => ' LEFT JOIN patient AS a2 ON a2.id = r2.upid LEFT JOIN study AS t2 ON t2.ID = r2.studyID',
		'e' => ' LEFT JOIN series AS e2 ON e2.puid = r2.puid',
		'i' => ' LEFT JOIN image AS i2 ON i2.puid = r2.puid AND i2.servername = r2.servername',
		'p' => ' LEFT JOIN process AS p2 ON p2.puid = r2.puid AND p2.servername = r2.servername',
		's' => ' LEFT JOIN send AS s2 ON s2.puid = r2.puid AND s2.servername = r2.servername');
	return GROUP_SQL . ($bNot ? ' NOT IN ' : ' IN ') . '(SELECT COALESCE(r2.group_puid, r2.puid) FROM receive AS r2'
		. $arrJoins[$strTable] . ' WHERE ' . $strCond . ')';
}

//The MOD column shows a receive's main modality: the one with the most images (series.SeriesNumImg), the first
//alphabetically on a tie, with a + after it when the study has others too (all of them are on the study's page).
define('MAIN_MOD_SQL', "(SELECT e.Modality FROM series AS e WHERE e.puid = r.puid AND e.Modality <> ''"
	. ' GROUP BY e.Modality ORDER BY SUM(e.SeriesNumImg) DESC, e.Modality LIMIT 1)');
//The main modality, from modality => images; a + when there are others.
function fMainModality($arrCounts) {
	$arrCounts = array_filter($arrCounts, function($strMod) { return $strMod !== ''; }, ARRAY_FILTER_USE_KEY);
	if(count($arrCounts) == 0) {
		return '';
	}
	uksort($arrCounts, function($strA, $strB) use ($arrCounts) {
		return ($arrCounts[$strB] <=> $arrCounts[$strA]) ?: strcmp($strA, $strB);
	});
	return array_key_first($arrCounts) . (count($arrCounts) > 1 ? '+' : '');
}

//Sorting: c is the sort column, o=1 ascending (default descending).  Each column's sort key for a group
//(the receives of one study): the first start, the last end, the total images, ...
$arrSortColumns = array(0 => 'MIN(r.tstartrec)', 1 => 'MIN(a.pname)', 2 => 'MIN(a.pid)', 3 => 'MIN(t.AccessionNum)', 4 => 'MIN(a.dob)',
	5 => 'MIN(' . MAIN_MOD_SQL . ')',
	6 => 'MIN(t.StudyDate)', 7 => 'MAX(r.tendrec)', 8 => 'SUM(r.rec_images)',
	9 => 'MIN((SELECT MIN(s.tstartsend) FROM send AS s WHERE s.puid = r.puid AND s.servername = r.servername))',
	10 => 'MIN(r.senderAET)');
$intSortColumn = (isset($_GET['c']) && ctype_digit((string)$_GET['c']) && isset($arrSortColumns[(int)$_GET['c']])) ? (int)$_GET['c'] : 0;
$intSortAsc = (isset($_GET['o']) && $_GET['o'] == '1') ? 1 : 0;

$intPageSize = fPageSize($_SESSION['page_size'] ?? '');
$intPage = (isset($_GET['p']) && ctype_digit((string)$_GET['p'])) ? (int)$_GET['p'] : 0;

//Where: the user's receivers, then the filters.  A value with % is matched with LIKE.
$arrWhere = array(fReceiverWhere('r.rec_id'));
$studies = array();
$intTotal = 0;
$intPages = 1;
if($strGroupView !== '') {
	//One group's receives, oldest first, one line per receive and send (every send, resends included).
	$arrWhere[] = GROUP_SQL . ' = ' . fQ($strGroupView);
	$strQuery = 'SELECT r.puid, r.rec_id, 1 AS parts, r.tstartrec, r.tendrec, r.rec_images, r.rerror, r.senderAET, r.reprocess_of, a.pname, a.pid, a.dob AS pdob,'
		. ' p.tstartproc, p.tendproc, p.perror, s.tdest, s.tstartsend, s.tendsend, s.timages, s.serror,'
		. ' t.AccessionNum AS paccn, t.StudyDate AS sdatetime,'
		. ' ' . MAIN_MOD_SQL . " AS pmod, (SELECT COUNT(DISTINCT e.Modality) FROM series AS e WHERE e.puid = r.puid AND e.Modality <> '') AS pmods"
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
			if((int)$row['pmods'] > 1) {
				$row['pmod'] .= '+';
			}
			$studies[] = $row;
		}
	} else {
		$err_msg = 'The study could not be read from the database.';
		error_log('PRIMAL index.php: ' . $conn->error);
	}
} else {
	//The search: each line finds whole studies, so the lines may match different parts of a study (one
	//part's series, another's sender).
	foreach($arrSearch as $arrLine) {
		$strWhere = fSearchWhere($arrLine);
		if($strWhere !== '') {
			$arrWhere[] = $strWhere;
		}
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
			. ' SUBSTRING_INDEX(GROUP_CONCAT(r.rec_id ORDER BY r.tstartrec, r.id), \',\', 1) AS rec_id,'
			. ' IF(SUM(r.tendrec IS NULL) > 0, NULL, MAX(r.tendrec)) AS tendrec, SUM(r.rec_images) AS rec_images, MAX(r.rerror) AS rerror,'
			. " GROUP_CONCAT(DISTINCT r.senderAET ORDER BY r.senderAET SEPARATOR ' ') AS senderAET,"
			. ' MIN(a.pname) AS pname, MIN(a.pid) AS pid, MIN(a.dob) AS pdob, MIN(t.AccessionNum) AS paccn, MIN(t.StudyDate) AS sdatetime,'
			. ' MIN(p.tstartproc) AS tstartproc, IF(COUNT(p.id) < COUNT(*) OR SUM(p.tendproc IS NULL) > 0, NULL, MAX(p.tendproc)) AS tendproc,'
			. ' MAX(p.perror) AS perror, MAX(r.reprocess_of) AS reprocess_of'
			. ' FROM receive AS r'
			. ' LEFT JOIN patient AS a ON a.id = r.upid'
			. ' LEFT JOIN study AS t ON t.ID = r.studyID'
			. ' LEFT JOIN process AS p ON p.puid = r.puid AND p.servername = r.servername'
			. ' WHERE ' . $strIn . ' GROUP BY gpuid');
		while($result && ($row = $result->fetch_assoc())) {
			$row['pmod'] = '';
			$arrSummary[$row['gpuid']] = $row;
		}
		//Its main modality, over all of its receives (fMainModality).
		$arrModCounts = array();
		$result = $conn->query('SELECT ' . GROUP_SQL . ' AS gpuid, e.Modality AS modality, SUM(e.SeriesNumImg) AS n'
			. ' FROM receive AS r JOIN series AS e ON e.puid = r.puid WHERE ' . $strIn . ' GROUP BY gpuid, e.Modality');
		while($result && ($row = $result->fetch_assoc())) {
			$arrModCounts[$row['gpuid']][(string)$row['modality']] = (int)$row['n'];
		}
		foreach($arrModCounts as $strGroup => $arrCounts) {
			if(isset($arrSummary[$strGroup])) {
				$arrSummary[$strGroup]['pmod'] = fMainModality($arrCounts);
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

//Where each study stands (the Status column): per receive on a group's page, else over all of its receives.
if(count($studies) > 0) {
	$bPerGroup = ($strGroupView === '');
	$arrStates = fStudyStates($bPerGroup ? $strIn : implode(' AND ', $arrWhere), $bPerGroup ? GROUP_SQL : 'r.puid');
	foreach($studies as $intRow => $arrStudy) {
		$studies[$intRow]['states'] = $arrStates[$bPerGroup ? $arrStudy['gpuid'] : $arrStudy['puid']] ?? array();
	}
}

//Columns: page_columns gives each one's name and default order; user_columns the user's own (Visible 1 hides it).
//A user with no settings yet gets the same columns hidden as user_columns' defaults: End Receive, Start and
//End Process, Start and End Send, and PRIMAL ID.
$arrHiddenByDefault = array(8, 10, 11, 13, 14, 16);
$ucolumns = array();
$result = $conn->query('SELECT id, name, dorder FROM page_columns ORDER BY id;');
while($result && ($row = $result->fetch_assoc())) {
	$ucolumns[(int)$row['id']] = array('name' => $row['name'], 'order' => (int)$row['dorder'],
		'visible' => in_array((int)$row['id'], $arrHiddenByDefault) ? 1 : 0);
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
//The toolbar, above the list: Search (and Clear, with a search in use) on the left, and Setup on the right
//for those allowed to change it.  A group's own page has no search.
echo '<div class="toolbar"><div>';
if($strGroupView === '') {
	Show_Search('index.php?' . http_build_query(array('c' => $intSortColumn, 'o' => $intSortAsc)), $arrAnySearch);
}
echo '</div>';
if(isset($_SESSION['login_sec_level']) && $_SESSION['login_sec_level'] >= 250) {
	echo '<a class="button" href="setup.php">Setup</a>';
}
echo '</div>';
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
	echo fReceiverGone($arrStudy['rec_id']) !== '' ? '<tr class="gone">' : '<tr>';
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
if(count(fUserReceivers()) == 0) {
	echo '<div>You don\'t have access to any receiver yet.  ' . ((int)$_SESSION['login_sec_level'] >= 250
		? 'Tick receivers under Receiver Access on Edit User, in Setup.' : 'An administrator can give you access; then log in again.') . '</div><br>';
}
if(isset($err_msg)) {
	echo '<div style="color:#FF0000;">' . fH($err_msg) . '</div><br>';
}
if($intRefresh > 0) {
	//Reload every Refresh Delay seconds, but not while the search pop-up is open (it would close it).
	echo '<script>(function() { var intMs = ' . ($intRefresh * 1000) . ', strUrl = ' . json_encode($strReloadUrl) . ';'
		. ' function fReload() { if(document.querySelector("dialog[open]")) { setTimeout(fReload, intMs); } else { location.href = strUrl; } }'
		. ' setTimeout(fReload, intMs); })();</script>';
	echo '<noscript><meta http-equiv="refresh" content="' . $intRefresh . '; URL=' . fH($strReloadUrl) . '"></noscript>';
}
Display_Footer();
echo '</BODY>';
echo '</HTML>';

//The Search button (in the toolbar above the list), and with a search in use, Clear and the search below.  The button opens the search boxes (see
//$arrSearchBoxes) in a pop-up, with Search, Clear and Cancel.  Each Any field search in use is a line of
//its own, the field's name and its box; the "Any field" line under them, which adds one more, lists every
//field fSearchFields offers, and for a date field its box becomes a date.
function Show_Search($strAction, $arrAnySearch) {
	$fBox = function($strLabel, $strKey, $strType = 'text') {
		return '<label style="white-space:nowrap">' . $strLabel . ' <input type="' . $strType . '" name="' . $strKey . '" maxlength="128" value="'
			. fH(isset($_SESSION[$strKey]) ? $_SESSION[$strKey] : '') . '"/></label> ';
	};
	$arrKinds = array();
	$arrLabels = array();
	//The Any field searches in use, each as array(key, field, value, to) (fAnyLine).
	$arrAnyLines = array();
	foreach($arrAnySearch as $arrAny) {
		$arrLine = fAnyLine($arrAny);
		if($arrLine !== null) {
			$arrAnyLines[] = $arrLine;
		}
	}
	//The search in use, in words.
	$arrInUse = array();
	foreach(array('input_pname' => 'Patient Name', 'input_pid' => 'Patient ID', 'input_accn' => 'Accession #') as $strKey => $strLabel) {
		if(!empty($_SESSION[$strKey])) {
			$arrInUse[] = '<b>' . $strLabel . '</b> is "' . fH($_SESSION[$strKey]) . '"';
		}
	}
	foreach($arrAnyLines as $arrLine) {
		$arrInUse[] = fAnyText($arrLine);
	}
	//With a search in use: Clear beside Search, and the search on the line below.
	echo '<div><button type="button" onclick="document.getElementById(\'searchDlg\').showModal()">Search</button>';
	if(count($arrInUse) > 0) {
		echo ' <form method="post" action="' . fH($strAction) . '" style="display:inline"><button type="submit" name="reset">Clear</button></form>';
		echo '<div style="margin-top:0.3em">Showing the studies where ' . implode(' and ', $arrInUse) . '.</div>';
	}
	echo '</div>';
	echo '<dialog id="searchDlg" style="text-align:left" onclick="if(event.target === this) this.close();">';
	echo '<form method="post" action="' . fH($strAction) . '" id="searchForm">';
	echo '<p><b>Search</b>: the studies that match every box that is filled in.</p>';
	//One box to a line.
	foreach(array('input_pname' => 'Patient Name', 'input_pid' => 'Patient ID', 'input_accn' => 'Accession #') as $strKey => $strLabel) {
		echo '<div style="margin-top:0.4em">' . $fBox($strLabel, $strKey) . '</div>';
	}
	//Each Any field search in use: its field's name and its box, or for a date its two boxes (empty them to
	//take it away).  Every line sends an any_value2[], so the lists line up.
	foreach($arrAnyLines as $arrLine) {
		$bDate = ($arrLine[1][3] == 'date');
		echo '<div style="margin-top:0.4em"><input type="hidden" name="any_field[]" value="' . fH($arrLine[0]) . '"/>'
			. '<label style="white-space:nowrap">' . fH($arrLine[1][0]) . ($bDate ? ' on' : '') . ' <input type="' . ($bDate ? 'date' : 'text')
			. '" name="any_value[]" maxlength="128" value="' . fH($arrLine[2]) . '"/></label>'
			. ($bDate ? ' <label style="white-space:nowrap">to <input type="date" name="any_value2[]" value="' . fH($arrLine[3]) . '"/></label>'
				: '<input type="hidden" name="any_value2[]" value=""/>')
			. '</div>';
	}
	//A new one.  Add (fSearchAdd) makes it a line of its own, like those above, without searching.
	echo '<div style="margin-top:0.4em" id="anyNew"><label style="white-space:nowrap">Any field <select name="any_field[]" onchange="fSearchFieldKind(this)">';
	foreach(fSearchFields() as $strGroup => $arrGroup) {
		echo '<optgroup label="' . fH($strGroup) . '">';
		foreach($arrGroup as $strKey => $arrOne) {
			$arrKinds[$strKey] = $arrOne[3];
			$arrLabels[$strKey] = $arrOne[0];
			echo '<option value="' . fH($strKey) . '">' . fH($arrOne[0]) . '</option>';
		}
		echo '</optgroup>';
	}
	echo '</select></label> <label style="white-space:nowrap">is <input type="text" name="any_value[]" maxlength="128" value=""/></label>'
		. ' <label style="white-space:nowrap" class="anyTo">to <input type="date" name="any_value2[]" value=""/></label>'
		. ' <button type="button" onclick="fSearchAdd()">Add</button></div>';
	echo '<div id="anyFull"' . (count($arrAnyLines) >= 10 ? '' : ' style="display:none"') . '><small>Only 10 Any field searches are kept: empty one to add another.</small></div>';
	echo '<div><small>Text must match the whole value; use * for any text (DOE* finds DOE^JANE).  Not case-sensitive.<br>'
		. 'A date: fill in the first box for that day, or both for the days from one to the other.</small></div>';
	echo '<p style="text-align:right"><button type="submit" name="submit">Search</button> <button type="submit" name="reset">Clear</button> '
		. '<button type="button" onclick="this.closest(\'dialog\').close();">Cancel</button></p>';
	echo '</form></dialog>';
	//A date field: its box becomes a date, labelled "on", and its "to" box shows; back to text, "is", and no "to".
	//The value is cleared when the kind changes.
	echo '<script>var arrSearchKinds = ' . json_encode($arrKinds) . ', arrSearchLabels = ' . json_encode($arrLabels) . ';'
		//Add: the new Any field line's field and value become a line of their own (above it), and the new line
		//is emptied for the next one.  Up to 10 lines.
		. 'function fSearchAdd() { var divNew = document.getElementById("anyNew"), sel = divNew.querySelector("select"),'
		. ' inp = divNew.querySelector("input[name=\'any_value[]\']"), inpTo = divNew.querySelector("input[name=\'any_value2[]\']"),'
		. ' bDate = (arrSearchKinds[sel.value] == "date"), intLines = document.querySelectorAll("#searchForm input[type=hidden][name=\'any_field[]\']").length;'
		. ' if(inp.value.trim() === "" && !(bDate && inpTo.value !== "")) { inp.focus(); return; }'
		. ' if(intLines >= 10) { document.getElementById("anyFull").style.display = ""; return; }'
		. ' var div = document.createElement("div"), hid = document.createElement("input"), lbl = document.createElement("label"), box = document.createElement("input");'
		. ' div.style.marginTop = "0.4em"; hid.type = "hidden"; hid.name = "any_field[]"; hid.value = sel.value;'
		. ' lbl.style.whiteSpace = "nowrap"; lbl.appendChild(document.createTextNode(arrSearchLabels[sel.value] + (bDate ? " on " : " ")));'
		. ' box.type = inp.type; box.name = "any_value[]"; box.maxLength = 128; box.value = inp.value.trim(); lbl.appendChild(box);'
		. ' div.appendChild(hid); div.appendChild(lbl);'
		. ' var to = document.createElement("input"); to.name = "any_value2[]";'
		. ' if(bDate) { var lblTo = document.createElement("label"); lblTo.style.whiteSpace = "nowrap"; to.type = "date"; to.value = inpTo.value;'
		. ' lblTo.appendChild(document.createTextNode("to ")); lblTo.appendChild(to); div.appendChild(document.createTextNode(" ")); div.appendChild(lblTo); }'
		. ' else { to.type = "hidden"; to.value = ""; div.appendChild(to); }'
		. ' divNew.parentNode.insertBefore(div, divNew);'
		. ' inp.value = ""; inpTo.value = ""; inp.focus(); }'
		. 'function fSearchFieldKind(sel) { var inp = sel.closest("div").querySelector("input[name=\'any_value[]\']"), bDate = (arrSearchKinds[sel.value] == "date");'
		. ' if((inp.type == "date") != bDate) { inp.value = ""; inp.type = bDate ? "date" : "text"; }'
		. ' inp.parentNode.firstChild.nodeValue = bDate ? "on " : "is ";'
		. ' var lblTo = sel.closest("div").querySelector(".anyTo"); if(lblTo) { lblTo.style.display = bDate ? "" : "none"; if(!bDate) { lblTo.querySelector("input").value = ""; } } }'
		. 'fSearchFieldKind(document.querySelector("#searchForm select[name=\'any_field[]\']"));'
		//Just searched (s=1): open the pop-up again, and take s=1 out of the address so a reload doesn't.
		. ((isset($_GET['s']) && $_GET['s'] == '1') ? 'document.getElementById("searchDlg").showModal();'
			. 'history.replaceState(null, "", location.href.replace(/([?&])s=1(&|$)/, function(m, a, b) { return b ? a : ""; }));' : '')
		. '</script>';
}

//A column heading: a link that sorts by it (ascending first, then descending).  A group's own page ($bList
//false) has none.
function Show_Header($intID, $intSortColumn, $intSortAsc, $intPage, $bList) {
	//Column id => array(heading, sort number or -1)
	$arrHeaders = array(
		1 => array('Start Receive', 0),
		2 => array('Patient Name', 1),
		3 => array('Patient ID', 2),
		4 => array('Accession #', 3),
		5 => array('DOB', 4),
		6 => array('MOD', 5),
		7 => array('Study Date', 6),
		8 => array('End Receive', 7),
		9 => array('#<br>images<br>rec', 8),
		10 => array('Start Process Date', -1),
		11 => array('End Process Date', -1),
		12 => array('Destination', -1),
		13 => array('Start Send Date', 9),
		14 => array('End Send Date', -1),
		15 => array('#<br>images<br>sent', -1),
		16 => array('PRIMAL ID', -1),
		17 => array('Sender<br>AET', 10),
		19 => array('Status', -1));
	if(!isset($arrHeaders[$intID])) {
		return;
	}
	list($strTitle, $intSort) = $arrHeaders[$intID];
	echo '<th>';
	if($intSort >= 0 && $bList) {
		$intNext = ($intSort == $intSortColumn && $intSortAsc == 1) ? 0 : 1;
		echo '<a href="index.php?' . fH(http_build_query(array('c' => $intSort, 'o' => $intNext, 'p' => $intPage))) . '">' . $strTitle . '</a>';
	} else {
		echo $strTitle;
	}
	echo '</th>';
}

//A cell: red when the step it belongs to (receive, process or send) failed.  In the study list ($bList), a study
//received in several parts (receives) says so, and links to its own page, which lists them.
function Show_Cell($intID, $arrStudy, $bList) {
	if($intID == 19) {
		//The status letters of its receives (receive.status), explained on hover; red when one couldn't be moved on.
		$arrLetters = array();
		$arrTexts = array();
		$bStuck = false;
		foreach($arrStudy['states'] ?? array() as $state) {
			$arrLetters[$state['letter']] = ($state['letter'] === '' && count($arrStudy['states']) > 1) ? '-' : fH($state['letter']);
			$arrTexts[$state['text']] = $state['text'];
			$bStuck = $bStuck || $state['stuck'];
		}
		echo '<td align="center" title="' . fH(implode("\n", $arrTexts)) . '"' . ($bStuck ? ' bgcolor="#FF0000"><font color="#FFFFFF">' . implode(' ', $arrLetters) . '</font>'
			: '>' . implode(' ', $arrLetters)) . '</td>';
		return;
	}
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
		if(!empty($arrStudy['reprocess_of'])) {
			//A reprocess (resend.php): a copy of another receive, processed and sent again.
			$strValue .= '<br><small title="Reprocessed from ' . fH($arrStudy['reprocess_of']) . '">reprocessed</small>';
		}
		if(($strGone = fReceiverGone($arrStudy['rec_id'])) !== '') {
			$strValue .= '<br><small>' . $strGone . '</small>';
		}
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
