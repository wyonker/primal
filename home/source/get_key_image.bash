#!/bin/bash

FILENAME=`echo "$2"|cut -d '/' -f6`
FILETYPE=`echo "$FILENAME"|cut -d "." -f1`
FULLPATH=`echo "$2"|cut -d '/' -f1-5`
FULLPATH=`echo "$FULLPATH/"`
PUID=`echo "$2"|cut -d '/' -f5`
THISDATE=`date +"%Y-%m-%d %H:%m:%S"`
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  $1" >> /home/dicom/logs/bash.log
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  $2" >> /home/dicom/logs/bash.log
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  FILENAME=$FILENAME  FILETYPE=$FILETYPE  FULLPATH=$FULLPATH" >> /home/dicom/logs/bash.log
THISRANDOM=`echo "$RANDOM"`
if [ -e /tmp/$THISRANDOM ]
then
	echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  $Error, directory /tmp/$THISRANDOM exists.  Exiting..." >> /home/dicom/logs/bash.log
	exit
fi
mkdir /tmp/$THISRANDOM
THISTMP=`echo "/tmp/$THISRANDOM"`

SIUID=`/home/dicom/bin/dcmdump $2 2>&1|grep "0020,000d"|cut -d '[' -f2|cut -d ']' -f1`
ACCN=`echo "$1"`
THISPOSTFIX=${ACCN: -3}
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Postfix is $THISPOSTFIX" >> /home/dicom/logs/bash.log
if [ $THISPOSTFIX != "SHS" ] && [ $THISPOSTFIX != "HOL" ] && [ $THISPOSTFIX != "MCL" ] && [ $THISPOSTFIX != "LAK" ] && [ $THISPOSTFIX != "MMH" ] && [ $THISPOSTFIX != "SPR" ] && [ $THISPOSTFIX != "AGH" ] && [ $THISPOSTFIX != "BMH" ] && [ $THISPOSTFIX != "COV" ] && [ $THISPOSTFIX != "ERM" ] && [ $THISPOSTFIX != "MHO" ] && [ $THISPOSTFIX != "AMO" ]
then
        echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID   WARN:  Postfix $THISPOSTFIX is not found.  Checking PACS..." >> /home/dicom/logs/bash.log
        #ssh admin@172.20.20.23 "listLocsforStudy.pl -s $SIUID" > /tmp/$THISRANDOM/listlocs.txt
        ssh -i ~/.ssh/id_rsa admin@172.21.29.51 "listLocsforStudy.pl -s $SIUID" > /tmp/$THISRANDOM/listlocs.txt
        FOUNDACCN=`cat /tmp/$THISRANDOM/listlocs.txt|grep "AccNum"|cut -d ':' -f4|cut -d '[' -f2|cut -d ']' -f1|sed 's/ //g'`
        FOUNDPOSTFIX=${FOUNDACCN: -3}
        if [ $FOUNDPOSTFIX == "MCL" ]
        then
                echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  INFO: Postfix $THISPOSTFIX replaced with $FOUNDPOSTFIX" >> /home/dicom/logs/bash.log
                THISPOSTFIX=`echo "$FOUNDPOSTFIX"`
                ACCN2=$ACCN
                ACCN=$FOUNDACCN
        fi
else
        ACCN2=${ACCN%???}
fi
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Old accession: $ACCN  New accession: $ACCN2" >> /home/dicom/logs/bash.log
MRN=`/home/dicom/bin/dcmdump $2 2>&1|grep "0010,0020"|head -1|cut -d '[' -f2|cut -d ']' -f1`
MRN2=${MRN%???}
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Old MRN: $MRN  New MRN: $MRN2" >> /home/dicom/logs/bash.log
ISFOUND=0
INSTNAME=`/home/dicom/bin/dcmdump $2 2>&1|grep "0008,0080"|head -1|cut -d '[' -f2|cut -d ']' -f1`
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Institution Name: $INSTNAME" >> /home/dicom/logs/bash.log

echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID BASH Starting run of script get_key_image.bash" >> /home/dicom/logs/process.log
LIST=`ls -1 $FULLPATH*.dcm`
INTFOUND=0
for i in $LIST
do
	THISFILENAME=`echo "$i"|cut -d '/' -f6`
	THISFILETYPE=`echo "$THISFILENAME"|cut -d "." -f1`
	if [ "$THISFILETYPE" == "PSg" ]
	then
		INTFOUND=1
	fi
done
if [ $INTFOUND -eq 0 ]
then
	echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID BASH   No PSg files found in study.  Exiting..." >> /home/dicom/logs/process.log
	exit 0
fi

echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  select puid from study where SIUID = '$SIUID';" >> /home/dicom/logs/bash.log
PROCEDUREID=1

echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID BASH RequestedProcedureID = $PROCEDUREID" >> /home/dicom/logs/process.log
TOKEN=`curl -sk "https://arsprodmdb02.advancedrad.com/KeyImagesApi?requestType=createSession&authToken="|rev|cut -d '"' -f2|rev`
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  API:  https://arsprodmdb02.advancedrad.com/KeyImagesApi?requestType=createSession&authToken=" >> /home/dicom/logs/bash.log
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  TOKEN = $TOKEN" >> /home/dicom/logs/bash.log
RETVAL=`curl -sk "https://arsprodmdb02.advancedrad.com/KeyImagesApi/;jsessionid=$TOKEN?requestType=query&accessionNo=$ACCN&procedureId=$PROCEDUREID"`
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  API:  https://arsprodmdb02.advancedrad.com/KeyImagesApi/;jsessionid=$TOKEN?requestType=query&accessionNo=$ACCN&procedureId=$PROCEDUREID" >> /home/dicom/logs/bash.log
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  RETVAL = $RETVAL" >> /home/dicom/logs/bash.log
ISFOUND2=0
ISFOUND2=`echo "$RETVAL"|grep -c "No studies found"`
if [ $ISFOUND2 -ne 0 ] && [ $PROCEDUREID -ne 0 ]
then
        if [ ! -e /tmp/$THISRANDOM/listlocs.txt ]
        then
                echo "ssh -i ~/.ssh/id_rsa admin@172.21.29.51 \"listLocsforStudy.pl -a $ACCN\"" >> /home/dicom/logs/bash.log
                ssh -i ~/.ssh/id_rsa admin@172.21.29.51 "listLocsforStudy.pl -a $ACCN" > /tmp/$THISRANDOM/listlocs.txt
        fi
        TEMPPROCEDUREID=`cat /tmp/$THISRANDOM/listlocs.txt|grep "^RPId"|cut -d '[' -f2|cut -d ']' -f1|sed 's/ //g'`
        echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  listLocs returned $TEMPPROCEDUREID as RPId." >> /home/dicom/logs/bash.log
        rm -f /tmp/$THISRANDOM/listlocs.txt
        PRIDLEN=`echo "$TEMPPROCEDUREID"|wc -c`
        if [ $PRIDLEN -lt 2 ]
        then
                echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  RPId is not a number.  Setting it to 1." >> /home/dicom/logs/bash.log
                PROCEDUREID=1
	else
		PROCEDUREID=$TEMPPROCEDUREID
        fi
	
	echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  No results found for RequestedProcedureID of 1.  Trying RequestedProcedureID of $PROCEDUREID instead."  >> /home/dicom/logs/bash.log
	RETVAL=`curl -sk "https://arsprodmdb02.advancedrad.com/KeyImagesApi/;jsessionid=$TOKEN?requestType=query&accessionNo=$ACCN&procedureId=$PROCEDUREID"`
	echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  API:  https://arsprodmdb02.advancedrad.com/KeyImagesApi/;jsessionid=$TOKEN?requestType=query&accessionNo=$ACCN&procedureId=$PROCEDUREID" >> /home/dicom/logs/bash.log
	echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  RETVAL = $RETVAL" >> /home/dicom/logs/bash.log
	ISFOUND2=0
	ISFOUND2=`echo "$RETVAL"|grep -c "No studies found"`
fi
if [ $ISFOUND2 -gt 0 ]
then
	echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID BASH   API query returned:  No studies found.  Exiting..." >> /home/dicom/logs/process.log
	echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID BASH   API query returned:  No studies found.  Exiting..." >> /home/dicom/logs/bash.log
fi
RETLINES=`echo "$RETVAL"|tr ',' '\n'`
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  RETLINES = $RETLINES" >> /home/dicom/logs/bash.log
HASSER=0
INTLC=0
FILECREATED=0
while IFS= read -r line
do
	#ISSER=`echo "$line"|grep -ic "seriesInstanceUid"`
	#if [ $ISSER -eq 1 ]
	#then
	#	TEMPVAR=`echo "$line"|cut -d ':' -f2`
	#	SERIUID=`echo "$TEMPVAR"|rev|cut -d '"' -f2|rev|cut -d '"' -f1|tr -s " "`
	#	echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Using SeriesInstanceUID $SERIUID" >> /home/dicom/logs/bash.log
	#	HASSER=1
	#fi
	ISSOP=`echo "$line"|grep -ic "sopinstanceuid"`
	if [ $ISSOP -eq 1 ]
	then
		TEMPFILENAME="image$RANDOM.jpg"
		TEMPVAR=`echo "$line"|cut -d ':' -f2`
		SOPIUID=`echo "$TEMPVAR"|rev|cut -d '"' -f2|rev|cut -d '"' -f1|tr -s " "`
		echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Using SOPInstanceUID $SOPIUID" >> /home/dicom/logs/bash.log
		if [ "$SOPIUID" != "" ] && [ "$SOPIUID" != " " ]
		then
			echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Query = select count(*) from images where SOPIUID=\"$SOPIUID\" and SIUID=\"$SIUID\";" >> /home/dicom/logs/bash.log
			ISDONE=`echo "select count(*) from images where SOPIUID=\"$SOPIUID\" and SIUID=\"$SIUID\" and CREATED > now() - interval 1 hour;"|mysql -N -u root primpsg`
			ISDONE2=`cat /tmp/$PUID_SIUID.txt|grep -c $SOPIUID`
			if [ $ISDONE -eq 0 ] && [ $ISDONE2 -eq 0 ] && [ $ISFOUND -eq 0 ]
			then
				echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Query = SELECT SERIUID FROM series WHERE SIUID=\"$SIUID\" AND SeriesDesc like \"%PRIMAL KEY IMAGE%\";" >> /home/dicom/logs/bash.log
				SERIUID=`echo "SELECT SERIUID FROM series WHERE SIUID=\"$SIUID\" AND SeriesDesc like \"%PRIMAL KEY IMAGE%\" ORDER BY puid ASC;"|mysql -N -u root primal|head -1`
				if [ "$SERIUID" == "" ] || [ "$SERIUID" == " " ]
				then
					PUID2=`echo "$PUID"|tr -d "_"`
					SERIUID="1.3.12.2.1107.5.1.4.76061.$PUID2"
					echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  No images have beeen sent for $SIUID before.  Creating Series Instance UID of $SERIUID and setting number sent to 1." >> /home/dicom/logs/bash.log
					echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Query = INSERT INTO series SET SIUID=\"$SIUID\", SERIUID=\"$SERIUID\", puid=\"$PUID\", SeriesDesc=\"PRIMAL KEY IMAGE\", Modality=\"SC\";" >> /home/dicom/logs/bash.log
					echo "INSERT INTO series SET SIUID=\"$SIUID\", SERIUID=\"$SERIUID\", puid=\"$PUID\", SeriesDesc=\"PRIMAL KEY IMAGE\", Modality=\"SC\";"|mysql -N -u root primal
					NUMSENT=1
				else
					echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Images sent already.  Number of images sent for this study is $NUMSENT"  >> /home/dicom/logs/bash.log
					echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Query = SELECT SeriesNumImg FROM series WHERE SERIUID=\"$SERIUID\" ORDER BY puid ASC;" >> /home/dicom/logs/bash.log
					NUMSET=`echo "SELECT SeriesNumImg FROM series WHERE SERIUID=\"$SERIUID\" ORDER BY puid ASC;"|mysql -N -u root primal|head -1`
					let NUMSENT=$NUMSENT+1
					echo "UPDATE series SET SeriesNumImg=\"NUMSENT\" WHERE SERIUID=\"$SERIUID\" limit 1;"|mysql -N -u root primal
					echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Query = UPDATE series SET SeriesNumImg=\"$NUMSENT\" WHERE SERIUID=\"$SERIUID\" limit 1;" >> /home/dicom/logs/bash.log
				fi
				echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Using SeriesInstanceUID $SERIUID" >> /home/dicom/logs/bash.log
				#curl -k "https://arsevgmdb1.advancedrad.com/KeyImagesApi/;jsessionid=$TOKEN?requestType=wado&studyUID=$SIUID&seriesUID=$SERIUID&objectUID=$SOPIUID&rows=3840&columns=2160" > $THISTMP/$TEMPFILENAME
				curl -k "https://arsprodmdb02.advancedrad.com/KeyImagesApi/;jsessionid=$TOKEN?requestType=wado&studyUID=$SIUID&seriesUID=$SERIUID&objectUID=$SOPIUID&rows=3840&columns=2160" > $THISTMP/$TEMPFILENAME
				#echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  API:  https://arsevgmdb1.advancedrad.com/KeyImagesApi/;jsessionid=$TOKEN?requestType=wado&studyUID=$SIUID&seriesUID=$SERIUID&objectUID=$SOPIUID&rows=3840&columns=2160" >> /home/dicom/logs/bash.log
				echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  API:  https://arsprodmdb02.advancedrad.com/KeyImagesApi/;jsessionid=$TOKEN?requestType=wado&studyUID=$SIUID&seriesUID=$SERIUID&objectUID=$SOPIUID&rows=3840&columns=2160" >> /home/dicom/logs/bash.log
				NEWFILENAME=`echo "$FILENAME"|sed "s/PSg/SC.$INTLC/g"`
				img2dcm -i JPEG -df $2 -ii -nsc $THISTMP/$TEMPFILENAME $THISTMP/$NEWFILENAME >> /home/dicom/logs/processing.log
				dcmodify -nb -m "(0020,000e)=$SERIUID" $THISTMP/$NEWFILENAME
				dcmodify -nb -m "(0020,0011)=5150" $THISTMP/$NEWFILENAME
				dcmodify -nb -m "(0020,0019)=$NUMSENT" $THISTMP/$NEWFILENAME
				dcmodify -nb -m "(0008,103e)=Key Image" $THISTMP/$NEWFILENAME
				echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Setting MRN to $MRN2" >> /home/dicom/logs/bash.log
				dcmodify -nb -m "(0010,0020)=$MRN2" $THISTMP/$NEWFILENAME
				echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Setting Accession to $ACCN2" >> /home/dicom/logs/bash.log
				dcmodify -nb -m "(0008,0050)=$ACCN2" $THISTMP/$NEWFILENAME
				dcmodify -nb -m "(0008,0060)=SC" $THISTMP/$NEWFILENAME
				FILECREATED=1
				NEWSOPIUID=`/home/dicom/bin/dcmdump $THISTMP/$NEWFILENAME 2>&1|grep 0008,0018|head -1|cut -d '[' -f2|cut -d ']' -f1`
				echo "INSERT INTO image SET SOPIUID=\"$NEWSOPIUID\", SERIUID=\"$SIUID\", puid=\"$PUID\", iservername=\"`hostname`\", ifilename=\"$NEWFILENAME\", idate=NOW(), iarchive=\"local\", ilocation=\"/home/dicom/sent/$PUID\";"|mysql -N -u root primal
				echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  New SOPInstanceUID = $NEWSOPIUID" >> /home/dicom/logs/bash.log
				echo "insert into images set SOPIUID=\"$SOPIUID\", SIUID=\"$SIUID\", NEWSOPIUID=\"$NEWSOPIUID\", CREATED=\"$THISDATE\", ACCN=\"$ACCN\";"|mysql -N -u root primpsg
				echo "$SOPIUID" >> /tmp/$PUID_SIUID.txt
			else
				WHENSENT=`echo "select CREATED from images where SOPIUID=\"$SOPIUID\" and SIUID=\"$SIUID\" order by CREATED DESC limit 1;"|mysql -N -u root primpsg`
				echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  WARN SIUID $SIUID, SOPIUID $SOPIUID was sent on $WHENSENT which is to soon.  Skipping..."  >> /home/dicom/logs/bash.log
				echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  WARN SIUID $SIUID, SOPIUID $SOPIUID was sent on $WHENSENT which is to soon.  Skipping..."  >> /home/dicom/logs/process.log
			fi
		fi
	fi
	PREVLINE=`echo "$line"`
	let INTLC=$INTLC+1
done <<< "$RETLINES"
if [ $FILECREATED -eq 1 ]
then
	if [ $THISPOSTFIX == "SHS" ]
	then
		echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Sending images in $THISTMP" >> /home/dicom/logs/bash.log
                echo "$PUID" >> /tmp/delete.txt
		echo "INSERT INTO send SET puid=\"$PUID\", sservername=\"`hostname`\", tdestnum=2, tdest=\"SSHDROUTEPUSH1\", org=\"SSH\", tstartsend=\"`date +"%Y-%m-%d %H:%M:%S"`\", timages=`ls -1 $THISTMP/*.dcm|wc -l`, complete=5 ;"|mysql -N -u root primal
		#dcmsend -ll debug -aet ARSDEMO1 -aec SHSDROUTEPUSH1 172.21.20.186 104 $THISTMP/*.dcm >> /home/dicom/logs/bash.log 2>&1
		#echo "UPDATE send SET tendsend=\"`date +"%Y-%m-%d %H:%m:%S"`\", complete=4 WHERE puid=\"$PUID\" limit 1;"|mysql -N -u root primal
	elif [ $THISPOSTFIX == "HOL" ]
	then
		echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Sending images in $THISTMP" >> /home/dicom/logs/bash.log
                echo "$PUID" >> /tmp/delete.txt
		echo "INSERT INTO send SET puid=\"$PUID\", sservername=\"`hostname`\", tdestnum=3, tdest=\"SENDTOHOLLAND\", org=\"HOL\", tstartsend=\"`date +"%Y-%m-%d %H:%M:%S"`\", timages=`ls -1 $THISTMP/*.dcm|wc -l`, complete=5 ;"|mysql -N -u root primal
		#dcmsend -ll debug -aet ARSDEMO1 -aec SENDTOHOLLAND 172.30.30.18 104 $THISTMP/*.dcm >> /home/dicom/logs/bash.log 2>&1
		#echo "UPDATE send SET tendsend=\"`date +"%Y-%m-%d %H:%m:%S"`\", complete=4 WHERE puid=\"$PUID\" limit 1;"|mysql -N -u root primal
	elif [ $THISPOSTFIX == "MMH" ]
	then
		echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Sending images in $THISTMP" >> /home/dicom/logs/bash.log
                echo "$PUID" >> /tmp/delete.txt
		echo "INSERT INTO send SET puid=\"$PUID\", sservername=\"`hostname`\", tdestnum=5, tdest=\"MMHDROUTEPUSH\", org=\"MMH\", tstartsend=\"`date +"%Y-%m-%d %H:%M:%S"`\", timages=`ls -1 $THISTMP/*.dcm|wc -l`, complete=5 ;"|mysql -N -u root primal
		#dcmsend -ll debug -aet ARSDEMO1 -aec MMHDROUTEPUSH 172.30.21.18 104 $THISTMP/*.dcm >> /home/dicom/logs/bash.log 2>&1
		#echo "UPDATE send SET tendsend=\"`date +"%Y-%m-%d %H:%m:%S"`\", complete=4 WHERE puid=\"$PUID\" limit 1;"|mysql -N -u root primal
	elif [ $THISPOSTFIX == "AGH" ]
	then
		echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Sending images in $THISTMP" >> /home/dicom/logs/bash.log
                echo "$PUID" >> /tmp/delete.txt
		echo "INSERT INTO send SET puid=\"$PUID\", sservername=\"`hostname`\", tdestnum=6, tdest=\"AGHDROUTEPUSH\", org=\"AGH\", tstartsend=\"`date +"%Y-%m-%d %H:%M:%S"`\", timages=`ls -1 $THISTMP/*.dcm|wc -l`, complete=5 ;"|mysql -N -u root primal
		#dcmsend -ll debug -aet ARSDEMO1 -aec AGHDROUTEPUSH 172.30.1.18 104 $THISTMP/*.dcm >> /home/dicom/logs/bash.log 2>&1
		#echo "UPDATE send SET tendsend=\"`date +"%Y-%m-%d %H:%m:%S"`\", complete=4 WHERE puid=\"$PUID\" limit 1;"|mysql -N -u root primal
	elif [ $THISPOSTFIX == "BMH" ]
	then
		echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Sending images in $THISTMP" >> /home/dicom/logs/bash.log
                echo "$PUID" >> /tmp/delete.txt
		echo "INSERT INTO send SET puid=\"$PUID\", sservername=\"`hostname`\", tdestnum=1, tdest=\"BMHDROUTEPUSH\", org=\"BMH\", tstartsend=\"`date +"%Y-%m-%d %H:%M:%S"`\", timages=`ls -1 $THISTMP/*.dcm|wc -l`, complete=5 ;"|mysql -N -u root primal
		#dcmsend -ll debug -aet ARSDEMO1 -aec BMHDROUTEPUSH 172.30.6.18 104 $THISTMP/*.dcm >> /home/dicom/logs/bash.log 2>&1
		#echo "UPDATE send SET tendsend=\"`date +"%Y-%m-%d %H:%m:%S"`\", complete=4 WHERE puid=\"$PUID\" limit 1;"|mysql -N -u root primal
	elif [ $THISPOSTFIX == "ERM" ]
	then
		echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Sending images in $THISTMP" >> /home/dicom/logs/bash.log
                echo "$PUID" >> /tmp/delete.txt
		echo "INSERT INTO send SET puid=\"$PUID\", sservername=\"`hostname`\", tdestnum=7, tdest=\"ERMDROUTEPUSH\", org=\"ERM\", tstartsend=\"`date +"%Y-%m-%d %H:%M:%S"`\", timages=`ls -1 $THISTMP/*.dcm|wc -l`, complete=5 ;"|mysql -N -u root primal
		#dcmsend -ll debug -aet ARSDEMO1 -aec ERMDROUTEPUSH 172.30.18.18 104 $THISTMP/*.dcm >> /home/dicom/logs/bash.log 2>&1
		#echo "UPDATE send SET tendsend=\"`date +"%Y-%m-%d %H:%m:%S"`\", complete=4 WHERE puid=\"$PUID\" limit 1;"|mysql -N -u root primal
	else
		echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Don't know where to send images for $THISPOSTFIX.  Exiting..." >> /home/dicom/logs/bash.log
	fi
	#dcmsend -ll debug -aet ARSDEMO1 -aec SHSDROUTEPUSH 172.21.20.186 104 /tmp/$NEWFILENAME >> /home/dicom/logs/out.log
	#dcmsend -ll debug -aet ARSDEMO1 -aec MGLDROUTEPUSH 172.30.4.18 104 /tmp/$NEWFILENAME >> /home/dicom/logs/out.log
fi

#curl -k "https://arsevgmdb1.advancedrad.com/KeyImagesApi/;jsessionid=$TOKEN?requestType=closeSession"
curl -k "https://arsprodmdb02.advancedrad.com/KeyImagesApi/;jsessionid=$TOKEN?requestType=closeSession"
#echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  API:  https://arsevgmdb1.advancedrad.com/KeyImagesApi/;jsessionid=$TOKEN?requestType=closeSession" >> /home/dicom/logs/bash.log
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  API:  https://arsprodmdb02.advancedrad.com/KeyImagesApi/;jsessionid=$TOKEN?requestType=closeSession" >> /home/dicom/logs/bash.log
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID BASH   Creating image /tmp/$NEWFILENAME" /home/dicom/logs/process.log

cd /tmp/$THISRANDOM
FULLPATH=`find /home/dicom/ -iname "$PUID" -type d`
mv -fv * $FULLPATH
echo "`date +"%Y-%m-%d %H:%M:%S"`   $PUID  Moving images to $FULLPATH" >> /home/dicom/logs/bash.log
cd ..
rm -fr /tmp/$THISRANDOM
rmdir /tmp/$THISRANDOM
if [ -e "/tmp/$PUID_SIUID.txt" ]
then
	rm -f "/tmp/$PUID_SIUID.txt"
fi

exit 0
