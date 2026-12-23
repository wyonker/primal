<?php
	//License GPLv3
	//Version 1.00.01
	//2026-12-23
	//Written by Will Yonker
	//The primal account's email address, which it must have: PRIMAL's notices (access requests, disk, failed
	//sends, the key server, prim_server restarting) go there.  A team mailbox is best, since primal is shared.
	//A primal login without one comes here first and can't open another page until it is set (functions.php).
	//Also reached from Edit User's primal account, to change it.
    session_start();
    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
	require_once ('config.php');
	require_once ('functions.php');

if(($_SESSION['active'] ?? '') != '1' || strcasecmp((string)($_SESSION['loginid'] ?? ''), 'primal') != 0) {
	header("Location: login.php");
	exit();
}

$strError = '';
$strEmail = fPrimalEmail();
if($_SERVER['REQUEST_METHOD'] == 'POST') {
	$strEmail = trim((string)($_POST['email'] ?? ''));
	if(!fEmailValid($strEmail)) {
		$strError = "Error:  Enter one email address, such as primal-team@example.org.";
	} else {
		$stmt = $conn->prepare("UPDATE user SET email = ? WHERE loginid = 'primal'");
		$stmt->bind_param("s", $strEmail);
		$stmt->execute();
		write_to_log("The primal account's email address was set to " . $strEmail . ".");
		fAudit('user_change', '', 'primal: email set to ' . $strEmail);
		unset($_SESSION['need_email']);
		header("Location: index.php");
		exit();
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
EOT;
Display_Header2();
echo '<br><br><br>';
echo '<h2>The primal account\'s email address</h2>';
echo '<p style="max-width:40em">PRIMAL sends its notices here: requests for access, a disk filling up, sends that failed,'
	. ' the key server, and prim_server restarting after it stopped unexpectedly.  Use a mailbox the PRIMAL'
	. ' administrators all read.  No patient information is ever put in these emails.</p>';
if(!fMailInstalled()) {
	echo '<p style="max-width:40em; color:#FF0000">This server has no mail server (Postfix) yet, so nothing can be sent until one is'
		. ' installed and set up.  The address is kept until then.</p>';
}
if($strError !== '') {
	echo '<div style="color:#FF0000;">' . htmlspecialchars($strError, ENT_QUOTES) . '</div><br>';
}
echo '<form action="primal_email.php" method="post">';
echo '<table><tr><td>Email address</td><td><input type="text" name="email" size="40" maxlength="254" value="'
	. htmlspecialchars($strEmail, ENT_QUOTES) . '" autofocus /></td></tr></table><br>';
echo '<div class="btn-group"><button type="submit" name="save">Save</button></div>';
echo '</form>';
if(!empty($_SESSION['need_email'])) {
	echo '<br><a href="logout.php">Log out</a>';
}
Display_Footer();
?>
