-- Version 1.00.00
-- 2026-12-09
-- Database step 6: reprocessing a study.  The study page (resend.php) queues a request in the reprocess
-- table; prim_server on the server that holds the study copies its files under a new PRIMAL ID and sends
-- that through processing and sending again.  The new receive's reprocess_of is the PRIMAL ID it was
-- copied from, so the pages can show what was reprocessed from what.

ALTER TABLE receive ADD COLUMN IF NOT EXISTS reprocess_of varchar(32) AFTER group_puid,
	ADD INDEX IF NOT EXISTS reprocess_of (reprocess_of);

-- One row per request.  status: 0 queued, 1 working, 2 done (new_puid is the copy), 3 failed (message says why).
CREATE TABLE IF NOT EXISTS reprocess (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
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
	INDEX status (status, servername)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
