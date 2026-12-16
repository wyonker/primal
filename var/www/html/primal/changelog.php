<?php
	//License GPLv3
	//Version 1.00.00
	//2026-12-15
	//Change Log (security level 250, linked from setup.php): what changed in each PRIMAL version, from
	///opt/primal/share/CHANGELOG.md, which primal-web installs from the same source as the pages, so it
	//always matches what is installed.  Every version is on the one page, newest first, and the section of
	//the version this server runs (/etc/primal/primal.version) is marked.  The developers' notes at the top
	//of the file (how versions and upgrades work) are left out: the page starts at the first version.
	//
	//The file is Markdown; the page renders what it uses: # headings, - * and 1. lists (nested by indent,
	//with continuation lines), paragraphs, ``` blocks, `code`, **bold** and *italic*.
session_start();
require_once('config.php');
require_once('functions.php');
Display_Header();

if(!isset($_SESSION['active']) || $_SESSION['active'] != '1') {
	header("Location: login.php");
	exit();
}
define('CL_LEVEL', 250);
define('CL_FILE', '/opt/primal/share/CHANGELOG.md');
if((int)($_SESSION['login_sec_level'] ?? 0) < CL_LEVEL) {
	echo '<HTML><HEAD><TITLE>PRIMAL Web Interface</TITLE><link rel="stylesheet" href="default.css"></HEAD><BODY>';
	echo '<p>The change log needs security level ' . CL_LEVEL . '.  <a href="index.php">Back to the study list</a></p></BODY></HTML>';
	exit();
}

//Inline Markdown on one line of text: `code` first (nothing inside it is changed), then **bold** and *italic*.
function fClInline($strText) {
	$arrParts = preg_split('/(`[^`]+`)/', $strText, -1, PREG_SPLIT_DELIM_CAPTURE);
	$strOut = '';
	foreach($arrParts as $strPart) {
		if(strlen($strPart) > 1 && $strPart[0] == '`' && substr($strPart, -1) == '`') {
			$strOut .= '<code>' . htmlspecialchars(substr($strPart, 1, -1), ENT_QUOTES) . '</code>';
			continue;
		}
		$strPart = htmlspecialchars($strPart, ENT_QUOTES);
		$strPart = preg_replace('/\*\*(.+?)\*\*/', '<b>$1</b>', $strPart);
		$strPart = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/', '<i>$1</i>', $strPart);
		$strOut .= $strPart;
	}
	return $strOut;
}

//The version a "## 5.05.03 (2026-12-15)" heading is for, or ''.
function fClHeadingVersion($strHeading) {
	return preg_match('/^(\d+\.\d+\.\d+)\b/', $strHeading, $arrMatch) ? $arrMatch[1] : '';
}

//Markdown lines to HTML.  $strInstalled: the installed version, whose heading is marked.
function fClRender($arrLines, $strInstalled) {
	$strOut = '';
	$arrLists = array();      //Open lists, innermost last: array(type, indent of the marker, indent of its text).
	$bLi = false;             //An <li> of the innermost list is open.
	$bPara = false;           //A <p> outside the lists is open.
	$bBlank = false;          //The line before was blank.
	$bFence = false;          //Inside a ``` block.
	$closePara = function() use (&$strOut, &$bPara) {
		if($bPara) {
			$strOut .= "</p>\n";
			$bPara = false;
		}
	};
	//Close lists until only those whose text starts at or before $intIndent are open (-1: all of them).
	$closeLists = function($intIndent) use (&$strOut, &$arrLists, &$bLi) {
		while(count($arrLists) > 0 && ($intIndent < 0 || end($arrLists)[2] > $intIndent)) {
			$arrList = array_pop($arrLists);
			$strOut .= "</li></" . $arrList[0] . ">\n";
			$bLi = (count($arrLists) > 0);
		}
	};
	foreach($arrLines as $strLine) {
		$strLine = rtrim($strLine, "\r\n");
		if(preg_match('/^\s*```/', $strLine)) {
			$closePara();
			$closeLists(-1);
			$strOut .= $bFence ? "</pre>\n" : '<pre class="clpre">';
			$bFence = !$bFence;
			continue;
		}
		if($bFence) {
			$strOut .= htmlspecialchars($strLine, ENT_QUOTES) . "\n";
			continue;
		}
		if(trim($strLine) === '') {
			$closePara();
			$bBlank = true;
			continue;
		}
		$intIndent = strlen($strLine) - strlen(ltrim($strLine, ' '));
		if(preg_match('/^(#{1,4})\s+(.*)$/', $strLine, $arrMatch)) {
			$closePara();
			$closeLists(-1);
			$intLevel = min(5, strlen($arrMatch[1]) + 1);
			$strVersion = fClHeadingVersion($arrMatch[2]);
			$bThis = ($strVersion !== '' && $strVersion === $strInstalled);
			$strOut .= '<h' . $intLevel . ($strVersion !== '' ? ' id="v' . htmlspecialchars($strVersion, ENT_QUOTES) . '"' : '')
				. ($bThis ? ' class="clthis"' : '') . '>' . fClInline($arrMatch[2])
				. ($bThis ? ' <span class="clmark">installed on this server</span>' : '') . '</h' . $intLevel . ">\n";
			$bBlank = false;
			continue;
		}
		if(preg_match('/^( *)([-*]|\d+\.) +(.*)$/', $strLine, $arrMatch)) {
			$closePara();
			$intMarker = strlen($arrMatch[1]);
			$strType = ctype_digit(substr($arrMatch[2], 0, 1)) ? 'ol' : 'ul';
			//Lists nested deeper than this item end; a list at this indent gets another item.
			while(count($arrLists) > 0 && end($arrLists)[1] > $intMarker) {
				$arrList = array_pop($arrLists);
				$strOut .= "</li></" . $arrList[0] . ">\n";
			}
			$intText = $intMarker + strlen($arrMatch[2]) + 1;
			if(count($arrLists) > 0 && end($arrLists)[1] == $intMarker) {
				$strOut .= "</li>\n<li>";
			} else {
				$strOut .= '<' . $strType . "><li>";
				$arrLists[] = array($strType, $intMarker, $intText);
			}
			$bLi = true;
			$strOut .= fClInline($arrMatch[3]);
			$bBlank = false;
			continue;
		}
		if(count($arrLists) > 0 && $intIndent > 0) {
			//More text of a list item: the innermost one whose text starts at or before this line.
			$closeLists($intIndent);
			if(count($arrLists) > 0) {
				$strOut .= ($bBlank ? '<br><br>' : ' ') . fClInline(ltrim($strLine));
				$bBlank = false;
				continue;
			}
		}
		//Ordinary text: a paragraph.
		$closeLists(-1);
		if(!$bPara) {
			$strOut .= '<p>';
			$bPara = true;
		} else {
			$strOut .= ' ';
		}
		$strOut .= fClInline(trim($strLine));
		$bBlank = false;
	}
	$closePara();
	$closeLists(-1);
	if($bFence) {
		$strOut .= "</pre>\n";
	}
	return $strOut;
}

$arrVersion = @file('/etc/primal/primal.version', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$strInstalled = ($arrVersion !== false && isset($arrVersion[0])) ? trim($arrVersion[0]) : '';
$arrLines = @file(CL_FILE);

echo '<HTML><HEAD><TITLE>PRIMAL Web Interface</TITLE><link rel="stylesheet" href="default.css">';
echo '<style> .cl { max-width: 60em; margin: 0 auto; text-align: left; } .cl h3 { border-top: 1px solid #888; padding-top: 0.6em; }'
	. ' .cl h3.clthis { background: #fff4d0; } .clmark { font-size: 12px; font-weight: normal; color: #a05a00; margin-left: 1em; }'
	. ' .cl code { font-size: 90%; background: #eee; padding: 0 2px; } .clpre { background: #f4f4f4; padding: 6px; font-size: 12px; overflow-x: auto; }'
	. ' .cl li { margin: 2px 0; } .clnote { text-align: center; } </style>';
echo '</HEAD><BODY>';
Display_Header2();
echo '<H2>Change Log</H2>';
if($arrLines === false) {
	echo '<p class="clnote">The change log (' . htmlspecialchars(CL_FILE) . ') isn\'t installed on this server, or the web server can\'t read it.'
		. '  It comes with the primal-web package.  <a href="setup.php">Back to Setup</a></p>';
	echo '</BODY></HTML>';
	exit();
}
//From the first version's heading on.
$intStart = 0;
foreach($arrLines as $intLine => $strLine) {
	if(preg_match('/^##\s+\d+\.\d+/', $strLine)) {
		$intStart = $intLine;
		break;
	}
}
echo '<p class="clnote">What changed in each version of PRIMAL, newest first.';
if($strInstalled !== '') {
	echo '  This server runs <a href="#v' . htmlspecialchars($strInstalled, ENT_QUOTES) . '">' . htmlspecialchars($strInstalled) . '</a>.';
}
echo '  <a href="setup.php">Back to Setup</a></p>';
echo '<div class="cl">' . fClRender(array_slice($arrLines, $intStart), $strInstalled) . '</div>';
echo '</BODY></HTML>';
?>
