<?php
//Version 2.00.01
//2026-12-23
//License GPLv3
//Written by Will Yonker
//The pages' settings are in /etc/primal/config.php (the database login and the LDAP settings), which each server
//keeps on upgrade; this file only reads them and connects to the database.  Before 5.07.00 the settings and this
//code were one file in the web folder; a file carried over from then connects by itself ($conn is set already).
    require '/etc/primal/config.php';
    if(!isset($conn)) {
        if(($DBUser ?? "test") == "test") {
            //The login isn't set up yet.
            header("Location: newsetup.php");
            exit();
        }
        try {
            $conn = @new mysqli($DBHost, $DBUser, $DBPass, $DBName);
            if($conn->connect_errno) {
                //PHP 8.0 (EL9) doesn't throw.
                throw new Exception($conn->connect_error);
            }
        } catch (Exception $e) {
            error_log('Connection error: ' . $e->getMessage());
            header('Location: error.php?e=1');
            exit;
        }
    }
?>
