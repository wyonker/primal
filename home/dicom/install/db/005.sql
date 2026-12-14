-- Version 1.00.01
-- 2026-12-14
-- Database step 5: everything to UTF-8 (utf8mb4, collation utf8mb4_unicode_ci).  Until now the databases
-- were latin1, so a patient name or description with a character Latin-1 doesn't have (Arabic, Greek,
-- Japanese, ...) could not be stored, and the receive retried it forever.  prim_server 4.06.00 and the
-- web pages now talk to MariaDB in utf8mb4, and prim_server converts each file's text from its Specific
-- Character Set to UTF-8 before recording it.
--
-- Converts the three databases (primal, mirth_primal, primpsg) and every table in them that isn't
-- utf8mb4_unicode_ci yet.  It goes by information_schema, so a table or database a server doesn't have
-- is simply skipped, and running it again does nothing.  Each table is rebuilt (ALTER TABLE ... CONVERT
-- TO), which takes a while on a big image table; primal_db stops prim_server and Mirth while it runs.
-- The stored latin1 text converts as it is.  The new collation also ignores case and, like the old one,
-- most accents; a table whose unique key holds two values that only differ by a letter latin1_swedish_ci
-- tells apart but utf8mb4_unicode_ci doesn't (A and A with a ring, say) makes this step stop with a duplicate key
-- error: primal_db says so, and the backup it made puts things back.

DELIMITER //
BEGIN NOT ATOMIC
	DECLARE bDone INT DEFAULT 0;
	DECLARE strSchema VARCHAR(64);
	DECLARE strTable VARCHAR(64);
	DECLARE curTables CURSOR FOR
		SELECT table_schema, table_name FROM information_schema.tables
		WHERE table_schema IN ('primal', 'mirth_primal', 'primpsg') AND table_type = 'BASE TABLE'
			AND (table_collation IS NULL OR table_collation <> 'utf8mb4_unicode_ci');
	DECLARE CONTINUE HANDLER FOR NOT FOUND SET bDone = 1;

	-- The databases' defaults, for tables made later.  Plain statements, not PREPARE: MariaDB 10.5 (EL9)
	-- can't prepare ALTER DATABASE (error 1295).
	IF EXISTS (SELECT 1 FROM information_schema.schemata WHERE schema_name = 'primal' AND default_collation_name <> 'utf8mb4_unicode_ci') THEN
		ALTER DATABASE `primal` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
	END IF;
	IF EXISTS (SELECT 1 FROM information_schema.schemata WHERE schema_name = 'mirth_primal' AND default_collation_name <> 'utf8mb4_unicode_ci') THEN
		ALTER DATABASE `mirth_primal` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
	END IF;
	IF EXISTS (SELECT 1 FROM information_schema.schemata WHERE schema_name = 'primpsg' AND default_collation_name <> 'utf8mb4_unicode_ci') THEN
		ALTER DATABASE `primpsg` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
	END IF;

	-- Every table, with its text columns.
	OPEN curTables;
	tables: LOOP
		FETCH curTables INTO strSchema, strTable;
		IF bDone THEN
			LEAVE tables;
		END IF;
		SET @strSql = CONCAT('ALTER TABLE `', strSchema, '`.`', strTable, '` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
		PREPARE stmt FROM @strSql;
		EXECUTE stmt;
		DEALLOCATE PREPARE stmt;
	END LOOP;
	CLOSE curTables;
END//
DELIMITER ;
