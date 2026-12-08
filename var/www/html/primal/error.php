<?php
	//License GPLv3
    //Version 1.01.00
    //2026-12-08
    //Written by Will Yonker
    
    session_start();
    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
	date_default_timezone_set('America/New_York');
if($_SERVER['REQUEST_METHOD'] === 'POST') {
    $strConfig = file_get_contents('config.php');
    if((isset($_POST['DBHost'])) && (trim($_POST['DBHost']) != "") && (trim($_POST['DBHost']) != " ")) {
        $DBHost = $_POST['DBHost'];
    } else {
        $strError = "DBHost is required.";
    }
    if((isset($_POST['DBUser'])) && (trim($_POST['DBUser']) != "") && (trim($_POST['DBUser']) != " ")) {
        $DBUser = $_POST['DBUser'];
    } else {
        $strError = "DBUser is required.";
    }
    if((isset($_POST['DBPass'])) && (trim($_POST['DBPass']) != "") && (trim($_POST['DBPass']) != " ")) {
        $DBPass = $_POST['DBPass'];
    } else {
        $strError = "DBPass is required.";
    }
    if((isset($_POST['DBName'])) && (trim($_POST['DBName']) != "") && (trim($_POST['DBName']) != " ")) {
        $DBName = $_POST['DBName'];
    } else {
        $strError = "DBName is required.";
    }
    if((isset($_POST['LDAPHost'])) && (trim($_POST['LDAPHost']) != "") && (trim($_POST['LDAPHost']) != " ")) {
        $LDAPHost = $_POST['LDAPHost'];
    } else {
        $LDAPHost = " ";
    }
    if((isset($_POST['LDAPDomain'])) && (trim($_POST['LDAPDomain']) != "") && (trim($_POST['LDAPDomain']) != " ")) {
        $LDAPDomain = $_POST['LDAPDomain'];
    } else {
        $LDAPDomain = " ";
    }
    if((isset($_POST['LDAPBaseDN'])) && (trim($_POST['LDAPBaseDN']) != "") && (trim($_POST['LDAPBaseDN']) != " ")) {
        $LDAPBaseDN = $_POST['LDAPBaseDN'];
    } else {
        $LDAPBaseDN = " ";
    }
    if((isset($_POST['LDAPGroup'])) && (trim($_POST['LDAPGroup']) != "") && (trim($_POST['LDAPGroup']) != " ")) {
        $LDAPGroup = $_POST['LDAPGroup'];
    } else {
        $LDAPGroup = " ";
    }
    if((isset($_POST['LDAPDN'])) && (trim($_POST['LDAPDN']) != "") && (trim($_POST['LDAPDN']) != " ")) {
        $LDAPDN = $_POST['LDAPDN'];
    } else {
        $LDAPDN = " ";
    }

    //Update config.php with new values
    $strConfig = preg_replace("/\\\$DBHost = \".*\";/", "\$DBHost = \"$DBHost\";", $strConfig);
    $strConfig = preg_replace("/\\\$DBUser = \".*\";/", "\$DBUser = \"$DBUser\";", $strConfig);
    $strConfig = preg_replace("/\\\$DBPass = \".*\";/", "\$DBPass = \"$DBPass\";", $strConfig);
    $strConfig = preg_replace("/\\\$DBName = \".*\";/", "\$DBName = \"$DBName\";", $strConfig);
    $strConfig = preg_replace("/\\\$LDAPHost = \".*\";/", "\$LDAPHost = \"$LDAPHost\";", $strConfig);
    $strConfig = preg_replace("/\\\$LDAPDomain = \".*\";/", "\$LDAPDomain = \"$LDAPDomain\";", $strConfig);
    $strConfig = preg_replace("/\\\$LDAPBaseDN = \".*\";/", "\$LDAPBaseDN = \"$LDAPBaseDN\";", $strConfig);
    $strConfig = preg_replace("/\\\$LDAPGroup = \".*\";/", "\$LDAPGroup = \"$LDAPGroup\";", $strConfig);
    $strConfig = preg_replace("/\\\$LDAPDN = \".*\";/", "\$LDAPDN = \"$LDAPDN\";", $strConfig);
    file_put_contents('config.php', $strConfig);

    //Redirect back to login page after updating config
    header('Location: login.php');
    exit;
}
echo '<HTML>';
echo '<!DOCTYPE html>';
echo '<HEAD>';
echo '	<TITLE>PRIMAL Web Interface</TITLE>';
echo '	<!-- Written by Will Yonker-->';
echo '    <link rel="stylesheet" href="default.css">';
echo '</HEAD>';
if(isset ($_GET['a'])) {
    $intAction = $_GET['a'];
    if($intAction == 1) {
        //User wants to rewrite config.php
        echo '<BODY>';
        echo '<H1>PRIMAL Web Interface</H1>';
        echo '<BR>';
        $strConfig = file_get_contents('config.php');
        $DBHost = get_config_value($strConfig, 'DBHost');
        $DBUser = get_config_value($strConfig, 'DBUser');
        $DBPass = get_config_value($strConfig, 'DBPass');
        $DBName = get_config_value($strConfig, 'DBName');
        $LDAPHost = get_config_value($strConfig, 'LDAPHost');
        $LDAPDomain = get_config_value($strConfig, 'LDAPDomain');
        $LDAPBaseDN = get_config_value($strConfig, 'LDAPBaseDN');
        $LDAPGroup = get_config_value($strConfig, 'LDAPGroup');
        $LDAPDN = get_config_value($strConfig, 'LDAPDN');
        echo '<BODY>';
        echo '<H1>PRIMAL Web Interface</H1>';
        echo '<BR>';
        echo '<form name="form1" method="post" action="error.php">';
        echo '<table>';
        echo '<tr><td>Database Host:</td><td><input type="text" name="DBHost" value="' . htmlspecialchars($DBHost) . '"></td></tr>';
        echo '<tr><td>Database User:</td><td><input type="text" name="DBUser" value="' . htmlspecialchars($DBUser) . '"></td></tr>';
        echo '<tr><td>Database Pass (no special characters):</td><td><input type="password" name="DBPass" value="' . htmlspecialchars($DBPass) . '"></td></tr>';
        echo '<tr><td>Database Name:</td><td><input type="text" name="DBName" value="' . htmlspecialchars($DBName) . '"></td></tr>';
        echo '<tr><td>LDAP Host:</td><td><input type="text" name="LDAPHost" value="' . htmlspecialchars($LDAPHost) . '"></td></tr>';
        echo '<tr><td>LDAP Domain:</td><td><input type="text" name="LDAPDomain" value="' . htmlspecialchars($LDAPDomain) . '"></td></tr>';
        echo '<tr><td>LDAP Base DN:</td><td><input type="text" name="LDAPBaseDN" value="' . htmlspecialchars($LDAPBaseDN) . '"></td></tr>';
        echo '<tr><td>LDAP Group:</td><td><input type="text" name="LDAPGroup" value="' . htmlspecialchars($LDAPGroup) . '"></td></tr>';
        echo '<tr><td>LDAP DN:</td><td><input type="text" name="LDAPDN" value="' . htmlspecialchars($LDAPDN) . '"></td></tr>';
        echo '</table> <br>';
        echo '<input type="submit" value="Submit">';
        echo '&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;';
        echo '<input type="reset" value="Clear" /><br><br>';
        echo '<br>';
        echo '</form>';

        echo '</BODY>';
        echo '</HTML>';
    }
} elseif(isset($_GET['e'])) {
    $intError = $_GET['e'];
    if($intError == 1) {
        $strConfig = file_get_contents('config.php');
        $DBHost = get_config_value($strConfig, 'DBHost');
        $DBUser = get_config_value($strConfig, 'DBUser');
        $DBPass = get_config_value($strConfig, 'DBPass');
        $DBName = get_config_value($strConfig, 'DBName');
        $LDAPHost = get_config_value($strConfig, 'LDAPHost');
        $LDAPDomain = get_config_value($strConfig, 'LDAPDomain');
        $LDAPBaseDN = get_config_value($strConfig, 'LDAPBaseDN');
        $LDAPGroup = get_config_value($strConfig, 'LDAPGroup');
        $LDAPDN = get_config_value($strConfig, 'LDAPDN');
        echo '<BODY>';
        echo '<H1>PRIMAL Web Interface</H1>';
        echo '<BR>';
        echo '<h2>ERROR:  Unable to connect to the database using the current configuration values.  Please update the configuration values <a href="newsetup.php">here</a> and try again.';
        echo 'Or update the database values from the command line and try again <a href="index.php">here</a>.</h2>';
        echo '</BODY>';
        echo '</HTML>';
        exit();
    } elseif($intError == 2 || $intError == 4) {
        //The database's layout (DBVER) is not the one these pages are written for (functions.php Check_DB_Version).
        $strHave = isset($_GET['d']) ? htmlspecialchars($_GET['d']) : '';
        $strWant = isset($_GET['c']) ? htmlspecialchars($_GET['c']) : '';
        echo '<BODY>';
        echo '<H1>PRIMAL Web Interface</H1>';
        echo '<BR>';
        if($intError == 4) {
            echo '<h2>The database has no version (DBVER), so it is older than these pages.</h2>';
        } elseif(ctype_digit((string)($_GET['d'] ?? '')) && ctype_digit((string)($_GET['c'] ?? '')) && (int)$_GET['d'] > (int)$_GET['c']) {
            echo '<h2>The database is version ' . $strHave . ', newer than these pages (version ' . $strWant . ').</h2>';
            echo '<h3>Install the same PRIMAL version on this web server as on the server that upgraded the database.</h3>';
            echo '</BODY>';
            echo '</HTML>';
            exit();
        } else {
            echo '<h2>The database is version ' . $strHave . '; these pages need version ' . $strWant . '.</h2>';
        }
        echo '<h3>To upgrade it, run this as root on the PRIMAL server.  It changes only what is needed, keeps all the data, and backs up the databases first:</h3>';
        echo '<pre>/opt/primal/bin/primal_db upgrade</pre>';
        echo '<h3>Then <a href="index.php">try again</a>.</h3>';
        echo '</BODY>';
        echo '</HTML>';
        exit();
    }
}

function get_config_value($strConfig, $strKey) {
    preg_match("/\\\$$strKey = \"(.*)\";/", $strConfig, $matches);
    if(count($matches) > 1) {
        return $matches[1];
    } else {
        return "";
    }
}

?>