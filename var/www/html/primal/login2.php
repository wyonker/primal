<?php
    //License GPLv3
	//Version 1.00.12
	//2026-12-18
	//Written by Will Yonker

    session_start();
    header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
    header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
    header( "Cache-Control: no-cache, must-revalidate" );
    header( "Pragma: no-cache" );
	require_once ('config.php');
	require_once ('functions.php');
	date_default_timezone_set('America/New_York');
	$_SESSION['callerid']=$_SERVER['PHP_SELF'];
	$name_entered = (string)($_POST['username'] ?? '');
	$password_ldap = (string)($_POST['password'] ?? '');
	//An empty name or password never logs in.  For AD this matters: a bind with a name and an empty password
	//is an anonymous bind, which many directory servers accept, so it would have looked like a good login.
	//Control characters are refused too.
	if($name_entered === '' || $password_ldap === '' || strlen($name_entered) > 128 || preg_match('/[\x00-\x1f\x7f]/', $name_entered)) {
		$_SESSION['retry'] = 1;
		$_SESSION['active'] = 0;
		header("location: login.php");
		exit();
	}
	if(isset($_POST['cbLDAP'])) {
		//The AD name may not hold the characters AD itself refuses in an account name (sAMAccountName).
		if(preg_match('/["\/\\\\\[\]:;|=,+*?<>@]/', $name_entered)) {
			$_SESSION['retry'] = 1;
			$_SESSION['active'] = 0;
			header("location: login.php");
			exit();
		}
		if(strtolower(substr($name_entered, 0, 3)) == "adm") {
			$LDAPGroup = $LDAPAdmGroup;
		}
        $dn = "OU=" . $LDAPGroup . "," . $LDAPBaseDN;
        $ldap_dn = $name_entered . "@" . $LDAPDN;
        $ad = ldap_connect("ldap://" . $LDAPDomain . "/") or die('Could not connect to LDAP server.');
        ldap_set_option($ad, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($ad, LDAP_OPT_REFERRALS, 0);
        $r = @ldap_bind($ad, $LDAPShortName . "\\" . $name_entered, $password_ldap);
        if(!$r) {
			write_to_log("Failed AD login for " . $name_entered . ".");
			$_SESSION['retry'] = 1;
			$_SESSION['active'] = 0;
            header ("location: login.php");
            exit();
        }
		session_regenerate_id(true);

		//The name is escaped for the search filter, so it can only ever be a name.
        $filter="(samAccountName=" . ldap_escape($name_entered, '', LDAP_ESCAPE_FILTER) . ")";
        $arrEntries= array("memberOf");
        $search = "CN=*";
        $sr = ldap_search($ad, $dn, $filter, $arrEntries);
        $data = ldap_get_entries($ad, $sr);
        $strADGroups = print_r($data, true);
        if(strpos($strADGroups, "Primal_Admin") !== FALSE) {
            $_SESSION['loginid'] = $name_entered;
            $_SESSION['login_sec_level'] = 250;
            $_SESSION['login_username'] = $LDAPShortName . "//" . $name_entered;
            $_SESSION['active'] = 1;
            $_SESSION['login_type'] = 'AD';
            $_SESSION['session_timeout'] = PRIMAL_SESSION_TIMEOUT_DEFAULT;
            $_SESSION['last_activity'] = time();
            $_SESSION['login_sec_bit'] = "000000";
            $_SESSION['rec_sec'] = "1 2 3 4 5 6 7 8 9";
            $strLogMessage = "AD User: " . $_SESSION['loginid'] . " logged in with security level " . $_SESSION['login_sec_level'];
            write_to_log($strLogMessage);
            header ("location: index.php");
        } elseif(strpos($strADGroups, "Primal_User") !== FALSE) {
            $_SESSION['loginid'] = $name_entered;
            $_SESSION['login_sec_level'] = 100;
            $_SESSION['login_username'] = $LDAPShortName . "//" . $name_entered;
            $_SESSION['active'] = 1;
            $_SESSION['login_type'] = 'AD';
            $_SESSION['session_timeout'] = PRIMAL_SESSION_TIMEOUT_DEFAULT;
            $_SESSION['last_activity'] = time();
            $_SESSION['login_sec_bit'] = "000000";
            $_SESSION['rec_sec'] = "1 2 3 4 5 6 7 8 9";
            $strLogMessage = "AD User: " . $_SESSION['loginid'] . " logged in with security level " . $_SESSION['login_sec_level'];
            write_to_log($strLogMessage);
			check_db_version();
            header ("location: index.php");
        } else {
            ldap_unbind($ad);
			$_SESSION['retry'] = 5;
			$_SESSION['active'] = 0;
            header ("location: login.php");
        }
        ldap_unbind($ad);
	} else {
		//The login ID goes to the database as a parameter, never as part of the query's text.
		//is_locked and lock_minutes: the lockout (database step 14), by the database's clock.
		$stmt = $conn->prepare("SELECT *, (locked_until IS NOT NULL AND locked_until > NOW()) AS is_locked,"
			. " CEIL(TIMESTAMPDIFF(SECOND, NOW(), locked_until) / 60) AS lock_minutes FROM user WHERE loginid = ?");
		$strName = (string)$name_entered;
		$stmt->bind_param("s", $strName);
		$stmt->execute();
		$result = $stmt->get_result();
	    $num_rows = $result->num_rows;
	    if ($num_rows <= 0) {
			$_SESSION['retry'] = 2;
			$_SESSION['active'] = 0;
	    } elseif ($num_rows >= 2) {
			$_SESSION['retry'] = 3;
			$_SESSION['active'] = 0;
			$_SESSION['login_username'] = $name_entered;
	    } else {
			$row = mysqli_fetch_assoc($result);
			$bRehash = false;
			if ($row['is_locked']) {
				//Locked: the password isn't even checked, and tries now don't count toward the next lockout.
				$_SESSION['retry'] = 7;
				$_SESSION['lock_minutes'] = max(1, (int)$row['lock_minutes']);
				$_SESSION['active'] = 0;
				write_to_log("Login refused: " . $row['loginid'] . " is locked.");
			} elseif (fPasswordCheck($_POST['password'] ?? '', $row['password'], $bRehash)) {
				//A good login starts the failed logins and the lockout times over.
				if ((int)$row['failed_logins'] != 0 || (int)$row['lockouts'] != 0 || $row['locked_until'] !== null) {
					$stmt = $conn->prepare("UPDATE user SET failed_logins = 0, lockouts = 0, locked_until = NULL WHERE loginid = ?");
					$stmt->bind_param("s", $row['loginid']);
					$stmt->execute();
				}
				if ($bRehash) {
					//An old base64 password (or an outdated hash): stored again as a hash now.
					$stmt = $conn->prepare("UPDATE user SET password = ? WHERE loginid = ?");
					$strHash = fPasswordHash($_POST['password']);
					$stmt->bind_param("ss", $strHash, $row['loginid']);
					$stmt->execute();
				}
				//Still the default password (the install's primal account): it has to be changed now, as
				//for an account set to active = -1.
				if ((string)($_POST['password'] ?? '') === PRIMAL_DEFAULT_PASSWORD && $row['active'] == 1) {
					$row['active'] = -1;
				}
				//A new session ID for the logged-in session, so one set before the login can't be used.
				session_regenerate_id(true);
				$_SESSION['loginid'] = $row['loginid'];
				$_SESSION['login_sec_level'] = $row['login_sec_level'];
				$_SESSION['login_username'] = $row['username'];
				$_SESSION['active'] = $row['active'];
				$_SESSION['login_type'] = 'LOCAL';
				//Logged out after this many minutes without activity (0: never; functions.php).
				$_SESSION['session_timeout'] = isset($row['session_timeout']) ? (int)$row['session_timeout'] : PRIMAL_SESSION_TIMEOUT_DEFAULT;
				$_SESSION['last_activity'] = time();
				$_SESSION['page_size'] = fPageSize($row['page_size']);
				$_SESSION['login_sec_bit'] = $row['sec_bit'];
				$_SESSION['rec_sec'] = $row['rec_sec'];
				$_SESSION['retry'] = 0;
				if ($row['active'] != 1) {
					if ($row['active'] == -1) {
						$_SESSION['perror'] = 5;
						$_SESSION['callerid']=$_SERVER['PHP_SELF'];
						header ("location: password.php");
						exit ();
					}
					$_SESSION['retry'] = 4;
					$_SESSION['active'] = 0;
				}
			} else {
				//A wrong password.  After PRIMAL_LOGIN_TRIES in a row the account is locked, each lockout twice
				//as long as the one before it (fLockMinutes, functions.php).
				$_SESSION['retry'] = 1;
				$_SESSION['active'] = 0;
				$intFailed = (int)$row['failed_logins'] + 1;
				if ($intFailed >= PRIMAL_LOGIN_TRIES) {
					$intMinutes = fLockMinutes($row['lockouts']);
					$stmt = $conn->prepare("UPDATE user SET failed_logins = 0, lockouts = lockouts + 1,"
						. " locked_until = NOW() + INTERVAL ? MINUTE WHERE loginid = ?");
					$stmt->bind_param("is", $intMinutes, $row['loginid']);
					$stmt->execute();
					$_SESSION['retry'] = 7;
					$_SESSION['lock_minutes'] = $intMinutes;
					write_to_log("Failed login for " . $row['loginid'] . ": locked for " . $intMinutes . " minutes after "
						. $intFailed . " failed logins in a row.");
				} else {
					$stmt = $conn->prepare("UPDATE user SET failed_logins = ? WHERE loginid = ?");
					$stmt->bind_param("is", $intFailed, $row['loginid']);
					$stmt->execute();
					write_to_log("Failed login for " . $row['loginid'] . " (" . $intFailed . " in a row).");
				}
			}
		}
		if ($_SESSION['retry'] == 0) {
			$strMessage = "Logged in.";
			write_to_log($strMessage);
			check_db_version();
			header ("location: index.php");
		} else {
			header ("location: login.php");
		}
	}
?>
