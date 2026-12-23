<?php
	//License GPLv3
	//Version 1.00.01
	//2026-12-23
	//Written by Will Yonker
	//Asking for a PRIMAL account.  Only for someone AD has just accepted who has no PRIMAL account (login2.php
	//sets ar_loginid and ar_time): the request is for that AD name only, and only for 10 minutes after the login.
	//Nobody is logged in here.  The request waits on Setup User for an administrator to create the account or
	//decline it, and an email tells the primal account's address.  A declined request is kept, so they can't
	//ask again until an administrator allows it (Setup User).
    session_start();
    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
	require_once ('config.php');
	require_once ('functions.php');

define('PRIMAL_REQUEST_SECONDS', 600);
$strLoginID = (string)($_SESSION['ar_loginid'] ?? '');
if(!fLoginIDValid($strLoginID) || time() - (int)($_SESSION['ar_time'] ?? 0) > PRIMAL_REQUEST_SECONDS) {
	unset($_SESSION['ar_loginid'], $_SESSION['ar_name'], $_SESSION['ar_email'], $_SESSION['ar_time']);
	header("Location: login.php");
	exit();
}
//Forget the request permission (after it is used, or when it no longer applies).
function fArDone() {
	unset($_SESSION['ar_loginid'], $_SESSION['ar_name'], $_SESSION['ar_email'], $_SESSION['ar_time']);
}
//An account made since the login, or a request declined: back to the login page.
$stmt = $conn->prepare("SELECT COUNT(*) AS n FROM user WHERE loginid = ?");
$stmt->bind_param("s", $strLoginID);
$stmt->execute();
if((int)$stmt->get_result()->fetch_assoc()['n'] > 0) {
	fArDone();
	header("Location: login.php");
	exit();
}
$stmt = $conn->prepare("SELECT username, email, note, status, trequest FROM access_request WHERE loginid = ?");
$stmt->bind_param("s", $strLoginID);
$stmt->execute();
$rowReq = $stmt->get_result()->fetch_assoc();
if($rowReq && (int)$rowReq['status'] == 1) {
	fArDone();
	$_SESSION['retry'] = 10;
	header("Location: login.php");
	exit();
}

$strName = (string)($rowReq['username'] ?? ($_SESSION['ar_name'] ?? ''));
$strEmail = (string)($rowReq['email'] ?? ($_SESSION['ar_email'] ?? ''));
$strNote = (string)($rowReq['note'] ?? '');
$strError = '';
$bSent = false;
if($_SERVER['REQUEST_METHOD'] == 'POST') {
	if(isset($_POST['cancel'])) {
		fArDone();
		header("Location: login.php");
		exit();
	}
	$strName = trim((string)($_POST['name'] ?? ''));
	$strEmail = trim((string)($_POST['email'] ?? ''));
	$strNote = trim(str_replace("\r", '', (string)($_POST['note'] ?? '')));
	if($strName === '' || strlen($strName) > 64 || preg_match('/[\x00-\x1f\x7f<>"]/', $strName)) {
		$strError = "Error:  Enter your name (up to 64 characters).";
	} elseif($strEmail !== '' && !fEmailValid($strEmail)) {
		$strError = "Error:  That email address doesn't look right.  Leave it blank if you'd rather.";
	} elseif(strlen($strNote) > 500 || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $strNote)) {
		$strError = "Error:  The note can be up to 500 characters.";
	} else {
		if($rowReq) {
			//Asking again while the request waits: the request is updated, and no second email goes out.
			$stmt = $conn->prepare("UPDATE access_request SET username = ?, email = ?, note = ? WHERE loginid = ? AND status = 0");
			$stmt->bind_param("ssss", $strName, $strEmail, $strNote, $strLoginID);
			$stmt->execute();
			write_to_log("Access request from AD user " . $strLoginID . " updated.");
		} else {
			$stmt = $conn->prepare("INSERT INTO access_request (loginid, username, email, note, status, trequest) VALUES (?, ?, ?, ?, 0, NOW())");
			$stmt->bind_param("ssss", $strLoginID, $strName, $strEmail, $strNote);
			$stmt->execute();
			write_to_log("Access request from AD user " . $strLoginID . " (" . $strName . ").");
			fAudit('access_request', '', 'asked for access', $strLoginID);
			fQueueMail('access_request', "PRIMAL access request from " . $strLoginID,
				"AD user " . $strLoginID . " asks for a PRIMAL account on " . fPrimalServerName() . ".\n\n"
				. "Name:  " . $strName . "\n"
				. "Email: " . ($strEmail === '' ? "(none given)" : $strEmail) . "\n"
				. "Note:  " . ($strNote === '' ? "(none)" : $strNote) . "\n\n"
				. "AD accepted their password; PRIMAL has no account for them.  To create the account or decline the\n"
				. "request, open Setup, then Users, on " . fPrimalServerName() . ".\n");
		}
		fArDone();
		$bSent = true;
	}
}

echo <<<EOT
<HTML>
<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN"
            "http://www.w3.org/TR/html4/loose.dtd">
<HEAD>
    <TITLE>PRIMAL Web Interface</TITLE>
    <!-- Written by Will Yonker-->
    <link rel="stylesheet" href="default.css">
</HEAD>
<BODY>
<H1>PRIMAL Web Interface</H1>
EOT;
echo '<h2>Request access</h2>';
if($bSent) {
	echo '<p style="max-width:40em">Your request has been sent to the PRIMAL administrators.  Once they have made your account,'
		. ' log in with the AD box ticked, as you just did.</p>';
	echo '<p><a href="login.php">Back to the login page</a></p>';
} else {
	echo '<p style="max-width:40em">AD accepted your login as <b>' . htmlspecialchars($strLoginID, ENT_QUOTES) . '</b>, but there is no'
		. ' PRIMAL account for you yet.  You can ask the PRIMAL administrators for one.</p>';
	if($rowReq) {
		echo '<p style="max-width:40em">You asked on ' . htmlspecialchars((string)$rowReq['trequest'], ENT_QUOTES) . ', and the request is'
			. ' still waiting.  You can change it below.</p>';
	}
	if($strError !== '') {
		echo '<div style="color:#FF0000;">' . htmlspecialchars($strError, ENT_QUOTES) . '</div><br>';
	}
	echo '<form action="request_access.php" method="post"><table>';
	echo '<tr><td>Your name</td><td><input type="text" name="name" size="40" maxlength="64" value="' . htmlspecialchars($strName, ENT_QUOTES) . '" /></td></tr>';
	echo '<tr><td>Email (optional)</td><td><input type="text" name="email" size="40" maxlength="254" value="' . htmlspecialchars($strEmail, ENT_QUOTES) . '" /></td></tr>';
	echo '<tr><td style="vertical-align:top">What you need<br><small>(optional)</small></td><td><textarea name="note" rows="4" cols="40" maxlength="500"'
		. ' placeholder="For example, which receivers and why">' . htmlspecialchars($strNote, ENT_QUOTES) . '</textarea></td></tr>';
	echo '</table><br><div class="btn-group">';
	echo '<button type="submit" name="send">' . ($rowReq ? 'Update request' : 'Send request') . '</button>';
	echo '<button type="submit" name="cancel">Cancel</button></div></form>';
}
echo '</BODY></HTML>';
?>
