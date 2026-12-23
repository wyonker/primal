<?php
//Version 2.01.01
//2026-12-23
//License GPLv3
//Written by Will Yonker
//The PRIMAL web pages' settings: their database login and the LDAP (AD) settings.  Installed as
///etc/primal/config.php (root:apache, 0640) and kept on upgrade.  The pages read it through their own
//config.php (/usr/share/primal/web/config.php), which connects to the database.  primal_setup sets up the
//database login; $DBUser "test" means it isn't set up yet.
    $DBHost = "localhost";
    $DBUser = "test";
    $DBPass = "test";
    $DBName = "test";
    //AD logins (the AD box on the login page) use LDAPS, port 636, and check the server's certificate.
    //  $LDAPServer  the domain controller's name, as in its certificate, such as "dc1.example.com" (several: with
    //               spaces between them, tried in order; another port: "dc1.example.com:3269").  Empty: $LDAPDomain.
    //  $LDAPCACert  the CA certificate (PEM file) that signed it, when this server doesn't trust that CA already.
    //After changing $LDAPCACert: systemctl restart php-fpm
    $LDAPServer = "";
    $LDAPCACert = "";
    $LDAPHost = "test";
    $LDAPDomain = "test.com";
    $LDAPBaseDN = "DC=test,DC=com";
    $LDAPGroup = "End Users";
    $LDAPDN = "test.com";
    $LDAPShortName = "test";
?>
