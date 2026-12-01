#!/bin/bash

# Should get path, rec_id, aet, aec
#REV 18
#2026-12-01

# Full path to DCMTK's dcmdump (installed by install.bash with "make install" into /usr/local).
# Not taken from PATH, which differs between callers and could find another dcmtk version.
DCMDUMP="/usr/local/bin/dcmdump"

FULLPATH=`echo "$1"|cut -d " " -f1`
RECID=`echo "$1"|cut -d " " -f2`
SENDERAET=`echo "$1"|cut -d " " -f3`
CALLINGAET=`echo "$1"|cut -d " " -f4`
FILENAME=`echo "$1"|cut -d " " -f5`
#Dump the file once and read every tag from that.  +L prints long values in full (dcmdump shortens
#them otherwise); +Un prints UIDs as numbers instead of names such as =CTImageStorage.
DUMP=`"$DCMDUMP" +L +Un "$FULLPATH/$FILENAME" 2>/dev/null`

#Value of a top-level tag, e.g. TagValue "0010,0010" -> DOE^JOHN.  Only lines starting at the left
#edge are used: elements nested inside sequences are indented by dcmdump and are skipped.  The value
#is everything between the first [ and the last ], so values containing [ ] # stay whole.  Empty
#values, shown by dcmdump as "(no value available)" with no brackets, give "".  Tags are lowercase
#hex, as dcmdump prints them.
TagValue() {
	local strLine
	strLine=`printf '%s\n' "$DUMP" | grep -m1 "^($1)"`
	case "$strLine" in
		*\[*\]*)
			strLine="${strLine#*\[}"
			printf '%s' "${strLine%\]*}"
			;;
	esac
}

SIUID=`TagValue "0020,000d"`
SERUID=`TagValue "0020,000e"`
SOPIUID=`TagValue "0008,0018"`
STUDYDESC=`TagValue "0008,1030"`
ACCN=`TagValue "0008,0050"`
PNAME=`TagValue "0010,0010"`
TEMP1=`echo "$PNAME"|cut -d "^" -f1`
TEMP2=`echo "$PNAME"|cut -d "^" -f2`
PNAMESEARCH=`echo "$TEMP1"^"$TEMP2"`
MRN=`TagValue "0010,0020"`
DOB=`TagValue "0010,0030"`
TEMP1=`echo "$DOB"|cut -c1-4`
TEMP2=`echo "$DOB"|cut -c5-6`
TEMP3=`echo "$DOB"|cut -c7-8`
DOBSEARCH=`echo "$TEMP1"-"$TEMP2"-"$TEMP3"`
SERIESDESC=`TagValue "0008,103e"`
STUDYDATE=`TagValue "0008,0020"`
STUDYTIME=`TagValue "0008,0030"|cut -d "." -f1`
TEMPY=`echo "$STUDYDATE"|cut -c1-4`
TEMPMO=`echo "$STUDYDATE"|cut -c5-6`
TEMPD=`echo "$STUDYDATE"|cut -c7-8`
TEMPH=`echo "$STUDYTIME"|cut -c1-2`
TEMPM=`echo "$STUDYTIME"|cut -c3-4`
TEMPS=`echo "$STUDYTIME"|cut -c5-6`
STUDYDATETIME=`echo "$TEMPY"-"$TEMPMO"-"$TEMPD" "$TEMPH":"$TEMPM":"$TEMPS"`
MODALITY=`TagValue "0008,0060"`
ORG=`printf '%s' "$ACCN"|rev|cut -c 1-3|rev`
HOSTNAME=`hostname`

PUID=`echo "$FULLPATH"|rev|cut -d '/' -f1|rev`

echo "`date +"%Y-%m-%d %H:%M:%S"`  " $PUID "Saving " $PNAMESEARCH " Study:" $SIUID " Series:" $SERUID " Image:" $SOPIUID
#see if the patient exists
#echo "SELECT id FROM patient WHERE pname like \"$PNAMESEARCH%\" AND dob=\"$DOBSEARCH\" AND pid=\"$MRN\" AND org=\"$ORG\";"
TEMPT=`echo "SELECT id FROM patient WHERE pname like \"$PNAMESEARCH%\" AND dob=\"$DOBSEARCH\" AND pid=\"$MRN\" AND org=\"$ORG\";" | mysql -N -u root primal`
UPID=`echo "$TEMPT"|grep "^[0-9]*$"`
if [ "$UPID" == "" ] || [ "$UPID" == " " ]  
then
    #insert patient
    echo "INSERT INTO patient SET pname=\"$PNAMESEARCH\", org=\"$ORG\", pid=\"$MRN\", dob=\"$DOB\";" | mysql -N -u root primal
    UPID=`echo "SELECT id FROM patient WHERE pname=\"$PNAMESEARCH\" AND dob=\"$DOB\" AND pid=\"$MRN\" AND org=\"$ORG\";" | mysql -N -u root primal`
fi
echo "`date +"%Y-%m-%d %H:%M:%S"`  " $PUID " Patient ID: " $UPID

#First check to see if we inserted this study already in the receive
NUMSTUDIES=`echo "SELECT COUNT(*) FROM receive WHERE puid = \"$PUID\" AND servername = \"$HOSTNAME\";" | mysql -N -u root primal`
if [ "$NUMSTUDIES" -eq 0 ]; then
    echo "INSERT INTO receive SET puid = \"$PUID\", rec_id = \"$RECID\", fullpath = \"$FULLPATH\", servername = \"$HOSTNAME\", SIUID=\"$SIUID\", tstartrec = NOW(), senderAET = \"$SENDERAET\", callingAET = \"$CALLINGAET\", rec_images=1;" | mysql -N -u root primal
else
    echo "UPDATE receive SET rec_images = rec_images + 1 WHERE puid = \"$PUID\" AND servername = \"$HOSTNAME\" limit 1;" | mysql -N -u root primal
fi

#First check to see if we inserted this study already
NUMSTUDIES=`echo "SELECT COUNT(*) FROM study WHERE org=\"$ORG\" AND SIUID=\"$SIUID\";" | mysql -N -u root primal`
if [ "$NUMSTUDIES" -eq 0 ]; then
    echo "INSERT INTO study SET upid=\"$UPID\", SIUID=\"$SIUID\", servername=\"$HOSTNAME\", studyDesc=\"$STUDYDESC\", AccessionNum=\"$ACCN\", StudyDate=\"$STUDYDATETIME\", StudyModType=\"$MODALITY\", org=\"$ORG\", StudyNumImg=1;" | mysql -N -u root primal
    echo "INSERT INTO study_puid SET studyID=LAST_INSERT_ID(), puid=\"$PUID\";" | mysql -N -u root primal
    STUDYID=`echo "SELECT studyID FROM study_puid WHERE puid=\"$PUID\";" | mysql -N -u root primal`
else
    STUDYID=`echo "SELECT studyID FROM study_puid WHERE puid=\"$PUID\";" | mysql -N -u root primal`
    echo "UPDATE study SET StudyNumImg = StudyNumImg + 1 WHERE ID=\"$STUDYID\" limit 1;" | mysql -N -u root primal
fi
echo "UPDATE receive SET studyID=\"$STUDYID\" WHERE puid=\"$PUID\" AND servername=\"$HOSTNAME\" limit 1;" | mysql -N -u root primal

#First check to see if we inserted this series already
NUMSERIES=`echo "SELECT COUNT(*) FROM series WHERE puid = \"$PUID\" AND SERIUID = \"$SERUID\";" | mysql -N -u root primal`
if [ "$NUMSERIES" -eq 0 ]; then
    echo "INSERT INTO series SET puid = \"$PUID\", SERIUID = \"$SERUID\", SIUID=\"$SIUID\", SeriesDesc=\"$SERIESDESC\", Modality=\"$MODALITY\", SeriesNumImg=1;" | mysql -N -u root primal
else
    echo "UPDATE series SET SeriesNumImg = SeriesNumImg + 1 WHERE puid=\"$PUID\" AND SERIUID=\"$SERUID\" limit 1;" | mysql -N -u root primal
fi

#add to image table
echo "INSERT INTO image SET puid=\"$PUID\", SOPIUID=\"$SOPIUID\", SERIUID=\"$SERUID\", servername=\"$HOSTNAME\", ifilename=\"$FILENAME\", idate=NOW(), ilocation=\"$FULLPATH\";" | mysql -N -u root primal
echo "`date +"%Y-%m-%d %H:%M:%S"`  " $PUID " Finished Saving."
exit 0
