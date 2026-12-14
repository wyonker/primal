-- Version 1.00.00
-- 2026-12-14
-- Database step 9: anonymizing studies.  The Anonymize rule action and the Anonymize button (resend.php)
-- make an anonymized copy of a study under a new PRIMAL ID; the original is kept.  The copy's files carry
-- nothing that leads back to the original, but PRIMAL records which study it was made from
-- (receive.anon_of) and who made it (a tag_edit row with action 3).

ALTER TABLE receive ADD COLUMN IF NOT EXISTS anon_of varchar(32) AFTER edit_of,
	ADD INDEX IF NOT EXISTS anon_of (anon_of);

-- tag_edit action 3: anonymize (the button, or a record of what a rule did).  options: the anonymize settings.
ALTER TABLE tag_edit ADD COLUMN IF NOT EXISTS options varchar(64) AFTER action,
	MODIFY requested_by varchar(128);	-- "rule:" and the rule name, for a rule's anonymized copy.
