<?php
	//License GPLv3
    //Version 1.02.00
    //2026-12-08
    //Written by Will Yonker
    
    session_start();
    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
	date_default_timezone_set('America/New_York');
    //The web pages do not write config.php: install.bash sets up its database login.
echo '<!DOCTYPE html>';
echo '<HTML>';
echo '<HEAD>';
echo '	<TITLE>PRIMAL Web Interface</TITLE>';
echo '	<!-- Written by Will Yonker-->';
echo '    <link rel="stylesheet" href="default.css">';
echo '</HEAD>';
if(isset($_GET['e'])) {
    $intError = $_GET['e'];
    if($intError == 1) {
        echo '<BODY>';
        echo '<H1>PRIMAL Web Interface</H1>';
        echo '<BR>';
        echo '<h2>ERROR:  Unable to connect to the database with the login in config.php.</h2>';
        echo '<h3>To fix the login, run install.bash as root on the PRIMAL server, from the PRIMAL source folder.  It keeps what works and gives the login in config.php access, or sets one up:</h3>';
        echo '<pre>sudo ./install.bash</pre>';
        echo '<h3>Or fix $DBUser, $DBPass and $DBName in ' . htmlspecialchars(__DIR__) . '/config.php by hand.  Also check that MariaDB is running and the login is not locked.  Then <a href="index.php">try again</a>.</h3>';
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
echo '<BODY>';
echo '<H1>PRIMAL Web Interface</H1>';
echo '<h3><a href="index.php">Back to PRIMAL</a></h3>';
echo '</BODY>';
echo '</HTML>';
?>
