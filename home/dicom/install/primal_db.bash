#!/bin/bash
#Version 1.01.00
#2026-12-08
# Author:  Will Yonker
# License GPLv3
#
# Creates, upgrades, backs up and restores PRIMAL's databases: primal, mirth_primal (HL7 results) and
# primpsg (the key images get_key_image.bash has made).  Installed as /opt/primal/bin/primal_db.
#
#   primal_db upgrade [--no-backup] [install.sql]
#                                    bring the databases to the current layout one step at a time
#                                    (ALTER TABLE); does nothing when they are already current.  On a
#                                    server with no PRIMAL databases it creates them from install.sql
#                                    (default /opt/primal/share/install.sql).
#   primal_db rebuild [install.sql]  back up, load install.sql, then put the backed-up rows back
#                                    (for repairs, and for databases too old to have a DBVER)
#   primal_db backup                 dump each of them that exists to a new folder in the backup folder
#   primal_db restore <folder>       replace the databases with the dumps in <folder>, as they were then
#                                    (the current ones are backed up first)
#   primal_db list                   list the backups
#
# The backup folder is /var/opt/primal/db_backup (or PRIMAL_DB_BACKUP=), readable by root only: the
# dumps hold patient information.  Old backups are not removed; delete the folders you don't need.
# Run as root.  Logs in with the mysql client's defaults (root over the local socket, or /root/.my.cnf).
#
# The layout's version is DBVER, a whole number in primal.config.  install.sql is the newest layout and
# sets the newest DBVER.  The db folder next to it has one file for each later DBVER: 003.sql, 004.sql,
# ...  Each one has the statements (ALTER TABLE ...) that take a database from the DBVER before it to
# its own number.  Each statement is written so that running it again does no harm.
#
# upgrade, step by step:
#   1. Reads DBVER from the database and from install.sql.  If they are the same, there is nothing to
#      do, and nothing is stopped or backed up.  If the database's is higher, it stops with an error
#      (this PRIMAL is older than the database).  If there is no DBVER, or one older than the first
#      step, it does a rebuild instead.
#   2. Checks that every step file it needs is there.
#   3. Stops prim_server and Mirth Connect (any running service named *mirth* or *mcservice*) if they
#      are running, so nothing is written while the tables change.
#   4. Backs up the databases (as backup does), unless --no-backup is given.  MariaDB cannot undo a
#      table change, so this backup is how to undo the upgrade if a step goes wrong.  It is never
#      restored automatically.
#   5. Runs each step in turn, and sets DBVER to the step's number after it succeeds.  If one fails, it
#      stops there, and DBVER says how far it got.  Fix the cause and run upgrade again (it carries on
#      from that step), or put the backup back with restore.
#   6. Starts the services it stopped.
#
# rebuild, step by step:
#   1. Stops the services, as upgrade does, and backs up each database (gzipped mysqldump).
#   2. Loads install.sql, which replaces the three databases with empty ones in the current layout,
#      with its default rows (the !Global! receiver, the page columns, DBVER, ...).
#   3. For each backed-up database: loads its backup into a temporary database, then for each table
#      that is in both, replaces the default rows with the backed-up ones, copying the columns both
#      layouts have.  Columns that are new get their defaults.  Columns and tables that are gone are
#      named, and stay in the backup.  The row counts are checked.  DBVER becomes install.sql's.
#   4. If any step fails, the databases are put back from the backup as they were.
# Logins are not touched (install.sql creates none, and a database's grants outlive it being replaced).

set -u -o pipefail
DBS="primal mirth_primal primpsg"
BACKUP_ROOT=${PRIMAL_DB_BACKUP:-/var/opt/primal/db_backup}
SQL_DEFAULT=/opt/primal/share/install.sql
#prim_server, and Mirth Connect under whatever name its systemd unit has (mcservice, mirthconnect, ...).
SERVICES="prim_server.service"
TMP_SUFFIX=_primal_db_tmp
STOPPED=""
BACKUP_DIR=""
BACKED_UP=""
#The oldest DBVER the step files start from; older databases are rebuilt.
FIRST_DBVER=2

fStartServices()
{
	local S
	for S in $STOPPED
	do
		echo "Starting $S"
		systemctl start "$S" || echo "WARNING:  $S did not start; start it by hand." >&2
	done
	STOPPED=""
}

fDie()
{
	echo "ERROR:  $1" >&2
	fStartServices
	exit 1
}

fStopServices()
{
	local S
	for S in $SERVICES $(systemctl list-units --type=service --state=active --plain --no-legend 2>/dev/null | awk '{print $1}' | grep -i -E 'mirth|mcservice')
	do
		if systemctl is-active --quiet "$S"
		then
			echo "Stopping $S"
			systemctl stop "$S" || fDie "Cannot stop $S.  Nothing was changed."
			STOPPED="$STOPPED $S"
		fi
	done
}

#One value, or one value per line.
fSql() { mysql -N -B -e "$1"; }

fExists() { [ "$(fSql "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '$1';")" == "1" ]; }

#Loads a dump made by fBackup (tables only, no database name in it) into database $1.
fLoad() { { echo "SET FOREIGN_KEY_CHECKS = 0;"; zcat "$2"; } | mysql "$1"; }

#Dumps each database that exists into a new folder.  Sets BACKUP_DIR and BACKED_UP.
fBackup()
{
	local DB F N=1 STAMP
	STAMP=$(date +%Y%m%d_%H%M%S)
	BACKUP_DIR="$BACKUP_ROOT/$STAMP"
	BACKED_UP=""
	mkdir -p "$BACKUP_ROOT" && chmod 700 "$BACKUP_ROOT" || fDie "Cannot create $BACKUP_ROOT."
	#Two backups in the same second (a restore right after a backup) get _2, _3, ...
	until mkdir -m 700 "$BACKUP_DIR" 2>/dev/null
	do
		N=$((N+1))
		[ $N -le 99 ] || fDie "Cannot create a backup folder in $BACKUP_ROOT."
		BACKUP_DIR="$BACKUP_ROOT/${STAMP}_$N"
	done
	#Stored functions and procedures (routines) and scheduled events are backed up too, if MariaDB can list
	#them; mysqldump stops if it can't.  It can't when MariaDB's own tables for them (mysql.proc,
	#mysql.event) are missing, damaged or from an older version (errors such as 1728 or 1805, "the table
	#is probably corrupted"), usually after MariaDB was upgraded, or its data copied, without running
	#mariadb-upgrade; or, for events, when the scheduler is disabled in its settings (error 1577).
	#Listing them, as mysqldump does, is the test.  PRIMAL's own databases have neither, so they are
	#skipped then, with a note.
	local ROUTINES="--routines" EVENTS="--events" ERR SKIPPED=""
	if ! ERR=$(mysql -N -B -e "SHOW FUNCTION STATUS WHERE Db = 'mysql'; SHOW PROCEDURE STATUS WHERE Db = 'mysql';" 2>&1 >/dev/null)
	then
		ROUTINES="--skip-routines"
		SKIPPED="stored functions and procedures"
		echo "  (MariaDB can't list stored functions and procedures here: ${ERR##*: })"
	fi
	if ! ERR=$(mysql -N -B -e "SELECT COUNT(*) FROM information_schema.EVENTS;" 2>&1 >/dev/null)
	then
		EVENTS="--skip-events"
		SKIPPED="${SKIPPED:+$SKIPPED and }scheduled events"
		echo "  (MariaDB can't list scheduled events here: ${ERR##*: })"
	fi
	if [ -n "$SKIPPED" ]
	then
		echo "  So $SKIPPED are not backed up (PRIMAL's databases have none).  To repair MariaDB's own"
		echo "  tables, run mariadb-upgrade and then systemctl restart mariadb."
	fi
	for DB in $DBS
	do
		if ! fExists "$DB"
		then
			echo "  $DB: not on this server; nothing to back up."
			continue
		fi
		F="$BACKUP_DIR/$DB.sql.gz"
		mysqldump --single-transaction $ROUTINES --triggers $EVENTS --hex-blob --complete-insert "$DB" | gzip > "$F" \
			|| fDie "The backup of $DB failed (see above).  Nothing was changed."
		zcat "$F" | tail -1 | grep -q '^-- Dump completed' || fDie "The backup of $DB ($F) is incomplete.  Nothing was changed."
		echo "  $DB: $F ($(du -h "$F" | cut -f1))"
		BACKED_UP="$BACKED_UP $DB"
	done
	if [ -z "$BACKED_UP" ]
	then
		rmdir "$BACKUP_DIR"
		BACKUP_DIR=""
	fi
}

#Replaces each database that has a dump in folder $1 with that dump.
fRestore()
{
	local F DB
	for F in "$1"/*.sql.gz
	do
		[ -e "$F" ] || continue
		DB=$(basename "$F" .sql.gz)
		case " $DBS " in
			*" $DB "*) ;;
			*) echo "  $F: not a PRIMAL database; skipped."; continue ;;
		esac
		mysql -e "DROP DATABASE IF EXISTS \`$DB\`; CREATE DATABASE \`$DB\`;" && fLoad "$DB" "$F" || return 1
		echo "  $DB: restored from $F"
	done
}

#Puts back the rows of database $1 from its backup into the freshly loaded layout.
fMerge()
{
	local DB=$1 TMP="$1$TMP_SUFFIX" T COLS GONE SQLTXT OLDN NEWN
	mysql -e "DROP DATABASE IF EXISTS \`$TMP\`; CREATE DATABASE \`$TMP\`;" && fLoad "$TMP" "$BACKUP_DIR/$DB.sql.gz" || return 1
	if ! fExists "$DB"
	then
		echo "  $DB: not in install.sql any more; its rows are only in the backup."
		mysql -e "DROP DATABASE \`$TMP\`;"
		return 0
	fi
	SQLTXT="SET FOREIGN_KEY_CHECKS = 0;"
	for T in $(fSql "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$TMP' AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME;")
	do
		if [ "$(fSql "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$DB' AND TABLE_NAME = '$T';")" != "1" ]
		then
			echo "  $DB.$T: not in the new layout; its rows are only in the backup."
			continue
		fi
		COLS=$(fSql "SET SESSION group_concat_max_len = 1000000;
			SELECT GROUP_CONCAT(CONCAT('\`', o.COLUMN_NAME, '\`') ORDER BY o.ORDINAL_POSITION SEPARATOR ', ')
			FROM information_schema.COLUMNS o JOIN information_schema.COLUMNS n
			  ON n.TABLE_SCHEMA = '$DB' AND n.TABLE_NAME = o.TABLE_NAME AND n.COLUMN_NAME = o.COLUMN_NAME
			WHERE o.TABLE_SCHEMA = '$TMP' AND o.TABLE_NAME = '$T' AND n.GENERATION_EXPRESSION IS NULL;")
		GONE=$(fSql "SELECT GROUP_CONCAT(o.COLUMN_NAME) FROM information_schema.COLUMNS o
			LEFT JOIN information_schema.COLUMNS n ON n.TABLE_SCHEMA = '$DB' AND n.TABLE_NAME = o.TABLE_NAME AND n.COLUMN_NAME = o.COLUMN_NAME
			WHERE o.TABLE_SCHEMA = '$TMP' AND o.TABLE_NAME = '$T' AND n.COLUMN_NAME IS NULL;")
		[ -n "$GONE" ] && [ "$GONE" != "NULL" ] && echo "  $DB.$T: column(s) $GONE not in the new layout; their values are only in the backup."
		[ -n "$COLS" ] && [ "$COLS" != "NULL" ] || { echo "  $DB.$T: no columns in common; its rows are only in the backup."; continue; }
		SQLTXT="$SQLTXT DELETE FROM \`$DB\`.\`$T\`; INSERT INTO \`$DB\`.\`$T\` ($COLS) SELECT $COLS FROM \`$TMP\`.\`$T\`;"
	done
	mysql -e "$SQLTXT" || return 1
	#Every backed-up row must have come back.
	for T in $(fSql "SELECT t.TABLE_NAME FROM information_schema.TABLES t JOIN information_schema.TABLES n
		ON n.TABLE_SCHEMA = '$DB' AND n.TABLE_NAME = t.TABLE_NAME WHERE t.TABLE_SCHEMA = '$TMP' AND t.TABLE_TYPE = 'BASE TABLE';")
	do
		OLDN=$(fSql "SELECT COUNT(*) FROM \`$TMP\`.\`$T\`;") && NEWN=$(fSql "SELECT COUNT(*) FROM \`$DB\`.\`$T\`;") || return 1
		if [ "$OLDN" != "$NEWN" ]
		then
			echo "  $DB.$T: $OLDN rows backed up but $NEWN put back." >&2
			return 1
		fi
	done
	mysql -e "DROP DATABASE \`$TMP\`;" || return 1
	echo "  $DB: rows put back"
	return 0
}

fRollback()
{
	local DB
	echo "ERROR:  $1.  Putting the databases back from $BACKUP_DIR..." >&2
	for DB in $DBS
	do
		mysql -e "DROP DATABASE IF EXISTS \`$DB$TMP_SUFFIX\`;"
	done
	if fRestore "$BACKUP_DIR"
	then
		fDie "The upgrade failed; the databases are back as they were before it (backup: $BACKUP_DIR)."
	else
		fDie "The upgrade failed, and so did putting the databases back.  Fix the cause, then run: primal_db restore $BACKUP_DIR"
	fi
}

fRebuild()
{
	local SQL=${1:-$SQL_DEFAULT} NEWVER DB
	[ -r "$SQL" ] || fDie "Cannot read $SQL."
	fStopServices
	echo "Backing up the databases"
	fBackup
	echo "Loading $SQL"
	if ! mysql < "$SQL"
	then
		[ -n "$BACKED_UP" ] || fDie "Loading $SQL failed.  There were no PRIMAL databases before it."
		fRollback "Loading $SQL failed"
	fi
	if [ -z "$BACKED_UP" ]
	then
		echo "There were no PRIMAL databases; created them."
		fStartServices
		return 0
	fi
	NEWVER=$(fSql "SELECT conf_value FROM primal.config WHERE conf_name = 'DBVER' LIMIT 1;" 2>/dev/null)
	echo "Putting the rows back"
	for DB in $BACKED_UP
	do
		fMerge "$DB" || fRollback "Putting the rows of $DB back failed"
	done
	if [ -n "$NEWVER" ] && [[ " $BACKED_UP " == *" primal "* ]]
	then
		mysql -e "DELETE FROM primal.config WHERE conf_name = 'DBVER'; INSERT INTO primal.config (conf_name, conf_value) VALUES ('DBVER', '$NEWVER');" \
			|| fRollback "Setting DBVER failed"
		echo "  primal: DBVER $NEWVER"
	fi
	echo "Rebuilt.  The backup from before it is $BACKUP_DIR."
	fStartServices
}

#The DBVER install.sql $1 sets.
fSqlVersion() { sed -n "s/.*[Vv][Aa][Ll][Uu][Ee][Ss] *('DBVER', *'\([0-9]*\)').*/\1/p" "$1" | head -1; }

#Brings the databases to install.sql's DBVER with the step files.  $1: 1 to skip the backup; $2: install.sql.
fUpgrade()
{
	local NOBACKUP=$1 SQL=${2:-$SQL_DEFAULT} STEPS LATEST CUR N F DB ANY=""
	[ -r "$SQL" ] || fDie "Cannot read $SQL."
	STEPS="$(dirname "$SQL")/db"
	LATEST=$(fSqlVersion "$SQL")
	[[ "$LATEST" =~ ^[0-9]+$ ]] || fDie "$SQL sets no DBVER."
	for DB in $DBS
	do
		fExists "$DB" && ANY="$ANY $DB"
	done
	if [ -z "$ANY" ]
	then
		echo "There are no PRIMAL databases; creating them from $SQL"
		mysql < "$SQL" || fDie "Loading $SQL failed."
		echo "Created (DBVER $LATEST)."
		return 0
	fi
	if ! fExists primal
	then
		echo "There is no primal database (only$ANY); rebuilding, which keeps their rows."
		fRebuild "$SQL"
		return
	fi
	CUR=$(fSql "SELECT conf_value FROM primal.config WHERE conf_name = 'DBVER' ORDER BY id DESC LIMIT 1;" 2>/dev/null)
	if ! [[ "$CUR" =~ ^[0-9]+$ ]] || [ "$CUR" -lt "$FIRST_DBVER" ]
	then
		echo "The primal database has ${CUR:+DBVER $CUR}${CUR:-no DBVER}, older than the upgrade steps start from ($FIRST_DBVER); rebuilding, which keeps the rows."
		fRebuild "$SQL"
		return
	fi
	if [ "$CUR" -eq "$LATEST" ]
	then
		echo "The databases are up to date (DBVER $CUR); nothing to do."
		return 0
	fi
	[ "$CUR" -lt "$LATEST" ] || fDie "The database is DBVER $CUR, newer than this PRIMAL's ($LATEST, from $SQL).  Install the newer PRIMAL again.  Nothing was changed."
	for (( N = CUR + 1; N <= LATEST; N++ ))
	do
		F=$(printf "%s/%03d.sql" "$STEPS" "$N")
		[ -r "$F" ] || fDie "Upgrade step $F is missing.  Nothing was changed."
	done
	echo "Upgrading the databases from DBVER $CUR to $LATEST"
	fStopServices
	if [ "$NOBACKUP" -eq 1 ]
	then
		echo "Not backing up (--no-backup)."
	else
		echo "Backing up the databases"
		fBackup
	fi
	for (( N = CUR + 1; N <= LATEST; N++ ))
	do
		F=$(printf "%s/%03d.sql" "$STEPS" "$N")
		echo "  Step $N: $F"
		mysql primal < "$F" || fDie "Step $N ($F) failed (see above); the databases are at DBVER $((N - 1)).  Fix the cause and run primal_db upgrade again, or put them back as they were: primal_db restore ${BACKUP_DIR:-<a backup folder>}"
		mysql -e "UPDATE primal.config SET conf_value = '$N' WHERE conf_name = 'DBVER';" || fDie "Step $N was done, but setting DBVER to $N failed."
	done
	echo "Upgraded to DBVER $LATEST.${BACKUP_DIR:+  The backup from before it is $BACKUP_DIR.}"
	fStartServices
}

[ "$(id -u)" -eq 0 ] || fDie "Run as root."
mysql -e "SELECT 1;" >/dev/null || fDie "Cannot log in to MariaDB (as root, or with /root/.my.cnf)."

case "${1:-}" in
	backup)
		echo "Backing up the databases"
		fBackup
		[ -n "$BACKUP_DIR" ] && echo "Backed up to $BACKUP_DIR." || echo "There are no PRIMAL databases on this server."
		;;
	upgrade)
		NOBACKUP=0
		if [ "${2:-}" == "--no-backup" ]
		then
			NOBACKUP=1
			shift
		fi
		fUpgrade "$NOBACKUP" "${2:-}"
		;;
	rebuild)
		fRebuild "${2:-}"
		;;
	restore)
		[ -n "${2:-}" ] || fDie "Name the backup folder: primal_db restore <folder> (see primal_db list)."
		FROM=$(cd "$2" 2>/dev/null && pwd) || fDie "No folder $2."
		ls "$FROM"/*.sql.gz >/dev/null 2>&1 || fDie "No dumps (*.sql.gz) in $FROM."
		for F in "$FROM"/*.sql.gz
		do
			zcat "$F" | tail -1 | grep -q '^-- Dump completed' || fDie "$F is incomplete or damaged.  Nothing was changed."
		done
		fStopServices
		echo "Backing up the current databases first"
		fBackup
		echo "Restoring from $FROM"
		fRestore "$FROM" || fDie "The restore failed (see above).  The databases from before it are in ${BACKUP_DIR:-(none)}."
		echo "Restored.  The databases from before the restore are in ${BACKUP_DIR:-(there were none)}."
		fStartServices
		;;
	list)
		[ -d "$BACKUP_ROOT" ] && ls -1 "$BACKUP_ROOT" | while read -r D
		do
			echo "$BACKUP_ROOT/$D  $(du -sh "$BACKUP_ROOT/$D" | cut -f1)  $(ls "$BACKUP_ROOT/$D" | sed 's/\.sql\.gz$//' | tr '\n' ' ')"
		done
		;;
	*)
		sed -n '7,20p' "$0" | sed 's/^# \{0,1\}//'
		exit 1
		;;
esac
