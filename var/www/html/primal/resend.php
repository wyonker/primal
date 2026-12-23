<?php
	//License GPLv3
	//Version 1.05.04
	//2026-12-23
	//One study: its details, send history, series and images (DICOM header or picture), its JSON and
	//package files, and resending it to a destination.  Everything comes from the database; the old
	///etc/primal/primal.conf is not used.  A resend is a send row with complete = 6, which the prim_server
	//that holds the study (image.servername) sends from the study's folder.  Reprocess is a reprocess row, which that
	//prim_server turns into a copy of the study under a new PRIMAL ID (receive.reprocess_of) and processes again.
	//Anonymize (security level 240) is a tag_edit row with action 3, which that prim_server turns into an
	//anonymized copy (receive.anon_of), not sent until someone sends it from its page.
	//Only for studies of the receivers the user may see, as on the study list (fReceiverAllowed).
	session_start();
	header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
	header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
	header( "Cache-Control: no-cache, must-revalidate" );
	header( "Pragma: no-cache" );

if (!isset($_SESSION['active']) || $_SESSION['active'] != '1') {
	header("Location: login.php");
	exit();
}

if (isset($_SESSION['obj']) || isset($_SESSION['obj1'])) {
	unset($_SESSION['obj']);
	unset($_SESSION['obj1']);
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
//A DICOM UID (series or SOP instance), or "".
function fUidParam($strName) {
	return (isset($_GET[$strName]) && preg_match('/^[0-9.]{1,68}$/', $_GET[$strName])) ? $_GET[$strName] : "";
}

$arrSendState = [0 => "Queued", 1 => "Sent", 2 => "Failed (gave up)", 5 => "Waiting for HL7", 6 => "Resend queued"];

//The PRIMAL ID: "<receiver>_<date>_<time>".
$strPUID = isset($_GET['p']) ? $_GET['p'] : "";
if(!preg_match('/^[0-9A-Za-z][0-9A-Za-z_.-]{0,31}$/', $strPUID)) {
	echo "<HTML><BODY><h3>Error:  The PRIMAL ID is missing or invalid.</h3><a href=\"index.php\">Main Page</a></BODY></HTML>";
	exit();
}
$strPUIDq = fQ($strPUID);

//The user's receivers.  The answer is the same for a study that isn't there.
$arrRec = fRows("SELECT rec_id FROM receive WHERE puid = " . $strPUIDq . " LIMIT 1;");
if(empty($arrRec) || !fReceiverAllowed($arrRec[0]['rec_id'], $strPUID)) {
	echo "<HTML><BODY><h3>Error:  There is no study with PRIMAL ID " . fH($strPUID) . " that you have access to.</h3><a href=\"index.php\">Main Page</a></BODY></HTML>";
	exit();
}

//The study, as received.
$arrStudy = fRows("SELECT r.servername, r.tstartrec, r.tendrec, r.rec_images, r.senderAET, r.reprocess_of, r.edit_of, r.anon_of, r.complete AS rcomplete,"
	. " p.tstartproc, p.tendproc, p.perror, p.complete AS pcomplete,"
	. " t.StudyDesc, t.SIUID, t.AccessionNum, t.StudyDate, t.org, a.pname, a.pid, a.dob"
	. " FROM receive r LEFT JOIN process p ON p.puid = r.puid AND p.servername = r.servername"
	. " LEFT JOIN study t ON t.ID = r.studyID LEFT JOIN patient a ON a.id = r.upid"
	. " WHERE r.puid = " . $strPUIDq . " LIMIT 1;");
$study = $arrStudy[0] ?? [];
if(empty($study['SIUID'])) {
	//Older rows may not have studyID/upid on receive: go through study_puid.
	$arrAlt = fRows("SELECT t.StudyDesc, t.SIUID, t.AccessionNum, t.StudyDate, t.org, a.pname, a.pid, a.dob FROM study_puid sp"
		. " JOIN study t ON t.ID = sp.studyID LEFT JOIN patient a ON a.id = t.upid WHERE sp.puid = " . $strPUIDq . " LIMIT 1;");
	if(!empty($arrAlt)) {
		$study = array_merge($study, $arrAlt[0]);
	}
}

//Where the study's files are, and which server has them.
$arrLoc = fRows("SELECT ilocation, servername FROM image WHERE puid = " . $strPUIDq . " AND ilocation IS NOT NULL AND ilocation <> '' LIMIT 1;");
$strLocation = $arrLoc[0]['ilocation'] ?? "";
$strStudyServer = $arrLoc[0]['servername'] ?? ($study['servername'] ?? "");
$bThisServer = ($strStudyServer == "" || $strStudyServer == fPrimalServerName());
//'' when its files are there (fStudyFilesGone): a study whose files should be there but aren't is marked missing.
$strGone = fStudyFilesGone($strPUID, $strStudyServer, $strLocation, $bThisServer);
$bHaveFiles = ($strGone == "");

//The audit log: what is being looked at.
if($_SERVER['REQUEST_METHOD'] != 'POST' && !empty($study)) {
	if(isset($_GET['j']) || isset($_GET['k'])) {
		fAuditView('file_view', $strPUID, isset($_GET['j']) ? 'payload.json' : 'package.conf');
	} elseif(fUidParam('v') != "") {
		fAuditView('header_view', $strPUID, 'image ' . fUidParam('v'));
	} elseif(fUidParam('z') != "") {
		fAuditView('image_view', $strPUID, 'image ' . fUidParam('z'));
	} else {
		fAuditView('study_view', $strPUID);
	}
}

$strMessage = "";
$strError = "";
$strMissing = ($strGone == "m") ? "This study's DICOM files are missing: they should be on " . fH($strStudyServer != "" ? $strStudyServer : "this server") . ", but are not there." : "";
//Gone from the server but archived (sent to an Archive destination): it can still be resent (prim_server
//decrypts the archive copy first), and viewing it asks to decrypt it (fRestorePrompt).
$bArchived = false;
$arrRestore = null;
if(empty($study) && empty($arrLoc)) {
	$strError = "Error:  There is no study with PRIMAL ID " . fH($strPUID) . ".";
} elseif(!$bHaveFiles) {
	$bArchived = fStudyArchived($strPUID);
	$arrRestore = $bArchived ? fStudyRestore($strPUID) : null;
	if(!$bArchived && $strGone == "m") {
		$strError = $strMissing . "  It can't be resent or viewed.";
		$strMissing = "";
	} elseif(!$bArchived) {
		$strError = "This study's DICOM files are no longer stored on " . fH($strStudyServer != "" ? $strStudyServer : "this server") . ", so it can't be resent or viewed.";
	}
}
//Decrypt (a form post): queue a restore for the server that holds the study.
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['restore'])) {
	if($bArchived) {
		$strWhy = fQueueRestore($strPUID, $strStudyServer, 'view');
		if($strWhy == "") {
			header("Location: resend.php?p=" . urlencode($strPUID));
			exit();
		}
		$strError = "Error:  The decrypting could not be queued: " . fH($strWhy);
	} else {
		$strError = "This study has no archived copy to decrypt.";
	}
}
$bRestoring = ($arrRestore !== null && (int)$arrRestore['status'] < 2);

//An edited copy (tagedit.php) or anonymized copy that hasn't been sent yet: it is sent only from here, and
//editing it changes it directly.  Once a send is queued it is locked: a further edit makes a new copy.
$bEditCopy = ((string)($study['edit_of'] ?? "") != "");
$bAnonCopy = ((string)($study['anon_of'] ?? "") != "");
$strCopyOf = $bEditCopy ? $study['edit_of'] : ($bAnonCopy ? $study['anon_of'] : "");
$strCopyKind = $bEditCopy ? "edited" : "anonymized";
$arrSendCount = fRows("SELECT COUNT(*) AS n FROM send WHERE puid = " . $strPUIDq . ";");
$bEditDraft = ($bEditCopy || $bAnonCopy) && (int)($arrSendCount[0]['n'] ?? 0) == 0;
$arrTagWaiting = fRows("SELECT id FROM tag_edit WHERE status < 2 AND (puid = " . $strPUIDq . " OR draft_puid = " . $strPUIDq . ") LIMIT 1;");
$bCanEdit = (int)($_SESSION['login_sec_level'] ?? 0) >= 240;

//Anonymize (a form post): queue a tag_edit request with action 3 and the options picked.
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['anonymize'])) {
	$strDates = (string)($_POST['anon_dates'] ?? 'blank');
	if(!$bCanEdit) {
		$strError = "Anonymizing needs security level 240 or higher.";
	} elseif($strError == "" && !in_array($strDates, ['blank', 'keep', 'shift'], true)) {
		$strError = "Pick what to do with the dates.";
	} elseif($strError == "" && !$bThisServer) {
		$strError = "This study's files are on " . fH($strStudyServer) . ": open this page there to anonymize it.";
	} elseif($strError == "" && (((int)($study['rcomplete'] ?? 1) == 0) || (isset($study['pcomplete']) && $study['pcomplete'] !== null && (int)$study['pcomplete'] == 0))) {
		$strError = "This study is still being received or processed; it can be anonymized once that is done.";
	} elseif($strError == "" && !empty($arrTagWaiting)) {
		$strError = "A request for this study is already waiting.";
	} elseif($strError == "") {
		$strOptions = "dates=" . $strDates . " private=" . (isset($_POST['anon_private']) ? "keep" : "remove")
			. " patient=" . (isset($_POST['anon_patient']) ? "keep" : "remove") . " descriptions=" . (isset($_POST['anon_desc']) ? "clean" : "remove");
		$strServer = ($strStudyServer != "") ? $strStudyServer : fPrimalServerName();
		if($conn->query("INSERT INTO tag_edit SET puid = " . $strPUIDq . ", servername = " . fQ($strServer) . ", action = 3, options = " . fQ($strOptions)
			. ", trequest = NOW(), requested_by = " . fQ(substr((string)($_SESSION['loginid'] ?? ""), 0, 128)) . ", status = 0;") === true) {
			$intAnon = (int)$conn->insert_id;
			fAudit('anonymize', $strPUID, $strOptions);
			header("Location: resend.php?p=" . urlencode($strPUID) . "&a=" . $intAnon);
			exit();
		}
		$strError = "Error:  The request could not be queued: " . fH($conn->error);
	}
}
//The anonymize request just made: its result once prim_server has done it.
$arrAnonJust = [];
if(isset($_GET['a']) && ctype_digit((string)$_GET['a'])) {
	$arrAnonJust = fRows("SELECT status, draft_puid, message FROM tag_edit WHERE id = " . (int)$_GET['a'] . " AND puid = " . $strPUIDq . " AND action = 3;");
}

//Try again (a form post): asks prim_server to move a stuck study on (fMoveRequests).  Never done by itself.
$state = fStudyStates('r.puid = ' . $strPUIDq)[$strPUID][0] ?? null;
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['moveretry']) && $state !== null && $state['stuck'] && !$state['retry']) {
	if($conn->query("UPDATE receive SET move_retry = 1, move_error = NULL WHERE puid = " . $strPUIDq . ";") === true) {
		fAudit('move_retry', $strPUID, $state['text']);
		header("Location: resend.php?p=" . urlencode($strPUID));
		exit();
	}
	$strError = "Error:  The request could not be saved: " . fH($conn->error);
}

//Send to the destinations ticked (a form post, so reloading the page doesn't queue it again).
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['resend'])) {
	$arrPicked = [];
	foreach((isset($_POST['dests']) && is_array($_POST['dests'])) ? $_POST['dests'] : [] as $strDest) {
		if(ctype_digit((string)$strDest)) {
			$arrPicked[(int)$strDest] = true;
		}
	}
	if($strError == "" && empty($arrPicked)) {
		$strError = "Tick the destinations to send to first.";
	} elseif($strError == "" && !empty($arrTagWaiting)) {
		$strError = "An edit of this study is being applied; send it once that is done.";
	} elseif($strError == "") {
		$strStudyOrg = $study['org'] ?? substr((string)($study['AccessionNum'] ?? ""), -3);
		$arrDest = fRows("SELECT conf_send_id, send_name FROM conf_send WHERE conf_send_id IN (" . implode(',', array_keys($arrPicked)) . ")"
			. " AND active = 1 AND send_org = " . fQ($strStudyOrg) . " ORDER BY send_order, send_name;");
		if(count($arrDest) != count($arrPicked)) {
			$strError = "Error:  A destination ticked doesn't exist, isn't active, or isn't for this study's organization.  Nothing was queued.";
		} else {
			$arrCount = fRows("SELECT COUNT(*) AS n FROM image WHERE puid = " . $strPUIDq . ";");
			$strServer = ($strStudyServer != "") ? $strStudyServer : fPrimalServerName();
			$conn->begin_transaction();
			$bOK = true;
			foreach($arrDest as $dest) {
				$bOK = $bOK && $conn->query("INSERT INTO send SET puid = " . $strPUIDq . ", servername = " . fQ($strServer)
					. ", tdestnum = " . (int)$dest['conf_send_id'] . ", tdest = " . fQ($dest['send_name'])
					. ", slocation = " . ($bHaveFiles ? fQ($strLocation) : "NULL")
					. ", tstartsend = NOW(), timages = " . (int)($arrCount[0]['n'] ?? 0) . ", complete = 6;") === true;
			}
			if($bOK && $conn->commit()) {
				fAudit('resend', $strPUID, 'to ' . implode(', ', array_column($arrDest, 'send_name')));
				header("Location: resend.php?p=" . urlencode($strPUID) . "&q=" . implode('.', array_column($arrDest, 'conf_send_id')));
				exit();
			}
			$conn->rollback();
			$strError = "Error:  The send could not be queued: " . fH($conn->error);
		}
	}
}
//Reprocess (a form post): queue a reprocess row for the prim_server that holds the study.  It copies the
//study's files, as they are now, under a new PRIMAL ID and runs that through the receiver's rules and
//sending again (fReprocessRequests).  Not while the study is still being received or processed, or while
//a request for it is waiting.
$bBusy = ((int)($study['rcomplete'] ?? 1) == 0) || (isset($study['pcomplete']) && $study['pcomplete'] !== null && (int)$study['pcomplete'] == 0);
$arrWaiting = fRows("SELECT id FROM reprocess WHERE puid = " . $strPUIDq . " AND status < 2 LIMIT 1;");
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['reprocess'])) {
	if($strError == "") {
		if($bBusy) {
			$strError = "This study is still being received or processed; it can be reprocessed once that is done.";
		} elseif(!empty($arrWaiting)) {
			$strError = "A reprocess of this study is already waiting.";
		} elseif($bEditDraft) {
			$strError = "An " . $strCopyKind . " copy that hasn't been sent isn't processed: send it to the destinations it should go to.";
		} else {
			$strServer = ($strStudyServer != "") ? $strStudyServer : fPrimalServerName();
			$strQuery = "INSERT INTO reprocess SET puid = " . $strPUIDq . ", servername = " . fQ($strServer)
				. ", trequest = NOW(), requested_by = " . fQ(substr((string)($_SESSION['loginid'] ?? ""), 0, 36)) . ", status = 0;";
			if($conn->query($strQuery) === true) {
				fAudit('reprocess', $strPUID);
				header("Location: resend.php?p=" . urlencode($strPUID) . "&r=1");
				exit();
			}
			$strError = "Error:  The reprocess could not be queued: " . fH($conn->error);
		}
	}
}
if(isset($_GET['r'])) {
	$strMessage = "Queued for reprocessing.  " . fH($strStudyServer != "" ? $strStudyServer : "prim_server")
		. " copies the study under a new PRIMAL ID within a few seconds; it is listed under Reprocessing below.";
}
if(isset($_GET['q']) && preg_match('/^[0-9]{1,10}(\.[0-9]{1,10}){0,99}$/', (string)$_GET['q'])) {
	$arrIDs = array_map('intval', explode('.', $_GET['q']));
	$arrNames = array_column(fRows("SELECT send_name FROM conf_send WHERE conf_send_id IN (" . implode(',', $arrIDs) . ") ORDER BY send_order, send_name;"), 'send_name');
	$strMessage = "Queued to send to " . fH(!empty($arrNames) ? implode(', ', $arrNames) : "the destinations picked")
		. ".  " . fH($strStudyServer != "" ? $strStudyServer : "prim_server") . " sends it within a few seconds; see Send history.";
}

$strRefresh = ((!empty($arrAnonJust) && (int)$arrAnonJust[0]['status'] < 2) || $bRestoring || ($state !== null && $state['retry'])) ? '<meta http-equiv="refresh" content="3">' : '';
echo <<<EOT
<HTML>
<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN"
            "http://www.w3.org/TR/html4/loose.dtd">
<HEAD>
	<!-- Written by Will Yonker-->
	<TITLE>PRIMAL Web Interface</TITLE>
	<link rel="stylesheet" href="default.css">
	$strRefresh
</HEAD>
<BODY>
EOT;
Display_Header2();
echo '<br>';
$strBase = 'resend.php?p=' . urlencode($strPUID);

echo '<div style="width: 100%;overflow:auto;">';
echo '<div style="float:left;" class="leftdiv">';
echo fReceiverGone($arrRec[0]['rec_id']) !== '' ? '<table class="gone">' : '<table>';
$arrInfo = [
	"Patient Name" => $study['pname'] ?? "", "Patient ID" => $study['pid'] ?? "", "Date of Birth" => $study['dob'] ?? "",
	"Accession Number" => $study['AccessionNum'] ?? "", "Study Date/Time" => $study['StudyDate'] ?? "",
	"Study Instance UID" => $study['SIUID'] ?? "", "Study Description" => $study['StudyDesc'] ?? "",
	"PRIMAL ID" => $strPUID, "Server" => $strStudyServer, "Receiver" => fReceiverLabel($arrRec[0]['rec_id']), "Sender AET" => $study['senderAET'] ?? "",
	"Start Receive" => $study['tstartrec'] ?? "", "End Receive" => $study['tendrec'] ?? "",
	"Start Processing" => $study['tstartproc'] ?? "", "End Processing" => $study['tendproc'] ?? "",
	"# Images" => $study['rec_images'] ?? ""];
foreach($arrInfo as $strLabel => $strValue) {
	echo '<tr><td>' . fH($strLabel) . '</td><td align="left">' . fH($strValue) . '</td></tr>';
}
if($state !== null) {
	echo '<tr><td>Status</td><td align="left" style="white-space:normal' . ($state['stuck'] ? '; color:#c00' : '') . '">'
		. fH(($state['letter'] != '' ? $state['letter'] . ': ' : '') . $state['text']) . '</td></tr>';
}
if(!empty($study['reprocess_of'])) {
	echo '<tr><td>Reprocessed From</td><td align="left"><a href="resend.php?p=' . urlencode($study['reprocess_of']) . '">'
		. fH($study['reprocess_of']) . '</a></td></tr>';
}
if($bEditCopy || $bAnonCopy) {
	echo '<tr><td>' . ($bEditCopy ? 'Edited From' : 'Anonymized From') . '</td><td align="left"><a href="resend.php?p=' . urlencode($strCopyOf) . '">'
		. fH($strCopyOf) . '</a></td></tr>';
}
if($bHaveFiles && $bThisServer && is_file($strLocation . "/payload.json")) {
	echo '<tr><td>JSON File</td><td align="left"><a href="' . $strBase . '&j=1">View</a></td></tr>';
}
if($bHaveFiles && $bThisServer && is_file($strLocation . "/package.conf")) {
	echo '<tr><td>PKG File</td><td align="left"><a href="' . $strBase . '&k=1">View</a></td></tr>';
}
echo '</table><br>';

if($state !== null && $state['retry']) {
	echo '<p>Asked prim_server to move it on.  This page updates when that is done.</p>';
} elseif($state !== null && $state['stuck']) {
	echo '<form action="' . $strBase . '" method="post"><p style="color:#c00">' . fH($state['text'] . ($state['error'] != '' ? ': ' . $state['error'] : '.')) . '</p>'
		. '<p>Fix the cause first (a full disk, for example).  <button type="submit" name="moveretry" value="1">Try again</button></p></form>';
}

//Tag editing (tagedit.php) and anonymizing, from security level 240: this study's state, its copies, and the buttons.
if($bEditDraft) {
	echo '<h3>This is an ' . $strCopyKind . ' copy of ' . fH($strCopyOf) . ' that hasn\'t been sent.  It isn\'t processed by the rules:'
		. ' tick the destinations below and Send to selected.  Until it is sent, edits change this copy.</h3>';
} elseif($bEditCopy || $bAnonCopy) {
	echo '<p>This ' . $strCopyKind . ' copy of ' . fH($strCopyOf) . ' has been sent, so a further edit makes a new copy of it.</p>';
}
if($bAnonCopy) {
	//The warning from when it was made (images that may have details burned into the pixels).
	$arrMade = fRows("SELECT message FROM tag_edit WHERE action = 3 AND status = 2 AND draft_puid = " . $strPUIDq . " ORDER BY id DESC LIMIT 1;");
	$strMade = (string)($arrMade[0]['message'] ?? '');
	if(stripos($strMade, 'burned') !== false) {
		echo '<h3 style="color:#c00">' . fH($strMade) . '</h3><p>The pixel data isn\'t changed by anonymizing.  View the images (below) before sending this copy.</p>';
	}
}
$arrCopies = fRows("SELECT r.puid, (SELECT COUNT(*) FROM send s WHERE s.puid = r.puid) AS sends FROM receive r WHERE r.edit_of = " . $strPUIDq . " ORDER BY r.id;");
if($bCanEdit || !empty($arrCopies)) {
	echo '<table border="1"><tr><th colspan="2">Tag edits</th></tr>';
	foreach($arrCopies as $copy) {
		echo '<tr><td>Edited copy</td><td align="left"><a href="resend.php?p=' . urlencode($copy['puid']) . '">' . fH($copy['puid']) . '</a> '
			. ((int)$copy['sends'] == 0 ? '(not sent yet)' : '(sent)') . '</td></tr>';
	}
	if($bCanEdit && $bHaveFiles && $bThisServer) {
		echo '<tr><td colspan="2" style="text-align:left"><a class="button" href="tagedit.php?p=' . urlencode($strPUID) . '">Edit tags</a>'
			. ($bEditDraft ? '' : ' <small>Edits are made to a copy; this study isn\'t changed.</small>') . '</td></tr>';
	} elseif($bCanEdit && $bHaveFiles) {
		echo '<tr><td colspan="2" style="text-align:left"><small>Open this page on ' . fH($strStudyServer) . ' to edit its tags.</small></td></tr>';
	}
	echo '</table><br>';
}

//Anonymizing: the anonymized copies made from this study (by the button or a rule), and the button.
$arrAnon = fRows("SELECT t.id, t.options, t.trequest, t.requested_by, t.status, t.draft_puid, t.message,"
	. " (SELECT COUNT(*) FROM send s WHERE s.puid = t.draft_puid) AS sends FROM tag_edit t WHERE t.action = 3 AND t.puid = " . $strPUIDq . " ORDER BY t.id;");
if(!empty($arrAnonJust)) {
	$just = $arrAnonJust[0];
	if((int)$just['status'] < 2) {
		echo '<h3>Anonymizing...  This page refreshes until it is done.</h3>';
	} elseif((int)$just['status'] == 2) {
		echo '<h3' . (stripos((string)$just['message'], 'burned') !== false ? ' style="color:#c00"' : '') . '>Anonymized copy <a href="resend.php?p=' . urlencode($just['draft_puid']) . '">'
			. fH($just['draft_puid']) . '</a> made: ' . fH($just['message']) . '</h3>';
	} else {
		echo '<h3>Anonymizing failed: ' . fH($just['message']) . '</h3>';
	}
}
if($bCanEdit || !empty($arrAnon)) {
	$arrAnonState = [0 => 'Queued', 1 => 'Working', 2 => 'Done', 3 => 'Failed'];
	echo '<form action="' . $strBase . '" method="post">';
	echo '<table border="1"><tr><th colspan="5">Anonymize</th></tr>';
	if(!empty($arrAnon)) {
		echo '<tr><th>Requested</th><th>By</th><th>Options</th><th>Copy</th><th>Result</th></tr>';
	}
	foreach($arrAnon as $row) {
		$strCopy = '';
		if((string)$row['draft_puid'] != '') {
			$strCopy = '<a href="resend.php?p=' . urlencode($row['draft_puid']) . '">' . fH($row['draft_puid']) . '</a> '
				. ((int)$row['sends'] == 0 ? '(not sent yet)' : '(sent)');
		}
		$strState = $arrAnonState[(int)$row['status']] ?? ('State ' . (int)$row['status']);
		if((int)$row['status'] >= 2 && $row['message'] != '') {
			$strState .= ': ' . $row['message'];
		}
		echo '<tr><td>' . fH($row['trequest']) . '</td><td>' . fH($row['requested_by']) . '</td><td>' . fH($row['options']) . '</td><td>' . $strCopy
			. '</td><td style="white-space:normal; text-align:left">' . fH($strState) . '</td></tr>';
	}
	if($bCanEdit && $bHaveFiles && $bThisServer) {
		echo '<tr><td colspan="5" style="white-space:normal; text-align:left"><div style="width:0; min-width:100%"><small>'
			. 'Anonymize makes a copy of this study under a new PRIMAL ID with the patient\'s details taken out (DICOM PS3.15 basic profile):'
			. ' names, IDs, addresses, accession number, institution, physicians and comments removed; a random patient name and ID;'
			. ' new UIDs.  This study isn\'t changed.  The copy isn\'t sent: look at it, then send it from its page.'
			. '  The pixel data isn\'t changed: ultrasound, screen captures and other images with text burned in are flagged.</small></div></td></tr>';
		echo '<tr><td colspan="5" style="text-align:left">Dates: <select name="anon_dates">'
			. '<option value="blank">Remove</option><option value="shift">Move back a random number of days</option><option value="keep">Keep</option></select>'
			. ' &nbsp;<label><input type="checkbox" name="anon_patient" value="1"> Keep sex, age, size and weight</label>'
			. ' &nbsp;<label><input type="checkbox" name="anon_desc" value="1"> Keep descriptions, with names and IDs taken out</label>'
			. ' &nbsp;<label><input type="checkbox" name="anon_private" value="1"> Keep private tags (they may hold patient details)</label></td></tr>';
		echo '<tr><td colspan="5" style="text-align:left"><button type="submit" name="anonymize" value="1"'
			. (!empty($arrTagWaiting) ? ' disabled title="A request for this study is waiting."' : '')
			. ' onclick="return confirm(\'Make an anonymized copy of this study?\');">Anonymize</button></td></tr>';
	} elseif($bCanEdit && $bHaveFiles) {
		echo '<tr><td colspan="5" style="text-align:left"><small>Open this page on ' . fH($strStudyServer) . ' to anonymize it.</small></td></tr>';
	}
	echo '</table></form><br>';
}

if($strMessage != "") {
	echo '<h3>' . $strMessage . '</h3>';
}
if($strError != "") {
	echo '<h3>' . $strError . '</h3>';
}
if($strMissing != "") {
	echo '<h3>' . $strMissing . '</h3>';
}
if($bArchived) {
	echo fRestorePrompt($strPUID, $strBase, "view its images");
	echo '<p><small>A resend decrypts it by itself, then sends it.</small></p>';
}

//Send history.
$arrSends = fRows("SELECT tdest, tstartsend, tendsend, timages, complete, serror, sretry FROM send WHERE puid = " . $strPUIDq . " ORDER BY id;");
echo '<table border="1"><tr><th colspan="6">Send history</th></tr>';
echo '<tr><th>Destination</th><th>Queued</th><th>Finished</th><th># Images</th><th>Status</th><th>Tries</th></tr>';
if(empty($arrSends)) {
	echo '<tr><td colspan="6">Not sent anywhere yet.</td></tr>';
}
foreach($arrSends as $row) {
	$strState = $arrSendState[(int)$row['complete']] ?? ("State " . (int)$row['complete']);
	if((int)$row['serror'] == 1 && (int)$row['complete'] != 2) {
		$strState .= " (last try failed; retrying)";
	}
	echo '<tr><td>' . fH($row['tdest']) . '</td><td>' . fH($row['tstartsend']) . '</td><td>' . fH($row['tendsend']) . '</td><td>'
		. fH($row['timages']) . '</td><td>' . fH($strState) . '</td><td>' . (int)$row['sretry'] . '</td></tr>';
}
echo '</table><br>';

//Destinations to resend to: the active ones of the study's organization.  prim_server resends only to a
//destination whose send_org is the study's org (the last three characters of its accession number).  An
//archived study whose files are gone can be resent too: prim_server decrypts the archive copy first.
if($bHaveFiles || $bArchived) {
	$strOrg = $study['org'] ?? substr((string)($study['AccessionNum'] ?? ""), -3);
	$strDestNote = "";
	//Destinations belong to a receiver, so the same one set up on two receivers is two rows: list each target
	//once, the study's own receiver's row first choice.  Rows with the same name but a different target are
	//both kept, each labeled with its receiver.
	$strStudyRec = (string)strtok($strPUID, '_');
	$arrAll = fRows("SELECT s.conf_send_id, s.conf_rec_id, r.conf_name AS rec_name, s.send_name, s.send_type, s.send_aec, s.send_hip, s.send_port, s.send_comp_level, s.send_arc_dir"
		. " FROM conf_send s LEFT JOIN conf_rec r ON r.conf_rec_id = s.conf_rec_id"
		. " WHERE s.active = 1 AND s.send_org = " . fQ($strOrg) . " AND s.send_name NOT LIKE '!%' ORDER BY s.send_order, s.send_name, s.conf_send_id;");
	$arrByTarget = array();
	foreach($arrAll as $row) {
		$strKey = implode("\x1f", array($row['send_name'], $row['send_type'], $row['send_aec'], $row['send_hip'], $row['send_port'], $row['send_comp_level'],
			$row['send_type'] == '4' ? rtrim((string)$row['send_arc_dir'], '/') : ''));
		if(!isset($arrByTarget[$strKey]) || ((string)$row['conf_rec_id'] === $strStudyRec && (string)$arrByTarget[$strKey]['conf_rec_id'] !== $strStudyRec)) {
			$arrByTarget[$strKey] = $row;
		}
	}
	$arrDests = array_values($arrByTarget);
	$arrNameCount = array_count_values(array_map('strval', array_column($arrDests, 'send_name')));
	foreach($arrDests as &$row) {
		$row['label'] = $row['send_name'] . ($arrNameCount[(string)$row['send_name']] > 1 ? ' (receiver ' . ($row['rec_name'] ?? $row['conf_rec_id']) . ')' : '');
	}
	unset($row);
	if(empty($arrDests)) {
		$strDestNote = "No active destination has organization " . fH($strOrg != "" ? $strOrg : "(none)") . ", the study's organization (the end of its accession number).  prim_server resends only to destinations of the study's organization.";
	}
	echo '<form action="' . $strBase . '" method="post">';
	echo '<table border="1"><tr><th colspan="6">' . ($bEditDraft ? 'Send' : 'Resend') . '</th></tr>';
	echo '<tr><th>Send</th><th>Destination</th><th>AEC</th><th>Hostname/IP</th><th>Port</th><th>Compression Level</th></tr>';
	if(empty($arrDests)) {
		echo '<tr><td colspan="6">No active destinations to send to.</td></tr>';
	}
	foreach($arrDests as $row) {
		$strBox = 'dest' . (int)$row['conf_send_id'];
		echo '<tr><td><input type="checkbox" name="dests[]" id="' . $strBox . '" value="' . (int)$row['conf_send_id'] . '"></td>'
			. '<td><label for="' . $strBox . '">' . fH($row['label']) . '</label></td><td>' . fH($row['send_aec']) . '</td><td>' . fH($row['send_hip']) . '</td><td>'
			. fH($row['send_port']) . '</td><td>' . fH($row['send_comp_level']) . '</td></tr>';
	}
	if(!empty($arrDests)) {
		echo '<tr><td colspan="6" style="text-align:left"><button type="submit" name="send" value="1"'
			. ($bEditDraft ? ' onclick="return confirm(\'Send this ' . $strCopyKind . ' copy?  Once it is sent, a further edit makes a new copy.\');"' : '')
			. '>Send to selected</button>'
			. ($bEditDraft ? ' <small>Sending locks this copy: a further edit makes a new copy.</small>' : '') . '</td></tr>';
	}
	echo '</table>';
	echo '<input type="hidden" name="resend" value="1">';
	echo '</form>';
	if($strDestNote != "") {
		echo $strDestNote . '<br>';
	}
	echo '<br>';
}

//Reprocessing: this study's requests and the PRIMAL IDs they made, and the button.
$arrReproc = fRows("SELECT trequest, requested_by, tdone, status, new_puid, message FROM reprocess WHERE puid = " . $strPUIDq . " ORDER BY id;");
if($bHaveFiles || !empty($arrReproc)) {
	$arrReprocState = [0 => "Queued", 1 => "Copying", 2 => "Done", 3 => "Failed"];
	echo '<form action="' . $strBase . '" method="post">';
	echo '<table border="1"><tr><th colspan="5">Reprocessing</th></tr>';
	echo '<tr><th>Requested</th><th>By</th><th>Finished</th><th>Status</th><th>New PRIMAL ID</th></tr>';
	if(empty($arrReproc)) {
		echo '<tr><td colspan="5">Not reprocessed.</td></tr>';
	}
	foreach($arrReproc as $row) {
		$strState = $arrReprocState[(int)$row['status']] ?? ("State " . (int)$row['status']);
		if((int)$row['status'] == 3 && $row['message'] != "") {
			$strState .= ": " . $row['message'];
		}
		$strNew = ($row['new_puid'] != "") ? '<a href="resend.php?p=' . urlencode($row['new_puid']) . '">' . fH($row['new_puid']) . '</a>' : '';
		echo '<tr><td>' . fH($row['trequest']) . '</td><td>' . fH($row['requested_by']) . '</td><td>' . fH($row['tdone']) . '</td><td>'
			. fH($strState) . '</td><td>' . $strNew . '</td></tr>';
	}
	if($bHaveFiles) {
		$strNote = $bBusy ? 'The study is still being received or processed.' : (!empty($arrWaiting) ? 'A reprocess is waiting.'
			: ($bEditDraft ? 'An ' . $strCopyKind . ' copy that hasn\'t been sent isn\'t processed; send it below.' : ''));
		echo '<tr><td colspan="5" style="white-space:normal; text-align:left"><div style="width:0; min-width:100%"><small>'
			. 'Reprocess copies the study\'s images, as they are now, under a new PRIMAL ID, and runs that through the receiver\'s rules'
			. ' and sends it again, like a new receive.  Nothing earlier processing did is undone, and this PRIMAL ID is unchanged.</small></div></td></tr>';
		echo '<tr><td colspan="5"><button type="submit" name="reprocess" value="1"' . ($strNote != '' ? ' disabled title="' . fH($strNote) . '"' : '')
			. ' onclick="return confirm(\'Reprocess this study under a new PRIMAL ID and send it again?\');">Reprocess</button>'
			. ($strNote != '' ? ' <small>' . fH($strNote) . '</small>' : '') . '</td></tr>';
	}
	echo '</table>';
	echo '</form><br>';
}

//Series and images.
$strOpen = fUidParam('e');
$strDump = fUidParam('v');
$strView = fUidParam('z');
$arrSeries = fRows("SELECT i.SERIUID, COUNT(*) AS numimg, MAX(s.SeriesDesc) AS SeriesDesc, MAX(s.Modality) AS Modality FROM image i"
	. " LEFT JOIN series s ON s.puid = i.puid AND s.SERIUID = i.SERIUID WHERE i.puid = " . $strPUIDq . " GROUP BY i.SERIUID ORDER BY MIN(i.ifilename);");
$arrImages = [];
if($strOpen != "") {
	$arrImages = fRows("SELECT SOPIUID, ifilename, ilocation, fkey FROM image WHERE puid = " . $strPUIDq . " AND SERIUID = " . fQ($strOpen) . " ORDER BY ifilename;");
}
echo '<table border="1">';
echo '<tr><th>Series Instance UID</th><th>Modality</th><th>Series Description</th><th># Images</th></tr>';
foreach($arrSeries as $series) {
	$bOpen = ($series['SERIUID'] == $strOpen);
	echo $bOpen ? '<tr style="background-color:#886A08;">' : '<tr>';
	echo '<td><a href="' . $strBase . ($bOpen ? '' : '&e=' . urlencode($series['SERIUID'])) . '">' . fH($series['SERIUID']) . '</a></td>';
	echo '<td>' . fH($series['Modality']) . '</td><td>' . fH($series['SeriesDesc']) . '</td><td>' . (int)$series['numimg'] . '</td></tr>';
	if($bOpen) {
		foreach($arrImages as $image) {
			$bSel = ($image['SOPIUID'] == $strDump || $image['SOPIUID'] == $strView);
			echo $bSel ? '<tr style="background-color:#886A08;">' : '<tr>';
			$strLink = $strBase . '&e=' . urlencode($strOpen);
			echo '<td colspan="2"><a href="' . $strLink . '&v=' . urlencode($image['SOPIUID']) . '">' . fH($image['ifilename']) . '</a></td>';
			echo '<td><a href="' . $strLink . '&z=' . urlencode($image['SOPIUID']) . '">View</a></td></tr>';
		}
	}
}
echo '</table><br>';
Display_Footer();
echo '</div>';

//The right-hand panel: a file or an image.
$strPanel = "";
$strSOP = ($strDump != "") ? $strDump : $strView;
if(!$bHaveFiles || !$bThisServer) {
	if(isset($_GET['j']) || isset($_GET['k']) || $strSOP != "") {
		$strPanel = ($bArchived && $strSOP != "") ? fRestorePrompt($strPUID, $strBase . '&e=' . urlencode($strOpen) . ($strDump != "" ? '&v=' . urlencode($strDump) : '&z=' . urlencode($strView)), "view this image") : "The study's files are " . ($bHaveFiles ? "on " . fH($strStudyServer) . "; open this page there to see them." : "no longer stored.");
	}
} elseif(isset($_GET['j'])) {
	$strText = (string)@file_get_contents($strLocation . "/payload.json");
	$arrJson = json_decode($strText, true);
	$strPanel = '<table style="table-layout: fixed; width: 1000px"><tr><th>JSON Payload</th></tr><tr><td align="left"><pre>'
		. fH($arrJson !== null ? json_encode($arrJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $strText)
		. '</pre></td></tr></table>';
} elseif(isset($_GET['k'])) {
	$strPanel = '<table style="table-layout: fixed; width: 1000px"><tr><th>PKG File</th></tr><tr><td align="left"><pre>'
		. fH((string)@file_get_contents($strLocation . "/package.conf")) . '</pre></td></tr></table>';
} elseif($strSOP != "") {
	$intPos = -1;
	foreach($arrImages as $intIdx => $image) {
		if($image['SOPIUID'] == $strSOP) {
			$intPos = $intIdx;
		}
	}
	if($intPos < 0) {
		$strPanel = "Open the image's series first.";
	} else {
		$image = $arrImages[$intPos];
		$strFile = rtrim($image['ilocation'], '/') . '/' . $image['ifilename'];
		$strNav = '(' . ($intPos + 1) . ' of ' . count($arrImages) . ')';
		if($strView != "") {
			$strLink = $strBase . '&e=' . urlencode($strOpen) . '&z=';
			if($intPos > 0) {
				$strNav = '<a href="' . $strLink . urlencode($arrImages[$intPos - 1]['SOPIUID']) . '">&lt;</a> ' . $strNav;
			}
			if($intPos < count($arrImages) - 1) {
				$strNav .= ' <a href="' . $strLink . urlencode($arrImages[$intPos + 1]['SOPIUID']) . '">&gt;</a>';
			}
		}
		$strPanel = '<table style="width: 100%"><tr><th>Series Description</th><th>Image number</th></tr><tr><td>';
		foreach($arrSeries as $series) {
			if($series['SERIUID'] == $strOpen) {
				$strPanel .= fH($series['SeriesDesc']);
			}
		}
		$strPanel .= '</td><td>' . $strNav . '</td></tr></table>';
		if((string)$image['fkey'] != "" && (string)$image['fkey'] != "0") {
			$strPanel .= "<br>This image is stored encrypted, so it can't be shown here.";
		} elseif(!is_file($strFile)) {
			$strPanel .= "<br>The file " . fH($strFile) . " is missing.";
		} elseif($strDump != "") {
			$arrOut = [];
			exec(PRIMAL_BIN . "/dcmdump " . escapeshellarg($strFile) . " 2>&1", $arrOut, $intRet);
			$strPanel .= '<pre>' . fH(implode("\n", $arrOut)) . '</pre><a href="' . $strBase . '&e=' . urlencode($strOpen) . '">Back</a>'
				. ((int)($_SESSION['login_sec_level'] ?? 0) >= 240 ? '  <a class="button" href="tagedit.php?p=' . urlencode($strPUID) . '&s=' . urlencode($strSOP) . '">Edit tags</a>' : '')
				. '<br><br>';
		} else {
			//Converted to a temporary JPEG, sent inline and deleted: no copies of patient images are left behind.
			$strJpg = tempnam(sys_get_temp_dir(), 'primal');
			$arrOut = [];
			exec(PRIMAL_BIN . "/dcmj2pnm +oj " . escapeshellarg($strFile) . " " . escapeshellarg($strJpg) . " 2>&1", $arrOut, $intRet);
			$strData = ($intRet == 0) ? @file_get_contents($strJpg) : false;
			@unlink($strJpg);
			if($strData !== false && $strData != "") {
				$strPanel .= '<img src="data:image/jpeg;base64,' . base64_encode($strData) . '" alt="Image" width="600"><br>';
			} else {
				$strPanel .= '<pre>' . fH(implode("\n", $arrOut)) . '</pre>';
			}
		}
	}
}
if($strPanel != "") {
	echo '<div style="float:left; margin-left: 10px; border-style: solid; border-width: 3px;" id="divright">' . $strPanel . '</div>';
}
echo '</div>';
echo '</BODY>';
echo '</HTML>';
?>
