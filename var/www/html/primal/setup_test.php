<?php
	//License GPLv3
	//Version 1.01.07
	//2026-12-23
    //Rule test (setup.php's "test" link: setup_test.php?action=Rule&rec=<receiver>&rule=<rule>).  Shows the
    //rule's type, tag, operator, condition and action value, which can be changed here to try them out.
    //Nothing here is saved: the rule is changed only on setup.php.  The test is run by prim_server -testrule,
    //the same code that processes studies (operator, condition and Modify), with the values on this page.
    //Picking a study from the receiver's sent_dir fills the value to test from the tag on this page.
    session_start();
    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
    require_once('config.php');
    require_once('functions.php');

//Setup's level, like the rest of Setup.
fRequireLevel(PRIMAL_SETUP_LEVEL);

$intRec = (int)($_GET['rec'] ?? 0);
$intRule = (int)($_GET['rule'] ?? 0);
if(isset($_POST['btnBack'])) {
    header("Location: setup.php?action=Rule&rec=" . $intRec . "&rule=" . $intRule);
    exit();
}

function fH($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES);
}

//Rule types and operators as setup.php offers them.  Operators are saved as text; older rules may have a
//number (1-11, setup.php's add form before) or "=" (install.sql), so those are shown as the same operator.
//prim_server reads all of them the same way (fRuleOperator).
$arrTypes = array('tag' => 'tag', 'date' => 'date', 'time' => 'time', 'datetime' => 'date/time', 'script' => 'Script', 'hl7' => 'HL7', 'vr' => 'VR');
$arrOperators = array('>' => '>', '<' => '<', 'equals' => 'equals', '!equals' => '!equals', 'contains' => 'contains',
    '!contains' => '!Contains', 'regex' => 'regex', 'script' => 'script', 'begins' => 'Begins', '!begins' => '!Begins', 'All' => 'All');
$arrOperatorText = array('1' => '>', '2' => '<', '=' => 'equals', '3' => 'equals', '!=' => '!equals', '4' => '!equals', '5' => 'contains',
    '6' => '!contains', '7' => 'regex', '8' => 'script', '9' => 'begins', '10' => '!begins', '11' => 'All', 'all' => 'All');

//The saved rule.
$arrSaved = array('proc_name' => '', 'proc_type' => 'tag', 'proc_tag' => '', 'proc_operator' => '', 'proc_cond' => '', 'proc_action_value' => '');
$result = mysqli_query($conn, "SELECT proc_name, proc_type, proc_tag, proc_operator, proc_cond, proc_action_value FROM conf_proc WHERE conf_proc_id = " . $intRule);
if($result && ($row = mysqli_fetch_assoc($result))) {
    foreach($arrSaved as $strKey => $strValue) {
        $arrSaved[$strKey] = (string)$row[$strKey];
    }
}
$strOperator = $arrSaved['proc_operator'];
if(isset($arrOperatorText[strtolower($strOperator)])) {
    $strOperator = $arrOperatorText[strtolower($strOperator)];
}

//The values shown: the saved rule at first and after Reset, otherwise what was on the page.
$bPosted = ($_SERVER['REQUEST_METHOD'] == 'POST' && !isset($_POST['btnReset']));
$strType = $bPosted ? (string)($_POST['proc_type'] ?? '') : $arrSaved['proc_type'];
$strTag = $bPosted ? (string)($_POST['proc_tag'] ?? '') : $arrSaved['proc_tag'];
$strOperator = $bPosted ? (string)($_POST['proc_operator'] ?? '') : $strOperator;
$strCond = $bPosted ? (string)($_POST['condition_rule'] ?? '') : $arrSaved['proc_cond'];
$strAction = $bPosted ? (string)($_POST['action_condition'] ?? '') : $arrSaved['proc_action_value'];
$strValue = $bPosted ? (string)($_POST['condition_value'] ?? '') : '';
$strPUID = $bPosted ? (string)($_POST['puid'] ?? '') : '';
$strCondResult = '';
$strActionResult = '';
$strMessage = '';
if($strPUID != '') {
    fAuditView('header_view', $strPUID, 'rule test, tag ' . $strTag);
}

//The receiver's sent_dir: the studies to pick a value from.
$dir = '';
$result = mysqli_query($conn, "SELECT sent_dir FROM conf_rec WHERE conf_rec_id = " . $intRec);
if($result && ($row = mysqli_fetch_assoc($result))) {
    $dir = (string)$row['sent_dir'];
}

$strDcmdump = is_executable(PRIMAL_BIN . '/dcmdump') ? PRIMAL_BIN . '/dcmdump' : 'dcmdump';

//The first .dcm file of a study in sent_dir, or '' if there is none.
function fFirstDcm($dir, $strPUID) {
    if($dir == '' || $strPUID == '' || $strPUID != basename($strPUID) || $strPUID[0] == '.' || !is_dir($dir . '/' . $strPUID)) {
        return '';
    }
    $arrFiles = glob($dir . '/' . $strPUID . '/*.dcm');
    sort($arrFiles);
    return empty($arrFiles) ? '' : $arrFiles[0];
}

//The values of top-level elements of a DICOM file, from dcmdump, as "gggg,eeee" => value.  Like prim_server,
//elements inside sequences are left out; several values are joined with \.
function fDcmValues($strDcmdump, $strFile) {
    $arrValues = array();
    $arrOutput = array();
    exec(escapeshellarg($strDcmdump) . ' -q -Un +L ' . escapeshellarg($strFile) . ' 2>/dev/null', $arrOutput);
    foreach($arrOutput as $strLine) {
        if(!preg_match('/^\(([0-9a-f]{4},[0-9a-f]{4})\) [A-Z?]{2} (.*)$/', $strLine, $arrMatch)) {
            continue;
        }
        $strRest = $arrMatch[2];
        if(preg_match('/^\[(.*)\]\s+#/', $strRest, $arrValue)) {
            $strValue = $arrValue[1];
        } elseif(preg_match('/^\(no value available\)/', $strRest)) {
            $strValue = '';
        } elseif(preg_match('/^(.*?)\s+#/', $strRest, $arrValue)) {
            $strValue = $arrValue[1];
        } else {
            $strValue = trim($strRest);
        }
        if(!isset($arrValues[$arrMatch[1]])) {
            $arrValues[$arrMatch[1]] = $strValue;
        }
    }
    return $arrValues;
}

//A rule's tag as prim_server reads it ("gggg,eeee", brackets and spaces allowed), in dcmdump's form, or ''.
function fTagKey($strTag) {
    $strTag = strtolower(str_replace(array('(', ')', ' ', "\t"), '', $strTag));
    if(!preg_match('/^([0-9a-f]{1,4}),([0-9a-f]{1,4})$/', $strTag, $arrMatch)) {
        return '';
    }
    return str_pad($arrMatch[1], 4, '0', STR_PAD_LEFT) . ',' . str_pad($arrMatch[2], 4, '0', STR_PAD_LEFT);
}

//A study picked from the list: its value of the tag on this page becomes the value to test.
if($bPosted && isset($_POST['pick'])) {
    $strPUID = (string)$_POST['pick'];
    $strFile = fFirstDcm($dir, $strPUID);
    $strKey = fTagKey($strTag);
    if($strFile == '') {
        $strMessage = 'Study ' . $strPUID . ' has no .dcm files in ' . $dir . '.';
    } elseif($strKey == '') {
        $strMessage = 'Give a tag (gggg,eeee) to take the value from the study.';
    } else {
        $arrValues = fDcmValues($strDcmdump, $strFile);
        if(isset($arrValues[$strKey])) {
            $strValue = $arrValues[$strKey];
        } else {
            $strMessage = 'Study ' . $strPUID . ' (' . basename($strFile) . ') does not have the tag ' . $strKey . '.';
        }
    }
}

//Test: prim_server -testrule, with the values in its environment (no shell, no quoting).
if($bPosted && isset($_POST['btnTest'])) {
    $arrEnv = array('PATH' => '/usr/bin:/bin', 'PRIMAL_TEST_VALUE' => $strValue, 'PRIMAL_TEST_OPERATOR' => $strOperator, 'PRIMAL_TEST_COND' => $strCond, 'PRIMAL_TEST_ACTION' => $strAction);
    $arrPipes = array();
    $proc = proc_open(array(PRIMAL_BIN . '/prim_server', '-testrule'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $arrPipes, null, $arrEnv);
    if(is_resource($proc)) {
        $strOut = stream_get_contents($arrPipes[1]);
        $strErr = stream_get_contents($arrPipes[2]);
        fclose($arrPipes[1]);
        fclose($arrPipes[2]);
        $intExit = proc_close($proc);
        foreach(explode("\n", $strOut) as $strLine) {
            $arrPart = explode("\t", $strLine, 2);
            if(count($arrPart) == 2 && $arrPart[0] == 'condition') {
                $strCondResult = $arrPart[1];
            } elseif(count($arrPart) == 2 && $arrPart[0] == 'action') {
                $strActionResult = $arrPart[1];
            }
        }
        if($intExit != 0 || ($strCondResult == '' && $strActionResult == '')) {
            $strMessage = 'prim_server -testrule did not give a result (exit ' . $intExit . '): ' . trim($strErr . ' ' . $strOut)
                . '  Is prim_server 4.05.05 or later installed?';
        }
    } else {
        $strMessage = 'Could not run ' . PRIMAL_BIN . '/prim_server.';
    }
}

//The studies in sent_dir (up to 30), with a few tags to tell them apart.
$arrList = array();
if($dir != '' && is_dir($dir)) {
    foreach(new FilesystemIterator($dir) as $fileInfo) {
        if(count($arrList) >= 30) {
            break;
        }
        if(!$fileInfo->isDir()) {
            continue;
        }
        $strFile = fFirstDcm($dir, $fileInfo->getFilename());
        if($strFile == '') {
            continue;
        }
        $arrValues = fDcmValues($strDcmdump, $strFile);
        $arrList[] = array('puid' => $fileInfo->getFilename(), 'accn' => $arrValues['0008,0050'] ?? '', 'patient_name' => $arrValues['0010,0010'] ?? '',
            'study_date' => $arrValues['0008,0020'] ?? '', 'study_time' => $arrValues['0008,0030'] ?? '');
    }
}

//The table cells don't wrap (default.css), so each note spans the row and wraps to the width the fields give
//the table (width 0 keeps the note from widening it).
$strNoteStart = '<tr><td colspan="2" style="white-space:normal; text-align:left"><div style="width:0; min-width:100%"><small>';
$strNoteEnd = '</small></div></td></tr>';
//The notes (functions.php Rule_Notes_HTML), as one link under Rule Condition that opens them in a pop-up (as in
//setup.php).  The pop-up sits inside the test form, so its Close button is type="button" (a nested
//<form method="dialog"> would not work).
$strRulesNote = $strNoteStart . 'Rule conditions and action rules: <a href="#" onclick="document.getElementById(\'rulesNotes\').showModal(); return false;">click here to see</a>'
    . '<dialog id="rulesNotes" style="max-width:40em; font-size:medium; white-space:normal; text-align:left" onclick="if(event.target === this) this.close();">'
    . Rule_Notes_HTML()
    . '<p>The Result under Action Rule is the value a Modify rule would set the tag to.</p>'
    . '<p>Changes made on this page are only for testing: they are not saved.  Change the rule on the setup page to keep them.</p>'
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
<BODY>
EOT;

Display_Header2();
echo "<H2>System Setup</H2>";
echo '<H3><a href="setup_user.php">Setup User</a></H3>';
echo '<H3><a href="setup_db.php">Setup Database</a></H3>';
if((int)($_SESSION['login_sec_level'] ?? 0) >= 254) {
	echo '<H3><a href="overview.php">Server Overview (start, stop and restart)</a></H3>';
}
echo '<H3><a href="setup.php?action=defaults">Modify Default Settings</a></H3>';
echo '<H3>Rule test: ' . fH($arrSaved['proc_name']) . ' (changes here are not saved)</H3>';

echo '<form method="post" action="setup_test.php?action=Rule&rec=' . $intRec . '&rule=' . $intRule . '">';
echo '<input type="hidden" name="puid" value="' . fH($strPUID) . '" />';
echo '<table>';
echo '<tr><td>Rule type:</td><td><select name="proc_type">';
if(!isset($arrTypes[$strType])) {
    echo '<option value="' . fH($strType) . '" selected>' . fH($strType) . '</option>';
}
foreach($arrTypes as $strKey => $strLabel) {
    echo '<option value="' . fH($strKey) . '"' . ($strKey == $strType ? ' selected' : '') . '>' . fH($strLabel) . '</option>';
}
echo '</select></td></tr>';
echo '<tr><td>' . ($strType == 'script' ? 'Script:' : ($strType == 'hl7' ? 'HL7 Field:' : ($strType == 'vr' ? 'VR:' : 'Tag ID:'))) . '</td>';
echo '<td><input type="text" name="proc_tag" value="' . fH($strTag) . '" /></td></tr>';
if($strType == 'hl7') {
    //HL7 rules (prim_server fApplyHl7Rules) run on HL7 receivers' messages; the value to test is what the message has at the field.
    echo $strNoteStart . 'For an HL7 rule, put what the message has at this field (e.g. NW for ORC-1) in the value below.  In a message, the rule matches if any value there (each repetition, each repeated segment) meets the condition.' . $strNoteEnd;
}
if($strType == 'vr') {
    //VR rules (prim_server fRuleVR) have no condition: they match any file with an element of that VR.
    echo $strNoteStart . 'A VR rule has no condition to test: it matches any file that has an element of this VR, anywhere in it.  The Operator and Condition below are not used.' . $strNoteEnd;
}
echo '<tr><td>Operator Type:</td><td><select name="proc_operator">';
if(!isset($arrOperators[$strOperator])) {
    echo '<option value="' . fH($strOperator) . '" selected>' . fH($strOperator == '' ? '(none)' : $strOperator) . '</option>';
}
foreach($arrOperators as $strKey => $strLabel) {
    echo '<option value="' . fH($strKey) . '"' . ((string)$strKey === $strOperator ? ' selected' : '') . '>' . fH($strLabel) . '</option>';
}
echo '</select></td></tr>';
echo '<tr><td>Condition Value to be tested:</td>';
echo '<td><input type="text" name="condition_value" value="' . fH($strValue) . '" /></td></tr>';
if($strPUID != '') {
    echo $strNoteStart . 'From study ' . fH($strPUID) . '.' . $strNoteEnd;
}
echo '<tr><td>Rule Condition:</td>';
echo '<td><input type="text" name="condition_rule" value="' . fH($strCond) . '" /></td></tr>';
echo $strRulesNote;
echo '<tr><td>Result:</td>';
echo '<td><input type="text" name="condition_result" value="' . fH($strCondResult) . '" readonly /></td></tr>';
echo '<tr><td>Action Rule:</td>';
echo '<td><input type="text" name="action_condition" value="' . fH($strAction) . '" /></td></tr>';
echo '<tr><td>Result:</td>';
echo '<td><input type="text" name="action_result" value="' . fH($strActionResult) . '" readonly /></td></tr>';
if($strMessage != '') {
    echo $strNoteStart . '<span style="color:#FF0000">' . fH($strMessage) . '</span>' . $strNoteEnd;
}
echo '<tr><td colspan="2"><input type="submit" name="btnTest" value="Test" /> <input type="submit" name="btnReset" value="Reset" /> <input type="submit" name="btnBack" value="Back" /></td></tr>';
echo '</table>';
echo '<br><br>';

//The studies, as buttons in the same form, so picking one keeps the changes above.
echo '<table>';
echo '<tr><th colspan="5">Using ' . fH($dir) . ' directory: pick a study to test its value of the tag above</th></tr>';
echo '<tr><th>PUID</th><th>Accession Number</th><th>Patient Name</th><th>Study Date</th><th>Study Time</th></tr>';
foreach($arrList as $arrData) {
    echo '<tr>';
    echo '<td><button type="submit" name="pick" value="' . fH($arrData['puid']) . '">' . fH($arrData['puid']) . '</button></td>';
    echo '<td>' . fH($arrData['accn']) . '</td>';
    echo '<td>' . fH($arrData['patient_name']) . '</td>';
    echo '<td>' . fH($arrData['study_date']) . '</td>';
    echo '<td>' . fH($arrData['study_time']) . '</td>';
    echo '</tr>';
}
if(empty($arrList)) {
    echo '<tr><td colspan="5">No studies with .dcm files in this directory.</td></tr>';
}
echo '</table>';
echo '</form>';
echo '</BODY>';
echo '</HTML>';
?>
