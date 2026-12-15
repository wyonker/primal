<?php
	// License GPLv3
	//Version 1.00.32
	//2026-12-15

//The database layout (DBVER) these pages are written for.  Raise it together with DBVER in install.sql
//whenever a db/NNN.sql step is added (see CHANGELOG.md); Check_DB_Version compares the database with it.
define('PRIMAL_DBVER', 12);

//The pages talk to MariaDB in UTF-8, as the tables are (utf8mb4, database step 5) and as the pages are
//served.  Set here, not in config.php, which each server keeps as it is on upgrade.
if(isset($conn) && $conn instanceof mysqli) {
	$conn->set_charset('utf8mb4');
}

//Where PRIMAL is installed (prim_server, the DCMTK programs, script rules) and where it keeps study data
//by default.  The install folder is fixed (prim_server is built for it).  The data folder can be set with
//PRIMALDATA=<folder> in /etc/primal/primal.db; it is only the default offered for new receivers and
//destinations, since each one's folders are stored with it.
function fPrimalConfValue($strName, $strDefault) {
	$strFile = @file_get_contents('/etc/primal/primal.db');
	if($strFile !== false && preg_match('/^[ \t]*' . preg_quote($strName, '/') . '[ \t]*=[ \t]*(\/[^\s]*)[ \t\r]*$/m', $strFile, $arrMatch)) {
		return rtrim($arrMatch[1], '/');
	}
	return $strDefault;
}
//This server's name as prim_server uses it: SERVERNAME= in /etc/primal/primal.db, or else the hostname.
//prim_server only works on rows (sends, resends) that carry its own name.
function fPrimalServerName() {
	$strFile = @file_get_contents('/etc/primal/primal.db');
	if($strFile !== false && preg_match('/^[ \t]*SERVERNAME[ \t]*=[ \t]*([A-Za-z0-9._-]{1,64})[ \t\r]*$/m', $strFile, $arrMatch)) {
		return $arrMatch[1];
	}
	return gethostname();
}

//Rows on each page of the study list: the user's Page Size (user.page_size, default 30, set on the Options page
//and the user pages).  30 when it isn't set or isn't valid.
define('PRIMAL_PAGE_SIZE_DEFAULT', 30);
define('PRIMAL_PAGE_SIZE_MIN', 10);
define('PRIMAL_PAGE_SIZE_MAX', 100);
//The page size to use for a stored value: itself when it is valid, otherwise the default.
function fPageSize($value) {
	$strValue = trim((string)$value);
	if(ctype_digit($strValue) && (int)$strValue >= PRIMAL_PAGE_SIZE_MIN && (int)$strValue <= PRIMAL_PAGE_SIZE_MAX) {
		return (int)$strValue;
	}
	return PRIMAL_PAGE_SIZE_DEFAULT;
}
//A Page Size typed into a form: blank is the default; returns null when it isn't a whole number in range.
function fPageSizeInput($value) {
	$strValue = trim((string)$value);
	if($strValue === '') {
		return PRIMAL_PAGE_SIZE_DEFAULT;
	}
	if(ctype_digit($strValue) && (int)$strValue >= PRIMAL_PAGE_SIZE_MIN && (int)$strValue <= PRIMAL_PAGE_SIZE_MAX) {
		return (int)$strValue;
	}
	return null;
}
function fPageSizeError() {
	return "Error:  Page Size must be a number from " . PRIMAL_PAGE_SIZE_MIN . " to " . PRIMAL_PAGE_SIZE_MAX . " (blank for " . PRIMAL_PAGE_SIZE_DEFAULT . ").<br>";
}

//How often the study list reloads itself, in seconds: the user's Refresh Delay (user.refresh_delay, set on the
//Options page), 0 for never.  10 when it isn't set or isn't valid, and for a login with no row in the user table.
define('PRIMAL_REFRESH_DEFAULT', 10);
define('PRIMAL_REFRESH_MIN', 10);
define('PRIMAL_REFRESH_MAX', 600);
function fValidRefreshDelay($intDelay) {
	return $intDelay == 0 || ($intDelay >= PRIMAL_REFRESH_MIN && $intDelay <= PRIMAL_REFRESH_MAX);
}
function fRefreshDelay($conn, $strLoginID) {
	if($strLoginID === '' || !$conn) {
		return PRIMAL_REFRESH_DEFAULT;
	}
	$stmt = mysqli_prepare($conn, "SELECT refresh_delay FROM user WHERE loginid = ? LIMIT 1");
	if(!$stmt) {
		return PRIMAL_REFRESH_DEFAULT;
	}
	mysqli_stmt_bind_param($stmt, "s", $strLoginID);
	mysqli_stmt_execute($stmt);
	mysqli_stmt_bind_result($stmt, $varDelay);
	$bRow = mysqli_stmt_fetch($stmt);
	mysqli_stmt_close($stmt);
	if(!$bRow || $varDelay === null || !fValidRefreshDelay((int)$varDelay)) {
		return PRIMAL_REFRESH_DEFAULT;
	}
	return (int)$varDelay;
}
if(!defined('PRIMAL_ROOT')) {
	define('PRIMAL_ROOT', '/opt/primal');
	define('PRIMAL_BIN', PRIMAL_ROOT . '/bin');
	define('PRIMAL_DCMTK_ETC', PRIMAL_ROOT . '/etc/dcmtk');
	define('PRIMAL_SCRIPTS', PRIMAL_ROOT . '/scripts');
	define('PRIMAL_DATA', fPrimalConfValue('PRIMALDATA', '/var/opt/primal'));
}

function Display_Header() {
	header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
	header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
	header( "Cache-Control: no-cache, must-revalidate" );
	header( "Pragma: no-cache" );
}

//----- The disk space guard (prim_server, see disk_status): a red box when a disk PRIMAL uses on any server is at
//the stop level (config disk_stop_pct), saying which, what waits, and where to override; orange while overridden.
function fDiskSetting($strName, $intDefault) {
	global $conn;
	try {
		$result = $conn->query("SELECT conf_value FROM config WHERE conf_name = '" . $conn->real_escape_string($strName) . "' LIMIT 1;");
	} catch(Throwable $e) {
		return $intDefault;
	}
	if($result instanceof mysqli_result && ($row = $result->fetch_assoc()) && preg_match('/^\d{1,3}$/', trim((string)$row['conf_value']))) {
		return (int)trim($row['conf_value']);
	}
	return $intDefault;
}
//disk_status rows (servername, mount, pct, free_mb, is_full, uses, paused, tchecked, age = seconds since
//checked); only those prim_server looked at in the last 10 minutes.  Empty before database step 11.
function fDiskStatusRows($bFullOnly = false) {
	global $conn;
	try {
		$result = $conn->query("SELECT servername, mount, pct, free_mb, is_full, uses, paused, tchecked, TIMESTAMPDIFF(SECOND, tchecked, NOW()) AS age"
			. " FROM disk_status WHERE tchecked > NOW() - INTERVAL 10 MINUTE" . ($bFullOnly ? " AND is_full = 1" : "") . " ORDER BY servername, mount;");
	} catch(Throwable $e) {
		return array();
	}
	return ($result instanceof mysqli_result) ? $result->fetch_all(MYSQLI_ASSOC) : array();
}
function fDiskBanner() {
	$arrFull = fDiskStatusRows(true);
	if(empty($arrFull)) {
		return '';
	}
	$intStop = fDiskSetting('disk_stop_pct', 95);
	$intResume = fDiskSetting('disk_resume_pct', 90);
	$bOverride = (fDiskSetting('disk_override', 0) == 1);
	$arrLines = array();
	foreach($arrFull as $row) {
		$arrLines[] = '<b>' . htmlspecialchars($row['servername'] . ': ' . $row['mount'], ENT_QUOTES) . '</b> is ' . (int)$row['pct'] . '% full ('
			. number_format((float)$row['free_mb']) . ' MB free)' . ($row['paused'] != '' && !$bOverride ? '.  Waiting: ' . htmlspecialchars($row['paused'], ENT_QUOTES) : '');
	}
	$strLink = ((int)($_SESSION['login_sec_level'] ?? 0) >= 254) ? '  See <a href="/primal/overview.php">Server Overview</a>.' : '  Tell your PRIMAL administrator.';
	if($bOverride) {
		return '<div style="border:2px solid #e67b02; background:#fff4e5; padding:6px; margin:6px 0"><b>Running with a full disk (overridden):</b> '
			. implode('; ', $arrLines) . '.  PRIMAL carries on until no disk is at the stop level of ' . $intStop . '%.' . $strLink . '</div>';
	}
	return '<div style="border:2px solid #c00; background:#fde8e8; padding:6px; margin:6px 0"><b>PRIMAL is stopped: a disk is at or above the stop level of '
		. $intStop . '%.</b> ' . implode('; ', $arrLines) . '.  Nothing is received, processed or sent until it is below ' . $intResume
		. '% (or it is overridden).' . $strLink . '</div>';
}

function Display_Header2() {
	global $conn;
	echo '<H1>PRIMAL Web Interface</H1>';
	echo '<H2>' . gethostname() . '</H2>';
	echo '<div id="logout">' . $_SESSION['login_username'] . '<br><a href="/primal/logout.php">Logout</a>';
	$query="SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = 'primalarc';";
	$result=$conn->query($query);
	$num_rows = $result->num_rows;
	//HL7 Messages (hl7.php), once there is an HL7 receiver (receiver type 3).
	$resultHl7 = $conn->query("SELECT 1 FROM conf_rec WHERE rec_type = '3' LIMIT 1;");
	if($resultHl7 instanceof mysqli_result && $resultHl7->num_rows > 0 && $_SERVER['PHP_SELF'] != "/primal/hl7.php") {
		echo '<br><a href="/primal/hl7.php">HL7 Messages</a>';
	}
	//Server Overview (overview.php), for security level 254.
	if((int)($_SESSION['login_sec_level'] ?? 0) >= 254 && $_SERVER['PHP_SELF'] != "/primal/overview.php") {
		echo '<br><a href="/primal/overview.php">Server Overview</a>';
	}
	if($_SERVER['PHP_SELF'] != "/primal/index.php")	{
		echo '<br><a href="/primal/options.php">Options</a>';
		if($num_rows > 0 && substr($_SESSION['login_sec_bit'], 0, 1) == 1)
		{
			echo '<br><a href="/primal/migration/index.php">Migration</a>';
		}
		echo '<br><a href="/primal/index.php">Main Page</a>';
		//Setup, below Main Page, for those allowed to change it (level 250, as on the study list).
		if((int)($_SESSION['login_sec_level'] ?? 0) >= 250 && $_SERVER['PHP_SELF'] != "/primal/setup.php") {
			echo '<br><a href="/primal/setup.php">Setup</a>';
		}
		echo '</div>';
	} else {
		if($num_rows > 0 && substr($_SESSION['login_sec_bit'], 0, 1) == 1)
		{
			echo '<br><a href="/primal/migration/index.php">Migration</a>';
		}
		echo '<br><a href="/primal/options.php">Options</a></div>';
	}
	echo fDiskBanner();
}

function Display_Servers() {
	//Pop-up that lists servers.
	echo '<button class="open-button" onclick="openForm()">Select Gateway</button>';
	echo '<div class="form-popup" id="myForm">';
	echo '<form action="index.php" class="form-container">';
    echo '<h1>Select Servers to View</h1>';
	echo '<select name="Servers" multiple required>';
	foreach($_SESSION['SERVERS'] AS $strServerName=>$intServerList) {
	  echo '<option value="' . $strServerName . '">' . $strServerName  . '</option>';
	}
	echo '</select>';
    echo '<button type="submit" class="btn">OK</button>';
    echo '<button type="button" class="btn cancel" onclick="closeForm()">Close</button>';
  	echo '</form>';
	echo '</div>';
}

function Display_Footer() {
	echo "<br>";
	global $conn;
	$query="select * from monitor";
	$result = $conn->query($query);
	while($row = mysqli_fetch_assoc($result)) {
		if($row['status'] == "1") {
			echo '<span class="recup">' . $row['SCP'] . '</span>';
		} else {
			echo '<span class="recdw">' . $row['SCP'] . '</span>';
		}
	}
	echo "<br>";
	//primal.version: the version on the first line, and optionally a date on the second.
	$arrVersion = @file('/etc/primal/primal.version', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
	$strVersion = ($arrVersion !== false && isset($arrVersion[0])) ? trim($arrVersion[0]) : 'unknown';
	echo "Version: " . htmlspecialchars($strVersion) . "<br>";
	if($arrVersion !== false && isset($arrVersion[1]) && trim($arrVersion[1]) !== '') {
		echo "Date: " . htmlspecialchars(trim($arrVersion[1])) . "<br>";
	}
}

function Error_Message($ERR_NUM) {
   //echo "Error Number: $ERR_NUM<BR>";
	echo "<SCRIPT LANGUAGE=\"javascript1.2\">";
	echo 'function poponload()';
	echo '{';
	echo "testwindow= window.open ('error.php?errnum=$ERR_NUM', 'newwindow', 'location=1,status=1,scrollbars=1,width=400,height=100');";
	//echo "testwindow= window.open ('error.php?errnum=$ERR_NUM', 'newwindow', config='height=100, width=400, toolbar=no, menubar=no, scrollbars=no, resizable=no,  location=no, directories=no, status=no')";
	echo 'testwindow.moveTo(0,0);';
	echo '}';
   echo "</SCRIPT>";
}

function run_query($query) {
    $result = $conn->query($query);
    if (!$result) {
        echo 'Could not run query: ' . $query . "<br />" . mysql_error();
        exit;
    }
    return $result;
}

//Logins and user changes go to PHP's error log (php-fpm: /var/log/php-fpm/www-error.log), which the web
//server can always write.  The old logs/ folder under the web root was never created by the install.
function write_to_log($message1) {
    $strUser = isset($_SESSION['login_username']) ? $_SESSION['login_username'] : '-';
    error_log("PRIMAL web: user " . str_replace(array("\r", "\n"), ' ', $strUser) . ": " . str_replace(array("\r", "\n"), ' ', $message1));
}

function Sort_Data($studies, $sort_column, $sort_order) {
if ($sort_column == 0 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['tstartrec'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 0 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['tstartrec'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 1 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pname'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 1 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pname'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 2 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pid'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 2 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pid'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 3 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['paccn'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 3 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['paccn'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 4 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pdob'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 4 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pdob'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 5 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pmod'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 5 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pmod'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 6 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['sdatetime'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 6 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['sdatetime'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 7 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['tendrec'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 7 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['tendrec'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 8 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['rec_images'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 8 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['rec_images'];
		}
		array_multisort($price, SORT_DESC, $studies);
	}
	return $studies;
}

function Check_Input($sort_column, $sort_order, $tempvar, $tempvar2) {
	$query="select a.puid, a.pname, a.pid, a.pdob, a.pmod, a.sdatetime, r.tstartrec, r.tendrec, r.rec_images, r.rerror, r.senderAET, p.tstartproc, p.tendproc, p.perror, s.tdest, s.tstartsend, s.tendsend, s.timages, s.serror, t.AccessionNum, t.StudyDate, t.StudyModType from patient as a left join receive as r on a.puid = r.puid left join process as p on a.puid = p.puid left join send as s on a.puid = s.puid left join study as t on a.puid = t.puid";
	if(isset($_POST['reset'])) {
		$query = $query . " limit 100;";
		unset($_POST['input_startdt']);
		unset($_POST['input_enddt']);
		unset($_POST['input_pname']);
		unset($_SESSION['cached_query']);
		unset($_SESSION['input_startdt']);
		unset($_SESSION['input_enddt']);
		unset($_SESSION['input_pname']);
		unset($_SESSION['input_pid']);
		unset($_SESSION['input_accn']);
		return $query;
	}
	if ($_POST['input_startdt'] != "*" && $_POST['input_startdt'] != NULL) {
		//have to validate the date format
		//Must be YYYY-MM-DD HH:MM:SS
		$query = $query . " where r.tstartrec between '" . $_POST['input_startdt'] . "' and '" . $_POST['input_enddt'] . "' ";
		$_SESSION['input_startdt']=$_POST['input_startdt'];
		$_SESSION['input_enddt']=$_POST['input_enddt'];
		$bAdded = TRUE;
	}
	if ($_POST['input_pname'] != "*" && $_POST['input_pname'] != NULL) {
		if($bAdded === TRUE)
		{
			$query = $query . " and";
		}
		$query = $query . " where a.pname like '%" . $_POST['input_pname'] . "%'";
		$_SESSION['input_pname']=$_POST['input_pname'];
		$bAdded = TRUE;
	}
	if ($_POST['input_pid'] != "*" && $_POST['input_pid'] != NULL) {
		if($bAdded === TRUE) {
			$query = $query . " and";
		}
		$query = $query . " where a.pid like '%" . $_POST['input_pid'] . "%'";
		$_SESSION['input_pid']=$_POST['input_pid'];
		$bAdded = TRUE;
	}
	if ($_POST['input_accn'] != "*" && $_POST['input_accn'] != NULL) {
		if($bAdded === TRUE) {
			$query = $query . " and";
		}
		$query = $query . " where t.AccessionNum like '%" . $_POST['input_accn'] . "%'";
		$_SESSION['input_accn']=$_POST['input_accn'];
		$bAdded = TRUE;
	}
	//echo "Query in funciton = " . $query . "<br/>";
	$query = $query . " order by " . $sort_column . " " . $sort_order;
	$_SESSION['cached_query']=$query;
	return $query;
}

function in_array_r($needle, $haystack, $strict = false) {
    foreach ($haystack as $item) {
        if (($strict ? $item === $needle : $item == $needle) || (is_array($item) && in_array_r($needle, $item, $strict))) {
            return true;
        }
    }

    return false;
}

function Sanatize_Input($strInput, $intType, $intLength) {
	global $strReturn;

	$intError=0;
	if(!is_numeric($intType))
		$intError=1;
	if(!is_numeric($intLength))
		$intError=2;
	if(($intLength < 3) || ($intLength > 255))
		$intError=2;
	if(strlen($strInput) > $intLength) {
		$intError=3;
		$strInput=substr($strInput, 0, ($intLength -1));
	}
	$strTemp=preg_replace("/[^a-zA-Z0-9 \-_]/", "", $strInput);
	if(strcmp($strInput, $strTemp) !== 0)
		$intError=4;

	$strInput=$strTemp;
	$strInput=strtoupper($srInput);
	$strInput=trim($strInput);

	$strReturn=$strInput;
	return $intError;
}

//Sends the browser to error.php when the database's layout (DBVER in the config table) is not the one these
//pages are written for (PRIMAL_DBVER, at the top of this file): the fix is "primal_db upgrade" on the server.
function Check_DB_Version() {
	global $conn;
	$result = $conn->query("SELECT conf_value FROM config WHERE conf_name = 'DBVER' ORDER BY id DESC LIMIT 1;");
	if($result === false || $result->num_rows == 0) {
		header('Location: error.php?e=4&c=' . PRIMAL_DBVER);
		exit;
	}
	$row = $result->fetch_assoc();
	if((string)$row['conf_value'] !== (string)PRIMAL_DBVER) {
		header('Location: error.php?e=2&' . http_build_query(array('d' => $row['conf_value'], 'c' => PRIMAL_DBVER)));
		exit;
	}
}

//prim_server runs as the systemd service prim_server.service.  The pages reach it through
//PRIMAL_BIN/prim_service_web (primal-web), the one program the web server may run outside SELinux's
//limits (primal_selinux labels it): status reads systemd; start, stop and restart go through sudo, which
//allows apache exactly those commands (/etc/sudoers.d/primal).  --no-block returns at once, so the page
//doesn't wait while prim_server finishes its current work; the page then refreshes until it has settled.
function fPrimServerStatus() {
	$arrStatus = array('ActiveState' => 'unknown', 'SubState' => '', 'MainPID' => '0',
		'ActiveEnterTimestamp' => '', 'InactiveEnterTimestamp' => '', 'Result' => '', 'LoadState' => '');
	$arrOut = array();
	$intRet = 0;
	exec(PRIMAL_BIN . '/prim_service_web status 2>&1', $arrOut, $intRet);
	foreach($arrOut as $strLine) {
		$intPos = strpos($strLine, '=');
		if($intPos !== false && array_key_exists(substr($strLine, 0, $intPos), $arrStatus)) {
			$arrStatus[substr($strLine, 0, $intPos)] = substr($strLine, $intPos + 1);
		}
	}
	return $arrStatus;
}

//$strAction is start, stop or restart.  Returns '' on success, otherwise the error to show.
function fPrimServerControl($strAction) {
	if(!in_array($strAction, array('start', 'stop', 'restart'), true)) {
		return 'Unknown action.';
	}
	$arrOut = array();
	$intRet = 0;
	exec(PRIMAL_BIN . '/prim_service_web ' . $strAction . ' 2>&1', $arrOut, $intRet);
	if($intRet != 0) {
		$strError = trim(implode("\n", $arrOut));
		if(strpos($strError, 'password') !== false || strpos($strError, 'not allowed') !== false) {
			$strError .= "\nThe web server isn't allowed to control prim_server.  Re-run install.bash, or check /etc/sudoers.d/primal.";
		} elseif(strpos($strError, 'PAM') !== false || strpos($strError, 'Permission denied') !== false) {
			$strError .= "\nSELinux may be blocking it: as root, run /opt/primal/bin/primal_selinux.";
		}
		return $strError;
	}
	//Goes to the system journal (journalctl -t primal-web).
	openlog('primal-web', LOG_PID, LOG_USER);
	syslog(LOG_NOTICE, 'prim_server ' . $strAction . ' requested by web user ' . $_SESSION['login_username'] . ' from ' . $_SERVER['REMOTE_ADDR'] . '.');
	closelog();
	return '';
}

//How prim_server reads a tag rule's condition and action rule by its operator (fRuleCondMatch, fRuleNewValue),
//as paragraphs for the rule notes pop-up on setup.php and setup_test.php.
//----- Archived studies.  A study sent to an Archive destination (send type 4) has a copy there, encrypted
//unless that destination's "Encrypt on store?" is No.  Once retention removes its files from this server,
//prim_server can bring that copy back (decrypting it if it is encrypted) into the receiver's sent folder
//(archive_restore): a resend does it by itself; viewing or editing asks first.

//Whether the study has an archive copy (a finished send to an Archive destination).
function fStudyArchived($strPUID) {
	global $conn;
	try {
		$result = $conn->query("SELECT 1 FROM send s JOIN conf_send c ON c.conf_send_id = s.tdestnum WHERE s.puid = '"
			. $conn->real_escape_string($strPUID) . "' AND s.complete = 1 AND c.send_type = '4' LIMIT 1;");
	} catch(Throwable $e) {
		return false;
	}
	return ($result instanceof mysqli_result && $result->num_rows > 0);
}
//Whether its archive copy is encrypted: true unless every Archive destination it was sent to has
//"Encrypt on store?" No (send_encrypt 2).
function fStudyArchiveEncrypted($strPUID) {
	global $conn;
	try {
		$result = $conn->query("SELECT 1 FROM send s JOIN conf_send c ON c.conf_send_id = s.tdestnum WHERE s.puid = '"
			. $conn->real_escape_string($strPUID) . "' AND s.complete = 1 AND c.send_type = '4' AND c.send_encrypt <> 2 LIMIT 1;");
	} catch(Throwable $e) {
		return true;
	}
	return !($result instanceof mysqli_result) || $result->num_rows > 0;
}
//The study's latest restore request (id, status, message, trequest, tdone), or null.  status 0 waiting,
//1 decrypting, 2 done, 3 failed.
function fStudyRestore($strPUID) {
	global $conn;
	try {
		$result = $conn->query("SELECT id, status, message, trequest, tdone FROM archive_restore WHERE puid = '"
			. $conn->real_escape_string($strPUID) . "' ORDER BY id DESC LIMIT 1;");
	} catch(Throwable $e) {
		return null;
	}
	return ($result instanceof mysqli_result) ? $result->fetch_assoc() : null;
}
//Queue a restore of the study for the server that holds it ($strReason view or edit).  Returns '' or why not.
function fQueueRestore($strPUID, $strServer, $strReason) {
	global $conn;
	$arrLast = fStudyRestore($strPUID);
	if($arrLast !== null && (int)$arrLast['status'] < 2) {
		return '';   //Already waiting.
	}
	try {
		$bOK = $conn->query("INSERT INTO archive_restore SET puid = '" . $conn->real_escape_string($strPUID) . "', servername = '"
			. $conn->real_escape_string($strServer != '' ? $strServer : fPrimalServerName()) . "', reason = '"
			. $conn->real_escape_string(substr($strReason, 0, 8)) . "', trequest = NOW(), requested_by = '"
			. $conn->real_escape_string(substr((string)($_SESSION['loginid'] ?? ''), 0, 36)) . "', status = 0;");
	} catch(Throwable $e) {
		return $e->getMessage();
	}
	return $bOK ? '' : $conn->error;
}
//The question and button for an archived study whose files aren't here: "decrypt it?", or how the
//decrypting is going.  $strAction is the page to post to; the form posts restore=1.
function fRestorePrompt($strPUID, $strAction, $strWhat) {
	$arrLast = fStudyRestore($strPUID);
	$bEnc = fStudyArchiveEncrypted($strPUID);
	$strVerb = $bEnc ? 'Decrypt' : 'Restore';
	$strOut = '';
	if($arrLast !== null && (int)$arrLast['status'] < 2) {
		return '<p><b>' . ($bEnc ? 'Decrypting' : 'Restoring') . ' the archived copy of this study' . ((int)$arrLast['status'] == 0 ? ' (waiting for prim_server)' : '')
			. '...</b>  This page updates when it is done.</p>';
	}
	if($arrLast !== null && (int)$arrLast['status'] == 3) {
		$strOut .= '<p style="color:#c00">The last try to ' . strtolower($strVerb) . ' it failed: ' . htmlspecialchars((string)$arrLast['message'], ENT_QUOTES) . '</p>';
	}
	$strOut .= '<form method="post" action="' . htmlspecialchars($strAction, ENT_QUOTES) . '">'
		. '<p>This study\'s files are no longer on the server, but ' . ($bEnc ? 'an encrypted copy' : 'a copy') . ' is in the archive.  '
		. $strVerb . ' it to ' . htmlspecialchars($strWhat, ENT_QUOTES) . '? '
		. '<button type="submit" name="restore" value="1" onclick="return confirm(\'' . $strVerb . ' the archived copy of this study back onto the server?  '
		. 'It stays there until the receiver\\\'s retention removes it again.\');">' . $strVerb . '</button></p></form>';
	return $strOut;
}

function Rule_Notes_HTML() {
	return '<p><b>Rule Condition</b>, by Operator Type:</p><ul>'
		. '<li><b>regex</b>: a Perl-compatible regex (PCRE2), matched against the tag value. Case-sensitive; start with (?i) to ignore case. Example: ^DOE matches DOE^JOHN.</li>'
		. '<li><b>equals, !equals, contains, !Contains, Begins, !Begins</b>: the condition as plain text, case-sensitive (no regex).</li>'
		. '<li><b>&gt; and &lt;</b>: compared as numbers when the value and the condition are both numbers, otherwise as text.</li>'
		. '<li><b>All</b>: every value matches.</li>'
		. '<li><b>script</b> can\'t be used in a tag rule: the rule is skipped.</li></ul>'
		. '<p><b>Action Rule</b> (Modify), when the condition matches:</p><ul>'
		. '<li><b>regex</b>: the tag is set to its value with every match replaced by the Action Rule: $1 or ${1} inserts a captured group, $0 the whole match, $$ a literal $. Example: ^(DOE)\^(.*) with $2 $1 turns DOE^JOHN into JOHN DOE.</li>'
		. '<li><b>Any other operator</b>: the tag is set to the Action Rule exactly as written.</li></ul>'
		. '<p><b>Pass, Drop and Stop</b> work on each file on its own, when the condition matches:</p><ul>'
		. '<li><b>Pass</b>: the file is sent.</li>'
		. '<li><b>Drop</b>: the file is not sent: once all the rules have run it gets a .dropped extension and stays in the study folder.</li>'
		. '<li>The <b>first</b> Pass or Drop that matches a file decides; a later Pass or Drop is ignored (a destination\'s own rules can\'t undo one for all destinations).  The other rules after it, such as Modify, still run.</li>'
		. '<li><b>Stop</b>: no more rules run on the file (including the destination rules).  Whatever Pass or Drop decided so far stands.</li></ul>'
		. '<p><b>SR-&gt;SC</b>: when the file is a structured report (e.g. a dose report), its content is made into Secondary Capture images added to the study as a new series, so a PACS viewer shows it with the images.  The SR itself is still sent.  The Action Value, if given, is the new series\' description; left empty, the report\'s own title is used.  Usual rule: tag (0008,0060), equals, SR.</p>';
}
?>
