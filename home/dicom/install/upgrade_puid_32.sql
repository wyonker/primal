-- Widen puid from varchar(24) to varchar(32) on an existing PRIMAL database.
-- A PUID is "<conf_rec_id>_<YYYYMMDD>_<HHMMSSmmm>": 19 characters plus the receiver id, so
-- varchar(32) allows receiver ids of up to 13 digits.  install.sql already creates new
-- databases with varchar(32); run this once on databases created before that change:
--   mysql -u root primal < upgrade_puid_32.sql
-- Each column keeps its NOT NULL and existing keys/indexes.
use primal;
ALTER TABLE receive    MODIFY puid varchar(32) not null;
ALTER TABLE process    MODIFY puid varchar(32) not null;
ALTER TABLE send       MODIFY puid varchar(32) not null;
ALTER TABLE study_puid MODIFY puid varchar(32) not null;
ALTER TABLE series     MODIFY puid varchar(32) not null;
ALTER TABLE image      MODIFY puid varchar(32) not null;
ALTER TABLE QR         MODIFY puid varchar(32) not null;
ALTER TABLE Prefetch   MODIFY puid varchar(32) not null;
