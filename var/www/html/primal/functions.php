<?php
	// License GPLv3
	//Version 1.00.37
	//2026-12-23

//The database layout (DBVER) these pages are written for.  Raise it together with DBVER in install.sql
//whenever a db/NNN.sql step is added (see CHANGELOG.md); Check_DB_Version compares the database with it.
define('PRIMAL_DBVER', 19);

//The pages talk to MariaDB in UTF-8, as the tables are (utf8mb4, database step 5) and as the pages are
//served.  Set here, not in config.php, which each server keeps as it is on upgrade.
if(isset($conn) && $conn instanceof mysqli) {
	$conn->set_charset('utf8mb4');
}

//Where PRIMAL is installed (prim_server, the DCMTK programs, script rules) and where it keeps study data
//by default.  The install folder is fixed (prim_server is built for it).  The data folder can be set with
//PRIMALDATA=<folder> in /etc/primal/primal.db; it is only the default offered for new receivers and
//destinations, since each one's folders are stored with it.
function fPrimalConfValue($strName, $strDefault) {
	$strFile = @file_get_contents('/etc/primal/primal.db');
	if($strFile !== false && preg_match('/^[ \t]*' . preg_quote($strName, '/') . '[ \t]*=[ \t]*(\/[^\s]*)[ \t\r]*$/m', $strFile, $arrMatch)) {
		return rtrim($arrMatch[1], '/');
	}
	return $strDefault;
}
//This server's name as prim_server uses it: SERVERNAME= in /etc/primal/primal.db, or else the hostname.
//prim_server only works on rows (sends, resends) that carry its own name.
function fPrimalServerName() {
	$strFile = @file_get_contents('/etc/primal/primal.db');
	if($strFile !== false && preg_match('/^[ \t]*SERVERNAME[ \t]*=[ \t]*([A-Za-z0-9._-]{1,64})[ \t\r]*$/m', $strFile, $arrMatch)) {
		return $arrMatch[1];
	}
	return gethostname();
}

//Whether this server is still being set up (newsetup.php): config row setup_code, which primal_setup makes with a new
//database and removes at the end.  Until then nobody can log in: primal still has the default password.
function fSetupPending() {
	global $conn;
	try {
		$result = $conn->query("SELECT 1 FROM config WHERE conf_name = 'setup_code' LIMIT 1;");
		return $result instanceof mysqli_result && $result->num_rows > 0;
	} catch(Throwable $e) {
		return false;
	}
}

//----- Shared by every page: access, headers, form tokens.
//Setup and its pages (users, rules, the database settings, the service) need this security level.
define('PRIMAL_SETUP_LEVEL', 250);
//Logged in (else the login page) with at least this level (else the study list).
function fRequireLevel($intLevel) {
	if(($_SESSION['active'] ?? '') != '1') {
		header('Location: login.php');
		exit();
	}
	if((int)($_SESSION['login_sec_level'] ?? 0) < (int)$intLevel) {
		header('Location: index.php');
		exit();
	}
}
//The receivers the logged-in user may see studies and HL7 messages of (user.rec_sec, Receiver Access on Edit User):
//their numbers, or an empty array for none.  There is no "all receivers": each one is given on purpose, to primal
//too.  What has no receiver any more, which nobody can be given, is for primal alone (fSeesOrphans): receiver 0,
//recorded when the receiver isn't known, and receivers that have been deleted.
function fUserReceivers() {
	$strRecSec = trim((string)($_SESSION['rec_sec'] ?? ''));
	$arrRecIDs = array();
	foreach(preg_split('/\s+/', $strRecSec, -1, PREG_SPLIT_NO_EMPTY) as $strID) {
		if(ctype_digit($strID)) {
			$arrRecIDs[] = (int)$strID;
		}
	}
	//Not those deleted since: their studies are for primal alone.
	return array_values(array_intersect(array_unique($arrRecIDs), array_keys(fReceiverNames() ?? array())));
}
function fSeesOrphans() {
	return strcasecmp((string)($_SESSION['loginid'] ?? ''), 'primal') == 0;
}
//The receivers there are, number => name, read once a page; null when they can't be read.
function fReceiverNames() {
	global $conn;
	static $arrNames = null;
	if($arrNames === null && ($result = $conn->query('SELECT conf_rec_id, conf_name FROM conf_rec;')) instanceof mysqli_result) {
		$arrNames = array();
		while($row = $result->fetch_assoc()) {
			$arrNames[(int)$row['conf_rec_id']] = (string)$row['conf_name'];
		}
	}
	return $arrNames;
}
//"deleted receiver" (its number is in the PRIMAL ID) or, for 0, "receiver not known"; '' for a receiver that is there.
//What this is said of is shown in grey (default.css, .gone).
function fReceiverGone($varRec) {
	$arrNames = fReceiverNames();
	if($arrNames === null || $varRec === null || isset($arrNames[(int)$varRec])) {
		return '';
	}
	return (int)$varRec == 0 ? 'receiver not known' : 'deleted receiver';
}
//For showing: "97 (CT1)", or what fReceiverGone says.
function fReceiverLabel($intRec) {
	$strGone = fReceiverGone($intRec);
	$strName = (fReceiverNames() ?? array())[(int)$intRec] ?? '';
	return $strGone !== '' ? $strGone : (int)$intRec . ($strName === '' ? '' : ' (' . $strName . ')');
}
//The same as a condition on a query's receiver column.
function fReceiverWhere($strColumn) {
	$arrRecIDs = fUserReceivers();
	$strWhere = count($arrRecIDs) > 0 ? $strColumn . ' IN (' . implode(',', $arrRecIDs) . ')' : '1 = 0';
	return fSeesOrphans() ? '(' . $strWhere . ' OR ' . $strColumn . ' NOT IN (SELECT conf_rec_id FROM conf_rec))' : $strWhere;
}
//Whether the user may see something of receiver $varRec (null: its receiver isn't known, so no).
//A refusal goes in the audit log.
function fReceiverAllowed($varRec, $strPUID) {
	if($varRec !== null && (in_array((int)$varRec, fUserReceivers(), true) || (fSeesOrphans() && fReceiverGone($varRec) !== ''))) {
		return true;
	}
	fAuditView('view_refused', $strPUID, 'receiver ' . ($varRec === null ? 'unknown' : (int)$varRec) . ' is not one of theirs');
	return false;
}
//The session cookie: HttpOnly (page scripts can't read it), SameSite=Lax (another site's forms and frames don't
//send it), and Secure over https (the browser never sends it over plain http).  Added to each Set-Cookie
//header just before the headers go out, since the pages start their sessions before they load this file.
header_register_callback(function() {
	$arrCookies = array();
	foreach(headers_list() as $strHeader) {
		if(stripos($strHeader, 'Set-Cookie:') === 0) {
			$arrCookies[] = $strHeader;
		}
	}
	if(count($arrCookies) == 0) {
		return;
	}
	$bHttps = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) != 'off';
	header_remove('Set-Cookie');
	foreach($arrCookies as $strHeader) {
		if(stripos($strHeader, '; httponly') === false) {
			$strHeader .= '; HttpOnly';
		}
		if(stripos($strHeader, '; samesite') === false) {
			$strHeader .= '; SameSite=Lax';
		}
		if($bHttps && stripos($strHeader, '; secure') === false) {
			$strHeader .= '; Secure';
		}
		header($strHeader, false);
	}
});

//----- Logging out after a time without activity (user.session_timeout, database step 15).
//Each user has a timeout in minutes (5 unless set on Add User or Edit User; 0 never logs them out, for a
//screen that shows the study list or the Server Overview all day).  It is read at login.  The pages that
//reload themselves (the study list, the Server Overview's "refresh every 30 seconds") add auto=1 to the
//address, and those reloads don't count as activity, so a page left open still logs out.
define('PRIMAL_SESSION_TIMEOUT_DEFAULT', 5);
define('PRIMAL_SESSION_TIMEOUT_MAX', 1440);
//Whether a Timeout typed on Add User or Edit User is valid: 0 to PRIMAL_SESSION_TIMEOUT_MAX minutes.
function fSessionTimeoutInput($strValue) {
	$strValue = trim((string)$strValue);
	if($strValue === '') {
		return PRIMAL_SESSION_TIMEOUT_DEFAULT;
	}
	if(!ctype_digit($strValue) || (int)$strValue > PRIMAL_SESSION_TIMEOUT_MAX) {
		return null;
	}
	return (int)$strValue;
}
if(session_status() == PHP_SESSION_ACTIVE && (string)($_SESSION['loginid'] ?? '') !== ''
	&& in_array((string)($_SESSION['active'] ?? ''), array('1', '-1'), true)
	&& !in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), array('login.php', 'login2.php', 'logout.php'), true)) {
	$intTimeout = (int)($_SESSION['session_timeout'] ?? PRIMAL_SESSION_TIMEOUT_DEFAULT);
	$intLast = (int)($_SESSION['last_activity'] ?? time());
	if($intTimeout > 0 && time() - $intLast > $intTimeout * 60) {
		write_to_log("Logged out after " . $intTimeout . " minutes without activity.");
		fAudit('logout', '', 'after ' . $intTimeout . ' minutes without activity');
		session_unset();
		session_regenerate_id(true);
		$_SESSION['retry'] = 8;
		$_SESSION['timeout_minutes'] = $intTimeout;
		header('Location: login.php');
		exit();
	}
	if(($_GET['auto'] ?? '') !== '1' || !isset($_SESSION['last_activity'])) {
		$_SESSION['last_activity'] = time();
	}
}

//The primal account must have an email address (PRIMAL's notices go there).  Until it does, a primal login
//goes to primal_email.php and nowhere else (login2.php sets need_email).
if(session_status() == PHP_SESSION_ACTIVE && !empty($_SESSION['need_email']) && ($_SESSION['active'] ?? '') == '1'
	&& !in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), array('primal_email.php', 'login.php', 'login2.php', 'logout.php'), true)) {
	header('Location: primal_email.php');
	exit();
}

//No other site may show these pages inside a frame of its own (where it could trick a user into pressing
//their buttons), and the browser takes each response as the type it is served as.
//PRIMAL's pages don't say which PHP version runs them (PHP's own expose_php setting is for the whole server,
//so it is left as it is).
if(!headers_sent()) {
	header_remove('X-Powered-By');
	header('X-Frame-Options: SAMEORIGIN');
	header("Content-Security-Policy: frame-ancestors 'self'");
	header('X-Content-Type-Options: nosniff');
}
//Form tokens (against forged posts): each session has a random token, every form sent with method post gets it
//as a hidden field (added to the page as it goes out, fCsrfAddToForms), and every post must bring it back.
//Another site can make a logged-in browser post to these pages, but it can't read the token.  The login form
//(login2.php) is the one post without it.  Links that change something carry it too (fCsrfUrl, fCsrfGetValid).
function fCsrfToken() {
	if(session_status() != PHP_SESSION_ACTIVE) {
		return '';
	}
	if(empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
		$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
	}
	return $_SESSION['csrf_token'];
}
function fCsrfValid($strToken) {
	$strMine = fCsrfToken();
	return $strMine !== '' && is_string($strToken) && hash_equals($strMine, $strToken);
}
//For a link that changes something: "csrf=<token>", to add to its query string.
function fCsrfUrl() {
	return 'csrf=' . urlencode(fCsrfToken());
}
function fCsrfGetValid() {
	return fCsrfValid($_GET['csrf'] ?? '');
}
function fCsrfAddToForms($strHtml) {
	foreach(headers_list() as $strHeader) {
		if(stripos($strHeader, 'Content-Type:') === 0 && stripos($strHeader, 'text/html') === false) {
			return $strHtml;
		}
	}
	$strField = '<input type="hidden" name="csrf" value="' . htmlspecialchars($GLOBALS['strPrimalCsrf'] ?? '', ENT_QUOTES) . '">';
	return preg_replace('/<form\b(?=[^>]*\bmethod\s*=\s*["\']?post\b)[^>]*>/i', '$0' . $strField, $strHtml);
}
//The column links on Options and the user page: c a column number, h 0 or 1 (or o u or d), and the token.
//False (and nothing is done) for anything else.
function fColumnArgsOk() {
	if(!fCsrfGetValid() || !ctype_digit((string)($_GET['c'] ?? '')) || (int)$_GET['c'] < 1 || (int)$_GET['c'] > 99) {
		return false;
	}
	if(isset($_GET['h'])) {
		return $_GET['h'] === '0' || $_GET['h'] === '1';
	}
	return isset($_GET['o']) && ($_GET['o'] === 'u' || $_GET['o'] === 'd');
}
$strPrimalCsrf = fCsrfToken();
if($strPrimalCsrf !== '') {
	if(($_SERVER['REQUEST_METHOD'] ?? '') == 'POST' && basename($_SERVER['SCRIPT_NAME'] ?? '') != 'login2.php'
		&& !fCsrfValid($_POST['csrf'] ?? '')) {
		http_response_code(403);
		echo '<!DOCTYPE html><HTML><HEAD><TITLE>PRIMAL Web Interface</TITLE><link rel="stylesheet" href="default.css"></HEAD><BODY>';
		echo '<H1>PRIMAL Web Interface</H1><p>That form had expired, or it came from another site, so nothing was changed.</p>';
		echo '<p><a href="index.php">Go back to PRIMAL</a>, open the page again and try again.</p></BODY></HTML>';
		exit();
	}
	ob_start('fCsrfAddToForms');
}

//----- Login lockout (database step 14: user.failed_logins, lockouts, locked_until).
//After PRIMAL_LOGIN_TRIES wrong passwords in a row an account is locked, first for 5 minutes, and each lockout
//after that (without a good login between them) twice as long as the one before, up to a day.  A good login
//starts it over; an administrator can unlock it on the user's page (or by setting a new password).
define('PRIMAL_LOGIN_TRIES', 5);
function fLockMinutes($intLockouts) {
	return (int)min(5 * pow(2, max(0, min((int)$intLockouts, 20))), 1440);
}

//----- Local login passwords (user.password).
//Stored as password_hash() hashes.  Before 5.05.05 they were base64 of the password, which anyone who could
//read the user table could reverse: a login with one of those still works, and fPasswordCheck says to store
//it again as a hash (login2.php does).  The install's primal account starts with the password primal, which
//must be changed at the first login (active = -1, database step 13; login2.php also asks whenever it is used).
define('PRIMAL_DEFAULT_PASSWORD', 'primal');
//A login ID: 1 to 36 letters, numbers, dots, dashes and underscores (an AD account's ID is its AD name, such as
//john.smith).  The same rule on the login page, Add User and Edit User.
function fLoginIDValid($strLoginID) {
	return is_string($strLoginID) && preg_match('/^[A-Za-z0-9._-]{1,36}$/', $strLoginID) === 1;
}

//----- Email (database step 16).  PRIMAL's notices go to the primal account's email address.  The pages
//don't send mail: they add it to mail_queue, and prim_server hands it to the mail server (sendmail, which
//Postfix provides).  No patient information goes in any email.
//An email address: one address, no spaces or line breaks, at most 254 characters.
function fEmailValid($strEmail) {
	return is_string($strEmail) && strlen($strEmail) <= 254 && !preg_match('/[\s,;<>"]/', $strEmail)
		&& filter_var($strEmail, FILTER_VALIDATE_EMAIL) !== false;
}
//The primal account's email address ('' if none).
function fPrimalEmail() {
	global $conn;
	$result = mysqli_query($conn, "SELECT email FROM user WHERE loginid = 'primal'");
	$row = $result ? mysqli_fetch_assoc($result) : null;
	return (string)($row['email'] ?? '');
}
//Adds an email for primal to the queue.  $strKind says what it is about (access_request, ...).
function fQueueMail($strKind, $strSubject, $strBody) {
	global $conn;
	$stmt = mysqli_prepare($conn, "INSERT INTO mail_queue (kind, subject, body, servername, tqueued) VALUES (?, ?, ?, ?, NOW())");
	$strSubject = substr(preg_replace('/[\r\n\t]+/', ' ', (string)$strSubject), 0, 200);
	$strServer = fPrimalServerName();
	mysqli_stmt_bind_param($stmt, 'ssss', $strKind, $strSubject, $strBody, $strServer);
	return mysqli_stmt_execute($stmt);
}
//Whether this server can send mail: the mail server's sendmail command (Postfix) is installed.
function fMailInstalled() {
	return is_executable('/usr/sbin/sendmail');
}
//----- The audit trail (audit_log, database step 17; shown by audit.php): who did what on these pages, when, from
//which address, and to which study.  This login can only add entries (the table's triggers).  prim_server
//removes them after config audit_keep_years.
//The actions, by group, as audit.php shows them.
function fAuditActions() {
	return array(
		'Viewing' => array('study_view' => 'Opened a study', 'case_view' => 'Opened a case (its receives)', 'image_view' => 'Viewed an image',
			'header_view' => 'Viewed DICOM tags', 'file_view' => 'Viewed a study file', 'search' => 'Searched studies',
			'view_refused' => 'Refused: not their receiver', 'hl7_view' => 'Opened an HL7 message', 'hl7_list' => 'Listed HL7 messages', 'log_view' => 'Viewed a log', 'audit_view' => 'Viewed the audit log'),
		'Studies' => array('resend' => 'Sent a study', 'reprocess' => 'Reprocessed a study', 'restore' => 'Restored from the archive',
			'move_retry' => 'Moved a stuck study on', 'edit' => 'Edited DICOM tags', 'anonymize' => 'Anonymized a study', 'delete_copy' => 'Deleted an unsent copy'),
		'Logins' => array('login' => 'Logged in', 'login_failed' => 'Failed login', 'login_refused' => 'Login refused', 'logout' => 'Logged out',
			'access_request' => 'Access request'),
		'Administration' => array('user_add' => 'Added a user', 'user_change' => 'Changed a user', 'password' => 'Changed a password',
			'setting' => 'Changed a setting', 'key' => 'Encryption key', 'service' => 'prim_server control'));
}
//Whether the logged-in user may see the audit log: level 254, or "Can access the Audit logs" on their account.
function fAuditAllowed() {
	return ($_SESSION['active'] ?? '') == '1'
		&& ((int)($_SESSION['login_sec_level'] ?? 0) >= 254 || substr((string)($_SESSION['login_sec_bit'] ?? ''), 5, 1) === '1');
}
//Text for an audit_log column: valid UTF-8 on one line, at most $intMax characters.
function fAuditText($strValue, $intMax) {
	$strValue = (string)$strValue;
	if(preg_match('//u', $strValue) !== 1) {
		$strValue = preg_replace('/[^\x20-\x7E]/', '?', $strValue);
	}
	$strValue = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $strValue);
	return preg_match('/^.{0,' . (int)$intMax . '}/us', $strValue, $m) ? $m[0] : '';
}
//Adds an entry.  $strPUID: the study it was done to (its patient ID and accession number are kept with it).
//$strLogin: who, when it isn't the logged-in user (a login).  $strPID: the patient ID when there is no study
//(an HL7 message).  An entry that can't be written goes to PHP's error log instead; the page carries on.
function fAudit($strAction, $strPUID = '', $strDetail = '', $strLogin = null, $strPID = '') {
	global $conn;
	$strLogin = fAuditText($strLogin === null ? ($_SESSION['loginid'] ?? '') : $strLogin, 36);
	$strPUID = fAuditText($strPUID, 32);
	$strDetail = fAuditText($strDetail, 1000);
	$strAccn = '';
	try {
		if(!($conn instanceof mysqli)) {
			throw new Exception('no database connection');
		}
		if($strPUID !== '' && $strPID === '') {
			$stmt = $conn->prepare("SELECT a.pid, t.AccessionNum FROM receive r LEFT JOIN study t ON t.ID = COALESCE(r.studyID,"
				. " (SELECT sp.studyID FROM study_puid sp WHERE sp.puid = r.puid LIMIT 1))"
				. " LEFT JOIN patient a ON a.id = COALESCE(r.upid, t.upid) WHERE r.puid = ? LIMIT 1");
			$stmt->bind_param("s", $strPUID);
			$stmt->execute();
			if($row = $stmt->get_result()->fetch_assoc()) {
				$strPID = (string)$row['pid'];
				$strAccn = (string)$row['AccessionNum'];
			}
		}
		$strPID = fAuditText($strPID, 64);
		$strAccn = fAuditText($strAccn, 64);
		$strServer = fAuditText(fPrimalServerName(), 64);
		$strIP = fAuditText($_SERVER['REMOTE_ADDR'] ?? '', 45);
		$stmt = $conn->prepare("INSERT INTO audit_log (tevent, servername, loginid, ip, action, puid, pid, accn, detail) VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?)");
		$stmt->bind_param("ssssssss", $strServer, $strLogin, $strIP, $strAction, $strPUID, $strPID, $strAccn, $strDetail);
		if(!$stmt->execute()) {
			throw new Exception($stmt->error);
		}
	} catch(Throwable $e) {
		write_to_log("AUDIT entry not stored (" . $e->getMessage() . "): " . $strLogin . " " . $strAction . " " . $strPUID . " " . $strDetail);
	}
}
//The same for looking at something.  A page that reloads itself, or is reloaded, within 5 minutes of the last time
//adds no new entry.
function fAuditView($strAction, $strPUID = '', $strDetail = '', $strPID = '') {
	$strKey = md5($strAction . "\n" . $strPUID . "\n" . $strDetail);
	$arrSeen = (isset($_SESSION['audit_seen']) && is_array($_SESSION['audit_seen'])) ? $_SESSION['audit_seen'] : array();
	$intNow = time();
	foreach($arrSeen as $strOld => $intWhen) {
		if($intNow - $intWhen > 300) {
			unset($arrSeen[$strOld]);
		}
	}
	$bNew = !isset($arrSeen[$strKey]);
	$arrSeen[$strKey] = $intNow;
	$_SESSION['audit_seen'] = $arrSeen;
	if($bNew) {
		fAudit($strAction, $strPUID, $strDetail, null, $strPID);
	}
}
//What changed between two rows, for the detail: "field: old -> new, ...".  Passwords only say that they changed.
function fAuditDiff($arrOld, $arrNew) {
	$arrOut = array();
	foreach($arrNew as $strField => $strValue) {
		$strWas = (string)($arrOld[$strField] ?? '');
		if($strWas === (string)$strValue) {
			continue;
		}
		$arrOut[] = strpos($strField, 'password') !== false ? $strField . ' changed'
			: $strField . ': ' . ($strWas === '' ? '(empty)' : $strWas) . ' -> ' . ((string)$strValue === '' ? '(empty)' : $strValue);
	}
	return empty($arrOut) ? 'nothing changed' : implode(', ', $arrOut);
}

//Whether a typed password matches the stored one.  $bRehash is set when it matched but should be stored
//again (an old base64 one, or a hash made with older settings).  An empty stored password never matches.
function fPasswordCheck($strTyped, $strStored, &$bRehash = null) {
	$bRehash = false;
	$strTyped = (string)$strTyped;
	$strStored = (string)$strStored;
	if($strStored === '' || $strTyped === '') {
		return false;
	}
	$arrInfo = password_get_info($strStored);
	if(!empty($arrInfo['algo'])) {
		if(!password_verify($strTyped, $strStored)) {
			return false;
		}
		$bRehash = password_needs_rehash($strStored, PASSWORD_DEFAULT);
		return true;
	}
	if(hash_equals($strStored, base64_encode($strTyped))) {
		$bRehash = true;
		return true;
	}
	return false;
}
function fPasswordHash($strPassword) {
	return password_hash((string)$strPassword, PASSWORD_DEFAULT);
}
//Why a new password can't be used, or '' if it can: at least 8 characters with a capital letter and a
//number, and not the default password or the login ID.
function fPasswordProblem($strPassword, $strLoginID = '') {
	$strPassword = (string)$strPassword;
	if(strlen($strPassword) < 8 || !preg_match('/[A-Z]/', $strPassword) || !preg_match('/[0-9]/', $strPassword)) {
		return 'The password must be at least 8 characters, with a capital letter and a number.';
	}
	if(strcasecmp($strPassword, PRIMAL_DEFAULT_PASSWORD) == 0 || ($strLoginID !== '' && strcasecmp($strPassword, (string)$strLoginID) == 0)) {
		return 'The password can\'t be the default password or the login ID.';
	}
	if(strlen($strPassword) > 72) {
		return 'The password can be at most 72 characters.';
	}
	return '';
}

//Rows on each page of the study list: the user's Page Size (user.page_size, default 30, set on the Options page
//and the user pages).  30 when it isn't set or isn't valid.
define('PRIMAL_PAGE_SIZE_DEFAULT', 30);
define('PRIMAL_PAGE_SIZE_MIN', 10);
define('PRIMAL_PAGE_SIZE_MAX', 100);
//The page size to use for a stored value: itself when it is valid, otherwise the default.
function fPageSize($value) {
	$strValue = trim((string)$value);
	if(ctype_digit($strValue) && (int)$strValue >= PRIMAL_PAGE_SIZE_MIN && (int)$strValue <= PRIMAL_PAGE_SIZE_MAX) {
		return (int)$strValue;
	}
	return PRIMAL_PAGE_SIZE_DEFAULT;
}
//A Page Size typed into a form: blank is the default; returns null when it isn't a whole number in range.
function fPageSizeInput($value) {
	$strValue = trim((string)$value);
	if($strValue === '') {
		return PRIMAL_PAGE_SIZE_DEFAULT;
	}
	if(ctype_digit($strValue) && (int)$strValue >= PRIMAL_PAGE_SIZE_MIN && (int)$strValue <= PRIMAL_PAGE_SIZE_MAX) {
		return (int)$strValue;
	}
	return null;
}
function fPageSizeError() {
	return "Error:  Page Size must be a number from " . PRIMAL_PAGE_SIZE_MIN . " to " . PRIMAL_PAGE_SIZE_MAX . " (blank for " . PRIMAL_PAGE_SIZE_DEFAULT . ").<br>";
}

//How often the study list reloads itself, in seconds: the user's Refresh Delay (user.refresh_delay, set on the
//Options page), 0 for never.  10 when it isn't set or isn't valid, and for a login with no row in the user table.
define('PRIMAL_REFRESH_DEFAULT', 10);
define('PRIMAL_REFRESH_MIN', 10);
define('PRIMAL_REFRESH_MAX', 600);
function fValidRefreshDelay($intDelay) {
	return $intDelay == 0 || ($intDelay >= PRIMAL_REFRESH_MIN && $intDelay <= PRIMAL_REFRESH_MAX);
}
function fRefreshDelay($conn, $strLoginID) {
	if($strLoginID === '' || !$conn) {
		return PRIMAL_REFRESH_DEFAULT;
	}
	$stmt = mysqli_prepare($conn, "SELECT refresh_delay FROM user WHERE loginid = ? LIMIT 1");
	if(!$stmt) {
		return PRIMAL_REFRESH_DEFAULT;
	}
	mysqli_stmt_bind_param($stmt, "s", $strLoginID);
	mysqli_stmt_execute($stmt);
	mysqli_stmt_bind_result($stmt, $varDelay);
	$bRow = mysqli_stmt_fetch($stmt);
	mysqli_stmt_close($stmt);
	if(!$bRow || $varDelay === null || !fValidRefreshDelay((int)$varDelay)) {
		return PRIMAL_REFRESH_DEFAULT;
	}
	return (int)$varDelay;
}
if(!defined('PRIMAL_ROOT')) {
	define('PRIMAL_ROOT', '/opt/primal');
	define('PRIMAL_BIN', PRIMAL_ROOT . '/bin');
	define('PRIMAL_DCMTK_ETC', PRIMAL_ROOT . '/etc/dcmtk');
	define('PRIMAL_SCRIPTS', PRIMAL_ROOT . '/scripts');
	define('PRIMAL_DATA', fPrimalConfValue('PRIMALDATA', '/var/opt/primal'));
}

function Display_Header() {
	header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
	header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
	header( "Cache-Control: no-cache, must-revalidate" );
	header( "Pragma: no-cache" );
}

//----- The disk space guard (prim_server, see disk_status): a red box when a disk PRIMAL uses on any server is at
//the stop level (config disk_stop_pct), saying which, what waits, and where to override; orange while overridden.
function fDiskSetting($strName, $intDefault) {
	global $conn;
	try {
		$result = $conn->query("SELECT conf_value FROM config WHERE conf_name = '" . $conn->real_escape_string($strName) . "' LIMIT 1;");
	} catch(Throwable $e) {
		return $intDefault;
	}
	if($result instanceof mysqli_result && ($row = $result->fetch_assoc()) && preg_match('/^\d{1,3}$/', trim((string)$row['conf_value']))) {
		return (int)trim($row['conf_value']);
	}
	return $intDefault;
}
//disk_status rows (servername, mount, pct, free_mb, is_full, uses, paused, tchecked, age = seconds since
//checked); only those prim_server looked at in the last 10 minutes.  Empty before database step 11.
function fDiskStatusRows($bFullOnly = false) {
	global $conn;
	try {
		$result = $conn->query("SELECT servername, mount, pct, free_mb, is_full, uses, paused, tchecked, TIMESTAMPDIFF(SECOND, tchecked, NOW()) AS age"
			. " FROM disk_status WHERE tchecked > NOW() - INTERVAL 10 MINUTE" . ($bFullOnly ? " AND is_full = 1" : "") . " ORDER BY servername, mount;");
	} catch(Throwable $e) {
		return array();
	}
	return ($result instanceof mysqli_result) ? $result->fetch_all(MYSQLI_ASSOC) : array();
}
function fDiskBanner() {
	$arrFull = fDiskStatusRows(true);
	if(empty($arrFull)) {
		return '';
	}
	$intStop = fDiskSetting('disk_stop_pct', 95);
	$intResume = fDiskSetting('disk_resume_pct', 90);
	$bOverride = (fDiskSetting('disk_override', 0) == 1);
	$arrLines = array();
	foreach($arrFull as $row) {
		$arrLines[] = '<b>' . htmlspecialchars($row['servername'] . ': ' . $row['mount'], ENT_QUOTES) . '</b> is ' . (int)$row['pct'] . '% full ('
			. number_format((float)$row['free_mb']) . ' MB free)' . ($row['paused'] != '' && !$bOverride ? '.  Waiting: ' . htmlspecialchars($row['paused'], ENT_QUOTES) : '');
	}
	$strLink = ((int)($_SESSION['login_sec_level'] ?? 0) >= 254) ? '  See <a href="/primal/overview.php">Server Overview</a>.' : '  Tell your PRIMAL administrator.';
	if($bOverride) {
		return '<div style="border:2px solid #e67b02; background:#fff4e5; padding:6px; margin:6px 0"><b>Running with a full disk (overridden):</b> '
			. implode('; ', $arrLines) . '.  PRIMAL carries on until no disk is at the stop level of ' . $intStop . '%.' . $strLink . '</div>';
	}
	return '<div style="border:2px solid #c00; background:#fde8e8; padding:6px; margin:6px 0"><b>PRIMAL is stopped: a disk is at or above the stop level of '
		. $intStop . '%.</b> ' . implode('; ', $arrLines) . '.  Nothing is received, processed or sent until it is below ' . $intResume
		. '% (or it is overridden).' . $strLink . '</div>';
}

function Display_Header2() {
	global $conn;
	echo '<H1>PRIMAL Web Interface</H1>';
	echo '<H2>' . htmlspecialchars(gethostname()) . '</H2>';
	echo '<div id="logout">' . htmlspecialchars((string)($_SESSION['login_username'] ?? ''), ENT_QUOTES) . '<br><a href="/primal/logout.php">Logout</a>';
	$query="SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = 'primalarc';";
	$result=$conn->query($query);
	$num_rows = $result->num_rows;
	//HL7 Messages (hl7.php), once there is an HL7 receiver (receiver type 3).
	$resultHl7 = $conn->query("SELECT 1 FROM conf_rec WHERE rec_type = '3' LIMIT 1;");
	if($resultHl7 instanceof mysqli_result && $resultHl7->num_rows > 0 && $_SERVER['PHP_SELF'] != "/primal/hl7.php") {
		echo '<br><a href="/primal/hl7.php">HL7 Messages</a>';
	}
	//Server Overview (overview.php), for security level 254.
	if((int)($_SESSION['login_sec_level'] ?? 0) >= 254 && $_SERVER['PHP_SELF'] != "/primal/overview.php") {
		echo '<br><a href="/primal/overview.php">Server Overview</a>';
	}
	//Audit Log (audit.php), for level 254 and those given it on their account.
	if(fAuditAllowed() && $_SERVER['PHP_SELF'] != "/primal/audit.php") {
		echo '<br><a href="/primal/audit.php">Audit Log</a>';
	}
	if($_SERVER['PHP_SELF'] != "/primal/index.php")	{
		echo '<br><a href="/primal/options.php">Options</a>';
		if($num_rows > 0 && substr($_SESSION['login_sec_bit'], 0, 1) == 1)
		{
			echo '<br><a href="/primal/migration/index.php">Migration</a>';
		}
		echo '<br><a href="/primal/index.php">Main Page</a>';
		//Setup, below Main Page, for those allowed to change it (level 250, as on the study list).
		if((int)($_SESSION['login_sec_level'] ?? 0) >= 250 && $_SERVER['PHP_SELF'] != "/primal/setup.php") {
			echo '<br><a href="/primal/setup.php">Setup</a>';
		}
		echo '</div>';
	} else {
		if($num_rows > 0 && substr($_SESSION['login_sec_bit'], 0, 1) == 1)
		{
			echo '<br><a href="/primal/migration/index.php">Migration</a>';
		}
		echo '<br><a href="/primal/options.php">Options</a></div>';
	}
	echo fDiskBanner();
}

function Display_Servers() {
	//Pop-up that lists servers.
	echo '<button class="open-button" onclick="openForm()">Select Gateway</button>';
	echo '<div class="form-popup" id="myForm">';
	echo '<form action="index.php" class="form-container">';
    echo '<h1>Select Servers to View</h1>';
	echo '<select name="Servers" multiple required>';
	foreach($_SESSION['SERVERS'] AS $strServerName=>$intServerList) {
	  echo '<option value="' . htmlspecialchars($strServerName, ENT_QUOTES) . '">' . htmlspecialchars($strServerName) . '</option>';
	}
	echo '</select>';
    echo '<button type="submit" class="btn">OK</button>';
    echo '<button type="button" class="btn cancel" onclick="closeForm()">Close</button>';
  	echo '</form>';
	echo '</div>';
}

function Display_Footer() {
	echo "<br>";
	global $conn;
	$query="select * from monitor";
	$result = $conn->query($query);
	while($row = mysqli_fetch_assoc($result)) {
		if($row['status'] == "1") {
			echo '<span class="recup">' . htmlspecialchars((string)$row['SCP']) . '</span>';
		} else {
			echo '<span class="recdw">' . htmlspecialchars((string)$row['SCP']) . '</span>';
		}
	}
	echo "<br>";
	//primal.version: the version on the first line, and optionally a date on the second.
	$arrVersion = @file('/etc/primal/primal.version', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
	$strVersion = ($arrVersion !== false && isset($arrVersion[0])) ? trim($arrVersion[0]) : 'unknown';
	echo "Version: " . htmlspecialchars($strVersion) . "<br>";
	if($arrVersion !== false && isset($arrVersion[1]) && trim($arrVersion[1]) !== '') {
		echo "Date: " . htmlspecialchars(trim($arrVersion[1])) . "<br>";
	}
}

function Error_Message($ERR_NUM) {
   //echo "Error Number: $ERR_NUM<BR>";
	echo "<SCRIPT LANGUAGE=\"javascript1.2\">";
	echo 'function poponload()';
	echo '{';
	echo "testwindow= window.open ('error.php?errnum=$ERR_NUM', 'newwindow', 'location=1,status=1,scrollbars=1,width=400,height=100');";
	//echo "testwindow= window.open ('error.php?errnum=$ERR_NUM', 'newwindow', config='height=100, width=400, toolbar=no, menubar=no, scrollbars=no, resizable=no,  location=no, directories=no, status=no')";
	echo 'testwindow.moveTo(0,0);';
	echo '}';
   echo "</SCRIPT>";
}

//Logins and user changes go to PHP's error log (php-fpm: /var/log/php-fpm/www-error.log), which the web
//server can always write.  The old logs/ folder under the web root was never created by the install.
function write_to_log($message1) {
    $strUser = isset($_SESSION['login_username']) ? $_SESSION['login_username'] : '-';
    error_log("PRIMAL web: user " . str_replace(array("\r", "\n"), ' ', $strUser) . ": " . str_replace(array("\r", "\n"), ' ', $message1));
}

function Sort_Data($studies, $sort_column, $sort_order) {
if ($sort_column == 0 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['tstartrec'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 0 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['tstartrec'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 1 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pname'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 1 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pname'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 2 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pid'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 2 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pid'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 3 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['paccn'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 3 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['paccn'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 4 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pdob'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 4 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pdob'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 5 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pmod'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 5 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['pmod'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 6 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['sdatetime'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 6 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['sdatetime'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 7 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['tendrec'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 7 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['tendrec'];
		}
		array_multisort($price, SORT_DESC, $studies);
	} elseif ($sort_column == 8 && $sort_order == 0) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['rec_images'];
		}
		array_multisort($price, SORT_ASC, $studies);
	} elseif ($sort_column == 8 && $sort_order == 1) {
		$price = array();
		foreach ($studies as $key => $row)
		{
			$price[$key] = $row['rec_images'];
		}
		array_multisort($price, SORT_DESC, $studies);
	}
	return $studies;
}

function Check_Input($sort_column, $sort_order, $tempvar, $tempvar2) {
	$query="select a.puid, a.pname, a.pid, a.pdob, a.pmod, a.sdatetime, r.tstartrec, r.tendrec, r.rec_images, r.rerror, r.senderAET, p.tstartproc, p.tendproc, p.perror, s.tdest, s.tstartsend, s.tendsend, s.timages, s.serror, t.AccessionNum, t.StudyDate, t.StudyModType from patient as a left join receive as r on a.puid = r.puid left join process as p on a.puid = p.puid left join send as s on a.puid = s.puid left join study as t on a.puid = t.puid";
	if(isset($_POST['reset'])) {
		$query = $query . " limit 100;";
		unset($_POST['input_startdt']);
		unset($_POST['input_enddt']);
		unset($_POST['input_pname']);
		unset($_SESSION['cached_query']);
		unset($_SESSION['input_startdt']);
		unset($_SESSION['input_enddt']);
		unset($_SESSION['input_pname']);
		unset($_SESSION['input_pid']);
		unset($_SESSION['input_accn']);
		return $query;
	}
	if ($_POST['input_startdt'] != "*" && $_POST['input_startdt'] != NULL) {
		//have to validate the date format
		//Must be YYYY-MM-DD HH:MM:SS
		$query = $query . " where r.tstartrec between '" . $_POST['input_startdt'] . "' and '" . $_POST['input_enddt'] . "' ";
		$_SESSION['input_startdt']=$_POST['input_startdt'];
		$_SESSION['input_enddt']=$_POST['input_enddt'];
		$bAdded = TRUE;
	}
	if ($_POST['input_pname'] != "*" && $_POST['input_pname'] != NULL) {
		if($bAdded === TRUE)
		{
			$query = $query . " and";
		}
		$query = $query . " where a.pname like '%" . $_POST['input_pname'] . "%'";
		$_SESSION['input_pname']=$_POST['input_pname'];
		$bAdded = TRUE;
	}
	if ($_POST['input_pid'] != "*" && $_POST['input_pid'] != NULL) {
		if($bAdded === TRUE) {
			$query = $query . " and";
		}
		$query = $query . " where a.pid like '%" . $_POST['input_pid'] . "%'";
		$_SESSION['input_pid']=$_POST['input_pid'];
		$bAdded = TRUE;
	}
	if ($_POST['input_accn'] != "*" && $_POST['input_accn'] != NULL) {
		if($bAdded === TRUE) {
			$query = $query . " and";
		}
		$query = $query . " where t.AccessionNum like '%" . $_POST['input_accn'] . "%'";
		$_SESSION['input_accn']=$_POST['input_accn'];
		$bAdded = TRUE;
	}
	//echo "Query in funciton = " . $query . "<br/>";
	$query = $query . " order by " . $sort_column . " " . $sort_order;
	$_SESSION['cached_query']=$query;
	return $query;
}

function in_array_r($needle, $haystack, $strict = false) {
    foreach ($haystack as $item) {
        if (($strict ? $item === $needle : $item == $needle) || (is_array($item) && in_array_r($needle, $item, $strict))) {
            return true;
        }
    }

    return false;
}

function Sanatize_Input($strInput, $intType, $intLength) {
	global $strReturn;

	$intError=0;
	if(!is_numeric($intType))
		$intError=1;
	if(!is_numeric($intLength))
		$intError=2;
	if(($intLength < 3) || ($intLength > 255))
		$intError=2;
	if(strlen($strInput) > $intLength) {
		$intError=3;
		$strInput=substr($strInput, 0, ($intLength -1));
	}
	$strTemp=preg_replace("/[^a-zA-Z0-9 \-_]/", "", $strInput);
	if(strcmp($strInput, $strTemp) !== 0)
		$intError=4;

	$strInput=$strTemp;
	$strInput=strtoupper($srInput);
	$strInput=trim($strInput);

	$strReturn=$strInput;
	return $intError;
}

//Sends the browser to error.php when the database's layout (DBVER in the config table) is not the one these
//pages are written for (PRIMAL_DBVER, at the top of this file): the fix is "primal_db upgrade" on the server.
function Check_DB_Version() {
	global $conn;
	$result = $conn->query("SELECT conf_value FROM config WHERE conf_name = 'DBVER' ORDER BY id DESC LIMIT 1;");
	if($result === false || $result->num_rows == 0) {
		header('Location: error.php?e=4&c=' . PRIMAL_DBVER);
		exit;
	}
	$row = $result->fetch_assoc();
	if((string)$row['conf_value'] !== (string)PRIMAL_DBVER) {
		header('Location: error.php?e=2&' . http_build_query(array('d' => $row['conf_value'], 'c' => PRIMAL_DBVER)));
		exit;
	}
}

//prim_server runs as the systemd service prim_server.service.  The pages reach it through
//PRIMAL_BIN/prim_service_web (primal-web), the one program the web server may run outside SELinux's
//limits (primal_selinux labels it): status reads systemd; start, stop and restart go through sudo, which
//allows apache exactly those commands (/etc/sudoers.d/primal).  --no-block returns at once, so the page
//doesn't wait while prim_server finishes its current work; the page then refreshes until it has settled.
function fPrimServerStatus() {
	$arrStatus = array('ActiveState' => 'unknown', 'SubState' => '', 'MainPID' => '0',
		'ActiveEnterTimestamp' => '', 'InactiveEnterTimestamp' => '', 'Result' => '', 'LoadState' => '');
	$arrOut = array();
	$intRet = 0;
	exec(PRIMAL_BIN . '/prim_service_web status 2>&1', $arrOut, $intRet);
	foreach($arrOut as $strLine) {
		$intPos = strpos($strLine, '=');
		if($intPos !== false && array_key_exists(substr($strLine, 0, $intPos), $arrStatus)) {
			$arrStatus[substr($strLine, 0, $intPos)] = substr($strLine, $intPos + 1);
		}
	}
	return $arrStatus;
}

//$strAction is start, stop or restart.  Returns '' on success, otherwise the error to show.
function fPrimServerControl($strAction) {
	if(!in_array($strAction, array('start', 'stop', 'restart'), true)) {
		return 'Unknown action.';
	}
	$arrOut = array();
	$intRet = 0;
	exec(PRIMAL_BIN . '/prim_service_web ' . $strAction . ' 2>&1', $arrOut, $intRet);
	if($intRet != 0) {
		$strError = trim(implode("\n", $arrOut));
		if(strpos($strError, 'password') !== false || strpos($strError, 'not allowed') !== false) {
			$strError .= "\nThe web server isn't allowed to control prim_server.  Check /etc/sudoers.d/primal (from the primal-web package).";
		} elseif(strpos($strError, 'PAM') !== false || strpos($strError, 'Permission denied') !== false) {
			$strError .= "\nSELinux may be blocking it: as root, run /opt/primal/bin/primal_selinux.";
		}
		return $strError;
	}
	//Goes to the system journal (journalctl -t primal-web).
	openlog('primal-web', LOG_PID, LOG_USER);
	syslog(LOG_NOTICE, 'prim_server ' . $strAction . ' requested by web user ' . $_SESSION['login_username'] . ' from ' . $_SERVER['REMOTE_ADDR'] . '.');
	closelog();
	fAudit('service', '', $strAction . ' requested');
	return '';
}

//How prim_server reads a tag rule's condition and action rule by its operator (fRuleCondMatch, fRuleNewValue),
//as paragraphs for the rule notes pop-up on setup.php and setup_test.php.
//----- Archived studies.  A study sent to an Archive destination (send type 4) has a copy there, encrypted
//unless that destination's "Encrypt on store?" is No.  Once retention removes its files from this server,
//prim_server can bring that copy back (decrypting it if it is encrypted) into the receiver's sent folder
//(archive_restore): a resend does it by itself; viewing or editing asks first.

//Where studies stand (receive.status), as $strGroup => array of studies, each array('letter', 'text', 'gone', 'stuck',
//'error', 'retry').  $strWhere and $strGroup are SQL on receive AS r.  The letter is the last step the study
//finished, and its folder says where it is: a study that finished a step and is still in the folder before the next
//one is stuck (its move failed).
function fStudyStates($strWhere, $strGroup = 'r.puid') {
	global $conn;
	$arrStates = array();
	$result = $conn->query('SELECT ' . $strGroup . ' AS g, r.puid, r.status, r.complete AS rdone, r.rerror, r.edit_of, r.anon_of, r.move_error, r.move_retry,'
		. ' p.complete AS pdone, p.perror, TIMESTAMPDIFF(SECOND, p.tendproc, NOW()) AS page, c.rec_dir, c.proc_dir, c.out_dir,'
		. ' (SELECT i.ilocation FROM image AS i WHERE i.puid = r.puid AND i.servername = r.servername LIMIT 1) AS loc,'
		. " (SELECT CONCAT_WS(',', COUNT(*), COALESCE(SUM(s.complete = 0 OR s.complete > 4), 0), COALESCE(SUM(s.complete = 2), 0),"
		. ' COALESCE(TIMESTAMPDIFF(SECOND, MAX(s.tendsend), NOW()), 0)) FROM send AS s WHERE s.puid = r.puid AND s.servername = r.servername) AS sends'
		. ' FROM receive AS r LEFT JOIN process AS p ON p.puid = r.puid AND p.servername = r.servername'
		. ' LEFT JOIN conf_rec AS c ON c.conf_rec_id = r.rec_id WHERE ' . $strWhere . ' ORDER BY r.tstartrec, r.id');
	$fDir = function($strDir) {
		return rtrim(preg_replace('#/+#', '/', trim((string)$strDir)), '/');
	};
	while($result && ($row = $result->fetch_assoc())) {
		list($intSends, $intWaiting, $intFailed, $intSentAge) = array_map('intval', explode(',', (string)$row['sends']));
		$strIn = $fDir(dirname($fDir($row['loc'])));
		$strAt = (string)$row['status'];
		$bDone = (int)$row['pdone'] == 1;
		$bCopy = (string)$row['edit_of'] != '' || (string)$row['anon_of'] != '';
		$strStuck = '';
		$bIn = function($strField) use ($row, $strIn, $fDir) {
			return $strIn != '' && $strIn === $fDir($row[$strField]);
		};
		if($strAt == 'r' && (int)$row['rdone'] == 1 && $row['pdone'] === null && $bIn('rec_dir')) {
			$strStuck = 'Finished receiving, but could not be moved to processing';
		} elseif(($strAt == 'p' || $strAt == 's') && $bDone && $bIn('proc_dir')) {
			$strStuck = 'Finished processing, but could not be moved to outbound';
		} elseif(($strAt == 'p' || $strAt == 's') && $bIn('out_dir') && $intWaiting == 0
			&& (($intSends > 0 && $intSentAge > 120) || ($intSends == 0 && $bDone && !$bCopy && (int)$row['page'] > 120))) {
			$strStuck = ($strAt == 's') ? 'Sent, but could not be moved to the sent folder'
				: ($intSends > 0 ? 'Every send failed, and it could not be moved to the error folder' : 'Nothing to send, but it could not be moved to the sent folder');
		}
		$strFailed = $intFailed > 0 ? ', ' . $intFailed . ' send' . ($intFailed == 1 ? '' : 's') . ' failed' : '';
		$arrText = array('' => (int)$row['rdone'] == 0 ? 'Receiving' : 'Receiving failed',
			'r' => (int)$row['perror'] ? 'Received, but processing failed' : ($row['pdone'] === null ? 'Received' : 'Received, being processed'),
			'p' => $intWaiting > 0 ? 'Processed, waiting to be sent' . $strFailed : ($intSends > 0 ? 'Processed, but every send failed'
				: ($bCopy ? 'Not sent yet' : ((int)$row['perror'] ? 'Processed, but queueing its sends failed' : 'Processed, not sent (no destinations)'))),
			's' => 'Sent' . ($intWaiting > 0 ? ', ' . $intWaiting . ' more waiting' : '') . $strFailed,
			'x' => 'Purged: its files were removed, and there is no archive copy', 'a' => 'Purged: its files were removed; it can be restored from the archive',
			'm' => 'Missing: its files should be on the server, but are not', 'd' => 'Deleted');
		$arrStates[$row['g']][] = array('letter' => $strAt, 'text' => $strStuck != '' ? $strStuck : ($arrText[$strAt] ?? $strAt),
			'gone' => fStatusGone($strAt), 'stuck' => $strStuck != '', 'error' => (string)$row['move_error'], 'retry' => (int)$row['move_retry'] == 1);
	}
	return $arrStates;
}
//Whether a receive.status says the study's files aren't on its server: x, a, m and d all behave the same.
function fStatusGone($strStatus) {
	return in_array((string)$strStatus, array('x', 'a', 'm', 'd'), true);
}
//Whether the study's files are where they should be: '' they are, or a status they aren't (x, a, m, d).  A study whose
//folder isn't there is marked missing (m), whatever the reason.
//Another server's folders can't be checked from here: its status is taken as it is.
function fStudyFilesGone($strPUID, $strServer, $strLocation, $bThisServer) {
	global $conn;
	$strWhere = " WHERE r.puid = '" . $conn->real_escape_string($strPUID) . "' AND r.servername = '" . $conn->real_escape_string($strServer) . "'";
	$fNow = function() use ($conn, $strWhere) {
		$result = $conn->query('SELECT r.status, (SELECT i.ilocation FROM image AS i WHERE i.puid = r.puid AND i.servername = r.servername LIMIT 1) AS loc FROM receive AS r' . $strWhere . ' LIMIT 1;');
		return $result ? ($result->fetch_assoc() ?? array()) : array();
	};
	$strStatus = (string)($fNow()['status'] ?? '');
	if(fStatusGone($strStatus)) {
		return $strStatus;
	}
	if($strLocation == '') {
		return 'x';
	}
	if(!$bThisServer || is_dir($strLocation)) {
		return '';
	}
	//Not there.  Looked at again after a moment, in case prim_server is just moving it.
	sleep(1);
	clearstatcache();
	$arrNow = $fNow();
	if(($arrNow['loc'] ?? '') !== $strLocation || is_dir($strLocation)) {
		return '';   //It was just moved.
	}
	$conn->query("UPDATE receive AS r SET r.status = 'm'" . $strWhere . " AND r.status = '" . $conn->real_escape_string((string)($arrNow['status'] ?? '')) . "' AND r.complete = 1;");
	return 'm';
}
//Whether the study was sent to an Archive destination, so there is a copy to restore.
function fStudyArchived($strPUID) {
	global $conn;
	try {
		$result = $conn->query("SELECT 1 FROM send s JOIN conf_send c ON c.conf_send_id = s.tdestnum WHERE s.puid = '"
			. $conn->real_escape_string($strPUID) . "' AND s.complete = 1 AND c.send_type = '4' LIMIT 1;");
	} catch(Throwable $e) {
		return false;
	}
	return ($result instanceof mysqli_result && $result->num_rows > 0);
}
//Whether its archive copy is encrypted: true unless every Archive destination it was sent to has
//"Encrypt on store?" No (send_encrypt 2).
function fStudyArchiveEncrypted($strPUID) {
	global $conn;
	try {
		$result = $conn->query("SELECT 1 FROM send s JOIN conf_send c ON c.conf_send_id = s.tdestnum WHERE s.puid = '"
			. $conn->real_escape_string($strPUID) . "' AND s.complete = 1 AND c.send_type = '4' AND c.send_encrypt <> 2 LIMIT 1;");
	} catch(Throwable $e) {
		return true;
	}
	return !($result instanceof mysqli_result) || $result->num_rows > 0;
}
//The study's latest restore request (id, status, message, trequest, tdone), or null.  status 0 waiting,
//1 decrypting, 2 done, 3 failed.
function fStudyRestore($strPUID) {
	global $conn;
	try {
		$result = $conn->query("SELECT id, status, message, trequest, tdone FROM archive_restore WHERE puid = '"
			. $conn->real_escape_string($strPUID) . "' ORDER BY id DESC LIMIT 1;");
	} catch(Throwable $e) {
		return null;
	}
	return ($result instanceof mysqli_result) ? $result->fetch_assoc() : null;
}
//Queue a restore of the study for the server that holds it ($strReason view or edit).  Returns '' or why not.
function fQueueRestore($strPUID, $strServer, $strReason) {
	global $conn;
	$arrLast = fStudyRestore($strPUID);
	if($arrLast !== null && (int)$arrLast['status'] < 2) {
		return '';   //Already waiting.
	}
	try {
		$bOK = $conn->query("INSERT INTO archive_restore SET puid = '" . $conn->real_escape_string($strPUID) . "', servername = '"
			. $conn->real_escape_string($strServer != '' ? $strServer : fPrimalServerName()) . "', reason = '"
			. $conn->real_escape_string(substr($strReason, 0, 8)) . "', trequest = NOW(), requested_by = '"
			. $conn->real_escape_string(substr((string)($_SESSION['loginid'] ?? ''), 0, 36)) . "', status = 0;");
	} catch(Throwable $e) {
		return $e->getMessage();
	}
	if($bOK) {
		fAudit('restore', $strPUID, 'to ' . $strReason);
	}
	return $bOK ? '' : $conn->error;
}
//The question and button for an archived study whose files aren't here: "decrypt it?", or how the
//decrypting is going.  $strAction is the page to post to; the form posts restore=1.
function fRestorePrompt($strPUID, $strAction, $strWhat) {
	$arrLast = fStudyRestore($strPUID);
	$bEnc = fStudyArchiveEncrypted($strPUID);
	$strVerb = $bEnc ? 'Decrypt' : 'Restore';
	$strOut = '';
	if($arrLast !== null && (int)$arrLast['status'] < 2) {
		return '<p><b>' . ($bEnc ? 'Decrypting' : 'Restoring') . ' the archived copy of this study' . ((int)$arrLast['status'] == 0 ? ' (waiting for prim_server)' : '')
			. '...</b>  This page updates when it is done.</p>';
	}
	if($arrLast !== null && (int)$arrLast['status'] == 3) {
		$strOut .= '<p style="color:#c00">The last try to ' . strtolower($strVerb) . ' it failed: ' . htmlspecialchars((string)$arrLast['message'], ENT_QUOTES) . '</p>';
	}
	$strOut .= '<form method="post" action="' . htmlspecialchars($strAction, ENT_QUOTES) . '">'
		. '<p>This study\'s files are no longer on the server, but ' . ($bEnc ? 'an encrypted copy' : 'a copy') . ' is in the archive.  '
		. $strVerb . ' it to ' . htmlspecialchars($strWhat, ENT_QUOTES) . '? '
		. '<button type="submit" name="restore" value="1" onclick="return confirm(\'' . $strVerb . ' the archived copy of this study back onto the server?  '
		. 'It stays there until the receiver\\\'s retention removes it again.\');">' . $strVerb . '</button></p></form>';
	return $strOut;
}

function Rule_Notes_HTML() {
	return '<p><b>Rule Condition</b>, by Operator Type:</p><ul>'
		. '<li><b>regex</b>: a Perl-compatible regex (PCRE2), matched against the tag value. Case-sensitive; start with (?i) to ignore case. Example: ^DOE matches DOE^JOHN.</li>'
		. '<li><b>equals, !equals, contains, !Contains, Begins, !Begins</b>: the condition as plain text, case-sensitive (no regex).</li>'
		. '<li><b>&gt; and &lt;</b>: compared as numbers when the value and the condition are both numbers, otherwise as text.</li>'
		. '<li><b>All</b>: every value matches.</li>'
		. '<li><b>script</b> can\'t be used in a tag rule: the rule is skipped.</li></ul>'
		. '<p><b>Action Rule</b> (Modify), when the condition matches:</p><ul>'
		. '<li><b>regex</b>: the tag is set to its value with every match replaced by the Action Rule: $1 or ${1} inserts a captured group, $0 the whole match, $$ a literal $. Example: ^(DOE)\^(.*) with $2 $1 turns DOE^JOHN into JOHN DOE.</li>'
		. '<li><b>Any other operator</b>: the tag is set to the Action Rule exactly as written.</li></ul>'
		. '<p><b>Pass, Drop and Stop</b> work on each file on its own, when the condition matches:</p><ul>'
		. '<li><b>Pass</b>: the file is sent.</li>'
		. '<li><b>Drop</b>: the file is not sent: once all the rules have run it gets a .dropped extension and stays in the study folder.</li>'
		. '<li>The <b>first</b> Pass or Drop that matches a file decides; a later Pass or Drop is ignored (a destination\'s own rules can\'t undo one for all destinations).  The other rules after it, such as Modify, still run.</li>'
		. '<li><b>Stop</b>: no more rules run on the file (including the destination rules).  Whatever Pass or Drop decided so far stands.</li></ul>'
		. '<p><b>SR-&gt;SC</b>: when the file is a structured report (e.g. a dose report), its content is made into Secondary Capture images added to the study as a new series, so a PACS viewer shows it with the images.  The SR itself is still sent.  The Action Value, if given, is the new series\' description; left empty, the report\'s own title is used.  Usual rule: tag (0008,0060), equals, SR.</p>';
}
?>
