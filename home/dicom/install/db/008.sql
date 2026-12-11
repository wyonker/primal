-- Version 1.00.00
-- 2026-12-11
-- Database step 8: editing DICOM tags (tagedit.php).  An edit never changes the study it was made on:
-- prim_server on the server that holds the study copies it under a new PRIMAL ID (an edited copy,
-- receive.edit_of) and changes the copy.  Until the copy is sent, further edits change that same copy;
-- once it has been sent, an edit makes a new copy from it.  An edited copy isn't processed: it is sent
-- only to the destinations chosen on its study page.

ALTER TABLE receive ADD COLUMN IF NOT EXISTS edit_of varchar(32) AFTER reprocess_of,
	ADD INDEX IF NOT EXISTS edit_of (edit_of);

-- An edited copy has its own study row (edit_puid is its PRIMAL ID), so its new patient and study values
-- don't change what the original shows.  Every other study row has edit_puid ''.
ALTER TABLE study ADD COLUMN IF NOT EXISTS edit_puid varchar(32) not null default '' AFTER sRequestedProcedureID;
ALTER TABLE study DROP PRIMARY KEY, ADD PRIMARY KEY (org, SIUID, edit_puid);

-- One row per request.  action: 1 edit tags, 2 delete an unsent edited copy.  status: 0 queued,
-- 1 working, 2 done (draft_puid is the copy changed), 3 failed (message says why).
CREATE TABLE IF NOT EXISTS tag_edit (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
	puid varchar(32) not null,
	servername varchar(64) not null,
	action tinyint(1) not null default 1,
	trequest datetime not null,
	requested_by varchar(36),
	tdone datetime,
	status tinyint(1) not null default 0,
	draft_puid varchar(32),
	message varchar(256),
	primary key (id),
	INDEX puid (puid),
	INDEX draft_puid (draft_puid),
	INDEX status (status, servername)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- The tags one edit changes.  tag is "gggg,eeee"; scope 1 the whole study, 2 one series (seriuid),
-- 3 one image (sopiuid).  old_value (from the first image changed) and images are filled in by prim_server.
CREATE TABLE IF NOT EXISTS tag_edit_change (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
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
	INDEX edit_id (edit_id)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
