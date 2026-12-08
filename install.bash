#!/bin/bash
#Version 27
#2026-12-08
# Author:  Will Yonker
# License GPLv3

# Installs or upgrades PRIMAL on this server from the PRIMAL source folder, through RPM packages:
#   1. checks for the packages needed to build the RPMs and installs any that are missing
#   2. offers to keep an installed primal-dcmtk, or to use DCMTK an earlier run built, instead of compiling
#      DCMTK (about 15 minutes); otherwise asks for its source (dcmtk-<version>.tar.gz; one found in /opt
#      is offered first)
#   3. builds the RPMs on this server (packaging/rpm/build_rpms.bash --local; they are kept in
#      packaging/rpm/out/local, to install on other servers of the same release)
#   4. installs them (primal-dcmtk, primal-server, primal-web) and sets the server up: its name, the
#      databases and their login, Mirth Connect, the web server and the firewall.
# Run it again to upgrade: it builds the packages from the source as it is now and installs them.
# For an unattended run, set PRIMAL_USE_INSTALLED_DCMTK and PRIMAL_REUSE_DCMTK (yes or no),
# PRIMAL_DCMTK_TGZ=<file> and PRIMAL_SERVERNAME=<name>.
#
# Layout (version 22 and later):
#   /opt/primal          programs: bin/ (prim_server and the DCMTK tools), lib64/, etc/dcmtk, share/,
#                        scripts/ (script rules)
#   /var/opt/primal      study data: inbound/, processing/, outbound/, sent/, hold/, error/, archive/
#   /etc/primal          configuration;  /var/log/primal  logs
# A server set up by an older install.bash (everything under /home/dicom) is moved with
# migrate_layout.bash, run once after this script.

cd "$(dirname "$0")" || exit 1
CURDIR=`pwd`
PRIMAL_ROOT="/opt/primal"
PRIMAL_DATA="/var/opt/primal"
RPM_DIR="$CURDIR/packaging/rpm"
RPM_OUT="$RPM_DIR/out/local"

# DCMTK is built into the primal-dcmtk package.  It is pinned to one tested release; to upgrade,
# change the version and SHA-256 together (packaging/rpm/build_rpms.bash reads them from here, and
# primal-dcmtk.spec and primal.spec must match), after testing prim_server against the new release.
DCMTK_VERSION="3.7.1"
DCMTK_SHA256="eb8ea1ae79a8423033efec28ebb2306a2bbb9d59bad1c6e529f3d50015276afc"
DCMTK_URL="https://dicom.offis.de/download/dcmtk/dcmtk${DCMTK_VERSION//./}/dcmtk-${DCMTK_VERSION}.tar.gz"
ISNEW=1

clear
USERNAME=`whoami`
if [ "$USERNAME" != "root" ]
then
    echo "You must be root to run this script.  Exiting."
    exit 1
fi

echo "Checking the permissions of the scripts this one runs"
	#A copy that lost its execute permission (copied from Windows or a zip file, or checked out where git
	#doesn't mark it executable) can't be run.  They are set to 775: read, write and run for the owner and
	#group, read and run for others.  build_rpms.bash builds the packages; migrate_layout.bash is run by
	#hand afterwards on a server that still has PRIMAL data under /home/dicom.
	for SCRIPT in "$RPM_DIR/build_rpms.bash" "$CURDIR/migrate_layout.bash"
	do
		if [ ! -f "$SCRIPT" ]
		then
			echo "ERROR:  $SCRIPT is missing from this PRIMAL source.  Exiting..."
			exit 1
		fi
		MODE=`stat -c '%a' "$SCRIPT"`
		if [ "$MODE" != "775" ]
		then
			if chmod 775 "$SCRIPT"
			then
				echo "Set $SCRIPT to 775 (it was $MODE)."
			else
				echo "ERROR:  Could not set $SCRIPT to 775.  Exiting..."
				exit 1
			fi
		fi
	done

echo "Checking SELinux status"
	ISENABLED=`/usr/sbin/getenforce 2>&1`
	if [ "$ISENABLED" != "Disabled" ]
	then
		echo "SELinux is enabled.  Disabling..."
		setenforce 0
	else
		echo "SELinux is disabled.  Good."
	fi
	ISENABLED=`cat /etc/selinux/config|grep "^SELINUX="|cut -d "=" -f2|tr '[:upper:]' '[:lower:]'`
	if [ "$ISENABLED" != "disabled" ]
	then
		echo "SELinux is not disabled in the configuration file.  Disabling..."
		cd /etc/selinux; sed -i 's/=enforcing/=disabled/g' config; cd $CURDIR
	else
		echo "SELinux is not configured.  Good."
	fi
	sleep 1

#The packages are built for, and on, RHEL 9 or 10 and the releases built from them (AlmaLinux, Rocky).
OSVER=`rpm --eval '%{?rhel}' 2>/dev/null`
if [ "$OSVER" != "9" ] && [ "$OSVER" != "10" ]
then
	echo "This script is for RHEL 9 or 10 (or AlmaLinux or Rocky Linux 9 or 10).  `head -1 /etc/redhat-release 2>/dev/null` is not one.  Exiting..."
	exit 1
fi
echo "`head -1 /etc/redhat-release` found."

echo "Checking for the packages needed to build and run PRIMAL"
	#The build requirements of both packages (except primal-dcmtk-devel, built here first), rpm-build to
	#build them, and the database server PRIMAL is set up with.  All are in the BaseOS and AppStream
	#repositories.
	NEEDED="rpm-build mariadb-server"
	for SPEC in "$RPM_DIR/primal-dcmtk.spec" "$RPM_DIR/primal.spec"
	do
		NEEDED="$NEEDED `sed -n 's/^BuildRequires:[[:space:]]*\([^[:space:]]*\).*/\1/p' "$SPEC" | grep -v '^primal-' | tr '\n' ' '`"
	done
	MISSING=""
	for PKG in $NEEDED
	do
		if ! rpm -q --whatprovides "$PKG" >/dev/null 2>&1
		then
			MISSING="$MISSING $PKG"
		fi
	done
	if [ -n "$MISSING" ]
	then
		echo "Installing:$MISSING"
		dnf install -y $MISSING
		STILL=""
		for PKG in $MISSING
		do
			if ! rpm -q --whatprovides "$PKG" >/dev/null 2>&1
			then
				STILL="$STILL $PKG"
			fi
		done
		if [ -n "$STILL" ]
		then
			echo "ERROR:  These packages could not be installed:$STILL"
			echo "        They are in the BaseOS and AppStream repositories; check that dnf can reach them"
			echo "        (on RHEL, that the server is registered).  Exiting..."
			exit 1
		fi
	else
		echo "All of them are installed."
	fi

#Asks a yes/no question ($1); the environment variable named $2, when set, answers it for an unattended
#run.  Only "yes" counts: anything else is asked again, and after three tries (or a set variable that
#isn't yes or no) the answer is no.  Returns 0 for yes.
fAskYesNo()
{
	local ANSWER LC=0 PRESET="${!2:-}"
	while [ $LC -lt 3 ]
	do
		LC=$((LC+1))
		if [ -n "$PRESET" ]
		then
			ANSWER="$PRESET"
		else
			ANSWER=""
			read -p "$1 {yes/no}: " ANSWER
		fi
		ANSWER=`echo "$ANSWER"|tr '[:upper:]' '[:lower:]'`
		if [ "$ANSWER" == "yes" ]
		then
			return 0
		elif [ "$ANSWER" == "no" ]
		then
			return 1
		fi
		echo "Please answer yes or no."
		[ -z "$PRESET" ] || return 1
	done
	return 1
}

#DCMTK doesn't have to be compiled (about 15 minutes) every time.  Offered, in this order, each only with
#a "yes":
#  1. the primal-dcmtk already installed on this server (same DCMTK version, with primal-dcmtk-devel,
#     which prim_server is built against): kept as it is; no DCMTK package is built or installed.
#     PRIMAL_USE_INSTALLED_DCMTK=yes or no answers it for an unattended run.
#  2. the DCMTK packages an earlier run of this script built (same version, for this release), in
#     packaging/rpm/out/local: installed again.  PRIMAL_REUSE_DCMTK=yes or no answers it.
#prim_server is built either way.
USE_INSTALLED_DCMTK=0
REUSE_DCMTK=0
if rpm -q "primal-dcmtk-${DCMTK_VERSION}" >/dev/null 2>&1
then
	if rpm -q "primal-dcmtk-devel-${DCMTK_VERSION}" >/dev/null 2>&1
	then
		echo "`rpm -q "primal-dcmtk-${DCMTK_VERSION}"` is installed on this server (since `rpm -q --qf '%{INSTALLTIME:date}' "primal-dcmtk-${DCMTK_VERSION}"`)."
		echo "Keep it (only prim_server is compiled, a minute or two), or build DCMTK again?"
		if fAskYesNo "Use the installed DCMTK package?" PRIMAL_USE_INSTALLED_DCMTK
		then
			USE_INSTALLED_DCMTK=1
			echo "Using the installed DCMTK package."
		fi
	else
		echo "primal-dcmtk ${DCMTK_VERSION} is installed, but primal-dcmtk-devel (which prim_server is built against)"
		echo "is not, so the installed package can't be used as it is."
	fi
fi
DIST=`rpm --eval '%{?dist}'`
OLD_DCMTK=`ls "$RPM_OUT"/primal-dcmtk-${DCMTK_VERSION}-*${DIST}.x86_64.rpm 2>/dev/null | head -1`
OLD_DEVEL=`ls "$RPM_OUT"/primal-dcmtk-devel-${DCMTK_VERSION}-*${DIST}.x86_64.rpm 2>/dev/null | head -1`
if [ $USE_INSTALLED_DCMTK -eq 0 ] && [ -n "$OLD_DCMTK" ] && [ -n "$OLD_DEVEL" ]
then
	echo "DCMTK ${DCMTK_VERSION} was built by this script before, on `rpm -qp --qf '%{BUILDTIME:date}' "$OLD_DCMTK" 2>/dev/null`:"
	echo "  $OLD_DCMTK"
	echo "Use that build again (only prim_server is compiled, a minute or two), or compile DCMTK again"
	echo "(about 15 minutes)?"
	if fAskYesNo "Use the earlier DCMTK build?" PRIMAL_REUSE_DCMTK
	then
		REUSE_DCMTK=1
		echo "Using the earlier DCMTK build."
	fi
fi
if [ $USE_INSTALLED_DCMTK -eq 0 ] && [ $REUSE_DCMTK -eq 0 ] && { rpm -q "primal-dcmtk-${DCMTK_VERSION}" >/dev/null 2>&1 || [ -n "$OLD_DCMTK" ]; }
then
	echo "DCMTK will be compiled again."
fi

DCMTK_TGZ=""
if [ $REUSE_DCMTK -eq 0 ] && [ $USE_INSTALLED_DCMTK -eq 0 ]
then
echo "DCMTK ${DCMTK_VERSION} source"
	#PRIMAL_DCMTK_TGZ=<file> answers this for an unattended run.  A file already here is offered first.
	DEFAULT_TGZ=""
	for TRY in "$CURDIR/dcmtk-${DCMTK_VERSION}.tar.gz" "$RPM_DIR/out/dcmtk-${DCMTK_VERSION}.tar.gz"
	do
		if [ -f "$TRY" ] && echo "${DCMTK_SHA256}  $TRY" | sha256sum -c --status
		then
			DEFAULT_TGZ="$TRY"
			break
		fi
	done
	#A DCMTK source kept in /opt is offered before the path is asked for: each dcmtk*.tar.gz found there
	#(three folders deep at most) that is this version, one at a time.  Only a "yes" uses one.
	if [ -z "${PRIMAL_DCMTK_TGZ:-}" ]
	then
		while IFS= read -r -u 3 FOUND
		do
			if ! echo "${DCMTK_SHA256}  $FOUND" | sha256sum -c --status
			then
				echo "Found $FOUND, but it is not DCMTK ${DCMTK_VERSION} (its SHA-256 checksum does not match)."
				continue
			fi
			echo "Found $FOUND (DCMTK ${DCMTK_VERSION}, checksum verified)."
			ANSWER=""
			read -p "Use it? {yes/no}: " ANSWER
			ANSWER=`echo "$ANSWER"|tr '[:upper:]' '[:lower:]'`
			if [ "$ANSWER" == "yes" ] || [ "$ANSWER" == "y" ]
			then
				DCMTK_TGZ="$FOUND"
				echo "Using $DCMTK_TGZ."
				break
			fi
		done 3< <(find /opt -maxdepth 3 -type f -name 'dcmtk*.tar.gz' 2>/dev/null | sort)
	fi
	LC=0
	while [ -z "$DCMTK_TGZ" ] && [ $LC -lt 3 ]
	do
		LC=$((LC+1))
		if [ -n "${PRIMAL_DCMTK_TGZ:-}" ]
		then
			ANSWER="$PRIMAL_DCMTK_TGZ"
		else
			echo "Enter the path of dcmtk-${DCMTK_VERSION}.tar.gz (from $DCMTK_URL)."
			if [ -n "$DEFAULT_TGZ" ]
			then
				read -e -p "DCMTK source [$DEFAULT_TGZ]: " ANSWER
				ANSWER="${ANSWER:-$DEFAULT_TGZ}"
			else
				read -e -p "DCMTK source (leave empty to download it): " ANSWER
			fi
		fi
		ANSWER="${ANSWER/#\~/$HOME}"
		if [ -z "$ANSWER" ]
		then
			#build_rpms.bash downloads it and checks it.
			echo "It will be downloaded."
			break
		elif [ ! -f "$ANSWER" ]
		then
			echo "$ANSWER is not a file."
		elif ! echo "${DCMTK_SHA256}  $ANSWER" | sha256sum -c --status
		then
			echo "$ANSWER is not DCMTK ${DCMTK_VERSION}: its SHA-256 checksum does not match.  It may be another"
			echo "version, incomplete, or tampered with."
		else
			DCMTK_TGZ="$ANSWER"
			echo "Using $DCMTK_TGZ (checksum verified)."
			break
		fi
		if [ -n "${PRIMAL_DCMTK_TGZ:-}" ] || [ $LC -ge 3 ]
		then
			echo "ERROR:  No usable DCMTK source.  Exiting..."
			exit 1
		fi
	done
fi

echo "Building the PRIMAL packages"
	BUILD_LOG="$RPM_DIR/out/install_build.log"
	mkdir -p "$RPM_DIR/out"
	#Measured on 4-core, 7 GB test servers: about 13 minutes (20 with two building on one host), almost all
	#of it compiling DCMTK; with the earlier DCMTK build, under half a minute.
	if [ $USE_INSTALLED_DCMTK -eq 1 ]
	then
		echo "prim_server is compiled now, against the installed DCMTK package.  This takes a minute or two."
	elif [ $REUSE_DCMTK -eq 1 ]
	then
		echo "prim_server is compiled now, against the earlier DCMTK build.  This takes a minute or two."
	else
		echo "DCMTK ${DCMTK_VERSION} and prim_server are compiled now.  This takes about 15 minutes on a server"
		echo "with 4 cores (this one has `nproc`), longer with fewer."
	fi
	echo "To follow it:  tail -f $BUILD_LOG"
	BUILD_START=`date +%s`
	if [ $USE_INSTALLED_DCMTK -eq 1 ]
	then
		"$RPM_DIR/build_rpms.bash" --local --installed-dcmtk > "$BUILD_LOG" 2>&1
	elif [ $REUSE_DCMTK -eq 1 ]
	then
		"$RPM_DIR/build_rpms.bash" --local --reuse-dcmtk > "$BUILD_LOG" 2>&1
	elif [ -n "$DCMTK_TGZ" ]
	then
		"$RPM_DIR/build_rpms.bash" --local --dcmtk "$DCMTK_TGZ" > "$BUILD_LOG" 2>&1
	else
		"$RPM_DIR/build_rpms.bash" --local > "$BUILD_LOG" 2>&1
	fi
	if [ $? -ne 0 ]
	then
		tail -25 "$BUILD_LOG"
		echo "ERROR:  The packages did not build; the whole log is $BUILD_LOG.  Exiting..."
		exit 1
	fi
	PKG_SERVER=`ls "$RPM_OUT"/primal-server-*.x86_64.rpm 2>/dev/null | head -1`
	PKG_WEB=`ls "$RPM_OUT"/primal-web-*.noarch.rpm 2>/dev/null | head -1`
	#The packages to install: primal-dcmtk too, unless the installed one is kept.
	PKGS=("$PKG_SERVER" "$PKG_WEB")
	if [ $USE_INSTALLED_DCMTK -eq 0 ]
	then
		PKG_DCMTK=`ls "$RPM_OUT"/primal-dcmtk-${DCMTK_VERSION}-*.x86_64.rpm 2>/dev/null | head -1`
		PKGS=("$PKG_DCMTK" "$PKG_SERVER" "$PKG_WEB")
	fi
	for PKG in "${PKGS[@]}"
	do
		if [ -z "$PKG" ]
		then
			echo "ERROR:  The build did not leave the packages in $RPM_OUT (log: $BUILD_LOG).  Exiting..."
			exit 1
		fi
	done
	BUILD_SECONDS=$(( `date +%s` - BUILD_START ))
	echo "Built in $((BUILD_SECONDS / 60)) minutes $((BUILD_SECONDS % 60)) seconds (in $RPM_OUT):"
	for PKG in "${PKGS[@]}"
	do
		echo "  `basename "$PKG"`"
	done

#A server PRIMAL was installed on before has its configuration already.
if [ -e "/etc/primal/primal.db" ]
then
	ISNEW=1
else
	ISNEW=2
fi

#prim_server is started by systemd (prim_server.service).  Remove what earlier versions added to start
#the old receiver pipeline at boot and to run its helpers from cron.
if [ -e "/etc/rc.d/rc.local" ] && grep -q "/home/dicom/startup.bash" /etc/rc.d/rc.local
then
	echo "Removing the old PRIMAL startup lines from rc.local"
	sed -i '\#/home/dicom/startup.bash#d; /^ulimit -q 3276800$/d' /etc/rc.d/rc.local
fi
if [ -e "/var/spool/cron/root" ] && grep -q "rec_check" /var/spool/cron/root
then
	echo "Removing rec_check from root's crontab"
	sed -i '/rec_check/d' /var/spool/cron/root
fi
#prim_server removes old studies from each receiver's sent folder itself (the receiver's "Store sent files"
#setting, ret_period, in minutes), so age.bash, which used the old primal.conf's PRIRET days, is removed.
if [ -e "/var/spool/cron/root" ] && grep -q "age.bash" /var/spool/cron/root
then
	echo "Removing age.bash from root's crontab: prim_server now removes old sent studies, using each"
	echo "receiver's 'Store sent files' setting (minutes) on the web page."
	sed -i '/age.bash/d' /var/spool/cron/root
fi

echo "Stopping the old PRIMAL services"
	#The old receiver scripts and services would compete with prim_server for the same ports and studies.
	if [ -x /home/dicom/startup.bash ]
	then
		(cd /home/dicom && ./startup.bash stop ALL) >/dev/null 2>&1
	fi
	pkill -f '/home/dicom/scp.bash' 2>/dev/null
	for SVC in prim_qr_server prim_receive_server prim_send_server prim_process_server
	do
		if [ -e "/etc/systemd/system/$SVC.service" ]
		then
			echo "Retiring $SVC"
			systemctl disable --now "$SVC.service" >/dev/null 2>&1
			rm -f "/etc/systemd/system/$SVC.service"
		fi
		rm -f "/usr/local/bin/$SVC"
	done
	rm -f /usr/local/bin/prim_send_worker /usr/local/bin/prim_store_server /usr/local/bin/prim_server
	#Remove DCMTK copies and old dictionaries that earlier PRIMAL installs put in /home/dicom.
	rm -f /home/dicom/bin/storescp /home/dicom/bin/storescu /home/dicom/bin/primalscu /home/dicom/bin/dcmdump /home/dicom/bin/dcmodify /home/dicom/bin/dcmsend /home/dicom/bin/*.cfg
	rm -fr /home/dicom/share/dcmtk
	#prim_server is started again at the end, once the database is ready.
	if systemctl is-active --quiet prim_server.service
	then
		systemctl stop prim_server.service
	fi
	#install.bash 22-24 wrote its own unit here, which would override the packaged one.
	if [ -e /etc/systemd/system/prim_server.service ] && ! rpm -qf /etc/systemd/system/prim_server.service >/dev/null 2>&1
	then
		echo "Removing /etc/systemd/system/prim_server.service (the package installs its own)"
		systemctl disable prim_server.service >/dev/null 2>&1
		rm -f /etc/systemd/system/prim_server.service
	fi
	systemctl daemon-reload

echo "Installing the PRIMAL packages"
	#A package of the same version already installed (a rebuild) is reinstalled, so its files are replaced.
	TOINSTALL=""
	TOREINSTALL=""
	for PKG in "${PKGS[@]}"
	do
		if rpm -q "`rpm -qp --qf '%{NAME}-%{VERSION}-%{RELEASE}.%{ARCH}' "$PKG" 2>/dev/null`" >/dev/null 2>&1
		then
			TOREINSTALL="$TOREINSTALL $PKG"
		else
			TOINSTALL="$TOINSTALL $PKG"
		fi
	done
	if [ -n "$TOINSTALL" ] && ! dnf install -y $TOINSTALL
	then
		echo "ERROR:  The packages could not be installed (see above).  Exiting..."
		exit 1
	fi
	if [ -n "$TOREINSTALL" ] && ! dnf reinstall -y $TOREINSTALL
	then
		echo "ERROR:  The packages could not be reinstalled (see above).  Exiting..."
		exit 1
	fi
	for PKG in primal-dcmtk primal-server primal-web
	do
		echo "  `rpm -q $PKG`"
	done
	#Earlier versions copied the web pages in themselves: remove pages no package installs any more (a
	#file a package owns stays, and so does the database login in config.php).
	for FILE in /var/www/html/primal/*
	do
		case "`basename "$FILE"`" in
			config.php|config.php.rpmnew|config.php.rpmsave|tmp) continue ;;
		esac
		if ! rpm -qf "$FILE" >/dev/null 2>&1
		then
			echo "Removing old web file $FILE"
			rm -rf "$FILE"
		fi
	done
	#Earlier versions gave /etc/primal to apache.  primal.db holds the database password: root and the
	#primal group (which apache is in) only, as the package sets it.
	chown -R root:root /etc/primal
	chmod 755 /etc/primal
	chown root:primal /etc/primal/primal.db
	chmod 640 /etc/primal/primal.db

#This server's name in the PRIMAL database (SERVERNAME in /etc/primal/primal.db).  Several servers can
#share one database, so each needs its own name, and it must not change once the server is in use
#(prim_server refuses to start if it does; rename deliberately with "prim_server -rename").  An existing
#name is kept.  For an unattended install, set PRIMAL_SERVERNAME=<name> before running this script.
CURRENTNAME=`sed -n 's/^[[:space:]]*SERVERNAME[[:space:]]*=[[:space:]]*//p' /etc/primal/primal.db | tr -d '\r' | head -1 | sed 's/[[:space:]]*$//'`
if [ -n "$CURRENTNAME" ]
then
	echo "This server's name is $CURRENTNAME (SERVERNAME in /etc/primal/primal.db)."
else
	SUGGESTED=`hostname -s 2>/dev/null`
	NEWNAME="${PRIMAL_SERVERNAME:-}"
	while true
	do
		if [ -z "$NEWNAME" ]
		then
			echo "Enter a name for this PRIMAL server.  It must be unique among the servers sharing the"
			echo "database and should not change later.  Letters, digits, '.', '-' and '_' only."
			if echo "$SUGGESTED" | grep -qiv '^localhost'
			then
				read -p "Server name [$SUGGESTED]: " NEWNAME
				NEWNAME="${NEWNAME:-$SUGGESTED}"
			else
				read -p "Server name: " NEWNAME
			fi
		fi
		if echo "$NEWNAME" | grep -qE '^[A-Za-z0-9._-]{1,64}$' && ! echo "$NEWNAME" | grep -qi '^localhost'
		then
			break
		fi
		echo "'$NEWNAME' can't be used: use 1 to 64 letters, digits, '.', '-' or '_', and not localhost."
		if [ -n "${PRIMAL_SERVERNAME:-}" ]
		then
			echo "ERROR:  PRIMAL_SERVERNAME is not a usable name.  Exiting..."
			exit 1
		fi
		NEWNAME=""
	done
	printf '\n#This server'"'"'s name in the PRIMAL database.  Set once; to change it use prim_server -rename.\nSERVERNAME=%s\n' "$NEWNAME" >> /etc/primal/primal.db
	echo "This server's name is $NEWNAME (written to /etc/primal/primal.db)."
fi

echo "Starting MariaDB"
	systemctl enable mariadb.service
	systemctl restart mariadb.service
	sleep 1

echo "Checking to see if HL7 software is installed"
HASHL7=`rpm -qa|grep mirthconnect|wc -l`
if [ $HASHL7 -gt 0 ]
then
	echo "Good.  HL7 software is installed."
	sleep 1
else
	echo "HL7 software not found.  Do you want to install? {yes/no}"
	read USER_INPUT
	USER_INPUT=`echo "$USER_INPUT"|tr '[:upper:]' '[:lower:]'`
	if [ "$USER_INPUT" == "yes" ] && ! ls home/hl7/packages/*.rpm >/dev/null 2>&1
	then
		echo "The Mirth Connect packages are not in this source (home/hl7/packages).  Install Mirth Connect"
		echo "yourself, then run this script again to give it access to the mirth_primal database."
		sleep 3
	elif [ "$USER_INPUT" == "yes" ]
	then
		rpm -Uvh home/hl7/packages/*.rpm
		HASHL7=`rpm -qa|grep mirthconnect|wc -l`
		if [ $HASHL7 -lt 1 ]
		then
			echo "Error:  HL7 software could not be installed.  Exiting..."
			exit 1
		fi
		cp home/hl7/packages/mirth.properties /opt/mirthconnect/conf/
		echo "Checking if HL7 database exists."
		HL7DBEXISTS=`echo "show databases"|mysql -u root|grep mirthdb|wc -l`
		if [ $HL7DBEXISTS -gt 0 ]
		then
			echo "HL7 database exists."
			sleep 1
			echo "Checking if PRIMAL has access to the database."
			HASDBACCESS=`echo "SELECT user, Grant_priv FROM mysql.db WHERE Db = 'primalhl7';"|mysql -u root|grep "primal"|tr "\t" " "|cut -d " " -f2`
			if [ "$HASDBACCESS" == "Y" ]
			then
				echo "PRIMAL has access to the database."
				sleep 1
			else
				echo "Granting PRIMAL user access to primalhl7 database"
				echo "grant all privileges on primalhl7.* to 'primal'@'localhost' identified by 'primal' with grant option;"|mysql -u root
				HASDBACCESS=`echo "SELECT user, Grant_priv FROM mysql.db WHERE Db = 'primalhl7';"|mysql -u root|grep "primal"|tr "\t" " "|cut -d " " -f2`
				if [ "$HASDBACCESS" != "Y" ]
				then
					echo "Could not grant access to the primalhl7 database for PRIMAL user.  Exiting..."
					exit 1
				fi
			fi
		fi
	else
		echo "Not installing HL7 software..."
	fi
fi


echo "Creating or upgrading the databases (primal, mirth_primal, primpsg)..."
	#primal_db creates them on a new server.  On an existing one it compares their layout version (DBVER)
	#with install.sql's: when they are the same it changes nothing; otherwise it backs them up to
	#$PRIMAL_DATA/db_backup and applies only the missing steps (share/db/NNN.sql, ALTER TABLE).
	if ! "$PRIMAL_ROOT/bin/primal_db" upgrade "$PRIMAL_ROOT/share/install.sql"
	then
		echo "Error:  The database upgrade failed (see above).  Exiting..."
		exit 1
	fi


#The web interface starts, stops and restarts prim_server through /etc/sudoers.d/primal (from the
#primal-web package).  Remove the old rule that let apache run /home/dicom/startup.bash (a script apache
#owns) as root.
if grep -q "^apache ALL=(ALL) NOPASSWD: /home/dicom/startup.bash$" /etc/sudoers
then
	SUDOTMP=`mktemp`
	grep -v "^apache ALL=(ALL) NOPASSWD: /home/dicom/startup.bash$" /etc/sudoers > "$SUDOTMP"
	if visudo -cqf "$SUDOTMP"
	then
		install -o root -g root -m 0440 "$SUDOTMP" /etc/sudoers
		echo "Removed the old startup.bash rule from /etc/sudoers"
	else
		echo "Error:  could not remove the old startup.bash rule from /etc/sudoers; please remove it with visudo."
	fi
	rm -f "$SUDOTMP"
fi

echo "Modifying Firewalld"
	firewall-cmd --zone=internal --add-service=http
	firewall-cmd --zone=internal --add-port=104/tcp
	firewall-cmd --zone=internal --add-port=2002/tcp
	firewall-cmd --permanent --zone=internal --add-service=http
	firewall-cmd --permanent --zone=internal --add-port=104/tcp
	firewall-cmd --permanent --zone=internal --add-port=2002/tcp

echo "Yea well, firewalld must die anyway..."
	systemctl disable firewalld
	systemctl stop firewalld

echo "Restarting Apache"
	#php-fpm runs the pages; httpd starts it too, but it is enabled in its own right.
	systemctl enable httpd.service php-fpm.service
	systemctl restart php-fpm.service httpd.service

echo "Setting up DB access for background process"
	ISCLEAN=0
	LC=0
	while [ $ISCLEAN -lt 1 ] && [ $LC -lt 3 ]
	do
		clear
		echo "Please enter the username for DB access"
		read USER_INPUT
		ISCLEAN=`echo "$USER_INPUT"|grep -c -E "^[a-zA-Z0-9]+$"`
		if [ $ISCLEAN -lt 1 ]
		then
			echo "Error:  Username can only be alpha or numeric characters."
			sleep 3
		fi
		LC=$((LC+1))
	done

	ISCLEAN=0
	LC=0
	while [ $ISCLEAN -lt 1 ] && [ $LC -lt 3 ]
	do
		clear
		echo "Please enter the password for DB access"
		read USER_INPUT2
		ISCLEAN=`echo "$USER_INPUT2"|grep -c -E "^[a-zA-Z0-9]+$"`
		if [ $ISCLEAN -lt 1 ]
		then
			echo "Error:  Password can only be alpha or numeric characters."
			sleep 3
		fi
		LC=$((LC+1))
	done

	echo "grant all privileges on primal.* to '$USER_INPUT'@'localhost' identified by '$USER_INPUT2' with grant option;"|mysql -u root
	#prim_server reads the HL7 database with the same login.
	echo "grant all privileges on mirth_primal.* to '$USER_INPUT'@'localhost' with grant option;"|mysql -u root
	#Mirth Connect writes HL7 results with its own login, when it has one.
	if [ "`echo "SELECT COUNT(*) FROM mysql.user WHERE user = 'mirth' AND host = 'localhost';"|mysql -u root -N`" -gt 0 ]
	then
		echo "grant all privileges on mirth_primal.* to 'mirth'@'localhost' with grant option;"|mysql -u root
	fi
	#prim_server reads the database login from primal.db.
	sed -i "s/^DBUSER=.*/DBUSER=$USER_INPUT/; s/^DBPASS=.*/DBPASS=$USER_INPUT2/" /etc/primal/primal.db

#Open file and process limits (added once).
grep -q "^fs.file-max = 100000$" /etc/sysctl.conf || echo "fs.file-max = 100000" >> /etc/sysctl.conf
sed -i 's/# End of file//g' /etc/security/limits.conf
sed -i '/* soft nproc/d' /etc/security/limits.conf
sed -i '/* hard nproc/d' /etc/security/limits.conf
sed -i '/* soft nofile/d' /etc/security/limits.conf
sed -i '/* hard nofile/d' /etc/security/limits.conf

echo " * soft nproc 65535
 * hard nproc 65535
 * soft nofile 65535
 * hard nofile 65535
# End of file" >> /etc/security/limits.conf

echo "Starting prim_server"
	systemctl enable prim_server.service
	systemctl reset-failed prim_server.service >/dev/null 2>&1
	systemctl restart prim_server.service

if [ $ISNEW -eq 2 ]
then
	echo "PRIMAL installation is complete.  Set up receivers and destinations in the web interface:"
	echo "http://`hostname`/primal/ (username and password primal/primal: change that password first)."
	echo "Their folders default to $PRIMAL_DATA."
else
	echo "PRIMAL upgrade complete."
	for DIR in inbound processing outbound sent hold error archive receive process send
	do
		if [ -d "/home/dicom/$DIR" ] && [ ! -L "/home/dicom/$DIR" ]
		then
			echo "This server still has PRIMAL data under /home/dicom.  Run ./migrate_layout.bash to see what moving"
			echo "it to $PRIMAL_DATA involves, then ./migrate_layout.bash --yes to move it."
			break
		fi
	done
fi
echo "The packages are in $RPM_OUT: install them on other RHEL $OSVER servers with dnf (see packaging/rpm/README.rpm)."
