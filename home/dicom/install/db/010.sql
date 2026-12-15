-- Version 1.00.00
-- 2026-12-15
-- Database step 10: the encryption key and archive restores.  archive_restore holds requests to decrypt an
-- archived study back onto this server (to view or edit it); key_request holds requests to move the
-- encryption key to a key server and back (setup_key.php).

-- Requests to restore an archived study (resend.php, tagedit.php): prim_server decrypts the study's encrypted
-- archive copy back into its receiver's sent folder.  status 0 waiting, 1 working, 2 done, 3 failed.
create table if not exists archive_restore (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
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
create table if not exists key_request (id bigint(10) UNSIGNED UNIQUE not null AUTO_INCREMENT,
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
