<?php
	// License GPLv3
	//Version 1.00.14
	//2026-12-04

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

function Display_Header2() {
	global $conn;
	echo '<H1>PRIMAL Web Interface</H1>';
	echo '<H2>' . gethostname() . '</H2>';
	echo '<div id="logout">' . $_SESSION['login_username'] . '<br><a href="/primal/logout.php">Logout</a>';
	$query="SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = 'primalarc';";
	$result=$conn->query($query);
	$num_rows = $result->num_rows;
	if($_SERVER['PHP_SELF'] != "/primal/index.php")	{
		echo '<br><a href="/primal/options.php">Options</a>';
		if($num_rows > 0 && substr($_SESSION['login_sec_bit'], 0, 1) == 1)
		{
			echo '<br><a href="/primal/migration/index.php">Migration</a>';
		}
		echo '<br><a href="/primal/index.php">Main Page</a></div>';
	} else {
		if($num_rows > 0 && substr($_SESSION['login_sec_bit'], 0, 1) == 1)
		{
			echo '<br><a href="/primal/migration/index.php">Migration</a>';
		}
		echo '<br><a href="/primal/options.php">Options</a></div>';
	}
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
	if (! isset($SESSION['versionnum'])) {
		$fpVersionFile = fopen('/etc/primal/primal.version', 'r');
		$strLine = fgets($fpVersionFile, 4096);
		$pos = strpos($strLine, "version");
		if($pos !== false) {
			$SESSION['versionnum'] = substr($strLine, $pos + 1);
		}
		$pos = strpos($strLine, "date");
		if($pos !== false) {
			$SESSION['versiondate'] = substr($strLine, $pos + 1);
		}
		fclose($fpVersionFile);
		if (! isset($SESSION['versionnum'])) {
			$SESSION['versionnum'] = file_get_contents('/etc/primal/primal.version');
			$SESSION['versionndate'] = "2022-01-01";
		}
	}
	echo "Version: " . $SESSION['versionnum'] . "<br>";
	echo "Date: " . $SESSION['versiondate'] . "<br>";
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

function write_to_log($message1) {
    //Need to write the log file here.
    $the_date = date("Ymd");
    $to_write = "Date/Time: " . date("Ymd:His") . " Username: <b>" . $_SESSION['login_username'] . "</b> " . $temp_stuff . " " . $message1 . "<br /><br />";
    $filename = "logs/" . $the_date . ".logs";
    if (!$handle = fopen($filename, 'a')) {
        echo "Cannot open file ($filename)";
    } else {
        if (fwrite($handle, $to_write) === FALSE)
        {
            echo "Cannot write to file ($filename)";
            fclose($handle);
        }
    }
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

function Check_DB_Version() {
	global $conn;
	$query = "SELECT conf_value FROM config WHERE conf_name = 'DBVER' LIMIT 1;";
	$result = $conn->query($query);
	if($result->num_rows > 0) {
		$row = mysqli_fetch_assoc($result);
		$strDBVer = $row['conf_value'];
		$strConfigFile = file_get_contents('/etc/primal/primal.db');
		$intPos = strpos($strConfigFile, "DBVER");
		if($intPos !== false) {
			//$strFileDBVer should be everything after the = to the end of the line.
			$intEndPos = strpos($strConfigFile, "\n", $intPos);
			if($intEndPos === false) {
				$intEndPos = strlen($strConfigFile);
			}
			$strFileDBVer = substr($strConfigFile, $intPos + 6, $intEndPos - ($intPos + 6));
			$strFileDBVer = trim($strFileDBVer);
			if($strDBVer != $strFileDBVer) {
				header('Location: error.php?e=2&d=' . $strDBVer . '&c=' . $strFileDBVer);
				exit;
			}
		} else {
			header('Location: error.php?e=3');
			exit;
		}
	} else {
		header('Location: error.php?e=4');
		exit;
	}
}

//prim_server runs as the systemd service prim_server.service.  Status is read without privileges;
//start, stop and restart go through sudo, which allows apache exactly these commands
//(in /etc/sudoers.d/primal, installed by install.bash).  --no-block returns at once, so the page doesn't
//wait while prim_server finishes its current work; the page then refreshes until it has settled.
function fPrimServerStatus() {
	$arrStatus = array('ActiveState' => 'unknown', 'SubState' => '', 'MainPID' => '0',
		'ActiveEnterTimestamp' => '', 'InactiveEnterTimestamp' => '', 'Result' => '', 'LoadState' => '');
	$arrOut = array();
	$intRet = 0;
	exec('/usr/bin/systemctl show prim_server.service --no-pager -p ActiveState,SubState,MainPID,ActiveEnterTimestamp,InactiveEnterTimestamp,Result,LoadState 2>&1', $arrOut, $intRet);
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
	$arrCommands = array(
		'start'   => array('/usr/bin/systemctl reset-failed prim_server.service',
		                   '/usr/bin/systemctl --no-block start prim_server.service'),
		'stop'    => array('/usr/bin/systemctl --no-block stop prim_server.service'),
		'restart' => array('/usr/bin/systemctl reset-failed prim_server.service',
		                   '/usr/bin/systemctl --no-block restart prim_server.service'));
	if(!array_key_exists($strAction, $arrCommands)) {
		return 'Unknown action.';
	}
	foreach($arrCommands[$strAction] as $intLC => $strCMD) {
		$arrOut = array();
		$intRet = 0;
		exec('sudo -n ' . $strCMD . ' 2>&1', $arrOut, $intRet);
		//reset-failed fails harmlessly when the service hasn't failed; only the last command counts.
		if($intRet != 0 && $intLC == count($arrCommands[$strAction]) - 1) {
			$strError = trim(implode("\n", $arrOut));
			if(strpos($strError, 'password') !== false || strpos($strError, 'not allowed') !== false) {
				$strError .= "\nThe web server isn't allowed to control prim_server.  Re-run install.bash, or check /etc/sudoers.d/primal.";
			}
			return $strError;
		}
	}
	//Goes to the system journal (journalctl -t primal-web).
	openlog('primal-web', LOG_PID, LOG_USER);
	syslog(LOG_NOTICE, 'prim_server ' . $strAction . ' requested by web user ' . $_SESSION['login_username'] . ' from ' . $_SERVER['REMOTE_ADDR'] . '.');
	closelog();
	return '';
}
?>
