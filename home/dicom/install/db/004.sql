-- Version 1.00.00
-- 2026-12-08
-- Database step 4: study grouping.  Some senders send each series of a study in its own association,
-- and each association is received as its own PUID.  receive.group_puid ties the PUIDs of one study
-- together (the group's first PUID); prim_server sets it for new receives, and the study list shows each
-- group as one line.  config study_group_minutes is how close together they must arrive (0: no grouping).

ALTER TABLE receive ADD COLUMN IF NOT EXISTS group_puid varchar(32) AFTER puid,
	ADD INDEX IF NOT EXISTS group_puid (group_puid, tstartrec),
	ADD INDEX IF NOT EXISTS studyID (studyID);

INSERT IGNORE INTO config (conf_name, conf_value) VALUES ('study_group_minutes', '10');

-- Group the receives already in the database the same way prim_server groups new ones: the same study
-- (study row), receiver and server, each starting no more than 10 minutes after the latest end (or start,
-- while still receiving) of the ones before it.  A receive with no study row is its own group.
UPDATE receive r JOIN (
	SELECT id, FIRST_VALUE(puid) OVER (PARTITION BY pk, grp ORDER BY tstartrec, id) AS first_puid
	FROM (
		SELECT id, puid, tstartrec, pk, SUM(newgrp) OVER (PARTITION BY pk ORDER BY tstartrec, id) AS grp
		FROM (
			SELECT id, puid, tstartrec, pk,
				CASE WHEN prev_end IS NULL OR tstartrec > prev_end + INTERVAL 10 MINUTE THEN 1 ELSE 0 END AS newgrp
			FROM (
				SELECT id, puid, tstartrec,
					CONCAT_WS('|', IFNULL(studyID, CONCAT('r', id)), rec_id, servername) AS pk,
					MAX(COALESCE(tendrec, tstartrec)) OVER (PARTITION BY IFNULL(studyID, CONCAT('r', id)), rec_id, servername
						ORDER BY tstartrec, id ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING) AS prev_end
				FROM receive
			) a
		) b
	) c
) g ON g.id = r.id
SET r.group_puid = g.first_puid
WHERE r.group_puid IS NULL;

-- Destinations: send_type is a number (1 DICOM, 2 SCP, 3 FTP, 4 archive), as Setup stores it, but the
-- column's default and the !Global! destination said 'dicom', which prim_server does not know.
ALTER TABLE conf_send ALTER send_type SET DEFAULT '1';
UPDATE conf_send SET send_type = '1' WHERE send_type = 'dicom';
