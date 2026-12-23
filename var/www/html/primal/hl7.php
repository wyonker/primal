<?php
	//License GPLv3
	//Version 1.00.01
	//2026-12-23
	//HL7 Messages: the messages HL7 receivers (receiver type 3) have taken in.  An HL7 engine writes each
	//message to mirth_primal.hl7_msg on the receiver's server; prim_server gives it a PRIMAL ID, runs the
	//receiver's HL7 rules on it and records it in primal.hl7msg, which this page reads.  The list shows the
	//newest messages (searchable); ?p=<PRIMAL ID> shows one message, its fields and its text.
	//Only messages of the receivers the user may see, as on the study list (fReceiverAllowed).
	session_start();
	header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
	header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
	header( "Cache-Control: no-cache, must-revalidate" );
	header( "Pragma: no-cache" );

if (!isset($_SESSION['active']) || $_SESSION['active'] != '1') {
	header("Location: login.php");
	exit();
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
function fRows($strQuery) {
	global $conn;
	$arrRows = [];
	$result = $conn->query($strQuery);
	if($result instanceof mysqli_result) {
		while($row = mysqli_fetch_assoc($result)) {
			$arrRows[] = $row;
		}
	}
	return $arrRows;
}
//An HL7 name (family^given^middle...) as "family, given middle".
function fHl7Name($strName) {
	$arrParts = explode('^', (string)$strName);
	$strFamily = trim($arrParts[0] ?? '');
	$strRest = trim(implode(' ', array_slice($arrParts, 1, 2)));
	return $strFamily . ($strRest != '' ? ', ' . $strRest : '');
}

//The HL7 receivers the user may see, by number.
$arrRecs = [];
$strRecWhere = fReceiverWhere('conf_rec_id');
foreach(fRows("SELECT conf_rec_id, conf_name, conf_server FROM conf_rec WHERE rec_type = '3'" . ($strRecWhere !== '' ? " AND " . $strRecWhere : "") . " ORDER BY conf_rec_id;") as $row) {
	$arrRecs[(int)$row['conf_rec_id']] = $row;
}

echo <<<EOT
<HTML>
<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN"
            "http://www.w3.org/TR/html4/loose.dtd">
<HEAD>
	<!-- Written by Will Yonker-->
	<TITLE>PRIMAL Web Interface</TITLE>
	<link rel="stylesheet" href="default.css">
</HEAD>
<BODY>
EOT;
Display_Header2();
echo '<br>';

$strPUID = isset($_GET['p']) ? (string)$_GET['p'] : '';
if($strPUID != '') {
	//One message.
	$arrMsg = preg_match('/^[0-9A-Za-z][0-9A-Za-z_.-]{0,31}$/', $strPUID) ? fRows("SELECT * FROM hl7msg WHERE puid = " . fQ($strPUID) . " LIMIT 1;") : [];
	echo '<H3><a href="hl7.php">HL7 Messages</a></H3>';
	if(!empty($arrMsg) && !fReceiverAllowed($arrMsg[0]['rec_id'], $strPUID)) {
		$arrMsg = [];
	}
	if(empty($arrMsg)) {
		echo '<h3>There is no HL7 message with PRIMAL ID ' . fH($strPUID) . '.</h3>';
	} else {
		$msg = $arrMsg[0];
		fAuditView('hl7_view', $msg['puid'], 'control ID ' . $msg['control_id'], (string)$msg['pid']);
		$intRec = (int)$msg['rec_id'];
		$arrInfo = [
			"PRIMAL ID" => $msg['puid'], "Receiver" => $intRec . (isset($arrRecs[$intRec]) ? ' (' . $arrRecs[$intRec]['conf_name'] . ')' : ''),
			"Server" => $msg['servername'], "Arrived" => $msg['tarrive'], "Processed" => $msg['tprocessed'],
			"Message Type (MSH-9)" => $msg['msg_type'], "Control ID (MSH-10)" => $msg['control_id'], "Order Control (ORC-1)" => $msg['order_control'],
			"Patient ID (PID-3.1)" => $msg['pid'], "Patient Name (PID-5)" => fHl7Name($msg['pname']), "Procedure (OBR-4)" => $msg['procedure_text'],
			"Status" => ((int)$msg['perror'] ? 'Error: ' . $msg['error'] : 'Done'), "Inbox ID (mirth_primal.hl7_msg)" => $msg['inbox_id']];
		echo '<table border="1">';
		foreach($arrInfo as $strLabel => $strValue) {
			echo '<tr><td>' . fH($strLabel) . '</td><td align="left">' . fH($strValue) . '</td></tr>';
		}
		echo '</table><br>';
		echo '<b>Message</b> (one segment per line; what the rules ran on, with MSG):<br>';
		$strText = str_replace(["\r\n", "\r"], "\n", (string)$msg['message']);
		echo '<pre style="text-align:left; white-space:pre-wrap; word-break:break-all; background:#fff; padding:0.5em; border:1px solid #888;">' . fH(trim($strText)) . '</pre>';
		echo '<small>What each rule did with this message is in primal.log, on the lines that start with ' . fH($msg['puid']) . ' HL7.</small>';
	}
} else {
	//The list: newest first, optionally one receiver's and matching a search.
	$intRecFilter = (isset($_GET['rec']) && ctype_digit((string)$_GET['rec'])) ? (int)$_GET['rec'] : 0;
	$strSearch = trim((string)($_GET['q'] ?? ''));
	$arrWhere = [];
	$strRecWhere = fReceiverWhere('rec_id');
	if($strRecWhere !== '') {
		$arrWhere[] = $strRecWhere;
	}
	if($intRecFilter > 0) {
		$arrWhere[] = "rec_id = " . $intRecFilter;
	}
	if($strSearch != '') {
		$strLike = fQ('%' . addcslashes($strSearch, '%_\\') . '%');
		$arrWhere[] = "(pid LIKE " . $strLike . " OR pname LIKE " . $strLike . " OR control_id LIKE " . $strLike . " OR msg_type LIKE " . $strLike
			. " OR procedure_text LIKE " . $strLike . " OR puid LIKE " . $strLike . ")";
	}
	$arrList = fRows("SELECT puid, rec_id, tarrive, tprocessed, msg_type, control_id, order_control, pid, pname, procedure_text, perror, error FROM hl7msg"
		. (empty($arrWhere) ? '' : ' WHERE ' . implode(' AND ', $arrWhere)) . " ORDER BY tprocessed DESC, id DESC LIMIT 200;");

	fAuditView('hl7_list', '', $strSearch != '' ? 'search "' . $strSearch . '"' : '');
	echo '<H3>HL7 Messages</H3>';
	if(empty($arrRecs)) {
		echo ($strRecWhere !== '' ? 'There are no HL7 receivers you have access to.' : 'There are no HL7 receivers.  Add one in System Setup with Receiver Type HL7.') . '<br><br>';
	}
	echo '<form method="get" action="hl7.php">Receiver: <select name="rec"><option value="0">All</option>';
	foreach($arrRecs as $intRec => $row) {
		echo '<option value="' . $intRec . '"' . ($intRec == $intRecFilter ? ' selected' : '') . '>' . $intRec . ' ' . fH($row['conf_name']) . '</option>';
	}
	echo '</select> Search: <input type="text" name="q" value="' . fH($strSearch) . '" placeholder="Patient ID, name, control ID, type..."> '
		. '<input type="submit" value="Show"></form><br>';
	echo '<table border="1"><tr><th>Processed</th><th>Arrived</th><th>Receiver</th><th>PRIMAL ID</th><th>Type</th><th>Order Control</th>'
		. '<th>Patient ID</th><th>Patient Name</th><th>Procedure</th><th>Status</th></tr>';
	if(empty($arrList)) {
		echo '<tr><td colspan="10">No messages.</td></tr>';
	}
	foreach($arrList as $row) {
		$bError = (int)$row['perror'] == 1;
		echo '<tr><td>' . fH($row['tprocessed']) . '</td><td>' . fH($row['tarrive']) . '</td><td>' . (int)$row['rec_id'] . '</td>'
			. '<td><a href="hl7.php?p=' . urlencode($row['puid']) . '">' . fH($row['puid']) . '</a></td><td>' . fH($row['msg_type']) . '</td>'
			. '<td>' . fH($row['order_control']) . '</td><td>' . fH($row['pid']) . '</td><td>' . fH(fHl7Name($row['pname'])) . '</td>'
			. '<td>' . fH($row['procedure_text']) . '</td>'
			. ($bError ? '<td bgcolor="#FF0000"><font color="#FFFFFF">' . fH('Error: ' . $row['error']) . '</font></td>' : '<td>Done</td>') . '</tr>';
	}
	echo '</table>';
	if(count($arrList) == 200) {
		echo '<small>The newest 200 are shown; search to find older ones.</small>';
	}
}
echo '<br>';
Display_Footer();
echo '</BODY></HTML>';
?>
