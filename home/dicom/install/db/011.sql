-- Version 1.00.00
-- 2026-12-15
-- Database step 11: the disk space guard.  When any disk PRIMAL uses is disk_stop_pct full, prim_server stops
-- on that server (receiving, processing, sending, requests, retention) until every disk is below
-- disk_resume_pct.  disk_override = 1 ("Keep running" on the overview page) carries on regardless, until no
-- disk is at the stop level.  disk_prune_pct (0 off) has retention remove the oldest sent studies early once
-- a sent folder's disk is that full.  disk_status is what prim_server last saw, for the web pages.

insert ignore into config (conf_name, conf_value) values ('disk_stop_pct', '95');
insert ignore into config (conf_name, conf_value) values ('disk_resume_pct', '90');
insert ignore into config (conf_name, conf_value) values ('disk_prune_pct', '80');
insert ignore into config (conf_name, conf_value) values ('disk_override', '0');

-- One row for each disk (filesystem) a server's PRIMAL writes to: how full it is, whether it is at the stop
-- level (is_full = 1), what PRIMAL keeps there, and what is waiting because of it.
create table if not exists disk_status (servername varchar(64) not null,
	mount varchar(256) not null,
	pct tinyint(3) UNSIGNED not null default 0,
	free_mb bigint(20) UNSIGNED not null default 0,
	is_full tinyint(1) not null default 0,
	uses varchar(1024),
	paused varchar(1024),
	tchecked datetime not null,
	primary key (servername, mount));
