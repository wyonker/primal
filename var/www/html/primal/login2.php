<?php
    //License GPLv3
	//Version 1.03.01
	//2026-12-23
	//Written by Will Yonker
	//The login form's target (login.php).  Every login needs an account in the user table, which holds its
	//security level, receivers, permissions, page size and timeout:
	//  - A local login checks the password stored there (hashed, functions.php fPasswordCheck).
	//  - An AD login (the AD box ticked) checks the password with AD, then uses the account with that login
	//    ID, which must have AD User ticked.  AD groups aren't looked at.  An AD account has no local
	//    password, and its password can't be used without the AD box.
	//Both count failed logins toward the lockout (functions.php fLockMinutes), and every login, failed or not, goes
	//in the audit log.
	//AD is reached over LDAPS only (port 636), with its certificate checked: the password never crosses the network
	//in the clear.  When there is no secure connection the login is refused, and doesn't count toward the lockout.
//Someone AD accepts who has no PRIMAL account goes to request_access.php to ask for one, unless an earlier
//request of theirs was declined.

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
	$password_entered = (string)($_POST['password'] ?? '');
	$bAD = isset($_POST['cbLDAP']);

if(fSetupPending()) {
	//Not set up yet: no logins, with the default password least of all.
	header('Location: newsetup.php');
	exit();
}
//Back to the login page with message $intRetry (login.php).
function fLoginBack($intRetry) {
	$_SESSION['retry'] = $intRetry;
	$_SESSION['active'] = 0;
	header("location: login.php");
	exit();
}
//Whether AD takes the name and password (a bind as DOMAIN\name): false, or their name and email from their own AD
//entry (displayName, mail; '' when AD doesn't say), for the access request.  Groups aren't read.
//null when AD couldn't be asked (no secure connection, or an answer that isn't about the password); $strWhy says why.
//The servers are $LDAPServer in /etc/primal/config.php (one, or several with spaces between them, tried in order),
//or the domain name; $LDAPCACert is the file with the CA that signed their certificates, when the system doesn't
//trust it already.
function fAdBind($strName, $strPassword, &$strWhy) {
	global $LDAPDomain, $LDAPShortName, $LDAPBaseDN, $LDAPServer, $LDAPCACert;
	if(!function_exists('ldap_connect')) {
		$strWhy = "PHP's LDAP module (php-ldap) is not installed";
		return null;
	}
	$strServers = trim((string)($LDAPServer ?? ''));
	$arrUris = array();
	foreach(preg_split('/[\s,]+/', $strServers !== '' ? $strServers : (string)$LDAPDomain, -1, PREG_SPLIT_NO_EMPTY) as $strServer) {
		if(!preg_match('/^[A-Za-z0-9._-]+(:[0-9]{1,5})?$/', $strServer)) {
			$strWhy = "'" . $strServer . "' in \$LDAPServer (/etc/primal/config.php) is not a server name; give the name alone, without ldap://";
			return null;
		}
		$arrUris[] = 'ldaps://' . $strServer . (strpos($strServer, ':') === false ? ':636' : '') . '/';
	}
	//The certificate check, set before connecting: these are the library's settings, not one connection's.
	$strCA = trim((string)($LDAPCACert ?? ''));
	if($strCA !== '' && !is_readable($strCA)) {
		$strWhy = "the web server can't read the CA certificate " . $strCA . " (\$LDAPCACert in /etc/primal/config.php)";
		return null;
	}
	if(!ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_HARD)
		|| ($strCA !== '' && !ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $strCA))) {
		$strWhy = "the certificate check could not be turned on";
		return null;
	}
	$ad = @ldap_connect(implode(' ', $arrUris));
	if(!$ad) {
		$strWhy = "could not use " . implode(' ', $arrUris);
		return null;
	}
	ldap_set_option($ad, LDAP_OPT_PROTOCOL_VERSION, 3);
	ldap_set_option($ad, LDAP_OPT_REFERRALS, 0);
	ldap_set_option($ad, LDAP_OPT_NETWORK_TIMEOUT, 10);
	if(!@ldap_bind($ad, $LDAPShortName . "\\" . $strName, $strPassword)) {
		//49, invalid credentials: a wrong password, or an account AD has locked, disabled or expired.
		$intError = ldap_errno($ad);
		$strDetail = '';
		ldap_get_option($ad, LDAP_OPT_DIAGNOSTIC_MESSAGE, $strDetail);
		$strWhy = implode(' ', $arrUris) . ": " . ldap_error($ad) . ((string)$strDetail !== '' ? " (" . $strDetail . ")" : "");
		@ldap_unbind($ad);
		return $intError == 49 ? false : null;
	}
	$arrInfo = array('name' => '', 'email' => '');
	$sr = @ldap_search($ad, $LDAPBaseDN, "(sAMAccountName=" . ldap_escape($strName, '', LDAP_ESCAPE_FILTER) . ")", array('displayName', 'mail'), 0, 1);
	$arrEntries = $sr ? @ldap_get_entries($ad, $sr) : false;
	if($arrEntries && ($arrEntries['count'] ?? 0) > 0) {
		$arrInfo['name'] = (string)($arrEntries[0]['displayname'][0] ?? '');
		$arrInfo['email'] = (string)($arrEntries[0]['mail'][0] ?? '');
	}
	@ldap_unbind($ad);
	return $arrInfo;
}
//A wrong password (or one AD refused) for an account.  After PRIMAL_LOGIN_TRIES in a row it is locked, each
//lockout twice as long as the one before it.  Back to the login page.
function fLoginFailed($row) {
	global $conn;
	$intFailed = (int)$row['failed_logins'] + 1;
	if($intFailed >= PRIMAL_LOGIN_TRIES) {
		$intMinutes = fLockMinutes($row['lockouts']);
		$stmt = $conn->prepare("UPDATE user SET failed_logins = 0, lockouts = lockouts + 1, locked_until = NOW() + INTERVAL ? MINUTE WHERE loginid = ?");
		$stmt->bind_param("is", $intMinutes, $row['loginid']);
		$stmt->execute();
		$_SESSION['lock_minutes'] = $intMinutes;
		write_to_log("Failed login for " . $row['loginid'] . ": locked for " . $intMinutes . " minutes after " . $intFailed . " failed logins in a row.");
		fAudit('login_failed', '', 'locked for ' . $intMinutes . ' minutes after ' . $intFailed . ' failed logins in a row', $row['loginid']);
		fLoginBack(7);
	}
	$stmt = $conn->prepare("UPDATE user SET failed_logins = ? WHERE loginid = ?");
	$stmt->bind_param("is", $intFailed, $row['loginid']);
	$stmt->execute();
	write_to_log("Failed login for " . $row['loginid'] . " (" . $intFailed . " in a row).");
	fAudit('login_failed', '', $intFailed . ' in a row', $row['loginid']);
	fLoginBack(1);
}

//An empty name or password never logs in.  For AD this matters: a bind with a name and an empty password is an
//anonymous bind, which many directory servers accept, so it would look like a good login.  Login IDs are
//letters, numbers, dots, dashes and underscores (fLoginIDValid), which also keeps them out of AD's special
//characters.
if($password_entered === '' || !fLoginIDValid($name_entered)) {
	fLoginBack(1);
}

//The account.  The login ID goes to the database as a parameter, never as part of the query's text.
//is_locked and lock_minutes: the lockout, by the database's clock.
$stmt = $conn->prepare("SELECT *, (locked_until IS NOT NULL AND locked_until > NOW()) AS is_locked,"
	. " CEIL(TIMESTAMPDIFF(SECOND, NOW(), locked_until) / 60) AS lock_minutes FROM user WHERE loginid = ?");
$stmt->bind_param("s", $name_entered);
$stmt->execute();
$result = $stmt->get_result();
$row = ($result && $result->num_rows == 1) ? $result->fetch_assoc() : null;
$bADAccount = $row && (int)($row['ad_user'] ?? 0) == 1;

if($row && $row['is_locked']) {
	//Locked: the password isn't even checked (nor sent to AD), and tries now don't count toward the next lockout.
	$_SESSION['lock_minutes'] = max(1, (int)$row['lock_minutes']);
	write_to_log("Login refused: " . $row['loginid'] . " is locked.");
	fAudit('login_refused', '', 'the account is locked', $row['loginid']);
	fLoginBack(7);
}

$bRehash = false;
if($bAD) {
	$strAdWhy = '';
	$arrAdInfo = fAdBind($name_entered, $password_entered, $strAdWhy);
	if($arrAdInfo === null) {
		//AD wasn't asked, so this says nothing about the password: no failed login is counted.
		write_to_log("AD login for " . $name_entered . " not checked: " . $strAdWhy . ".");
		fAudit('login_refused', '', 'AD could not be asked over a secure connection', $name_entered);
		fLoginBack(12);
	}
	if($arrAdInfo === false) {
		write_to_log("Failed AD login for " . $name_entered . ".");
		if($bADAccount) {
			fLoginFailed($row);
		}
		fAudit('login_failed', '', 'AD login; no AD account for it in PRIMAL', $name_entered);
		fLoginBack(1);
	}
	if($row && !$bADAccount) {
		//A PRIMAL account, but set up for a local login.
		write_to_log("AD login for " . $name_entered . " refused: the PRIMAL account doesn't have AD User ticked.");
		fAudit('login_refused', '', 'AD login, but the account doesn\'t have AD User ticked', $row['loginid']);
		fLoginBack(11);
	}
	if(!$row) {
		//AD knows them, but PRIMAL has no account for them: they may ask for one, unless they were declined.
		$stmt = $conn->prepare("SELECT status FROM access_request WHERE loginid = ?");
		$stmt->bind_param("s", $name_entered);
		$stmt->execute();
		$rowReq = $stmt->get_result()->fetch_assoc();
		if($rowReq && (int)$rowReq['status'] == 1) {
			write_to_log("AD login for " . $name_entered . " refused: no PRIMAL account, and their access request was declined.");
			fAudit('login_refused', '', 'AD login; no PRIMAL account, and their access request was declined', $name_entered);
			fLoginBack(10);
		}
		write_to_log("AD login for " . $name_entered . ": no PRIMAL account; offered the access request.");
		fAudit('login_refused', '', 'AD login; no PRIMAL account, offered the access request', $name_entered);
		//What request_access.php may ask for: this AD name only, for 10 minutes.
		session_regenerate_id(true);
		$_SESSION['ar_loginid'] = $name_entered;
		$_SESSION['ar_name'] = $arrAdInfo['name'];
		$_SESSION['ar_email'] = $arrAdInfo['email'];
		$_SESSION['ar_time'] = time();
		$_SESSION['active'] = 0;
		header("location: request_access.php");
		exit();
	}
} else {
	if(!$row) {
		fAudit('login_failed', '', 'no such account', $name_entered);
		fLoginBack(2);
	}
	if($bADAccount) {
		//An AD account logs in only through AD.
		write_to_log("Login refused for " . $row['loginid'] . ": an AD account, without the AD box.");
		fLoginFailed($row);
	}
	if(!fPasswordCheck($password_entered, $row['password'], $bRehash)) {
		fLoginFailed($row);
	}
}

//A good login: the failed logins and the lockout times start over.
if((int)$row['failed_logins'] != 0 || (int)$row['lockouts'] != 0 || $row['locked_until'] !== null) {
	$stmt = $conn->prepare("UPDATE user SET failed_logins = 0, lockouts = 0, locked_until = NULL WHERE loginid = ?");
	$stmt->bind_param("s", $row['loginid']);
	$stmt->execute();
}
if($bRehash) {
	//An old base64 password (or an outdated hash): stored again as a hash now.
	$stmt = $conn->prepare("UPDATE user SET password = ? WHERE loginid = ?");
	$strHash = fPasswordHash($password_entered);
	$stmt->bind_param("ss", $strHash, $row['loginid']);
	$stmt->execute();
}
$intActive = (int)$row['active'];
if($bAD) {
	//-1 asks for a new local password, which an AD account doesn't have: it logs in as an active one.
	if($intActive == -1) {
		$intActive = 1;
	}
} elseif($password_entered === PRIMAL_DEFAULT_PASSWORD && $intActive == 1) {
	//Still the default password (the install's primal account): it has to be changed now, as for an account
	//set to Active -1.
	$intActive = -1;
}
if($intActive != 1 && $intActive != -1) {
	//Not active: can't log in.
	write_to_log("Login refused for " . $row['loginid'] . ": the account is not active.");
	fAudit('login_refused', '', 'the account is not active', $row['loginid']);
	fLoginBack(4);
}

//A new session ID for the logged-in session, so one set before the login can't be used.
session_regenerate_id(true);
$_SESSION['loginid'] = $row['loginid'];
$_SESSION['login_sec_level'] = $row['login_sec_level'];
$_SESSION['login_username'] = $row['username'];
$_SESSION['active'] = $intActive;
$_SESSION['login_type'] = $bAD ? 'AD' : 'LOCAL';
//Logged out after this many minutes without activity (0: never; functions.php).
$_SESSION['session_timeout'] = isset($row['session_timeout']) ? (int)$row['session_timeout'] : PRIMAL_SESSION_TIMEOUT_DEFAULT;
$_SESSION['last_activity'] = time();
$_SESSION['page_size'] = fPageSize($row['page_size']);
$_SESSION['login_sec_bit'] = $row['sec_bit'];
$_SESSION['rec_sec'] = $row['rec_sec'];
$_SESSION['retry'] = 0;
//The primal account must have an email address: asked for before anything else (functions.php).
if(strcasecmp($row['loginid'], 'primal') == 0 && trim((string)($row['email'] ?? '')) === '') {
	$_SESSION['need_email'] = 1;
}
fAudit('login', '', ($bAD ? 'AD' : 'local') . ', security level ' . $row['login_sec_level'] . ($intActive == -1 ? '; must change the password first' : ''));
if($intActive == -1) {
	$_SESSION['perror'] = 5;
	$_SESSION['callerid'] = $_SERVER['PHP_SELF'];
	header("location: password.php");
	exit();
}
write_to_log(($bAD ? "AD user " : "User ") . $row['loginid'] . " logged in with security level " . $row['login_sec_level'] . ".");
check_db_version();
//Straight from the setup page: on to Setup, to add the first receiver.
$bSetupFirst = !empty($_SESSION['setup_first']) && (int)$row['login_sec_level'] >= PRIMAL_SETUP_LEVEL;
unset($_SESSION['setup_first'], $_SESSION['ns']);
header("location: " . (!empty($_SESSION['need_email']) ? "primal_email.php" : ($bSetupFirst ? "setup.php" : "index.php")));
?>
