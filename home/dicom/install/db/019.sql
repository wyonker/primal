-- Version 1.00.00
-- 2026-12-23
-- Database step 19 (PRIMAL 6.01.00).  Changes to existing studies take a while on a very large database.

-- No more receiver access "ALL".  A user sees the studies of the receivers ticked for them on Edit User, and no
-- others, primal included.  Users who had ALL start with none.
update user set rec_sec = '' where upper(trim(rec_sec)) = 'ALL';

-- receive.status, the last step a study finished, or what became of its files (see install.sql).  move_error: why it
-- couldn't be moved to the next folder; move_retry: Try again was clicked on its page.
alter table receive add column if not exists status char(1) not null default '',
	add column if not exists move_error varchar(512),
	add column if not exists move_retry tinyint(1) not null default 0,
	add key if not exists status (servername, status),
	add key if not exists move_retry (move_retry);
alter table process add column if not exists dests text;
update receive r set r.status = case
	when not exists (select 1 from image i where i.puid = r.puid and i.servername = r.servername and i.ilocation <> '')
		then if(exists (select 1 from send s join conf_send c on c.conf_send_id = s.tdestnum where s.puid = r.puid and s.complete = 1 and c.send_type = '4'), 'a', 'x')
	when exists (select 1 from send s where s.puid = r.puid and s.complete = 1) then 's'
	when exists (select 1 from process p where p.puid = r.puid and p.servername = r.servername and p.complete = 1 and p.perror = 0) then 'p'
	when r.edit_of is not null or r.anon_of is not null then 'p'
	else 'r' end
	where r.status = '' and r.complete = 1;

-- A receiver's folders are made once, when it is new: those there are now aren't new, those added later are.
alter table conf_rec add column if not exists new_dirs tinyint(1) not null default 0;
alter table conf_rec modify new_dirs tinyint(1) not null default 1;

-- Why prim_server didn't start (a folder missing), for Server Overview.
alter table server add column if not exists start_error text,
	add column if not exists start_error_at datetime;

-- The study list's Status column.
alter table user_columns add column if not exists Column19_Visible boolean not null default false,
	add column if not exists Column19_Order tinyint(4) not null default 19;
insert ignore into page_columns (id, name, dorder) values (19, 'Status', 19);
