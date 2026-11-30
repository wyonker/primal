-- Update the send table on an existing PRIMAL database.  install.sql already creates new
-- databases this way; run this once on older ones:
--   mysql -u root primal < upgrade_send_slocation.sql
--
-- slocation:  the folder this destination's copy of the study is in now.  prim_server sets it when
--             it queues the send (<out_dir>/<PUID>.<dest> if processing made a copy for that
--             destination, otherwise <out_dir>/<PUID>), sends from it, and updates it when the study
--             moves to sent_dir.  NULL on rows queued before this change; fSend then works the
--             folder out itself.
-- tdestnum:   was tinyint (at most 127), but holds a conf_send_id; widened to match conf_send.
use primal;
ALTER TABLE send ADD COLUMN slocation varchar(256);
ALTER TABLE send MODIFY tdestnum int(10) UNSIGNED;
