<?php
	//License GPLv3
	//Version 1.01.04
	//2026-12-11
	//How processing rules work: the fields, the order they run in, each action and how the actions work
	//together.  Linked from the rule notes pop-up on setup.php and setup_test.php.  Keep it in step with
	//prim_server (fLoadRules, fApplyRules, fApplyFileRules, fRuleTag, fProcessStudy).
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

echo <<<EOT
<HTML>
<!DOCTYPE !DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN"
            "http://www.w3.org/TR/html4/loose.dtd">
<HEAD>
    <!-- Written by Will Yonker-->
    <TITLE>PRIMAL Web Interface</TITLE>
    <link rel="stylesheet" href="default.css">
    <style>
        #rulesHelp { max-width: 50em; text-align: left; margin-left: auto; margin-right: auto; white-space: normal; }
        #rulesHelp td, #rulesHelp th { white-space: normal; text-align: left; vertical-align: top; padding: 0.2em 0.6em; }
        #rulesHelp code { white-space: nowrap; }
    </style>
</HEAD>
<BODY>
EOT;

Display_Header2();
echo "<H2>Processing Rules</H2>";
echo '<H3><a href="setup.php">Back to Setup</a></H3>';
?>
<div id="rulesHelp">

<p>Rules change or filter a study after it is received and before it is sent.  prim_server runs them on
each study in the receiver's proc folder.  You can try a rule on a real study, without changing anything,
with the <b>test</b> link next to Rule Condition on the rule's page.</p>

<h3>Contents</h3>
<ul>
<li><a href="#fields">The rule's fields</a></li>
<li><a href="#order">The order rules run in</a></li>
<li><a href="#dest">Destination 0 and destination rules</a></li>
<li><a href="#actions">The actions</a></li>
<li><a href="#together">How the actions work together</a></li>
<li><a href="#vr">VR rules</a></li>
<li><a href="#hl7">HL7 rules</a></li>
<li><a href="#operators">Operators and conditions</a></li>
<li><a href="#examples">Examples</a></li>
<li><a href="#log">Where to see what happened</a></li>
</ul>

<h3 id="fields">The rule's fields</h3>
<table border="1">
<tr><th>Field</th><th>What it does</th></tr>
<tr><td>Rule Name</td><td>Shown in primal.log on every line about the rule.</td></tr>
<tr><td>Rule Type</td><td><b>tag</b>: tests and changes a DICOM tag in each file.  <b>Script</b>: runs a program on the study's folder.  <b>VR</b>: looks for elements of a VR
	in each file and can change them to another VR (<a href="#vr">below</a>).  <b>HL7</b>: tests a field of an HL7 receiver's messages (<a href="#hl7">below</a>).
	date, time and date/time are not implemented yet: such rules do nothing.</td></tr>
<tr><td>Tag ID</td><td>For a tag rule, the tag, such as <code>0008,103E</code> (Series Description).  For a script rule, the
	script's file name in <code>/opt/primal/scripts</code>.  For a VR rule (shown as VR), the VR, such as <code>UT</code>.  For an HL7 rule, the field, such as <code>ORC-1</code> or <code>PID-3.1</code>.</td></tr>
<tr><td>Operator Type</td><td>How the Rule Condition is compared with the tag's value (<a href="#operators">below</a>).</td></tr>
<tr><td>Rule Condition</td><td>What the tag's value is compared with.  If it matches, the rule's action happens; if not, the rule does nothing to that file.</td></tr>
<tr><td>Action</td><td>What happens when the condition matches (<a href="#actions">below</a>).</td></tr>
<tr><td>Action Rule</td><td>For Modify, the new value (with the regex operator, the replacement).  For SR-&gt;SC, the series description of the report images (empty: the report's title).  For a VR rule's Modify, the VR to change to, such as <code>UN</code>.  For a script, an extra argument passed to it.</td></tr>
<tr><td>Order</td><td>Rules run from the lowest Order up; rules with the same Order run in the order they were added.  The
	&#9650; and &#9660; buttons in the setup list change it for you.</td></tr>
<tr><td>Destination</td><td>0: the rule applies to the study for every destination.  Otherwise the number of one of the receiver's
	destinations: the rule applies only to what is sent there (<a href="#dest">below</a>).</td></tr>
<tr><td>Active</td><td>Only active rules run.</td></tr>
</table>

<h3 id="order">The order rules run in</h3>
<ol>
<li>The rules on <b>Modify Default Settings</b> (the !Global! receiver) run first, for every receiver, by their Order.</li>
<li>Then the receiver's own rules, by their Order.</li>
<li>All Destination 0 rules (global and the receiver's) run before any destination's own rules, whatever their Order.</li>
</ol>
<p>Each file of the study goes through the rules on its own, from the first rule to the last.  A rule sees the
file as the rules before it left it: after a Modify, later rules see the new value.</p>
<p>A script rule runs once for the whole study, at its place in the order: tag rules before it have run on every
file, and tag rules after it see what the script did.</p>

<h3 id="dest">Destination 0 and destination rules</h3>
<p>Destination 0 rules work on the study itself, so their changes go to every destination.</p>
<p>A destination's own rules work on a copy of the study made for that destination (in the proc folder, named
<code>&lt;PRIMAL ID&gt;.&lt;destination&gt;</code>), after all the Destination 0 rules have run.  Their changes go only to that
destination.  The copy is made only if those rules would change something (modify a file, or pass or drop
different files); otherwise the destination gets the study as it is.  A copy takes as much disk space as the study.</p>
<p>A destination's rules start from what the Destination 0 rules decided: a file they dropped or passed stays
that way, and a file they stopped gets no destination rules.</p>

<h3 id="actions">The actions</h3>
<p>Each action happens only when the rule's condition matches the file's value of the tag.</p>
<table border="1">
<tr><th>Action</th><th>What it does</th></tr>
<tr><td><b>Modify</b></td><td>Sets the tag to a new value.  With the regex operator, the value with every match of the condition
	replaced by the Action Rule (<code>$1</code> is the first captured group).  With any other operator, the Action Rule exactly
	as written.  The rules after it still run.</td></tr>
<tr><td><b>Pass</b></td><td>The file will be sent.  The rules after it still run (so a later Modify still changes it).</td></tr>
<tr><td><b>Drop</b></td><td>The file will not be sent.  The rules after it still run.  When all the rules are done, the file is
	renamed with a <code>.dropped</code> extension and stays in the study's folder, so you can see what was dropped; the send
	leaves it out.</td></tr>
<tr><td><b>Stop</b></td><td>No more rules run on the file, including the destination's own rules.  The file is sent unless a
	Drop before the Stop dropped it.</td></tr>
<tr><td><b>SR-&gt;SC</b></td><td>For a structured report (SR), such as a radiation dose report: makes images of the report
	and adds them to the study, so they show with the study's other images in a PACS viewer.  The report is written out
	as text (the patient and study at the top, then every item in the report, indented by level) on as many pages as it
	needs, each page a Secondary Capture image in a new series of the same study (modality SC, the series described by the
	rule's Action Rule, or when that is empty by the report's title, e.g. "X-Ray Radiation Dose Report").  The pages are files named <code>&lt;the SR's file
	name&gt;.srimg1.dcm</code>, <code>.srimg2.dcm</code> and so on, sent with the study.  The SR itself is unchanged and is still
	sent (add a Drop after it if a destination shouldn't get it).  A file that isn't an SR is skipped, and if the pages
	are already there they aren't made again.  Usual rule: tag <code>0008,0060</code>
	(Modality), equals, condition <code>SR</code>.  It needs Ghostscript (the ghostscript package).</td></tr>
<tr><td>Error, Send, Jump</td><td>Not implemented yet: the rule does nothing (primal.log says so).</td></tr>
</table>
<p>A file no rule drops is sent: Pass is only needed to protect a file from a Drop that comes after it.</p>

<h3 id="together">How the actions work together</h3>
<ul>
<li><b>The first Pass or Drop that matches a file decides.</b>  Any later Pass or Drop that matches the same file is
	ignored (primal.log says "ignored").  So put a Pass <i>before</i> a Drop to make an exception to it:
	Pass "keep these", then Drop "everything else like this".</li>
<li>A destination's own rules come after every Destination 0 rule, so they can't undo a Destination 0 Pass or Drop.
	They can drop or pass files the Destination 0 rules left undecided, for that destination only.</li>
<li>Pass and Drop don't stop the rules: a Modify after them still changes the file, even a dropped one.</li>
<li>SR-&gt;SC works from the SR as the rules before it left it (after a Modify, the pages show the new value).  The
	pages it makes are new files: the rules that run on files in the same pass don't see them, and a Drop of the SR
	doesn't drop them.  As a destination's rule, it makes that destination its own copy of the study with the pages in it.</li>
<li><b>Stop</b> ends the file's rules where it is: rules after it, Modify included, don't touch the file.
	Use it to keep a file away from the rules below.</li>
<li>A script rule doesn't see Pass, Drop or Stop: it runs on every file in the folder (dropped files still end in
	<code>.dcm</code> until all the rules are done).</li>
<li>If every file sent to a destination was dropped, nothing is sent there (PROC WARNING in primal.log).  If that
	happens for every destination, the study is moved to the sent folder with a SEND WARNING.</li>
</ul>

<h3 id="vr">VR rules</h3>
<p>A VR rule is for a system that can't handle a value representation (VR), such as a PACS that fails on UT
(Unlimited Text).  Its VR field is the VR to look for, such as <code>UT</code>.  It matches a file that has an
element of that VR anywhere in it: at the top level, inside sequences at any depth, and private elements too.  Pixel
Data and sequences (SQ) themselves are never looked at.  The Operator and Condition aren't used.</p>
<ul>
<li><b>Modify</b> changes every such element in the file to the VR in the Action Value, keeping its value.  Any VR
	can become <code>UN</code> (Unknown), which keeps the value's bytes exactly.  The free-text VRs SH, LO, UC, ST, LT and
	UT can also change to one another, but only if every value fits the new VR (SH 16 and LO 64 characters a value, ST
	1024 and LT 10240 characters; SH and LO have no line breaks).  A value is never cut short: if one doesn't fit, the
	file is left as it is, the study is marked in error and it isn't sent, and primal.log says which element and why.
	Other changes, such as US to UL, aren't allowed, since the value would have to be converted.</li>
<li>A file stored as Implicit VR (where no VR is written) is saved as Explicit VR Little Endian, so the new VR stays
	in the file and goes to the destination.</li>
<li><b>Pass</b>, <b>Drop</b> and <b>Stop</b> work as for a tag rule, on the files that have an element of the VR.</li>
<li>Example: VR <code>UT</code>, action Modify, Action Value <code>UN</code>.  Give it a destination's number to change
	only what is sent to that destination.</li>
</ul>

<h3 id="hl7">HL7 rules</h3>
<p>An HL7 rule is for an HL7 receiver (Receiver Type HL7).  An HL7 engine, such as Mirth Connect, on the same server
writes each whole message, as it was received, to the table <code>mirth_primal.hl7_msg</code> on that server's own
database server.  prim_server takes each new message, gives it a PRIMAL ID, runs the receiver's HL7 rules on it and
shows it on the <a href="hl7.php">HL7 Messages</a> page.  HL7 rules on DICOM or directory receivers do nothing, and
DICOM rules (tag, VR, script) on an HL7 receiver do nothing.</p>
<ul>
<li>The <b>HL7 Field</b> is a field reference: the segment, a dash and the field number, then optionally a dot and the
	component, and another dot and the subcomponent.  For example <code>MSH-9</code> (message type),
	<code>ORC-1</code> (order control, such as NW or CA), <code>PID-3.1</code> (patient ID), <code>OBR-4.2</code>
	(procedure description).  A segment name alone, such as <code>OBX</code>, is the whole segment;
	<code>MSG</code> is the whole message, one segment per line.</li>
<li>The rule matches if any value at that field meets the condition: each repetition of the field, and each copy of
	a segment that repeats (OBX, NTE...).  Components are compared with escape sequences such as <code>\F\</code>
	decoded.  The operators are the same as for tag rules.</li>
<li><b>Stop</b> ends the rules for the message.  The other actions only note the match in primal.log for now; prefetch
	actions will use them.</li>
<li>Messages are kept 90 days, then deleted (the <code>hl7_keep_days</code> row of the config table; 0 keeps them).</li>
<li>The engine's insert needs only the message: <code>INSERT INTO hl7_msg (message) VALUES (...)</code>.  If the server
	has more than one HL7 receiver, set <code>rec_id</code> to the receiver's number; with none, the server's
	lowest-numbered HL7 receiver takes it.</li>
</ul>

<h3 id="operators">Operators and conditions</h3>
<?php echo Rule_Notes_HTML(); ?>

<h3 id="examples">Examples</h3>
<table border="1">
<tr><th>To</th><th>Rules (in this order)</th></tr>
<tr><td>Put "QC" after MAMMO in the Series Description, keeping the rest</td>
	<td>tag <code>0008,103E</code>, regex, condition <code>^MAMMO</code>, Modify, Action Rule <code>MAMMO QC</code><br>
	(<code>MAMMO LEFT</code> becomes <code>MAMMO QC LEFT</code>)</td></tr>
<tr><td>Swap DOE^JOHN to JOHN DOE</td>
	<td>tag <code>0010,0010</code>, regex, condition <code>^(DOE)\^(.*)</code>, Modify, Action Rule <code>$2 $1</code></td></tr>
<tr><td>Don't send scout images, except for CT</td>
	<td>1. tag <code>0008,0060</code> (Modality), equals <code>CT</code>, Pass<br>
	2. tag <code>0008,0008</code> (Image Type), contains <code>LOCALIZER</code>, Drop</td></tr>
<tr><td>Don't send secondary captures to one destination only</td>
	<td>tag <code>0008,0060</code>, equals <code>OT</code>, Drop, Destination = that destination's number</td></tr>
<tr><td>Leave one station's studies as they are</td>
	<td>1. tag <code>0008,1010</code> (Station Name), equals <code>CT01</code>, Stop<br>
	2. the other rules</td></tr>
</table>

<h3 id="log">Where to see what happened</h3>
<p><code>/var/log/primal/primal.log</code> has a PROC line for every rule and file: whether the condition matched, what
a Modify changed (old and new value), each Pass, Drop and Stop, Pass or Drop rules that were ignored, and the files
renamed <code>.dropped</code>.  Scripts' output is in <code>/var/log/primal/script.log</code>.</p>

<p><a href="setup.php">Back to Setup</a></p>
</div>
</BODY>
</HTML>
