<?php
	//License GPLv3
	//Version 1.00.00
	//2026-12-23
	//The audit log (audit_log, written by fAudit in functions.php): who did what on these pages, when, from which
	//address, and to which study.  For security level 254 and users with "Can access the Audit logs".  Newest
	//first, 100 a page, searchable by date, user, patient or study, and what was done.  Nothing here can be
	//changed, and looking at it is recorded too.
session_start();
header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
header( "Cache-Control: no-cache, must-revalidate" );
header( "Pragma: no-cache" );

require_once('config.php');
require_once('functions.php');

fRequireLevel(0);
if(!fAuditAllowed()) {
	header('Location: index.php');
	exit();
}
Check_DB_Version();

define('AUDIT_PAGE', 100);
function fH($strValue) {
	return htmlspecialchars((string)$strValue, ENT_QUOTES);
}
//A date box: yyyy-mm-dd, or '' for anything else.
function fAuditDate($strValue) {
	return (is_string($strValue) && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $strValue, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) ? $strValue : '';
}

//The search lives in the session, so patient IDs aren't in the page's address (or the web server's access log).
$arrNone = array('from' => '', 'to' => '', 'user' => '', 'study' => '', 'what' => '');
if(!isset($_SESSION['audit_search']) || !is_array($_SESSION['audit_search'])) {
	$_SESSION['audit_search'] = $arrNone;
}
$arrGroups = fAuditActions();
$arrLabels = array();
foreach($arrGroups as $strGroup => $arrActions) {
	$arrLabels += $arrActions;
}
if($_SERVER['REQUEST_METHOD'] == 'POST') {
	if(isset($_POST['btnClear'])) {
		$_SESSION['audit_search'] = $arrNone;
	} else {
		$strWhat = (string)($_POST['what'] ?? '');
		$_SESSION['audit_search'] = array('from' => fAuditDate($_POST['from'] ?? ''), 'to' => fAuditDate($_POST['to'] ?? ''),
			'user' => fAuditText(trim((string)($_POST['user'] ?? '')), 36), 'study' => fAuditText(trim((string)($_POST['study'] ?? '')), 64),
			'what' => (isset($arrLabels[$strWhat]) || (strpos($strWhat, 'g:') === 0 && isset($arrGroups[substr($strWhat, 2)]))) ? $strWhat : '');
	}
	header('Location: audit.php');
	exit();
}
$arrSearch = $_SESSION['audit_search'];

//The entries: 100 before an id (older), after one (newer), or the newest.
$arrWhere = array();
$arrParams = array();
if($arrSearch['from'] !== '') {
	$arrWhere[] = 'tevent >= ?';
	$arrParams[] = $arrSearch['from'];
}
if($arrSearch['to'] !== '') {
	$arrWhere[] = 'tevent < ? + INTERVAL 1 DAY';
	$arrParams[] = $arrSearch['to'];
}
if($arrSearch['user'] !== '') {
	$arrWhere[] = 'loginid = ?';
	$arrParams[] = $arrSearch['user'];
}
if($arrSearch['study'] !== '') {
	$arrWhere[] = '(pid = ? OR accn = ? OR puid = ?)';
	array_push($arrParams, $arrSearch['study'], $arrSearch['study'], $arrSearch['study']);
}
if($arrSearch['what'] !== '') {
	$arrIn = (strpos($arrSearch['what'], 'g:') === 0) ? array_keys($arrGroups[substr($arrSearch['what'], 2)]) : array($arrSearch['what']);
	$arrWhere[] = 'action IN (' . implode(', ', array_fill(0, count($arrIn), '?')) . ')';
	$arrParams = array_merge($arrParams, $arrIn);
}
$bNewer = (isset($_GET['after']) && ctype_digit((string)$_GET['after']));
$bOlder = (!$bNewer && isset($_GET['before']) && ctype_digit((string)$_GET['before']));
if($bNewer || $bOlder) {
	$arrWhere[] = $bNewer ? 'id > ?' : 'id < ?';
	$arrParams[] = $bNewer ? $_GET['after'] : $_GET['before'];
}
//The audit log's own entry.
$arrSaid = array();
foreach(array('from' => 'from', 'to' => 'to', 'user' => 'user', 'study' => 'patient or study', 'what' => 'what') as $strKey => $strLabel) {
	if($arrSearch[$strKey] !== '') {
		$arrSaid[] = $strLabel . ' "' . $arrSearch[$strKey] . '"';
	}
}
fAuditView('audit_view', '', implode(', ', $arrSaid));

$stmt = $conn->prepare('SELECT * FROM audit_log' . (count($arrWhere) ? ' WHERE ' . implode(' AND ', $arrWhere) : '')
	. ' ORDER BY id ' . ($bNewer ? 'ASC' : 'DESC') . ' LIMIT ' . (AUDIT_PAGE + 1));
if(count($arrParams)) {
	$stmt->bind_param(str_repeat('s', count($arrParams)), ...$arrParams);
}
$stmt->execute();
$arrRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$bMore = (count($arrRows) > AUDIT_PAGE);
$arrRows = array_slice($arrRows, 0, AUDIT_PAGE);
if($bNewer) {
	$arrRows = array_reverse($arrRows);
}
//Whether there are entries on either side of the page.
$bHasOlder = $bNewer ? true : $bMore;
$bHasNewer = $bNewer ? $bMore : $bOlder;

echo <<<EOT
<HTML>
<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN"
            "http://www.w3.org/TR/html4/loose.dtd">
<HEAD>
    <!-- Written by Will Yonker-->
    <TITLE>PRIMAL Web Interface</TITLE>
    <link rel="stylesheet" href="default.css">
    <style>
      td.wrap { white-space: normal; word-break: break-word; max-width: 500px; text-align: left; }
    </style>
</HEAD>
<BODY>
EOT;
Display_Header2();
echo '<H2>Audit Log</H2>';
echo '<form method="post" action="audit.php">';
echo '<label>From <input type="date" name="from" value="' . fH($arrSearch['from']) . '"></label> ';
echo '<label>to <input type="date" name="to" value="' . fH($arrSearch['to']) . '"></label> ';
echo '<label>User <input type="text" name="user" size="14" maxlength="36" value="' . fH($arrSearch['user']) . '"></label> ';
echo '<label>Patient ID, Accession # or PRIMAL ID <input type="text" name="study" size="26" maxlength="64" value="' . fH($arrSearch['study']) . '"></label> ';
echo '<select name="what"><option value="">Everything</option>';
foreach($arrGroups as $strGroup => $arrActions) {
	$strValue = 'g:' . $strGroup;
	echo '<option value="' . fH($strValue) . '"' . ($arrSearch['what'] === $strValue ? ' selected' : '') . '>' . fH('All ' . strtolower($strGroup)) . '</option>';
	foreach($arrActions as $strAction => $strLabel) {
		echo '<option value="' . fH($strAction) . '"' . ($arrSearch['what'] === $strAction ? ' selected' : '') . '>&nbsp;&nbsp;' . fH($strLabel) . '</option>';
	}
}
echo '</select> <button type="submit" name="btnSearch">Search</button> <button type="submit" name="btnClear">Clear</button></form>';

if(empty($arrRows)) {
	echo '<p>' . ((count($arrSaid) || $bNewer || $bOlder) ? 'No entries match here.' : 'There are no entries yet.') . '  <a class="button" href="audit.php">Newest</a></p>';
} else {
	$strNav = '<a class="button" href="audit.php">Newest</a> ';
	if($bHasNewer) {
		$strNav .= '<a class="button" href="audit.php?after=' . (int)$arrRows[0]['id'] . '">Newer</a> ';
	}
	if($bHasOlder) {
		$strNav .= '<a class="button" href="audit.php?before=' . (int)$arrRows[count($arrRows) - 1]['id'] . '">Older</a>';
	}
	echo '<p>' . $strNav . '</p>';
	echo '<table border="1"><tr><th>When</th><th>User</th><th>Address</th><th>Server</th><th>What</th><th>PRIMAL ID</th><th>Patient ID</th><th>Accession #</th><th>Details</th></tr>';
	foreach($arrRows as $row) {
		echo '<tr><td>' . fH($row['tevent']) . '</td><td>' . fH($row['loginid']) . '</td><td>' . fH($row['ip']) . '</td><td>' . fH($row['servername']) . '</td>'
			. '<td>' . fH($arrLabels[$row['action']] ?? $row['action']) . '</td><td>' . fH($row['puid']) . '</td><td>' . fH($row['pid']) . '</td>'
			. '<td>' . fH($row['accn']) . '</td><td class="wrap">' . fH($row['detail']) . '</td></tr>';
	}
	echo '</table><p>' . $strNav . '</p>';
}
$intYears = fDiskSetting('audit_keep_years', 10);
echo '<p><small>' . ($intYears == 0 ? 'Entries are kept forever' : 'Entries are kept for ' . $intYears . ($intYears == 1 ? ' year' : ' years'))
	. ' (audit_keep_years on Setup Database).</small></p>';
Display_Footer();
echo '</BODY>';
echo '</HTML>';
?>
