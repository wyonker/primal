-- Study columns filled from a dropped package.conf (CASEID, ID, NAME).  install.sql already creates new
-- databases this way; run this once on older ones:
--   mysql -u root primal < upgrade_study_package.sql
--
--   study.sCaseID     16 -> 64   CASEID
--   study.sClientID   new, 64    ID (prim_store_server tried to write this column, which didn't exist)
--   study.sClientName (unchanged, 256)  NAME
use primal;
ALTER TABLE study MODIFY sCaseID varchar(64) DEFAULT "0";
ALTER TABLE study ADD COLUMN sClientID varchar(64) AFTER sClientName;
