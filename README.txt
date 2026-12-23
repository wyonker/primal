Installation:

PRIMAL runs on RHEL, AlmaLinux and Rocky Linux 9 and 10.

Hardware Requirements:
4 CPU cores
8GB RAM
30GB hard disk (encrypted), plus room for the studies

* Give the server its full name (hostnamectl set-hostname <name>)
* Install the three PRIMAL packages with dnf, and start the web server:
     sudo dnf install ./primal-*.rpm mariadb-server
     sudo systemctl enable --now httpd php-fpm
* Open https://<server>/primal/ and follow the setup page.  It shows the commands to run.

The whole description, and how to build the packages, is in packaging/rpm/README.rpm.
To build and install from this source instead:  sudo ./install.bash

Additionally there is a restful API that can be accssed at:

http://localhost:8100/rest.php

This is only accesable from the local host for security reasons. 

Currently supported forms:

* http://localhost:8100/rest.php?PID=<PRIMAL ID>&ACT=resend
This will resend the study referenced by PRIMAL ID to all the original destinations

* http://localhost:8100/rest.php?PID=<PRIMAL ID>&ACT=resend&DEST=0
This will resend the study referenced by PRIMAL ID to the first original dstination.
If DEST is out of bounds, the study will not be resent

* http://localhost:8100/rest.php?PID=<PRIMAL ID>&ACT=send&HIP=<HOST NAME or IP>&PORT=<DESTINATION PORT>&AET=<DESTINATION AET>
This will send the study to any accessable host or IP with a DICOM SCP process listening.
WARNING!!!  This could be a security issue.
