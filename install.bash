#!/bin/bash
#Version 23
#2026-12-03
# Author:  Will Yonker
# License GPLv3

# Layout (version 22 and later):
#   /opt/primal          programs: bin/ (prim_server and the DCMTK tools), lib64/, etc/dcmtk, share/,
#                        scripts/ (script rules)
#   /var/opt/primal      study data: inbound/, processing/, outbound/, sent/, hold/, error/, archive/
#   /etc/primal          configuration;  /var/log/primal  logs
# A server set up by an older install.bash (everything under /home/dicom) is moved with
# migrate_layout.bash, run once after this script.

CURDIR=`pwd`
PRIMAL_ROOT="/opt/primal"
PRIMAL_DATA="/var/opt/primal"

# DCMTK is downloaded and built by this script.  It is pinned to one tested release; to upgrade,
# change the version and SHA-256 together, after testing prim_server against the new release.
DCMTK_VERSION="3.7.1"
DCMTK_SHA256="eb8ea1ae79a8423033efec28ebb2306a2bbb9d59bad1c6e529f3d50015276afc"
DCMTK_URL="https://dicom.offis.de/download/dcmtk/dcmtk${DCMTK_VERSION//./}/dcmtk-${DCMTK_VERSION}.tar.gz"
DCMTK_SRC="dcmtk-${DCMTK_VERSION}"
DCMTK_BUILD="dcmtk-${DCMTK_VERSION}-build"
# DCMTK's "make install" puts everything under this prefix: programs in bin, libraries in lib64,
# .cfg files in etc/dcmtk-<version> and dictionaries in share/dcmtk-<version>.  prim_server and the
# web pages use $DCMTK_PREFIX/bin and $DCMTK_PREFIX/etc/dcmtk (a symlink to the current version).
# PRIMAL's own copy, so it never mixes with another DCMTK on the server; its programs find its
# libraries through their built-in run path (RPATH), not the system library path.
DCMTK_PREFIX="$PRIMAL_ROOT"
ISNEW=3

clear
USERNAME=`whoami`
if [ "$USERNAME" != "root" ]
then
    echo "You must be root to run this script.  Exiting."
    exit 1
fi

echo "Checking SELinux status"
	ISENABLED=`/usr/sbin/getenforce 2>&1`
	if [ "$ISENABLED" != "Disabled" ]
	then
		echo "SELinux is enabled.  Disabling..."
		setenforce 0
	else
		echo "SELinux is dsiabled.  Good."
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

OSVER=0
TEMPOSVER=`grep -c "CentOS Linux release 7" /etc/redhat-release`
if [ $TEMPOSVER -gt 0 ]
then
	echo "CentOS 7 found."
	OSVER=1
fi
TEMPOSVER=`grep -c "Red Hat Enterprise Linux release 7" /etc/redhat-release`
if [ $TEMPOSVER -gt 0 ]
then
	echo "RHEL 7 found."
	OSVER=1
fi
TEMPOSVER=`grep -c "Red Hat Enterprise Linux release 8" /etc/redhat-release`
if [ $TEMPOSVER -gt 0 ]
then
	echo "RHEL 8 found."
	OSVER=8
fi
TEMPOSVER=`grep -c "Red Hat Enterprise Linux release 9" /etc/redhat-release`
if [ $TEMPOSVER -gt 0 ]
then
	echo "RHEL 9 found."
	OSVER=9
fi
TEMPOSVER=`grep -c "Red Hat Enterprise Linux release 10" /etc/redhat-release`
if [ $TEMPOSVER -gt 0 ]
then
	echo "RHEL 10 found."
	OSVER=10
fi
TEMPOSVER=`grep -c "AlmaLinux release 9" /etc/redhat-release`
if [ $TEMPOSVER -gt 0 ]
then
	echo "AlmaLinux 9 found."
	OSVER=2
fi
TEMPOSVER=`grep -c "AlmaLinux release 10" /etc/redhat-release`
if [ $TEMPOSVER -gt 0 ]
then
	echo "AlmaLinux 10 found."
	OSVER=10
fi
sleep 3
if [ $OSVER -lt 1 ]
then
	echo "This script is for CentOS 7, RHEL 7, RHEL 8, RHEL 9, RHEL 10, AlmaLinux 9 or AlmaLinux 10.  Exiting..."
	exit 1
fi

echo "Installing any packages that are missing."
if [ $OSVER -eq 1 ]
then
	./install_packages.bash
else
	./install_packages_rhel8.bash
fi
sleep 1
if [ ! -e "/usr/include/libssh.h" ]
then
	echo "/usr/linclude/libssh.h not found where we need it.  Copying..."
	find / -iname "libssh.h" -type f -exec cp {}  /usr/include/ \;
fi

if [ $OSVER -eq 1 ]
then
	echo "Enabling devtoolset-8"
	source scl_source enable devtoolset-8

	echo "Setting devtooset-8 as the default"
	ISTHERE=`grep -c "source scl_source enable devtoolset-8" /root/.bashrc`
	if [ $ISTHERE -lt 1 ]
	then
		echo "source scl_source enable devtoolset-8" >> /root/.bashrc
	else
		echo "devtoolset-8 is already the default."
	fi
	sleep 1
fi

echo "Finding g++"
#prim_server needs C++20: use the newest g++ found, version 10 or later.
GPATH="0"
GVERSION=0
LIST=`find / -xdev -name "g++" -type f 2>/dev/null`
for i in $LIST
do
	THISVERSION=`$i -dumpversion 2>/dev/null|cut -d '.' -f1`
	if [ -n "$THISVERSION" ] && [ "$THISVERSION" -ge 10 ] 2>/dev/null && [ "$THISVERSION" -gt $GVERSION ]
	then
		GPATH=$i
		GVERSION=$THISVERSION
	fi
done
if [ "$GPATH" == "0" ]
then
	echo "ERROR:  No g++ found that is version 10 or higher (prim_server needs C++20).  Exiting..."
	exit 1
fi
echo "Using $GPATH (version $GVERSION)"

echo "Restarting MariaDB"
	systemctl enable mariadb.service
	systemctl restart mariadb.service
	sleep 1

echo "Checking for PRIMAL directory in /etc"
if [ ! -d "/etc/primal" ]
then
    echo "Creating /etc/primal directory"
    mkdir /etc/primal
    sleep 1
    if [ ! -d "/etc/primal" ]
    then
        echo "ERROR:  Could not create the /etc/primal directory.  Exiting."
        exit 1
    fi
else
    echo "Good, directory exists."
	sleep 1
fi

if [ ! -e "/etc/primal/primal.conf" ]
then
    echo "Creating sample primal.conf file"
    cp etc/primal/primal.conf /etc/primal/
	ISNEW=2
    if [ ! -e "/etc/primal/primal.conf" ]
    then
        echo "ERROR:  Could not create /etc/primal/primal.conf file.  Exiting."
        exit 1
    fi
else
    echo "Good, file exists too."
	ISNEW=1
	sleep 1
fi

if [ ! -e "/etc/primal/primal.db" ]
then
    echo "Creating sample primal.db file"
    cp etc/primal/primal.db /etc/primal/
	ISNEW=2
    if [ ! -e "/etc/primal/primal.db" ]
    then
        echo "ERROR:  Could not create /etc/primal/primal.db file.  Exiting."
        exit 1
    fi
else
    echo "Good, file exists too."
	ISNEW=1
	sleep 1
fi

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

if [ -e "/etc/primal/primal.version" ]
then
	rm -f /etc/primal/primal.version
fi
cp etc/primal/primal.version /etc/primal/
echo "Changing ownership and permissions on /etc/primal to apache (for web edits)"
	chown apache.apache -R /etc/primal
	chmod 755 -R /etc/primal

#prim_server is started by systemd (prim_server.service, below).  Remove what earlier versions added to
#start the old receiver pipeline at boot and to run its helpers from cron.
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

echo "Creating the PRIMAL folders"
	#Programs: owned by root, not writable by the web server.
	mkdir -p "$PRIMAL_ROOT/bin" "$PRIMAL_ROOT/scripts" "$PRIMAL_ROOT/share"
	chown root:root "$PRIMAL_ROOT" "$PRIMAL_ROOT/bin" "$PRIMAL_ROOT/scripts" "$PRIMAL_ROOT/share"
	chmod 755 "$PRIMAL_ROOT" "$PRIMAL_ROOT/bin" "$PRIMAL_ROOT/scripts" "$PRIMAL_ROOT/share"
	cp -p home/dicom/install/install.sql "$PRIMAL_ROOT/share/install.sql"
	chmod 644 "$PRIMAL_ROOT/share/install.sql"
	#Database backup, upgrade and restore.
	install -o root -g root -m 755 home/dicom/install/primal_db.bash "$PRIMAL_ROOT/bin/primal_db"
	#Scripts that come with PRIMAL, for script rules.  A rule runs one only if it names it.
	install -o root -g root -m 755 home/source/get_key_image.bash "$PRIMAL_ROOT/scripts/get_key_image.bash"
	install -o root -g root -m 644 etc/primal/keyimage.conf.example /etc/primal/keyimage.conf.example
	#Study data: written by prim_server (root); the web pages read it (resend, image view).
	for DIR in inbound processing outbound sent hold error archive
	do
		mkdir -p "$PRIMAL_DATA/$DIR"
	done
	chown root:root "$PRIMAL_DATA" "$PRIMAL_DATA"/*
	chmod 755 "$PRIMAL_DATA" "$PRIMAL_DATA"/*
	mkdir -p /var/log/primal
	chmod 755 /var/log/primal
	#root's shell finds prim_server and the DCMTK tools.
	echo 'export PATH='"$PRIMAL_ROOT"'/bin:$PATH' > /etc/profile.d/primal.sh
	chmod 644 /etc/profile.d/primal.sh

echo "Installing web componet"
	if [ ! -e "/var/www/html/primal" ]
	then
		mkdir /var/www/html/primal
	fi
	rm -fr /var/www/html/primal/*
	cp -p var/www/html/primal/* /var/www/html/primal/
	mkdir -p /var/www/html/primal/tmp
	#The pages are read-only to the web server; it writes only its tmp folder (resend.php's image views).
	chown -R root:root /var/www/html/primal
	find /var/www/html/primal -type d -exec chmod 755 {} \;
	find /var/www/html/primal -type f -exec chmod 644 {} \;
	chown apache:apache /var/www/html/primal/tmp
	chmod 755 /var/www/html/primal/tmp

echo "Downloading DCMTK ${DCMTK_VERSION}."
if [ ! -e "${DCMTK_SRC}.tar.gz" ]
then
	curl -fL --retry 3 -o "${DCMTK_SRC}.tar.gz.part" "$DCMTK_URL" && mv "${DCMTK_SRC}.tar.gz.part" "${DCMTK_SRC}.tar.gz"
	if [ ! -e "${DCMTK_SRC}.tar.gz" ]
	then
		rm -f "${DCMTK_SRC}.tar.gz.part"
		echo "ERROR:  Could not download DCMTK from $DCMTK_URL.  Exiting..."
		exit 1
	fi
fi
echo "${DCMTK_SHA256}  ${DCMTK_SRC}.tar.gz" | sha256sum -c --status
if [ $? -ne 0 ]
then
	echo "ERROR:  ${DCMTK_SRC}.tar.gz does not match the expected SHA-256 checksum.  It may be corrupt or tampered with."
	echo "        Delete it and run the install again.  Exiting..."
	exit 1
fi

echo "Building DCMTK ${DCMTK_VERSION}."
rm -fr "$DCMTK_SRC" "$DCMTK_BUILD"
tar -xzf "${DCMTK_SRC}.tar.gz"
mkdir "$DCMTK_BUILD"
cd "$DCMTK_BUILD"
cmake -D CMAKE_CXX_STANDARD=20 -D DCMTK_ENABLE_BUILTIN_OFICONV_DATA:BOOL=ON -D DCMTK_ENABLE_PRIVATE_TAGS=ON -D DCMTK_ENABLE_STL=ON -D DCMTK_WITH_PNG=ON -D DCMTK_WITH_TIFF=ON -D DCMTK_WITH_XML=ON -D DCMTK_WITH_OPENSSL=ON -D BUILD_SHARED_LIBS:BOOL=ON -D CMAKE_CXX_COMPILER="$GPATH" -D CMAKE_INSTALL_PREFIX="$DCMTK_PREFIX" -D CMAKE_INSTALL_LIBDIR=lib64 -D CMAKE_INSTALL_RPATH="$DCMTK_PREFIX/lib64" "../$DCMTK_SRC"
if [ $? -ne 0 ]
then
	echo "ERROR:  DCMTK cmake configuration failed.  Exiting..."
	exit 1
fi
make -j4 install
if [ $? -ne 0 ]
then
	echo "ERROR:  DCMTK build failed.  Exiting..."
	exit 1
fi
ldconfig
cd $CURDIR

#Check that the DCMTK programs PRIMAL runs were installed, and point the version-free etc/dcmtk
#symlink at this version's .cfg files.
for TOOL in storescp storescu dcmdump dcmodify dcmsend
do
	if [ ! -x "$DCMTK_PREFIX/bin/$TOOL" ]
	then
		echo "ERROR:  $DCMTK_PREFIX/bin/$TOOL was not installed by DCMTK ${DCMTK_VERSION}.  Exiting..."
		exit 1
	fi
done
if [ ! -e "$DCMTK_PREFIX/etc/dcmtk-${DCMTK_VERSION}/storescp.cfg" ]
then
	echo "ERROR:  $DCMTK_PREFIX/etc/dcmtk-${DCMTK_VERSION}/storescp.cfg was not installed.  Exiting..."
	exit 1
fi
ln -sfn "dcmtk-${DCMTK_VERSION}" "$DCMTK_PREFIX/etc/dcmtk"

#Remove DCMTK copies and old dictionaries that earlier PRIMAL installs put in /home/dicom.
rm -f /home/dicom/bin/storescp /home/dicom/bin/storescu /home/dicom/bin/primalscu /home/dicom/bin/dcmdump /home/dicom/bin/dcmodify /home/dicom/bin/dcmsend /home/dicom/bin/*.cfg
rm -fr /home/dicom/share/dcmtk

echo "Building prim_server"
	#prim_server replaces the old prim_receive_server, prim_process_server, prim_send_server,
	#prim_send_worker and prim_qr_server services and the /home/dicom receiver scripts.  It is linked
	#against PRIMAL's DCMTK, found through its run path.
	cd home/source
	rm -f prim_server
	"$GPATH" -std=c++20 -O2 -Wall -pthread -DPRIMAL_WITH_MYSQL -I"$DCMTK_PREFIX/include" `mysql_config --cflags` \
		-o prim_server prim_server.cpp file_crypto.cpp \
		-L"$DCMTK_PREFIX/lib64" -Wl,-rpath,"$DCMTK_PREFIX/lib64" -ldcmdata -loflog -lofstd -loficonv \
		`mysql_config --libs` -lssl -lcrypto -lrt -lpcre2-8
	if [ ! -x prim_server ]
	then
		echo "ERROR:  prim_server did not build.  Exiting..."
		exit 1
	fi
	cd $CURDIR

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
	rm -f /usr/local/bin/prim_send_worker /usr/local/bin/prim_store_server
	systemctl daemon-reload

echo "Installing prim_server"
	if systemctl is-active --quiet prim_server.service
	then
		systemctl stop prim_server.service
	fi
	install -o root -g root -m 755 home/source/prim_server "$PRIMAL_ROOT/bin/prim_server"
	#The copy earlier versions installed in /usr/local/bin.
	rm -f /usr/local/bin/prim_server
	#prim_server stops cleanly on SIGTERM: it stops its storescp listeners and lets each thread finish
	#its current step.  KillMode=mixed sends SIGTERM to prim_server only, so it can do that itself;
	#anything still running after TimeoutStopSec (longer than the 10-minute script-rule timeout) is
	#killed.  The web page's Start/Stop/Restart uses systemctl through /etc/sudoers.d/primal.
	cat > /etc/systemd/system/prim_server.service <<UNIT
[Unit]
Description=PRIMAL Server
Wants=network-online.target
After=network-online.target mariadb.service

[Service]
ExecStart=$PRIMAL_ROOT/bin/prim_server
Restart=always
RestartSec=10
KillMode=mixed
TimeoutStopSec=11min

[Install]
WantedBy=multi-user.target
UNIT
	systemctl daemon-reload
	systemctl enable prim_server.service
	#Started at the end, once the database is ready (an upgrade drops and reloads it below).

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
	if [ "$USER_INPUT" == "yes" ]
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
	#primal_db backs up the existing ones to $PRIMAL_DATA/db_backup, loads install.sql and puts their rows
	#back; if anything fails it puts them back as they were.
	if ! "$PRIMAL_ROOT/bin/primal_db" upgrade "$PRIMAL_ROOT/share/install.sql"
	then
		echo "Error:  The database upgrade failed (see above).  Exiting..."
		exit 1
	fi


echo "Allowing the web interface to start, stop and restart prim_server"
	#Only these exact systemctl commands, in a drop-in file checked with visudo before it is installed.
	#apache can't change what they run, unlike the old rule for /home/dicom/startup.bash.
	SUDOTMP=`mktemp`
	cat > "$SUDOTMP" <<'SUDO'
# PRIMAL web interface: start, stop and restart prim_server (setup_restart.php).  Installed by install.bash.
Cmnd_Alias PRIMAL_SERVICE = /usr/bin/systemctl --no-block start prim_server.service,                             /usr/bin/systemctl --no-block stop prim_server.service,                             /usr/bin/systemctl --no-block restart prim_server.service,                             /usr/bin/systemctl reset-failed prim_server.service
apache ALL=(root) NOPASSWD: PRIMAL_SERVICE
SUDO
	if visudo -cqf "$SUDOTMP"
	then
		install -o root -g root -m 0440 "$SUDOTMP" /etc/sudoers.d/primal
		echo "Installed /etc/sudoers.d/primal"
	else
		echo "Error:  /etc/sudoers.d/primal failed the visudo check; the web page can't control prim_server."
	fi
	rm -f "$SUDOTMP"
	#Remove the old rule that let apache run /home/dicom/startup.bash (a script apache owns) as root.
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
	systemctl enable httpd.service
	systemctl restart httpd.service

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

echo "fs.file-max = 100000" >> /etc/sysctl.conf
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

echo "/var/log/primal/*.log {
    missingok
    notifempty
	compress
	copytruncate
	maxsize 1G
	rotate 5
	weekly
}" > /etc/logrotate.d/primal

echo "Starting prim_server"
	systemctl reset-failed prim_server.service >/dev/null 2>&1
	systemctl restart prim_server.service

if [ $ISNEW -eq 2 ]
then
	echo "PRIMAL installation is complete.  Set up receivers and destinations in the web interface:"
	echo "http://`hostname`/primal/ (username and password primal/primal).  Their folders default to $PRIMAL_DATA."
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
