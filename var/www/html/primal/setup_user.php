<?php
    //License GPLv3
    //Copyright (C) 2010 Will Yonker <
    //version 1.01.00
    //2026-12-18
    //Setup User: the users, searchable (* is a wildcard) and sortable.  Security level 250 and up, like the
    //rest of Setup; users above your own level aren't listed.

    session_start();
    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
    require_once('config.php');
    require_once('functions.php');
    $intRowsPerPage = 30;

fRequireLevel(PRIMAL_SETUP_LEVEL);
if (isset($_SESSION['obj']) || isset($_SESSION['obj1']))
{
    unset($_SESSION['obj']);
    unset($_SESSION['obj1']);
}
function fSuH($strValue) {
	return htmlspecialchars((string)$strValue, ENT_QUOTES);
}
//The search boxes: session key => column.
$arrSearch = array('rseclevel' => 'login_sec_level', 'ruserid' => 'loginid', 'rfullname' => 'username');
if($_SERVER['REQUEST_METHOD'] == 'POST') {
    if(isset($_POST['btnAdd'])) {
        header("Location: add_user.php");
        exit();
    }
    if(isset($_POST['btnReset'])) {
        foreach($arrSearch as $strKey => $strCol) {
            unset($_SESSION[$strKey]);
        }
        header("Location: setup_user.php");
        exit();
    }
    if(isset($_POST['btnQuery'])) {
        foreach($arrSearch as $strKey => $strCol) {
            $strValue = trim((string)($_POST[$strKey] ?? ''));
            if($strValue == '') {
                unset($_SESSION[$strKey]);
            } else {
                $_SESSION[$strKey] = $strValue;
            }
        }
    }
}
//The search, as query parameters: * matches anything; without one the value must match exactly.
$arrWhere = array();
$strTypes = '';
$arrParams = array();
foreach($arrSearch as $strKey => $strCol) {
    if(isset($_SESSION[$strKey]) && $_SESSION[$strKey] !== '') {
        $strValue = (string)$_SESSION[$strKey];
        if(strpos($strValue, '*') === false) {
            $arrWhere[] = $strCol . ' = ?';
        } else {
            $arrWhere[] = 'CAST(' . $strCol . ' AS CHAR) LIKE ?';
            $strValue = str_replace('*', '%', addcslashes($strValue, '%_\\'));
        }
        $strTypes .= 's';
        $arrParams[] = $strValue;
    }
}
$strWhere = count($arrWhere) ? ' WHERE ' . implode(' AND ', $arrWhere) : '';
//Rows of a query with the search's parameters.
function fSuRows($strQuery, $strTypes, $arrParams) {
    global $conn;
    $stmt = $conn->prepare($strQuery);
    if($strTypes != '') {
        $stmt->bind_param($strTypes, ...$arrParams);
    }
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

$arrCount = fSuRows('SELECT COUNT(*) AS count FROM user' . $strWhere, $strTypes, $arrParams);
$intTotalNumRows = (int)$arrCount[0]['count'];
$intTotalPages = max(1, (int)ceil($intTotalNumRows / $intRowsPerPage));
$intCurPage = (isset($_GET['page']) && ctype_digit((string)$_GET['page'])) ? (int)$_GET['page'] : 1;
$intCurPage = max(1, min($intCurPage, $intTotalPages));
$intOffset = ($intCurPage - 1) * $intRowsPerPage;

//Sort: r0 security level, r1 login ID, r2 name; a or d.
$arrSort = array('r0' => 'login_sec_level', 'r1' => 'loginid', 'r2' => 'username');
$strOrder = 'loginid ASC';
$strSortArg = '';
foreach($arrSort as $strArg => $strCol) {
    if(isset($_GET[$strArg]) && ($_GET[$strArg] == 'a' || $_GET[$strArg] == 'd')) {
        $strOrder = $strCol . ($_GET[$strArg] == 'a' ? ' ASC' : ' DESC');
        $strSortArg = '&' . $strArg . '=' . $_GET[$strArg];
        break;
    }
}
$users = fSuRows('SELECT loginid, login_sec_level, username, active, ad_user FROM user' . $strWhere
    . ' ORDER BY ' . $strOrder . ' LIMIT ' . (int)$intOffset . ', ' . (int)$intRowsPerPage, $strTypes, $arrParams);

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
echo "<H2>User Management</H2>";
echo "<H3><a href=\"/primal/setup.php\">Setup</a></H3>";
echo '<br><br>';
echo '<form action="setup_user.php" method="post">';
echo '<table border="1">';
echo '<thead>';
echo '<tr>';
$arrTitles = array('r0' => array('rseclevel', 'Security Level'), 'r1' => array('ruserid', 'User ID'), 'r2' => array('rfullname', 'Full Name'));
foreach($arrTitles as $strArg => $arrTitle) {
    echo '<th><input type="text" name="' . $arrTitle[0] . '" value="' . fSuH($_SESSION[$arrTitle[0]] ?? '') . '" /><BR>';
    $strNow = $_GET[$strArg] ?? '';
    $strNext = ($strNow == '') ? '&' . $strArg . '=a' : (($strNow == 'a') ? '&' . $strArg . '=d' : '');
    $strArrow = ($strNow == 'a') ? ' &#8593;' : (($strNow == 'd') ? ' &#8595;' : '');
    echo '<a href="setup_user.php?page=' . $intCurPage . $strNext . '">' . $arrTitle[1] . $strArrow . '</a></th>';
}
echo '<th>Active</th>';
echo '<th>AD User</th>';
echo '</tr>';
echo '</thead>';
echo '<tbody>';
foreach($users as $u) {
    if((int)$u['login_sec_level'] <= (int)$_SESSION['login_sec_level']) {
        $strLink = 'update_user.php?e=' . urlencode($u['loginid']);
        echo '<tr>';
        echo '<td>' . fSuH($u['login_sec_level']) . '</td>';
        echo '<td><a href="' . fSuH($strLink) . '">' . fSuH($u['loginid']) . '</a></td>';
        echo '<td><a href="' . fSuH($strLink) . '">' . fSuH($u['username']) . '</a></td>';
        echo '<td>' . fSuH($u['active']) . '</td>';
        echo '<td>' . (($u['ad_user'] ?? 0) == 1 ? 'Yes' : 'No') . '</td>';
        echo '</tr>';
    }
}
echo "</tbody>";
echo '</table>';
echo '<button type="submit" id="btnQuery" name="btnQuery">Query</button>';
echo '<button type="submit" id="btnReset" name="btnReset">Clear</button>';
echo '<button type="submit" id="btnAdd" name="btnAdd">Add User</button>';
echo '</form><br>';
echo "<BR>";

$range = 3;
$strSortArg = fSuH($strSortArg);
if ($intCurPage > 1) {
    echo " <a href='setup_user.php?page=1$strSortArg'><<</a> ";
    $intPrevPage = $intCurPage - 1;
    echo " <a href='setup_user.php?page=$intPrevPage$strSortArg'><</a> ";
}
for ($x = ($intCurPage - $range); $x < (($intCurPage + $range) + 1); $x++) {
    if (($x > 0) && ($x <= $intTotalPages)) {
       if ($x == $intCurPage) {
          echo " [<b>$x of $intTotalPages</b>] ";
       } else {
          echo " <a href='setup_user.php?page=$x$strSortArg'>$x</a> ";
       }
    }
}
if ($intCurPage != $intTotalPages) {
    $intNextPage = $intCurPage + 1;
    echo " <a href='setup_user.php?page=$intNextPage$strSortArg'>></a> ";
    echo " <a href='setup_user.php?page=$intTotalPages$strSortArg'>>></a> ";
}
Display_Footer();
echo '</BODY>';
echo '</HTML>';
