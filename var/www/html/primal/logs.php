<?php
	//License GPLv3
	//Version 1.00.01
	//2026-12-23
	//The logs in /var/log/primal, for security level 254: pick a log (the current ones and logrotate's .gz
	//copies), newest lines first, 100 a page.  Search (case sensitive unless "Ignore case" is ticked), errors and
	//warnings only, and Follow (reload every 5 seconds) on the newest page.  Pages are byte offsets in the file
	//(before= for older lines, after= for newer), so even a 1 GB log is read only as far as the page needs.
session_start();
header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
header( "Cache-Control: no-cache, must-revalidate" );
header( "Pragma: no-cache" );

require_once('config.php');
require_once('functions.php');

//The Server Overview's level.
fRequireLevel(254);

//File times in the server's own time zone (/etc/localtime), as the log lines are, not PHP's default (often UTC).
$strLocalTime = @readlink('/etc/localtime');
if($strLocalTime !== false && ($intPos = strpos($strLocalTime, 'zoneinfo/')) !== false) {
	@date_default_timezone_set(substr($strLocalTime, $intPos + 9));
}

define('LOG_DIR', '/var/log/primal');
define('LOG_PAGE', 100);
define('LOG_LINE_MAX', 4000);   //Longer lines are cut when shown.

//The search lives in the session, so it isn't in the page's address (or the web server's access log).
if(!isset($_SESSION['log_search']) || !is_array($_SESSION['log_search'])) {
	$_SESSION['log_search'] = array('q' => '', 'ci' => false, 'err' => false);
}
$arrLogFiles = fLogFiles();
$strFile = (string)($_GET['f'] ?? '');
if(!isset($arrLogFiles[$strFile])) {
	$strFile = isset($arrLogFiles['primal.log']) ? 'primal.log' : (string)(array_key_first($arrLogFiles) ?? '');
}
if($_SERVER['REQUEST_METHOD'] == 'POST') {
	if(isset($_POST['btnClear'])) {
		$_SESSION['log_search'] = array('q' => '', 'ci' => false, 'err' => false);
	} else {
		$_SESSION['log_search'] = array('q' => substr(str_replace(array("\r", "\n"), '', (string)($_POST['q'] ?? '')), 0, 200),
			'ci' => isset($_POST['ci']), 'err' => isset($_POST['err']));
	}
	$strPick = (string)($_POST['f'] ?? $strFile);
	header("Location: logs.php?f=" . urlencode(isset($arrLogFiles[$strPick]) ? $strPick : $strFile));
	exit();
}
$arrSearch = $_SESSION['log_search'];
$bFollow = (isset($_GET['follow']) && $_GET['follow'] == '1' && !isset($_GET['before']) && !isset($_GET['after']));

//The page: the 100 matching lines before an offset (older), after one (newer), or the newest.
$arrLines = array();
$intFirst = 0;
$intEnd = 0;
$intSize = 0;
$strError = '';
if($strFile !== '') {
	fAuditView('log_view', '', $strFile . ($arrSearch['q'] !== '' ? ', search "' . $arrSearch['q'] . '"' : ''));
	$strPath = LOG_DIR . '/' . $strFile;
	$bGz = (substr($strFile, -3) == '.gz');
	if($bGz) {
		@set_time_limit(300);   //A .gz is read from its start.
	}
	$fnMatch = fLogMatcher($arrSearch);
	if(isset($_GET['after']) && ctype_digit((string)$_GET['after'])) {
		$r = $bGz ? fLogGzRead($strPath, null, (int)$_GET['after'], $fnMatch) : fLogForward($strPath, (int)$_GET['after'], $fnMatch);
	} else {
		$intBefore = (isset($_GET['before']) && ctype_digit((string)$_GET['before'])) ? (int)$_GET['before'] : PHP_INT_MAX;
		$r = $bGz ? fLogGzRead($strPath, $intBefore, null, $fnMatch) : fLogBackward($strPath, $intBefore, $fnMatch);
	}
	if($r === null) {
		$strError = 'The web server can\'t read ' . $strPath . '.';
	} else {
		list($arrLines, $intFirst, $intEnd, $intSize) = $r;
	}
}

echo <<<EOT
<HTML>
<!DOCTYPE !DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN"
            "http://www.w3.org/TR/html4/loose.dtd">
<HEAD>
    <!-- Written by Will Yonker-->
    <TITLE>PRIMAL Web Interface</TITLE>
    <link rel="stylesheet" href="default.css">
    <style>
      pre.log { text-align: left; font-size: 12px; white-space: pre-wrap; word-break: break-all; border: 1px solid #ccc; padding: 6px; }
      pre.log .err { color: #c00; }
      pre.log .warn { color: #b60; }
      pre.log mark { background: #ff6; }
      .lognote { font-size: 12px; color: #555; }
    </style>

EOT;
if($bFollow) {
	echo '    <meta http-equiv="refresh" content="5;url=logs.php?f=' . htmlspecialchars(urlencode($strFile)) . '&amp;follow=1">' . "\n";
}
echo "</HEAD>\n<BODY>\n";
Display_Header2();

echo '<H2>Logs</H2>';
if(empty($arrLogFiles)) {
	echo '<p>There are no logs the web server can read in ' . LOG_DIR . '.</p>';
} else {
	$strFileQ = htmlspecialchars(urlencode($strFile));
	echo '<form method="post" action="logs.php?f=' . $strFileQ . '">';
	echo '<select name="f" onchange="this.form.submit()">';
	foreach($arrLogFiles as $strName => $arrInfo) {
		echo '<option value="' . htmlspecialchars($strName) . '"' . ($strName === $strFile ? ' selected' : '') . '>'
			. htmlspecialchars($strName . '  (' . fLogBytes($arrInfo['size']) . ', ' . date('Y-m-d H:i', $arrInfo['mtime']) . ')') . '</option>';
	}
	echo '</select> &nbsp; ';
	echo '<input type="text" name="q" size="40" maxlength="200" value="' . htmlspecialchars($arrSearch['q']) . '" placeholder="Search"> ';
	echo '<label><input type="checkbox" name="ci"' . ($arrSearch['ci'] ? ' checked' : '') . '> Ignore case</label> ';
	echo '<label><input type="checkbox" name="err"' . ($arrSearch['err'] ? ' checked' : '') . '> Errors and warnings only</label> ';
	echo '<button type="submit" name="btnSearch">Search</button> <button type="submit" name="btnClear">Clear</button>';
	echo '</form>';

	//Newest, Newer, Older, and Follow on the newest page.
	$strNav = '<a class="button" href="logs.php?f=' . $strFileQ . '">Newest</a> ';
	if(!empty($arrLines) && $intEnd < $intSize && (isset($_GET['before']) || isset($_GET['after']))) {
		$strNav .= '<a class="button" href="logs.php?f=' . $strFileQ . '&amp;after=' . $intEnd . '">Newer</a> ';
	}
	if(!empty($arrLines) && $intFirst > 0) {
		$strNav .= '<a class="button" href="logs.php?f=' . $strFileQ . '&amp;before=' . $intFirst . '">Older</a> ';
	}
	if(substr($strFile, -3) != '.gz') {
		$strNav .= $bFollow ? '<a class="button" href="logs.php?f=' . $strFileQ . '">Stop following</a>'
			: '<a class="button" href="logs.php?f=' . $strFileQ . '&amp;follow=1">Follow (every 5 seconds)</a>';
	}
	echo '<p>' . $strNav . '</p>';

	if($strError != '') {
		echo '<p><b style="color:#c00">' . htmlspecialchars($strError) . '</b></p>';
	} elseif(empty($arrLines)) {
		echo '<p>' . (($arrSearch['q'] !== '' || $arrSearch['err']) ? 'No lines match here.' : 'No lines here.') . '</p>';
	} else {
		$strWhat = count($arrLines) . ' line' . (count($arrLines) == 1 ? '' : 's') . ', newest first';
		if($arrSearch['q'] !== '' || $arrSearch['err']) {
			$arrWhy = array();
			if($arrSearch['q'] !== '') {
				$arrWhy[] = 'with "' . $arrSearch['q'] . '"' . ($arrSearch['ci'] ? ' (any case)' : '');
			}
			if($arrSearch['err']) {
				$arrWhy[] = 'errors and warnings';
			}
			$strWhat .= ', only ' . implode(', ', $arrWhy);
		}
		echo '<p class="lognote">' . htmlspecialchars($strWhat) . '.</p>';
		echo '<pre class="log">' . "\n";
		foreach($arrLines as $strLine) {
			echo fLogLineHtml($strLine, $arrSearch) . "\n";
		}
		echo '</pre>';
		echo '<p>' . $strNav . '</p>';
	}
}

echo '<H3><a href="overview.php">Server Overview</a></H3>';
Display_Footer();
echo '</BODY>';
echo '</HTML>';

//The logs: *.log in /var/log/primal and logrotate's copies of them (primal.log-20261216.gz), the current ones
//first, then the copies, newest first.  Only names from this list are ever opened.
function fLogFiles() {
	$arrCurrent = array();
	$arrOld = array();
	foreach((array)@scandir(LOG_DIR) as $strName) {
		if(!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*\.log(-[0-9]{8,10}|\.[0-9]{1,3})?(\.gz)?$/', (string)$strName)) {
			continue;
		}
		$strPath = LOG_DIR . '/' . $strName;
		if(!is_file($strPath) || is_link($strPath) || !is_readable($strPath)) {
			continue;
		}
		$arrInfo = array('size' => (int)filesize($strPath), 'mtime' => (int)filemtime($strPath));
		if(substr($strName, -4) == '.log') {
			$arrCurrent[$strName] = $arrInfo;
		} else {
			$arrOld[$strName] = $arrInfo;
		}
	}
	ksort($arrCurrent);
	uasort($arrOld, function($a, $b) {
		return $b['mtime'] <=> $a['mtime'];
	});
	return $arrCurrent + $arrOld;
}

//Whether a line is shown: it has the search text (exactly, or in any case), and, with "Errors and warnings
//only", ERROR, Error or WARN.
function fLogMatcher($arrSearch) {
	$strQ = $arrSearch['q'];
	$bCi = $arrSearch['ci'];
	$bErr = $arrSearch['err'];
	return function($strLine) use ($strQ, $bCi, $bErr) {
		if($bErr && !fLogIsError($strLine) && !fLogIsWarn($strLine)) {
			return false;
		}
		if($strQ === '') {
			return true;
		}
		return ($bCi ? stripos($strLine, $strQ) : strpos($strLine, $strQ)) !== false;
	};
}
function fLogIsError($strLine) {
	return strpos($strLine, 'ERROR') !== false || strpos($strLine, 'Error') !== false;
}
function fLogIsWarn($strLine) {
	return strpos($strLine, 'WARN') !== false;
}

//The LOG_PAGE matching lines that end before byte $intBefore of a plain log, read backwards in 64 KB pieces.
//Returns array(lines newest first, offset of the oldest line shown, offset after the newest, file size), or null.
function fLogBackward($strPath, $intBefore, $fnMatch) {
	$fp = @fopen($strPath, 'r');
	if($fp === false) {
		return null;
	}
	$intSize = (int)fstat($fp)['size'];
	$intPos = min($intBefore, $intSize);
	$intEnd = $intPos;
	$intFirst = $intPos;
	$arrLines = array();
	$strCarry = '';   //The start of a line whose beginning hasn't been read yet.
	$bEndSet = false;
	while($intPos > 0 && count($arrLines) < LOG_PAGE) {
		$intRead = min(65536, $intPos);
		$intPos -= $intRead;
		fseek($fp, $intPos);
		$strBuf = (string)fread($fp, $intRead) . $strCarry;
		$arrParts = explode("\n", $strBuf);
		//Each part's offset in the file.
		$arrStart = array();
		$intOff = $intPos;
		foreach($arrParts as $i => $strPart) {
			$arrStart[$i] = $intOff;
			$intOff += strlen($strPart) + 1;
		}
		$intLowest = ($intPos == 0) ? 0 : 1;   //Part 0 may be cut off: kept for the next piece.
		for($i = count($arrParts) - 1; $i >= $intLowest && count($arrLines) < LOG_PAGE; $i--) {
			$strLine = rtrim($arrParts[$i], "\r");
			if($strLine === '' || !$fnMatch($strLine)) {
				continue;
			}
			if(!$bEndSet) {
				$intEnd = $arrStart[$i] + strlen($arrParts[$i]) + 1;
				$bEndSet = true;
			}
			$arrLines[] = $strLine;
			$intFirst = $arrStart[$i];
		}
		if(count($arrLines) >= LOG_PAGE) {
			break;
		}
		$strCarry = ($intPos == 0) ? '' : $arrParts[0];
		if($intPos == 0) {
			$intFirst = 0;   //Nothing older.
		}
	}
	fclose($fp);
	if(empty($arrLines)) {
		$intFirst = 0;
	}
	return array($arrLines, $intFirst, min($intEnd, $intSize), $intSize);
}

//The LOG_PAGE matching lines from byte $intAfter of a plain log on.  Returned newest first, like fLogBackward.
function fLogForward($strPath, $intAfter, $fnMatch) {
	$fp = @fopen($strPath, 'r');
	if($fp === false) {
		return null;
	}
	$intSize = (int)fstat($fp)['size'];
	fseek($fp, min($intAfter, $intSize));
	$arrLines = array();
	$intFirst = min($intAfter, $intSize);
	$intEnd = $intFirst;
	while(count($arrLines) < LOG_PAGE && ($strLine = fgets($fp)) !== false) {
		$intStart = ftell($fp) - strlen($strLine);
		$intEnd = ftell($fp);
		$strLine = rtrim($strLine, "\r\n");
		if($strLine === '' || !$fnMatch($strLine)) {
			continue;
		}
		if(empty($arrLines)) {
			$intFirst = $intStart;
		}
		$arrLines[] = $strLine;
	}
	fclose($fp);
	return array(array_reverse($arrLines), $intFirst, $intEnd, $intSize);
}

//The same for a .gz copy, which can only be read from its start: the LOG_PAGE matching lines before
//$intBefore (or from $intAfter on), with offsets in the uncompressed text.
function fLogGzRead($strPath, $intBefore, $intAfter, $fnMatch) {
	$gz = @gzopen($strPath, 'rb');
	if($gz === false) {
		return null;
	}
	$arrKeep = array();   //array(offset, line): the last LOG_PAGE before $intBefore, or the first from $intAfter.
	$intPos = 0;
	$intEnd = 0;
	while(($strLine = gzgets($gz)) !== false) {
		$intStart = $intPos;
		$intPos += strlen($strLine);
		if($intBefore !== null && $intStart >= $intBefore) {
			break;
		}
		if($intAfter !== null && $intStart < $intAfter) {
			continue;
		}
		$strText = rtrim($strLine, "\r\n");
		if($strText === '' || !$fnMatch($strText)) {
			continue;
		}
		$arrKeep[] = array($intStart, $strText);
		$intEnd = $intPos;
		if($intBefore !== null && count($arrKeep) > LOG_PAGE) {
			array_shift($arrKeep);
		}
		if($intAfter !== null && count($arrKeep) >= LOG_PAGE) {
			break;
		}
	}
	//The whole length is only known once it has all been read.
	while(!gzeof($gz) && ($strMore = gzread($gz, 1048576)) !== false && $strMore !== '') {
		$intPos += strlen($strMore);
	}
	gzclose($gz);
	$intFirst = empty($arrKeep) ? 0 : $arrKeep[0][0];
	$arrLines = array_reverse(array_column($arrKeep, 1));
	return array($arrLines, $intFirst, $intEnd, $intPos);
}

//A line for the page: escaped, cut at LOG_LINE_MAX, the search text marked, errors in red and warnings in orange.
function fLogLineHtml($strLine, $arrSearch) {
	$bCut = (strlen($strLine) > LOG_LINE_MAX);
	$strShow = $bCut ? substr($strLine, 0, LOG_LINE_MAX) : $strLine;
	$strHtml = '';
	$strQ = $arrSearch['q'];
	if($strQ === '') {
		$strHtml = htmlspecialchars($strShow, ENT_QUOTES | ENT_SUBSTITUTE);
	} else {
		$intAt = 0;
		while(($intHit = ($arrSearch['ci'] ? stripos($strShow, $strQ, $intAt) : strpos($strShow, $strQ, $intAt))) !== false) {
			$strHtml .= htmlspecialchars(substr($strShow, $intAt, $intHit - $intAt), ENT_QUOTES | ENT_SUBSTITUTE)
				. '<mark>' . htmlspecialchars(substr($strShow, $intHit, strlen($strQ)), ENT_QUOTES | ENT_SUBSTITUTE) . '</mark>';
			$intAt = $intHit + strlen($strQ);
		}
		$strHtml .= htmlspecialchars(substr($strShow, $intAt), ENT_QUOTES | ENT_SUBSTITUTE);
	}
	if($bCut) {
		$strHtml .= ' <i>(' . (strlen($strLine) - LOG_LINE_MAX) . ' more characters)</i>';
	}
	if(fLogIsError($strLine)) {
		return '<span class="err">' . $strHtml . '</span>';
	}
	if(fLogIsWarn($strLine)) {
		return '<span class="warn">' . $strHtml . '</span>';
	}
	return $strHtml;
}

function fLogBytes($intBytes) {
	if($intBytes >= 1073741824) {
		return round($intBytes / 1073741824, 1) . ' GB';
	}
	if($intBytes >= 1048576) {
		return round($intBytes / 1048576, 1) . ' MB';
	}
	if($intBytes >= 1024) {
		return round($intBytes / 1024) . ' KB';
	}
	return $intBytes . ' bytes';
}
?>
