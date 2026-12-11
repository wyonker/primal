-- Version 1.00.00
-- 2026-12-11
-- Database step 7: HL7 receivers (receiver type 3).  An HL7 engine (Mirth Connect or any other) inserts
-- each whole message, as received, into mirth_primal.hl7_msg.  The prim_server of the server that has the
-- HL7 receiver claims it, gives it a PRIMAL ID, runs the receiver's rules on it and records it in
-- primal.hl7msg, which the HL7 Messages page shows.  mirth_primal.rec (the key image workflow) is not
-- changed.  Run with "mysql primal", like every step, so the mirth_primal table is named in full.

-- The inbox.  The engine fills in message (and rec_id to pick one of several HL7 receivers on a server);
-- status: 0 new, 1 being processed, 2 done, 3 failed (error says why).
CREATE TABLE IF NOT EXISTS mirth_primal.hl7_msg (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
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
	INDEX status (status, rec_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- PRIMAL's record of each message: its PRIMAL ID, a few fields for the list, and the message itself.
CREATE TABLE IF NOT EXISTS hl7msg (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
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
	INDEX pid (pid)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- How many days messages are kept (both tables).
INSERT IGNORE INTO config (conf_name, conf_value) VALUES ('hl7_keep_days', '90');

-- A new user's study list starts without End Receive, Start/End Process, Start/End Send and PRIMAL ID
-- (Visible 1 hides a column).  Users who already have settings keep them.
ALTER TABLE user_columns ALTER COLUMN Column8_Visible SET DEFAULT TRUE,
	ALTER COLUMN Column10_Visible SET DEFAULT TRUE,
	ALTER COLUMN Column11_Visible SET DEFAULT TRUE,
	ALTER COLUMN Column13_Visible SET DEFAULT TRUE,
	ALTER COLUMN Column14_Visible SET DEFAULT TRUE,
	ALTER COLUMN Column16_Visible SET DEFAULT TRUE;
