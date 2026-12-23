<?php
	//License GPLv3
	//Version 1.01.01
	//2026-12-23
	//Setup Database: the config table's settings (security level 250 and up, like the rest of Setup).
	//Each change goes to the database as query parameters.  The form sends the chosen settings as sel[] and the
	//values as val[<name>], so a setting's name is never taken from a form field's name.
    session_start();
    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
    require_once('config.php');
    require_once('functions.php');

fRequireLevel(PRIMAL_SETUP_LEVEL);

//The encryption key (MK) and the key server settings (key_host, key_user, key_pass, ...) are never shown,
//added, changed or deleted here: they belong to the Encryption Key page (setup_key.php) and prim_server.
//DBVER (the database layout) and the rule tester's test_rule_* values aren't either.
function fConfHidden($strName) {
	$strName = trim((string)$strName);
	return strcasecmp($strName, 'MK') == 0 || strncasecmp($strName, 'key_', 4) == 0;
}
function fConfShown($strName) {
	return !fConfHidden($strName) && $strName != 'DBVER' && strpos($strName, 'test_rule_') !== 0;
}
function fDbH($strValue) {
	return htmlspecialchars((string)$strValue, ENT_QUOTES);
}
//Runs a statement with string parameters; the result set for a SELECT, else whether it worked.
function fDbRun($strQuery, ...$arrParams) {
	global $conn;
	$stmt = $conn->prepare($strQuery);
	if(count($arrParams)) {
		$stmt->bind_param(str_repeat('s', count($arrParams)), ...$arrParams);
	}
	$bOK = $stmt->execute();
	$result = $stmt->get_result();
	return ($result instanceof mysqli_result) ? $result : $bOK;
}

$intAdd = 0;
$intUpdate = 0;
$intDelete = 0;
$strNewConfName = '';
$strNewConfValue = '';
if($_SERVER['REQUEST_METHOD'] == 'POST') {
	$arrSel = (isset($_POST['sel']) && is_array($_POST['sel'])) ? array_map('strval', $_POST['sel']) : array();
	$arrVal = (isset($_POST['val']) && is_array($_POST['val'])) ? $_POST['val'] : array();
	if(isset($_POST['btnCancel'])) {
		header("Location: setup.php");
		exit();
	} elseif(isset($_POST['btnAdd'])) {
		$intAdd = 1;
	} elseif(isset($_POST['btnAdd2'])) {
		$strNewConfName = trim((string)($_POST['new_conf_name'] ?? ''));
		$strNewConfValue = trim((string)($_POST['new_conf_value'] ?? ''));
		if(!fConfShown($strNewConfName)) {
			//Not through this page.
			header("Location: setup_db.php");
			exit();
		}
		if($strNewConfName != '' && $strNewConfValue != '') {
			//No duplicates.
			$result = fDbRun("SELECT 1 FROM config WHERE conf_name = ?", $strNewConfName);
			if($result->num_rows > 0) {
				$intAdd = 2;
			} else {
				fDbRun("INSERT INTO config (conf_name, conf_value) VALUES (?, ?)", $strNewConfName, $strNewConfValue);
				fAudit('setting', '', $strNewConfName . ' added: ' . $strNewConfValue);
				header("Location: setup_db.php");
				exit();
			}
		} elseif($strNewConfName != '') {
			//A name but no value: both are needed.
			$intAdd = 2;
		}
	} elseif(isset($_POST['btnUpdate'])) {
		$intUpdate = 1;
	} elseif(isset($_POST['btnUpdate2'])) {
		//The checked settings get the values typed for them.
		foreach($arrSel as $strName) {
			if(fConfShown($strName) && isset($arrVal[$strName]) && !is_array($arrVal[$strName])) {
				$rowOld = fDbRun("SELECT conf_value FROM config WHERE conf_name = ?", $strName)->fetch_assoc();
				fDbRun("UPDATE config SET conf_value = ? WHERE conf_name = ?", (string)$arrVal[$strName], $strName);
				if($rowOld && (string)$rowOld['conf_value'] !== (string)$arrVal[$strName]) {
					fAudit('setting', '', $strName . ': ' . $rowOld['conf_value'] . ' -> ' . $arrVal[$strName]);
				}
			}
		}
		header("Location: setup_db.php");
		exit();
	} elseif(isset($_POST['btnDelete'])) {
		$intDelete = 1;
	} elseif(isset($_POST['btnDelete2'])) {
		//The checked settings are deleted (use_db can't be: it isn't offered).
		foreach($arrSel as $strName) {
			if(fConfShown($strName) && $strName != 'use_db') {
				fDbRun("DELETE FROM config WHERE conf_name = ?", $strName);
				fAudit('setting', '', $strName . ' deleted');
			}
		}
		header("Location: setup_db.php");
		exit();
	} elseif(isset($_POST['btnReset'])) {
		header("Location: setup_db.php");
		exit();
	} else {
		header("Location: setup.php");
		exit();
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
Display_Header2();
echo "<H2>System Setup DB</H2>";
$bKeyHidden = false;
$arrConfig = array();
$result = fDbRun("SELECT conf_name, conf_value FROM config");
while($row = $result->fetch_assoc()) {
	if(fConfHidden($row['conf_name'])) {
		$bKeyHidden = true;
	} elseif(fConfShown($row['conf_name'])) {
		$arrConfig[$row['conf_name']] = $row['conf_value'];
	}
}
echo '<form action="setup_db.php" method="post">';
echo '<table border="1">';
echo '<thead>';
echo '<tr>';
echo '<th>Config Name</th>';
echo '<th>Config Value</th>';
echo '</tr>';
echo '</thead>';
echo '<tbody>';
if($intUpdate == 1 || $intDelete == 1) {
	//A checkbox in front of each setting, to choose the ones to update (with the values typed) or delete.
	foreach($arrConfig as $key => $value) {
		if($intDelete == 1 && $key == "use_db") {
			continue;
		}
		echo '<tr>';
		echo '<td><label><input type="checkbox" name="sel[]" value="' . fDbH($key) . '"> ' . fDbH($key) . '</label></td>';
		echo '<td><input type="text" name="val[' . fDbH($key) . ']" value="' . fDbH($value) . '"></td>';
		echo '</tr>';
	}
} else {
	foreach($arrConfig as $key => $value) {
		echo '<tr>';
		echo '<td>' . fDbH($key) . '</td>';
		echo '<td><input type="text" value="' . fDbH($value) . '" readonly></td>';
		echo '</tr>';
	}
	if($intAdd > 0) {
		echo '<tr>';
		echo '<td><input type="text" name="new_conf_name" value="' . fDbH($strNewConfName) . '"></td>';
		echo '<td><input type="text" name="new_conf_value" value="' . fDbH($strNewConfValue) . '"></td>';
		echo '</tr>';
	}
}
echo '</tbody>';
echo '</table>';
if($bKeyHidden) {
	echo '<p><small>The encryption key and the key server settings aren\'t shown here: see <a href="setup_key.php">Encryption Key</a>.</small></p>';
}
if($intUpdate == 1) {
	echo '<input type="submit" name="btnUpdate2" value="Update">';
} else {
	echo '<input type="submit" name="btnUpdate" value="Update">';
}
echo '<input type="submit" name="btnReset" value="Reset">';
echo '<input type="submit" name="btnCancel" value="Cancel">';
if($intAdd == 0) {
	echo '<input type="submit" name="btnAdd" value="Add">';
} else {
	echo '<input type="submit" name="btnAdd2" value="Add">';
}
if($intDelete == 1) {
	echo '<input type="submit" name="btnDelete2" value="Delete">';
} else {
	echo '<input type="submit" name="btnDelete" value="Delete">';
}
echo '<br><br>';
echo '<h2>Currently Implemented Config Items</h2>';
echo '<ul>';
echo '<li><strong>audit_keep_years</strong> - How many years the audit log\'s entries are kept (1 to 99, default 10; 0 keeps them forever)</li>';
echo '<li><strong>use_db</strong> - No longer used: receivers and destinations always come from the database (Setup), not /etc/primal/primal.conf</li>';
echo '</ul>';
echo '</form>';
Display_Footer();
echo '</BODY>';
echo '</HTML>';
?>
