<?php
	//License GPLv3
	//Version 2.00.00
	//2026-12-03
	//Start, stop and restart prim_server (the prim_server.service systemd service) on this server.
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
?>
