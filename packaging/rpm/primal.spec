# Version 1.03.01
# 2026-12-23
# PRIMAL: primal-server (prim_server, its scripts, service and folders) and primal-web (the web pages).
# Built from a source tarball made by build_rpms.bash; Version comes from etc/primal/primal.version.

%global primal_root /opt/primal
%global primal_data /var/opt/primal
# The web pages, served at /primal by an Alias in /etc/httpd/conf.d/primal.conf (before 5.07.00: /var/www/html/primal).
%global primal_web %{_datadir}/primal/web
%global primal_oldweb /var/www/html/primal
%global dcmtk_version 3.7.1
%global debug_package %{nil}
# DCMTK's libraries are private to primal-dcmtk, which doesn't advertise them; prim_server requires
# primal-dcmtk by version instead of the libraries by soname.
%global __requires_exclude ^lib(dcm|of|ijg|i2d|cmr)[A-Za-z0-9_]*\\.so.*$
%{!?primal_version:%{error:Build with build_rpms.bash, or pass --define "primal_version <version>"}}

Name:           primal
Version:        %{primal_version}
Release:        1%{?dist}
Summary:        PRIMAL DICOM receiver, processor and router
License:        GPL-3.0-or-later
URL:            https://github.com/wyonker/primal
Source0:        primal-%{version}.tar.gz

BuildRequires:  gcc-c++
BuildRequires:  primal-dcmtk-devel = %{dcmtk_version}
BuildRequires:  mariadb-connector-c-devel
BuildRequires:  pcre2-devel
BuildRequires:  openssl-devel
BuildRequires:  systemd-rpm-macros

%description
PRIMAL receives DICOM studies, applies rules to them and sends them on.

%package server
Summary:        PRIMAL server (prim_server)
Requires:       primal-dcmtk%{?_isa} = %{dcmtk_version}
# get_key_image.bash and the database setup use the mysql client and curl.
Requires:       mariadb
Requires:       curl
# primal_db (database backup, upgrade and restore) gzips its dumps.
Requires:       gzip
# The SR->SC rule action draws the report pages with Ghostscript.
Requires:       ghostscript
Requires(pre):  shadow-utils
# primal_selinux (in %post) sets the SELinux labels the web pages need.
Requires(post): policycoreutils
Requires(post): policycoreutils-python-utils
Recommends:     mariadb-server
%{?systemd_requires}

%description server
prim_server receives studies (DICOM listeners and watched folders), runs each receiver's rules and
sends studies to their destinations, holding them for an HL7 final report where configured.  It
removes sent studies after each receiver's retention period.  Programs are in %{primal_root}, study
data in %{primal_data}, configuration in /etc/primal and logs in /var/log/primal.

%package web
Summary:        PRIMAL web interface
BuildArch:      noarch
Requires:       primal-server = %{version}-%{release}
# httpd creates the apache user the web files belong to.
Requires(pre):  httpd
Requires:       httpd
Requires:       php
Requires:       php-mysqlnd
# https: the pages (logins, patient information) are never served over plain http (primal-httpd.conf).
Requires:       mod_ssl
Requires:       sudo
# AD logins (over LDAPS).
Recommends:     php-ldap

%description web
The PRIMAL web pages, in %{primal_web} (served at /primal; settings in /etc/primal/config.php): studies, receivers, destinations and rules, resending,
and starting and stopping prim_server.

%prep
%autosetup

%build
cd home/source
g++ %{optflags} -std=c++20 -pthread -DPRIMAL_WITH_MYSQL -I%{primal_root}/include $(mariadb_config --cflags) \
    -o prim_server prim_server.cpp file_crypto.cpp \
    %{build_ldflags} -L%{primal_root}/lib64 -Wl,-rpath,%{primal_root}/lib64 \
    -ldcmsr -ldcmdata -loflog -lofstd -loficonv $(mariadb_config --libs) -lssl -lcrypto -lrt -lpcre2-8
# primal_crypt: root's tool to decrypt or encrypt a file or a study folder with the master key, read from
# wherever PRIMAL keeps it (file_crypto.cpp's FILE_CRYPTO_CLI).
g++ %{optflags} -std=c++20 -DPRIMAL_WITH_MYSQL -DFILE_CRYPTO_CLI $(mariadb_config --cflags) \
    -o primal_crypt file_crypto.cpp %{build_ldflags} $(mariadb_config --libs) -lssl -lcrypto

%install
# The programs find the private libraries through the RPATH /opt/primal/lib64; EL10's rpath check
# calls any RPATH outside the system folders invalid (0x0002).
export QA_RPATHS=$(( 0x0002 ))
# Server
install -D -m 0755 home/source/prim_server %{buildroot}%{primal_root}/bin/prim_server
install -D -m 0750 home/source/primal_crypt %{buildroot}%{primal_root}/bin/primal_crypt
install -D -m 0755 home/source/get_key_image.bash %{buildroot}%{primal_root}/scripts/get_key_image.bash
install -D -m 0644 home/dicom/install/install.sql %{buildroot}%{primal_root}/share/install.sql
# The database upgrade steps primal_db upgrade runs (db/003.sql, ...), next to install.sql.
install -d -m 0755 %{buildroot}%{primal_root}/share/db
install -m 0644 home/dicom/install/db/*.sql %{buildroot}%{primal_root}/share/db/
install -D -m 0755 home/dicom/install/primal_db.bash %{buildroot}%{primal_root}/bin/primal_db
install -D -m 0755 packaging/rpm/primal_selinux %{buildroot}%{primal_root}/bin/primal_selinux
# Sets a new server up (with the web setup page), or brings one up to date after an upgrade.
install -D -m 0755 packaging/rpm/primal_setup %{buildroot}%{primal_root}/bin/primal_setup
install -D -m 0644 packaging/rpm/README.rpm %{buildroot}%{primal_root}/share/README.rpm
install -D -m 0644 packaging/rpm/prim_server.service %{buildroot}%{_unitdir}/prim_server.service
install -D -m 0640 etc/primal/primal.db %{buildroot}%{_sysconfdir}/primal/primal.db
install -D -m 0644 etc/primal/primal.version %{buildroot}%{_sysconfdir}/primal/primal.version
install -D -m 0644 etc/primal/keyimage.conf.example %{buildroot}%{_sysconfdir}/primal/keyimage.conf.example
install -D -m 0644 packaging/rpm/primal.logrotate %{buildroot}%{_sysconfdir}/logrotate.d/primal
install -D -m 0644 packaging/rpm/primal-profile.sh %{buildroot}%{_sysconfdir}/profile.d/primal.sh
for DIR in inbound processing outbound sent hold error archive
do
    install -d -m 0755 %{buildroot}%{primal_data}/$DIR
done
install -d -m 0750 %{buildroot}%{_localstatedir}/log/primal
# Web: the pages, and their settings (the database login, kept on upgrade) in /etc/primal.
install -d -m 0755 %{buildroot}%{primal_web}
install -m 0644 var/www/html/primal/*.php var/www/html/primal/*.css %{buildroot}%{primal_web}/
# The settings as packaged, copied to /etc/primal/config.php by %%post when it isn't there.  That file is a %%ghost:
# the package owns it but never writes it, so an upgrade can't put the placeholder over a login.
install -D -m 0644 etc/primal/config.php %{buildroot}%{_datadir}/primal/config.php.dist
touch %{buildroot}%{_sysconfdir}/primal/config.php
install -D -m 0440 packaging/rpm/primal.sudoers %{buildroot}%{_sysconfdir}/sudoers.d/primal
install -D -m 0755 packaging/rpm/prim_service_web %{buildroot}%{primal_root}/bin/prim_service_web
# Browsers recheck default.css after an upgrade instead of keeping their cached copy.
install -D -m 0644 packaging/rpm/primal-httpd.conf %{buildroot}%{_sysconfdir}/httpd/conf.d/primal.conf
# What changed in each version, for the Change Log page (changelog.php); outside the web folder, so only
# that page (after a login) shows it.
install -D -m 0644 CHANGELOG.md %{buildroot}%{primal_root}/share/CHANGELOG.md

%pre server
# primal.db (database login) is readable by this group; primal-web adds apache to it.
getent group primal >/dev/null || groupadd -r primal
exit 0

%post server
%systemd_post prim_server.service
%{primal_root}/bin/primal_selinux || :

%preun server
%systemd_preun prim_server.service
# Removing (not upgrading): take out the SELinux rules primal_selinux added.
if [ $1 -eq 0 ]
then
    %{primal_root}/bin/primal_selinux --remove || :
fi

%postun server
%systemd_postun_with_restart prim_server.service

%post web
# The pages' settings (the database login).  5.07.00 moved them from %{primal_oldweb}/config.php, which an
# upgrade carries over as it is; a new install gets the packaged placeholder.  The old package's copy is still
# in place here (it is set aside as config.php.rpmsave after this), and %%posttrans removes it.
if [ ! -s %{_sysconfdir}/primal/config.php ]
then
    if [ -f %{primal_oldweb}/config.php ]
    then
        cp -p %{primal_oldweb}/config.php %{_sysconfdir}/primal/config.php
    else
        cp %{_datadir}/primal/config.php.dist %{_sysconfdir}/primal/config.php
    fi
fi
chown root:apache %{_sysconfdir}/primal/config.php 2>/dev/null || :
chmod 0640 %{_sysconfdir}/primal/config.php
restorecon %{_sysconfdir}/primal/config.php >/dev/null 2>&1 || :
# The web pages read primal.db (database version, data folder).
if getent passwd apache >/dev/null && ! id -nG apache | grep -qw primal
then
    usermod -a -G primal apache
fi
# The label that lets prim_service_web reach systemd and sudo with SELinux enforcing.
%{primal_root}/bin/primal_selinux || :
# php-fpm runs the pages as apache: restart it so it picks up the primal group.
systemctl try-restart php-fpm.service httpd.service >/dev/null 2>&1 || :

%posttrans web
# After the move: the old package's config.php was set aside as config.php.rpmsave (or, from an install that
# copied the pages in by hand, left as it was).  A copy that matches /etc/primal/config.php goes.  Anything else
# left in the old folder stays, with a note.
for OLD in %{primal_oldweb}/config.php.rpmsave %{primal_oldweb}/config.php
do
    if [ -f "$OLD" ] && cmp -s "$OLD" %{_sysconfdir}/primal/config.php
    then
        rm -f "$OLD"
    fi
done
if [ -d %{primal_oldweb} ] && [ ! -e %{primal_oldweb}/MOVED.txt ] && ! rmdir %{primal_oldweb} 2>/dev/null
then
    cat > %{primal_oldweb}/MOVED.txt <<'EOF'
The PRIMAL web pages moved in 5.07.00: the pages are in %{primal_web} (still served at /primal), and their
settings (the database login and the LDAP settings) are in /etc/primal/config.php.  Nothing in this folder is
used any more: what is left here was not installed by PRIMAL's packages.
EOF
fi
exit 0

%files server
%license LICENSE
%dir %{primal_root}/scripts
%{primal_root}/bin/prim_server
%attr(0750,root,root) %{primal_root}/bin/primal_crypt
%{primal_root}/scripts/get_key_image.bash
%{primal_root}/share/install.sql
%{primal_root}/share/db
%{primal_root}/bin/primal_db
%{primal_root}/bin/primal_selinux
%{primal_root}/bin/primal_setup
%doc %{primal_root}/share/README.rpm
%{_unitdir}/prim_server.service
%dir %{_sysconfdir}/primal
%attr(0640,root,primal) %config(noreplace) %{_sysconfdir}/primal/primal.db
%{_sysconfdir}/primal/primal.version
%{_sysconfdir}/primal/keyimage.conf.example
%config(noreplace) %{_sysconfdir}/logrotate.d/primal
%{_sysconfdir}/profile.d/primal.sh
%dir %{primal_data}
%dir %{primal_data}/inbound
%dir %{primal_data}/processing
%dir %{primal_data}/outbound
%dir %{primal_data}/sent
%dir %{primal_data}/hold
%dir %{primal_data}/error
%dir %{primal_data}/archive
# The logs name studies: only root and the web server (in the primal group, for the Logs page) can read them.
%attr(0750,root,primal) %dir %{_localstatedir}/log/primal

%files web
%dir %{_datadir}/primal
%{primal_web}
%{_datadir}/primal/config.php.dist
%ghost %attr(0640,root,apache) %config(noreplace) %{_sysconfdir}/primal/config.php
%attr(0440,root,root) %config(noreplace) %{_sysconfdir}/sudoers.d/primal
%{primal_root}/bin/prim_service_web
%config(noreplace) %{_sysconfdir}/httpd/conf.d/primal.conf
%doc %{primal_root}/share/CHANGELOG.md

%changelog
* Wed Dec 23 2026 Will Yonker - %{primal_version}-1
- prim_server also removes old studies of deleted receivers.  Documentation page.

* Wed Dec 23 2026 Will Yonker - %{primal_version}-1
- primal_setup, and a web setup page, set a new server up from the packages alone.

* Wed Dec 23 2026 Will Yonker - %{primal_version}-1
- primal-web requires mod_ssl.  /var/log/primal is readable only by root and the primal group.

* Mon Dec 21 2026 Will Yonker - %{primal_version}-1
- The web pages move to %{primal_web}, their settings to /etc/primal/config.php.

* Thu Dec 03 2026 Will Yonker - %{primal_version}-1
- First packaged release: /opt/primal layout, prim_server with retention, web start/stop through systemd.
