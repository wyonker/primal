<?php
	//License GPLv3
	//Version 2.00.01
	//2026-12-23
	//Written by Will Yonker
	//The guided setup of a new server, after its packages are installed.  config.php sends here while it still has the
	//packaged placeholder login, and the login page while the setup isn't finished.
	//The page never runs anything as root: it shows the commands (/opt/primal/bin/primal_setup) for someone with root
	//to run, and goes on when they click Next.  It doesn't watch for the database: step 2 is the first to use it.
	//  1  the command that creates the databases and prints a one-time code
	//  2  the code (config row setup_code, its SHA-256; 10 tries, 24 hours).  Whoever has it was given it by root, so
	//     nobody else who finds the page first can set primal's password.
	//  3  the server's name, and primal's password and email
	//  4  encryption: the disk warning, and the key for archived studies
	//  5  AD logins
	//  6  the command that writes the name and AD settings and starts prim_server; it removes the code's row, which
	//     ends the setup: the login page opens and this page does nothing more.
	//The name and AD settings are kept in config rows (setup_name, setup_ad...) until that last command: it checks
	//them again, shows them to whoever runs it, and asks before it writes them.  So a lost session loses no answers.
session_start();
header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
header( "Cache-Control: no-cache, must-revalidate" );
header( "Pragma: no-cache" );

define('NS_TOOL', '/opt/primal/bin/primal_setup');
define('NS_TRIES', 10);
//config.conf_value's length.
define('NS_MAXLEN', 256);

//The database, when it is there: not through config.php, which would send back here.
//PHP 8.0 (EL9) doesn't throw database errors unless asked; later versions do.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$conn = null;
$DBUser = 'test';
if(!preg_match('/^[ \t]*\$DBUser[ \t]*=[ \t]*"test"/m', (string)@file_get_contents('/etc/primal/config.php'))) {
	include '/etc/primal/config.php';
}
if(!($conn instanceof mysqli) && $DBUser !== 'test') {
	try {
		$conn = new mysqli($DBHost, $DBUser, $DBPass, $DBName);
	} catch(Throwable $e) {
		$conn = null;
	}
}
if($conn === null) {
	unset($conn);
}
require_once('functions.php');

function fNH($strValue) {
	return htmlspecialchars((string)$strValue, ENT_QUOTES);
}
//A config row's value, '' when there is none, null when the database can't be read.
function fNsConfig($strName) {
	global $conn;
	if(!(($conn ?? null) instanceof mysqli)) {
		return null;
	}
	try {
		$stmt = $conn->prepare("SELECT conf_value FROM config WHERE conf_name = ?");
		$stmt->bind_param("s", $strName);
		$stmt->execute();
		$row = $stmt->get_result()->fetch_assoc();
		return $row ? (string)$row['conf_value'] : '';
	} catch(Throwable $e) {
		return null;
	}
}
//Saves answers as config rows for "primal_setup finish": all of them, or none.  Its SETUP_ROWS lists the names.
function fNsSave($arrValues) {
	global $conn;
	$conn->begin_transaction();
	$stmt = $conn->prepare("INSERT INTO config (conf_name, conf_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE conf_value = VALUES(conf_value)");
	foreach($arrValues as $strName => $strValue) {
		$stmt->bind_param("ss", $strName, $strValue);
		$stmt->execute();
	}
	$conn->commit();
}
function fNsGo($intStep, $strError = '') {
	$_SESSION['ns_error'] = $strError;
	header('Location: newsetup.php?step=' . (int)$intStep);
	exit();
}
//The server's name already in primal.db, or ''.
function fNsServerName() {
	$strFile = @file_get_contents('/etc/primal/primal.db');
	return ($strFile !== false && preg_match('/^[ \t]*SERVERNAME[ \t]*=[ \t]*([A-Za-z0-9._-]{1,64})[ \t\r]*$/m', $strFile, $m)) ? $m[1] : '';
}
function fNsNameOK($strName) {
	return preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $strName) === 1 && stripos($strName, 'localhost') !== 0;
}
function fNsPrimalReady() {
	global $conn;
	$row = $conn->query("SELECT active, email FROM user WHERE loginid = 'primal'")->fetch_assoc();
	return $row && (int)$row['active'] == 1 && trim((string)$row['email']) !== '';
}
function fNsSavedAd() {
	$arrAd = array();
	foreach(array('domain', 'short', 'base', 'server', 'ca') as $strField) {
		$arrAd[$strField] = (string)fNsConfig('setup_ad_' . $strField);
	}
	return $arrAd;
}
function fNsHaveKey() {
	return (string)fNsConfig('MK') !== '' || (string)fNsConfig('key_host') !== '';
}
function fNsCommand($strCommand) {
	return '<pre class="cmd">' . fNH($strCommand) . '</pre>';
}

$intStep = (int)($_GET['step'] ?? 1);
if($intStep < 1 || $intStep > 6) {
	$intStep = 1;
}
$arrNs = is_array($_SESSION['ns'] ?? null) ? $_SESSION['ns'] : array();
$strError = (string)($_SESSION['ns_error'] ?? '');
unset($_SESSION['ns_error']);

//Steps 3 to 6 need the code entered in this session, and still the current one.
if($intStep >= 3) {
	$strCode = fNsConfig('setup_code');
	if($strCode === '') {
		//Finished (or never a new server).
		unset($_SESSION['ns']);
		header('Location: login.php');
		exit();
	}
	if($strCode === null) {
		fNsGo(1, 'The setup page can\'t read PRIMAL\'s database.  Check that MariaDB is running, then run step 1\'s command again.');
	}
	if(!hash_equals($strCode, (string)($arrNs['code'] ?? ''))) {
		fNsGo(2, 'Enter the code first.');
	}
	if($intStep >= 4 && !fNsPrimalReady()) {
		fNsGo(3, 'Set the primal account\'s password and email first.');
	}
}

if($_SERVER['REQUEST_METHOD'] == 'POST') {
	if($intStep == 2) {
		$strTyped = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['code'] ?? '')));
		$strCode = fNsConfig('setup_code');
		if($strCode === null) {
			fNsGo(2, 'The setup page can\'t log in to PRIMAL\'s database.  Run the command of step 1 on the server, and check that it ended with a code.');
		}
		if($strCode === '') {
			fNsGo(2, 'This server isn\'t waiting to be set up: PRIMAL is set up already.  Go to the login page.');
		}
		//Counted before it is checked, so tries made at the same time all count.
		$conn->query("UPDATE config SET conf_value = conf_value + 1 WHERE conf_name = 'setup_tries' AND conf_value < " . (NS_TRIES + 1));
		if((int)fNsConfig('setup_tries') > NS_TRIES || time() > (int)fNsConfig('setup_until')) {
			fNsGo(2, 'That code can\'t be used any more (it lasts 24 hours and ' . NS_TRIES . ' tries).  For a new one, run on the server:  sudo ' . NS_TOOL . ' code');
		}
		if(!hash_equals($strCode, hash('sha256', $strTyped))) {
			fAudit('login_failed', '', 'setup page: wrong code', '(setup)');
			fNsGo(2, 'That isn\'t the code.');
		}
		$conn->query("UPDATE config SET conf_value = '0' WHERE conf_name = 'setup_tries'");
		session_regenerate_id(true);
		$_SESSION['ns'] = array('code' => $strCode);
		fAudit('login', '', 'setup page: code accepted', '(setup)');
		fNsGo(3);
	}
	if($intStep == 3) {
		$strFixed = fNsServerName();
		$strName = $strFixed !== '' ? $strFixed : trim((string)($_POST['server_name'] ?? ''));
		$strEmail = trim((string)($_POST['email'] ?? ''));
		$strPw = (string)($_POST['password'] ?? '');
		$_SESSION['ns']['name'] = $strName;
		$_SESSION['ns']['email'] = $strEmail;
		if(!fNsNameOK($strName)) {
			fNsGo(3, 'The server\'s name must be 1 to 64 letters, digits, dots, dashes or underscores, and not localhost.');
		}
		//Set already (someone came back to this step) and left empty: kept.
		$bKeep = $strPw === '' && fNsPrimalReady();
		if($strPw !== (string)($_POST['password2'] ?? '')) {
			fNsGo(3, 'The two passwords aren\'t the same.');
		}
		if(!$bKeep && ($strProblem = fPasswordProblem($strPw, 'primal')) !== '') {
			fNsGo(3, $strProblem);
		}
		if(!fEmailValid($strEmail)) {
			fNsGo(3, 'Enter one email address, such as primal-team@example.org.');
		}
		if($bKeep) {
			$stmt = $conn->prepare("UPDATE user SET email = ? WHERE loginid = 'primal'");
			$stmt->bind_param("s", $strEmail);
		} else {
			$strHash = fPasswordHash($strPw);
			$stmt = $conn->prepare("UPDATE user SET password = ?, email = ?, active = 1, failed_logins = 0, locked_until = NULL WHERE loginid = 'primal'");
			$stmt->bind_param("ss", $strHash, $strEmail);
		}
		$stmt->execute();
		fNsSave(array('setup_name' => $strName));
		fAudit('user_change', '', 'setup page: primal: ' . ($bKeep ? '' : 'password changed, ') . 'email set to ' . $strEmail, '(setup)');
		fNsGo(4);
	}
	if($intStep == 4) {
		if(!fNsHaveKey() && ($_POST['key'] ?? '') === 'yes') {
			//As primal_setup makes it: 32 random bytes (AES-256) as 64 hex characters.
			$strKey = bin2hex(random_bytes(32));
			$stmt = $conn->prepare("INSERT IGNORE INTO config (conf_name, conf_value) VALUES ('MK', ?)");
			$stmt->bind_param("s", $strKey);
			$stmt->execute();
			fAudit('key', '', 'setup page: encryption key created', '(setup)');
			$_SESSION['ns']['newkey'] = 1;
			fNsGo(4);
		}
		if(!fNsHaveKey() && ($_POST['key'] ?? '') !== 'no') {
			fNsGo(4, 'Choose whether to make the encryption key now.');
		}
		fNsGo(5);
	}
	if($intStep == 5) {
		$arrAd = array();
		foreach(array('domain', 'short', 'base', 'server', 'ca') as $strField) {
			$arrAd[$strField] = trim(preg_replace('/\s+/', ' ', (string)($_POST['ad_' . $strField] ?? '')));
		}
		$_SESSION['ns']['ad'] = $arrAd;
		$_SESSION['ns']['use_ad'] = ($_POST['use_ad'] ?? '') === 'yes';
		if($_SESSION['ns']['use_ad']) {
			//The same rules as primal_setup finish.
			if(!preg_match('/^[A-Za-z0-9.-]{1,255}$/D', $arrAd['domain'])) {
				fNsGo(5, 'Enter the AD domain, such as example.com.');
			}
			$arrLabels = array_filter(explode('.', $arrAd['domain']), 'strlen');
			if($arrAd['short'] === '') {
				$arrAd['short'] = strtoupper(substr((string)reset($arrLabels), 0, 15));
			}
			if($arrAd['base'] === '') {
				$arrAd['base'] = 'DC=' . implode(',DC=', $arrLabels);
			}
			$_SESSION['ns']['ad'] = $arrAd;
			if(!preg_match('/^[A-Za-z0-9._-]{1,15}$/D', $arrAd['short'])) {
				fNsGo(5, 'The short name must be 1 to 15 letters, digits, dots, dashes or underscores, such as EXAMPLE.');
			}
			if(!preg_match('/^[A-Za-z]+=[A-Za-z0-9 ._-]+(,[A-Za-z]+=[A-Za-z0-9 ._-]+)*$/D', $arrAd['base'])) {
				fNsGo(5, 'The base DN must be like DC=example,DC=com.');
			}
			foreach($arrAd['server'] === '' ? array() : explode(' ', $arrAd['server']) as $strServer) {
				if(!preg_match('/^[A-Za-z0-9._-]+(:[0-9]{1,5})?$/D', $strServer)) {
					fNsGo(5, 'The domain controllers must be names, such as dc1.example.com, without ldap://, with spaces between them.');
				}
			}
			if($arrAd['ca'] !== '' && !preg_match('#^/[A-Za-z0-9._/-]+$#D', $arrAd['ca'])) {
				fNsGo(5, 'The CA certificate must be a file\'s full path, such as /etc/pki/tls/certs/example-ca.pem.');
			}
			//All plain ASCII by now, so characters are bytes.
			foreach($arrAd as $strValue) {
				if(strlen($strValue) > NS_MAXLEN) {
					fNsGo(5, 'Each AD setting can have at most ' . NS_MAXLEN . ' characters.');
				}
			}
		}
		$arrSave = array('setup_ad' => $_SESSION['ns']['use_ad'] ? 'yes' : 'no');
		foreach($arrAd as $strField => $strValue) {
			$arrSave['setup_ad_' . $strField] = $_SESSION['ns']['use_ad'] ? $strValue : '';
		}
		fNsSave($arrSave);
		fNsGo(6);
	}
	fNsGo($intStep);
}

echo '<!DOCTYPE html>';
echo '<HTML><HEAD><TITLE>PRIMAL Web Interface</TITLE><!-- Written by Will Yonker--><link rel="stylesheet" href="default.css">';
echo '<style>
	.guide { max-width: 50em; }
	.guide pre.cmd { background: #222; color: #fff; padding: 10px; white-space: pre-wrap; overflow-wrap: anywhere; user-select: all; }
	.guide .warn { border: 2px solid #c00; background: #fff0f0; padding: 4px 12px; margin: 12px 0; }
	.guide .err { border: 2px solid #c00; background: #fff0f0; color: #a00; font-weight: bold; padding: 8px 12px; }
	.guide table { margin: 0; }
	.guide td { text-align: left; white-space: normal; }
	.guide .steps { color: #e4ebe5; } .guide .steps b { color: #000; background: #F5F1E4; padding: 2px 6px; }
	.guide .nav { margin-top: 20px; }
</style></HEAD><BODY><H1>PRIMAL Web Interface</H1><div class="guide">';
$arrTitles = array(1 => 'Databases', 2 => 'Code', 3 => 'Server and primal account', 4 => 'Encryption', 5 => 'AD logins', 6 => 'Start PRIMAL');
echo '<p class="steps">';
foreach($arrTitles as $intN => $strTitle) {
	echo ($intN > 1 ? ' &rsaquo; ' : '') . ($intN == $intStep ? '<b>' . $intN . '. ' . fNH($strTitle) . '</b>' : $intN . '. ' . fNH($strTitle));
}
echo '</p><h2>Step ' . $intStep . ' of 6: ' . fNH($arrTitles[$intStep]) . '</h2>';
if($strError !== '') {
	echo '<p class="err">' . fNH($strError) . '</p>';
}
$strBack = $intStep > 1 ? '<a class="button" href="newsetup.php?step=' . ($intStep - 1) . '">Back</a> &nbsp; ' : '';
$strNext = '<p class="nav">' . $strBack . '<button type="submit">Next</button></p>';
$strForm = '<form method="post" action="newsetup.php?step=' . $intStep . '">';

if($intStep == 1) {
	echo '<p>PRIMAL\'s packages are installed on this server.  This page guides you through the rest.  It can\'t run anything as root'
		. ' itself, so it shows the commands for someone with root to run.</p>';
	echo '<p>On this server, run:</p>' . fNsCommand('sudo ' . NS_TOOL);
	echo '<p>It creates PRIMAL\'s databases and their logins, and ends by printing a code for the next step.  If it stops with an error,'
		. ' fix what it says and run it again; that does no harm.</p>';
	echo '<p>When it has printed the code, click Next.</p>';
	echo '<p class="nav"><a class="button" href="newsetup.php?step=2">Next</a></p>';
} elseif($intStep == 2) {
	echo '<p>Enter the code the command printed.  It shows that you were given this server to set up.</p>';
	echo $strForm . '<table><tr><td>Code</td><td><input type="text" name="code" size="20" maxlength="20" autocomplete="off" autofocus></td></tr></table>';
	echo '<p>Lost it?  Run:</p>' . fNsCommand('sudo ' . NS_TOOL . ' code');
	echo $strNext . '</form>';
	echo '<p><small>Is PRIMAL set up already?  <a href="login.php">Log in</a></small></p>';
} elseif($intStep == 3) {
	$strFixed = fNsServerName();
	$strHost = explode('.', (string)gethostname())[0];
	$strName = $strFixed !== '' ? $strFixed : (string)($arrNs['name'] ?? '');
	if($strName === '') {
		$strName = (string)fNsConfig('setup_name');
	}
	if($strName === '' && fNsNameOK($strHost)) {
		$strName = $strHost;
	}
	$bReady = fNsPrimalReady();
	echo $strForm . '<h3>This server\'s name</h3>';
	echo '<p>Its name in PRIMAL\'s database.  Servers that share a database each need their own, and it shouldn\'t change later.</p>';
	echo '<table><tr><td>Server name</td><td>' . ($strFixed !== '' ? fNH($strFixed) . ' (already set)'
		: '<input type="text" name="server_name" size="30" maxlength="64" value="' . fNH($strName) . '">') . '</td></tr></table>';
	echo '<h3>The primal account</h3>';
	echo '<p>The administrator account, <b>primal</b>.  Its password needs at least 8 characters, with a capital letter and a number.'
		. '  PRIMAL emails its notices (a disk filling up, failed sends, requests for access) to its address: use a mailbox the'
		. ' administrators all read.  No patient information is put in them.</p>';
	if($bReady) {
		echo '<p>The password is set.  Leave it empty to keep it.</p>';
	}
	echo '<table><tr><td>Password</td><td><input type="password" name="password" size="30" maxlength="72" autocomplete="new-password"></td></tr>';
	echo '<tr><td>Password again</td><td><input type="password" name="password2" size="30" maxlength="72" autocomplete="new-password"></td></tr>';
	echo '<tr><td>Email address</td><td><input type="text" name="email" size="40" maxlength="254" value="' . fNH($arrNs['email'] ?? fPrimalEmail()) . '"></td></tr></table>';
	if(!fMailInstalled()) {
		echo '<p>This server has no mail server (Postfix), so nothing can be emailed until one is installed and set up: see "Email" in'
			. ' /opt/primal/share/README.rpm.</p>';
	}
	echo $strNext . '</form>';
} elseif($intStep == 4) {
	echo '<div class="warn"><h3>Warning: check that this server\'s disks are encrypted</h3>';
	echo '<p>PRIMAL can\'t see whether they are.  Received studies, the database and its backups hold patient information, and PRIMAL doesn\'t'
		. ' encrypt them on this server\'s disks.  Anyone who gets hold of a disk, a virtual machine\'s disk file or a storage snapshot that'
		. ' isn\'t encrypted can read them.</p>';
	echo '<p>Use LUKS on this server, or encryption on the virtual machine host or the storage.  LUKS is chosen when Linux is installed, so'
		. ' it is far easier to do before there are any studies.</p></div>';
	echo $strForm . '<h3>The encryption key for archived studies</h3>';
	echo '<p>Studies sent to an Archive destination are stored encrypted with this key.  Until there is one, those sends fail.</p>';
	if(fNsHaveKey()) {
		if(!empty($arrNs['newkey'])) {
			echo '<div class="warn"><h3>The key was made.  Keep a copy of it</h3><p>If the key is lost, archived studies can never be decrypted.'
				. '  Print it and lock it away, or keep it on an encrypted USB stick at another site.  To show it, on this server:</p>'
				. fNsCommand('sudo mysql -N -e "SELECT conf_value FROM primal.config WHERE conf_name = \'MK\';"') . '</div>';
		} else {
			echo '<p>This server has its key.</p>';
		}
	} else {
		echo '<p><label><input type="radio" name="key" value="yes" checked> Make the key now</label><br>';
		echo '<label><input type="radio" name="key" value="no"> Not now (later: <code>sudo ' . NS_TOOL . ' key</code>)</label></p>';
	}
	echo $strNext . '</form>';
} elseif($intStep == 5) {
	//What was typed in this session (it may have been refused), else what was saved in an earlier one.
	$arrAd = is_array($arrNs['ad'] ?? null) ? $arrNs['ad'] : fNsSavedAd();
	$bUse = isset($arrNs['use_ad']) ? !empty($arrNs['use_ad']) : fNsConfig('setup_ad') === 'yes';
	echo $strForm . '<p>Users can log in with their Active Directory password.  Each one still needs a PRIMAL account, which sets what they may do.'
		. '  AD is reached over LDAPS (port 636) only, and its certificate is checked.</p>';
	echo '<p><label><input type="radio" name="use_ad" value="no"' . ($bUse ? '' : ' checked') . '> No AD logins (they can be set up later in /etc/primal/config.php)</label><br>';
	echo '<label><input type="radio" name="use_ad" value="yes"' . ($bUse ? ' checked' : '') . '> Use AD logins</label></p>';
	echo '<table>';
	foreach(array('domain' => array('Domain', 'example.com'), 'short' => array('Short name', 'EXAMPLE.  Empty: the first part of the domain'),
		'base' => array('Base DN', 'DC=example,DC=com.  Empty: made from the domain'),
		'server' => array('Domain controllers', 'dc1.example.com dc2.example.com, as in their certificates.  Empty: the domain'),
		'ca' => array('CA certificate file', '/etc/pki/tls/certs/example-ca.pem.  Empty: this server trusts the CA already')) as $strField => $arrLabel) {
		echo '<tr><td>' . $arrLabel[0] . '</td><td><input type="text" name="ad_' . $strField . '" size="50" maxlength="' . NS_MAXLEN . '" value="' . fNH($arrAd[$strField] ?? '') . '"><br><small>'
			. fNH($arrLabel[1]) . '</small></td></tr>';
	}
	echo '</table><p>The CA certificate is the one that signed the domain controllers\' certificates.  Copy it to this server, readable by everyone,'
		. ' before the last step.</p>' . $strNext . '</form>';
} else {
	$strName = fNsServerName();
	$strName = $strName !== '' ? $strName : (string)fNsConfig('setup_name');
	$strUseAd = (string)fNsConfig('setup_ad');
	if(!fNsNameOK($strName) || $strUseAd === '') {
		$intBack = fNsNameOK($strName) ? 5 : 3;
		echo '<p class="err">' . ($intBack == 5 ? 'Answer step 5 first.' : 'Go back to step 3 and set the server\'s name.') . '</p><p class="nav"><a class="button" href="newsetup.php?step='
			. $intBack . '">Back to step ' . $intBack . '</a></p></div></BODY></HTML>';
		exit();
	}
	if(isset($_GET['early'])) {
		echo '<p class="err">The last command hasn\'t finished yet, or it stopped with an error.  Fix what it says and run it again.</p>';
	}
	$bAd = $strUseAd === 'yes';
	if($bAd) {
		$arrAd = fNsSavedAd();
		$strFirst = $arrAd['server'] !== '' ? explode(' ', $arrAd['server'])[0] : $arrAd['domain'];
		$strHostOnly = explode(':', $strFirst)[0];
		echo '<h3>For AD logins</h3>';
		if(!function_exists('ldap_connect')) {
			echo '<p>Install PHP\'s LDAP module:</p>' . fNsCommand('sudo dnf install php-ldap');
		}
		if(is_dir('/sys/fs/selinux')) {
			echo '<p>Let the web server reach AD (an SELinux setting for the whole server):</p>' . fNsCommand('sudo setsebool -P httpd_can_connect_ldap on');
		}
		echo '<p>Test the connection.  It must say "Verification: OK":</p>'
			. fNsCommand('openssl s_client -connect ' . (strpos($strFirst, ':') === false ? $strFirst . ':636' : $strFirst) . ' -verify_hostname ' . $strHostOnly
				. ($arrAd['ca'] !== '' ? ' -CAfile ' . $arrAd['ca'] : '') . ' -brief </dev/null');
		echo '<h3>Finish</h3>';
	}
	echo '<p>This command shows your answers and asks whether to use them.  Then it writes the server\'s name' . ($bAd ? ' and the AD settings' : '')
		. ' to PRIMAL\'s settings, starts PRIMAL, and closes this setup page.  On this server, run:</p>';
	echo fNsCommand('sudo ' . NS_TOOL . ' finish');
	if(!fNsHaveKey()) {
		echo '<p>There is no encryption key yet: sends to Archive destinations fail until <code>sudo ' . NS_TOOL . ' key</code> makes one.</p>';
	}
	echo '<p>When it says PRIMAL is set up, click Next and log in as <b>primal</b> with the password you chose.  Setup opens: add your first'
		. ' receiver there with the + button, then its destinations.  Then open primal under Edit User and tick the receiver under Receiver'
		. ' Access: nobody, primal included, sees a receiver\'s studies until it is ticked for them.  A receiver\'s DICOM port also has to be open in the firewall, for example:</p>';
	echo fNsCommand('sudo firewall-cmd --permanent --add-port=104/tcp && sudo firewall-cmd --reload');
	$_SESSION['setup_first'] = 1;
	echo '<p class="nav">' . $strBack . '<a class="button" href="login.php">Next</a></p>';
}
echo '</div></BODY></HTML>';
?>
