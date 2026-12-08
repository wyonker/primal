<?php
	//License GPLv3
	//Version 1.00.06
	//2026-12-08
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

//Rule conditions and the action test are run by prim_server with PCRE2 (Perl-compatible regex), not ECMAScript/std::regex.
//The table cells don't wrap (default.css), so each note spans the row and wraps to the width the fields give
//the table (width 0 keeps the note from widening it).
$strNoteStart = '<tr><td colspan="2" style="white-space:normal; text-align:left"><div style="width:0; min-width:100%"><small>';
$strNoteEnd = '</small></div></td></tr>';
$strRegexNote = $strNoteStart . 'Perl-compatible regex (PCRE2), matched against the tag value only. '
    . 'Case-sensitive; start with (?i) to ignore case. Example: ^DOE matches DOE^JOHN.' . $strNoteEnd;
$strReplaceNote = $strNoteStart . 'PCRE2 replacement: $1 or ${1} inserts a captured group, $0 the whole match, $$ a literal $.' . $strNoteEnd;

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
if($_SERVER['REQUEST_METHOD'] == 'POST') {
    if(isset($_GET['puid'])) {
    
    } else if(isset($_POST['btnTest'])) {
        $strTestConditionValue = $_POST['condition_value'];
        $strTestActionValue = $_POST['action_value'];

        $strQuery = "INSERT INTO config SET conf_value = '$strTestConditionValue', conf_name = 'test_rule_condition' ON DUPLICATE KEY UPDATE conf_value = '$strTestConditionValue';";
        mysqli_query($conn, $strQuery);

        if($strTestConditionValue != "" && $strTestConditionValue != " ") {
            exec("prim_server -tc " . $_GET['rec'], $strTestConditionResult, $status);
        }
    } else if(isset($_POST['btnBack'])) {
        header("Location: setup.php?action=Rule&rec=" . $_GET['rec'] . "&rule=" . $_GET['rule']);
        exit();
    } else if(isset($_POST['btnReset'])) {
        $strTestConditionValue = "";
        $strTestActionValue = "";
    }
}

$strQuery = "SELECT sent_dir FROM conf_rec WHERE conf_rec_id = '" . $_GET['rec'] . "'";
$result = mysqli_query($conn, $strQuery);
$row = mysqli_fetch_assoc($result);
$dir = $row['sent_dir'];

Display_Header2();
echo "<H2>System Setup</H2>";
echo '<H3><a href="setup_user.php">Setup User</a></H3>';
echo '<H3><a href="setup_db.php">Setup Database</a></H3>';
echo '<H3><a href="setup_restart.php">PRIMAL Service (start, stop, restart)</a></H3>';
if($_GET['action'] != 'defaults') {
	echo '<H3><a href="setup.php?action=defaults">Modify Default Settings</a></H3>';
} else {
	echo '<H3><a href="setup.php">Normal</a></H3>';
}
if($_GET['action'] == 'Rule') {
    $subdirectories = [];

    foreach (new FilesystemIterator($dir) as $fileInfo) {
        if ($fileInfo->isDir()) {
            $subdirectories[] = $fileInfo->getFilename();
        }
    }
    // loop through the subdirectories and do dcmdump on the first .dcm file in each subdirectory
    $arrList = [];
    $intLC = 0;
    foreach ($subdirectories as $subdirectory) {
        if($intLC >= 30) {
            break;
        }
        $subdirPath = $dir . '/' . $subdirectory;
        $dcmFiles = glob($subdirPath . '/*.dcm');
        if (!empty($dcmFiles)) {
            $strPUID = $subdirectory;
            //$arrList['puid'] = $subdirectory;
            $firstDcmFile = $dcmFiles[0];
            exec("dcmdump " . escapeshellarg($firstDcmFile), $output, $return_var);
            foreach ($output as $line) {
                if (strpos($line, '(0008,0050)') !== false) {
                    $strAccn = explode('[', $line)[1];
                    $strAccn = explode(']', $strAccn)[0];
                    //$arrList['accn'] = $strAccn;
                    break;
                }
            }
            foreach ($output as $line) {
                if (strpos($line, '(0010,0010)') !== false) {
                    $strPatientName = explode('[', $line)[1];
                    $strPatientName = explode(']', $strPatientName)[0];
                    //$arrList['patient_name'] = $strPatientName;
                    break;
                }
            }
            foreach ($output as $line) {
                if (strpos($line, '(0008,0020)') !== false) {
                    $strStudyDate = explode('[', $line)[1];
                    $strStudyDate = explode(']', $strStudyDate)[0];
                    //$arrList['study_date'] = $strStudyDate;
                    break;
                }
            }
            foreach ($output as $line) {
                if (strpos($line, '(0008,0030)') !== false) {
                    $strStudyTime = explode('[', $line)[1];
                    $strStudyTime = explode(']', $strStudyTime)[0];
                    //$arrList['study_time'] = $strStudyTime;
                    break;
                }
            }
            $arrList[$strPUID]['puid'] = $strPUID;
            $arrList[$strPUID]['accn'] = $strAccn;
            $arrList[$strPUID]['patient_name'] = $strPatientName;
            $arrList[$strPUID]['study_date'] = $strStudyDate;
            $arrList[$strPUID]['study_time'] = $strStudyTime;
            $intLC++;
        }
    }
    $intRule = $_GET['rec'];
    $strQuery = "SELECT * FROM conf_proc WHERE conf_proc_id = '$intRule'";
    $result = mysqli_query($conn, $strQuery);
    $row = mysqli_fetch_assoc($result);
    $strTestConditionRule = $row["proc_cond"];
    $strTestActionCondition = $row["proc_action_value"];

    echo '<form method="post" action="setup_test.php?action=Rule2&rec=' . $intRule . '&rule=' . $_GET['rule'] . '">';
    echo '<table>';
    echo '<tr><td>Condition Value to be tested:</td>';
    echo '<td><input type="text" name="condition_value" value ="' . $strTestConditionValue . '" /></td></tr>';
    echo '<tr><td>' . 'Rule Condition:</td>';
    echo '<td><input type="text" name="condition_rule" value ="' . $strTestConditionRule . '" /></td></tr>';
    echo $strRegexNote;
    echo '<tr><td>Result:</td>';
    echo '<td><input type="text" name="condition_result" value ="' . $strTestConditionResult . '" /></td></tr>';
    echo '<br>';
    echo '<tr><td>' . 'Action Rule:</td>';
    echo '<td><input type="text" name="action_condition" value ="' . $strTestActionCondition . '" /></td></tr>';
    echo $strReplaceNote;
    echo '<tr><td>Result:</td>';
    echo '<td><input type="text" name="action_result" value ="' . $strTestActionResult . '" /></td></tr>';
    echo '<br>';
    echo '<tr><td colspan="2"><input type="submit" name="btnTest" value="Test" /> <input type="submit" name="btnReset" value="Reset" /> <input type="submit" name="btnBack" value="Back" /></td></tr>';
    echo '</table>';
    echo '</form>';
    echo '<br><br>';
    //display strList
    echo '<table>';
    echo '<tr><th>Using ' . $dir . ' directory</th></tr>';
    echo '<tr><th>PUID</th><th>Accession Number</th><th>Patient Name</th><th>Study Date</th><th>Study Time</th></tr>';
    foreach ($arrList as $strPUID => $arrData) {
        echo '<tr>';
        echo '<td><a href="setup_test.php?action=TestDir&rec=' . $intRule . '&rule=' . $_GET['rule'] . '&puid=' . $arrData['puid'] . '">' . $arrData['puid'] . '</a></td>';
        echo '<td>' . $arrData['accn'] . '</td>';
        echo '<td>' . $arrData['patient_name'] . '</td>';
        echo '<td>' . $arrData['study_date'] . '</td>';
        echo '<td>' . $arrData['study_time'] . '</td>';
        echo '</tr>';
    }
}elseif($_GET['action'] == 'TestDir') {

    $intRule = $_GET['rec'];
    $strQuery = "SELECT * FROM conf_proc WHERE conf_proc_id = '$intRule'";
    $result = mysqli_query($conn, $strQuery);
    $row = mysqli_fetch_assoc($result);
    $strTestConditionRule = $row["proc_cond"];
    $strTestActionCondition = $row["proc_action_value"];

    $subdirPath = $dir . '/' . $_GET['puid'];
    $dcmFiles = glob($subdirPath . '/*.dcm');
    $strQuery = "SELECT proc_tag FROM conf_proc WHERE conf_proc_id = '$_GET[rule]'";
    $result = mysqli_query($conn, $strQuery);
    $row = mysqli_fetch_assoc($result);
    $strProcTag = $row["proc_tag"];

    if (!empty($dcmFiles)) {
        $strPUID = $_GET['puid'];
        $firstDcmFile = $dcmFiles[0];
        exec("dcmdump " . escapeshellarg($firstDcmFile), $output, $return_var);
        foreach ($output as $line) {
            if (strpos($line, '(' . $strProcTag . ')') !== false) {
                $strTag = explode('[', $line)[1];
                $strTag = explode(']', $strTag)[0];
                $strTestConditionValue = $strTag;
                break;
            }
        }
    }
    echo '<form method="post" action="setup_test.php?action=Rule2&rec=' . $intRule . '&rule=' . $_GET['rule'] . '">';
    echo '<table>';
    echo '<tr><td>Condition Value to be tested:</td>';
    echo '<td><input type="text" name="condition_value" value ="' . $strTestConditionValue . '" /></td></tr>';
    echo '<tr><td>' . 'Rule Condition:</td>';
    echo '<td><input type="text" name="condition_rule" value ="' . $strTestConditionRule . '" /></td></tr>';
    echo $strRegexNote;
    echo '<tr><td>Result:</td>';
    echo '<td><input type="text" name="condition_result" value ="' . $strTestConditionResult . '" /></td></tr>';
    echo '<br>';
    echo '<tr><td>' . 'Action Rule:</td>';
    echo '<td><input type="text" name="action_condition" value ="' . $strTestActionCondition . '" /></td></tr>';
    echo $strReplaceNote;
    echo '<tr><td>Result:</td>';
    echo '<td><input type="text" name="action_result" value ="' . $strTestActionResult . '" /></td></tr>';
    echo '<br>';
    echo '<tr><td colspan="2"><input type="submit" name="btnTest" value="Test" /> <input type="submit" name="btnReset" value="Reset" /> <input type="submit" name="btnBack" value="Back" /></td></tr>';
    echo '</table>';
    echo '</form>';
    echo '<br><br>';
}elseif($_GET['action'] == 'Rule2') {
    $intRule = $_GET['rec'];
    $strQuery = "SELECT * FROM conf_proc WHERE conf_proc_id = '$intRule'";
    $result = mysqli_query($conn, $strQuery);
    $row = mysqli_fetch_assoc($result);
    $strTestConditionRule = $row["proc_cond"];
    $strTestActionCondition = $row["proc_action_value"];

    $strQuery = "SELECT conf_value FROM config WHERE conf_name = 'test_rule_condition_result'";
    $result = mysqli_query($conn, $strQuery);
    $row = mysqli_fetch_assoc($result);
    $strTestConditionResult = $row["conf_value"];
    $strQuery = "SELECT conf_value FROM config WHERE conf_name = 'test_rule_action_result'";
    $result = mysqli_query($conn, $strQuery);
    $row = mysqli_fetch_assoc($result);
    $strTestActionResult = $row["conf_value"];
    
    echo '<form method="post" action="setup_test.php?action=Rule2&rec=' . $intRule . '">';
    echo '<table>';
    echo '<tr><td>Condition Value to be tested:</td>';
    echo '<td><input type="text" name="condition_value" value ="' . $strTestConditionValue . '" /></td></tr>';
    echo '<tr><td>' . 'Rule Condition:</td>';
    echo '<td><input type="text" name="condition_rule" value ="' . $strTestConditionRule . '" /></td></tr>';
    echo $strRegexNote;
    echo '<tr><td>Result:</td>';
    echo '<td><input type="text" name="condition_result" value ="' . $strTestConditionResult . '" /></td></tr>';
    echo '<br>';
    echo '<tr><td>' . 'Action Rule:</td>';
    echo '<td><input type="text" name="action_condition" value ="' . $strTestActionCondition . '" /></td></tr>';
    echo $strReplaceNote;
    echo '<tr><td>Result:</td>';
    echo '<td><input type="text" name="action_result" value ="' . $strTestActionResult . '" /></td></tr>';
    echo '<br>';
    echo '<tr><td colspan="2"><input type="submit" name="btnTest" value="Test" /><input type="submit" name="btnBack" value="Back" /></td></tr>';
    echo '</table>';
    echo '</form>';
}
?>

