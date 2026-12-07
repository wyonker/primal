#!/bin/bash
#Version 2.00.01
#2026-12-03
# Author:  Will Yonker
# License GPLv3
#
# get_key_image.bash: PRIMAL script rule.
#
# The PACS sends PRIMAL a presentation state (GSPS, usually the only file in the study).  This script
# asks the key image API for the rendered key image(s) of that study, wraps each JPEG in DICOM using the
# presentation state's patient and study data, and queues them for the site's destination, held until
# the HL7 "final" arrives (prim_server's send thread releases it).  The presentation state itself is never
# sent: prim_server doesn't queue the receiver's own destinations when a script has queued sends.
#
# Called by prim_server as a script rule (Tag = get_key_image.bash, in /opt/primal/scripts):
#     get_key_image.bash <study folder> <PUID>
# with PRIMAL_SERVERNAME in the environment.  The key images are written to <study folder>.<destination>
# (e.g. .../proc/3_20261203_101500123.2), which prim_server moves with the study (out_dir, then sent_dir)
# and which is the only folder sent.
#
# Settings, hosts and the API token are in /etc/primal/keyimage.conf (root only); see
# etc/primal/keyimage.conf.example.  Database settings come from /etc/primal/primal.db.
#
# Exit 0: done, or nothing to do (no presentation state, unknown site, API has no key image); with nothing
# to send it records a finished send to destination 0, so the presentation state is never sent.
# Exit 1: a configuration or database problem; prim_server then marks the study's processing failed.

set -u
umask 077

CONF=${PRIMAL_KEYIMAGE_CONF:-/etc/primal/keyimage.conf}
DBCONF=${PRIMAL_DB_CONF:-/etc/primal/primal.db}
DCMTK_BIN=${PRIMAL_DCMTK_BIN:-/opt/primal/bin}
GSPS_CLASS="1.2.840.10008.5.1.4.1.1.11.1"

STUDYDIR=${1:-}
PUID=${2:-}
LOG=/var/log/primal/key_image.log

fLog() {
	echo "$(date +"%Y-%m-%d %H:%M:%S")   ${PUID:-?}  $*" >> "$LOG"
}
fDie() {
	fLog "ERROR: $*"
	echo "ERROR: $*"
	exit 1
}
fDone() {
	fLog "$*"
	echo "$*"
	exit 0
}

#---- Arguments and settings --------------------------------------------------------------------------
[[ "$PUID" =~ ^[0-9]+_[0-9]{8}_[0-9]{9}$ ]] || fDie "Usage: $0 <study folder> <PUID>  (bad PUID '$PUID')"
[ -d "$STUDYDIR" ] || fDie "Study folder $STUDYDIR does not exist."
[ "$(basename "$STUDYDIR")" == "$PUID" ] || fDie "Study folder $STUDYDIR is not named for PUID $PUID."
SERVERNAME=${PRIMAL_SERVERNAME:-}
[ -n "$SERVERNAME" ] || fDie "PRIMAL_SERVERNAME is not set (run this as a prim_server script rule)."

[ -r "$CONF" ] || fDie "Cannot read $CONF."
# Only the settings below are taken from the file (it is not run as a script).
KI_API_URL=""; KI_AUTH_TOKEN=""; KI_TLS_VERIFY="yes"; KI_PACS_SSH=""; KI_PACS_SSH_KEY=""
KI_SITES=""; KI_LOOKUP_POSTFIXES=""; KI_HOLD_FOR_HL7="yes"; KI_RESEND_MINUTES="60"; KI_SERIES_NUMBER="5150"
KI_SERIES_UID_ROOT="1.3.12.2.1107.5.1.4.76061"; KI_LOG=""
while IFS='=' read -r strKey strValue; do
	strKey=$(echo "$strKey" | tr -d '[:space:]')
	case "$strKey" in
		KI_API_URL|KI_AUTH_TOKEN|KI_TLS_VERIFY|KI_PACS_SSH|KI_PACS_SSH_KEY|KI_SITES|KI_LOOKUP_POSTFIXES|KI_HOLD_FOR_HL7|KI_RESEND_MINUTES|KI_SERIES_NUMBER|KI_SERIES_UID_ROOT|KI_LOG)
			strValue=${strValue%$'\r'}
			strValue=${strValue#\"}; strValue=${strValue%\"}
			printf -v "$strKey" '%s' "$strValue" ;;
	esac
done < <(grep -E '^[[:space:]]*KI_[A-Z_]+[[:space:]]*=' "$CONF")
[ -n "$KI_LOG" ] && LOG=$KI_LOG
[ -n "$KI_API_URL" ] || fDie "KI_API_URL is not set in $CONF."
[[ "$KI_RESEND_MINUTES" =~ ^[0-9]+$ ]] || fDie "KI_RESEND_MINUTES must be a number."
[[ "$KI_SERIES_NUMBER" =~ ^[0-9]+$ ]] || fDie "KI_SERIES_NUMBER must be a number."
[[ "$KI_SERIES_UID_ROOT" =~ ^[0-9]+(\.[0-9]+)*$ ]] || fDie "KI_SERIES_UID_ROOT must be a UID root (digits and dots)."
CURLOPTS=(-s --max-time 120)
[ "$KI_TLS_VERIFY" == "no" ] && CURLOPTS+=(-k)
SSHOPTS=(-o BatchMode=yes -o ConnectTimeout=15)
[ -n "$KI_PACS_SSH_KEY" ] && SSHOPTS+=(-i "$KI_PACS_SSH_KEY")

#---- Database (settings from primal.db) --------------------------------------------------------------
fDbConf() { grep -E "^[[:space:]]*$1[[:space:]]*=" "$DBCONF" | tail -1 | cut -d '=' -f2- | tr -d '\r' | sed 's/^[[:space:]]*//;s/[[:space:]]*$//'; }
[ -r "$DBCONF" ] || fDie "Cannot read $DBCONF."
DBNAME=$(fDbConf DBNAME); DBUSER=$(fDbConf DBUSER); DBPASS=$(fDbConf DBPASS); DBHOST=$(fDbConf DBHOST); DBPORT=$(fDbConf DBPORT)
MYSQLOPTS=(-N -B --connect-timeout=15)
[ -n "$DBUSER" ] && MYSQLOPTS+=(-u "$DBUSER")
[ -n "$DBHOST" ] && [ "$DBHOST" != "localhost" ] && MYSQLOPTS+=(-h "$DBHOST")
[ -n "$DBPORT" ] && [ "$DBPORT" != "0" ] && MYSQLOPTS+=(-P "$DBPORT")
# $1 = database, $2 = query.  Every value put in a query is checked or escaped first.
fSql() { MYSQL_PWD="$DBPASS" mysql "${MYSQLOPTS[@]}" "$1" -e "$2"; }
fSqlStr() { local s=${1//\\/\\\\}; s=${s//\'/\\\'}; printf "'%s'" "$s"; }

# Nothing to send.  Record a finished send to destination 0 ("nowhere", as before) so prim_server doesn't
# queue the receiver's own destinations and send the presentation state.
fNothing() {
	fLog "$*"
	echo "$*"
	local strCount
	strCount=$(fSql "$DBNAME" "SELECT COUNT(*) FROM send WHERE puid = '$PUID' AND servername = $(fSqlStr "$SERVERNAME");") || fDie "Database query failed (send)."
	if [ "$strCount" == "0" ]; then
		fSql "$DBNAME" "INSERT INTO send SET puid = '$PUID', servername = $(fSqlStr "$SERVERNAME"), tdestnum = 0, tdest = '0', tstartsend = NOW(), tendsend = NOW(), timages = 0, complete = 1;" || fDie "Database insert failed (send)."
	fi
	exit 0
}

#---- DICOM helpers ------------------------------------------------------------------------------------
# First value of a tag in a file ("" if missing).
fTag() { "$DCMTK_BIN/dcmdump" -q -Un +L -s +P "$2" "$1" 2>/dev/null | head -1 | sed -n 's/^[^[]*\[\(.*\)\].*$/\1/p'; }

#---- 1. The presentation state -----------------------------------------------------------------------
PSFILE=""
for strFile in "$STUDYDIR"/*; do
	[ -f "$strFile" ] || continue
	if [ "$(fTag "$strFile" 0008,0016)" == "$GSPS_CLASS" ]; then
		PSFILE=$strFile
		break
	fi
done
[ -n "$PSFILE" ] || fNothing "No presentation state in $STUDYDIR; nothing to do."
SIUID=$(fTag "$PSFILE" 0020,000d)
ACCN=$(fTag "$PSFILE" 0008,0050)
MRN=$(fTag "$PSFILE" 0010,0020)
fLog "Presentation state $(basename "$PSFILE"): Study UID $SIUID, accession $ACCN, institution $(fTag "$PSFILE" 0008,0080)"
[[ "$SIUID" =~ ^[0-9]+(\.[0-9]+)*$ ]] && [ ${#SIUID} -le 64 ] || fNothing "Study Instance UID '$SIUID' is not a valid UID; not making a key image."
[[ "$ACCN" =~ ^[A-Za-z0-9_-]{4,64}$ ]] || fNothing "Accession '$ACCN' is missing or has unexpected characters; not making a key image."

#---- 2. The site (the accession's last 3 characters) and its destination -----------------------------
POSTFIX=${ACCN: -3}
APIACCN=$ACCN              # accession the key image API knows the study by
KEYACCN=${ACCN%???}        # accession written into the key image (without the site)
fSiteDest() {              # destination number for a site from KI_SITES ("SITE:dest SITE:dest ..")
	local strPair
	for strPair in $KI_SITES; do
		[ "${strPair%%:*}" == "$1" ] && { echo "${strPair#*:}"; return; }
	done
}
DESTNUM=$(fSiteDest "$POSTFIX")
if [ -z "$DESTNUM" ] && [ -n "$KI_PACS_SSH" ]; then
	# Not a known site: ask the PACS which accession it has for the study.  A site listed in
	# KI_LOOKUP_POSTFIXES is accepted from there (the key image then keeps the full original accession).
	fLog "Site $POSTFIX has no destination.  Asking the PACS for the study's accession..."
	FOUNDACCN=$(ssh "${SSHOPTS[@]}" "$KI_PACS_SSH" "listLocsforStudy.pl -s $SIUID" 2>>"$LOG" | grep "AccNum" | head -1 | cut -d ':' -f4 | cut -d '[' -f2 | cut -d ']' -f1 | tr -d ' ')
	FOUNDPOSTFIX=${FOUNDACCN: -3}
	if [[ "$FOUNDACCN" =~ ^[A-Za-z0-9_-]{4,64}$ ]] && [[ " $KI_LOOKUP_POSTFIXES " == *" $FOUNDPOSTFIX "* ]]; then
		fLog "PACS has accession $FOUNDACCN; using site $FOUNDPOSTFIX."
		KEYACCN=$ACCN
		APIACCN=$FOUNDACCN
		POSTFIX=$FOUNDPOSTFIX
		DESTNUM=$(fSiteDest "$POSTFIX")
	fi
fi
[ -n "$DESTNUM" ] || fNothing "No destination for site $POSTFIX (KI_SITES in $CONF); not making a key image."
[[ "$DESTNUM" =~ ^[0-9]+$ ]] || fDie "Destination '$DESTNUM' for site $POSTFIX in KI_SITES is not a number."
DESTROW=$(fSql "$DBNAME" "SELECT send_name, active, send_org FROM conf_send WHERE conf_send_id = $DESTNUM;") || fDie "Database query failed (conf_send)."
[ -n "$DESTROW" ] || fDie "Destination $DESTNUM for site $POSTFIX does not exist (conf_send)."
DESTNAME=$(echo "$DESTROW" | cut -f1); DESTACTIVE=$(echo "$DESTROW" | cut -f2); DESTORG=$(echo "$DESTROW" | cut -f3)
[ "$DESTACTIVE" == "0" ] && fLog "WARN: destination $DESTNUM ($DESTNAME) is not active; prim_server won't send to it until it is."
# prim_server sends a held study only to a destination whose org matches the study's site (study.org,
# the last 3 characters of the presentation state's accession).
[ "$DESTORG" != "${ACCN: -3}" ] && fLog "WARN: destination $DESTNUM ($DESTNAME) has org $DESTORG but this study's site is ${ACCN: -3}; prim_server won't send it."
MRN2=${MRN%???}
fLog "Site $POSTFIX -> destination $DESTNUM ($DESTNAME).  Key image accession $KEYACCN, MRN $MRN2."

#---- 3. Key image API: which images ------------------------------------------------------------------
TMPDIR=$(mktemp -d /tmp/primal_keyimage.XXXXXX) || fDie "Cannot create a temporary folder."
TOKEN=""
fCleanup() {
	[ -n "$TOKEN" ] && curl "${CURLOPTS[@]}" -o /dev/null "$KI_API_URL/;jsessionid=$TOKEN?requestType=closeSession"
	rm -rf "$TMPDIR"
}
trap fCleanup EXIT

TOKEN=$(curl "${CURLOPTS[@]}" "$KI_API_URL?requestType=createSession&authToken=$KI_AUTH_TOKEN" | rev | cut -d '"' -f2 | rev)
[[ "$TOKEN" =~ ^[A-Za-z0-9._-]{8,256}$ ]] || { TOKEN=""; fDie "The key image API did not return a session (check KI_API_URL and KI_AUTH_TOKEN)."; }

fApiQuery() { curl "${CURLOPTS[@]}" "$KI_API_URL/;jsessionid=$TOKEN?requestType=query&accessionNo=$APIACCN&procedureId=$1"; }
PROCEDUREID=1
RETVAL=$(fApiQuery $PROCEDUREID)
if echo "$RETVAL" | grep -q "No studies found" && [ -n "$KI_PACS_SSH" ]; then
	# Not found with Requested Procedure ID 1: ask the PACS for the study's RPId and try that.
	RPID=$(ssh "${SSHOPTS[@]}" "$KI_PACS_SSH" "listLocsforStudy.pl -a $APIACCN" 2>>"$LOG" | grep "^RPId" | head -1 | cut -d '[' -f2 | cut -d ']' -f1 | tr -d ' ')
	if [[ "$RPID" =~ ^[0-9]+$ ]] && [ "$RPID" != "1" ]; then
		fLog "No key image for Requested Procedure ID 1; trying $RPID (from the PACS)."
		PROCEDUREID=$RPID
		RETVAL=$(fApiQuery $PROCEDUREID)
	fi
fi
echo "$RETVAL" | grep -q "No studies found" && fNothing "Key image API: no study found for accession $APIACCN; nothing to do."
mapfile -t ARRSOP < <(echo "$RETVAL" | tr ',' '\n' | grep -i "sopinstanceuid" | cut -d ':' -f2- | tr -d '" }]{[' | grep -E '^[0-9]+(\.[0-9]+)*$' | awk '!seen[$0]++')
[ ${#ARRSOP[@]} -gt 0 ] || fNothing "Key image API returned no images for accession $APIACCN."

#---- 4. The PRIMAL key image series for this study (shared by later key images of the same study) ----
SERIUID=$(fSql "$DBNAME" "SELECT SERIUID FROM series WHERE SIUID = '$SIUID' AND SeriesDesc LIKE '%PRIMAL KEY IMAGE%' ORDER BY puid ASC LIMIT 1;") || fDie "Database query failed (series)."
if [ -z "$SERIUID" ]; then
	SERIUID="$KI_SERIES_UID_ROOT.${PUID//_/}"
	fSql "$DBNAME" "INSERT INTO series SET SIUID = '$SIUID', SERIUID = '$SERIUID', puid = '$PUID', SeriesDesc = 'PRIMAL KEY IMAGE', SeriesNumImg = 0, Modality = 'SC';" || fDie "Database insert failed (series)."
	fLog "First key image for this study: new series $SERIUID."
fi
[ ${#SERIUID} -le 64 ] || fDie "Series UID $SERIUID is longer than 64 characters."

#---- 5. Fetch and wrap each key image ----------------------------------------------------------------
KEYDIR="$STUDYDIR.$DESTNUM"
INTMADE=0
for SOPIUID in "${ARRSOP[@]}"; do
	[ ${#SOPIUID} -le 64 ] || { fLog "WARN: SOP Instance UID $SOPIUID is too long; skipped."; continue; }
	ISDONE=$(fSql primpsg "SELECT COUNT(*) FROM images WHERE SOPIUID = '$SOPIUID' AND SIUID = '$SIUID' AND CREATED > NOW() - INTERVAL $KI_RESEND_MINUTES MINUTE;") || fDie "Database query failed (primpsg)."
	if [ "$ISDONE" != "0" ]; then
		fLog "WARN: key image $SOPIUID of $SIUID was made within the last $KI_RESEND_MINUTES minutes; skipped."
		continue
	fi
	JPG="$TMPDIR/key.jpg"
	rm -f "$JPG"
	curl "${CURLOPTS[@]}" -o "$JPG" "$KI_API_URL/;jsessionid=$TOKEN?requestType=wado&studyUID=$SIUID&seriesUID=$SERIUID&objectUID=$SOPIUID&rows=3840&columns=2160"
	if [ "$(head -c 2 "$JPG" 2>/dev/null | od -An -tx1 | tr -d ' \n')" != "ffd8" ]; then
		fLog "WARN: the API did not return a JPEG for $SOPIUID; skipped."
		continue
	fi
	# The image number continues the series across PUIDs of the same study.
	NUMSENT=$(fSql "$DBNAME" "SELECT IFNULL(MAX(SeriesNumImg), 0) + 1 FROM series WHERE SERIUID = '$SERIUID';") || fDie "Database query failed (series count)."
	DCM="$TMPDIR/key.dcm"
	rm -f "$DCM"
	if ! "$DCMTK_BIN/img2dcm" -q -i JPEG -df "$PSFILE" -nsc "$JPG" "$DCM" >> "$LOG" 2>&1; then
		fLog "WARN: img2dcm could not wrap the key image for $SOPIUID; skipped."
		continue
	fi
	if ! "$DCMTK_BIN/dcmodify" -q -nb \
		-i "(0020,000e)=$SERIUID" -i "(0020,0011)=$KI_SERIES_NUMBER" -i "(0020,0013)=$NUMSENT" -i "(0020,0019)=$NUMSENT" \
		-i "(0008,103e)=Key Image" -i "(0010,0020)=$MRN2" -i "(0008,0050)=$KEYACCN" -i "(0008,0060)=SC" "$DCM" >> "$LOG" 2>&1; then
		fLog "WARN: dcmodify could not set the key image's tags for $SOPIUID; skipped."
		continue
	fi
	NEWSOPIUID=$(fTag "$DCM" 0008,0018)
	[[ "$NEWSOPIUID" =~ ^[0-9]+(\.[0-9]+)*$ ]] || { fLog "WARN: the key image for $SOPIUID has no SOP Instance UID; skipped."; continue; }
	mkdir -p "$KEYDIR" || fDie "Cannot create $KEYDIR."
	mv -f "$DCM" "$KEYDIR/SC.$NEWSOPIUID.dcm" || fDie "Cannot write to $KEYDIR."
	fSql "$DBNAME" "UPDATE series SET SeriesNumImg = $NUMSENT WHERE SERIUID = '$SERIUID';" || fDie "Database update failed (series)."
	fSql primpsg "INSERT INTO images SET SOPIUID = '$SOPIUID', SIUID = '$SIUID', NEWSOPIUID = '$NEWSOPIUID', ACCN = $(fSqlStr "$APIACCN"), IMAGENUM = $NUMSENT, CREATED = NOW();" || fDie "Database insert failed (primpsg)."
	fLog "Made key image $NEWSOPIUID (image $NUMSENT) from $SOPIUID."
	INTMADE=$((INTMADE + 1))
done
[ $INTMADE -gt 0 ] || fNothing "No new key images made."

#---- 6. Queue the send ---------------------------------------------------------------------------------
# complete=5 holds it until the HL7 final arrives (or 5 days pass); 0 sends it right away.
COMPLETE=5
[ "$KI_HOLD_FOR_HL7" == "no" ] && COMPLETE=0
EXISTING=$(fSql "$DBNAME" "SELECT COUNT(*) FROM send WHERE puid = '$PUID' AND servername = $(fSqlStr "$SERVERNAME") AND tdestnum = $DESTNUM AND (complete = 0 OR complete > 4);") || fDie "Database query failed (send)."
if [ "$EXISTING" != "0" ]; then
	fDone "Made $INTMADE key image(s) in $KEYDIR; a send to destination $DESTNUM is already queued."
fi
NUMFILES=$(find "$KEYDIR" -maxdepth 1 -name '*.dcm' -type f | wc -l)
fSql "$DBNAME" "INSERT INTO send SET puid = '$PUID', servername = $(fSqlStr "$SERVERNAME"), tdestnum = $DESTNUM, tdest = $(fSqlStr "${DESTNAME:0:64}"), tstartsend = NOW(), timages = $NUMFILES, complete = $COMPLETE, slocation = $(fSqlStr "$KEYDIR");" || fDie "Database insert failed (send)."
if [ $COMPLETE -eq 5 ]; then
	fDone "Made $INTMADE key image(s) in $KEYDIR; queued for destination $DESTNUM ($DESTNAME), held until the HL7 final."
fi
fDone "Made $INTMADE key image(s) in $KEYDIR; queued for destination $DESTNUM ($DESTNAME)."
