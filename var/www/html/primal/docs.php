<?php
	//License GPLv3
	//Version 1.00.00
	//2026-12-23
	//Documentation: how PRIMAL behaves, one section per subject.  Linked from Setup.  Processing rules have their
	//own page (rules_help.php), and what changed when is the Change Log (changelog.php).
	//To add a section: an <h3 id="..."> below, and its line under Contents.
	session_start();
	header( "Expires: Mon, 20 Dec 1998 01:00:00 GMT" );
	header( "Last-Modified: " . gmdate("D, d M Y H:i:s") . " GMT" );
	header( "Cache-Control: no-cache, must-revalidate" );
	header( "Pragma: no-cache" );
	require_once('config.php');
	require_once('functions.php');

if (($_SESSION['active'] ?? '') != '1')
{
	header("Location: login.php");
	exit();
}
echo '<!DOCTYPE html>';
echo '<HTML><HEAD><TITLE>PRIMAL Web Interface</TITLE><!-- Written by Will Yonker--><link rel="stylesheet" href="default.css">';
echo '<style> .docs { max-width: 55em; margin: 0 auto; text-align: left; } .docs h3 { border-top: 1px solid #333; padding-top: 0.6em; } .docs li { margin: 4px 0; } </style>';
echo '</HEAD><BODY>';
Display_Header2();
echo '<H2>Documentation</H2>';
?>
<div class="docs">

<h3>Contents</h3>
<ul>
<li><a href="#access">Receiver access: who sees which studies</a></li>
<li><a href="#deleted">Deleted receivers</a></li>
<li><a href="#status">Study status</a></li>
<li><a href="#keep">How long studies are kept</a></li>
<li><a href="#folders">Receivers' folders</a></li>
<li><a href="rules_help.php">Processing rules</a> (a page of its own)</li>
<li><a href="changelog.php">Change Log</a> (security level 250)</li>
</ul>

<h3 id="access">Receiver access: who sees which studies</h3>
<ul>
<li>A user sees the studies and HL7 messages of the receivers ticked for them under Receiver Access on Edit User, and no
others.  With none ticked, they see none.</li>
<li>This goes for the primal account too.</li>
<li>A new receiver isn't ticked for anyone.  Tick it for each user who needs it.</li>
<li>Users get a change at their next login.  Changing your own access counts at once.</li>
</ul>

<h3 id="deleted">Deleted receivers</h3>
<ul>
<li>Deleting a receiver also deletes its rules and destinations.  Its studies and HL7 messages stay.</li>
<li>Only the primal account sees them from then on, whoever had access to the receiver before.  They are shown in grey,
marked "deleted receiver".</li>
<li>The receiver's number is the first part of the PRIMAL ID: 42_20261223_000000001 came in on receiver 42.</li>
<li>Studies and messages marked "receiver not known" have no receiver recorded.  Only primal sees those too.</li>
<li>Sends still waiting when the receiver is deleted fail, because their destination is gone.</li>
</ul>

<h3 id="status">Study status</h3>
<p>The study list's Status column has one letter for each study; hover over it for the details.  The first three say which
step the study last <b>finished</b>:</p>
<ul>
<li>blank: it is still being received</li>
<li><b>r</b>: received</li>
<li><b>p</b>: processed</li>
<li><b>s</b>: sent to at least one destination (an archive counts)</li>
</ul>
<p>The others say its files are no longer on the server.  All of them behave the same: the study can't be viewed or sent,
unless there is an archive copy to restore.</p>
<ul>
<li><b>x</b>: purged when its keep time was over, with no archive copy</li>
<li><b>a</b>: purged, and there is an archive copy</li>
<li><b>m</b>: missing.  Its files should be there, but aren't.  PRIMAL notices when someone opens the study, or within a few
minutes by itself.</li>
<li><b>d</b>: deleted (not used yet)</li>
</ul>
<p>A <b>red</b> letter means the study finished that step but couldn't be moved to the next folder, for example because the disk
was full.  Its page says why.  Fix the cause, then click Try again there: the study is moved and carries on from that point, and
isn't processed a second time.  PRIMAL never tries again by itself.</p>

<h3 id="keep">How long studies are kept</h3>
<ul>
<li>After a study is sent, its files are kept for its receiver's retention period, in minutes: -1 keeps them for good, 0
removes them within a few minutes.</li>
<li>A deleted receiver's studies are kept for the default receiver's (!Global!) retention period instead.  <b>If the deleted
receiver kept its studies longer, or for good, they are removed by the default from then on.</b></li>
<li>When the disk gets to its prune level (disk_prune_pct on Setup Database, normally 80%), the oldest sent studies are
removed early.</li>
<li>Studies that were never sent are not removed, nor are archive copies.</li>
<li>Only the files are removed.  The study stays in the study list, with the folder it was in on record.</li>
<li>PRIMAL goes by its own records of where studies are.  A folder it has no record of is never removed.</li>
</ul>

<h3 id="folders">Receivers' folders</h3>
<ul>
<li>Each receiver has a receive, processing, outbound, sent and error folder.  An Archive destination has its archive
folder.</li>
<li>PRIMAL makes a receiver's own five folders once, just after the receiver is added.  It never makes them again.</li>
<li>If a folder of an active receiver, or the archive folder of one of its active destinations, is missing, PRIMAL doesn't start
at all.  Usually the storage isn't mounted.  Server Overview and primal.log list the folders.  PRIMAL doesn't try again by
itself: once the folders are there, click Start on Server Overview.</li>
<li>So make the folder yourself, as root, before you give an existing receiver a different one or add an Archive destination
with a new one.</li>
<li>A disk that should be mounted on a folder isn't noticed if the empty folder is there.  To be safe, use a folder inside the
mounted disk, not the mount point itself.</li>
</ul>

<p><a href="index.php">Main Page</a></p>
</div>
</BODY>
</HTML>
