<?php
//Version 2.00.00
//2026-12-21
//License GPLv3
//Written by Will Yonker
//The PRIMAL web pages' settings: their database login and the LDAP (AD) settings.  Installed as
///etc/primal/config.php (root:apache, 0640) and kept on upgrade.  The pages read it through their own
//config.php (/usr/share/primal/web/config.php), which connects to the database.  install.bash sets up the
//database login; $DBUser "test" means it isn't set up yet.
    $DBHost = "localhost";
    $DBUser = "test";
    $DBPass = "test";
    $DBName = "test";
    $LDAPHost = "test";
    $LDAPDomain = "test.com";
    $LDAPBaseDN = "DC=test,DC=com";
    $LDAPGroup = "End Users";
    $LDAPDN = "test.com";
    $LDAPShortName = "test";
?>
