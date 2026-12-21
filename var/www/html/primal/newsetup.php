<?php
	//License GPLv3
    //Version 1.11.01
    //2026-12-21
    //Written by Will Yonker
    //config.php sends here while it still has the packaged placeholder login (test).  The web pages do not
    //write config.php: install.bash sets up its database login, a login of its own apart from
    //prim_server's (see packaging/rpm/README.rpm for doing it by hand).

    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
    echo '<!DOCTYPE html>';
    echo '<HTML>';
    echo '<HEAD>';
    echo '	<TITLE>PRIMAL Web Interface</TITLE>';
    echo '	<!-- Written by Will Yonker-->';
    echo '    <link rel="stylesheet" href="default.css">';
    echo '</HEAD>';
    echo '<BODY>';
    echo '   <H1>PRIMAL Web Interface</H1>';
    echo '   <H2>Not set up yet</H2>';
    echo '   <p>The web pages have no database login yet.  To set one up, run install.bash as root on the PRIMAL server, from the PRIMAL source folder:</p>';
    echo '   <pre>sudo ./install.bash</pre>';
    echo '   <p>It keeps what already works and sets up only what is missing, including a database login for the web pages in /etc/primal/config.php.</p>';
    echo '   <p>Without install.bash (packages installed by hand), create a database login with SELECT, INSERT, UPDATE and DELETE on the primal database, and put it in /etc/primal/config.php ($DBUser, $DBPass, $DBName = "primal").  See README.rpm.</p>';
    echo '   <p>The LDAP settings are also in /etc/primal/config.php.</p>';
    echo '   <p>Then <a href="index.php">try again</a>.</p>';
    echo '</BODY>';
    echo '</HTML>';
?>
