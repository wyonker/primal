<?php
	//License GPLv3
    //Version 1.10.05
    //2026-12-23
    //Written by Will Yonker
    
    session_start();
    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
	require_once ('config.php');
	require_once ('functions.php');
	date_default_timezone_set('America/New_York');
	if(fSetupPending()) {
		//Not set up yet: the setup page, or its last step for whoever is doing it.
		header('Location: newsetup.php' . (isset($_SESSION['ns']) ? '?step=6&early=1' : ''));
		exit();
	}
echo <<<EOT
<HTML>
<!DOCTYPE html>
<HEAD>
	<TITLE>PRIMAL Web Interface</TITLE>
	<!-- Written by Will Yonker-->
    <link rel="stylesheet" href="default.css">
</HEAD>
<BODY>
   <H1>PRIMAL Web Interface</H1>
   <br><br><br>
   <h2>Login Screen</h2><br />
   <form name="form1" method="post" action="login2.php">
      <table>
         <tr><td>User Name:</td><td>
         <input type="text" name="username"></td></tr>
         <tr><td>Password:</td><td>
         <input type="password" name="password"></td></tr>
         <tr><td>AD Auth?</td>
         <td><input type="checkbox" id="cbLDAP" name="cbLDAP"></td></tr>
      </table> <br>
      <input type="submit" value="Submit">
      &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
      <input type="reset" value="Clear" /><br><br>
      <br>
EOT;
if(isset($_SESSION['retry'])) {
    if ($_SESSION['retry'] == 1) {
        $err_msg = "Error:  Invalid username or password entered!";
    } elseif ($_SESSION['retry'] == 2) {
        $err_msg = "Error:  Invalid username or password entered!";
    } elseif ($_SESSION['retry'] == 3) {
        $err_msg = "Error:  Database inconsistancy!  Please contact your administrator.";
    } elseif ($_SESSION['retry'] == 4) {
        $err_msg = "Error:  Invalid username or password entered!";
    } elseif ($_SESSION['retry'] == 6) {
        $err_msg = "Password changed.  Log in with the new password.";
    } elseif ($_SESSION['retry'] == 7) {
        $intLockMinutes = max(1, (int)($_SESSION['lock_minutes'] ?? 1));
        $err_msg = "Error:  Too many failed logins.  This account is locked for " . $intLockMinutes
            . ($intLockMinutes == 1 ? " minute" : " minutes") . ", or until an administrator unlocks it.";
    } elseif ($_SESSION['retry'] == 8) {
        $intIdle = max(1, (int)($_SESSION['timeout_minutes'] ?? 1));
        $err_msg = "Logged out after " . $intIdle . ($intIdle == 1 ? " minute" : " minutes") . " without activity.  Log in again.";
    } elseif ($_SESSION['retry'] == 9) {
        $err_msg = "Error:  AD accepted your login, but there is no PRIMAL account for it.  Ask a PRIMAL administrator to add one with AD User ticked.";
    } elseif ($_SESSION['retry'] == 10) {
        $err_msg = "Your request for PRIMAL access was declined.  If you think that's wrong, contact your PRIMAL administrator.";
    } elseif ($_SESSION['retry'] == 11) {
        $err_msg = "Error:  Your PRIMAL account isn't set up for AD logins.  Log in without the AD box, or ask a PRIMAL administrator.";
    } elseif ($_SESSION['retry'] == 12) {
        $err_msg = "Error:  PRIMAL couldn't make a secure connection to AD, so your password wasn't checked.  Tell your PRIMAL administrator.";
    }
    echo '<div style="color:#FF0000;"><blink>' . htmlspecialchars($err_msg ?? '') . "</blink></div><br>";
    //Shown once.
    unset($_SESSION['retry'], $_SESSION['lock_minutes'], $_SESSION['timeout_minutes']);
}

echo '   </form>';
Display_Footer();
echo '</BODY>';
echo '</HTML>';
?>
