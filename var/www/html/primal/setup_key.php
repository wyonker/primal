<?php
	//License GPLv3
	//Version 1.00.02
	//2026-12-23
	//The encryption key (security level 254): where the master key that encrypts archived studies is, and
	//moving it to a key server (another server's MariaDB) and back.  The page only queues requests
	//(key_request); prim_server does them (fKeyRequests), since it is the one that uses the key.
	//
	//Moving the key away needs an admin login on the key server, typed here once.  prim_server uses it to
	//store the key there (database primal_keys, a table for this server) and make a login that can only
	//read that table, only from this server, only over TLS; then it wipes the admin password from the
	//request.  Only that read-only login is saved here (config rows key_*, which setup_db.php never shows).
	//Once the key reads back the same through it, this server reads the key from there and its own copy
	//is removed.  Moving it back does the reverse, and (with the admin login) removes the copy there.
session_start();
require_once('config.php');
require_once('functions.php');
Display_Header();

if(!isset($_SESSION['active']) || $_SESSION['active'] != '1') {
	header("Location: login.php");
	exit();
}
define('KEY_LEVEL', 254);
function fKH($strValue) {
	return htmlspecialchars((string)$strValue, ENT_QUOTES);
}
if((int)($_SESSION['login_sec_level'] ?? 0) < KEY_LEVEL) {
	echo '<HTML><HEAD><TITLE>PRIMAL Web Interface</TITLE><link rel="stylesheet" href="default.css"></HEAD><BODY>';
	echo '<p>The encryption key page needs security level ' . KEY_LEVEL . '.  <a href="setup.php">Back to Setup</a></p></BODY></HTML>';
	exit();
}
function fKeyRows($strQuery) {
	global $conn;
	try {
		$result = $conn->query($strQuery);
	} catch(Throwable $e) {
		return null;
	}
	return ($result instanceof mysqli_result) ? $result->fetch_all(MYSQLI_ASSOC) : null;
}

$strServer = fPrimalServerName();
if(empty($_SESSION['key_token'])) {
	$_SESSION['key_token'] = bin2hex(random_bytes(16));
}

//Where the key is now.
$arrConf = array();
foreach(fKeyRows("SELECT conf_name, conf_value FROM config WHERE conf_name = 'MK' OR conf_name LIKE 'key\\_%';") ?? array() as $arrRow) {
	$arrConf[$arrRow['conf_name']] = $arrRow['conf_value'];
}
$bRemote = (($arrConf['key_host'] ?? '') != '');
$bLocal = !$bRemote && isset($arrConf['MK']) && $arrConf['MK'] != '';
$arrRequests = fKeyRows("SELECT id, action, khost, kport, requested_by, trequest, tdone, status, message FROM key_request"
	. " WHERE servername = '" . $conn->real_escape_string($strServer) . "' ORDER BY id DESC LIMIT 10;");
$bTable = ($arrRequests !== null);
$arrRequests = $arrRequests ?? array();
$bBusy = false;
foreach($arrRequests as $arrRow) {
	if((int)$arrRow['status'] < 2) {
		$bBusy = true;
	}
}

//The forms: check, move away, move back.  Each queues a key_request row.
$strError = '';
if($_SERVER['REQUEST_METHOD'] == 'POST') {
	$strAction = (string)($_POST['action'] ?? '');
	$strHost = trim((string)($_POST['khost'] ?? ''));
	$strPort = trim((string)($_POST['kport'] ?? '3306'));
	$strCa = trim((string)($_POST['kca'] ?? ''));
	$strAdmin = trim((string)($_POST['admin_user'] ?? ''));
	$strAdminPass = (string)($_POST['admin_pass'] ?? '');
	if(!isset($_POST['token']) || !hash_equals($_SESSION['key_token'], (string)$_POST['token'])) {
		$strError = 'The request expired.  Please try again.';
	} elseif(!$bTable) {
		$strError = 'The database has no key_request table yet: run primal_db upgrade (install.bash does).';
	} elseif($bBusy) {
		$strError = 'A request is still being done.  Wait for it to finish.';
	} elseif(!in_array($strAction, array('check', 'away', 'back'), true)) {
		$strError = 'Unknown action.';
	} elseif($strAction == 'away' && !$bLocal) {
		$strError = $bRemote ? 'The key is already on a key server.  Move it back first.' : 'There is no key on this server to move.';
	} elseif($strAction == 'away' && !preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $strHost)) {
		$strError = 'Type the key server\'s host name or address.';
	} elseif($strAction == 'away' && strcasecmp($strHost, 'localhost') == 0 || $strAction == 'away' && in_array($strHost, array('127.0.0.1', '::1'), true)) {
		$strError = 'The key server must be another server, not this one.';
	} elseif($strAction == 'away' && (!ctype_digit($strPort) || (int)$strPort < 1 || (int)$strPort > 65535)) {
		$strError = 'The port must be a number from 1 to 65535.';
	} elseif($strAction == 'away' && $strCa != '' && !preg_match('/^\/[A-Za-z0-9._\/-]{1,63}$/', $strCa)) {
		$strError = 'The CA file must be a full path on this server (letters, digits, . _ - and /, up to 64 characters).';
	} elseif($strAction == 'away' && ($strAdmin == '' || $strAdminPass == '')) {
		$strError = 'Type the key server\'s admin login and password.  They are used once and not kept.';
	} elseif($strAction == 'back' && !$bRemote) {
		$strError = 'The key is already on this server.';
	} elseif(strlen($strAdmin) > 80 || strlen($strAdminPass) > 128) {
		$strError = 'The admin login or password is too long.';
	} else {
		$bOK = $conn->query("INSERT INTO key_request SET servername = '" . $conn->real_escape_string($strServer) . "', action = '" . $strAction . "'"
			. ($strAction == 'away' ? ", khost = '" . $conn->real_escape_string($strHost) . "', kport = " . (int)$strPort . ", kca = '" . $conn->real_escape_string($strCa) . "'" : "")
			. ", admin_user = '" . $conn->real_escape_string($strAdmin) . "', admin_pass = '" . $conn->real_escape_string($strAdminPass) . "'"
			. ", trequest = NOW(), requested_by = '" . $conn->real_escape_string(substr((string)($_SESSION['loginid'] ?? ''), 0, 36)) . "', status = 0;");
		if($bOK) {
			fAudit('key', '', array('check' => 'check requested', 'away' => 'move to key server ' . $strHost . ' requested', 'back' => 'move back to this server requested')[$strAction]);
			header("Location: setup_key.php");
			exit();
		}
		$strError = 'The request could not be queued: ' . $conn->error;
	}
	$strAdminPass = '';
}

echo '<HTML><HEAD><TITLE>PRIMAL Web Interface</TITLE><link rel="stylesheet" href="default.css">';
echo '<style> h2, h3, p, form { text-align: center; } .keynote { font-size: 12px; color: #555; } </style>';
if($bBusy) {
	echo '<meta http-equiv="refresh" content="3">';
}
echo '</HEAD><BODY>';
Display_Header2();
echo '<H2>Encryption Key</H2>';
echo '<p class="keynote">The master key encrypts every study sent to an Archive destination.  Without it those archive copies can never be read again.</p>';
if($strError != '') {
	echo '<h3 style="color:#c00">' . fKH($strError) . '</h3>';
}

echo '<H3>Where the key is</H3>';
echo '<table border="1" cellpadding="4">';
if($bRemote) {
	echo '<tr><th align="left">Key server</th><td>' . fKH($arrConf['key_host'] . ':' . ($arrConf['key_port'] ?? '3306')) . '</td></tr>';
	echo '<tr><th align="left">Stored in</th><td>database primal_keys, table ' . fKH($arrConf['key_table'] ?? '?') . '</td></tr>';
	echo '<tr><th align="left">Read as</th><td>' . fKH($arrConf['key_user'] ?? '?') . ' (can only read that table, from this server, over TLS)</td></tr>';
	echo '<tr><th align="left">CA file</th><td>' . fKH(($arrConf['key_ca'] ?? '') != '' ? $arrConf['key_ca'] : 'none (the connection is encrypted, but the key server\'s certificate isn\'t checked)') . '</td></tr>';
	echo '<tr><th align="left">On this server</th><td>No copy</td></tr>';
} elseif($bLocal) {
	echo '<tr><th align="left">Key</th><td>In this server\'s database (primal.config, row MK)</td></tr>';
} else {
	echo '<tr><td><b style="color:#c00">There is no encryption key yet.</b>  Archive sends fail (and retry) until there is one.<br>'
		. 'To make one, run on this server:  <code>sudo /opt/primal/bin/primal_setup key</code></td></tr>';
}
echo '</table>';

//Recent requests.
echo '<H3>Requests</H3>';
if(!$bTable) {
	echo '<p>The database has no key_request table yet: run primal_db upgrade (install.bash does).</p>';
} elseif(empty($arrRequests)) {
	echo '<p>None yet.</p>';
} else {
	$arrState = array(0 => 'Waiting for prim_server', 1 => 'Working', 2 => 'Done', 3 => 'Failed');
	$arrActions = array('check' => 'Check', 'away' => 'Move to key server', 'back' => 'Move back here');
	echo '<table border="1" cellpadding="4"><tr><th>Requested</th><th>By</th><th>What</th><th>Status</th><th>Result</th></tr>';
	foreach($arrRequests as $arrRow) {
		$intState = (int)$arrRow['status'];
		$strWhat = ($arrActions[$arrRow['action']] ?? $arrRow['action']) . ($arrRow['action'] == 'away' ? ' ' . $arrRow['khost'] : '');
		echo '<tr><td>' . fKH($arrRow['trequest']) . '</td><td>' . fKH($arrRow['requested_by']) . '</td><td>' . fKH($strWhat) . '</td>'
			. '<td style="color:' . ($intState == 3 ? '#c00' : ($intState == 2 ? 'green' : 'orange')) . '">' . fKH($arrState[$intState] ?? $intState) . '</td>'
			. '<td style="white-space:normal; text-align:left; max-width:600px">' . fKH($arrRow['message']) . '</td></tr>';
	}
	echo '</table>';
}

$strToken = '<input type="hidden" name="token" value="' . fKH($_SESSION['key_token']) . '">';
$strDisabled = $bBusy ? ' disabled' : '';
if($bRemote || $bLocal) {
	echo '<form method="post" action="setup_key.php">' . $strToken . '<p><button type="submit" name="action" value="check"' . $strDisabled . '>Check the key can be read</button></p></form>';
}

if($bLocal) {
	echo '<H3>Move the key to a key server</H3>';
	echo '<p class="keynote">The key server is another server\'s MariaDB (or MySQL), reachable from here on its database port, with TLS on.<br>'
		. 'The admin login is used once, to store the key there and make a read-only login for this server; it is not kept.<br>'
		. 'This server switches to the key server only after the key reads back the same from there; then its own copy is removed.</p>';
	echo '<form method="post" action="setup_key.php" autocomplete="off">' . $strToken;
	echo '<table border="1" cellpadding="4">';
	echo '<tr><th align="left">Key server (host name or address)</th><td><input type="text" name="khost" size="30" maxlength="64"></td></tr>';
	echo '<tr><th align="left">Port</th><td><input type="text" name="kport" size="6" value="3306"></td></tr>';
	echo '<tr><th align="left">CA file on this server (optional)</th><td><input type="text" name="kca" size="30" maxlength="64" placeholder="/etc/primal/keyserver-ca.pem"></td></tr>';
	echo '<tr><th align="left">Admin login on the key server</th><td><input type="text" name="admin_user" size="20" maxlength="80"></td></tr>';
	echo '<tr><th align="left">Admin password</th><td><input type="password" name="admin_pass" size="20" maxlength="128" autocomplete="new-password"></td></tr>';
	echo '</table><p><button type="submit" name="action" value="away"' . $strDisabled
		. ' onclick="return confirm(\'Move the encryption key to the key server?  This server then reads it from there, and its own copy is removed.\');">Move the key</button></p></form>';
}
if($bRemote) {
	echo '<H3>Move the key back to this server</H3>';
	echo '<p class="keynote">The key is copied back into this server\'s database, and read from here again.<br>'
		. 'With an admin login on the key server, its copy there and the read-only login are removed too; without one they stay, to be removed by hand.</p>';
	echo '<form method="post" action="setup_key.php" autocomplete="off">' . $strToken;
	echo '<table border="1" cellpadding="4">';
	echo '<tr><th align="left">Admin login on ' . fKH($arrConf['key_host']) . ' (optional)</th><td><input type="text" name="admin_user" size="20" maxlength="80"></td></tr>';
	echo '<tr><th align="left">Admin password</th><td><input type="password" name="admin_pass" size="20" maxlength="128" autocomplete="new-password"></td></tr>';
	echo '</table><p><button type="submit" name="action" value="back"' . $strDisabled
		. ' onclick="return confirm(\'Move the encryption key back to this server?\');">Move the key back</button></p></form>';
}
echo '<p class="keynote">Keep an offline copy of the key (printed and locked away, or on an encrypted USB stick at another site).  '
	. 'If the key is lost, the archive copies can\'t be decrypted.  To show it, on the server that holds it (for this server\'s database): '
	. '<code>sudo mysql -N -e "SELECT conf_value FROM primal.config WHERE conf_name = \'MK\';"</code></p>';

Display_Footer();
echo '</BODY></HTML>';
?>
