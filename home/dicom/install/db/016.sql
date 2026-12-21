-- Version 1.00.00
-- 2026-12-21
-- Database step 16: email (PRIMAL 5.06.00).
--  - user.email: only the primal account's is used (and required): PRIMAL's notices go there.
--  - conf_send.email_on_fail: 1 (the default) emails primal when a send to the destination gives up after
--    its last retry; 0 doesn't (a test destination that fails all the time).
--  - access_request: AD users AD accepted but who have no PRIMAL account ask for one (request_access.php).
--    status 0 waiting, 1 declined (kept, so they can't ask again until an administrator allows it).
--  - mail_queue: emails waiting for prim_server to hand to the mail server (sendmail; Postfix).
--    status 0 waiting, 1 sent, 2 failed (message says why).

alter table user add column email varchar(254) not null default '';
alter table conf_send add column email_on_fail int(1) not null default 1;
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
