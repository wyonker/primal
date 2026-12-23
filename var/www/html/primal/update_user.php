<?php
	//License GPLv3
	//Version 1.01.09
	//2026-12-23
	//Edit a user: login, security level, receiver access (from conf_rec; the old primal.conf is not used)
	//and study-list columns.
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
//Editing users (and setting their passwords, password.php) is for Setup's level, 250 and up.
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

function fQ($strValue) {
	global $conn;
	return "'" . $conn->real_escape_string((string)$strValue) . "'";
}

$query="SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = 'primalarc';";
$result=$conn->query($query);
$has_migration = $result->num_rows;
$_SESSION['callerid']=$_SERVER['PHP_SELF'];

//The receivers a user can be given access to.  A study's receiver is the start of its PRIMAL ID
//(conf_rec_id), which index.php checks against the user's rec_sec list.
$arrReceivers = [];
$result = $conn->query("SELECT conf_rec_id, conf_name, conf_server FROM conf_rec WHERE conf_name NOT LIKE '!%' ORDER BY conf_rec_id;");
while($result && ($row = mysqli_fetch_assoc($result))) {
	$arrReceivers[(string)$row['conf_rec_id']] = $row['conf_name'] . " (" . $row['conf_server'] . ")";
}

//The user being edited, and the column being changed.
$strEditID = (isset($_GET["e"]) && fLoginIDValid(trim((string)$_GET["e"]))) ? trim((string)$_GET["e"]) : "";
if(isset($_GET["e"]) && $strEditID == "") {
	$_SESSION['add_error'] = "Error:  Invalid login ID.<br>";
	unset($_GET["e"]);
}
if(isset($_GET["c"]) && !ctype_digit((string)$_GET["c"])) {
	unset($_GET["c"]);
}
if(isset($_GET["h"]) && $_GET["h"] !== "0" && $_GET["h"] !== "1") {
	unset($_GET["h"]);
}
if(isset($_GET["o"]) && $_GET["o"] !== "u" && $_GET["o"] !== "d") {
	unset($_GET["o"]);
}

if($_SERVER['REQUEST_METHOD'] == 'POST') {
	if(isset($_POST['cancel']))	{
		header("Location: /primal/setup.php");
		exit();
	}
	if(isset($_POST['reset'])) {
		unset($_POST['add_loginid']);
		unset($_POST['add_login_sec_level']);
		unset($_POST["add_user_name"]);
	}
	if (!fLoginIDValid((string)($_POST['add_loginid'] ?? ''))) {
		$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  Login ID must be 1 to 36 letters, numbers, dots, dashes or underscores (for an AD user, their AD name).  Please try again...<br>";
	}
	if ($_POST['add_login_sec_level'] < 1 || $_POST['add_login_sec_level'] > 254 || !is_numeric($_POST['add_login_sec_level'])) {
		if($_POST['add_login_sec_level'] > 254 && $_POST['add_loginid'] != 'primal')
			$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  Secuirty Level must be a number from 1 - 254.  Please try again...<br>";
	} elseif ($_POST['add_login_sec_level'] > $_SESSION['login_sec_level']) {
		$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  Cannot grant a user more permissions than yourself.  Please try again...<br>";
	}
	$aValid = array('-', '_', ' ', '.'); 
	if (!isset($_POST["add_user_name"]) || !ctype_alnum(str_replace($aValid, 'A', $_POST['add_user_name']))) {
		$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  User Name can not be blank and must contain only alpha/number charctersi (including -, _, ., and space.   Please try again...<br>";
	} elseif (strlen($_POST["add_user_name"]) > 127) {
		$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  User name can not be longer than 127 characters.  Please try again...<br>";
	}
	if(fPageSizeInput($_POST['add_page_size'] ?? '') === null) {
		$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . fPageSizeError();
	} else {
		$_POST['add_page_size'] = fPageSizeInput($_POST['add_page_size'] ?? '');
	}
	if(fSessionTimeoutInput($_POST['add_session_timeout'] ?? '') === null) {
		$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  Timeout must be 0 (never) or a number of minutes up to " . PRIMAL_SESSION_TIMEOUT_MAX . ".<br>";
	} else {
		$_POST['add_session_timeout'] = fSessionTimeoutInput($_POST['add_session_timeout'] ?? '');
	}
    if($has_migration > 0) {
        if(isset($_POST['access_migration'])) {
            $_POST['access_migration'] = 1;
        } else {
            $_POST['access_migration'] = 0;
        }
        if(isset($_POST['add_send_legacy'])) {
            $_POST['add_send_legacy'] = 1;
        } else {
            $_POST['add_send_legacy'] = 0;
        }
		if(isset($_POST['add_send_smn02'])) {
			$_POST['add_send_smn02'] = 1;
		} else {
			$_POST['add_send_smn02'] = 0;
		}
		if(isset($_POST['add_send_anywhere'])) {
			$_POST['add_send_anywhere'] = 1;
		} else {
			$_POST['add_send_anywhere'] = 0;
		}
		if(isset($_POST['add_send_impax'])) {
			$_POST['add_send_impax'] = 1;
		} else {
			$_POST['add_send_impax'] = 0;
		}
	}
	$_POST['access_audit'] = isset($_POST['access_audit']) ? 1 : 0;
	$_POST['add_ad_user'] = isset($_POST['add_ad_user']) ? 1 : 0;
	if(!isset($_POST["add_active"]) || !in_array((string)$_POST["add_active"], ["-1", "0", "1"], true)) {
		$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  Active must be -1, 0 or 1.<br>";
	}
	if(!isset($_SESSION['orig_loginid'])) {
		$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  Open the user from the Setup page first.<br>";
	} else {
		//The user being changed may not be above your own level (opening one shows an error, but the form could
		//still be sent).
		$stmt = $conn->prepare("SELECT * FROM user WHERE loginid = ?");
		$stmt->bind_param("s", $_SESSION['orig_loginid']);
		$stmt->execute();
		$rowOrig = $stmt->get_result()->fetch_assoc();
		if(!$rowOrig || (int)$rowOrig['login_sec_level'] > (int)$_SESSION['login_sec_level']) {
			$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  Cannot modify a user with more permissions than yourself.<br>";
		}
		//The install's primal account stays a local one, so there is always a way in without AD.
		if((int)$_POST['add_ad_user'] == 1 && (strcasecmp($_SESSION['orig_loginid'], 'primal') == 0 || strcasecmp((string)($_POST['add_loginid'] ?? ''), 'primal') == 0)) {
			$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  The primal account can't be an AD user.<br>";
		}
		//The primal account must have an email address: PRIMAL's notices go there.
		if(strcasecmp($_SESSION['orig_loginid'], 'primal') == 0) {
			$_POST['add_email'] = trim((string)($_POST['add_email'] ?? ''));
			if(!fEmailValid($_POST['add_email'])) {
				$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  The primal account needs an email address (PRIMAL's notices go there).<br>";
			}
		}
	}
	if(!isset($_SESSION['add_error'])) {
		if(isset($_POST["update"])) {
			if($has_migration > 0) {
				$sec_bit = $_POST['access_migration'] . $_POST['add_send_legacy'] . $_POST['add_send_smn02'] . $_POST['add_send_anywhere'] . $_POST['add_send_impax'] . $_POST['access_audit'];
			} else {
				$sec_bit = "00000" . $_POST['access_audit'];
			}
			$strRecAccess = "";
			foreach (array_keys($arrReceivers) as $value) {
				if (isset($_POST["rec_" . $value])) {
					$strRecAccess .= $value . " ";
				}
			}
			$query = "update user set loginid = " . fQ($_POST['add_loginid']) . ", login_sec_level = " . (int)$_POST['add_login_sec_level'] . ", ";
			$query .= "username = " . fQ($_POST["add_user_name"]) . ", active = " . (int)$_POST["add_active"] . ", page_size = ";
			$query .= (int)$_POST['add_page_size'] . ", sec_bit = " . fQ($sec_bit) . ", session_timeout = " . (int)$_POST['add_session_timeout'];
			$query .= ", rec_sec = " . fQ($strRecAccess) . ", ad_user = " . (int)$_POST['add_ad_user'];
			if(strcasecmp($_SESSION['orig_loginid'], 'primal') == 0) {
				$query .= ", email = " . fQ($_POST['add_email']);
			}
			//Made an AD user: its local password goes (AD checks the password now).
			if((int)$_POST['add_ad_user'] == 1 && (int)($rowOrig['ad_user'] ?? 0) == 0) {
				$query .= ", password = ''";
				write_to_log("User " . $_SESSION['orig_loginid'] . " made an AD user by " . $_SESSION['loginid'] . ".");
			}
			//Unlock: the account takes logins again now (a lockout after failed logins, functions.php).
			if(isset($_POST['unlock'])) {
				$query .= ", failed_logins = 0, locked_until = NULL";
				write_to_log("User " . $_SESSION['orig_loginid'] . " unlocked by " . $_SESSION['loginid'] . ".");
			}
			$query .= " where loginid = " . fQ($_SESSION['orig_loginid']) . ";";
			$result = $conn->query($query);
			if($result) {
				//Your own receiver access counts at once; other users' at their next login.
				if(strcasecmp($_SESSION['orig_loginid'], (string)$_SESSION['loginid']) == 0) {
					$_SESSION['rec_sec'] = $strRecAccess;
				}
				$arrNew = array('loginid' => $_POST['add_loginid'], 'login_sec_level' => (int)$_POST['add_login_sec_level'], 'username' => $_POST['add_user_name'],
					'active' => (int)$_POST['add_active'], 'page_size' => (int)$_POST['add_page_size'], 'sec_bit' => $sec_bit,
					'session_timeout' => (int)$_POST['add_session_timeout'], 'rec_sec' => $strRecAccess, 'ad_user' => (int)$_POST['add_ad_user']);
				if(strcasecmp($_SESSION['orig_loginid'], 'primal') == 0) {
					$arrNew['email'] = $_POST['add_email'];
				}
				fAudit('user_change', '', $_SESSION['orig_loginid'] . ': ' . fAuditDiff($rowOrig, $arrNew) . (isset($_POST['unlock']) ? '; unlocked' : ''));
			}
		}
		unset($_SESSION['orig_loginid']);
		header("Location: /primal/setup.php");
		exit();
	} else {
		echo $_SESSION['add_error'] . '<br>';
	}
} elseif(isset($_GET["e"])) {
	$query = "select * from user where loginid = " . fQ($strEditID) . ";";
	$result = $conn->query($query);
	$num_rows = $result->num_rows;
	if($num_rows > 1) {
		$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  Multiple results found for selected user.  Please contact your administrator...<br>";
	} elseif($num_rows < 1) {
		$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  Username not found.  Please try again.  If this error persists, please contact your administrator.<br>";
	}
	if(!isset($_SESSION['add_error'])) {
		$row = mysqli_fetch_assoc($result);
		$_POST['add_loginid'] = $row['loginid'];
		$_SESSION['orig_loginid'] = $row['loginid'];
		$_POST['add_login_sec_level'] = $row['login_sec_level'];
		$_POST["add_user_name"] = $row['username'];
		$_POST["add_active"] = $row['active'];
		$_POST['add_ad_user'] = $row['ad_user'] ?? 0;
		$_POST['add_email'] = $row['email'] ?? '';
		$_POST['add_session_timeout'] = (int)($row['session_timeout'] ?? PRIMAL_SESSION_TIMEOUT_DEFAULT);
		$_POST['add_page_size'] = fPageSize($row['page_size']);   //What the study list uses (30 if never set).
		$_POST['access_migration'] = substr($row['sec_bit'], 0, 1);
		$_POST['add_send_legacy'] = substr($row['sec_bit'], 1, 1);
		$_POST['add_send_smn02'] = substr($row['sec_bit'], 2, 1);
		$_POST['add_send_anywhere'] = substr($row['sec_bit'], 3, 1);
		$_POST['add_send_impax'] = substr($row['sec_bit'], 4, 1);
		$_POST['access_audit'] = substr($row['sec_bit'], 5, 1);
		$Rec_Names=explode(" ", trim((string)$row['rec_sec']));
		foreach (array_keys($arrReceivers) as $value) {
			$_POST["rec_" . $value] = in_array((string)$value, $Rec_Names, true) ? 1 : 0;
		}
		unset($_POST["add_password1"]);
		unset($_POST["add_password2"]);
	} 
	if($_POST['add_login_sec_level'] > $_SESSION['login_sec_level']) {
		$_SESSION['add_error'] = ($_SESSION['add_error'] ?? '') . "Error:  Cannot modify a user with more permissions than yourself.  Please try again...<br>";
	}
	if (isset($_GET["c"]) && fColumnArgsOk()) {
		if (isset($_GET["h"])) {
			#If c and h are set, then we want to hide (or unhide) a column.
			$query="update user_columns set column" . $_GET["c"] . "_Visible = '" . $_GET["h"] . "' where user_id = " . fQ($strEditID) . ";";
			$result = $conn->query($query);
		} elseif (isset($_GET["o"])) {
			$query = "select count(*) from page_columns;";
			$result = $conn->query($query);
			while ($row = mysqli_fetch_assoc($result)) {
				$num_columns = $row ['count(*)'];
			}
			$query="select Column" . $_GET["c"] . "_Order from user_columns where user_id = " . fQ($strEditID) . ";";
			$result = $conn->query($query);
			if (!$result) {
				echo "query = " . $query . "<br>";
				die('Invalid query: ' . mysql_error());
			}
			while ($row = mysqli_fetch_assoc($result)) {
				$curpos = $row['Column' . $_GET["c"] . "_Order"];
			}
			$is_error = 0;
			if($_GET["o"] == "u" && $curpos > 1) {
				$newpos = $curpos - 1;
			} elseif ($_GET["o"] == "d" && $_GET["o"] < ($num_columns - 1)) {
				$newpos = $curpos + 1;
			} else {
				$is_error = 1;
			}
			if($is_error != 1) {
				$lc5 = 1;
				$intFound=0;
				#Search the database for any column that reports to be in the same position as where we want to move to.
				while($lc5 < $num_columns) {
					$query="select Column" . $lc5 . "_Order from user_columns where user_id = " . fQ($strEditID) . ";";
					$result = $conn->query($query);
					while ($row = mysqli_fetch_assoc($result)) {
						if($row['Column' . $lc5 . "_Order"] == $newpos) {
							#We _shouldn't_ have multiple columns reporting the same position.  But let's increment just to be sure.
							$intFound++;
							#Save the last found ID so we have something to move (most times, this is the only guy in this position)
							$intFoundID=$lc5;
						}
					}
					$lc5++;
				}
				if($intFound == 1 || $intFound == 0) {
					#We only found one guy at this position (expected result).  Swap the found guy and the guy we want to move's positions.
					$query1="update user_columns set column" . $intFoundID . "_Order = '" . $curpos . "' where user_id = " . fQ($strEditID) . ";";
					$result1 = $conn->query($query1);
					$query1="update user_columns set column" . $_GET["c"] . "_Order = '" . $newpos . "' where user_id = " . fQ($strEditID) . ";";
					$result1 = $conn->query($query1);
				} else {
					#Uh oh found more than one guy at that position.
					#Fist let's deal with the case where we don't find anyone at the address we want to use
					if($intFound == 0) {
						$lc5=1;
						while($lc5 < $num_columns) {
							#Query the database and put each result in it's position in an array
							$query="select Column" . $lc5 . "_Order from user_columns where user_id = " . fQ($strEditID) . ";";
							$result = $conn->query($query);
							#Increment the positions so we can see who gets hit more than once
							$positions[$row['Column' . $lc5 . "_Order"]]++;
							$lc5++;
						}
						$lc5=1;
						#Loop through array and see who got hit more than once.
						while($lc5 < $num_columns) {
							#Set intFoundID to the duplicate
							if($positions[$lc5] > 1) {
								$intFoundID=$lc5;
							}
							$lc5++;
						}
					}
					$is_resolved=0;
					$lc5=1;
					$intFound=0;
					while($is_resolved==0) {
						unset($intPOS);
						while($lc5 < $num_columns) {
							$query="select Column" . $lc5 . "_Order from user_columns where user_id = " . fQ($strEditID) . ";";
							$result = $conn->query($query);
							if(! is_numeric($row['Column' . $lc5 . "_Order"]) || $row['Column' . $lc5 . "_Order"] > $num_columns || $row['Column' . $lc5 . "_Order"] < 1) {
								$query1="update user_columns set column" . $intFoundID . "_Order = '" . $lc5 . "' where user_id = " . fQ($strEditID) . ";";
								$result1 = $conn->query($query1);
								$is_resolved=1;
							}
							$lc5++;
						}
						if($is_resolved == 0) {
							echo "ERROR:  Database is in an unusable state!  Please contact your administrator!!!  Exiting...<br>";
							exit(1);
						}
						$lc5 = 1;
						$intFound=0;
						while($lc5 < $num_columns) {
							$query="select Column" . $lc5 . "_Order from user_columns where user_id = " . fQ($strEditID) . ";";
							$result = $conn->query($query);
							while ($row = mysqli_fetch_assoc($result)) {
								if($row['Column' . $lc5 . "_Order"] == $newpos) {
									$intFound++;
									$intFoundID=$lc5;
								}
							}
							$lc5++;
						}
						if($intFound > 1) {
							$is_resolved=0;
						}
					}
				}
			}
		}
	} 
	if(isset($_SESSION['add_error']))
	{
		echo $_SESSION['add_error'] . '<br>';
	}
} elseif(isset($_SESSION['add_error'])) {
	//An invalid login ID in the link.
	echo $_SESSION['add_error'] . '<br>';
}

#Need to pull column information from the database
$lc1=0;
$query="select * from page_columns;";
$result = $conn->query($query);
while($row = mysqli_fetch_assoc($result)) {
	$ucolumns[$lc1]["id"] = $row["id"];
	$ucolumns[$lc1]["name"] = $row["name"];
	$ucolumns[$lc1]["dorder"] = $row["dorder"];
	$ucolumns[$lc1]["order"] = $row["dorder"];
	$ucolumns[$lc1]["visible"] = 0;

	$lc1++;
}

#Now that we have all the page columns, let's retrieve the user's settings for them
$lc2=0;
$query="select * from user_columns where user_id = " . fQ($strEditID) . ";";
$result = $conn->query($query);
$num_rows = $result->num_rows;
#If we didn't get any results, we need to add this user to the user_columns table.
#This will set default values for all columns.
if ($num_rows < 1) {
	$query="insert into user_columns (user_id) values (" . fQ($strEditID) . ");";
	$result2 = $conn->query($query);
}

#Now that the user is added, let's start over and query again so that we can get the default values	
$query="select * from user_columns where user_id = " . fQ($strEditID) . ";";
$result = $conn->query($query);
$num_rows = $result->num_rows;

while($row = mysqli_fetch_assoc($result)) {
	$lc2=0;
	while($lc2 < count($ucolumns)) {
		$ucolumns[$lc2]["visible"] = $row["Column" . $ucolumns[$lc2]["id"] . "_Visible"];
		$ucolumns[$lc2]["order"] = $row["Column" . $ucolumns[$lc2]["id"] . "_Order"];
		$lc2++;
	}
}

echo <<<EOT
<HTML>
<!DOCTYPE !DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN"
            "http://www.w3.org/TR/html4/loose.dtd">
<HEAD>
    <!-- Written by Will Yonker-->
    <TITLE>PRIMAL Web Interface</TITLE>
    <link rel="stylesheet" href="default.css">
</HEAD>
<BODY>
EOT;

echo '<form action="update_user.php" method="post">';
Display_Header2();
//An AD user's password is AD's, so there is none to set here.
if(($_POST['add_ad_user'] ?? 0) != 1) {
	echo '<a href="/primal/password.php">Reset Password</a><br><br>';
}
echo '<table border="1">';
echo '<tr>';
echo '<td>' . 'Login ID' . '</td>';
echo '<td>' . '<input type="text" name="add_loginid" value="' . htmlspecialchars((string)($_POST['add_loginid'] ?? ''), ENT_QUOTES) . '" />' . '</td></tr>';
echo '<td>' . 'Security Level' . '</td>';
echo '<td>' . '<input type="text" name="add_login_sec_level" value="' . htmlspecialchars((string)($_POST['add_login_sec_level'] ?? ''), ENT_QUOTES) . '" />' . '</td></tr>';
echo '<td>' . 'User Name' . '</td>';
echo '<td>' . '<input type="text" name="add_user_name" value="' . htmlspecialchars((string)($_POST["add_user_name"] ?? ''), ENT_QUOTES) . '" />' . '</td></tr>';
echo '<td>' . 'Active' . '</td>';
echo '<td>' . '<input type="text" name="add_active" value="' . htmlspecialchars((string)($_POST["add_active"] ?? ''), ENT_QUOTES) . '" />' . '</td></tr>';
echo '<td>' . 'Page Size' . '</td>';
echo '<td>' . '<input type="text" name="add_page_size" value="' . htmlspecialchars((string)($_POST["add_page_size"] ?? ''), ENT_QUOTES) . '" />' . '</td></tr>';
echo '<tr><td>' . 'Timeout (minutes)' . '</td>';
echo '<td>' . '<input type="text" name="add_session_timeout" value="' . htmlspecialchars((string)($_POST["add_session_timeout"] ?? PRIMAL_SESSION_TIMEOUT_DEFAULT), ENT_QUOTES) . '" />' . '</td></tr>';
echo '<tr><td colspan="2" style="white-space:normal; text-align:left"><div style="width:0; min-width:100%"><small>Minutes without activity before'
	. ' the user is logged out; 0 never logs them out (for a screen that shows the study list or Server Overview all day).</small></div></td></tr>';
//Only the primal account has an email address (required: PRIMAL's notices go there).
if(strcasecmp((string)($_SESSION['orig_loginid'] ?? ''), 'primal') == 0) {
	echo '<tr><td>' . 'Email' . '</td>';
	echo '<td><input type="text" name="add_email" size="30" maxlength="254" value="' . htmlspecialchars((string)($_POST['add_email'] ?? ''), ENT_QUOTES) . '" /></td></tr>';
	echo '<tr><td colspan="2" style="white-space:normal; text-align:left"><div style="width:0; min-width:100%"><small>Required for primal: PRIMAL\'s notices'
		. ' (access requests, disk, failed sends, the key server) go here.  A mailbox the administrators all read is best.</small></div></td></tr>';
}
echo '<tr><td>' . 'AD User' . '</td>';
echo '<td><input type="checkbox" name="add_ad_user" value="1"' . ((($_POST['add_ad_user'] ?? 0) == 1) ? ' checked' : '') . ' />' . '</td></tr>';
//Locked after too many failed logins: until when, and a box to unlock it.
$stmt = $conn->prepare("SELECT locked_until, failed_logins FROM user WHERE loginid = ? AND locked_until > NOW()");
$strLockID = (string)($_SESSION['orig_loginid'] ?? '');
$stmt->bind_param("s", $strLockID);
$stmt->execute();
$rowLock = $stmt->get_result()->fetch_assoc();
if($rowLock) {
	echo '<tr><td>Locked until ' . htmlspecialchars((string)$rowLock['locked_until']) . '</td>';
	echo '<td><label><input type="checkbox" name="unlock" value="1" /> Unlock</label></td></tr>';
}
if($has_migration > 0)
{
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
echo '<br><br>';
echo '<table border="1">';
echo '<tr><td colspan="2"><p style="font-size:20px">Receiver Access</p></td></tr>';
echo '<tr><td colspan="2" style="white-space:normal; text-align:left"><div style="width:0; min-width:100%"><small>The user sees studies and HL7'
	. ' messages of the ticked receivers only; with none ticked, none.  This goes for primal too, and a new receiver has to be ticked for'
	. ' each user who needs it.  Users get a change at their next login.</small></div></td></tr>';
echo '<tr><th>Receiver</th><th>Visible</th></tr>';
if (empty($arrReceivers)) {
	echo '<tr><td colspan="2">No receivers are set up yet.</td></tr>';
}
foreach ($arrReceivers as $value => $strRecLabel) {
	echo '<tr><td>' . htmlspecialchars($value . ' - ' . $strRecLabel, ENT_QUOTES) . '</td>';
	if(isset($_POST["rec_" . $value]) && $_POST["rec_" . $value] == 1) {
		echo '<td><input type="checkbox" name="rec_' . $value . '" value="1" checked />' . '</td></tr>';
	} else {
		echo '<td><input type="checkbox" name="rec_' . $value . '" value="1" />' . '</td></tr>';
	}
}

echo '</table><br>';
echo '<br><br>';
echo '<table border="1">';
echo '<tr><td colspan="4"><p style="font-size:20px">Column Settings</p></td></tr>';
echo '<tr><th>Column Name</th><th>Visible</th><th colspan="2">Movement</th></tr>';
$lc3=0;
while ($lc3 <= count($ucolumns)) {
	$lc4=0;
	while ($lc4 < count($ucolumns)) {
		if ( $ucolumns[$lc4]["order"] == $lc3 ) {
			echo '<tr>';
			if ( $ucolumns[$lc4]["visible"] == 1) {
				echo '<td>Hidden: ' . htmlspecialchars((string)$ucolumns[$lc4]["name"]) . '</td>';
				echo '<td><a href="/primal/update_user.php?e=' . urlencode($strEditID) . '&c=' . $ucolumns[$lc4]["dorder"] . '&h=0' . '&amp;' . fCsrfUrl() . '">Unhide</a></td>';
			} else {
				echo '<td>' . htmlspecialchars((string)$ucolumns[$lc4]["name"]) . '</td>';
				echo '<td><a href="/primal/update_user.php?e=' . urlencode($strEditID) . '&c=' . $ucolumns[$lc4]["dorder"] . '&h=1' . '&amp;' . fCsrfUrl() . '">Hide</a></td>';
			}
			if ($lc3 > 1) {
				echo '<td><a href="/primal/update_user.php?e=' . urlencode($strEditID) . '&c=' . $ucolumns[$lc4]["dorder"] . '&o=u&amp;' . fCsrfUrl() . '">Up</a></td>';
			} else {
				echo '<td></td>';
			}
			if ($lc3 < count($ucolumns)) {
				echo '<td><a href="/primal/update_user.php?e=' . urlencode($strEditID) . '&c=' . $ucolumns[$lc4]["dorder"] . '&o=d&amp;' . fCsrfUrl() . '">Down</a></td>';
			} else {
				echo '<td></td>';
			}
			echo '</tr>';
		}
		$lc4++;
	}
	$lc3++;
}

echo '</table><br>';
echo 'Active should be -1 to force the user to change their password<br>';
echo '0 for an inactive account (user can not log in)<br>';
echo '1 for an active account<br>';
echo '<br><button type="submit" name="update">Update</button>';
echo '<button type="submit" name="reset">Clear</button>';
echo '<button type="submit" name="cancel">Cancel</button>';
echo '   </form>';
Display_Footer();
echo '</BODY>';
echo '</HTML>';
unset($_SESSION['add_error']);
?>
