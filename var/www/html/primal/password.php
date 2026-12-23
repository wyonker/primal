<?php
	//License GPLv3
	//Version 1.01.02
	//2026-12-23
	//Change a password.  Reached three ways ($_SESSION['callerid']):
	//  - login2.php: a password that must be changed (active = -1, or the default password); the session isn't
	//    logged in yet (active is -1), so this is the only page it can use.
	//  - options.php: your own password, with the current one.
	//  - update_user.php: an administrator (security level 250 and up) setting another user's password, without
	//    the current one, for a user whose level isn't above their own.
	//New passwords must pass fPasswordProblem and are stored hashed (fPasswordHash, functions.php).
    session_start();
    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
	require_once ('config.php');
	require_once ('functions.php');

$strCaller = (string)($_SESSION['callerid'] ?? '');
$bAdminReset = ($strCaller == "/primal/update_user.php");
$bAllowed = false;
if($strCaller == "/primal/login2.php") {
	$bAllowed = (($_SESSION['active'] ?? '') == -1 && (string)($_SESSION['loginid'] ?? '') !== '');
} elseif($strCaller == "/primal/options.php") {
	$bAllowed = (($_SESSION['active'] ?? '') == 1 && (string)($_SESSION['loginid'] ?? '') !== '');
} elseif($bAdminReset) {
	$bAllowed = (($_SESSION['active'] ?? '') == 1 && (int)($_SESSION['login_sec_level'] ?? 0) >= 250 && (string)($_SESSION['orig_loginid'] ?? '') !== '');
}
if(!$bAllowed) {
	header ("location: login.php");
	exit();
}
//Whose password: the user being edited, or the one logged in.
$strTarget = $bAdminReset ? (string)$_SESSION['orig_loginid'] : (string)$_SESSION['loginid'];

//The user's row, or null.
function fPwUser($strLoginID) {
	global $conn;
	$stmt = $conn->prepare("SELECT loginid, login_sec_level, active, password, ad_user FROM user WHERE loginid = ?");
	$stmt->bind_param("s", $strLoginID);
	$stmt->execute();
	$result = $stmt->get_result();
	if(!$result || $result->num_rows != 1) {
		return null;
	}
	return $result->fetch_assoc();
}

if($_SERVER['REQUEST_METHOD'] == 'POST') {
	$strCurrent = (string)($_POST['curpassword'] ?? '');
	$strNew = (string)($_POST['password'] ?? '');
	$strNew2 = (string)($_POST['password2'] ?? '');
	$_SESSION['perror'] = 0;
	$row = fPwUser($strTarget);
	if($row === null) {
		$_SESSION['perror'] = 2;
	} elseif($strNew !== $strNew2) {
		$_SESSION['perror'] = 1;
	} elseif((int)($row['ad_user'] ?? 0) == 1) {
		//An AD user's password is AD's: PRIMAL has none to change.
		$_SESSION['perror'] = 8;
	} elseif($bAdminReset && (int)$row['login_sec_level'] > (int)($_SESSION['login_sec_level'] ?? 0)) {
		$_SESSION['perror'] = 7;
	} elseif(!$bAdminReset && !fPasswordCheck($strCurrent, $row['password'])) {
		$_SESSION['perror'] = 4;
	} elseif(($strProblem = fPasswordProblem($strNew, $strTarget)) !== '') {
		$_SESSION['perror'] = 6;
		$_SESSION['perror_text'] = $strProblem;
	} elseif(!$bAdminReset && fPasswordCheck($strNew, $row['password'])) {
		$_SESSION['perror'] = 6;
		$_SESSION['perror_text'] = 'The new password must be different from the current one.';
	}
	if($_SESSION['perror'] == 0) {
		//A password that had to be changed (active = -1) is changed: the account is active again.
		$intActive = ((int)$row['active'] == -1) ? 1 : (int)$row['active'];
		$strHash = fPasswordHash($strNew);
		//A new password also unlocks the account (a lockout, functions.php).
		$stmt = $conn->prepare("UPDATE user SET password = ?, active = ?, failed_logins = 0, locked_until = NULL WHERE loginid = ?");
		$stmt->bind_param("sis", $strHash, $intActive, $strTarget);
		$stmt->execute();
		write_to_log("Password changed for " . $strTarget . ($bAdminReset ? " by " . $_SESSION['loginid'] : "") . ".");
		fAudit('password', '', $bAdminReset ? 'for ' . $strTarget : 'their own');
		if($bAdminReset) {
			header ("location: setup.php");
		} else {
			//Log in again with the new password.
			$_SESSION['active'] = 0;
			$_SESSION['retry'] = 6;
			header ("location: login.php");
		}
	} else {
		header ("location: password.php");
	}
	exit();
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
EOT;
Display_Header2();
echo '<br><br><br>';
echo '<h2>Change Password</h2><br />';
if($bAdminReset) {
	echo '<h3>Setting the password for ' . htmlspecialchars($strTarget, ENT_QUOTES) . '</h3><br>';
}
$intError = (int)($_SESSION['perror'] ?? 0);
$err_msg = '';
if ($intError == 1) {
    $err_msg = "Error:  New passwords did not match!";
} elseif ($intError == 2) {
    $err_msg = "Error:  Username not found!";
} elseif ($intError == 4) {
    $err_msg = "Error:  Current password did not match!";
} elseif ($intError == 5) {
    $err_msg = "Your password has to be changed before you can go on.";
} elseif ($intError == 6) {
    $err_msg = "Error:  " . (string)($_SESSION['perror_text'] ?? '');
} elseif ($intError == 7) {
    $err_msg = "Error:  You can't set the password of a user with a higher security level than yours.";
} elseif ($intError == 8) {
    $err_msg = "Error:  This is an AD user: their password is changed in AD, not here.";
}
echo '<div style="color:#FF0000;">' . htmlspecialchars($err_msg, ENT_QUOTES) . "</div><br>";
echo '<form name="form1" method="post" action="password.php">';
echo '<table>';
if(!$bAdminReset) {
	echo '<tr><td>Current Password:</td><td><input type="password" name="curpassword" autocomplete="current-password"></td></tr>';
}
echo '<tr><td>New Password:</td><td><input type="password" name="password" autocomplete="new-password"></td></tr>';
echo '<tr><td>New Password Again:</td><td><input type="password" name="password2" autocomplete="new-password"></td></tr>';
echo '</table><br>';
echo '<p>At least 8 characters, with a capital letter and a number.  Not the default password or the login ID.</p>';
echo '<input type="submit" value="Submit"> &nbsp; <input type="reset" value="Clear" /><br><br>';
echo '</form>';
Display_Footer();
echo '</BODY>';
echo '</HTML>';
$_SESSION['perror'] = 0;
unset($_SESSION['perror_text']);
?>
