<?php
	//License GPLv3
	//Version 1.01.02
	//2026-12-23
	//Server overview, for security level 254: prim_server's state (with Start, Stop and Restart), the DCMTK
	//programs running, each receiver's storescp listener against its settings, the end of primal.log (with a link
	//to the Logs page, logs.php), its queues, the system's load, memory and busiest processes (from top), disk space (df)
	//with the disk space guard's levels, what PRIMAL keeps on each disk (disk_status) and its Keep running override,
	//the size of each receiver's folders (du), and the size of the study and work tables in the primal database.
	//Folders and tables are always shown in the same order, so two visits (or two servers) can be compared at a glance.
session_start();
require_once('config.php');
require_once('functions.php');
Display_Header();

if(!isset($_SESSION['active']) || $_SESSION['active'] != '1') {
	header("Location: login.php");
	exit();
}
define('OV_LEVEL', 254);
if((int)($_SESSION['login_sec_level'] ?? 0) < OV_LEVEL) {
	echo '<HTML><HEAD><TITLE>PRIMAL Web Interface</TITLE><link rel="stylesheet" href="default.css"></HEAD><BODY>';
	echo '<p>The server overview needs security level ' . OV_LEVEL . '.  <a href="index.php">Back to the study list</a></p></BODY></HTML>';
	exit();
}

//Times on this page in the server's own time zone (/etc/localtime), not PHP's default (often UTC).
$strLocalTime = @readlink('/etc/localtime');
if($strLocalTime !== false && ($intPos = strpos($strLocalTime, 'zoneinfo/')) !== false) {
	@date_default_timezone_set(substr($strLocalTime, $intPos + 9));
}

//Start, stop and restart: a per-session token, and fPrimServerControl (functions.php) runs the command.
if(empty($_SESSION['svc_token'])) {
	$_SESSION['svc_token'] = bin2hex(random_bytes(16));
}
$bAuto = (isset($_GET['auto']) && $_GET['auto'] == '1');
$strSelf = 'overview.php' . ($bAuto ? '?auto=1' : '');
if($_SERVER['REQUEST_METHOD'] == 'POST') {
	$strAction = isset($_POST['action']) ? $_POST['action'] : '';
	if(!isset($_POST['token']) || !hash_equals($_SESSION['svc_token'], $_POST['token'])) {
		$_SESSION['svc_message'] = 'The request expired.  Please try again.';
	} elseif($strAction == 'override_on' || $strAction == 'override_off') {
		//The disk space guard's override (config disk_override): prim_server reads it on its next disk watch.
		$bOn = ($strAction == 'override_on');
		$conn->query("INSERT INTO config (conf_name, conf_value) VALUES ('disk_override', '" . ($bOn ? '1' : '0') . "') ON DUPLICATE KEY UPDATE conf_value = VALUES(conf_value);");
		fAudit('setting', '', 'disk_override (Keep running with a full disk) turned ' . ($bOn ? 'on' : 'off'));
		$_SESSION['svc_message'] = $bOn ? 'Keep running: PRIMAL carries on with a full disk until no disk is at the stop level (within 15 seconds).'
			: 'Override off: PRIMAL stops again while a disk is at the stop level.';
	} elseif(!in_array($strAction, array('start', 'stop', 'restart'), true)) {
		$_SESSION['svc_message'] = 'Unknown action.';
	} else {
		$strError = fPrimServerControl($strAction);
		if($strError == '') {
			$_SESSION['svc_message'] = ucfirst($strAction) . ' requested at ' . date('H:i:s') . '.';
			$_SESSION['svc_requested'] = time();
		} else {
			$_SESSION['svc_message'] = 'Could not ' . $strAction . ' prim_server: ' . $strError;
		}
	}
	header("Location: " . $strSelf);
	exit();
}

function fOvH($strValue) {
	return htmlspecialchars((string)$strValue, ENT_QUOTES);
}

//Rows of a query, or null when it fails (a table that isn't there, a database the login can't read).
function fOvRows($strQuery) {
	global $conn;
	try {
		$result = $conn->query($strQuery);
	} catch(Throwable $e) {
		return null;
	}
	if(!($result instanceof mysqli_result)) {
		return null;
	}
	return $result->fetch_all(MYSQLI_ASSOC);
}
function fOvValue($strQuery) {
	$arrRows = fOvRows($strQuery);
	return ($arrRows === null || count($arrRows) == 0) ? null : reset($arrRows[0]);
}

//Bytes as B, KB, MB, GB or TB (1024s), with the exact number on hover.
function fOvBytes($fltBytes, $bCell = true, $strTitle = '', $strStyle = '') {
	if($fltBytes === null) {
		return $bCell ? '<td align="right">-</td>' : '-';
	}
	$arrUnits = array('B', 'KB', 'MB', 'GB', 'TB', 'PB');
	$fltValue = (float)$fltBytes;
	$intUnit = 0;
	while($fltValue >= 1024 && $intUnit < count($arrUnits) - 1) {
		$fltValue /= 1024;
		$intUnit++;
	}
	$strText = ($intUnit == 0 ? (string)(int)$fltValue : number_format($fltValue, $fltValue < 10 ? 2 : 1)) . ' ' . $arrUnits[$intUnit];
	return $bCell ? '<td align="right"' . ($strStyle != '' ? ' style="' . $strStyle . '"' : '') . ' title="' . fOvH(($strTitle != '' ? $strTitle . ': ' : '') . number_format((float)$fltBytes) . ' bytes') . '">' . $strText . '</td>' : $strText;
}

//A used/total bar, red from 90%, orange from 75%.
function fOvBar($fltUsed, $fltTotal) {
	$intPct = ($fltTotal > 0) ? (int)round(100 * $fltUsed / $fltTotal) : 0;
	$strColor = ($intPct >= 90) ? '#c00' : (($intPct >= 75) ? '#e67b02' : '#2a8a2a');
	return '<td><div style="width:160px; border:1px solid #888; background:#fff; display:inline-block; vertical-align:middle">'
		. '<div style="width:' . min(100, $intPct) . '%; height:10px; background:' . $strColor . '"></div></div> '
		. '<span style="color:' . ($intPct >= 90 ? '#c00' : 'inherit') . '">' . $intPct . '%</span></td>';
}

//A disk's bar, from df's Use%, with a solid red line at the disk space guard's stop level and a dashed orange
//one at its early pruning level (0: none).  Red at or above the stop level, orange from the pruning level.
function fOvDiskBar($intPct, $intStop, $intPrune) {
	$strColor = ($intPct >= $intStop) ? '#c00' : (($intPrune > 0 && $intPct >= $intPrune) ? '#e67b02' : '#2a8a2a');
	$strMarks = '<div title="Stop level ' . $intStop . '%: PRIMAL stops" style="position:absolute; left:' . min(100, $intStop) . '%; top:-3px; height:16px; border-left:2px solid #c00"></div>';
	if($intPrune > 0 && $intPrune < $intStop) {
		$strMarks .= '<div title="Pruning level ' . $intPrune . '%: the oldest sent studies are removed early" style="position:absolute; left:' . $intPrune
			. '%; top:-3px; height:16px; border-left:2px dashed #e67b02"></div>';
	}
	return '<td style="white-space:nowrap"><div style="position:relative; width:160px; border:1px solid #888; background:#fff; display:inline-block; vertical-align:middle">'
		. '<div style="width:' . min(100, max(0, $intPct)) . '%; height:10px; background:' . $strColor . '"></div>' . $strMarks . '</div> '
		. '<span style="color:' . ($intPct >= $intStop ? '#c00' : 'inherit') . '">' . $intPct . '%</span></td>';
}

function fOvDuration($intSeconds) {
	$intDays = intdiv($intSeconds, 86400);
	$intSeconds %= 86400;
	return ($intDays > 0 ? $intDays . ' day' . ($intDays == 1 ? '' : 's') . ', ' : '')
		. intdiv($intSeconds, 3600) . ' h ' . intdiv($intSeconds % 3600, 60) . ' min';
}

//The cpu line of /proc/stat: [busy, total] jiffies.
function fOvCpuTimes() {
	$strStat = @file_get_contents('/proc/stat');
	if($strStat === false || !preg_match('/^cpu\s+(.*)$/m', $strStat, $arrMatch)) {
		return null;
	}
	$arrValues = array_map('intval', preg_split('/\s+/', trim($arrMatch[1])));
	$intTotal = array_sum($arrValues);
	$intIdle = ($arrValues[3] ?? 0) + ($arrValues[4] ?? 0);   //idle and iowait
	return array($intTotal - $intIdle, $intTotal);
}

function fOvMemInfo() {
	$arrMem = array();
	foreach(@file('/proc/meminfo') ?: array() as $strLine) {
		if(preg_match('/^(\w+):\s+(\d+)\s*kB/', $strLine, $arrMatch)) {
			$arrMem[$arrMatch[1]] = 1024 * (float)$arrMatch[2];
		}
	}
	return $arrMem;
}

//top's RES column in KiB: plain KiB, or with a unit (m, g, t) when it is large.
function fOvKiB($strRes) {
	$arrMult = array('m' => 1024, 'g' => 1024 * 1024, 't' => 1024 * 1024 * 1024);
	$strUnit = strtolower(substr((string)$strRes, -1));
	return isset($arrMult[$strUnit]) ? (float)substr($strRes, 0, -1) * $arrMult[$strUnit] : (float)$strRes;
}

//top (through prim_service_web, which sees every process even with SELinux enforcing), run twice half
//a second apart (-n 2 -d 0.5), so the second report's %CPU is for that half second
//rather than since each process started.  Returns [the second report's summary lines, its $intRows busiest
//processes]: by %CPU, then by memory (RES), since most processes are idle in any half second.
function fOvTop($intRows) {
	$arrOut = array();
	$intRet = 0;
	exec(PRIMAL_BIN . '/prim_service_web top 2>&1', $arrOut, $intRet);
	$intStart = -1;
	foreach($arrOut as $intLC => $strLine) {
		if(strncmp($strLine, 'top - ', 6) == 0) {
			$intStart = $intLC;
		}
	}
	if($intRet != 0 || $intStart < 0) {
		return array(array(), array());
	}
	$arrSummary = array();
	$arrProcs = array();
	$bRows = false;
	for($intLC = $intStart; $intLC < count($arrOut); $intLC++) {
		$strLine = trim($arrOut[$intLC]);
		if(!$bRows) {
			if(strncmp($strLine, 'PID ', 4) == 0) {
				$bRows = true;
			} elseif($strLine != '') {
				$arrSummary[] = $strLine;
			}
		} elseif($strLine != '') {
			//PID USER PR NI VIRT RES SHR S %CPU %MEM TIME+ COMMAND
			$arrFields = preg_split('/\s+/', $strLine, 12);
			if(count($arrFields) == 12) {
				$arrProcs[] = $arrFields;
			}
		}
	}
	usort($arrProcs, function($a, $b) {
		return ((float)$b[8] <=> (float)$a[8]) ?: (fOvKiB($b[5]) <=> fOvKiB($a[5]));
	});
	return array($arrSummary, array_slice($arrProcs, 0, $intRows));
}

//du -s for each folder, one at a time (du counts a folder given twice, or inside another one given, only
//once).  Returns folder => [bytes or null, note].  A folder too big to finish in $intTimeout seconds
//shows as timed out rather than holding up the page for ever.
function fOvDu($arrDirs, $intTimeout) {
	$arrSizes = array();
	foreach($arrDirs as $strDir) {
		if(!is_dir($strDir)) {
			$arrSizes[$strDir] = array(null, 'missing');
			continue;
		}
		$arrOut = array();
		$intRet = 0;
		exec('/usr/bin/timeout ' . (int)$intTimeout . ' /usr/bin/nice -n 19 /usr/bin/du -s -B1 -- ' . escapeshellarg($strDir) . ' 2>/dev/null', $arrOut, $intRet);
		$strLast = end($arrOut);
		if($intRet == 124) {
			$arrSizes[$strDir] = array(null, 'timed out');
		} elseif($strLast !== false && preg_match('/^(\d+)\s/', $strLast, $arrMatch)) {
			//du exits 1 when some files couldn't be read; the size is then of what it could read.
			$arrSizes[$strDir] = array((float)$arrMatch[1], $intRet == 0 ? '' : 'some unreadable');
		} else {
			$arrSizes[$strDir] = array(null, 'unreadable');
		}
	}
	return $arrSizes;
}

//The DCMTK programs running (through prim_service_web, which sees every process even with SELinux
//enforcing).  Returns pid => [pid, comm, ppid, state, secs running, args], oldest first, or null when
//the list can't be read.
function fOvDcmtk() {
	$arrOut = array();
	$intRet = 0;
	exec(PRIMAL_BIN . '/prim_service_web dcmtk 2>/dev/null', $arrOut, $intRet);
	if($intRet != 0) {
		return null;
	}
	$fltUptime = (float)@file_get_contents('/proc/uptime');
	$arrProcs = array();
	foreach($arrOut as $strLine) {
		$arrParts = explode("\t", $strLine);
		if(count($arrParts) < 4 || !ctype_digit($arrParts[0])) {
			continue;
		}
		//The stat line after the name in brackets: state, ppid, ... and the start time (field 22, in
		//clock ticks since boot: 100 a second on Linux).
		$intClose = strrpos($arrParts[2], ')');
		$arrStat = ($intClose === false) ? array() : explode(' ', trim(substr($arrParts[2], $intClose + 1)));
		$intSecs = (isset($arrStat[19]) && $fltUptime > 0) ? max(0, (int)($fltUptime - (float)$arrStat[19] / 100)) : null;
		$arrProcs[$arrParts[0]] = array('pid' => $arrParts[0], 'comm' => $arrParts[1], 'ppid' => $arrStat[1] ?? '',
			'state' => $arrStat[0] ?? '?', 'secs' => $intSecs, 'args' => array_slice($arrParts, 3));
	}
	uasort($arrProcs, function($a, $b) {
		return ($b['secs'] ?? 0) <=> ($a['secs'] ?? 0) ?: (int)$a['pid'] <=> (int)$b['pid'];
	});
	return $arrProcs;
}

//The receivers prim_server starts on this server: active, DICOM (rec_type 1), not !Global!, and with Server
//set to this server's name.  Without SERVERNAME in primal.db, also those left at blank or localhost (as prim_server does).
function fOvExpectedReceivers() {
	global $conn;
	$strName = fPrimalServerName();
	$bConfigured = (bool)preg_match('/^[ \t]*SERVERNAME[ \t]*=[ \t]*[A-Za-z0-9._-]{1,64}[ \t\r]*$/m', (string)@file_get_contents('/etc/primal/primal.db'));
	$strCond = "conf_server = '" . $conn->real_escape_string($strName) . "'";
	if(!$bConfigured) {
		$strCond = "(" . $strCond . " OR conf_server IS NULL OR TRIM(conf_server) IN ('', 'localhost'))";
	}
	return fOvRows("SELECT conf_rec_id, conf_name, rec_port, rec_aet FROM conf_rec WHERE active = 1 AND rec_type = 1 AND conf_name NOT LIKE '!%' AND "
		. $strCond . " ORDER BY conf_rec_id;") ?? array();
}

//The receivers table: for each receiver, whether its storescp listener is running with its settings.  prim_server
//starts one per receiver (storescp --fork ... -aet <AET> ... -ss <conf_rec_id> ... <port>); a listener is a storescp
//whose parent isn't one (with --fork each association is a child storescp).
function fOvReceivers($arrDcmtk, $strState) {
	$arrRecs = fOvExpectedReceivers();
	echo '<p class="ovnote">Receivers (the storescp listener prim_server keeps up for each):</p>';
	if($arrDcmtk === null) {
		echo '<p class="ovnote">The process list isn\'t available to the web server.</p>';
		return;
	}
	$arrListeners = array();
	foreach($arrDcmtk as $arrProc) {
		if($arrProc['comm'] != 'storescp' || (isset($arrDcmtk[$arrProc['ppid']]) && $arrDcmtk[$arrProc['ppid']]['comm'] == 'storescp')) {
			continue;
		}
		$arrArgs = $arrProc['args'];
		$arrL = array('pid' => $arrProc['pid'], 'aet' => '', 'recid' => '', 'port' => '', 'secs' => $arrProc['secs'], 'children' => 0);
		for($i = 1; $i < count($arrArgs); $i++) {
			$strNext = $arrArgs[$i + 1] ?? '';
			if($arrArgs[$i] == '-aet' || $arrArgs[$i] == '--aetitle') {
				$arrL['aet'] = $strNext;
			} elseif($arrArgs[$i] == '-ss' || $arrArgs[$i] == '--sort-on-study-uid') {
				$arrL['recid'] = $strNext;
			}
		}
		$strLast = (string)end($arrArgs);
		$arrL['port'] = ctype_digit($strLast) ? $strLast : '';
		foreach($arrDcmtk as $arrChild) {
			if($arrChild['ppid'] === $arrProc['pid']) {
				$arrL['children']++;
			}
		}
		$arrListeners[$arrProc['pid']] = $arrL;
	}
	$fnText = function($arrL) {
		$strText = 'PID ' . $arrL['pid'] . ', ' . $arrL['aet'] . ' : ' . $arrL['port'];
		if($arrL['secs'] !== null) {
			$strText .= ', for ' . fOvElapsed($arrL['secs']);
		}
		if($arrL['children'] > 0) {
			$strText .= ', ' . $arrL['children'] . ' open connection' . ($arrL['children'] == 1 ? '' : 's');
		}
		return fOvH($strText);
	};
	$bRestart = false;
	echo '<table border="1" cellpadding="4" class="ov"><tr><th>Receiver</th><th>Should listen on</th><th>Status</th><th>Running storescp</th></tr>';
	if(empty($arrRecs)) {
		echo '<tr><td colspan="4">No active DICOM receivers are set up for ' . fOvH(fPrimalServerName()) . '.</td></tr>';
	}
	foreach($arrRecs as $arrRec) {
		//The listener prim_server started for this receiver carries its id (-ss); failing that, one on its port.
		$strFound = '';
		foreach($arrListeners as $strPID => $arrL) {
			if($arrL['recid'] === (string)$arrRec['conf_rec_id']) {
				$strFound = (string)$strPID;
				break;
			}
		}
		if($strFound === '') {
			foreach($arrListeners as $strPID => $arrL) {
				if($arrL['port'] === trim((string)$arrRec['rec_port'])) {
					$strFound = (string)$strPID;
					break;
				}
			}
		}
		echo '<tr><td>' . fOvH($arrRec['conf_rec_id'] . ' - ' . $arrRec['conf_name']) . '</td>';
		echo '<td>' . fOvH(trim((string)$arrRec['rec_aet']) . ' : ' . trim((string)$arrRec['rec_port'])) . '</td>';
		if($strFound === '') {
			echo '<td><b style="color:red">Not running</b></td><td></td></tr>';
			$bRestart = true;
			continue;
		}
		$arrL = $arrListeners[$strFound];
		unset($arrListeners[$strFound]);
		$arrDiff = array();
		if($arrL['port'] !== trim((string)$arrRec['rec_port'])) {
			$arrDiff[] = 'port';
		}
		if($arrL['aet'] !== trim((string)$arrRec['rec_aet'])) {
			$arrDiff[] = 'AE title';
		}
		if($arrL['recid'] !== (string)$arrRec['conf_rec_id']) {
			$arrDiff[] = 'receiver';
		}
		if(empty($arrDiff)) {
			echo '<td><b style="color:green">Running</b></td>';
		} else {
			echo '<td><b style="color:orange">Running, different ' . implode(', ', $arrDiff) . '</b></td>';
			$bRestart = true;
		}
		echo '<td>' . $fnText($arrL) . '</td></tr>';
	}
	foreach($arrListeners as $arrL) {
		echo '<tr><td>' . ($arrL['recid'] !== '' ? 'Receiver ' . fOvH($arrL['recid']) : '(unknown)') . '</td><td></td>';
		echo '<td><b style="color:orange">Running, not expected</b></td><td>' . $fnText($arrL) . '</td></tr>';
	}
	echo '</table>';
	if($bRestart && $strState == 'active') {
		echo '<p class="ovnote">A receiver that is not running, or runs with old settings, starts with the new ones when prim_server is restarted.  If it still does not start, see the log below.</p>';
	}
	if(!empty($arrListeners)) {
		echo '<p class="ovnote">"Not expected" is a storescp for a receiver that is inactive, belongs to another server or was removed, or one prim_server did not start (an old PRIMAL install, or started by hand).</p>';
	}
}

//How long a process has been running: seconds, minutes, hours or days.
function fOvElapsed($intSecs) {
	if($intSecs < 60) {
		return $intSecs . ' s';
	}
	if($intSecs < 3600) {
		return intdiv($intSecs, 60) . ' min ' . ($intSecs % 60) . ' s';
	}
	return fOvDuration($intSecs);
}

//What each DCMTK program does, for the tooltip on its name.
function fOvDcmtkWhat($strComm) {
	$arrWhat = array(
		'storescp' => 'DICOM receiver (Storage SCP).  prim_server keeps one listening for each active receiver; for each incoming association it forks a copy that writes the images into the receiver\'s inbound folder.',
		'storescu' => 'DICOM sender (Storage SCU).  Sends images to a destination.',
		'dcmsend' => 'DICOM sender.  prim_server runs one for each send of a study to a destination.',
		'dcmrecv' => 'DICOM receiver (simpler Storage SCP).  Receives images into a folder.',
		'echoscu' => 'DICOM echo (C-ECHO, a "ping").  Checks that a DICOM destination answers.',
		'findscu' => 'DICOM query (C-FIND).  Asks a PACS or worklist which patients, studies or series it has.',
		'movescu' => 'DICOM retrieve (C-MOVE).  Asks a PACS to send studies to a receiver, for example for a prefetch.',
		'getscu' => 'DICOM retrieve (C-GET).  Pulls studies from a PACS over the same association.',
		'termscu' => 'Tells a DCMTK DICOM server to shut down.',
		'dcmqrscp' => 'DICOM query/retrieve server (an archive that answers C-FIND, C-MOVE and C-GET).',
		'dcmqridx' => 'Adds images to, or lists, a dcmqrscp archive\'s index.',
		'wlmscufs' => 'DICOM modality worklist server, answering from files.',
		'dcmodify' => 'Changes DICOM tags in files: processing rules, tag edits and anonymizing.',
		'dcmdump' => 'Reads a DICOM file\'s tags as text: the header page, and prim_server reading new images.',
		'dcmconv' => 'Converts DICOM files between transfer syntaxes (encodings).',
		'dcmj2pnm' => 'Makes a picture (JPEG, PNG...) from a DICOM image, including compressed ones: the image previews.',
		'dcm2pnm' => 'Makes a picture (PNM, PNG...) from an uncompressed DICOM image.',
		'dcml2pnm' => 'Makes a picture from a JPEG-LS compressed DICOM image.',
		'dcm2img' => 'Makes a picture (JPEG, PNG...) from any DICOM image.',
		'dcmcjpeg' => 'Compresses DICOM images with JPEG.',
		'dcmdjpeg' => 'Decompresses JPEG compressed DICOM images.',
		'dcmcjpls' => 'Compresses DICOM images with JPEG-LS.',
		'dcmdjpls' => 'Decompresses JPEG-LS compressed DICOM images.',
		'dcmcrle' => 'Compresses DICOM images with RLE.',
		'dcmdrle' => 'Decompresses RLE compressed DICOM images.',
		'dcmencap' => 'Wraps a document (PDF, CDA, STL...) in a DICOM file.',
		'dcmdecap' => 'Takes the document out of an encapsulated DICOM file.',
		'dcm2pdf' => 'Takes the PDF out of an encapsulated PDF DICOM file.',
		'dcm2cda' => 'Takes the CDA document out of an encapsulated CDA DICOM file.',
		'dcm2xml' => 'Writes a DICOM file as XML.',
		'dcm2json' => 'Writes a DICOM file as JSON.',
		'xml2dcm' => 'Makes a DICOM file from XML.',
		'dump2dcm' => 'Makes a DICOM file from a text dump of its tags.',
		'img2dcm' => 'Makes a DICOM file from a JPEG or BMP picture: the key image script.',
		'dcmscale' => 'Resizes DICOM images.',
		'dcmquant' => 'Turns colour DICOM images into palette colour.',
		'dcmmkdir' => 'Makes a DICOMDIR (the index of a DICOM CD or DVD).',
		'dcmgpdir' => 'Makes a general purpose DICOMDIR.',
		'dcmsign' => 'Signs DICOM files, or checks their digital signatures.',
		'dcmicmp' => 'Compares two DICOM images.',
		'dcmprscp' => 'DICOM print server.',
		'dcmprscu' => 'DICOM print client.',
		'dcmpsrcv' => 'Receives DICOM images and presentation states for a viewer.',
		'dcmpssnd' => 'Sends DICOM images and presentation states from a viewer\'s database.',
		'dcmpsmk' => 'Makes a grayscale softcopy presentation state for an image.',
		'dcmpschk' => 'Checks a grayscale softcopy presentation state.',
		'dcmpsprt' => 'Prepares DICOM images for printing.',
		'dcmp2pgm' => 'Makes a picture from an image with its presentation state.',
		'dcmdspfn' => 'Exports the display curves of a monitor calibration file.',
		'dcmmkcrv' => 'Adds a curve to a DICOM image.',
		'dcmmklut' => 'Makes a look-up table for DICOM images.',
		'dcmqrti' => 'Text terminal for sending images from a dcmqrscp archive.',
		'dcmftest' => 'Checks whether files are DICOM files.');
	return $arrWhat[$strComm] ?? 'A DCMTK program.';
}

$strServer = fPrimalServerName();
$strServerQ = $conn->real_escape_string($strServer);

//Service state, read before anything slow, and the refresh: 3 seconds while it is changing, 30 with auto.
$arrStatus = fPrimServerStatus();
$strState = $arrStatus['ActiveState'];
$bInstalled = ($arrStatus['LoadState'] != 'not-found');
$bChanging = in_array($strState, array('activating', 'deactivating', 'reloading'), true)
	|| (isset($_SESSION['svc_requested']) && time() - $_SESSION['svc_requested'] < 15);

$fltPageStart = microtime(true);
$arrCpu1 = fOvCpuTimes();
list($arrTopSummary, $arrTopProcs) = fOvTop(15);
$arrCpu2 = fOvCpuTimes();

echo <<<EOT
<HTML>
<!DOCTYPE !DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN"
            "http://www.w3.org/TR/html4/loose.dtd">
<HEAD>
    <TITLE>PRIMAL Web Interface</TITLE>
    <link rel="stylesheet" href="default.css">
    <style>
      table.ov { border-collapse: collapse; }
      table.ov td.grp { background: #ddd; font-weight: bold; }
      table.ov td.dim { color: #888; }
      .ovnote { font-size: 12px; color: #555; }
      h2, h3, p, form { text-align: center; }
    </style>

EOT;
if($bChanging) {
	echo '    <meta http-equiv="refresh" content="3;url=' . fOvH($strSelf) . '">' . "\n";
} elseif($bAuto) {
	echo '    <meta http-equiv="refresh" content="30;url=overview.php?auto=1">' . "\n";
}
echo "</HEAD>\n<BODY>\n";
Display_Header2();

echo '<H2>Server Overview</H2>';
echo '<p>' . fOvH($strServer) . ' at ' . date('Y-m-d H:i:s') . ' &nbsp; <a class="button" href="' . fOvH($strSelf) . '">Refresh</a> ';
echo $bAuto ? '<a class="button" href="overview.php">Stop refreshing</a>' : '<a class="button" href="overview.php?auto=1">Refresh every 30 seconds</a>';
echo '</p>';

//----- prim_server
echo '<H3>PRIMAL Service</H3>';
if(isset($_SESSION['svc_message'])) {
	echo '<p><b>' . nl2br(fOvH($_SESSION['svc_message'])) . '</b></p>';
	if(!$bChanging) {
		unset($_SESSION['svc_message']);
	}
}
if(!$bInstalled) {
	echo '<p>prim_server.service is not installed on this server.</p>';
} else {
	$arrStateText = array('active' => 'Running', 'inactive' => 'Stopped', 'failed' => 'Failed',
		'activating' => 'Starting', 'deactivating' => 'Stopping', 'reloading' => 'Reloading');
	$strStateText = $arrStateText[$strState] ?? $strState;
	$strColor = ($strState == 'active') ? 'green' : (($strState == 'failed' || $strState == 'inactive') ? 'red' : 'orange');
	echo '<table border="1" cellpadding="4" class="ov">';
	echo '<tr><th align="left">prim_server</th><td><b style="color:' . $strColor . '">' . fOvH($strStateText) . '</b>';
	if($arrStatus['SubState'] != '' && $arrStatus['SubState'] != $strState) {
		echo ' (' . fOvH($arrStatus['SubState']) . ')';
	}
	echo '</td></tr>';
	if($strState == 'active') {
		echo '<tr><th align="left">Since</th><td>' . fOvH($arrStatus['ActiveEnterTimestamp']) . '</td></tr>';
		echo '<tr><th align="left">Process ID</th><td>' . fOvH($arrStatus['MainPID']) . '</td></tr>';
	} elseif($arrStatus['InactiveEnterTimestamp'] != '') {
		echo '<tr><th align="left">Stopped at</th><td>' . fOvH($arrStatus['InactiveEnterTimestamp']) . '</td></tr>';
	}
	if($strState == 'failed' && $arrStatus['Result'] != '') {
		echo '<tr><th align="left">Reason</th><td>' . fOvH($arrStatus['Result']) . '</td></tr>';
	}
	$arrStart = ($strState == 'active') ? null : fOvRows("SELECT start_error, start_error_at FROM server WHERE servername = '$strServerQ' AND start_error IS NOT NULL;");
	if(!empty($arrStart)) {
		echo '<tr><th align="left">Did not start</th><td style="color:#c00; white-space:normal; max-width:50em">' . fOvH($arrStart[0]['start_error']) . '</td></tr>';
	}
	$strLastRec = fOvValue("SELECT MAX(tstartrec) FROM receive WHERE servername = '$strServerQ';");
	$strLastSent = fOvValue("SELECT MAX(tendsend) FROM send WHERE servername = '$strServerQ' AND complete = 1 AND serror = 0;");
	echo '<tr><th align="left">Last received</th><td>' . fOvH($strLastRec ?? 'never') . '</td></tr>';
	echo '<tr><th align="left">Last sent</th><td>' . fOvH($strLastSent ?? 'never') . '</td></tr>';
	echo '</table><br>';

	echo '<form method="post" action="' . fOvH($strSelf) . '">';
	echo '<input type="hidden" name="token" value="' . fOvH($_SESSION['svc_token']) . '">';
	if($strState != 'active' && $strState != 'activating') {
		echo '<button type="submit" name="action" value="start">Start</button> ';
	} else {
		echo '<button type="submit" name="action" value="restart" onclick="return confirm(\'Restart prim_server?  Receiving pauses for a few seconds.\');">Restart</button> ';
		echo '<button type="submit" name="action" value="stop" onclick="return confirm(\'Stop prim_server?  This server stops receiving, processing and sending until it is started again.\');">Stop</button>';
	}
	echo ' &nbsp;<a href="logs.php">Logs</a></form>';
}

//----- The DCMTK programs running now: the storescp listeners prim_server keeps up, and whatever it has
//started for the studies at hand (storescu sending, dcmodify editing tags, dcmj2pnm making a preview...).
$arrDcmtk = fOvDcmtk();
echo '<p class="ovnote">DCMTK programs running now (hover over a name for what it does):</p>';
if($arrDcmtk === null) {
	echo '<p class="ovnote">The process list isn\'t available to the web server.</p>';
} elseif(count($arrDcmtk) == 0) {
	echo '<p>None.</p>';
} else {
	$arrRecNames = array();
	foreach(fOvRows("SELECT conf_rec_id, conf_name FROM conf_rec;") ?? array() as $arrRow) {
		$arrRecNames[(string)$arrRow['conf_rec_id']] = $arrRow['conf_name'];
	}
	echo '<table border="1" cellpadding="4" class="ov"><tr><th>PID</th><th>Program</th><th>Doing</th><th>Running for</th><th>State</th><th>Command line</th></tr>';
	foreach($arrDcmtk as $arrProc) {
		$strDoing = '';
		if($arrProc['comm'] == 'storescp') {
			$intPos = array_search('-ss', $arrProc['args'], true);
			$strRecId = ($intPos !== false && isset($arrProc['args'][$intPos + 1])) ? $arrProc['args'][$intPos + 1] : '';
			$strRec = ($strRecId !== '') ? 'receiver ' . $strRecId . (isset($arrRecNames[$strRecId]) ? ' ' . $arrRecNames[$strRecId] : '') : 'a receiver';
			$strDoing = isset($arrDcmtk[$arrProc['ppid']]) && $arrDcmtk[$arrProc['ppid']]['comm'] == 'storescp'
				? 'Receiving an association for ' . $strRec
				: 'Listening for ' . $strRec . ' on port ' . end($arrProc['args']);
		} elseif(isset($arrDcmtk[$arrProc['ppid']])) {
			$strDoing = 'Started by ' . $arrDcmtk[$arrProc['ppid']]['comm'] . ' ' . $arrProc['ppid'];
		} elseif($arrProc['ppid'] !== '' && $arrProc['ppid'] === (string)$arrStatus['MainPID']) {
			$strDoing = 'Started by prim_server';
		}
		$strArgs = implode(' ', $arrProc['args']);
		echo '<tr><td align="right">' . fOvH($arrProc['pid']) . '</td>'
			. '<td><span title="' . fOvH(fOvDcmtkWhat($arrProc['comm'])) . '" style="border-bottom:1px dotted #555; cursor:help">' . fOvH($arrProc['comm']) . '</span></td>'
			. '<td>' . fOvH($strDoing) . '</td>'
			. '<td align="right">' . ($arrProc['secs'] === null ? '?' : fOvH(fOvElapsed($arrProc['secs']))) . '</td>'
			. '<td align="center">' . fOvH($arrProc['state']) . '</td>'
			. '<td title="' . fOvH($strArgs) . '"><code>' . fOvH(strlen($strArgs) > 110 ? substr($strArgs, 0, 107) . '...' : $strArgs) . '</code></td></tr>';
	}
	echo '</table>';
}

//----- Each receiver prim_server should be listening for, against the storescp listeners running.
if($bInstalled) {
	fOvReceivers($arrDcmtk, $strState);
}

//----- The end of primal.log, with a link to the Logs page.
$strLogFile = '/var/log/primal/primal.log';
if(is_readable($strLogFile) && ($fpLog = @fopen($strLogFile, 'r')) !== false) {
	$intLogSize = (int)fstat($fpLog)['size'];
	$intRead = min($intLogSize, 8192);
	fseek($fpLog, $intLogSize - $intRead);
	$arrLogLines = explode("\n", rtrim((string)fread($fpLog, $intRead)));
	fclose($fpLog);
	if($intRead < $intLogSize) {
		array_shift($arrLogLines);   //Probably a partial line.
	}
	echo '<H3>Recent log (primal.log) &nbsp;<a class="button" href="logs.php">All logs</a></H3>';
	echo '<pre style="text-align:left; font-size:12px; white-space:pre-wrap; word-break:break-all; border:1px solid #ccc; padding:6px;">'
		. fOvH(implode("\n", array_slice($arrLogLines, -20))) . '</pre>';
}

//----- Queues: always the same rows, in the same order.
echo '<H3>Queues</H3>';
$strDay = "NOW() - INTERVAL 1 DAY";
$strFailedSends = "FROM send WHERE servername = '$strServerQ' AND complete = 2 AND NOT EXISTS (SELECT 1 FROM send s2"
	. " WHERE s2.puid = send.puid AND s2.servername = send.servername AND s2.tdestnum = send.tdestnum AND s2.complete = 1 AND s2.id > send.id)";
$bHl7 = (fOvValue("SELECT 1 FROM conf_rec WHERE rec_type = '3' LIMIT 1;") !== null);
$arrQueues = array(
	array('Receiving now', "SELECT COUNT(*) FROM receive WHERE servername = '$strServerQ' AND complete = 0;", false),
	array('Waiting for or in processing', "SELECT COUNT(*) FROM process WHERE servername = '$strServerQ' AND complete = 0;", false),
	array('Sends waiting', "SELECT COUNT(*) FROM send WHERE servername = '$strServerQ' AND complete = 0 AND serror = 0;", false),
	array('Sends being retried', "SELECT COUNT(*) FROM send WHERE servername = '$strServerQ' AND complete = 0 AND serror = 1;", true),
	array('Sends failed (need a resend)', "SELECT COUNT(*) $strFailedSends;", true),
	array('Receive errors, last 24 hours', "SELECT COUNT(*) FROM receive WHERE servername = '$strServerQ' AND rerror = 1 AND tstartrec >= $strDay;", true),
	array('Processing errors, last 24 hours', "SELECT COUNT(*) FROM process WHERE servername = '$strServerQ' AND perror = 1 AND tstartproc >= $strDay;", true),
	array('Tag edits and anonymizing waiting', "SELECT COUNT(*) FROM tag_edit WHERE servername = '$strServerQ' AND status IN (0, 1);", false),
	array('Tag edits and anonymizing failed, last 24 hours', "SELECT COUNT(*) FROM tag_edit WHERE servername = '$strServerQ' AND status = 3 AND tdone >= $strDay;", true),
	array('Reprocessing waiting', "SELECT COUNT(*) FROM reprocess WHERE servername = '$strServerQ' AND status IN (0, 1);", false));
if($bHl7) {
	$arrQueues[] = array('HL7 messages waiting', "SELECT COUNT(*) FROM mirth_primal.hl7_msg WHERE status IN (0, 1);", false);
	$arrQueues[] = array('HL7 messages failed, last 24 hours', "SELECT COUNT(*) FROM mirth_primal.hl7_msg WHERE status = 3 AND tarrive >= $strDay;", true);
}
echo '<table border="1" cellpadding="4" class="ov"><tr><th align="left">Queue</th><th>Count</th></tr>';
foreach($arrQueues as $arrQueue) {
	$varCount = fOvValue($arrQueue[1]);
	$strCell = ($varCount === null) ? '?' : number_format((float)$varCount);
	$bBad = ($arrQueue[2] && (int)$varCount > 0);
	echo '<tr><td>' . fOvH($arrQueue[0]) . '</td><td align="right"' . ($bBad ? ' style="color:#c00; font-weight:bold"' : '') . '>' . $strCell . '</td></tr>';
}
echo '</table>';
//The studies behind the red counts, newest first, each linked to its page.
$arrProblems = fOvRows("SELECT puid, 'Send failed' AS what, CONCAT('to ', tdest) AS detail, tendsend AS t $strFailedSends"
	. " UNION ALL SELECT puid, 'Send retrying', CONCAT('to ', tdest, ', try ', sretry), tendsend FROM send WHERE servername = '$strServerQ' AND complete = 0 AND serror = 1"
	. " UNION ALL SELECT puid, 'Receive error', IFNULL(senderAET, ''), tstartrec FROM receive WHERE servername = '$strServerQ' AND rerror = 1 AND tstartrec >= $strDay"
	. " UNION ALL SELECT puid, 'Processing error', '', tstartproc FROM process WHERE servername = '$strServerQ' AND perror = 1 AND tstartproc >= $strDay"
	. " UNION ALL SELECT puid, 'Tag edit failed', IFNULL(message, ''), tdone FROM tag_edit WHERE servername = '$strServerQ' AND status = 3 AND tdone >= $strDay"
	. " ORDER BY t DESC LIMIT 20;");
if(!empty($arrProblems)) {
	echo '<p class="ovnote">The newest ' . count($arrProblems) . ' of them:</p><table border="1" cellpadding="4" class="ov"><tr><th>When</th><th>What</th><th>PRIMAL ID</th><th>Detail</th></tr>';
	foreach($arrProblems as $arrRow) {
		echo '<tr><td>' . fOvH($arrRow['t']) . '</td><td>' . fOvH($arrRow['what']) . '</td><td><a href="resend.php?p=' . urlencode($arrRow['puid']) . '">'
			. fOvH($arrRow['puid']) . '</a></td><td>' . fOvH(strlen((string)$arrRow['detail']) > 90 ? substr((string)$arrRow['detail'], 0, 87) . '...' : (string)$arrRow['detail']) . '</td></tr>';
	}
	echo '</table>';
}

//----- System
echo '<H3>System</H3>';
$arrUptime = explode(' ', (string)@file_get_contents('/proc/uptime'));
$arrLoad = explode(' ', (string)@file_get_contents('/proc/loadavg'));
$intCPUs = max(1, (int)preg_match_all('/^processor\s*:/m', (string)@file_get_contents('/proc/cpuinfo')));
$arrMem = fOvMemInfo();
echo '<table border="1" cellpadding="4" class="ov">';
echo '<tr><th align="left">Up</th><td colspan="2">' . (isset($arrUptime[0]) && $arrUptime[0] !== '' ? fOvDuration((int)$arrUptime[0]) : '?') . '</td></tr>';
echo '<tr><th align="left">Load (1, 5, 15 minutes)</th><td colspan="2">' . fOvH(($arrLoad[0] ?? '?') . ', ' . ($arrLoad[1] ?? '?') . ', ' . ($arrLoad[2] ?? '?'))
	. ' &nbsp;on ' . $intCPUs . ' CPU' . ($intCPUs == 1 ? '' : 's') . '</td></tr>';
if($arrCpu1 !== null && $arrCpu2 !== null && $arrCpu2[1] > $arrCpu1[1]) {
	$fltBusy = ($arrCpu2[0] - $arrCpu1[0]) / ($arrCpu2[1] - $arrCpu1[1]);
	echo '<tr><th align="left">CPU busy (just now)</th>' . fOvBar($fltBusy, 1) . '<td></td></tr>';
}
if(isset($arrMem['MemTotal'])) {
	$fltUsed = $arrMem['MemTotal'] - ($arrMem['MemAvailable'] ?? $arrMem['MemFree'] ?? 0);
	echo '<tr><th align="left">Memory in use</th>' . fOvBar($fltUsed, $arrMem['MemTotal'])
		. '<td>' . fOvBytes($fltUsed, false) . ' of ' . fOvBytes($arrMem['MemTotal'], false) . '</td></tr>';
}
if(!empty($arrMem['SwapTotal'])) {
	$fltUsed = $arrMem['SwapTotal'] - ($arrMem['SwapFree'] ?? 0);
	echo '<tr><th align="left">Swap in use</th>' . fOvBar($fltUsed, $arrMem['SwapTotal'])
		. '<td>' . fOvBytes($fltUsed, false) . ' of ' . fOvBytes($arrMem['SwapTotal'], false) . '</td></tr>';
}
foreach($arrTopSummary as $strLine) {
	if(strncmp($strLine, 'Tasks:', 6) == 0) {
		echo '<tr><th align="left">Processes</th><td colspan="2">' . fOvH(trim(substr($strLine, 6))) . '</td></tr>';
	}
}
echo '</table>';
if(count($arrTopProcs) > 0) {
	echo '<p class="ovnote">The busiest processes over half a second (from top), by CPU and then by memory:</p>';
	echo '<table border="1" cellpadding="4" class="ov"><tr><th>PID</th><th>User</th><th>%CPU</th><th>%Mem</th><th>Memory</th><th>State</th><th>CPU time</th><th>Command</th></tr>';
	foreach($arrTopProcs as $arrProc) {
		$fltRes = 1024 * fOvKiB($arrProc[5]);
		echo '<tr><td align="right">' . fOvH($arrProc[0]) . '</td><td>' . fOvH($arrProc[1]) . '</td><td align="right">' . fOvH($arrProc[8])
			. '</td><td align="right">' . fOvH($arrProc[9]) . '</td>' . fOvBytes($fltRes) . '<td align="center">' . fOvH($arrProc[7])
			. '</td><td align="right">' . fOvH($arrProc[10]) . '</td><td>' . fOvH($arrProc[11]) . '</td></tr>';
	}
	echo '</table>';
} else {
	echo '<p class="ovnote">The process list (top) isn\'t available to the web server.</p>';
}

//----- Disk space by filesystem (df).
echo '<H3>Disk Space</H3>';
//The disk space guard: its levels, and what prim_server saw of each disk PRIMAL uses on this server (disk_status).
$intDiskStop = fDiskSetting('disk_stop_pct', 95);
$intDiskResume = fDiskSetting('disk_resume_pct', 90);
$intDiskPrune = fDiskSetting('disk_prune_pct', 80);
$bDiskOverride = (fDiskSetting('disk_override', 0) == 1);
$arrDiskStatus = array();
$intDiskAge = null;
foreach(fDiskStatusRows() as $row) {
	if($row['servername'] === $strServer) {
		$arrDiskStatus[$row['mount']] = $row;
		$intDiskAge = ($intDiskAge === null) ? (int)$row['age'] : min($intDiskAge, (int)$row['age']);
	}
}
$bDiskFull = false;
foreach($arrDiskStatus as $row) {
	$bDiskFull = $bDiskFull || ((int)$row['is_full'] == 1);
}
echo '<p class="ovnote">PRIMAL stops (receiving, processing, sending, requests and retention) when a disk it uses is ' . $intDiskStop
	. '% full <span style="border-left:2px solid #c00">&nbsp;</span>, and carries on once every one is below ' . $intDiskResume . '%.  '
	. ($intDiskPrune > 0 ? 'From ' . $intDiskPrune . '% <span style="border-left:2px dashed #e67b02">&nbsp;</span> retention removes the oldest sent studies early.  '
		: 'Early removal of sent studies is off.  ')
	. 'The levels are disk_stop_pct, disk_resume_pct and disk_prune_pct (Setup, Database).'
	. ($intDiskAge === null ? '  <span style="color:#e67b02">prim_server hasn\'t reported on the disks in the last 10 minutes.</span>'
		: ($intDiskAge > 120 ? '  <span style="color:#e67b02">prim_server last looked at the disks ' . $intDiskAge . ' seconds ago.</span>' : '')) . '</p>';
if($bDiskFull || $bDiskOverride) {
	echo '<form method="post" action="' . fOvH($strSelf) . '"><input type="hidden" name="token" value="' . fOvH($_SESSION['svc_token']) . '">';
	if($bDiskOverride) {
		echo '<p><b style="color:#e67b02">Overridden:</b> PRIMAL keeps running with a full disk until no disk is at the stop level; then the override ends by itself. '
			. '<button type="submit" name="action" value="override_off">Stop overriding</button></p>';
	} else {
		echo '<p><b style="color:#c00">PRIMAL is stopped for a full disk.</b>  Free space on it, or keep running anyway (the logs and the database may be on the same disk): '
			. '<button type="submit" name="action" value="override_on" onclick="return confirm(\'Keep PRIMAL running with a disk at or above ' . $intDiskStop
			. '%?  If it fills up, receiving, the logs or the database can fail.\');">Keep running</button></p>';
	}
	echo '</form>';
}
$arrOut = array();
$intRet = 0;
exec('/usr/bin/df -P -T -B1 -x tmpfs -x devtmpfs -x overlay -x squashfs -x efivarfs -x nsfs -x configfs 2>/dev/null', $arrOut, $intRet);
echo '<table border="1" cellpadding="4" class="ov"><tr><th>Mounted on</th><th>Device</th><th>Type</th><th>Size</th><th>Used</th><th>Free</th><th>Use</th><th>PRIMAL keeps there</th></tr>';
foreach(array_slice($arrOut, 1) as $strLine) {
	//Filesystem, Type, Size, Used, Available, Capacity (df's Use%, the figure prim_server uses), Mounted on.
	$arrFields = preg_split('/\s+/', trim($strLine), 7);
	if(count($arrFields) == 7) {
		$arrStatus = $arrDiskStatus[$arrFields[6]] ?? null;
		$strUses = '';
		if($arrStatus !== null) {
			$strUses = fOvH(str_replace('; ', "\n", (string)$arrStatus['uses']));
			$strUses = nl2br($strUses);
			if((int)$arrStatus['is_full'] == 1) {
				$strUses = '<b style="color:#c00">At the stop level' . ($bDiskOverride ? ' (overridden)' : '') . '.</b>'
					. ($arrStatus['paused'] != '' && !$bDiskOverride ? '<br>Waiting: ' . fOvH($arrStatus['paused']) : '') . '<br>' . $strUses;
			}
		}
		echo '<tr><td>' . fOvH($arrFields[6]) . '</td><td>' . fOvH($arrFields[0]) . '</td><td>' . fOvH($arrFields[1]) . '</td>'
			. fOvBytes($arrFields[2]) . fOvBytes($arrFields[3]) . fOvBytes($arrFields[4]) . fOvDiskBar((int)rtrim($arrFields[5], '%'), $intDiskStop, $intDiskPrune)
			. '<td style="font-size:smaller">' . $strUses . '</td></tr>';
	}
}
echo '</table>';

//----- PRIMAL's folders (du): one row for each DICOM receiver (not the !Global! defaults), in receiver order, and the same six columns.
echo '<H3>PRIMAL Folders</H3>';
$arrFolderCols = array('rec_dir' => 'Inbound', 'proc_dir' => 'Processing', 'out_dir' => 'Outbound', 'sent_dir' => 'Sent', 'hold_dir' => 'Hold', 'error_dir' => 'Error');
$arrReceivers = fOvRows("SELECT conf_rec_id, conf_name, active, " . implode(', ', array_keys($arrFolderCols))
	. " FROM conf_rec WHERE rec_type <> '3' AND conf_name NOT LIKE '!%' ORDER BY conf_rec_id;") ?? array();
$arrDirs = array();
foreach($arrReceivers as $arrRec) {
	foreach(array_keys($arrFolderCols) as $strCol) {
		$strDir = rtrim((string)$arrRec[$strCol], '/');
		if($strDir !== '' && !in_array($strDir, $arrDirs, true)) {
			$arrDirs[] = $strDir;
		}
	}
}
$arrDirs[] = '/var/log/primal';
$fltDuStart = microtime(true);
$arrSizes = fOvDu($arrDirs, 30);
$fltDuTime = microtime(true) - $fltDuStart;
echo '<table border="1" cellpadding="4" class="ov"><tr><th>Receiver</th>';
foreach($arrFolderCols as $strName) {
	echo '<th>' . $strName . '</th>';
}
echo '<th>Total</th></tr>';
$arrShown = array();          //Folder => the receiver whose row counted it.
$arrColTotals = array_fill_keys(array_keys($arrFolderCols), 0.0);
$fltGrand = 0.0;
$arrNotes = array();
foreach($arrReceivers as $arrRec) {
	$strName = $arrRec['conf_rec_id'] . ' ' . $arrRec['conf_name'] . ($arrRec['active'] ? '' : ' (inactive)');
	echo '<tr><td>' . fOvH($strName) . '</td>';
	$fltRow = 0.0;
	foreach(array_keys($arrFolderCols) as $strCol) {
		$strDir = rtrim((string)$arrRec[$strCol], '/');
		if($strDir === '') {
			echo '<td class="dim">-</td>';
		} elseif(isset($arrShown[$strDir])) {
			//Shared with an earlier receiver: counted there only.
			echo '<td class="dim" title="' . fOvH($strDir) . '">as ' . fOvH($arrShown[$strDir]) . '</td>';
		} else {
			$arrShown[$strDir] = $arrRec['conf_rec_id'];
			list($fltSize, $strNote) = $arrSizes[$strDir];
			if($fltSize === null) {
				echo '<td class="dim" title="' . fOvH($strDir) . '">' . fOvH($strNote) . '</td>';
			} else {
				echo fOvBytes($fltSize, true, $strDir, $strNote != '' ? 'color:#e67b02' : '');
				$fltRow += $fltSize;
				$arrColTotals[$strCol] += $fltSize;
			}
			if($strNote != '' && $fltSize !== null) {
				$arrNotes[] = $strDir . ': ' . $strNote;
			}
		}
	}
	$fltGrand += $fltRow;
	echo '<td align="right"><b>' . fOvBytes($fltRow, false) . '</b></td></tr>';
}
if(count($arrReceivers) == 0) {
	echo '<tr><td class="dim" colspan="8">No DICOM receivers are set up.</td></tr>';
}
echo '<tr><td><b>Total</b></td>';
foreach($arrColTotals as $fltTotal) {
	echo '<td align="right"><b>' . fOvBytes($fltTotal, false) . '</b></td>';
}
echo '<td align="right"><b>' . fOvBytes($fltGrand, false) . '</b></td></tr>';
list($fltLogs, $strLogNote) = $arrSizes['/var/log/primal'];
echo '<tr><td>Logs (/var/log/primal)</td><td colspan="6"></td>' . ($fltLogs === null ? '<td class="dim">' . fOvH($strLogNote) . '</td>' : fOvBytes($fltLogs)) . '</tr>';
echo '</table>';
echo '<p class="ovnote">Measured with du in ' . number_format($fltDuTime, 1) . ' seconds.  Hover over a size for its folder.  '
	. 'A folder that more than one receiver uses is counted in the first one\'s row only.  A folder that takes more than 30 seconds shows as timed out.';
if(count($arrNotes) > 0) {
	echo '<br><span style="color:#e67b02">The web server couldn\'t read everything in: ' . fOvH(implode('; ', $arrNotes)) . '.  Those sizes are too small.</span>';
}
echo '</p>';

//----- The primal database's tables, always in this order: the studies and the work queues, and within a group by role.
echo '<H3>Database Tables (primal)</H3>';
$arrTableGroups = array(
	'Studies' => array('patient', 'study', 'study_puid', 'series', 'image'),
	'Work' => array('receive', 'process', 'send', 'reprocess', 'tag_edit', 'tag_edit_change', 'hl7msg'));
$arrInfo = array();
foreach(fOvRows("SELECT TABLE_NAME, TABLE_ROWS, DATA_LENGTH, INDEX_LENGTH, DATA_FREE FROM information_schema.TABLES"
	. " WHERE TABLE_SCHEMA = 'primal' AND TABLE_TYPE = 'BASE TABLE';") ?? array() as $arrRow) {
	$arrInfo[strtolower($arrRow['TABLE_NAME'])] = $arrRow;
}
echo '<table border="1" cellpadding="4" class="ov"><tr><th>Table</th><th>Rows (about)</th><th>Data</th><th>Indexes</th><th>Total</th><th>Free in file</th></tr>';
$arrSum = array(0.0, 0.0, 0.0, 0.0);
foreach($arrTableGroups as $strGroup => $arrTables) {
	echo '<tr><td class="grp" colspan="6">' . fOvH($strGroup) . '</td></tr>';
	foreach($arrTables as $strTable) {
		$arrRow = $arrInfo[strtolower($strTable)] ?? null;
		echo '<tr><td>' . fOvH($strTable) . '</td>';
		if($arrRow === null) {
			echo '<td class="dim" colspan="5">not in the database</td></tr>';
			continue;
		}
		$fltData = (float)$arrRow['DATA_LENGTH'];
		$fltIndex = (float)$arrRow['INDEX_LENGTH'];
		echo '<td align="right">' . number_format((float)$arrRow['TABLE_ROWS']) . '</td>' . fOvBytes($fltData) . fOvBytes($fltIndex)
			. fOvBytes($fltData + $fltIndex) . fOvBytes((float)$arrRow['DATA_FREE']) . '</tr>';
		$arrSum[0] += (float)$arrRow['TABLE_ROWS'];
		$arrSum[1] += $fltData;
		$arrSum[2] += $fltIndex;
		$arrSum[3] += (float)$arrRow['DATA_FREE'];
	}
}
echo '<tr><td><b>Total</b></td><td align="right"><b>' . number_format($arrSum[0]) . '</b></td><td align="right"><b>' . fOvBytes($arrSum[1], false)
	. '</b></td><td align="right"><b>' . fOvBytes($arrSum[2], false) . '</b></td><td align="right"><b>' . fOvBytes($arrSum[1] + $arrSum[2], false)
	. '</b></td><td align="right"><b>' . fOvBytes($arrSum[3], false) . '</b></td></tr></table>';
echo '<p class="ovnote">Row counts are the database\'s own estimate, so they can be off by a few percent on large tables.  '
	. '"Free in file" is space the database has set aside but isn\'t using.</p>';
echo '<p class="ovnote">This page took ' . number_format(microtime(true) - $fltPageStart, 1) . ' seconds.</p>';

Display_Footer();
echo '</BODY></HTML>';
?>
