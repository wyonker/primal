-- Version 1.00.00
-- 2026-12-08
-- Database step 3: brings a DBVER 2 database to the layout of install.sql 1.01.02.
--
-- DBVER 2 was set in April 2026; the table layout changed many times after that while DBVER stayed 2
-- (each upgrade reloaded install.sql then).  So a DBVER 2 database can be anywhere between the two, and
-- every statement here is safe to run whether or not its change is already there: ADD ... IF NOT
-- EXISTS, MODIFY to the final definition, CREATE ... IF NOT EXISTS.
-- primal_db runs it with primal as the current database.  Existing rows are kept; folder paths in
-- conf_rec rows are not changed (migrate_layout.bash does that), only the defaults for new rows.

-- Longer patient names and IDs, and PRIMAL IDs (puid) of 32 characters.
ALTER TABLE patient MODIFY pname varchar(194), MODIFY pid varchar(64) not null;
ALTER TABLE receive MODIFY puid varchar(32) not null;
ALTER TABLE process MODIFY puid varchar(32) not null;
ALTER TABLE send MODIFY puid varchar(32) not null,
	MODIFY tdestnum int(10) UNSIGNED,
	MODIFY tdest varchar(64) not null,
	ADD COLUMN IF NOT EXISTS slocation varchar(256) AFTER complete;
ALTER TABLE study_puid MODIFY puid varchar(32) not null;
ALTER TABLE series MODIFY puid varchar(32) not null, MODIFY Modality varchar(16);
ALTER TABLE image MODIFY puid varchar(32) not null;
ALTER TABLE QR MODIFY puid varchar(32) not null;
ALTER TABLE Prefetch MODIFY puid varchar(32) not null;

-- Users: AD logins, and the study list's refresh delay (10 seconds unless the user sets it).
ALTER TABLE user ADD COLUMN IF NOT EXISTS ad_user int(1) not null default 0 AFTER active,
	MODIFY refresh_delay int(4) default 10;

-- Studies: the client ID, and longer case IDs.
ALTER TABLE study ADD COLUMN IF NOT EXISTS sClientID varchar(64) AFTER sClientName,
	MODIFY sCaseID varchar(64) DEFAULT "0";

-- The servers sharing this database (prim_server adds its own row).
CREATE TABLE IF NOT EXISTS server (server_id int(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	servername varchar(64) not null,
	machine_id varchar(64) not null,
	hostname varchar(128),
	version varchar(16),
	first_seen datetime not null,
	last_seen datetime,
	active int(1) not null default 1,
	primary key (servername),
	unique key machine_id (machine_id));

-- Default folders for new receivers and archive destinations are under /var/opt/primal.
ALTER TABLE conf_rec
	ALTER rec_dir SET DEFAULT '/var/opt/primal/inbound',
	ALTER proc_dir SET DEFAULT '/var/opt/primal/processing',
	ALTER out_dir SET DEFAULT '/var/opt/primal/outbound',
	ALTER sent_dir SET DEFAULT '/var/opt/primal/sent',
	ALTER hold_dir SET DEFAULT '/var/opt/primal/hold',
	ALTER error_dir SET DEFAULT '/var/opt/primal/error';
ALTER TABLE conf_proc ADD COLUMN IF NOT EXISTS proc_action_value varchar(128) not null default 'UNK' AFTER proc_action;
ALTER TABLE conf_send ADD COLUMN IF NOT EXISTS send_arc_dir varchar(256) not null default '/var/opt/primal/archive' AFTER send_type;

-- Each config setting once: keep the newest row of any name that is there more than once.
DELETE c1 FROM config c1 JOIN config c2 ON c1.conf_name = c2.conf_name AND c1.id < c2.id;
ALTER TABLE config MODIFY conf_name varchar(64) not null, ADD UNIQUE KEY IF NOT EXISTS conf_name (conf_name);

-- The HL7 results database (Mirth Connect), on servers that never had it.
CREATE DATABASE IF NOT EXISTS mirth_primal;
CREATE TABLE IF NOT EXISTS mirth_primal.rec (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
    rec_date datetime not null default "1970-01-01 00:00:00",
    accn varchar(65) not null default 0,
    org varchar(5) not null default "UNK",
    study_date datetime not null default "1970-01-01 00:00:00",
    siuid varchar(60) not null default 0,
    send_date datetime not null default "1970-01-01 00:00:00",
    send_status int not null default 0,
    INDEX accn (accn));

-- The key image database (get_key_image.bash), on servers that never had it.
CREATE DATABASE IF NOT EXISTS primpsg;
CREATE TABLE IF NOT EXISTS primpsg.images (
  id mediumint(9) NOT NULL AUTO_INCREMENT,
  SOPIUID varchar(128) NOT NULL,
  SIUID varchar(128) NOT NULL,
  NEWSOPIUID varchar(128) NOT NULL,
  ACCN varchar(64) DEFAULT NULL,
  IMAGENUM int(5) NOT NULL default 0,
  CREATED datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;
