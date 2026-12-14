<?php
	//License GPLv3
	//Version 2.02.00
	//2026-12-14
	//Start, stop and restart prim_server (the prim_server.service systemd service) on this server, and show
	//the storescp receivers that are running against the ones that should be.
session_start();
header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
header( "Cache-Control: no-cache, must-revalidate" );
header( "Pragma: no-cache" );

require_once('config.php');
require_once('functions.php');

if ($_SESSION['active'] != '1')
{
    header("Location: login.php");
    exit();
}

//Each form carries a per-session token, so another site can't make a logged-in browser press a button.
if(empty($_SESSION['svc_token'])) {
	$_SESSION['svc_token'] = bin2hex(random_bytes(16));
}

if($_SERVER['REQUEST_METHOD'] == 'POST') {
	$strAction = isset($_POST['action']) ? $_POST['action'] : '';
	if(!isset($_POST['token']) || !hash_equals($_SESSION['svc_token'], $_POST['token'])) {
		$_SESSION['svc_message'] = 'The request expired.  Please try again.';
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
	//Back to the page with a GET, so reloading it doesn't repeat the action.
	header("Location: setup_restart.php");
	exit();
}

$arrStatus = fPrimServerStatus();
$strState = $arrStatus['ActiveState'];
$bInstalled = ($arrStatus['LoadState'] != 'not-found');
//Keep refreshing while systemd is changing state, and for a little while after a request (a queued
//restart can take a moment to begin).
$bChanging = in_array($strState, array('activating', 'deactivating', 'reloading'), true)
	|| (isset($_SESSION['svc_requested']) && time() - $_SESSION['svc_requested'] < 15);

echo <<<EOT
<HTML>
<!DOCTYPE !DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN"
            "http://www.w3.org/TR/html4/loose.dtd">
<HEAD>
    <!-- Written by Will Yonker-->
    <TITLE>PRIMAL Web Interface</TITLE>
    <link rel="stylesheet" href="default.css">

EOT;
if($bChanging) {
	echo '    <meta http-equiv="refresh" content="3">' . "\n";
}
echo <<<EOT
</HEAD>
<BODY>
EOT;

Display_Header2();

echo '<H2>PRIMAL Service</H2>';
if(isset($_SESSION['svc_message'])) {
	echo '<p><b>' . nl2br(htmlspecialchars($_SESSION['svc_message'])) . '</b></p>';
	if(!$bChanging) {
		unset($_SESSION['svc_message']);
	}
}

if(!$bInstalled) {
	echo '<p>prim_server.service is not installed on this server.</p>';
} else {
	$arrStateText = array('active' => 'Running', 'inactive' => 'Stopped', 'failed' => 'Failed',
		'activating' => 'Starting', 'deactivating' => 'Stopping', 'reloading' => 'Reloading');
	$strStateText = isset($arrStateText[$strState]) ? $arrStateText[$strState] : $strState;
	$strColor = ($strState == 'active') ? 'green' : (($strState == 'failed' || $strState == 'inactive') ? 'red' : 'orange');
	echo '<table border="1" cellpadding="4">';
	echo '<tr><th align="left">prim_server</th><td><b style="color:' . $strColor . '">' . htmlspecialchars($strStateText) . '</b>';
	if($arrStatus['SubState'] != '' && $arrStatus['SubState'] != $strState) {
		echo ' (' . htmlspecialchars($arrStatus['SubState']) . ')';
	}
	echo '</td></tr>';
	if($strState == 'active') {
		echo '<tr><th align="left">Since</th><td>' . htmlspecialchars($arrStatus['ActiveEnterTimestamp']) . '</td></tr>';
		echo '<tr><th align="left">Process ID</th><td>' . htmlspecialchars($arrStatus['MainPID']) . '</td></tr>';
	} elseif($arrStatus['InactiveEnterTimestamp'] != '') {
		echo '<tr><th align="left">Stopped at</th><td>' . htmlspecialchars($arrStatus['InactiveEnterTimestamp']) . '</td></tr>';
	}
	if($strState == 'failed' && $arrStatus['Result'] != '') {
		echo '<tr><th align="left">Reason</th><td>' . htmlspecialchars($arrStatus['Result']) . '</td></tr>';
	}
	echo '</table><br>';

	$strToken = htmlspecialchars($_SESSION['svc_token']);
	echo '<form method="post" action="setup_restart.php">';
	echo '<input type="hidden" name="token" value="' . $strToken . '">';
	if($strState != 'active' && $strState != 'activating') {
		echo '<button type="submit" name="action" value="start">Start</button> ';
	}
	if($strState == 'active' || $strState == 'activating') {
		echo '<button type="submit" name="action" value="restart" onclick="return confirm(\'Restart prim_server?  Receiving pauses for a few seconds.\');">Restart</button> ';
		echo '<button type="submit" name="action" value="stop" onclick="return confirm(\'Stop prim_server?  This server stops receiving, processing and sending until it is started again.\');">Stop</button>';
	}
	echo '</form>';
	echo '<p><small>This controls prim_server on this server only.  Changes to receivers (new receivers, ports, AE titles) take effect after a restart.<br>';
	echo 'Stopping lets prim_server finish the step it is working on, so it can take a moment.</small></p>';
}

//The storescp listeners this server should have (its active DICOM receivers) against the ones running.
fShowReceivers($strState);

//The end of prim_server's log, when the web server is allowed to read it.
$strLogFile = '/var/log/primal/primal.log';
if(is_readable($strLogFile)) {
	$intSize = filesize($strLogFile);
	$handle = fopen($strLogFile, 'r');
	if($handle !== false) {
		$intRead = min($intSize, 8192);
		fseek($handle, $intSize - $intRead);
		$arrLines = explode("\n", rtrim(fread($handle, $intRead)));
		fclose($handle);
		if($intRead < $intSize) {
			array_shift($arrLines);   //Probably a partial line.
		}
		echo '<H3>Recent log (' . htmlspecialchars($strLogFile) . ')</H3>';
		echo '<pre>' . htmlspecialchars(implode("\n", array_slice($arrLines, -20))) . '</pre>';
	}
}

echo '<H3><a href="setup.php">Return to Setup</a></H3>';

Display_Footer();
echo '</BODY>';
echo '</HTML>';

//Every storescp running on this machine, from /proc.  prim_server starts one per DICOM receiver:
//  storescp --fork +cl <n> -aet <AET> -tos <n> -ll <level> -od <rec_dir> -ss <conf_rec_id> -xf <cfg> Default -fe .dcm <port>
//With --fork each association is handled by a child storescp; a listener is a storescp whose parent isn't one.
function fRunningStorescp() {
	$arrProcs = array();
	$intBoot = 0;
	if(preg_match('/^btime (\d+)$/m', (string)@file_get_contents('/proc/stat'), $arrMatch)) {
		$intBoot = (int)$arrMatch[1];
	}
	//Each storescp's arguments and stat line, from prim_service_web (with SELinux enforcing the web server
	//can't see prim_server's processes itself), or else from /proc directly.
	$arrRaw = array();
	$arrOut = array();
	$intRet = 1;
	exec(PRIMAL_BIN . '/prim_service_web storescp 2>/dev/null', $arrOut, $intRet);
	if($intRet == 0) {
		foreach($arrOut as $strLine) {
			$arrParts = explode("\t", $strLine);
			if(count($arrParts) >= 3 && ctype_digit($arrParts[0])) {
				$arrRaw[(int)$arrParts[0]] = array(array_slice($arrParts, 2), $arrParts[1]);
			}
		}
	} else {
		foreach((array)@scandir('/proc') as $strPID) {
			if(!ctype_digit((string)$strPID)) {
				continue;
			}
			$strCmd = @file_get_contents('/proc/' . $strPID . '/cmdline');
			if($strCmd === false || $strCmd === '') {
				continue;
			}
			$arrRaw[(int)$strPID] = array(explode("\0", rtrim($strCmd, "\0")), (string)@file_get_contents('/proc/' . $strPID . '/stat'));
		}
	}
	foreach($arrRaw as $strPID => $arrEntry) {
		list($arrArgs, $strStat) = $arrEntry;
		if(basename($arrArgs[0]) != 'storescp') {
			continue;
		}
		$arrProc = array('pid' => (int)$strPID, 'ppid' => 0, 'start' => 0, 'bin' => $arrArgs[0],
			'aet' => '', 'dir' => '', 'recid' => '', 'port' => '', 'children' => 0);
		//stat: "pid (comm) state ppid ...": field 4 is the parent, field 22 the start time in clock ticks after boot.
		$intPos = strrpos($strStat, ')');
		if($intPos !== false) {
			$arrStat = explode(' ', trim(substr($strStat, $intPos + 1)));
			$arrProc['ppid'] = isset($arrStat[1]) ? (int)$arrStat[1] : 0;
			if($intBoot > 0 && isset($arrStat[19])) {
				$arrProc['start'] = $intBoot + (int)floor((int)$arrStat[19] / 100);
			}
		}
		for($intLC = 1; $intLC < count($arrArgs); $intLC++) {
			$strNext = isset($arrArgs[$intLC + 1]) ? $arrArgs[$intLC + 1] : '';
			if($arrArgs[$intLC] == '-aet' || $arrArgs[$intLC] == '--aetitle') {
				$arrProc['aet'] = $strNext;
			} elseif($arrArgs[$intLC] == '-od' || $arrArgs[$intLC] == '--output-directory') {
				$arrProc['dir'] = $strNext;
			} elseif($arrArgs[$intLC] == '-ss' || $arrArgs[$intLC] == '--sort-on-study-uid') {
				$arrProc['recid'] = $strNext;
			}
		}
		if(ctype_digit(end($arrArgs))) {
			$arrProc['port'] = end($arrArgs);
		}
		$arrProcs[(int)$strPID] = $arrProc;
	}
	//Count each listener's associations and keep only the listeners.
	foreach($arrProcs as $arrProc) {
		if(isset($arrProcs[$arrProc['ppid']])) {
			$arrProcs[$arrProc['ppid']]['children']++;
		}
	}
	$arrListeners = array();
	foreach($arrProcs as $intPID => $arrProc) {
		if(!isset($arrProcs[$arrProc['ppid']])) {
			$arrListeners[$intPID] = $arrProc;
		}
	}
	ksort($arrListeners);
	return $arrListeners;
}

//The receivers prim_server starts on this server: active, DICOM (rec_type 1), not !Global!, and with Server
//set to this server's name.  Without SERVERNAME in primal.db, also those left at blank or localhost (as prim_server does).
function fExpectedReceivers() {
	global $conn;
	$strName = fPrimalServerName();
	$bConfigured = (bool)preg_match('/^[ \t]*SERVERNAME[ \t]*=[ \t]*[A-Za-z0-9._-]{1,64}[ \t\r]*$/m', (string)@file_get_contents('/etc/primal/primal.db'));
	$strCond = "conf_server = '" . $conn->real_escape_string($strName) . "'";
	if(!$bConfigured) {
		$strCond = "(" . $strCond . " OR conf_server IS NULL OR TRIM(conf_server) IN ('', 'localhost'))";
	}
	$arrRecs = array();
	$result = $conn->query("SELECT conf_rec_id, conf_name, rec_port, rec_aet, rec_dir FROM conf_rec WHERE active = 1 AND rec_type = 1 AND conf_name NOT LIKE '!%' AND " . $strCond . " ORDER BY conf_rec_id;");
	while($result && ($row = mysqli_fetch_assoc($result))) {
		$arrRecs[] = $row;
	}
	return $arrRecs;
}

function fShowReceivers($strState) {
	$arrRecs = fExpectedReceivers();
	$arrListeners = fRunningStorescp();
	$bRestart = false;
	echo '<H3>Receivers (storescp)</H3>';
	echo '<table border="1" cellpadding="4">';
	echo '<tr><th>Receiver</th><th>Should listen on</th><th>Status</th><th>Running storescp</th></tr>';
	if(empty($arrRecs)) {
		echo '<tr><td colspan="4">No active DICOM receivers are set up for ' . htmlspecialchars(fPrimalServerName()) . '.</td></tr>';
	}
	foreach($arrRecs as $arrRec) {
		//The listener prim_server started for this receiver carries its id (-ss); failing that, one on its port.
		$intFound = 0;
		foreach($arrListeners as $intPID => $arrProc) {
			if($arrProc['recid'] === (string)$arrRec['conf_rec_id']) {
				$intFound = $intPID;
				break;
			}
		}
		if($intFound == 0) {
			foreach($arrListeners as $intPID => $arrProc) {
				if($arrProc['port'] === trim((string)$arrRec['rec_port'])) {
					$intFound = $intPID;
					break;
				}
			}
		}
		echo '<tr><td>' . htmlspecialchars($arrRec['conf_rec_id'] . ' - ' . $arrRec['conf_name']) . '</td>';
		echo '<td>' . htmlspecialchars(trim((string)$arrRec['rec_aet']) . ' : ' . trim((string)$arrRec['rec_port'])) . '</td>';
		if($intFound == 0) {
			echo '<td><b style="color:red">Not running</b></td><td></td></tr>';
			$bRestart = true;
			continue;
		}
		$arrProc = $arrListeners[$intFound];
		unset($arrListeners[$intFound]);
		$arrDiff = array();
		if($arrProc['port'] !== trim((string)$arrRec['rec_port'])) {
			$arrDiff[] = 'port';
		}
		if($arrProc['aet'] !== trim((string)$arrRec['rec_aet'])) {
			$arrDiff[] = 'AE title';
		}
		if($arrProc['recid'] !== (string)$arrRec['conf_rec_id']) {
			$arrDiff[] = 'receiver';
		}
		if(empty($arrDiff)) {
			echo '<td><b style="color:green">Running</b></td>';
		} else {
			echo '<td><b style="color:orange">Running, different ' . implode(', ', $arrDiff) . '</b></td>';
			$bRestart = true;
		}
		echo '<td>' . fListenerText($arrProc) . '</td></tr>';
	}
	foreach($arrListeners as $arrProc) {
		echo '<tr><td>' . ($arrProc['recid'] !== '' ? 'Receiver ' . htmlspecialchars($arrProc['recid']) : '(unknown)') . '</td><td></td>';
		echo '<td><b style="color:orange">Running, not expected</b></td><td>' . fListenerText($arrProc) . '</td></tr>';
	}
	echo '</table>';
	if($bRestart && $strState == 'active') {
		echo '<p><small>A receiver that is not running, or runs with old settings, starts with the new ones when prim_server is restarted.  If it still does not start, see the log below.</small></p>';
	}
	if(!empty($arrListeners)) {
		echo '<p><small>"Not expected" is a storescp for a receiver that is inactive, belongs to another server or was removed, or one prim_server did not start (an old PRIMAL install, or started by hand).</small></p>';
	}
}

//The server's own time zone (/etc/localtime), as systemd and primal.log show times, rather than PHP's
//(often UTC); PHP's when /etc/localtime can't be read.
function fServerTimeZone() {
	$strLink = @readlink('/etc/localtime');
	if($strLink !== false && ($intPos = strpos($strLink, 'zoneinfo/')) !== false) {
		try {
			return new DateTimeZone(substr($strLink, $intPos + 9));
		} catch(Exception $e) {
		}
	}
	return new DateTimeZone(date_default_timezone_get());
}

function fListenerText($arrProc) {
	$strText = 'PID ' . $arrProc['pid'] . ', ' . $arrProc['aet'] . ' : ' . $arrProc['port'];
	if($arrProc['start'] > 0) {
		$objTime = new DateTime('@' . $arrProc['start']);
		$objTime->setTimezone(fServerTimeZone());
		$strText .= ', since ' . $objTime->format('Y-m-d H:i:s T');
	}
	if($arrProc['children'] > 0) {
		$strText .= ', ' . $arrProc['children'] . ' open connection' . ($arrProc['children'] == 1 ? '' : 's');
	}
	if(dirname($arrProc['bin']) != PRIMAL_BIN) {
		$strText .= ', ' . $arrProc['bin'];
	}
	return htmlspecialchars($strText);
}
?>
