-- Add the server table to an existing PRIMAL database.  install.sql already creates it in new
-- databases; run this once on older ones, before starting the new prim_server:
--   mysql -u root primal < upgrade_server_table.sql
--
-- One row per PRIMAL server sharing this database.  prim_server registers itself on first start
-- (its name from SERVERNAME in /etc/primal/primal.db, and this machine's /etc/machine-id), then
-- refuses to start if the name belongs to another machine, or if this machine is registered under a
-- different name.  last_seen is updated while it runs.  Set active = 0 to retire a server: it then
-- refuses to start.  To rename a server, use "prim_server -rename <old> <new>" on that server.
use primal;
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
