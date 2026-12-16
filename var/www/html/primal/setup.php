<?php
	//License GPLv3
	//Version 1.00.33
	//2026-12-15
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

$arrFiles = is_dir(PRIMAL_SCRIPTS) ? scandir(PRIMAL_SCRIPTS) : array();

$strOption = "";
foreach($arrFiles as $strFile) {
	if($strFile != "." && $strFile != "..") {
		$strOption .= '<option value=\"' . $strFile . '\">' . $strFile . '</option>';
	}
}
$strOption .= '</select>';

//A note row under a field.  The table cells don't wrap (default.css), so the note spans the row and wraps to
//the width the fields give the table (width 0 keeps the note from widening it).
$strNoteStart = '<tr><td colspan="2" style="white-space:normal; text-align:left"><div style="width:0; min-width:100%"><small>';
$strNoteEnd = '</small></div></td></tr>';

//The Receiver Type choices, with the receiver's own type chosen (before, the edit form always showed
//Dicom, so saving a directory receiver without looking made it a DICOM one).  3, HL7: messages an HL7
//engine writes to mirth_primal.hl7_msg on the receiver's server (prim_server fHL7Intake).
function fRecTypeOptions($strSelected) {
	$strOut = '';
	foreach(array('1' => 'Dicom', '2' => 'Directory', '3' => 'HL7') as $strValue => $strLabel) {
		$strOut .= '<option value="' . $strValue . '"' . ((string)$strSelected === (string)$strValue ? ' selected' : '') . '>' . $strLabel . '</option>';
	}
	return $strOut;
}

//Under Action Value on the rule forms: what the Action Value means for the chosen Action Type (fActionHint
//fills it in and hides it when there is nothing to say).  SR->SC uses it as the series description.
$strActionHint = '<tr id="actionHintRow" style="display:none"><td colspan="2" style="white-space:normal; text-align:left">'
	. '<div style="width:0; min-width:100%"><small id="actionHint"></small></div></td></tr>'
	. '<script>fActionHint();</script>';

//The Operator Type choices of a rule, saved as text, with strSelected chosen.  Older rules may have a number
//(1-11, which the add form used to save) or "=" (install.sql); those select the same operator, and prim_server
//reads them the same way (fRuleOperator).  An unknown value is kept as its own choice.
function fOperatorOptions($strSelected) {
	$arrOperators = array('>' => '>', '<' => '<', 'equals' => 'equals', '!equals' => '!equals', 'contains' => 'contains',
		'!contains' => '!Contains', 'regex' => 'regex', 'script' => 'script', 'begins' => 'Begins', '!begins' => '!Begins', 'All' => 'All');
	$arrOld = array('1' => '>', '2' => '<', '=' => 'equals', '3' => 'equals', '!=' => '!equals', '4' => '!equals', '5' => 'contains',
		'6' => '!contains', '7' => 'regex', '8' => 'script', '9' => 'begins', '10' => '!begins', '11' => 'All', 'all' => 'All');
	$strSelected = (string)$strSelected;
	if(isset($arrOld[strtolower($strSelected)])) {
		$strSelected = $arrOld[strtolower($strSelected)];
	}
	$strOut = '';
	if(!isset($arrOperators[$strSelected])) {
		$strOut .= '<option value="' . htmlspecialchars($strSelected) . '" selected>' . htmlspecialchars($strSelected == '' ? '(none)' : $strSelected) . '</option>';
	}
	foreach($arrOperators as $strValue => $strLabel) {
		$strOut .= '<option value="' . htmlspecialchars($strValue) . '"' . ((string)$strValue === $strSelected ? ' selected' : '') . '>' . htmlspecialchars($strLabel) . '</option>';
	}
	return $strOut;
}

//Receivers run on the PRIMAL server named in their Server field.  Each prim_server registers itself in
//the server table on first start, so the field is a list of those servers.  A receiver still set to
//something that isn't registered (e.g. "localhost" from before) shows that value, marked, until changed.
function fServerSelect($conn, $strCurrent) {
	$strCurrent = (string)$strCurrent;
	$arrServers = array();
	try {
		$result = mysqli_query($conn, "SELECT servername, last_seen, (last_seen > NOW() - INTERVAL 5 MINUTE) AS online FROM server WHERE active = 1 ORDER BY servername;");
		while($result && ($row = mysqli_fetch_assoc($result))) {
			$arrServers[] = $row;
		}
	} catch(Exception $e) {
		//No server table yet (the database needs "primal_db upgrade"): keep the old free-text field.
		return '<input type="text" name="conf_server" value="' . htmlspecialchars($strCurrent) . '" />'
			. '<br><small>The database has no server table yet; run "primal_db upgrade" on the server.</small>';
	}
	$strOptions = '';
	$bFound = false;
	foreach($arrServers as $row) {
		$strName = $row['servername'];
		$bSelected = ($strName === $strCurrent);
		$bFound = $bFound || $bSelected;
		$strLabel = $strName . ($row['online'] ? '' : ' (not running; last seen ' . ($row['last_seen'] ? $row['last_seen'] : 'never') . ')');
		$strOptions .= '<option value="' . htmlspecialchars($strName) . '"' . ($bSelected ? ' selected' : '') . '>' . htmlspecialchars($strLabel) . '</option>';
	}
	if(!$bFound) {
		if($strCurrent !== '') {
			$strOptions = '<option value="' . htmlspecialchars($strCurrent) . '" selected>' . htmlspecialchars($strCurrent) . ' (not a registered server: choose one)</option>' . $strOptions;
		} else {
			$strOptions = '<option value="" selected disabled>-- choose a server --</option>' . $strOptions;
		}
	}
	$strHtml = '<select name="conf_server" required>' . $strOptions . '</select>';
	if(count($arrServers) == 0) {
		$strHtml .= '<br><small>No PRIMAL servers are registered yet.  Each one registers itself when prim_server first starts.</small>';
	}
	return $strHtml;
}

//Check a receiver's Server value on save: it must be a registered, active server, unless it is the value
//the receiver already has (so other fields of a not-yet-moved receiver can still be edited).  Returns an
//error message, or "" if it is fine.
function fCheckServerChoice($conn, $strServer, $intRecId) {
	$strServer = trim((string)$strServer);
	if($strServer === '') {
		return "Error:  Choose the PRIMAL server this receiver runs on.<br>";
	}
	try {
		$stmt = mysqli_prepare($conn, "SELECT COUNT(*) FROM server WHERE servername = ? AND active = 1");
		mysqli_stmt_bind_param($stmt, "s", $strServer);
		mysqli_stmt_execute($stmt);
		mysqli_stmt_bind_result($stmt, $intCount);
		mysqli_stmt_fetch($stmt);
		mysqli_stmt_close($stmt);
		if($intCount > 0) {
			return "";
		}
	} catch(Exception $e) {
		return "";    //No server table yet: nothing to check against.
	}
	if($intRecId !== null) {
		$stmt = mysqli_prepare($conn, "SELECT conf_server FROM conf_rec WHERE conf_rec_id = ?");
		mysqli_stmt_bind_param($stmt, "i", $intRecId);
		mysqli_stmt_execute($stmt);
		mysqli_stmt_bind_result($stmt, $strExisting);
		$bRow = mysqli_stmt_fetch($stmt);
		mysqli_stmt_close($stmt);
		if($bRow && $strExisting === $strServer) {
			return "";
		}
	}
	return "Error:  '" . htmlspecialchars($strServer) . "' is not a registered PRIMAL server.<br>";
}

//prim_server runs all Destination 0 rules first, then each destination's own rules on its own copy.
$strDestNote = '<p><b>Warning: rule order.</b> Rules with Destination 0 change the study for every destination '
	. 'and always run first. Rules for a specific destination (a destination number of this receiver) run afterwards, '
	. 'on a separate copy of the study for that destination, so they always see the study after every Destination 0 '
	. 'change, whatever their Order. That copy is made only if one of the destination\'s rules changes a file, and it '
	. 'uses as much disk space as the study itself.</p>';

//The rule notes, as one link under Rule Condition that opens them in a pop-up.  The pop-up sits inside the
//rule's form, so its Close button is type="button" (a nested <form method="dialog"> would not work).
$strRulesNote = $strNoteStart . 'Rule conditions and rule order: <a href="#" onclick="document.getElementById(\'rulesNotes\').showModal(); return false;">click here to see</a>'
	. '<dialog id="rulesNotes" style="max-width:40em; font-size:medium; white-space:normal; text-align:left" onclick="if(event.target === this) this.close();">'
	. Rule_Notes_HTML() . $strDestNote
	. '<p><a href="rules_help.php" target="_blank">The full guide to rules</a>: every action, how they work together, rule order and examples.</p>'
	. '<p style="text-align:right"><button type="button" onclick="this.closest(\'dialog\').close();">Close</button></p>'
	. '</dialog>' . $strNoteEnd;

echo <<<EOT
<HTML>
<!DOCTYPE !DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN"
            "http://www.w3.org/TR/html4/loose.dtd">
<HEAD>
    <!-- Written by Will Yonker-->
    <TITLE>PRIMAL Web Interface</TITLE>
    <link rel="stylesheet" href="default.css">
</HEAD>
<SCRIPT>
function jsDelete() {
	var modal = document.getElementById('btnDelete2');
	var span = document.getElementsByClassName("close")[0];
	var yes = document.getElementById('btnDeleteRY');
	var no = document.getElementById('btnDeleteRN');
	modal.style.display = "block";
	span.onclick = function() {
		modal.style.display = "none";
	}
	yes.onclick = function() {
		modal.style.display = "none";
		document.getElementById('btnDeleteRY').click();
	}
	no.onclick = function() {
		modal.style.display = "none";
		document.getElementById('btnDeleteRN').click();
	}
}
function jsFunction(value) {
    value2 = document.getElementById("proc_result").value;
    if (value == "tag") {
        x="Tag ID:";
		y="<input type=\"text\" name=\"proc_tag\">";
	} else if (value == "date") {
		x="Date:";
		y="<input type=\"date\" name=\"proc_tag\">";
    } else if (value == "time") {
        x="Time:";
		y="<input type=\"time\" name=\"proc_tag\">";
    } else if (value == "datetime") {
	    x="Date/Time:";
		y="<input type=\"date\" name=\"proc_tag\">";
	} else if (value == "script") {
	    x="Script Name:";
		y="<select name=\"proc_tag\" id=\"proc_tag\">";
		y=y + "$strOption";
		value2 = value2 + '\"';
		y=y.replace(value2, value2 + " selected");
	} else if (value == "hl7") {
	    x="HL7 Field:";
		y="<input type=\"text\" name=\"proc_tag\" placeholder=\"e.g. ORC-1, PID-3.1 or MSG\">";
	} else if (value == "vr") {
	    x="VR:";
		y="<input type=\"text\" name=\"proc_tag\" placeholder=\"e.g. UT\">";
	}
    document.getElementById("heading").innerHTML = x;
    document.getElementById("proc_tag1").innerHTML = y;
    fActionHint();
}
//What the Action Value is for, by the chosen Rule type and Action Type (the row under Action Value).
function fActionHint() {
	var sel = document.getElementById('proc_action');
	var box = document.getElementById('proc_action_value');
	var row = document.getElementById('actionHintRow');
	var note = document.getElementById('actionHint');
	var type = document.getElementById('proc_type');
	if (!sel || !box || !row || !note) {
		return;
	}
	var hint = '', placeholder = '';
	if (type && type.value == 'hl7') {
		hint = 'HL7 rule, for an HL7 receiver\'s messages: the field is a reference such as MSH-9, ORC-1, PID-3.1 or OBR-4.2, or MSG for the whole message (one segment per line).  It matches if any value there meets the condition.  Stop ends the rules for the message; the other actions only note the match in primal.log for now.';
	} else 	if (type && type.value == 'vr') {
		if (sel.value == '7') {
			placeholder = 'New VR, e.g. UN';
			hint = 'VR rule: Modify changes every element of the VR above, anywhere in the file (in sequences and private elements too; never Pixel Data or sequences), to the VR given here, keeping its value.  Any VR can become UN, and SH, LO, UC, ST, LT and UT can change to one another.  If a value doesn\'t fit the new VR, the study is marked in error and not sent.  The Operator and Condition aren\'t used.';
		} else if (sel.value == '8') {
			hint = 'SR-&gt;SC can\'t be used with a VR rule; use a tag rule.';
		} else {
			hint = 'VR rule: it matches a file that has an element of the VR above anywhere in it.  The Operator and Condition aren\'t used.';
		}
	} else if (sel.value == '9') {
		placeholder = 'e.g. dates=shift (optional)';
		hint = 'Anonymize: if any file matches the tag condition (use the All operator for every study), the destination gets an anonymized copy of the study under a new PRIMAL ID instead of the study itself (DICOM PS3.15 basic profile: names, IDs, addresses, accession number, institution, physicians and comments removed, a random patient name and ID, new UIDs).  The original is kept.  <b>With Destination 0 the original is sent nowhere</b>; with a destination, only that one gets the copy and the others get the original.  Images that may have text burned into the pixels (ultrasound, screen captures, encapsulated documents) are not sent: the copy is held for someone to look at and send by hand.  Action Value, all optional: dates=blank|shift|keep (blank), patient=keep (keep sex, age, size, weight), descriptions=clean (kept, with the names and IDs found in the study taken out), private=keep (private tags; they may hold patient details).  Anonymize looks at the study after all the other rules.';
	} else if (sel.value == '8') {
		placeholder = 'Series description (optional)';
		hint = 'SR-&gt;SC: the Action Value is the series description of the report images.  Leave it empty to use the report\'s own title (for a dose report, X-Ray Radiation Dose Report).';
	} else if (sel.value == '7') {
		placeholder = 'New value';
	}
	box.placeholder = placeholder;
	note.innerHTML = hint;
	row.style.display = (hint == '') ? 'none' : '';
}
</SCRIPT>
<BODY>
EOT;

if($_SERVER['REQUEST_METHOD'] == 'POST') {
	if(isset($_POST['btnCancel'])) {
		unset($_SESSION["conf_rec"]);
		unset($_SESSION["conf_proc"]);
		unset($_SESSION["conf_send"]);
	} elseif(isset($_POST['btnAdd'])) {
		$intReturn = fValidateInput(1, $_POST['conf_name']);
		if($intReturn == 1) {
			echo $strErrMsg;
			exit();
		}
		$strServerError = fCheckServerChoice($conn, $_POST['conf_server'] ?? '', null);
		if($strServerError != "") {
			echo $strServerError;
			exit();
		}
		$strQuery = "INSERT INTO conf_rec SET ";
		$strQuery .= "conf_name = '" . $_POST['conf_name'] . "', ";
		$strQuery .= "conf_server = '" . $_POST['conf_server'] . "', ";
		$strQuery .= "rec_type = '" . $_POST['rec_type'] . "', ";
		$strQuery .= "rec_port = '" . $_POST['rec_port'] . "', ";
		$strQuery .= "rec_dir = '" . $_POST['rec_dir'] . "', ";
		$strQuery .= "rec_log_full_path = '" . $_POST['rec_log_full_path'] . "', ";
		$strQuery .= "rec_log_level = '" . $_POST['rec_log_level'] . "', ";
		$strQuery .= "rec_aet = '" . $_POST['rec_aet'] . "', ";
		$strQuery .= "rec_time_out = '" . $_POST['rec_time_out'] . "', ";
		$strQuery .= "proc_dir = '" . $_POST['proc_dir'] . "', ";
		$strQuery .= "proc_log_full_path = '" . $_POST['proc_log_full_path'] . "', ";
		$strQuery .= "out_dir = '" . $_POST['out_dir'] . "', ";
		$strQuery .= "out_log_full_path = '" . $_POST['out_log_full_path'] . "', ";
		$strQuery .= "sent_dir = '" . $_POST['sent_dir'] . "', ";
		$strQuery .= "hold_dir = '" . $_POST['hold_dir'] . "', ";
		$strQuery .= "error_dir = '" . $_POST['error_dir'] . "', ";
		$strQuery .= "dupe = '" . $_POST['dupe'] . "', ";
		$strQuery .= "rec_comp_level = '" . $_POST['rec_comp_level'] . "', ";
		$strQuery .= "pass_through = '" . $_POST['pass_through'] . "', ";
		$strQuery .= "ret_period = '" . $_POST['ret_period'] . "', ";
		$strQuery .= "active = '" . $_POST['active'] . "';";

		$result = mysqli_query($conn, $strQuery);
		if($result) {
			header("Location: setup.php");
		} else {
			echo "Error adding record: " . mysqli_error($conn) . "<br>";
			echo "Query = " . $strQuery . "<br>";
			exit();
		}
	} elseif(isset($_POST['btnUpdate'])) {
		$intReturn = fValidateInput(1, $_POST['conf_name']);
		if($intReturn == 1) {
			echo $strErrMsg;
			exit();
		}
		$strServerError = fCheckServerChoice($conn, $_POST['conf_server'] ?? '', (int)($_POST['conf_rec_id'] ?? 0));
		if($strServerError != "") {
			echo $strServerError;
			exit();
		}
		$intReturn = fValidateInput(4, $_POST['rec_port']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for port number...<br>";
			exit();
		}
		if(substr($_POST['rec_dir'], -1) != "/") {
			$_POST['rec_dir'] .= "/";
		}
		$intReturn = fValidateInput(5, $_POST['rec_dir']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for receive directory...<br>";
			exit();
		}
		$intReturn = fValidateInput(6, $_POST['rec_log_full_path']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for receive log (path and file must exist)...<br>";
			exit();
		}
		$intReturn = fValidateInput(3, $_POST['rec_aet']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for AET <br>";
			exit();
		}
		$intReturn = fValidateInput(5, $_POST['proc_dir']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for process directory...<br>";
			exit();
		}
		$intReturn = fValidateInput(6, $_POST['proc_log_full_path']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for process log (path and file must exist)...<br>";
			exit();
		}
		$intReturn = fValidateInput(5, $_POST['out_dir']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for out directory...<br>";
			exit();
		}
		$intReturn = fValidateInput(6, $_POST['out_log_full_path']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for out log (path and file must exist)...<br>";
			exit();
		}
		$intReturn = fValidateInput(5, $_POST['sent_dir']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for sent directory...<br>";
			exit();
		}
		$intReturn = fValidateInput(5, $_POST['hold_dir']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for hold directory...<br>";
			exit();
		}
		$intReturn = fValidateInput(5, $_POST['error_dir']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for error directory...<br>";
			exit();
		}
		$intReturn = fValidateInput(8, $_POST['ret_period']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for retention period...<br>";
			exit();
		}
		$strQuery = "UPDATE conf_rec SET ";
		$strQuery .= "conf_name = '" . $_POST['conf_name'] . "', ";
		$strQuery .= "conf_server = '" . $_POST['conf_server'] . "', ";
		$strQuery .= "rec_type = '" . $_POST['rec_type'] . "', ";
		$strQuery .= "rec_port = '" . $_POST['rec_port'] . "', ";
		$strQuery .= "rec_dir = '" . $_POST['rec_dir'] . "', ";
		$strQuery .= "rec_log_full_path = '" . $_POST['rec_log_full_path'] . "', ";
		$strQuery .= "rec_log_level = '" . $_POST['rec_log_level'] . "', ";
		$strQuery .= "rec_aet = '" . $_POST['rec_aet'] . "', ";
		$strQuery .= "rec_time_out = '" . $_POST['rec_time_out'] . "', ";
		$strQuery .= "proc_dir = '" . $_POST['proc_dir'] . "', ";
		$strQuery .= "proc_log_full_path = '" . $_POST['proc_log_full_path'] . "', ";
		$strQuery .= "out_dir = '" . $_POST['out_dir'] . "', ";
		$strQuery .= "out_log_full_path = '" . $_POST['out_log_full_path'] . "', ";
		$strQuery .= "sent_dir = '" . $_POST['sent_dir'] . "', ";
		$strQuery .= "hold_dir = '" . $_POST['hold_dir'] . "', ";
		$strQuery .= "error_dir = '" . $_POST['error_dir'] . "', ";
		$strQuery .= "dupe = '" . $_POST['dupe'] . "', ";
		$strQuery .= "rec_comp_level = '" . $_POST['rec_comp_level'] . "', ";
		$strQuery .= "pass_through = '" . $_POST['pass_through'] . "', ";
		$strQuery .= "ret_period = '" . $_POST['ret_period'] . "', ";
		$strQuery .= "active = '" . $_POST['active'] . "' ";
		$strQuery .= "WHERE conf_rec_id = " . $_POST['conf_rec_id'] . " limit 1;";

		$result = mysqli_query($conn, $strQuery);
		if($result) {
			header("Location: setup.php");
		} else {
			echo "Error updating record: " . mysqli_error($conn) . "<br>";
			echo "Query = " . $strQuery . "<br>";
			exit();
		}
	} elseif(isset($_POST['btnDeleteRY'])) {
		$strQuery = "DELETE FROM conf_rec WHERE conf_rec_id = " . $_POST['conf_rec_id'] . " limit 1;";
		$result = mysqli_query($conn, $strQuery);
		if($result) {
			$strQuery = "DELETE FROM conf_proc WHERE conf_rec_id = " . $_POST['conf_rec_id'] . ";";
			$result = mysqli_query($conn, $strQuery);
			if($result) {
				$strQuery = "DELETE FROM conf_send WHERE conf_rec_id = " . $_POST['conf_rec_id'] . ";";
				$result = mysqli_query($conn, $strQuery);
				if($result) {
					header("Location: setup.php");
				} else {
					echo "Error deleting record: " . mysqli_error($conn) . "<br>";
					echo "Query = " . $strQuery . "<br>";
					exit();
				}
			} else {
				echo "Error deleting record: " . mysqli_error($conn) . "<br>";
				echo "Query = " . $strQuery . "<br>";
				exit();
			}
		} else {
			echo "Error deleting record: " . mysqli_error($conn) . "<br>";
			echo "Query = " . $strQuery . "<br>";
			exit();
		}
	} elseif(isset($_POST['btnDeleteRY'])) {
		$strQuery = "DELETE FROM conf_rec WHERE conf_rec_id = " . $_POST['conf_rec_id'] . " limit 1;";
		$result = mysqli_query($conn, $strQuery);
		if($result) {
			header("Location: setup.php");
		} else {
			echo "Error deleting record: " . mysqli_error($conn) . "<br>";
			echo "Query = " . $strQuery . "<br>";
			exit();
		}
	} elseif(isset($_POST['btnAddR']) || isset($_POST['btnUpdateR'])) {
		$intReturn = fValidateInput(1, $_POST['proc_name']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for Rule Name...<br>";
			exit();
		}
		//Saved exactly as typed (prepared statement): a regex's backslashes and quotes are kept.
		$bAdd = isset($_POST['btnAddR']);
		$strError = fSaveRule($conn, $bAdd ? 0 : (int)$_POST['conf_proc_id'], $_POST);
		if($strError == '') {
			header("Location: setup.php");
		} else {
			echo "Error " . ($bAdd ? "adding" : "updating") . " rule: " . htmlspecialchars($strError) . "<br>";
			exit();
		}
	} elseif(isset($_POST['btnDeleteR'])) {
		$strQuery = "DELETE FROM conf_proc WHERE conf_proc_id = " . $_POST['conf_proc_id'] . " limit 1;";
		$result = mysqli_query($conn, $strQuery);
		if($result) {
			header("Location: setup.php");
		} else {
			echo "Error deleting record: " . mysqli_error($conn) . "<br>";
			echo "Query = " . $strQuery . "<br>";
			exit();
		}
	} elseif(isset($_POST['btnMoveRule'])) {
		//The up and down buttons in the rule list: swap the rule with the one before or after it, in the order
		//prim_server runs a receiver's rules (Order, then the order they were added), after numbering the
		//receiver's rules 1, 2, 3... in that order, so rules with the same Order can be moved too.
		$arrMove = explode(':', (string)$_POST['btnMoveRule'], 2);
		$intMoveRule = (int)$arrMove[0];
		$strMoveDir = $arrMove[1] ?? '';
		$arrIds = array();
		$stmt = mysqli_prepare($conn, "SELECT p.conf_proc_id FROM conf_proc p JOIN conf_proc m ON m.conf_rec_id = p.conf_rec_id "
			. "WHERE m.conf_proc_id = ? ORDER BY p.proc_order, p.conf_proc_id");
		mysqli_stmt_bind_param($stmt, 'i', $intMoveRule);
		mysqli_stmt_execute($stmt);
		mysqli_stmt_bind_result($stmt, $intId);
		while(mysqli_stmt_fetch($stmt)) {
			$arrIds[] = $intId;
		}
		mysqli_stmt_close($stmt);
		$intPos = array_search($intMoveRule, $arrIds);
		if($intPos !== false) {
			$intOther = ($strMoveDir == 'up') ? $intPos - 1 : $intPos + 1;
			if(isset($arrIds[$intOther])) {
				$arrIds[$intPos] = $arrIds[$intOther];
				$arrIds[$intOther] = $intMoveRule;
			}
			$stmt = mysqli_prepare($conn, "UPDATE conf_proc SET proc_order = ? WHERE conf_proc_id = ?");
			foreach($arrIds as $intIndex => $intId) {
				$intOrder = $intIndex + 1;
				mysqli_stmt_bind_param($stmt, 'ii', $intOrder, $intId);
				mysqli_stmt_execute($stmt);
			}
			mysqli_stmt_close($stmt);
		}
		header("Location: setup.php" . ((($_POST['back'] ?? '') == 'defaults') ? "?action=defaults" : ""));
	} elseif(isset($_POST['btnAddD'])) {
		$intReturn = fValidateInput(1, $_POST['send_name']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for destination Name...<br>";
			exit();
		}
		$strQuery = "INSERT INTO conf_send SET ";
		$strQuery .= "conf_rec_id = '" . $_POST['conf_rec_id'] . "', ";
		$strQuery .= "send_name = '" . $_POST['send_name'] . "', ";
		$strQuery .= "send_aet = '" . $_POST['send_aet'] . "', ";
		$strQuery .= "send_aec = '" . $_POST['send_aec'] . "', ";
		$strQuery .= "send_hip = '" . $_POST['send_hip'] . "', ";
		$strQuery .= "send_type = '" . $_POST['send_type'] . "', ";
		$strQuery .= "send_arc_dir = '" . $_POST['send_arc_dir'] . "', ";
		$strQuery .= "send_encrypt = '" . $_POST['send_encrypt'] . "', ";
		$strQuery .= "send_port = '" . $_POST['send_port'] . "', ";
		$strQuery .= "send_time_out = '" . $_POST['send_time_out'] . "', ";
		$strQuery .= "send_comp_level = '" . $_POST['send_comp_level'] . "', ";
		$strQuery .= "send_retry = '" . $_POST['send_retry'] . "', ";
		$strQuery .= "send_username = '" . $_POST['send_username'] . "', ";
		$strQuery .= "send_password = '" . $_POST['send_password'] . "', ";
		$strQuery .= "active = '" . $_POST['active'] . "';";
		$result = mysqli_query($conn, $strQuery);
		if($result) {
			header("Location: setup.php");
		} else {
			echo "Error adding record: " . mysqli_error($conn) . "<br>";
			echo "Query = " . $strQuery . "<br>";
			exit();
		}
	} elseif(isset($_POST['btnUpdateD'])) {
		$intReturn = fValidateInput(1, $_POST['send_name']);
		if($intReturn == 1) {
			echo "Error:  Invalid input for destination Name...<br>";
			exit();
		}
		$strQuery = "UPDATE conf_send SET ";
		$strQuery .= "send_name = '" . $_POST['send_name'] . "', ";
		$strQuery .= "send_aet = '" . $_POST['send_aet'] . "', ";
		$strQuery .= "send_org = '" . $_POST['send_org'] . "', ";
		$strQuery .= "send_aec = '" . $_POST['send_aec'] . "', ";
		$strQuery .= "send_hip = '" . $_POST['send_hip'] . "', ";
		$strQuery .= "send_type = '" . $_POST['send_type'] . "', ";
		$strQuery .= "send_arc_dir = '" . $_POST['send_arc_dir'] . "', ";
		$strQuery .= "send_encrypt = '" . $_POST['send_encrypt'] . "', ";
		$strQuery .= "send_port = '" . $_POST['send_port'] . "', ";
		$strQuery .= "send_time_out = '" . $_POST['send_time_out'] . "', ";
		$strQuery .= "send_comp_level = '" . $_POST['send_comp_level'] . "', ";
		$strQuery .= "send_retry = '" . $_POST['send_retry'] . "', ";
		$strQuery .= "send_username = '" . $_POST['send_username'] . "', ";
		$strQuery .= "send_password = '" . $_POST['send_password'] . "', ";
		$strQuery .= "active = '" . $_POST['active'] . "' ";
		$strQuery .= "WHERE conf_send_id = '" . $_POST['conf_send_id'] . "' limit 1;";

		$result = mysqli_query($conn, $strQuery);
		if($result) {
			header("Location: setup.php");
		} else {
			echo "Error updating record: " . mysqli_error($conn) . "<br>";
			echo "Query = " . $strQuery . "<br>";
			exit();
		}
	} elseif(isset($_POST['btnDeleteD'])) {
		$strQuery = "DELETE FROM conf_send WHERE conf_send_id = " . $_POST['conf_send_id'] . " limit 1;";
		$result = mysqli_query($conn, $strQuery);
		if($result) {
			header("Location: setup.php");
		} else {
			echo "Error deleting record: " . mysqli_error($conn) . "<br>";
			echo "Query = " . $strQuery . "<br>";
			exit();
		}
	} elseif(isset($_POST['btnReset'])) {
		header("Location: setup.php");
		exit();
	} elseif(isset($_POST['btnBack'])) {
		header("Location: setup.php");
		exit();
	} else {
		echo "Error:  Unknown action...<br>";
		exit();
	}
}

Display_Header2();
echo "<H2>System Setup</H2>";
echo '<H3><a href="setup_user.php">Setup User</a></H3>';
echo '<H3><a href="setup_db.php">Setup Database</a></H3>';
echo '<H3><a href="setup_restart.php">PRIMAL Service (start, stop, restart)</a></H3>';
if((int)($_SESSION['login_sec_level'] ?? 0) >= 254) {
	echo '<H3><a href="overview.php">Server Overview (status, queues, load, disk and table sizes)</a></H3>';
	echo '<H3><a href="setup_key.php">Encryption Key (where it is, moving it to a key server)</a></H3>';
}
echo '<H3><a href="changelog.php">Change Log (what changed in each version)</a></H3>';
if($_GET['action'] != 'defaults') {
	echo '<H3><a href="setup.php?action=defaults">Modify Default Settings</a></H3>';
} else {
	echo '<H3><a href="setup.php">Normal</a></H3>';
}

if((!isset($_GET['rec'])) && (!isset($_GET['rule'])) && (!isset($_GET['dest']))) {
	$arrRec = [];
	echo '<table style="margin-right:auto;margin-left:0px;border="1">';
	if($_GET['action'] == 'defaults') {
		$strQuery = "SELECT * FROM conf_rec WHERE conf_name = \"!Global!\";";
		$result = mysqli_query($conn, $strQuery);
		$row = mysqli_fetch_assoc($result);
		array_push($arrRec, $row['conf_rec_id']);
		echo '<tr><td><div id="rec" class="fill"><br><br><a href="/primal/setup.php?action=Rec&rec=' . $row['conf_rec_id'] . '">' . $row['conf_name'] . '</a></div></td>';
	} else {
		$strQuery = "SELECT * FROM conf_rec WHERE conf_name != \"!Global!\";";
		$result = mysqli_query($conn, $strQuery);
		$intNumRows = mysqli_num_rows($result);
		while($row = mysqli_fetch_assoc($result)) {
			$intLC=1;
			array_push($arrRec, $row['conf_rec_id']);
			echo '<td><div id="rec" class="fill"><br><br><a href="/primal/setup.php?action=Rec&rec=' . $row['conf_rec_id'] . '">' . $row['conf_name'] . '</a></div></td>';
		}
		array_push($arrRec, "0");
		echo '<td><div id="rec" class="fill"><br><br><a href="/primal/setup.php?action=Rec&rec=-1">Add Receiver</a></div></td></tr>';
	}
	//A short row of down arrows between the receivers, their rules and their destinations: the way the
	//studies go (tr.flow in default.css).
	$strFlow = '<tr class="flow">' . str_repeat('<td>&#9660;</td>', count($arrRec)) . '</tr>';
	echo $strFlow;
	//Now let's show the routes.
	echo "<tr>";
	foreach($arrRec as &$rec) {
		//In the order prim_server runs them (Destination 0 rules before each destination's own), with buttons to
		//move a rule up or down (btnMoveRule).
		$strQuery = "SELECT conf_proc_id, proc_name, proc_type, proc_action, proc_dest, active FROM conf_proc WHERE conf_rec_id = " . $rec . " ORDER BY proc_order, conf_proc_id;";
		$result = mysqli_query($conn, $strQuery);
		//The box grows with its rules (.rules in default.css): wide enough for a 16-character name, wider for
		//longer ones, with very long names cut short (the whole name shows on hover).
		echo '<td class="rulescell"><div class="rules">';
		$intRuleCount = mysqli_num_rows($result);
		$intRuleNum = 0;
		if($intRuleCount > 0) {
			echo '<form method="post" action="setup.php' . (($_GET['action'] ?? '') == 'defaults' ? '?action=defaults' : '') . '" class="rulelist">';
			echo '<input type="hidden" name="back" value="' . htmlspecialchars($_GET['action'] ?? '') . '" />';
		}
		while($row = mysqli_fetch_assoc($result)) {
			$intRuleNum++;
			$strId = (int)$row['conf_proc_id'];
			$strName = htmlspecialchars($row['proc_name']);
			echo '<div class="rule">';
			echo '<button type="submit" name="btnMoveRule" value="' . $strId . ':up" title="Move up"' . ($intRuleNum == 1 ? ' disabled' : '') . ' style="padding:0 0.3em">&#9650;</button>';
			echo '<button type="submit" name="btnMoveRule" value="' . $strId . ':down" title="Move down"' . ($intRuleNum == $intRuleCount ? ' disabled' : '') . ' style="padding:0 0.3em">&#9660;</button>';
			echo '<a class="rulename" title="' . $strName . '" href="/primal/setup.php?action=Rule&rec=' . $rec . '&rule=' . $strId . '">' . $strName . '</a>';
			echo '</div>';
			//Its destination and whether it is off, on a small line of their own under the name.
			$arrNotes = array();
			if((int)$row['proc_dest'] != 0) {
				$arrNotes[] = 'destination ' . (int)$row['proc_dest'];
			}
			if($row['active'] != 1) {
				$arrNotes[] = 'not active';
			}
			if((string)$row['proc_action'] == '9' && $row['proc_type'] != 'hl7') {
				//An Anonymize rule for every destination: the original is never sent when it matches.
				$arrNotes[] = (int)$row['proc_dest'] == 0 ? '<span style="color:#c00" title="When it matches, every destination gets an anonymized copy and the original is sent nowhere.">anonymizes for all destinations</span>' : 'anonymizes';
			}
			if($arrNotes) {
				echo '<div class="rulenote">(' . implode(', ', $arrNotes) . ')</div>';
			}
		}
		if($intRuleCount > 0) {
			echo '</form>';
		}
		echo '<div class="rulesfoot">';
		if($intRuleCount > 0) {
			echo '<small><a href="rules_help.php">How rules work</a></small><br>';
		}
		echo '<a href="/primal/setup.php?action=Rule&rec=' . $rec . '&rule=0">Add Rule</a></div></div></td>';
	}
	echo "</tr>";
	echo $strFlow;
	//Now let's show the destinations.
	echo "<tr>";
	foreach($arrRec as &$rec) {
		$strQuery = "SELECT conf_send_id, send_name FROM conf_send WHERE conf_rec_id = " . $rec . ";";
		$result = mysqli_query($conn, $strQuery);
		echo '<td><div id="rec" class="fill"><br><br>';
		while($row = mysqli_fetch_assoc($result)) {
			echo '<a href="/primal/setup.php?action=Dest&rec=' . $rec . '&dest=' . $row['conf_send_id'] . '">' . $row['send_name'] . '</a><br>';
		}
		echo '<div id="rec"><a href="/primal/setup.php?action=Dest&rec=' . $rec . '&dest=0">Add Destination</a></div></td>';
	}
	echo "</tr>";
	echo "</table>";
}
if($_GET['action'] == 'Rec') {
	if(isset($_GET['rec'])) {
		if($_GET['rec'] == "-1") {
			$strQuery = "SELECT * FROM conf_rec WHERE conf_name = \"!Global!\" limit 1;";
		} else {
			$strQuery = "SELECT * FROM conf_rec WHERE conf_rec_id = " . $_GET['rec'] . " limit 1;";
		}
		$result = mysqli_query($conn, $strQuery);
		$row = mysqli_fetch_assoc($result);
		echo '<form action="setup.php" method="post">';
		if($_GET['rec'] == "-1") {
			echo '<input type="hidden" name="conf_rec_id" value ="-1" />';
		} else {
			echo '<input type="hidden" name="conf_rec_id" value ="' . $row["conf_rec_id"] . '" />';
		}
		echo '<table border="1">';
		echo '<tr><td>' . 'Config Name:</td>';
		if($_GET['rec'] == "-1") {
			echo '<td><input type="text" name="conf_name" value ="New Receiver" /></td></tr>';
		} else {
			echo '<td><input type="text" name="conf_name" value ="' . $row["conf_name"] . '" /></td></tr>';
		}
		echo '<tr><td>' . 'PRIMAL server' . '</td>';
		echo '<td>' . fServerSelect($conn, $row["conf_server"] ?? '') . '</td></tr>';
		echo '<tr><td>' . '<label for="rec_type">Receiver Type:</label></td><td>';
		echo '<select name="rec_type" id="rec_type">';
		echo fRecTypeOptions($row["rec_type"] ?? "1");
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Port number to listen on (DICOM type only)' . '</td>';
		if($_GET['rec'] == "-1") {
			echo '<td><input type="text" name="rec_port" value ="0" /></td></tr>';
		} else {
			echo '<td><input type="text" name="rec_port" value ="' . $row["rec_port"] . '" /></td></tr>';
		}
		echo '<tr><td>' . 'Absolute directory path for receiver data' . '</td>';
		echo '<td><input type="text" name="rec_dir" value ="' . $row["rec_dir"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for receiver logs' . '</td>';
		echo '<td><input type="text" name="rec_log_full_path" value ="' . $row["rec_log_full_path"] . '" /></td></tr>';
		echo '<tr><td>' . '<label for="rec_log_level">Log Level:</label></td><td>';
		echo '<select name="rec_log_level" id="rec_log_level">';
		echo '<option value="fatal">fatal</option>';
		echo '<option value="error">error</option>';
		echo '<option value="warn">warn</option>';
		echo '<option value="info">info</option>';
		echo '<option value="debug" selected><b>debug</b></option>';
		echo '<option value="trace">trace</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'AET' . '</td>';
		echo '<td><input type="text" name="rec_aet" value ="' . $row["rec_aet"] . '" /></td></tr>';
		echo '<tr><td>' . 'Time Out (seconds)' . '</td>';
		echo '<td><input type="text" name="rec_time_out" value ="' . $row["rec_time_out"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for moving data to for processing' . '</td>';
		echo '<td><input type="text" name="proc_dir" value ="' . $row["proc_dir"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for processing logs' . '</td>';
		echo '<td><input type="text" name="proc_log_full_path" value ="' . $row["proc_log_full_path"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for moving outging data to' . '</td>';
		echo '<td><input type="text" name="out_dir" value ="' . $row["out_dir"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for outgoing logs' . '</td>';
		echo '<td><input type="text" name="out_log_full_path" value ="' . $row["out_log_full_path"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for sent files' . '</td>';
		echo '<td><input type="text" name="sent_dir" value ="' . $row["sent_dir"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for held files' . '</td>';
		echo '<td><input type="text" name="hold_dir" value ="' . $row["hold_dir"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for errored files' . '</td>';
		echo '<td><input type="text" name="error_dir" value ="' . $row["error_dir"] . '" /></td></tr>';
		echo '<tr><td>' . '<label for="dupe">Deduplication (WARNING!  This is a CPU hog):</label></td><td>';
		echo '<select name="dupe" id="dupe">';
		echo '<option value="1">Yes</option>';
		echo '<option value="2" selected><b>No</b></option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . '<label for="rec_comp_level">Compression Level (lower is faster):</label></td><td>';
		echo '<select name="rec_comp_level" id="rec_comp_level">';
		echo '<option value="1">1</option>';
		echo '<option value="2">2</option>';
		echo '<option value="3">3</option>';
		echo '<option value="4">4</option>';
		echo '<option value="5">5</option>';
		echo '<option value="6" selected><b>6</b></option>';
		echo '<option value="7">7</option>';
		echo '<option value="8">8</option>';
		echo '<option value="9">9</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . '<label for="pass_through">Use AET of sender?:</label></td><td>';
		echo '<select name="pass_through" id="pass_through">';
		echo '<option value="1">Yes</option>';
		echo '<option value="2" selected><b>No</b></option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Store sent files (minutes, 0=dont store, -1=store forever)' . '</td>';
		echo '<td><input type="text" name="ret_period" value ="' . $row["ret_period"] . '" /></td></tr>';
		echo '<tr><td>' . '<label for="active">Active?:</label></td><td>';
		echo '<select name="active" id="active" default=1>';
		echo '<option value="1"><b>Yes</b></option>';
		echo '<option value="2">No</option>';
		echo '</select></td></tr>';
		echo '</table>';
		echo '<br><div class="btn-group">';
		if($_GET['rec'] == "-1") {
			echo '<button type="submit" id="btnAdd" name="btnAdd">Add</button>';
		} else {
			echo '<button type="submit" id="btnUpdate" name="btnUpdate">Update</button>';
		}
		echo '<button type="submit" id="btnReset" name="btnReset">Clear</button>';
		echo '<button type="submit" id="btnCancel" name="btnCancel">Cancel</button>';
		echo '<input type="button" onClick="jsDelete()" id="btnDelete" name="btnDelete" value=" Delete" size="3">';
		echo '<div id="btnDelete2" class="modal">';
  		echo '<!-- Modal content -->';
  		echo '<div class="modal-content">';
    	echo '<span class="close">&times;</span>';
    	echo '<p>Would you like to delete all rules and destiantions too?</p>';
    	echo '<button type="submit" id="btnDeleteRY" name="btnDeleteRY">Yes</button>';
		echo '<button type="submit" id="btnDeleteRN" name="btnDeleteRN">No</button>';
  		echo '</div>';
		echo '</div>';
		echo '</div>';
		echo '</form>';
	} else {
		echo '<form action="setup.php" method="post">';
		echo '<table border="1">';
		echo '<tr><td>' . 'Config Name:</td>';
		echo '<td><input type="text" name="conf_name" value="Default" /></td></tr>';
		echo '<tr><td>' . 'PRIMAL server' . '</td>';
		echo '<td>' . fServerSelect($conn, '') . '</td></tr>';
		echo '<tr><td>' . '<label for="rec_type">Receiver Type:</label></td><td>';
		echo '<select name="rec_type" id="rec_type">';
		echo fRecTypeOptions("1");
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Port number to listen on (DICOM type only)' . '</td>';
		echo '<td><input type="text" name="rec_port" value="2000"></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for receiver data' . '</td>';
		echo '<td><input type="text" name="rec_dir" value="' . PRIMAL_DATA . '/inbound/"></td></tr>';
		echo '<tr><td>' . 'Absolute directory path + filename for receiver logs' . '</td>';
		echo '<td><input type="text" name="rec_log_full_path" value="/var/log/primal/in.log"></td></tr>';
		echo '<tr><td>' . '<label for="rec_log_level">Log Level:</label></td><td>';
		echo '<select name="rec_log_level" id="rec_log_level">';
		echo '<option value="fatal">fatal</option>';
		echo '<option value="error">error</option>';
		echo '<option value="warn">warn</option>';
		echo '<option value="info">info</option>';
		echo '<option value="debug" selected><b>debug</b></option>';
		echo '<option value="trace">trace</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'AET' . '</td>';
		echo '<td><input type="text" name="rec_aet" value="PRIMAL" /></td></tr>';
		echo '<tr><td>' . 'Time Out (seconds)' . '</td>';
		echo '<td><input type="text" name="rec_time_out" value="30" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for moving data to for processing' . '</td>';
		echo '<td><input type="text" name="proc_dir" value="' . PRIMAL_DATA . '/processing/" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path + filename for processing logs' . '</td>';
		echo '<td><input type="text" name="proc_log_full_path" value="/var/log/primal/process.log" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for moving outging data to' . '</td>';
		echo '<td><input type="text" name="out_dir" value="' . PRIMAL_DATA . '/outbound/" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path + filename for outgoing logs' . '</td>';
		echo '<td><input type="text" name="out_log_full_path" value="/var/log/primal/out.log" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for sent files' . '</td>';
		echo '<td><input type="text" name="sent_dir" value="' . PRIMAL_DATA . '/sent/" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for held files' . '</td>';
		echo '<td><input type="text" name="hold_dir" value="' . PRIMAL_DATA . '/hold/" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for errored files' . '</td>';
		echo '<td><input type="text" name="error_dir" value="' . PRIMAL_DATA . '/error/" /></td></tr>';
		echo '<tr><td>' . '<label for="dupe">Deduplication (WARNING!  This is a CPU hog):</label></td><td>';
		echo '<select name="dupe" id="dupe">';
		echo '<option value="1">Yes</option>';
		echo '<option value="2" selected><b>No</b></option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . '<label for="rec_comp_level">Compression Level (lower is faster):</label></td><td>';
		echo '<select name="rec_comp_level" id="rec_comp_level">';
		echo '<option value="1">1</option>';
		echo '<option value="2">2</option>';
		echo '<option value="3">3</option>';
		echo '<option value="4">4</option>';
		echo '<option value="5">5</option>';
		echo '<option value="6" selected><b>6</b></option>';
		echo '<option value="7">7</option>';
		echo '<option value="8">8</option>';
		echo '<option value="9">9</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . '<label for="pass_through">Use AET of sender?:</label></td><td>';
		echo '<select name="pass_through" id="pass_through">';
		echo '<option value="1">Yes</option>';
		echo '<option value="2" selected><b>No</b></option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Store sent files (minutes, 0=dont store, -1=store forever)' . '</td>';
		echo '<td><input type="text" name="ret_period" value="10800" /></td></tr>';
		echo '<tr><td>' . '<label for="active">Active?:</label></td><td>';
		echo '<select name="active" id="active" default=1>';
		echo '<option value="1">Yes</option>';
		echo '<option value="2" selected>No</option>';
		echo '</select></td></tr>';
		echo '</table>';
		echo '<br><div class="btn-group">';
		echo '<button type="submit" id="btnAdd" name="btnAdd">Add</button>';
		echo '<button type="submit" id="btnReset" name="btnReset">Clear</button>';
		echo '<button type="submit" id="btnCancel" name="btnCancel">Cancel</button>';
		echo '</div>';
		echo '</form>';
	}
} elseif($_GET['action'] == 'Rule') {
	if($_GET['rule'] > '0') {
		$strQuery = "SELECT * FROM conf_proc WHERE conf_proc_id = " . $_GET['rule'] . " limit 1;";
		$result = mysqli_query($conn, $strQuery);
		$row = mysqli_fetch_assoc($result);
		echo '<form action="setup.php" method="post">';
		echo '<input type="hidden" name="conf_rec_id" value ="' . $row["conf_rec_id"] . '" />';
		echo '<input type="hidden" name="conf_proc_id" value ="' . $_GET['rule'] . '" />';
		echo '<input type="hidden" name="proc_result" id="proc_result" value ="' . $row["proc_tag"] . '" />';
		echo '<table border="1">';
		echo '<tr><td>' . 'Rule Name:</td>';
		echo '<td><input type="text" name="proc_name" value="' . htmlspecialchars($row["proc_name"], ENT_QUOTES) . '" /></td></tr>';
		echo '<tr><td>' . '<label for="proc_type">Rule type:</label></td><td>';
		echo '<select name="proc_type" id="proc_type" onchange="jsFunction(this.value);">';
		echo '<option value="tag"';
		if ($row["proc_type"] == "tag") {
			echo ' selected';
		}
		echo '>tag</option>';
		echo '<option value="date"';
		if ($row["proc_type"] == "date") {
			echo ' selected';
		}
		echo '>date</option>';
		echo '<option value="time"';
		if ($row["proc_type"] == "time") {
			echo ' selected';
		}
		echo '>time</option>';
		echo '<option value="datetime"';
		if ($row["proc_type"] == "datetime") {
			echo ' selected';
		}
		echo '>date/time</option>';
		echo '<option value="script"';
		if ($row["proc_type"] == "script") {
			echo ' selected';
		}
		echo '>Script</option>';
		echo '<option value="hl7"';
		if ($row["proc_type"] == "hl7") {
			echo ' selected';
		}
		echo '>HL7</option>';
		echo '<option value="vr"';
		if ($row["proc_type"] == "vr") {
			echo ' selected';
		}
		echo '>VR</option>';
		echo '</select></td></tr>';
		if ($row["proc_type"] == "tag") {
			echo '<tr><td>' . '<span id="heading">Tag ID:</span></td>';
			echo '<td><span id="proc_tag1"><input type="text" name="proc_tag" value="' . htmlspecialchars($row["proc_tag"], ENT_QUOTES) . '"></span></td></tr>';
		} elseif ($row["proc_type"] == "date") {
			echo '<tr><td>' . '<span id="heading">Date:</span></td>';
			echo '<td><span id="proc_tag1"><input type="date" name="proc_tag" value="' . $row["proc_tag"] . '"></span></td></tr>';
		} elseif ($row["proc_type"] == "time") {
			echo '<tr><td>' . '<span id="heading">Time:</span></td>';
			echo '<td><span id="proc_tag1"><input type="time" name="proc_tag" value="' . $row["proc_tag"] . '"></span></td></tr>';
		} elseif ($row["proc_type"] == "datetime") {
			echo '<tr><td>' . '<span id="heading">Date:</span></td>';
			echo '<td><span id="proc_tag1"><input type="date" name="proc_tag" value="' . $row["proc_tag"] . '"></span></td></tr>';
			//echo '<tr><td>' . '<span id="heading">Time:</span></td>';
			//echo '<td><span id="proc_tag1"><input type="text" name="proc_tag"></span></td></tr>';
		} elseif ($row["proc_type"] == "script") {
			echo '<tr><td>' . '<span id="heading">Script:</span></td>';
			echo '<td><span id="proc_tag1"><select name="proc_tag">';
			$strOption2 = str_replace("\\", "", $strOption);
			$strOption2 = str_replace($row['proc_tag'] . "\"", $row['proc_tag'] . "\"" . " selected", $strOption2);
			echo $strOption2;
			echo '</span></td></tr>';
		} elseif ($row["proc_type"] == "hl7") {
			echo '<tr><td>' . '<span id="heading">HL7 Field:</span></td>';
			echo '<td><span id="proc_tag1"><input type="text" name="proc_tag" placeholder="e.g. ORC-1, PID-3.1 or MSG" value="' . htmlspecialchars($row["proc_tag"], ENT_QUOTES) . '"></span></td></tr>';
		} elseif ($row["proc_type"] == "vr") {
			echo '<tr><td>' . '<span id="heading">VR:</span></td>';
			echo '<td><span id="proc_tag1"><input type="text" name="proc_tag" placeholder="e.g. UT" value="' . htmlspecialchars($row["proc_tag"], ENT_QUOTES) . '"></span></td></tr>';
		}
		echo '<tr><td>' . '<label for="proc_operator">Operator Type:</label></td><td>';
		echo '<select name="proc_operator" id="proc_operator">';
		echo fOperatorOptions($row['proc_operator']);
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Rule Condition (<a href="setup_test.php?action=Rule&rec=' . $_GET['rec'] . '&rule=' . $_GET['rule'] . '">test</a>):</td>';
		echo '<td><input type="text" name="proc_cond" value="' . htmlspecialchars($row["proc_cond"], ENT_QUOTES) . '" /></td></tr>';
		echo $strRulesNote;
		echo '<tr><td>' . '<label for="proc_action">Action Type:</label></td><td>';
		echo '<select name="proc_action" id="proc_action" onchange="fActionHint();">';
		echo '<option value="1"';
		if($row["proc_action"] == 1) {
			echo ' selected';
		}
		echo '>Pass</option>';
		echo '<option value="2"';
		if($row["proc_action"] == 2) {
			echo ' selected';
		}
		echo '>Drop</option>';
		echo '<option value="3"';
		if($row["proc_action"] == 3) {
			echo ' selected';
		}
		echo '>Stop</option>';
		echo '<option value="4"';
		if($row["proc_action"] == 4) {
			echo ' selected';
		}
		echo '>Error</option>';
		echo '<option value="5"';
		if($row["proc_action"] == 5) {
			echo ' selected';
		}
		echo '>Send</option>';
		echo '<option value="6"';
		if($row["proc_action"] == 6) {
			echo ' selected';
		}
		echo '>Jump</option>';
		echo '<option value="7"';
		if($row["proc_action"] == 7) {
			echo ' selected';
		}
		echo '>Modify</option>';
		echo '<option value="8"';
		if($row["proc_action"] == 8) {
			echo ' selected';
		}
		echo '>SR-&gt;SC</option>';
		echo '<option value="9"';
		if($row["proc_action"] == 9) {
			echo ' selected';
		}
		echo '>Anonymize</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Action Value:</td>';
		echo '<td><input type="text" name="proc_action_value" id="proc_action_value" value="' . htmlspecialchars($row["proc_action_value"], ENT_QUOTES) . '" /></td></tr>';
		echo $strActionHint;
		echo '<tr><td>' . 'Order:</td>';
		echo '<td><input type="text" name="proc_order" value ="' . $row["proc_order"] . '" /></td></tr>';
		echo '<tr><td>' . 'Destination (0 for all):</td>';
		echo '<td><input type="text" name="proc_dest" value ="' . $row["proc_dest"] . '" /></td></tr>';
		echo '<tr><td>' . '<label for="active">Active?:</label></td><td>';
		//prim_server runs a rule only when active = 1.
		echo '<select name="proc_active" id="proc_active" default=1>';
		echo '<option value="0"';
		if($row["active"] != 1) {
			echo ' selected';
		}
		echo '>No</option>';
		echo '<option value="1"';
		if($row["active"] == 1) {
			echo ' selected';
		}
		echo '>Yes</option>';
		echo '</select></td></tr>';
		echo '</table>';
		echo '<br><div class="btn-group">';
		echo '<button type="submit" id="btnUpdateR" name="btnUpdateR">Update</button>';
		echo '<button type="submit" id="btnReset" name="btnReset">Clear</button>';
		echo '<button type="submit" id="btnCancel" name="btnCancel">Cancel</button>';
		echo '<button type="submit" id="btnDeleteR" name="btnDeleteR">Delete</button>';
		echo '</div>';
		echo '</form>';
} else {
		echo '<form action="setup.php" method="post">';
		echo '<input type="hidden" name="conf_rec_id" value ="' . $_GET["rec"] . '" />';
		echo '<input type="hidden" name="conf_proc_id" value ="0" />';
		echo '<input type="hidden" name="proc_result" id="proc_result" value ="tag" />';
		echo '<table border="1">';
		echo '<tr><td>' . 'Rule Name:</td>';
		echo '<td><input type="text" name="proc_name" value="default" /></td></tr>';
		echo '<tr><td>' . '<label for="proc_type">Rule type:</label></td><td>';
		echo '<select name="proc_type" id="proc_type" onchange="jsFunction(this.value);">';
		echo '<option value="tag" selected>tag</option>';
		echo '<option value="date">date</option>';
		echo '<option value="time">time</option>';
		echo '<option value="datetime">date/time</option>';
		echo '<option value="script">Script</option>';
		echo '<option value="hl7">HL7</option>';
		echo '<option value="vr">VR</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . '<span id="heading">Tag ID:</span></td>';
		echo '<td><span id="proc_tag1"><input type="text" name="proc_tag"></span></td></tr>';
		echo '<tr><td>' . '<label for="proc_operator">Operator Type:</label></td><td>';
		echo '<select name="proc_operator" id="proc_operator">';
		echo fOperatorOptions('regex');
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Rule Condition:</td>';
		echo '<td><input type="text" name="proc_cond" /></td></tr>';
		echo $strRulesNote;
		echo '<tr><td>' . '<label for="proc_action">Action Type:</label></td><td>';
		echo '<select name="proc_action" id="proc_action" onchange="fActionHint();">';
		echo '<option value="1">Pass</option>';
		echo '<option value="2">Drop</option>';
		echo '<option value="3">Stop</option>';
		echo '<option value="4">Error</option>';
		echo '<option value="5">Send</option>';
		echo '<option value="6">Jump</option>';
		echo '<option value="7">Modify</option>';
		echo '<option value="8">SR-&gt;SC</option>';
		echo '<option value="9">Anonymize</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Action Value:</td>';
		echo '<td><input type="text" name="proc_action_value" id="proc_action_value" /></td></tr>';
		echo $strActionHint;
		echo '<tr><td>' . 'Order:</td>';
		echo '<td><input type="text" name="proc_order" value="1" /></td></tr>';
		echo '<tr><td>' . 'Destination (0 for all):</td>';
		echo '<td><input type="text" name="proc_dest" value="0" /></td></tr>';
		echo '<tr><td>' . '<label for="active">Active?:</label></td><td>';
		echo '<select name="proc_active" id="proc_active" default=1>';
		//prim_server runs a rule only when active = 1.
		echo '<option value="1">Yes</option>';
		echo '<option value="0" selected>No</option>';
		echo '</select></td></tr>';
		echo '</table>';
		echo '<br><div class="btn-group">';
		echo '<button type="submit" id="btnAddR" name="btnAddR">Add</button>';
		echo '<button type="submit" id="btnReset" name="btnReset">Clear</button>';
		echo '<button type="submit" id="btnCancel" name="btnCancel">Cancel</button>';
		echo '</div>';
		echo '</form>';
	}
} elseif($_GET['action'] == 'Dest') {
	if($_GET['dest'] > '0') {
		$strQuery = "SELECT * FROM conf_send WHERE conf_send_id = " . $_GET['dest'] . " limit 1;";
		$result = mysqli_query($conn, $strQuery);
		$row = mysqli_fetch_assoc($result);
		echo '<form action="setup.php" method="post">';
		echo '<input type="hidden" name="conf_rec_id" value ="' . $row["conf_rec_id"] . '" />';
		echo '<input type="hidden" name="conf_send_id" value ="' . $_GET['dest'] . '" />';
		echo '<table border="1">';
		echo '<tr><td>' . 'Destination Name:</td>';
		echo '<td><input type="text" name="send_name" value ="' . $row["send_name"] . '" /></td></tr>';
		echo '<tr><td>' . 'Destination Org Code:</td>';
		echo '<td><input type="text" name="send_org" value ="' . $row["send_org"] . '" /></td></tr>';
		echo '<tr><td>' . 'Destination AET:</td>';
		echo '<td><input type="text" name="send_aet" value ="' . $row["send_aet"] . '" /></td></tr>';
		echo '<tr><td>' . 'Destination AEC:</td>';
		echo '<td><input type="text" name="send_aec" value ="' . $row["send_aec"] . '" /></td></tr>';
		echo '<tr><td>' . 'Destination Hostname or IP:</td>';
		echo '<td><input type="text" name="send_hip" value ="' . $row["send_hip"] . '" /></td></tr>';
		echo '<tr><td>' . '<label for="send_type">Send Type:</label></td><td>';
		echo '<select name="send_type" id="send_type">';
		echo '<option value="1"';
		if($row["send_type"] == 1) {
			echo ' selected';
		}
		echo '>DICOM</option>';
		echo '<option value="2"';
		if($row["send_type"] == 2) {
			echo ' selected';
		}
		echo '>SCP</option>';
		echo '<option value="3"';
		if($row["send_type"] == 3) {
			echo ' selected';
		}
		echo '>FTP</option>';
		echo '<option value="4"';
		if($row["send_type"] == 4) {
			echo ' selected';
		}
		echo '>Archive</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Directory Path for Archive:</td>';
		echo '<td><input type="text" name="send_arc_dir" value ="' . $row["send_arc_dir"] . '" /></td></tr>';
		echo '<tr><td>' . 'Encrypt on store? (Archive):</td><td>';
		echo '<select name="send_encrypt" id="send_encrypt">';
		echo '<option value="1"';
		if($row["send_encrypt"] == 1) {
			echo ' selected';
		}
		echo '>Yes</option>';
		echo '<option value="2"';
		if($row["send_encrypt"] == 2) {
			echo ' selected';
		}		
		echo '>No</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Destination Port Number:</td>';
		echo '<td><input type="text" name="send_port" value ="' . $row["send_port"] . '" /></td></tr>';
		echo '<tr><td>' . 'Time Out (in seconds):</td>';
		echo '<td><input type="text" name="send_time_out" value ="' . $row["send_time_out"] . '" /></td></tr>';
		echo '<tr><td>' . '<label for="send_comp_level">Compression Level (lower is faster):</label></td><td>';
		echo '<select name="send_comp_level" id="send_comp_level">';
		echo '<option value="1"';
		if($row["send_comp_level"] == 1) {
			echo ' selected';
		}
		echo '>1</option>';
		echo '<option value="2"';
		if($row["send_comp_level"] == 2) {
			echo ' selected';
		}
		echo '>2</option>';
		echo '<option value="3"';
		if($row["send_comp_level"] == 3) {
			echo ' selected';
		}
		echo '>3</option>';
		echo '<option value="4"';
		if($row["send_comp_level"] == 4) {
			echo ' selected';
		}
		echo '>4</option>';
		echo '<option value="5"';
		if($row["send_comp_level"] == 5) {
			echo ' selected';
		}
		echo '>5</option>';
		echo '<option value="6"';
		if($row["send_comp_level"] == 6) {
			echo ' selected';
		}
		echo '>6</option>';
		echo '<option value="7"';
		if($row["send_comp_level"] == 7) {
			echo ' selected';
		}
		echo '>7</option>';
		echo '<option value="8"';
		if($row["send_comp_level"] == 8) {
			echo ' selected';
		}
		echo '>8</option>';
		echo '<option value="9"';
		if($row["send_comp_level"] == 9) {
			echo ' selected';
		}
		echo '>9</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Number of Retries:</td>';
		echo '<td><input type="text" name="send_retry" value ="' . $row["send_retry"] . '" /></td></tr>';
		echo '<tr><td>' . 'Username:</td>';
		echo '<td><input type="text" name="send_username" value ="' . $row["send_username"] . '" /></td></tr>';
		echo '<tr><td>' . 'Password:</td>';
		echo '<td><input type="text" name="send_password" value ="' . $row["send_password"] . '" /></td></tr>';
		echo '<tr><td>' . '<label for="active">Active?:</label></td><td>';
		echo '<select name="active" id="active" default=1>';
		echo '<option value="1"';
		if($row["active"] == 0) {
			echo ' selected';
		}
		echo '>Yes</option>';
		echo '<option value="2"';
		if($row["active"] == 1) {
			echo ' selected';
		}
		echo '>No</option>';
		echo '</select></td></tr>';
		echo '</table>';
		echo '<br><div class="btn-group">';
		echo '<button type="submit" id="btnUpdateD" name="btnUpdateD">Update</button>';
		echo '<button type="submit" id="btnReset" name="btnReset">Clear</button>';
		echo '<button type="submit" id="btnCancel" name="btnCancel">Cancel</button>';
		echo '<button type="submit" id="btnDeleteD" name="btnDeleteD">Delete</button>';
		echo '</div>';
		echo '</form>';
	} else {
		echo '<form action="setup.php" method="post">';
		echo '<input type="hidden" name="conf_rec_id" value ="' . $_GET["rec"] . '" />';
		echo '<input type="hidden" name="conf_send_id" />';
		echo '<table border="1">';
		echo '<tr><td>' . 'Destination Name:</td>';
		echo '<td><input type="text" name="send_name" value="Default" /></td></tr>';
		echo '<tr><td>' . 'Destination Org Code:</td>';
		echo '<td><input type="text" name="send_org" value="UNK" /></td></tr>';
		echo '<tr><td>' . 'Destination AET:</td>';
		echo '<td><input type="text" name="send_aet" /></td></tr>';
		echo '<tr><td>' . 'Destination AEC:</td>';
		echo '<td><input type="text" name="send_aec" value="PRIMAL" /></td></tr>';
		echo '<tr><td>' . 'Destination Hostname or IP:</td>';
		echo '<td><input type="text" name="send_hip" /></td></tr>';
		echo '<tr><td>' . '<label for="send_type">Send Type:</label></td><td>';
		echo '<select name="send_type" id="send_type">';
		echo '<option value="1" selected>DICOM</option>';
		echo '<option value="2">SCP</option>';
		echo '<option value="3">FTP</option>';
		echo '<option value="4">Archive</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Directory Path for Archive:</td>';
		echo '<td><input type="text" name="send_arc_dir" value="' . PRIMAL_DATA . '/archive/" /></td></tr>';
		echo '<tr><td>' . 'Encrypt on store? (Archive):</td><td>';
		echo '<select name="send_encrypt" id="send_encrypt">';
		echo '<option value="1" selected>Yes</option>';
		echo '<option value="2">No</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Destination Port Number:</td>';
		echo '<td><input type="text" name="send_port" value="104" /></td></tr>';
		echo '<tr><td>' . 'Time Out (in seconds):</td>';
		echo '<td><input type="text" name="send_time_out" value="30" /></td></tr>';
		echo '<tr><td>' . '<label for="send_comp_level">Compression Level (lower is faster):</label></td><td>';
		echo '<select name="send_comp_level" id="send_comp_level">';
		echo '<option value="1">1</option>';
		echo '<option value="2">2</option>';
		echo '<option value="3">3</option>';
		echo '<option value="4">4</option>';
		echo '<option value="5">5</option>';
		echo '<option value="6" selected>6</option>';
		echo '<option value="7">7</option>';
		echo '<option value="8">8</option>';
		echo '<option value="9">9</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Number of Retries:</td>';
		echo '<td><input type="text" name="send_retry" value="3" /></td></tr>';
		echo '<tr><td>' . 'Username:</td>';
		echo '<td><input type="text" name="send_username" /></td></tr>';
		echo '<tr><td>' . 'Password:</td>';
		echo '<td><input type="text" name="send_password" /></td></tr>';
		echo '<tr><td>' . '<label for="active">Active?:</label></td><td>';
		echo '<select name="active" id="active" default=1>';
		echo '<option value="1">Yes</option>';
		echo '<option value="2" selected>No</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Order:</td>';
		echo '<td><input type="text" name="send_order" value="1" /></td></tr>';
		echo '</table>';
		echo '<br><div class="btn-group">';
		echo '<button type="submit" id="btnAddD" name="btnAddD">Add</button>';
		echo '<button type="submit" id="btnReset" name="btnReset">Clear</button>';
		echo '<button type="submit" id="btnCancel" name="btnCancel">Cancel</button>';
		echo '</div>';
		echo '</form>';
	}
} elseif($_GET['action'] == 'E') {
	if(isset($_GET['rec'])) {
		$intRec = $_GET['rec'];
		$strQuery="SELECT * FROM conf_rec WHERE conf_rec_id = " . $intRec . ";";
		$result = mysqli_query($conn, $strQuery);
		$row = mysqli_fetch_assoc($result);

		echo '<form action="setup.php" method="post">';
		echo '<table border="1">';
		echo '<tr><td>' . 'Config Name:</td>';
		echo '<td><input type="text" name="conf_name" value ="' . $row["conf_name"] . '" /></td></tr>';
		echo '<tr><td>' . 'PRIMAL server' . '</td>';
		echo '<td>' . fServerSelect($conn, $row["conf_server"] ?? '') . '</td></tr>';
		echo '<tr><td>' . '<label for="rec_type">Receiver Type:</label></td><td>';
		echo '<select name="rec_type" id="rec_type">';
		echo fRecTypeOptions($row["rec_type"] ?? "1");
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Port number to listen on (DICOM type only)' . '</td>';
		echo '<td><input type="text" name="rec_port" value ="' . $row["rec_port"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for receiver data' . '</td>';
		echo '<td><input type="text" name="rec_dir" value ="' . $row["rec_dir"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for receiver logs' . '</td>';
		echo '<td><input type="text" name="rec_log_full_path" value ="' . $row["rec_log_full_path"] . '" /></td></tr>';
		echo '<tr><td>' . '<label for="rec_log_level">Log Level:</label></td><td>';
		echo '<select name="rec_log_level" id="rec_log_level">';
		echo '<option value="fatal">fatal</option>';
		echo '<option value="error">error</option>';
		echo '<option value="warn">warn</option>';
		echo '<option value="info">info</option>';
		echo '<option value="debug" selected><b>debug</b></option>';
		echo '<option value="trace">trace</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'AET' . '</td>';
		echo '<td><input type="text" name="rec_aet" value ="' . $row["rec_aet"] . '" /></td></tr>';
		echo '<tr><td>' . 'Time Out' . '</td>';
		echo '<td><input type="text" name="rec_time_out" value ="' . $_SESSION["rec_time_out"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for moving data to for processing' . '</td>';
		echo '<td><input type="text" name="proc_dir" value ="' . $row["proc_dir"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for processing logs' . '</td>';
		echo '<td><input type="text" name="proc_log_full_path" value ="' . $row["proc_log_full_path"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for moving outging data to' . '</td>';
		echo '<td><input type="text" name="out_dir" value ="' . $row["out_dir"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for outgoing logs' . '</td>';
		echo '<td><input type="text" name="out_log_full_path" value ="' . $row["out_log_full_path"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for sent files' . '</td>';
		echo '<td><input type="text" name="sent_dir" value ="' . $row["sent_dir"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for held files' . '</td>';
		echo '<td><input type="text" name="hold_dir" value ="' . $row["hold_dir"] . '" /></td></tr>';
		echo '<tr><td>' . 'Absolute directory path for errored files' . '</td>';
		echo '<td><input type="text" name="error_dir" value ="' . $row["error_dir"] . '" /></td></tr>';
		echo '<tr><td>' . '<label for="dupe">Deduplication (WARNING!  This is a CPU hog):</label></td><td>';
		echo '<select name="dupe" id="dupe">';
		echo '<option value="1">Yes</option>';
		echo '<option value="2" selected><b>No</b></option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . '<label for="rec_comp_level">Compression Level (lower is faster):</label></td><td>';
		echo '<select name="rec_comp_level" id="rec_comp_level">';
		echo '<option value="1">1</option>';
		echo '<option value="2">2</option>';
		echo '<option value="3">3</option>';
		echo '<option value="4">4</option>';
		echo '<option value="5">5</option>';
		echo '<option value="6" selected><b>6</b></option>';
		echo '<option value="7">7</option>';
		echo '<option value="8">8</option>';
		echo '<option value="9">9</option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . '<label for="pass_through">Use AET of sender?:</label></td><td>';
		echo '<select name="pass_through" id="pass_through">';
		echo '<option value="1">Yes</option>';
		echo '<option value="2" selected><b>No</b></option>';
		echo '</select></td></tr>';
		echo '<tr><td>' . 'Minutes to store sent files' . '</td>';
		echo '<td><input type="text" name="ret_period" value ="' . $row["ret_period"] . '" /></td></tr>';
		echo '<tr><td>' . '<label for="active">Active?:</label></td><td>';
		echo '<select name="active" id="active" default=1>';
		echo '<option value="1"><b>Yes</b></option>';
		echo '<option value="2">No</option>';
		echo '</select></td></tr>';
		echo '</table>';
		echo '<br><div class="btn-group">';
		echo '<button type="submit" id="btnAdd" name="btnAdd">Add</button>';
		echo '<button type="submit" id="btnReset" name="btnReset">Clear</button>';
		echo '<button type="submit" id="btnCancel" name="btnCancel">Cancel</button>';
		echo '</div>';
		echo '</form>';
	}
}
Display_Footer();
echo '</BODY>';
echo '</HTML>';

//Add a rule (intRuleId 0) or update one, from the rule form's fields.  Text fields are saved exactly as
//typed, through a prepared statement: before, they were put into the SQL as they were, so MariaDB took a
//backslash in a regex as an escape and dropped it (^(DOE)\^(.*) was saved as ^(DOE)^(.*)), and a quote
//broke the save.  Returns '' or the error.
function fSaveRule($conn, $intRuleId, $arrPost) {
	$strName = (string)($arrPost['proc_name'] ?? '');
	$strType = (string)($arrPost['proc_type'] ?? '');
	$strTag = (string)($arrPost['proc_tag'] ?? '');
	$strOperator = (string)($arrPost['proc_operator'] ?? '');
	$strCond = (string)($arrPost['proc_cond'] ?? '');
	$strAction = (string)($arrPost['proc_action'] ?? '');
	$strActionValue = (string)($arrPost['proc_action_value'] ?? '');
	$intOrder = (int)($arrPost['proc_order'] ?? 1);
	$intDest = (int)($arrPost['proc_dest'] ?? 0);
	$intActive = (int)($arrPost['proc_active'] ?? 1);
	if($strType == 'hl7') {
		//HL7 rules (prim_server fApplyHl7Rules): the Tag is a field reference, SEG-F[.C[.S]], SEG or MSG.
		$strTag = strtoupper(trim($strTag));
		if(!preg_match('/^(MSG|[A-Z][A-Z0-9]{2}(-[1-9][0-9]{0,2}(\.[1-9][0-9]{0,2}){0,2})?)$/', $strTag)) {
			return 'The HL7 field "' . $strTag . '" isn\'t a field reference.  Give one such as MSH-9, ORC-1, PID-3.1 or OBR-4.2, a segment name such as PID, or MSG for the whole message.';
		}
	}
	if($strType == 'vr') {
		//VR rules (prim_server fRuleVR): the Tag is a VR; Modify changes it to the Action Value's VR, only to UN
		//or between the free-text VRs, so a value is never cut short.
		$arrVRs = array('AE', 'AS', 'AT', 'CS', 'DA', 'DS', 'DT', 'FD', 'FL', 'IS', 'LO', 'LT', 'OB', 'OD', 'OF', 'OL', 'OV', 'OW', 'PN',
			'SH', 'SL', 'SS', 'ST', 'SV', 'TM', 'UC', 'UI', 'UL', 'UN', 'UR', 'US', 'UT', 'UV');
		$arrText = array('SH', 'LO', 'UC', 'ST', 'LT', 'UT');
		$strTag = strtoupper(trim($strTag));
		if($strTag == 'SQ') {
			return 'A VR rule can\'t look for sequences (SQ).';
		}
		if(!in_array($strTag, $arrVRs, true)) {
			return 'The VR "' . $strTag . '" isn\'t a DICOM VR.  Give its two letters, such as UT.';
		}
		if($strAction == '8') {
			return 'SR->SC can\'t be used with a VR rule; use a tag rule.';
		}
		if($strAction == '7') {
			$strActionValue = strtoupper(trim($strActionValue));
			if(!in_array($strActionValue, $arrVRs, true)) {
				return 'For a VR rule, the Action Value is the VR to change to, such as UN.  "' . $strActionValue . '" isn\'t a DICOM VR.';
			}
			if($strActionValue == $strTag) {
				return 'The VR would stay ' . $strTag . '.';
			}
			if($strActionValue != 'UN' && !(in_array($strTag, $arrText, true) && in_array($strActionValue, $arrText, true))) {
				return $strTag . ' can only be changed to UN' . (in_array($strTag, $arrText, true) ? ', SH, LO, UC, ST, LT or UT' : '')
					. '.  Other changes would mean converting the value.';
			}
		}
	}
	if($strAction == '9' && $strType != 'hl7') {
		//Anonymize (prim_server fParseAnonOptions): only tag rules; the Action Value holds the options.
		if($strType != 'tag') {
			return 'Anonymize works only with tag rules.';
		}
		$strActionValue = strtolower(trim(preg_replace('/[,;\t ]+/', ' ', $strActionValue)));
		foreach($strActionValue == '' ? array() : explode(' ', $strActionValue) as $strWord) {
			if(!preg_match('/^(dates=(blank|keep|shift)|(private|patient)=(keep|remove)|descriptions=(clean|remove))$/', $strWord)) {
				return '"' . $strWord . '" isn\'t an anonymize option.  The Action Value can have dates=blank|keep|shift, patient=keep, descriptions=clean and private=keep, or be empty.';
			}
		}
	}
	$strFields ="proc_name = ?, proc_type = ?, proc_tag = ?, proc_operator = ?, proc_cond = ?, proc_action = ?, "
		. "proc_action_value = ?, proc_order = ?, proc_dest = ?, active = ?";
	try {
		if($intRuleId == 0) {
			$intRec = (int)($arrPost['conf_rec_id'] ?? 0);
			$stmt = mysqli_prepare($conn, "INSERT INTO conf_proc SET " . $strFields . ", conf_rec_id = ?");
			mysqli_stmt_bind_param($stmt, 'sssssssiiii', $strName, $strType, $strTag, $strOperator, $strCond, $strAction,
				$strActionValue, $intOrder, $intDest, $intActive, $intRec);
		} else {
			$stmt = mysqli_prepare($conn, "UPDATE conf_proc SET " . $strFields . " WHERE conf_proc_id = ? LIMIT 1");
			mysqli_stmt_bind_param($stmt, 'sssssssiiii', $strName, $strType, $strTag, $strOperator, $strCond, $strAction,
				$strActionValue, $intOrder, $intDest, $intActive, $intRuleId);
		}
		if(!$stmt || !mysqli_stmt_execute($stmt)) {
			return mysqli_error($conn);
		}
		mysqli_stmt_close($stmt);
	} catch(mysqli_sql_exception $e) {
		return $e->getMessage();
	}
	return '';
}

function fValidateInput($intType, $strUserInput) {
	if($intType == 1) {
		if(!preg_match("/^[a-zA-Z0-9_ \[\]\(\)\-\_\*\^]*$/", $strUserInput)) { // Alpha numeric
			$strErrMsg = "Invalid input:  " . $strUserInput . "<br>";
			return 1;
		} elseif($strUserInput == "!Global!") {
			$strErrMsg = "Invalid input:  " . $strUserInput . ".  !Global! is a reserved name.<br>";
			return 1;
		} else {
			return 0;
		}
	} elseif($intType == 2) {
		if(preg_match("/^((25[0-5]|(2[0-4]|1\d|[1-9]|)\d)\.?\b){4}$/", $strUserInput)) { // IP address
			return 0;
		}
		return 0;
	} elseif($intType == 3) {
		if(!preg_match("/^[a-zA-Z0-9_\-\*\^]*$/", $strUserInput)) { // AET
			echo "Invalid input:  " . $strUserInput . "<br>";
			exit();
		}
	} elseif($intType == 4) { // Port number
		if(!preg_match("/^[0-9]*$/", $strUserInput)) {
			return 1;
		} else {
			if($strUserInput < 1 || $strUserInput > 65535) {
				return 1;
			}
			return 0;
		}
	} elseif($intType == 5) { // Directory
		if(!preg_match("/^[a-zA-Z0-9_\/]*$/", $strUserInput)) {
			return 1;
		} else {
			if(!is_dir($strUserInput)) {
				mkdir($strUserInput, 0777, true);
				if(!is_dir($strUserInput)) {
					return 1;
				} else {
					return 0;
				}
			} else {
				return 0;
			}
		}
	} elseif($intType == 6) { // File
		if(!file_exists($strUserInput)) {
			return 1;
		} else {
			return 0;
		}
	} elseif($intType == 7) {
		if(!is_numeric($strUserInput)) {
			return 1;
		} else {
			if($strUserInput < 1 || $strUserInput > 10) {
				return 1;
			} else {
				return 0;
			}
		}
	} elseif($intType == 8) {
		if(!is_numeric($strUserInput)) {
			return 1;
		} else {
			if($strUserInput < -1 || $strUserInput > 5256000) {
				return 1;
			} else {
				return 0;
			}
		}
	}
}

function pingAddress($ip) {
    $pingresult = exec("/bin/ping -n 3 $ip", $outcome, $status);
    if (0 == $status) {
        $status = "alive";
    } else {
        $status = "dead";
    }
    echo "The IP address, $ip, is  ".$status;
}
?>
