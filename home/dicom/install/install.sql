-- Version 1.16.00
-- 2026-12-23
-- The complete table layout, for new installs (primal_db upgrade loads it when there are no PRIMAL
-- databases yet).  Default receiver and archive folders are under /var/opt/primal.
--
-- When the layout changes: change it here, raise DBVER below by one, and add db/NNN.sql (the new
-- DBVER, three digits) with the ALTER statements that make the same change to an existing database.
-- Also raise PRIMAL_DBVER in var/www/html/primal/functions.php.  See CHANGELOG.md.
-- Every database and table is utf8mb4 (collation utf8mb4_unicode_ci), from the CREATE DATABASE defaults.
DROP DATABASE IF EXISTS primal;
CREATE DATABASE IF NOT EXISTS primal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
use primal;
create table patient (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	pname varchar(194),
	org varchar(5) not null default "UNK",
    pid varchar(64) not null,
    dob date,
    sex varchar(6),
    PatientComments varchar(128),
    INDEX pname (pname),
	primary key (pname, dob, pid, org));
create table receive (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	puid varchar(32) not null,
	group_puid varchar(32),
	reprocess_of varchar(32),
	edit_of varchar(32),
	anon_of varchar(32),
	fullpath varchar(256) not null,
	servername varchar(64) not null,
	SIUID varchar(68) not null,
	upid int(10) UNSIGNED,
	studyID int(10) UNSIGNED,
	rec_id bigint(10) UNSIGNED not null default 0,
    tstartrec datetime not null,
    tendrec datetime,
	ttimestamp int(10) DEFAULT 0,
    rec_images int(6) DEFAULT 0,
    rerror int(1),
    senderAET varchar(128),
	callingAET varchar(32),
	complete tinyint(1) not null DEFAULT 0,
	-- The last step it finished, set before the study is moved on: '' receiving, r received, p processed, s sent
	-- somewhere.  Or its files are gone: x purged, a purged with an archive copy, m missing, d deleted.
	status char(1) not null default '',
	move_error varchar(512),
	move_retry tinyint(1) not null default 0,
	primary key (puid, servername),
	INDEX status (servername, status),
	INDEX move_retry (move_retry),
	INDEX startrec (tstartrec),
	INDEX group_puid (group_puid, tstartrec),
	INDEX studyID (studyID),
	INDEX reprocess_of (reprocess_of),
	INDEX edit_of (edit_of),
	INDEX anon_of (anon_of));
-- Requests to reprocess a study (resend.php); prim_server copies it under a new PRIMAL ID (receive.reprocess_of).
-- status: 0 queued, 1 working, 2 done (new_puid is the copy), 3 failed (message says why).
create table reprocess (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	puid varchar(32) not null,
	servername varchar(64) not null,
	trequest datetime not null,
	requested_by varchar(36),
	tdone datetime,
	status tinyint(1) not null default 0,
	new_puid varchar(32),
	message varchar(256),
	primary key (id),
	INDEX puid (puid),
	INDEX status (status, servername));
-- Requests to restore an archived study (resend.php, tagedit.php): prim_server decrypts the study's encrypted
-- archive copy back into its receiver's sent folder.  status 0 waiting, 1 working, 2 done, 3 failed.
create table archive_restore (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	puid varchar(32) not null,
	servername varchar(64) not null,
	reason varchar(8) not null default 'view',
	trequest datetime not null,
	requested_by varchar(36),
	tdone datetime,
	status tinyint(1) not null default 0,
	message varchar(256),
	primary key (id),
	INDEX puid (puid),
	INDEX status (status, servername));
-- Requests about the encryption key (setup_key.php): move it to a key server (away), back to this server
-- (back), or read it to check (check).  admin_pass is wiped as soon as prim_server takes the request.
create table key_request (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	servername varchar(64) not null,
	action varchar(8) not null,
	khost varchar(64),
	kport int(5),
	kca varchar(64),
	admin_user varchar(80),
	admin_pass varchar(128),
	trequest datetime not null,
	requested_by varchar(36),
	tdone datetime,
	status tinyint(1) not null default 0,
	message varchar(512),
	primary key (id),
	INDEX status (status, servername));
create table disk_status (servername varchar(64) not null,
	mount varchar(256) not null,
	pct tinyint(3) UNSIGNED not null default 0,
	free_mb bigint(20) UNSIGNED not null default 0,
	is_full tinyint(1) not null default 0,
	uses varchar(1024),
	paused varchar(1024),
	tchecked datetime not null,
	primary key (servername, mount));
-- AD users asking for a PRIMAL account (request_access.php); status 0 waiting, 1 declined.
-- Emails waiting for prim_server to hand to the mail server; status 0 waiting, 1 sent, 2 failed.
create table access_request (loginid varchar(36) not null primary key,
	username varchar(64) not null default '',
	email varchar(254) not null default '',
	note varchar(500) not null default '',
	status tinyint(1) not null default 0,
	trequest datetime not null,
	tdecided datetime null default null,
	decided_by varchar(36) not null default '',
	reason varchar(500) not null default '',
	index status (status));
create table mail_queue (id bigint(10) UNSIGNED not null AUTO_INCREMENT,
	kind varchar(32) not null,
	subject varchar(200) not null,
	body text not null,
	servername varchar(64) not null default '',
	tqueued datetime not null,
	status tinyint(1) not null default 0,
	tsent datetime null default null,
	sent_by varchar(64) not null default '',
	message varchar(256) not null default '',
	primary key (id),
	index status (status, kind));
-- The audit trail (audit.php).  Only a login with all privileges on primal (prim_server's, root) may change or
-- delete entries; the web pages' login can only add them (the triggers).
create table audit_log (id bigint(20) UNSIGNED not null AUTO_INCREMENT,
	tevent datetime not null default CURRENT_TIMESTAMP,
	servername varchar(64) not null default '',
	loginid varchar(36) not null default '',
	ip varchar(45) not null default '',
	action varchar(32) not null,
	puid varchar(32) not null default '',
	pid varchar(64) not null default '',
	accn varchar(64) not null default '',
	detail varchar(1000) not null default '',
	primary key (id),
	index tevent (tevent),
	index loginid (loginid),
	index puid (puid),
	index pid (pid),
	index accn (accn));
delimiter //
create trigger audit_log_update before update on audit_log for each row
begin
	if not exists (select 1 from mysql.db where User = substring_index(user(), '@', 1) and Db = 'primal' and Drop_priv = 'Y')
		and not exists (select 1 from mysql.user where User = substring_index(user(), '@', 1) and Drop_priv = 'Y') then
		signal sqlstate '45000' set message_text = 'audit_log entries can not be changed by this login';
	end if;
end//
create trigger audit_log_delete before delete on audit_log for each row
begin
	if not exists (select 1 from mysql.db where User = substring_index(user(), '@', 1) and Db = 'primal' and Drop_priv = 'Y')
		and not exists (select 1 from mysql.user where User = substring_index(user(), '@', 1) and Drop_priv = 'Y') then
		signal sqlstate '45000' set message_text = 'audit_log entries can not be deleted by this login';
	end if;
end//
delimiter ;
-- Requests to edit DICOM tags (tagedit.php); prim_server makes or changes an edited copy (receive.edit_of).
-- action: 1 edit tags, 2 delete an unsent edited or anonymized copy, 3 anonymize (options: its settings).
-- status: 0 queued, 1 working, 2 done
-- (draft_puid is the copy changed), 3 failed (message says why).
create table tag_edit (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	puid varchar(32) not null,
	servername varchar(64) not null,
	action tinyint(1) not null default 1,
	options varchar(64),
	trequest datetime not null,
	requested_by varchar(128),
	tdone datetime,
	status tinyint(1) not null default 0,
	draft_puid varchar(32),
	message varchar(256),
	primary key (id),
	INDEX puid (puid),
	INDEX draft_puid (draft_puid),
	INDEX status (status, servername));
-- The tags one edit changes.  tag is "gggg,eeee"; scope 1 the whole study, 2 one series (seriuid),
-- 3 one image (sopiuid).  old_value (from the first image changed) and images are filled in by prim_server.
create table tag_edit_change (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	edit_id bigint(10) UNSIGNED not null,
	tag char(9) not null,
	vr char(2) not null,
	scope tinyint(1) not null default 1,
	seriuid varchar(68),
	sopiuid varchar(68),
	new_value mediumtext,
	old_value mediumtext,
	images int(8),
	primary key (id),
	INDEX edit_id (edit_id));
create table process (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	puid varchar(32) not null,
	servername varchar(64) not null,
    tstartproc datetime not null,
    tendproc datetime,
    perror int(1) DEFAULT 0,
	complete tinyint(1) DEFAULT 0,
	dests text,
	primary key (puid, servername));
create table send (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	puid varchar(32) not null,
	servername varchar(64) not null,
	tdestnum int(10) UNSIGNED,
    tdest varchar(64) not null,
    tstartsend datetime not null,
    tendsend datetime,
    timages int(6),
    serror int(1) not null default 0,
	sretry int(1) not null default 0,
	complete int(1),
	slocation varchar(256),
	index (puid));
create table user (loginid varchar(36) not null primary key,
	login_sec_level int(5) not null,
	username varchar(36) not null,
	active int(1),
	ad_user int(1) not null default 0,
	password varchar(255) not null,
	page_size int(4) default 30,
	refresh_delay int(4) default 10,
	sec_bit varchar(128),
	rec_sec varchar(4096),
	access datetime,
	failed_logins int not null default 0,
	lockouts int not null default 0,
	locked_until datetime null default null,
	session_timeout int not null default 5,
	email varchar(254) not null default '');
create table study (ID bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
    SIUID varchar(68) not null,
	upid int(10) UNSIGNED,
    ServerName varchar(64) not null,
    StudyDesc varchar(256),
    StudyNumImg int(8),
    AccessionNum varchar(32),
    StudyDate datetime,
    StudyModType varchar(16),
    org varchar(16),
    sClientName varchar(256),
    sClientID varchar(64),
    sCaseID varchar(64) DEFAULT "0",
    sRequestedProcedureID varchar(66),
    edit_puid varchar(32) not null default "",
    primary key (org, SIUID, edit_puid));
create table study_puid (studyID bigint(10) UNSIGNED not null,
	puid varchar(32) not null,
	primary key (studyID, puid));
create table series  (SIUID varchar(68) not null,
    SERIUID varchar(68),
    puid varchar(32) not null,
    SeriesDesc varchar(256),
	SeriesNumImg int not null default 1,
	Modality varchar(16),
	primary key (puid, SERIUID));
create table image   (SOPIUID varchar(68) not null,
    SERIUID varchar(68),
    puid varchar(32) not null,
	servername varchar(64) not null,
	ifilename varchar(128),
    idate datetime,
    iarchive varchar(128) not null default 'local',
    ilocation varchar(256),
	fkey varchar(128) default "0",
	fiv varchar(128) default "0",
    TransferSyntaxUID varchar(64),
    primary key (SOPIUID, puid, servername));
-- HL7 receivers (rec_type 3): PRIMAL's record of each message (from mirth_primal.hl7_msg), shown on the HL7
-- Messages page.
create table hl7msg (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	puid varchar(32) not null,
	servername varchar(64) not null,
	rec_id bigint(20) UNSIGNED not null,
	inbox_id bigint(10) UNSIGNED,
	tarrive datetime,
	tprocessed datetime not null,
	msg_type varchar(40),
	control_id varchar(64),
	order_control varchar(8),
	pid varchar(64),
	pname varchar(194),
	procedure_text varchar(256),
	perror tinyint(1) not null default 0,
	error varchar(256),
	message mediumtext not null,
	primary key (puid, servername),
	INDEX tprocessed (tprocessed),
	INDEX pid (pid));
create table monitor (SCP varchar(4) not null primary key,
	status tinyint(4) not null,
	begin_state datetime not null,
	ts TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP);
create table locker  (pproc varchar(128) not null primary key,
	ptimestamp datetime,
	puser varchar(128) not null default 'none',
	plock int(2));
create table QR (prefetch_results_id int(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
    puid varchar(32) not null,
	SIUID varchar(68) not null,
    prefetch_pending_id int(10) UNSIGNED,
	qraet varchar(32),
	qraec varchar(32),
	qrport smallint(5) UNSIGNED,
	qrip varchar(32),
	qrstatus varchar(16) not null default 'Hold',
    pname varchar(64),
	pid varchar(32),
	psex varchar(8),
	pbday datetime,
	study_date date,
	study_time time,
	Accession varchar(32),
	study_description varchar(255),
	body_part_examined varchar(255),
	modality varchar(8),
	QueryDate datetime,
	RetrieveDate datetime,
	NumImages int(8),
	primary key (puid, SIUID));
create table Prefetch (prefetch_id int(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
    puid varchar(32) not null,
	qraet varchar(32),
	qraec varchar(32),
	qrport smallint(5) UNSIGNED,
	qrip varchar(32));
create table server (server_id int(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	servername varchar(64) not null,
	machine_id varchar(64) not null,
	hostname varchar(128),
	version varchar(16),
	first_seen datetime not null,
	last_seen datetime,
	active int(1) not null default 1,
	start_error text,
	start_error_at datetime,
	primary key (servername),
	unique key machine_id (machine_id));
create table conf_rec (conf_rec_id bigint(20) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	conf_name varchar(64) not null default 'default',
	conf_server varchar(128) not null default 'localhost',
	rec_type varchar(32) not null default '1',
	rec_port int(5) default 2000,
	rec_dir varchar(128) not null default '/var/opt/primal/inbound',
	rec_log_full_path varchar(128) not null default '/var/log/primal/receive.log',
	rec_log_level varchar(32) not null default 'debug',
	rec_aet varchar(32) not null default 'PRIMAL',
	rec_time_out int(5) not null default 10,
	proc_dir varchar(128) not null default '/var/opt/primal/processing',
	proc_log_full_path varchar(128) not null default '/var/log/primal/process.log',
	out_dir varchar(128) not null default '/var/opt/primal/outbound',
	rec_comp_level int(5) not null default 6,
	out_log_full_path varchar(128) not null default '/var/log/primal/send.log',
	sent_dir varchar(128) not null default '/var/opt/primal/sent',
	hold_dir varchar(128) not null default '/var/opt/primal/hold',
	error_dir varchar(128) not null default '/var/opt/primal/error',
	dupe int(5) not null default 0,
	pass_through int(1) not null default 0,
	ret_period int(10) not null default 4320,
	active int(1) not null default 1,
	new_dirs tinyint(1) not null default 1,
 	primary key (conf_rec_id));
create table conf_proc (conf_proc_id int(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	conf_rec_id bigint(20) UNSIGNED not null default 0,
	proc_name varchar(64) not null default 'default',
	proc_type varchar(32) not null default 'tag',
	proc_tag varchar(64) not null default '0010,0010',
	proc_operator varchar(32) not null default '=',
	proc_cond varchar(32) not null default '0',
	proc_action varchar(8) not null default 'allow',
	proc_action_value varchar(128) not null default 'UNK',
	proc_order int(5) not null default 1, 
	proc_dest int(10) default 0,
	active int(1) not null default 1,
	primary key (conf_proc_id));
create table conf_send (conf_send_id int(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	conf_rec_id bigint(20) UNSIGNED not null default 0,
	send_name varchar(64) not null default 'default',
	send_org varchar(5) not null default 'UNK',
	send_aet varchar(32) not null default 'PRIMAL',
  	send_aec varchar(32) not null default 'PRIMAL',
	send_hip varchar(32) not null default '0.0.0.0',
	send_type varchar(32) not null default '1',
	send_arc_dir varchar(256) not null default '/var/opt/primal/archive',
	send_port int(5) default 2000,
	send_time_out int(5) not null default 10,
	send_comp_level int(5) not null default 0,
	send_retry int(5) not null default 3,
	send_username varchar(32) not null default 'primal',
	send_password varchar(32) not null default 'primal',
	send_order int(5) not null default 1,
	send_encrypt int(1) not null default 0,
	email_on_fail int(1) not null default 1,
	active int(1) not null default 1,
	primary key (conf_send_id));
create table config (id int UNSIGNED UNIQUE not null AUTO_INCREMENT,
	conf_name varchar(64) UNIQUE not null,
	conf_value varchar(256) not null default '0',
  	PRIMARY KEY (id));
create table page_columns (id int(4) not null primary key,
	name varchar(32) not null,
	dorder int(4) not null);
create table user_columns	(user_id varchar(32) not null primary key,
	Column1_Visible BOOLEAN not null default FALSE,
	Column1_Order tinyint(4) not null default 1,
	Column2_Visible BOOLEAN not null default FALSE,
	Column2_Order tinyint(4) not null default 2,
	Column3_Visible BOOLEAN not null default FALSE,
	Column3_Order tinyint(4) not null default 3,
	Column4_Visible BOOLEAN not null default FALSE,
	Column4_Order tinyint(4) not null default 4,
	Column5_Visible BOOLEAN not null default FALSE,
	Column5_Order tinyint(4) not null default 5,
	Column6_Visible BOOLEAN not null default FALSE,
	Column6_Order tinyint(4) not null default 6,
	Column7_Visible BOOLEAN not null default FALSE,
	Column7_Order tinyint(4) not null default 7,
	Column8_Visible BOOLEAN not null default TRUE,
	Column8_Order tinyint(4) not null default 8,
	Column9_Visible BOOLEAN not null default FALSE,
	Column9_Order tinyint(4) not null default 9,
	Column10_Visible BOOLEAN not null default TRUE,
	Column10_Order tinyint(4) not null default 10,
	Column11_Visible BOOLEAN not null default TRUE,
	Column11_Order tinyint(4) not null default 11,
	Column12_Visible BOOLEAN not null default FALSE,
	Column12_Order tinyint(4) not null default 12,
	Column13_Visible BOOLEAN not null default TRUE,
	Column13_Order tinyint(4) not null default 13,
	Column14_Visible BOOLEAN not null default TRUE,
	Column14_Order tinyint(4) not null default 14,
	Column15_Visible BOOLEAN not null default FALSE,
	Column15_Order tinyint(4) not null default 15,
	Column16_Visible BOOLEAN not null default TRUE,
	Column16_Order tinyint(4) not null default 16,
	Column17_Visible BOOLEAN not null default FALSE,
	Column17_Order tinyint(4) not null default 17,
	Column18_Visible BOOLEAN not null default FALSE,
	Column18_Order tinyint(4) not null default 18,
	Column19_Visible BOOLEAN not null default FALSE,
	Column19_Order tinyint(4) not null default 19);
create table ticket			(ticket_num INT(8) not null AUTO_INCREMENT PRIMARY key, 
	destination varchar(64) not null, 
	proc_id INT(8) not null);
create table procedure_matching	(procedure_id int(10) UNSIGNED UNIQUE not null AUTO_INCREMENT, 
	modality varchar (8) not null,
	study_description varchar(256),
	body_part varchar(64)
	);
insert into user (loginid, login_sec_level, username, active, password, rec_sec) values('primal', '255', 'primal', '-1', 'cHJpbWFs', '');
insert into page_columns (id, name, dorder) values(1, 'Start Receive', 1);
insert into page_columns (id, name, dorder) values(2, 'Patient Name', 2);
insert into page_columns (id, name, dorder) values(3, 'Patient ID', 3);
insert into page_columns (id, name, dorder) values(4, 'Accession #', 4);
insert into page_columns (id, name, dorder) values(5, 'DOB', 5);
insert into page_columns (id, name, dorder) values(6, 'MOD', 6);
insert into page_columns (id, name, dorder) values(7, 'Study Date', 7);
insert into page_columns (id, name, dorder) values(8, 'End Receive', 8);
insert into page_columns (id, name, dorder) values(9, '# images rec', 9);
insert into page_columns (id, name, dorder) values(10, 'Start Process Date', 10);
insert into page_columns (id, name, dorder) values(11, 'End Process Date', 11);
insert into page_columns (id, name, dorder) values(12, 'Destination', 12);
insert into page_columns (id, name, dorder) values(13, 'Start Send Date', 13);
insert into page_columns (id, name, dorder) values(14, 'End Send Date', 14);
insert into page_columns (id, name, dorder) values(15, '# images sent', 15);
insert into page_columns (id, name, dorder) values(16, 'PRIMAL ID', 16);
insert into page_columns (id, name, dorder) values(17, 'Sender AET', 17);
insert into page_columns (id, name, dorder) values(18, 'Case ID', 18);
insert into page_columns (id, name, dorder) values(19, 'Status', 19);
insert into locker (pproc, plock) values ('config_edit', '0');
create index image_puid_indx on image(puid);
create index series_modality on series(Modality);
insert into config (conf_name, conf_value) values ('use_db', '0');
insert into config (conf_name, conf_value) values ('study_group_minutes', '10');
insert into config (conf_name, conf_value) values ('hl7_keep_days', '90');
insert into config (conf_name, conf_value) values ('disk_stop_pct', '95');
insert into config (conf_name, conf_value) values ('disk_resume_pct', '90');
insert into config (conf_name, conf_value) values ('disk_prune_pct', '80');
insert into config (conf_name, conf_value) values ('disk_override', '0');
insert into config (conf_name, conf_value) values ('audit_keep_years', '10');
insert into config (conf_name, conf_value) values ('DBVER', '19');
INSERT INTO conf_rec SET conf_name = '!Global!', conf_server = 'localhost', rec_type = '1', rec_port = 2000, rec_dir = '/var/opt/primal/inbound', rec_log_full_path = '/var/log/primal/receive.log', rec_log_level = 'debug', rec_aet = 'PRIMAL', rec_time_out = 10, proc_dir = '/var/opt/primal/processing', proc_log_full_path = '/var/log/primal/process.log', out_dir = '/var/opt/primal/outbound', rec_comp_level = 6, out_log_full_path = '/var/log/primal/send.log', sent_dir = '/var/opt/primal/sent', hold_dir = '/var/opt/primal/hold', error_dir = '/var/opt/primal/error', dupe = 0, pass_through = 0, ret_period = 4320, active = 1;
INSERT INTO conf_proc SET conf_rec_id = (SELECT conf_rec_id FROM conf_rec WHERE conf_name = '!Global!' LIMIT 1), proc_name = '!Global!', proc_type = 'tag', proc_tag = '0010,0010', proc_operator = '=', proc_cond = '%', proc_action = 'allow', proc_order = 0, proc_dest = 0, active = 1;
INSERT INTO conf_send SET conf_rec_id = (SELECT conf_rec_id FROM conf_rec WHERE conf_name = '!Global!' LIMIT 1), send_name = '!Global!', send_aet = 'PRIMAL', send_aec = 'PRIMAL', send_hip = '0.0.0.0', send_type = '1', send_port = 104, send_time_out = 10, send_comp_level = 0, send_retry = 3, send_username = 'primal', send_password = 'primal', send_order = 0, active = 1;

DROP DATABASE IF EXISTS mirth_primal;
CREATE DATABASE IF NOT EXISTS mirth_primal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
use mirth_primal;
create table rec (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
    rec_date datetime not null default "1970-01-01 00:00:00",
    accn varchar(65) not null default 0,
    org varchar(5) not null default "UNK",
    study_date datetime not null default "1970-01-01 00:00:00",
    siuid varchar(60) not null default 0,
    send_date datetime not null default "1970-01-01 00:00:00",
    send_status int not null default 0,
    INDEX accn (accn));
-- HL7 receivers' inbox: an HL7 engine inserts each whole message (and rec_id to pick one of several HL7
-- receivers on a server).  status: 0 new, 1 being processed, 2 done, 3 failed (error says why).
create table hl7_msg (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	rec_id bigint(20) UNSIGNED,
	tarrive datetime not null default CURRENT_TIMESTAMP,
	message mediumtext not null,
	status tinyint(1) not null default 0,
	servername varchar(64),
	tclaimed datetime,
	tdone datetime,
	puid varchar(32),
	error varchar(256),
	primary key (id),
	INDEX status (status, rec_id));
-- No logins are created here.  install.bash (or, with the RPMs, the administrator) grants PRIMAL's
-- login primal.* and mirth_primal.*, and Mirth Connect's 'mirth' login mirth_primal.* when it exists.

DROP DATABASE IF EXISTS primpsg;
CREATE DATABASE IF NOT EXISTS primpsg CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
use primpsg;
CREATE TABLE images (
  id mediumint(9) NOT NULL AUTO_INCREMENT,
  SOPIUID varchar(128) NOT NULL,
  SIUID varchar(128) NOT NULL,
  NEWSOPIUID varchar(128) NOT NULL,
  ACCN varchar(64) DEFAULT NULL,
  IMAGENUM int(5) NOT NULL default 0,
  CREATED datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=348632 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
