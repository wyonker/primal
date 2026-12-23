<?php
	//License GPLv3
	//Version 1.02.02
	//2026-12-23
	//Editing a study's DICOM tags.  An edit never changes the study it is made on: the prim_server that
	//holds the study copies it under a new PRIMAL ID (an edited copy, receive.edit_of) and changes the copy
	//(fTagEditRequests).  Until that copy is sent, further edits change the same copy; once it has been
	//sent, an edit makes a new copy from it.  An edited copy isn't processed by the rules: it is sent only
	//to the destinations picked on its study page (resend.php).  A common set of tags is shown; "Show all
	//editable" adds every other tag of the image that can be edited.  Every value is checked against its VR
	//here and again by prim_server.  Security level 240 and up.  An anonymized copy (receive.anon_of) that
	//hasn't been sent is treated the same way: edits change it directly.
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

require_once('config.php');
require_once('functions.php');

//The security level needed to edit tags (Setup needs 250).
define('TAGEDIT_LEVEL', 240);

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
function fPage($strBody) {
	echo '<HTML><HEAD><TITLE>PRIMAL Web Interface</TITLE><link rel="stylesheet" href="default.css"></HEAD><BODY>';
	Display_Header2();
	echo '<br>' . $strBody . '</BODY></HTML>';
	exit();
}

//The VRs that can be edited, and the most characters a value may have (0: no fixed limit).
$arrEditVR = ['AE' => 16, 'AS' => 4, 'CS' => 16, 'DA' => 8, 'DS' => 16, 'DT' => 26, 'IS' => 12, 'LO' => 64, 'LT' => 10240,
	'PN' => 64, 'SH' => 16, 'ST' => 1024, 'TM' => 14, 'UC' => 0, 'UR' => 0, 'UT' => 0,
	'US' => 0, 'SS' => 0, 'UL' => 0, 'SL' => 0, 'FL' => 0, 'FD' => 0];

//The common tags, always shown: tag => array(name, VR, scope).  Scope 1 is the whole study, 2 the series.
$arrCommon = [
	'0010,0010' => ["Patient's Name", 'PN', 1],
	'0010,0020' => ['Patient ID', 'LO', 1],
	'0010,0030' => ["Patient's Birth Date", 'DA', 1],
	'0010,0040' => ["Patient's Sex", 'CS', 1],
	'0008,0050' => ['Accession Number', 'SH', 1],
	'0008,1030' => ['Study Description', 'LO', 1],
	'0008,0090' => ["Referring Physician's Name", 'PN', 1],
	'0008,103E' => ['Series Description', 'LO', 2]];
//Tags of the series level (the others default to the whole study).
$arrSeriesTags = ['0008,0021', '0008,0031', '0008,0060', '0008,103E', '0018,0015', '0018,5100', '0020,0011', '0020,0060'];
$arrScopeName = [1 => 'Whole study', 2 => 'This series', 3 => 'This image'];

//Whether a tag may be edited at all (as prim_server's fTagEditTag): a standard element of the data set, not
//a group length, the meta header or Specific Character Set, with an editable VR.
function fTagEditable($strTag, $strVR) {
	global $arrEditVR;
	if(!preg_match('/^([0-9A-F]{4}),([0-9A-F]{4})$/', $strTag, $m)) {
		return false;
	}
	$intGroup = hexdec($m[1]);
	return $intGroup % 2 == 0 && $intGroup > 2 && $m[2] != '0000' && $strTag != '0008,0005' && isset($arrEditVR[$strVR]);
}

//Why a value doesn't suit a VR, or '' if it does: the same checks as prim_server's fTagEditValue.
function fTagValueError($strVR, $strValue) {
	global $arrEditVR;
	$bText = in_array($strVR, ['LT', 'ST', 'UT']);
	$bSingle = $bText || $strVR == 'UR';
	$bNonAscii = $bText || in_array($strVR, ['LO', 'SH', 'PN', 'UC']);
	$bBinary = in_array($strVR, ['US', 'SS', 'UL', 'SL', 'FL', 'FD']);
	if(!mb_check_encoding($strValue, 'UTF-8')) {
		return 'the value isn\'t valid text';
	}
	if(!$bNonAscii && preg_match('/[\x80-\xFF]/', $strValue)) {
		return 'a ' . $strVR . ' value may only have plain ASCII characters';
	}
	if(preg_match($bText ? '/[\x00-\x08\x0B\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', $strValue)) {
		return 'the value has a control character';
	}
	$arrValues = $bSingle ? [$strValue] : explode('\\', $strValue);
	$fDate = function($y, $m, $d) {
		return $m >= 1 && $m <= 12 && $d >= 1 && checkdate($m, $d, $y);
	};
	$strTime = '/^([01][0-9]|2[0-3])([0-5][0-9]([0-5][0-9]|60)?(\.[0-9]{1,6})?)?$/';
	foreach($arrValues as $v) {
		$t = trim($v, ' ');
		if($t === '') {
			if($bBinary && count($arrValues) > 1) {
				return 'each of several ' . $strVR . ' values must be a number';
			}
			continue;
		}
		$intChars = mb_strlen($v, 'UTF-8');
		$intMax = $arrEditVR[$strVR];
		$bOK = true;
		switch($strVR) {
			case 'AE': $bOK = $intChars <= 16; $strRule = 'at most 16 characters'; break;
			case 'AS': $bOK = (bool)preg_match('/^[0-9]{3}[DWMY]$/', $t); $strRule = 'nnnD, nnnW, nnnM or nnnY (an age)'; break;
			case 'CS': $bOK = $intChars <= 16 && preg_match('/^[A-Z0-9 _]*$/', $v); $strRule = 'at most 16 characters: capital letters, digits, space and _'; break;
			case 'DA':
				$bOK = preg_match('/^[0-9]{8}$/', $t) && $fDate((int)substr($t, 0, 4), (int)substr($t, 4, 2), (int)substr($t, 6, 2));
				$strRule = 'a date, YYYYMMDD';
				break;
			case 'DT':
				$bOK = false;
				if(preg_match('/^([0-9]{4})(([0-9]{2})(([0-9]{2})(.*?))?)?([+-][0-9]{4})?$/', $t, $m)) {
					$bOK = true;
					if(isset($m[3]) && $m[3] !== '') {
						$bOK = (int)$m[3] >= 1 && (int)$m[3] <= 12;
					}
					if($bOK && isset($m[5]) && $m[5] !== '') {
						$bOK = $fDate((int)$m[1], (int)$m[3], (int)$m[5]);
					}
					if($bOK && isset($m[6]) && $m[6] !== '') {
						$bOK = (bool)preg_match($strTime, $m[6]);
					}
				}
				$strRule = 'a date and time, YYYYMMDDHHMMSS.FFFFFF&ZZXX (the later parts optional)';
				break;
			case 'DS':
				$bOK = $intChars <= 16 && preg_match('/^[0-9+\-.eE]+$/', $t) && is_numeric($t);
				$strRule = 'a decimal number of at most 16 characters';
				break;
			case 'IS':
				$bOK = $intChars <= 12 && preg_match('/^[+-]?[0-9]+$/', $t) && (int)$t >= -2147483648 && (int)$t <= 2147483647;
				$strRule = 'a whole number of at most 12 characters';
				break;
			case 'LO': case 'SH': case 'ST': case 'LT':
				$bOK = $intChars <= $intMax;
				$strRule = 'at most ' . $intMax . ' characters';
				break;
			case 'UT': case 'UC': $bOK = $intChars <= 1000000; $strRule = 'at most 1000000 characters'; break;
			case 'UR': $bOK = strlen($v) <= 1000000 && !preg_match('/[ \\\\]/', $v); $strRule = 'a URI, without spaces'; break;
			case 'PN':
				$arrGroups = explode('=', $v);
				$bOK = count($arrGroups) <= 3;
				foreach($arrGroups as $strGroup) {
					$bOK = $bOK && mb_strlen($strGroup, 'UTF-8') <= 64 && substr_count($strGroup, '^') <= 4;
				}
				$strRule = 'a name: at most 5 parts separated by ^ (Family^Given^Middle^Prefix^Suffix), up to 64 characters';
				break;
			case 'TM': $bOK = (bool)preg_match($strTime, $t); $strRule = 'a time, HHMMSS.FFFFFF (the later parts optional)'; break;
			case 'US': $bOK = preg_match('/^\+?[0-9]{1,18}$/', $t) && (int)$t <= 65535; $strRule = 'a whole number from 0 to 65535'; break;
			case 'SS': $bOK = preg_match('/^[+-]?[0-9]{1,18}$/', $t) && (int)$t >= -32768 && (int)$t <= 32767; $strRule = 'a whole number from -32768 to 32767'; break;
			case 'UL': $bOK = preg_match('/^\+?[0-9]{1,18}$/', $t) && (int)$t <= 4294967295; $strRule = 'a whole number from 0 to 4294967295'; break;
			case 'SL': $bOK = preg_match('/^[+-]?[0-9]{1,18}$/', $t) && (int)$t >= -2147483648 && (int)$t <= 2147483647; $strRule = 'a whole number from -2147483648 to 2147483647'; break;
			case 'FL': case 'FD': $bOK = preg_match('/^[0-9+\-.eE]+$/', $t) && is_numeric($t) && is_finite((float)$t); $strRule = 'a number'; break;
			default: $bOK = false; $strRule = 'an editable VR';
		}
		if(!$bOK) {
			return '\'' . $v . '\' isn\'t valid for VR ' . $strVR . ': it must be ' . $strRule;
		}
	}
	return '';
}

//The top-level elements of a DICOM file, from dcmdump (values in UTF-8): tag => array(VR, value, name,
//present).  The meta header and sequences' contents aren't included.
function fDumpElements($strFile) {
	$arrOut = [];
	exec(PRIMAL_BIN . '/dcmdump -q +L +U8 ' . escapeshellarg($strFile) . ' 2>/dev/null', $arrOut);
	$arrElements = [];
	foreach($arrOut as $strLine) {
		if(!preg_match('/^\(([0-9a-fA-F]{4}),([0-9a-fA-F]{4})\) ([A-Za-z]{2}) (.*?)\s+#\s*\d+,\s*\d+\s+(\S+)\s*$/', $strLine, $m)) {
			continue;
		}
		$strTag = strtoupper($m[1] . ',' . $m[2]);
		if(substr($strTag, 0, 4) == '0002') {
			continue;
		}
		$strValue = $m[4];
		if($strValue == '(no value available)') {
			$strValue = '';
		} elseif(strlen($strValue) >= 2 && $strValue[0] == '[' && substr($strValue, -1) == ']') {
			$strValue = substr($strValue, 1, -1);
		} elseif(isset($strValue[0]) && ($strValue[0] == '(' || $strValue[0] == '=')) {
			$strValue = '';   //Sequences and UIDs shown by name: not editable anyway.
		}
		$arrElements[$strTag] = [strtoupper($m[3]), $strValue, $m[5], true];
	}
	return $arrElements;
}

if((int)($_SESSION['login_sec_level'] ?? 0) < TAGEDIT_LEVEL) {
	fPage('<h3>Editing tags needs security level ' . TAGEDIT_LEVEL . ' or higher.</h3><a href="index.php">Main Page</a>');
}

//The PRIMAL ID: "<receiver>_<date>_<time>".
$strPUID = isset($_GET['p']) ? $_GET['p'] : "";
if(!preg_match('/^[0-9A-Za-z][0-9A-Za-z_.-]{0,31}$/', $strPUID)) {
	fPage('<h3>Error:  The PRIMAL ID is missing or invalid.</h3><a href="index.php">Main Page</a>');
}
$strPUIDq = fQ($strPUID);
$strBack = 'resend.php?p=' . urlencode($strPUID);
$strSelf = 'tagedit.php?p=' . urlencode($strPUID);

//A request just made (q): its state.  While it is waiting the page reloads itself.
$arrJust = [];
if(isset($_GET['q']) && ctype_digit((string)$_GET['q'])) {
	$arrJust = fRows("SELECT id, action, status, draft_puid, message FROM tag_edit WHERE id = " . (int)$_GET['q'] . " AND (puid = " . $strPUIDq . " OR draft_puid = " . $strPUIDq . ");");
}
//A deleted copy has no rows left: say so, with a way back to the study it was copied from.
if(!empty($arrJust) && (int)$arrJust[0]['action'] == 2 && (int)$arrJust[0]['status'] == 2) {
	fPage('<h3>The edited copy ' . fH($strPUID) . ' has been deleted.</h3><a href="index.php">Main Page</a>');
}

//The user's receivers.  The answer is the same for a study that isn't there.
$arrRec = fRows("SELECT rec_id FROM receive WHERE puid = " . $strPUIDq . " LIMIT 1;");
if(empty($arrRec) || !fReceiverAllowed($arrRec[0]['rec_id'], $strPUID)) {
	fPage('<h3>Error:  There is no study with PRIMAL ID ' . fH($strPUID) . ' that you have access to.</h3><a href="index.php">Main Page</a>');
}

$arrStudy = fRows("SELECT r.servername, r.edit_of, r.anon_of, r.complete AS rcomplete, p.complete AS pcomplete, t.AccessionNum, a.pname, a.pid"
	. " FROM receive r LEFT JOIN process p ON p.puid = r.puid AND p.servername = r.servername"
	. " LEFT JOIN study t ON t.ID = r.studyID LEFT JOIN patient a ON a.id = r.upid WHERE r.puid = " . $strPUIDq . " LIMIT 1;");
if(empty($arrStudy)) {
	fPage('<h3>Error:  There is no study with PRIMAL ID ' . fH($strPUID) . '.</h3><a href="index.php">Main Page</a>');
}
$study = $arrStudy[0];
$arrImages = fRows("SELECT SOPIUID, SERIUID, ifilename, ilocation, fkey FROM image WHERE puid = " . $strPUIDq . " ORDER BY ifilename;");
$strLocation = $arrImages[0]['ilocation'] ?? '';
$strServer = $study['servername'];
$bThisServer = ($strServer == '' || $strServer == fPrimalServerName());
$bBusy = ((int)$study['rcomplete'] == 0) || ($study['pcomplete'] !== null && (int)$study['pcomplete'] == 0);
$bEncrypted = false;
foreach($arrImages as $image) {
	if((string)$image['fkey'] != '' && (string)$image['fkey'] != '0') {
		$bEncrypted = true;
	}
}
$arrSends = fRows("SELECT COUNT(*) AS n FROM send WHERE puid = " . $strPUIDq . ";");
$bCopy = ((string)$study['edit_of'] != '') || ((string)$study['anon_of'] != '');
$bDraft = $bCopy && (int)($arrSends[0]['n'] ?? 0) == 0;
//An unsent edited copy of this study: edit that instead of making another.
$arrDraftOf = $bDraft ? [] : fRows("SELECT r.puid FROM receive r WHERE r.edit_of = " . $strPUIDq
	. " AND NOT EXISTS (SELECT 1 FROM send s WHERE s.puid = r.puid) ORDER BY r.id DESC LIMIT 1;");
$strDraftOf = $arrDraftOf[0]['puid'] ?? '';
//A request for this study (or made on it) still waiting.
$arrWaiting = fRows("SELECT id FROM tag_edit WHERE status < 2 AND (puid = " . $strPUIDq . " OR draft_puid = " . $strPUIDq
	. ($strDraftOf != '' ? " OR puid = " . fQ($strDraftOf) : "") . ") LIMIT 1;");

//Why editing isn't possible now, or ''.  An archived study whose files are gone can be decrypted back first.
$strCant = '';
$bArchived = false;
if(!$bThisServer) {
	$strCant = "This study's files are on " . fH($strServer) . ": open this page there to edit its tags.";
} elseif(empty($arrImages) || ($strGone = fStudyFilesGone($strPUID, $strServer, $strLocation, true)) != '') {
	$bArchived = fStudyArchived($strPUID);
	$strCant = "This study's DICOM files are " . (($strGone ?? '') == 'm' ? "missing" : "no longer stored") . ($bArchived ? "." : ", so its tags can't be edited.");
} elseif($bEncrypted) {
	$strCant = "This study's images are stored encrypted, so their tags can't be edited.";
} elseif($bBusy) {
	$strCant = "This study is still being received or processed; its tags can be edited once that is done.";
} elseif(!empty($arrWaiting)) {
	$strCant = "An edit of this study is being applied; this page updates when it is done.";
} elseif($strDraftOf != '') {
	$strCant = 'This study already has an edited copy that hasn\'t been sent, <a href="tagedit.php?p=' . urlencode($strDraftOf) . '">' . fH($strDraftOf)
		. '</a>.  Edit that copy: it already has the earlier changes.';
}

//The image the values are read from: the one asked for (s), or the study's first.
$image = $arrImages[0] ?? [];
if(isset($_GET['s']) && preg_match('/^[0-9.]{1,68}$/', $_GET['s'])) {
	foreach($arrImages as $one) {
		if($one['SOPIUID'] == $_GET['s']) {
			$image = $one;
		}
	}
}
$bAll = isset($_GET['a']) && $_GET['a'] == '1';
$strSelfImage = $strSelf . (!empty($image) ? '&s=' . urlencode($image['SOPIUID']) : '');

//The tags shown: the common ones, then (Show all editable) every other editable one of the image.
if($_SERVER['REQUEST_METHOD'] != 'POST' && $strCant == '' && !empty($image)) {
	fAuditView('header_view', $strPUID, 'tag editing, image ' . $image['SOPIUID']);
}
$arrElements = ($strCant == '' && !empty($image)) ? fDumpElements(rtrim($image['ilocation'], '/') . '/' . $image['ifilename']) : [];
$arrShown = [];
foreach($arrCommon as $strTag => $arrOne) {
	$arrEl = $arrElements[$strTag] ?? [$arrOne[1], '', '', false];
	$arrShown[$strTag] = ['name' => $arrOne[0], 'vr' => $arrOne[1], 'value' => $arrEl[1], 'present' => $arrEl[3], 'scope' => $arrOne[2], 'common' => true];
}
if($bAll) {
	foreach($arrElements as $strTag => $arrEl) {
		if(isset($arrShown[$strTag]) || !fTagEditable($strTag, $arrEl[0])) {
			continue;
		}
		$arrShown[$strTag] = ['name' => $arrEl[2], 'vr' => $arrEl[0], 'value' => $arrEl[1], 'present' => true,
			'scope' => in_array($strTag, $arrSeriesTags) ? 2 : 1, 'common' => false];
	}
}

//Save: queue a tag_edit request with a row for each changed value.
$arrErrors = [];
$arrPosted = [];
$strMessage = '';
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['delete'])) {
	if(!$bDraft) {
		$strMessage = 'Only an edited copy that hasn\'t been sent can be deleted.';
	} elseif(!empty($arrWaiting)) {
		$strMessage = 'An edit of this copy is being applied; it can be deleted once that is done.';
	} else {
		$strQuery = "INSERT INTO tag_edit SET puid = " . $strPUIDq . ", servername = " . fQ($strServer != '' ? $strServer : fPrimalServerName())
			. ", action = 2, trequest = NOW(), requested_by = " . fQ(substr((string)($_SESSION['loginid'] ?? ''), 0, 36)) . ", status = 0;";
		if($conn->query($strQuery) === true) {
			$intID = (int)$conn->insert_id;
			fAudit('delete_copy', $strPUID);
			header("Location: " . $strSelf . "&q=" . $intID);
			exit();
		}
		$strMessage = 'Error:  The delete could not be queued: ' . fH($conn->error);
	}
} elseif($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save'])) {
	$arrPosted = (isset($_POST['v']) && is_array($_POST['v'])) ? $_POST['v'] : [];
	$arrScopes = (isset($_POST['sc']) && is_array($_POST['sc'])) ? $_POST['sc'] : [];
	$arrChanges = [];
	if($strCant != '') {
		$arrErrors[] = $strCant;
	} else {
		foreach($arrPosted as $strTag => $strValue) {
			$strTag = strtoupper((string)$strTag);
			$strValue = str_replace("\r\n", "\n", (string)$strValue);
			if(!isset($arrShown[$strTag])) {
				//Tags of the full list when the page was shown with it.
				$arrEl = $arrElements[$strTag] ?? null;
				if($arrEl === null || !fTagEditable($strTag, $arrEl[0])) {
					continue;
				}
				$arrShown[$strTag] = ['name' => $arrEl[2], 'vr' => $arrEl[0], 'value' => $arrEl[1], 'present' => true,
					'scope' => in_array($strTag, $arrSeriesTags) ? 2 : 1, 'common' => false];
			}
			$arrOne = $arrShown[$strTag];
			if($strValue === str_replace("\r\n", "\n", $arrOne['value'])) {
				continue;   //Unchanged.
			}
			$strError = fTagValueError($arrOne['vr'], $strValue);
			if($strError == '' && preg_match('/[\x80-\xFF]/', $strValue) && strpos($arrElements['0008,0005'][1] ?? '', 'ISO_IR 192') === false) {
				//prim_server writes the value as it is (UTF-8), so the image must be in UTF-8.
				$strError = 'the value has characters other than plain ASCII, but the image isn\'t in UTF-8 (Specific Character Set "'
					. ($arrElements['0008,0005'][1] ?? '') . '")';
			}
			if($strError != '') {
				$arrErrors[] = fH($arrOne['name'] . ' (' . $strTag . '): ' . $strError . '.');
				continue;
			}
			$intScope = $arrOne['common'] ? $arrOne['scope'] : (int)($arrScopes[$strTag] ?? $arrOne['scope']);
			if($intScope < 1 || $intScope > 3) {
				$intScope = 1;
			}
			$arrChanges[] = [$strTag, $arrOne['vr'], $intScope, $strValue];
		}
		if(empty($arrErrors) && empty($arrChanges)) {
			$arrErrors[] = 'Nothing was changed.';
		}
	}
	if(empty($arrErrors)) {
		$conn->begin_transaction();
		$bOK = $conn->query("INSERT INTO tag_edit SET puid = " . $strPUIDq . ", servername = " . fQ($strServer != '' ? $strServer : fPrimalServerName())
			. ", action = 1, trequest = NOW(), requested_by = " . fQ(substr((string)($_SESSION['loginid'] ?? ''), 0, 36)) . ", status = 0;") === true;
		$intID = (int)$conn->insert_id;
		foreach($arrChanges as $arrChange) {
			list($strTag, $strVR, $intScope, $strValue) = $arrChange;
			$bOK = $bOK && $conn->query("INSERT INTO tag_edit_change SET edit_id = " . $intID . ", tag = " . fQ($strTag) . ", vr = " . fQ($strVR)
				. ", scope = " . $intScope . ", seriuid = " . ($intScope == 2 ? fQ($image['SERIUID']) : "NULL")
				. ", sopiuid = " . ($intScope == 3 ? fQ($image['SOPIUID']) : "NULL") . ", new_value = " . fQ($strValue) . ";") === true;
		}
		if($bOK && $conn->commit()) {
			//Which tags, and what they apply to; the old and new values are in tag_edit_change and the studies.
			$arrSaid = [];
			foreach($arrChanges as $arrChange) {
				$arrSaid[] = '(' . $arrChange[0] . ') ' . ($arrShown[$arrChange[0]]['name'] ?? '') . ', ' . strtolower($arrScopeName[$arrChange[2]]);
			}
			fAudit('edit', $strPUID, implode('; ', $arrSaid));
			header("Location: " . $strSelf . "&q=" . $intID);
			exit();
		}
		$conn->rollback();
		$arrErrors[] = 'Error:  The edit could not be queued: ' . fH($conn->error);
	}
}

//Decrypt (a form post): queue a restore of the archived study for the server that holds it.
if($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['restore']) && $bArchived) {
	$strWhy = fQueueRestore($strPUID, $strServer, 'edit');
	if($strWhy == '') {
		header("Location: " . $strSelf);
		exit();
	}
	$strMessage = 'Error:  The decrypting could not be queued: ' . fH($strWhy);
}
$arrRestore = $bArchived ? fStudyRestore($strPUID) : null;
$bRestoring = ($arrRestore !== null && (int)$arrRestore['status'] < 2);

echo '<HTML><HEAD><TITLE>PRIMAL Web Interface</TITLE><link rel="stylesheet" href="default.css">';
if(!empty($arrJust) && (int)$arrJust[0]['status'] < 2 || $bRestoring) {
	echo '<meta http-equiv="refresh" content="3">';
}
echo '</HEAD><BODY>';
Display_Header2();
echo '<br>';
echo '<h3>Edit tags: ' . fH($study['pname']) . ' (' . fH($study['pid']) . '), accession ' . fH($study['AccessionNum']) . '</h3>';
echo '<p>PRIMAL ID <a href="' . fH($strBack) . '">' . fH($strPUID) . '</a>';
if($bCopy) {
	$strFrom = ((string)$study['edit_of'] != '') ? $study['edit_of'] : $study['anon_of'];
	echo ((string)$study['edit_of'] != '' ? ', an edited copy of ' : ', an anonymized copy of ') . '<a href="resend.php?p=' . urlencode($strFrom) . '">' . fH($strFrom) . '</a>';
}
echo '.  <a href="' . fH($strBack) . '">Back to the study</a></p>';

//The request just made.
if(!empty($arrJust)) {
	$just = $arrJust[0];
	$intStatus = (int)$just['status'];
	if($intStatus < 2) {
		echo '<h3>' . ((int)$just['action'] == 2 ? 'Deleting the copy' : 'Applying the edit') . '... ' . fH($strServer) . ' does it within a few seconds.</h3>';
	} elseif($intStatus == 2) {
		$strDraft = (string)$just['draft_puid'];
		echo '<h3>Done: ' . fH($just['message']) . '</h3>';
		if($strDraft != '' && $strDraft != $strPUID) {
			echo '<p>The changes are in the edited copy <a href="tagedit.php?p=' . urlencode($strDraft) . '">' . fH($strDraft) . '</a>'
				. ' (<a href="resend.php?p=' . urlencode($strDraft) . '">its study page</a>, where it is sent).  This study isn\'t changed.</p>';
		} else {
			echo '<p>Send it from <a href="' . fH($strBack) . '">its study page</a> once it is right.</p>';
		}
	} else {
		echo '<h3>The edit failed: ' . fH($just['message']) . '</h3>';
	}
}
foreach($arrErrors as $strError) {
	echo '<h3 class="error">' . $strError . '</h3>';
}
if($strMessage != '') {
	echo '<h3>' . $strMessage . '</h3>';
}

if($strCant != '') {
	echo '<h3>' . $strCant . '</h3>';
	if($bArchived) {
		echo fRestorePrompt($strPUID, $strSelf, "edit its tags");
	}
} else {
	if($bDraft) {
		echo '<p>This is an edited copy that hasn\'t been sent: changes are made to it directly.  Once it has been sent, a further edit makes a new copy.</p>';
	} else {
		echo '<p>Changes are made to a <b>copy</b> of this study under a new PRIMAL ID; this study isn\'t changed.  The copy isn\'t processed or sent'
			. ' on its own: send it from its study page when it is right.  Further edits change the same copy until it is sent.</p>';
	}
	$strSeriesDesc = '';
	foreach(fRows("SELECT SeriesDesc FROM series WHERE puid = " . $strPUIDq . " AND SERIUID = " . fQ($image['SERIUID']) . " LIMIT 1;") as $row) {
		$strSeriesDesc = $row['SeriesDesc'];
	}
	echo '<p>Values are from image ' . fH($image['ifilename']) . ($strSeriesDesc != '' ? ' (series ' . fH($strSeriesDesc) . ')' : '')
		. '; "This series" and "This image" mean that one.</p>';
	echo '<form action="' . fH($strSelfImage . ($bAll ? '&a=1' : '')) . '" method="post">';
	echo '<table border="1"><tr><th>Tag</th><th>Name</th><th>VR</th><th>Value</th><th>Applies to</th></tr>';
	foreach($arrShown as $strTag => $arrOne) {
		$strValue = array_key_exists($strTag, $arrPosted) ? (string)$arrPosted[$strTag] : $arrOne['value'];
		$bLong = in_array($arrOne['vr'], ['LT', 'ST', 'UT']);
		echo '<tr><td>(' . fH($strTag) . ')</td><td style="text-align:left">' . fH($arrOne['name']) . ($arrOne['present'] ? '' : ' <small>(not in the image)</small>')
			. '</td><td>' . fH($arrOne['vr']) . '</td><td style="text-align:left">';
		if($bLong) {
			echo '<textarea name="v[' . fH($strTag) . ']" rows="3" cols="50">' . fH($strValue) . '</textarea>';
		} else {
			echo '<input type="text" name="v[' . fH($strTag) . ']" size="40" value="' . fH($strValue) . '">';
		}
		echo '</td><td>';
		if($arrOne['common']) {
			echo fH($arrScopeName[$arrOne['scope']]);
		} else {
			$intSel = (int)($_POST['sc'][$strTag] ?? $arrOne['scope']);
			echo '<select name="sc[' . fH($strTag) . ']">';
			foreach($arrScopeName as $intScope => $strName) {
				echo '<option value="' . $intScope . '"' . ($intScope == $intSel ? ' selected' : '') . '>' . fH($strName) . '</option>';
			}
			echo '</select>';
		}
		echo '</td></tr>';
	}
	echo '</table>';
	echo '<p><button type="submit" name="save" value="1">Save changes</button> ';
	echo $bAll ? '<a class="button" href="' . fH($strSelfImage) . '">Show common tags only</a>'
		: '<a class="button" href="' . fH($strSelfImage . '&a=1') . '">Show all editable</a>';
	echo '</p><p><small>Only changed values are saved.  Empty a box to clear that tag.  Several values are separated by \\.'
		. '  UIDs, sequences, private tags and binary data can\'t be edited.</small></p>';
	echo '</form>';
	if($bDraft) {
		echo '<form action="' . fH($strSelf) . '" method="post"><button type="submit" name="delete" value="1"'
			. ' onclick="return confirm(\'Delete this copy?  Its files and rows are removed; the study it was copied from is not changed.\');">Delete this copy</button></form>';
	}
}

//The edits made on this study, or that changed it.
$arrHistory = fRows("SELECT id, puid, action, options, trequest, requested_by, tdone, status, draft_puid, message FROM tag_edit WHERE puid = " . $strPUIDq
	. " OR draft_puid = " . $strPUIDq . " ORDER BY id DESC LIMIT 50;");
if(!empty($arrHistory)) {
	$arrState = [0 => 'Queued', 1 => 'Working', 2 => 'Done', 3 => 'Failed'];
	echo '<br><table border="1"><tr><th colspan="5">Tag edits</th></tr><tr><th>Requested</th><th>By</th><th>Status</th><th>Copy</th><th>Changes</th></tr>';
	foreach($arrHistory as $row) {
		$strChanges = '';
		if((int)$row['action'] == 2) {
			$strChanges = 'Delete the copy';
		} elseif((int)$row['action'] == 3) {
			$strChanges = 'Anonymize (' . fH((string)($row['options'] ?? '')) . ')';
		}
		foreach(fRows("SELECT tag, scope, old_value, new_value, images FROM tag_edit_change WHERE edit_id = " . (int)$row['id'] . " ORDER BY id;") as $change) {
			$strChanges .= ($strChanges != '' ? '<br>' : '') . '(' . fH($change['tag']) . ') '
				. ($change['old_value'] !== null ? '"' . fH(mb_strimwidth((string)$change['old_value'], 0, 60, '...', 'UTF-8')) . '" &rarr; ' : '&rarr; ')
				. '"' . fH(mb_strimwidth((string)$change['new_value'], 0, 60, '...', 'UTF-8')) . '"'
				. ($change['images'] !== null ? ' <small>(' . (int)$change['images'] . ' image' . ((int)$change['images'] == 1 ? '' : 's') . ')</small>' : '');
		}
		$strState = $arrState[(int)$row['status']] ?? ('State ' . (int)$row['status']);
		if((int)$row['status'] >= 2 && $row['message'] != '') {
			$strState .= ': ' . $row['message'];
		}
		$strCopy = ((string)$row['draft_puid'] != '' && ((int)$row['action'] == 1 || (int)$row['action'] == 3))
			? '<a href="resend.php?p=' . urlencode($row['draft_puid']) . '">' . fH($row['draft_puid']) . '</a>' : '';
		echo '<tr><td>' . fH($row['trequest']) . '</td><td>' . fH($row['requested_by']) . '</td><td style="white-space:normal; text-align:left">'
			. fH($strState) . '</td><td>' . $strCopy . '</td><td style="text-align:left">' . $strChanges . '</td></tr>';
	}
	echo '</table>';
}
echo '<br>';
Display_Footer();
echo '</BODY></HTML>';
?>
