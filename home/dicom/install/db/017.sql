-- Version 1.00.00
-- 2026-12-23
-- Database step 17: the audit trail (PRIMAL 5.08.00).
--  - audit_log: who did what on the web pages, when, from which address, and to which study.  The patient ID
--    and accession number are kept with each entry, so it still says whose study it was after the study is gone.
--  - The triggers: only a login with all privileges on primal (prim_server's, root) may change or delete
--    entries.  The web pages' own login can only add them.
--  - config audit_keep_years: prim_server removes entries older than this (0 keeps them forever).

create table if not exists audit_log (id bigint(20) UNSIGNED not null AUTO_INCREMENT,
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
create or replace trigger audit_log_update before update on audit_log for each row
begin
	if not exists (select 1 from mysql.db where User = substring_index(user(), '@', 1) and Db = 'primal' and Drop_priv = 'Y')
		and not exists (select 1 from mysql.user where User = substring_index(user(), '@', 1) and Drop_priv = 'Y') then
		signal sqlstate '45000' set message_text = 'audit_log entries can not be changed by this login';
	end if;
end//
create or replace trigger audit_log_delete before delete on audit_log for each row
begin
	if not exists (select 1 from mysql.db where User = substring_index(user(), '@', 1) and Db = 'primal' and Drop_priv = 'Y')
		and not exists (select 1 from mysql.user where User = substring_index(user(), '@', 1) and Drop_priv = 'Y') then
		signal sqlstate '45000' set message_text = 'audit_log entries can not be deleted by this login';
	end if;
end//
delimiter ;
insert ignore into config (conf_name, conf_value) values ('audit_keep_years', '10');
