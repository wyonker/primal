<?php
    //Version 3.02.01
    //Build 2
    //2026-12-23
    //License GPLv3
    //Add a user (security level 250 and up, from Setup User).  The new user's password is set here and stored
    //hashed (fPasswordHash, functions.php); Active -1 (the default) makes them change it at their first login.
    //?ar=<AD login> (Create account on Setup User): filled in from that access request, as an AD user; the
    //request is removed once the account is added.
    session_start();
    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
    require_once('config.php');
    require_once('functions.php');

if (($_SESSION['active'] ?? '') != '1')
{
    header("Location: login.php");
    exit();
}
if ((int)($_SESSION['login_sec_level'] ?? 0) < 250)
{
    header("Location: index.php");
    exit();
}
if (isset($_SESSION['obj']) || isset($_SESSION['obj1']))
{
    unset($_SESSION['obj']);
    unset($_SESSION['obj1']);
}
function fAuH($strValue) {
	return htmlspecialchars((string)$strValue, ENT_QUOTES);
}

$query="SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = 'primalarc';";
$result=$conn->query($query);
$has_migration = $result->num_rows;
$strErrors = '';
if($_SERVER['REQUEST_METHOD'] == 'POST') {
	if(isset($_POST['cancel'])) {
		header("Location: /primal/setup.php");
		exit();
	}
	if(isset($_POST['reset'])) {
		header("Location: add_user.php");
		exit();
	}
	$strLogin = (string)($_POST['add_loginid'] ?? '');
	if (!fLoginIDValid($strLogin)) {
		$strErrors .= "Error:  Login ID must be 1 to 36 letters, numbers, dots, dashes or underscores (for an AD user, their AD name).  Please try again...<br>";
	} else {
		$stmt = $conn->prepare("SELECT COUNT(*) AS total FROM user WHERE loginid = ?");
		$stmt->bind_param("s", $strLogin);
		$stmt->execute();
		$row = $stmt->get_result()->fetch_assoc();
		if ((int)$row['total'] > 0) {
			$strErrors .= "Error:  That Login ID exists.  Please try again...<br>";
		}
	}
	$strLevel = (string)($_POST['add_login_sec_level'] ?? '');
	if (!ctype_digit($strLevel) || (int)$strLevel < 1 || (int)$strLevel > 254) {
		$strErrors .= "Error:  Security Level must be a number from 1 - 254.  Please try again...<br>";
	} elseif ((int)$strLevel > (int)$_SESSION['login_sec_level']) {
		$strErrors .= "Error:  Cannot grant a user more permissions than yourself.  Please try again...<br>";
	}
	$aValid = array('-', '_', ' ', '.');
	if (!isset($_POST["add_user_name"]) || !ctype_alnum(str_replace($aValid, 'A', $_POST['add_user_name']))) {
		$strErrors .= "Error:  User Name can not be blank and must contain only letters, numbers, -, _, . and spaces.  Please try again...<br>";
	} elseif (strlen($_POST["add_user_name"]) > 36) {
		$strErrors .= "Error:  User Name can not be longer than 36 characters.  Please try again...<br>";
	}
	if(!in_array((string)($_POST["add_active"] ?? ''), ["-1", "0", "1"], true)) {
		$strErrors .= "Error:  Active must be -1, 0 or 1.<br>";
	}
	if(fPageSizeInput($_POST['add_page_size'] ?? '') === null) {
		$strErrors .= fPageSizeError();
	} else {
		$_POST['add_page_size'] = fPageSizeInput($_POST['add_page_size'] ?? '');
	}
	if(fSessionTimeoutInput($_POST['add_session_timeout'] ?? '') === null) {
		$strErrors .= "Error:  Timeout must be 0 (never) or a number of minutes up to " . PRIMAL_SESSION_TIMEOUT_MAX . ".<br>";
	} else {
		$_POST['add_session_timeout'] = fSessionTimeoutInput($_POST['add_session_timeout'] ?? '');
	}
	foreach(array('access_migration', 'add_send_legacy', 'add_send_smn02', 'add_send_anywhere', 'add_send_impax', 'access_audit') as $strBit) {
		$_POST[$strBit] = isset($_POST[$strBit]) ? 1 : 0;
	}
	//An AD user's password is checked by AD: no local password is set (an empty one never matches).
	$bAdUser = isset($_POST['add_ad_user']);
	$strPassword = (string)($_POST["add_password1"] ?? '');
	if($bAdUser) {
		//Nothing to check.
	} elseif($strPassword !== (string)($_POST["add_password2"] ?? '')) {
		$strErrors .= "Error:  The two passwords don't match.<br>";
	} elseif(($strProblem = fPasswordProblem($strPassword, $strLogin)) !== '') {
		$strErrors .= "Error:  " . fAuH($strProblem) . "<br>";
	}
	if($strErrors == '') {
		if($has_migration > 0) {
			$sec_bit = $_POST['access_migration'] . $_POST['add_send_legacy'] . $_POST['add_send_smn02'] . $_POST['add_send_anywhere'] . $_POST['add_send_impax'] . $_POST['access_audit'];
		} else {
			$sec_bit = "00000" . $_POST['access_audit'];
		}
		$stmt = $conn->prepare("INSERT INTO user (loginid, login_sec_level, username, active, password, page_size, sec_bit, session_timeout, ad_user) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
		$intLevel = (int)$strLevel;
		$intActive = (int)$_POST["add_active"];
		$strHash = $bAdUser ? '' : fPasswordHash($strPassword);
		$intAdUser = $bAdUser ? 1 : 0;
		$intPageSize = (int)$_POST['add_page_size'];
		$strUserName = (string)$_POST["add_user_name"];
		$intTimeout = (int)$_POST['add_session_timeout'];
		$stmt->bind_param("sisisisii", $strLogin, $intLevel, $strUserName, $intActive, $strHash, $intPageSize, $sec_bit, $intTimeout, $intAdUser);
		if($stmt->execute()) {
			write_to_log(($bAdUser ? "AD user " : "User ") . $strLogin . " added by " . $_SESSION['loginid'] . ".");
			fAudit('user_add', '', $strLogin . ': level ' . $intLevel . ', active ' . $intActive . ($bAdUser ? ', AD user' : '') . ($_POST['access_audit'] ? ', can see the audit log' : ''));
			//Any access request (waiting or declined) for this login is done with.
			$stmt = $conn->prepare("DELETE FROM access_request WHERE loginid = ?");
			$stmt->bind_param("s", $strLogin);
			$stmt->execute();
			if($stmt->affected_rows > 0) {
				write_to_log("Access request from " . $strLogin . " closed: the account was added.");
			}
			header("Location: /primal/setup_user.php");
			exit();
		}
		$strErrors .= "Error:  The user could not be added: " . fAuH($conn->error) . "<br>";
	}
}
unset($_POST["add_password1"], $_POST["add_password2"]);
//Create account from an access request: its AD login and name, as an AD user, active.
if($_SERVER['REQUEST_METHOD'] != 'POST' && fLoginIDValid((string)($_GET['ar'] ?? ''))) {
	$stmt = $conn->prepare("SELECT loginid, username FROM access_request WHERE loginid = ?");
	$strAr = (string)$_GET['ar'];
	$stmt->bind_param("s", $strAr);
	$stmt->execute();
	if($rowAr = $stmt->get_result()->fetch_assoc()) {
		$_POST['add_loginid'] = $rowAr['loginid'];
		//User Name allows letters, numbers, -, _, . and spaces, up to 36.
		$_POST['add_user_name'] = substr(trim(preg_replace('/[^A-Za-z0-9 ._-]/', '', $rowAr['username'])), 0, 36);
		$_POST['add_ad_user'] = 1;
		$_POST['add_active'] = 1;
	}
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

echo '<form action="add_user.php" method="post">';
echo '<H1>PRIMAL Web Interface</H1>';
if($strErrors != '') {
	echo '<div style="color:#FF0000;">' . $strErrors . '</div><br>';
}
echo '<table border="1">';
echo '<tr>';
echo '<td>' . 'Login ID' . '</td>';
echo '<td>' . '<input type="text" name="add_loginid" value="' . fAuH($_POST['add_loginid'] ?? '') . '" />' . '</td></tr>';
echo '<td>' . 'Security Level' . '</td>';
echo '<td>' . '<input type="text" name="add_login_sec_level" value="' . fAuH($_POST['add_login_sec_level'] ?? '') . '" />' . '</td></tr>';
echo '<td>' . 'User Name' . '</td>';
echo '<td>' . '<input type="text" name="add_user_name" value ="' . fAuH($_POST["add_user_name"] ?? '') . '" />' . '</td></tr>';
echo '<td>' . 'Active' . '</td>';
//A new user starts at -1: they change the password set here at their first login.
echo '<td>' . '<input type="text" name="add_active" value="' . fAuH($_POST["add_active"] ?? '-1') . '" />' . '</td></tr>';
echo '<tr><td>' . 'AD User' . '</td>';
echo '<td><label><input type="checkbox" name="add_ad_user" value="1"' . (isset($_POST['add_ad_user']) ? ' checked' : '') . ' /> logs in with AD</label></td></tr>';
echo '<tr><td colspan="2" style="white-space:normal; text-align:left"><div style="width:0; min-width:100%"><small>An AD user logs in with the AD box ticked'
	. ' and their AD password; the Login ID is their AD name.  They have no PRIMAL password (leave the two below blank).</small></div></td></tr>';
echo '<td>' . 'Password' . '</td>';
echo '<td>' . '<input type="password" name="add_password1" autocomplete="new-password" />' . '</td></tr>';
echo '<td>' . 'Password Again' . '</td>';
echo '<td>' . '<input type="password" name="add_password2" autocomplete="new-password" />' . '</td></tr>';
echo '<td>' . 'Page Size' . '</td>';
//A new user starts at the default page size.
echo '<td>' . '<input type="text" name="add_page_size" value="' . htmlspecialchars((string)($_POST["add_page_size"] ?? PRIMAL_PAGE_SIZE_DEFAULT), ENT_QUOTES) . '" />' . '</td></tr>';
echo '<tr><td>' . 'Timeout (minutes)' . '</td>';
echo '<td>' . '<input type="text" name="add_session_timeout" value="' . htmlspecialchars((string)($_POST["add_session_timeout"] ?? PRIMAL_SESSION_TIMEOUT_DEFAULT), ENT_QUOTES) . '" />' . '</td></tr>';
echo '<tr><td colspan="2" style="white-space:normal; text-align:left"><div style="width:0; min-width:100%"><small>Minutes without activity before'
	. ' the user is logged out; 0 never logs them out (for a screen that shows the study list or Server Overview all day).</small></div></td></tr>';
if($has_migration > 0) {
	echo '<tr><td>' . 'Can access the Migration pages' . '</td>';
	if($_POST['access_migration'] == 1) {
		echo '<td><input type="checkbox" name="access_migration" value="1" checked />' . '</td></tr>';
	} else {
		echo '<td><input type="checkbox" name="access_migration" value="0" />' . '</td></tr>';
	}
	echo '<tr><td>' . 'Can send to Legacy' . '</td>';
	if($_POST['add_send_legacy'] == 1) {
		echo '<td><input type="checkbox" name="add_send_legacy" value="1" checked />' . '</td></tr>';
	} else {
		echo '<td><input type="checkbox" name="add_send_legacy" value="0" />' . '</td></tr>';
	}
	echo '<tr><td>' . 'Can send to Nexus02' . '</td>';
	if($_POST["add_send_smn02"] == 1) {
		echo '<td><input type="checkbox" name="add_send_smn02" value="1" checked />' . '</td></tr>';
	} else {
		echo '<td><input type="checkbox" name="add_send_smn02" value="0" />' . '</td></tr>';
	}
	echo '<tr><td>' . 'Can send Anywhere' . '</td>';
	if($_POST["add_send_anywhere"] == 1) {
		echo '<td><input type="checkbox" name="add_send_anywhere" value="1" checked />' . '</td></tr>';
	} else {
		echo '<td><input type="checkbox" name="add_send_anywhere" value="0" />' . '</td></tr>';
	}
	echo '<tr><td>' . 'Can send to Impax' . '</td>';
	if($_POST["add_send_impax"] == 1) {
		echo '<td><input type="checkbox" name="add_send_impax" value="1" checked />' . '</td></tr>';
	} else {
		echo '<td><input type="checkbox" name="add_send_impax" value="0" />' . '</td></tr>';
	}
}
echo '<tr><td>' . 'Can access the Audit logs' . '</td>';
echo '<td><input type="checkbox" name="access_audit" value="1"' . ((($_POST['access_audit'] ?? 0) == 1) ? ' checked' : '') . ' />' . '</td></tr>';
echo '</table><br>';
echo 'Active should be -1 to force the user to change their password<br>';
echo '0 for an inactive account (user can not log in)<br>';
echo '1 for an active account<br>';
echo 'Their security level must be less than or equal to your security level.  The higher the security level, the more permissions the user has.  A user with a higher security level than you will not be able to be modified or added by you.  240 and up can edit DICOM tags (as an edited copy); 250 and up can use Setup.<br>';
echo '<br><button type="submit" name="submit">Add</button>';
echo '<button type="submit" name="reset">Clear</button>';
echo '<button type="submit" name="cancel">Cancel</button>';
echo '   </form>';
Display_Footer();
echo '</BODY>';
echo '</HTML>';
unset($_SESSION['add_error']);
?>
