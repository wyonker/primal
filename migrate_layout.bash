#!/bin/bash
#Version 1.00.01
#2026-12-07
# Author:  Will Yonker
# License GPLv3
#
# Moves a PRIMAL server's study data from /home/dicom (install.bash 21 and earlier) to /var/opt/primal,
# and updates the paths stored in the database to match.  Run it once, after install.bash 22 or later.
#
#   ./migrate_layout.bash          show what would be done; change nothing
#   ./migrate_layout.bash --yes    do it
#
# What it does, for this server only (SERVERNAME in /etc/primal/primal.db, or the hostname):
#   1. Stops prim_server.
#   2. Moves each data folder /home/dicom/<name> that this server uses (its receivers' folders and
#      archive folders, plus the standard ones if they exist) to /var/opt/primal/<name>: a rename on
#      the same disk, otherwise a copy that is checked before the original is removed.  A symlink is
#      left at the old path, so anything still using it (an old script, primal.conf) keeps working.
#   3. Updates the paths in the database: the receivers' folders (conf_rec), their destinations' archive
#      folders (conf_send.send_arc_dir), and this server's study locations (receive.fullpath,
#      image.ilocation, send.slocation).  Log paths under /home/dicom/logs become /var/log/primal.
#   4. Removes the old .bash scripts in /home/dicom and its program folders (bin, scripts, install, ...),
#      the old pipeline prim_server replaces; data folders are not searched.  First,
#      any script this server's active script rules use that is only in /home/dicom/scripts is copied to
#      /opt/primal/scripts, where prim_server runs them; if a copy fails, no scripts are removed.
#   5. Starts prim_server.
# Paths outside /home/dicom are left alone.  Running it again only does what is still left to do.
# The old programs other than the .bash scripts (bin, share, ...) are not touched.

OLD_ROOT="/home/dicom"
NEW_DATA="/var/opt/primal"
NEW_LOGS="/var/log/primal"
SCRIPT_DIR="/opt/primal/scripts"
DBCONF="${PRIMAL_DB_CONF:-/etc/primal/primal.db}"
LOG="/var/log/primal/migrate_layout.log"
#Folders in /home/dicom that hold programs, not data.
NOT_DATA="bin share install scripts logs build source"
#Data folders earlier versions created (the defaults for new receivers were inbound ... error).
STANDARD="inbound processing outbound sent hold error archive receive process send"

DOIT=0
case "${1:-}" in
	--yes) DOIT=1 ;;
	"") ;;
	*) echo "Usage: $0 [--yes]"; exit 2 ;;
esac

if [ "`whoami`" != "root" ]
then
	echo "You must be root to run this script.  Exiting."
	exit 1
fi
mkdir -p /var/log/primal

fLog() {
	echo "$1"
	if [ $DOIT -eq 1 ]
	then
		echo "`date '+%Y-%m-%d %H:%M:%S'`   $1" >> "$LOG"
	fi
}
fDie() {
	fLog "ERROR:  $1"
	exit 1
}

#Database login from primal.db, passed to mysql in a private file (not on the command line).
fConf() {
	sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$DBCONF" | tr -d '\r' | head -1 | sed 's/[[:space:]]*$//'
}
[ -r "$DBCONF" ] || fDie "$DBCONF not found."
DBNAME=`fConf DBNAME`; DBUSER=`fConf DBUSER`; DBPASS=`fConf DBPASS`; DBHOST=`fConf DBHOST`; DBPORT=`fConf DBPORT`
SERVERNAME=`fConf SERVERNAME`
if [ -z "$SERVERNAME" ]
then
	SERVERNAME=`hostname`
fi
[ -n "$DBNAME" ] || fDie "DBNAME is not set in $DBCONF."
MYCNF=`mktemp`
trap 'rm -f "$MYCNF"' EXIT
chmod 600 "$MYCNF"
{
	echo "[client]"
	echo "user=$DBUSER"
	echo "password=$DBPASS"
	echo "host=${DBHOST:-localhost}"
	if [ -n "$DBPORT" ] && [ "$DBPORT" != "0" ]
	then
		echo "port=$DBPORT"
	fi
} > "$MYCNF"
fSql() {
	mysql --defaults-extra-file="$MYCNF" -N -B "$DBNAME" -e "$1"
}
fSqlStr() {  # $1 as a quoted SQL string: backslashes doubled, quotes doubled
	local STR="${1//\\/\\\\}"
	STR="${STR//\'/\'\'}"
	printf "'%s'" "$STR"
}
fSql "SELECT 1;" >/dev/null || fDie "Could not connect to database $DBNAME with the login in $DBCONF."
SRV=`fSqlStr "$SERVERNAME"`

if [ $DOIT -eq 0 ]
then
	echo "Preview: nothing is changed.  Run '$0 --yes' to do this."
fi
fLog "Moving PRIMAL data for server $SERVERNAME from $OLD_ROOT to $NEW_DATA."

#This server's receivers and their destinations.
RECIDS=`fSql "SELECT GROUP_CONCAT(conf_rec_id) FROM conf_rec WHERE conf_server = $SRV;"`
if [ -z "$RECIDS" ] || [ "$RECIDS" == "NULL" ]
then
	fLog "NOTE:  no receivers are assigned to $SERVERNAME (conf_rec.conf_server); only study locations are updated."
	RECIDS="0"
fi

#The data folders to move: the first folder under /home/dicom of every path this server's configuration
#uses, plus the standard folders that exist.
DIRS=`fSql "SELECT rec_dir FROM conf_rec WHERE conf_rec_id IN ($RECIDS)
	UNION SELECT proc_dir FROM conf_rec WHERE conf_rec_id IN ($RECIDS)
	UNION SELECT out_dir FROM conf_rec WHERE conf_rec_id IN ($RECIDS)
	UNION SELECT sent_dir FROM conf_rec WHERE conf_rec_id IN ($RECIDS)
	UNION SELECT hold_dir FROM conf_rec WHERE conf_rec_id IN ($RECIDS)
	UNION SELECT error_dir FROM conf_rec WHERE conf_rec_id IN ($RECIDS)
	UNION SELECT send_arc_dir FROM conf_send WHERE conf_rec_id IN ($RECIDS);" 2>/dev/null \
	| sed -n "s#^$OLD_ROOT/\{1,\}\([^/]\{1,\}\).*#\1#p"`
NAMES=""
for NAME in $DIRS $STANDARD
do
	case " $NOT_DATA " in *" $NAME "*) continue ;; esac
	case " $NAMES " in *" $NAME "*) continue ;; esac
	if [ -d "$OLD_ROOT/$NAME" ] || [ -L "$OLD_ROOT/$NAME" ]
	then
		NAMES="$NAMES $NAME"
	fi
done

#Programs that must not write to the folders while they move.
if [ $DOIT -eq 1 ]
then
	if systemctl is-active --quiet prim_server.service
	then
		fLog "Stopping prim_server."
		systemctl stop prim_server.service || fDie "Could not stop prim_server."
	fi
	for SVC in prim_receive_server prim_process_server prim_send_server prim_qr_server
	do
		if systemctl is-active --quiet "$SVC.service" 2>/dev/null
		then
			fDie "$SVC is still running.  Run install.bash first (it retires the old services)."
		fi
	done
	if pgrep -f "$OLD_ROOT/scp.bash" >/dev/null
	then
		fDie "The old receiver scripts ($OLD_ROOT/scp.bash) are running.  Run install.bash first."
	fi
else
	fLog "Would stop prim_server."
fi

if [ $DOIT -eq 1 ]; then mkdir -p "$NEW_DATA"; fi
FAILED=0
for NAME in $NAMES
do
	SRC="$OLD_ROOT/$NAME"
	DST="$NEW_DATA/$NAME"
	if [ -L "$SRC" ]
	then
		fLog "$SRC is already moved (it is a link to `readlink "$SRC"`)."
		continue
	fi
	if [ $DOIT -eq 0 ]
	then
		fLog "Would move $SRC to $DST (`du -sh "$SRC" 2>/dev/null | cut -f1`) and leave a link at $SRC."
		continue
	fi
	SAMEFS=0
	if [ "`stat -L -c %d "$SRC"`" == "`stat -L -c %d "$NEW_DATA"`" ]
	then
		SAMEFS=1
	fi
	if [ $SAMEFS -eq 1 ] && { [ ! -e "$DST" ] || rmdir "$DST" 2>/dev/null; }
	then
		#Same disk and nothing there yet: a rename, which is instant and can't half-finish.
		mv "$SRC" "$DST" || { fLog "ERROR:  could not move $SRC to $DST."; FAILED=1; continue; }
	else
		#Another disk, or files already there: copy, check, then remove the original.
		fLog "Copying $SRC to $DST (`du -sh "$SRC" 2>/dev/null | cut -f1`)."
		mkdir -p "$DST"
		if ! cp -a "$SRC/." "$DST/"
		then
			fLog "ERROR:  copying $SRC to $DST failed; $SRC is unchanged."
			FAILED=1
			continue
		fi
		NSRC=`find "$SRC" -type f | wc -l`
		NMISSING=`cd "$SRC" && find . -type f | while read -r F; do [ -f "$DST/$F" ] || echo x; done | wc -l`
		if [ "$NMISSING" -ne 0 ]
		then
			fLog "ERROR:  $NMISSING of $NSRC files from $SRC are missing in $DST; $SRC is unchanged."
			FAILED=1
			continue
		fi
		rm -rf "$SRC" || { fLog "ERROR:  could not remove $SRC after copying it."; FAILED=1; continue; }
	fi
	chown root:root "$DST"
	chmod 755 "$DST"
	ln -s "$DST" "$SRC" || { fLog "ERROR:  could not create the link $SRC."; FAILED=1; continue; }
	fLog "Moved $SRC to $DST."
done
if [ $FAILED -ne 0 ]
then
	fDie "Some folders were not moved (see above).  The database was not changed and prim_server was not started.  Fix the problem and run this again."
fi

#The database: every path that starts with /home/dicom/ (or is /home/dicom), for this server only.
fNewPath() {  # SQL expression for column $1 with the new prefix
	echo "IF($1 LIKE '$OLD_ROOT/logs/%' OR $1 = '$OLD_ROOT/logs', CONCAT('$NEW_LOGS', SUBSTRING($1, LENGTH('$OLD_ROOT/logs') + 1)), CONCAT('$NEW_DATA', SUBSTRING($1, LENGTH('$OLD_ROOT') + 1)))"
}
fOld() {  # SQL condition: column $1 is under /home/dicom
	echo "($1 = '$OLD_ROOT' OR $1 LIKE '$OLD_ROOT/%')"
}
fUpdate() {  # $1 table, $2 column, $3 which rows
	local WHERE="$3 AND `fOld $2`"
	local N
	N=`fSql "SELECT COUNT(*) FROM $1 WHERE $WHERE;"` || fDie "Could not read $1.$2."
	if [ "$N" -eq 0 ]
	then
		return
	fi
	if [ $DOIT -eq 0 ]
	then
		fLog "Would update $N $1.$2 path(s), for example: $(fSql "SELECT CONCAT($2, ' -> ', $(fNewPath $2)) FROM $1 WHERE $WHERE LIMIT 1;")"
		return
	fi
	fSql "UPDATE $1 SET $2 = $(fNewPath $2) WHERE $WHERE;" || fDie "Could not update $1.$2."
	fLog "Updated $N $1.$2 path(s)."
}
for COL in rec_dir proc_dir out_dir sent_dir hold_dir error_dir rec_log_full_path proc_log_full_path out_log_full_path
do
	fUpdate conf_rec $COL "conf_rec_id IN ($RECIDS)"
done
fUpdate conf_send send_arc_dir "conf_rec_id IN ($RECIDS)"
fUpdate receive fullpath "servername = $SRV"
fUpdate image ilocation "servername = $SRV"
fUpdate send slocation "servername = $SRV"

#Paths this server uses that stay where they are.
OTHER=`fSql "SELECT DISTINCT p FROM (SELECT rec_dir p FROM conf_rec WHERE conf_rec_id IN ($RECIDS) UNION SELECT proc_dir FROM conf_rec WHERE conf_rec_id IN ($RECIDS)
	UNION SELECT out_dir FROM conf_rec WHERE conf_rec_id IN ($RECIDS) UNION SELECT sent_dir FROM conf_rec WHERE conf_rec_id IN ($RECIDS)
	UNION SELECT hold_dir FROM conf_rec WHERE conf_rec_id IN ($RECIDS) UNION SELECT error_dir FROM conf_rec WHERE conf_rec_id IN ($RECIDS)
	UNION SELECT send_arc_dir FROM conf_send WHERE conf_rec_id IN ($RECIDS)) x
	WHERE p NOT LIKE '$NEW_DATA/%' AND p <> '$NEW_DATA' AND NOT (p = '$OLD_ROOT' OR p LIKE '$OLD_ROOT/%');" | tr '\n' ' '`
if [ -n "$OTHER" ]
then
	fLog "NOTE:  these folders are outside $OLD_ROOT and stay where they are: $OTHER"
fi

#The old bash pipeline (startup.bash, scp.bash, process.bash, ...) is replaced by prim_server; remove its
#scripts.  First copy the scripts this server's script rules use to the folder prim_server runs them from.
fLog "Checking the scripts this server's script rules use."
RULESCRIPTS=`fSql "SELECT DISTINCT TRIM(p.proc_tag) FROM conf_proc p JOIN conf_rec r ON r.conf_rec_id = p.conf_rec_id
	WHERE p.active = 1 AND p.proc_type = 'script' AND (p.conf_rec_id IN ($RECIDS) OR r.conf_name = '!Global!');"` \
	|| fDie "Could not read the script rules (conf_proc)."
SCRIPTFAILED=0
for SCRIPT in $RULESCRIPTS
do
	case "$SCRIPT" in */*|.|..) continue ;; esac
	if [ -f "$SCRIPT_DIR/$SCRIPT" ]
	then
		continue
	fi
	if [ ! -f "$OLD_ROOT/scripts/$SCRIPT" ]
	then
		fLog "NOTE:  a script rule runs $SCRIPT, but it is not in $SCRIPT_DIR or $OLD_ROOT/scripts."
		continue
	fi
	if [ $DOIT -eq 0 ]
	then
		fLog "Would copy $OLD_ROOT/scripts/$SCRIPT to $SCRIPT_DIR (a script rule uses it)."
		continue
	fi
	mkdir -p "$SCRIPT_DIR"
	if cp -p "$OLD_ROOT/scripts/$SCRIPT" "$SCRIPT_DIR/$SCRIPT" && chown root:root "$SCRIPT_DIR/$SCRIPT" && chmod 755 "$SCRIPT_DIR/$SCRIPT"
	then
		fLog "Copied $OLD_ROOT/scripts/$SCRIPT to $SCRIPT_DIR (a script rule uses it)."
	else
		fLog "ERROR:  could not copy $OLD_ROOT/scripts/$SCRIPT to $SCRIPT_DIR."
		SCRIPTFAILED=1
	fi
done
#Only files, only in /home/dicom itself and its program folders (never a data folder); find doesn't follow links.
OLDSCRIPTS=`{ find "$OLD_ROOT" -maxdepth 1 -name '*.bash' -type f
	for NAME in $NOT_DATA; do [ -d "$OLD_ROOT/$NAME" ] && [ ! -L "$OLD_ROOT/$NAME" ] && find "$OLD_ROOT/$NAME" -name '*.bash' -type f; done
	} 2>/dev/null | sort`
if [ $SCRIPTFAILED -ne 0 ]
then
	fLog "ERROR:  the old .bash scripts in $OLD_ROOT were left in place, because a script could not be copied (see above)."
elif [ -n "$OLDSCRIPTS" ]
then
	NOLD=`echo "$OLDSCRIPTS" | wc -l`
	if [ $DOIT -eq 0 ]
	then
		fLog "Would remove $NOLD old .bash script(s) from $OLD_ROOT:"
		echo "$OLDSCRIPTS" | sed 's/^/    /'
	else
		echo "$OLDSCRIPTS" | while read -r F; do rm -f "$F" && echo "`date '+%Y-%m-%d %H:%M:%S'`   Removed $F" >> "$LOG"; done
		fLog "Removed $NOLD old .bash script(s) from $OLD_ROOT (listed in $LOG)."
	fi
fi

if command -v restorecon >/dev/null 2>&1 && [ $DOIT -eq 1 ]
then
	restorecon -R "$NEW_DATA" >/dev/null 2>&1
fi

if [ $DOIT -eq 1 ]
then
	fLog "Starting prim_server."
	systemctl reset-failed prim_server.service >/dev/null 2>&1
	systemctl start prim_server.service || fLog "ERROR:  prim_server did not start; see journalctl -u prim_server."
	fLog "Done.  The links left in $OLD_ROOT can be removed once nothing uses the old paths."
else
	fLog "Would start prim_server."
fi
exit 0
