#!/bin/bash
#Version 1.00.09
#2026-12-23
# Author:  Will Yonker
# License GPLv3
#
# Builds the PRIMAL RPMs: primal-dcmtk (+ -devel), primal-server and primal-web.
#
#   packaging/rpm/build_rpms.bash [target ...]   build in clean mock build roots, one per target
#                                                (default: almalinux-9-x86_64 almalinux-10-x86_64)
#   packaging/rpm/build_rpms.bash --local        build on this machine with rpmbuild; installs the
#                                                built primal-dcmtk and -devel (needed to build
#                                                prim_server; with sudo unless run as root) and needs
#                                                the BuildRequires installed.  install.bash uses this.
#   --dcmtk <file>                               the DCMTK source (dcmtk-<version>.tar.gz) to build
#                                                from; otherwise dcmtk-<version>.tar.gz in the top
#                                                folder or packaging/rpm/out, else it is downloaded
#   --reuse-dcmtk                                with --local: use the primal-dcmtk packages the last
#                                                --local build left in out/local instead of compiling
#                                                DCMTK again (only prim_server is built)
#   --installed-dcmtk                            with --local: build prim_server against the
#                                                primal-dcmtk and -devel installed on this machine;
#                                                no DCMTK package is built
#
# mock: dnf install mock (EPEL) and add yourself to the mock group.  Results go to packaging/rpm/out/<target>/
# (out/local/ with --local).
# The primal version is etc/primal/primal.version; DCMTK's version and SHA-256 are install.bash's.

set -eu
HERE=$(cd "$(dirname "$0")" && pwd)
REPO=$(cd "$HERE/../.." && pwd)
OUT="$HERE/out"
TOP="$OUT/rpmbuild"

DCMTK_VERSION=$(sed -n 's/^DCMTK_VERSION="\(.*\)"$/\1/p' "$REPO/install.bash")
DCMTK_SHA256=$(sed -n 's/^DCMTK_SHA256="\(.*\)"$/\1/p' "$REPO/install.bash")
DCMTK_URL="https://dicom.offis.de/download/dcmtk/dcmtk${DCMTK_VERSION//./}/dcmtk-${DCMTK_VERSION}.tar.gz"
VERSION=$(head -1 "$REPO/etc/primal/primal.version" | tr -d '\r[:space:]')
SPEC_DCMTK_VERSION=$(sed -n 's/^Version:[[:space:]]*//p' "$HERE/primal-dcmtk.spec")

fDie() { echo "ERROR:  $1" >&2; exit 1; }
[[ "$VERSION" =~ ^[0-9]+(\.[0-9]+)*$ ]] || fDie "etc/primal/primal.version ('$VERSION') is not a version number."
[ "$DCMTK_VERSION" == "$SPEC_DCMTK_VERSION" ] || fDie "install.bash builds DCMTK $DCMTK_VERSION but primal-dcmtk.spec is $SPEC_DCMTK_VERSION; change them together."
grep -q "^%global dcmtk_version $DCMTK_VERSION\$" "$HERE/primal.spec" || fDie "primal.spec's dcmtk_version is not $DCMTK_VERSION."

LOCAL=0
REUSE=0
INSTALLED=0
TARGETS=""
DCMTK_GIVEN=""
while [ $# -gt 0 ]
do
	case "$1" in
		--local) LOCAL=1 ;;
		--dcmtk)
			[ $# -ge 2 ] || fDie "--dcmtk needs the path to dcmtk-${DCMTK_VERSION}.tar.gz."
			DCMTK_GIVEN="$2"; shift ;;
		--reuse-dcmtk) REUSE=1 ;;
		--installed-dcmtk) INSTALLED=1 ;;
		-*) fDie "Unknown option $1" ;;
		*) TARGETS="$TARGETS $1" ;;
	esac
	shift
done
TARGETS=${TARGETS:-"almalinux-9-x86_64 almalinux-10-x86_64"}
[ $REUSE -eq 0 ] || [ $LOCAL -eq 1 ] || fDie "--reuse-dcmtk works only with --local."
[ $INSTALLED -eq 0 ] || [ $LOCAL -eq 1 ] || fDie "--installed-dcmtk works only with --local."
[ $REUSE -eq 0 ] || [ $INSTALLED -eq 0 ] || fDie "Use --reuse-dcmtk or --installed-dcmtk, not both."
#1 when DCMTK is not compiled in this build.
SKIP_DCMTK=$(( REUSE + INSTALLED ))

#--reuse-dcmtk: keep the primal-dcmtk packages an earlier --local build left in out/local (same DCMTK
#version, built for this release) instead of compiling DCMTK again; only prim_server is built.
#--installed-dcmtk: build prim_server against the primal-dcmtk and -devel already installed on this
#machine (same DCMTK version); DCMTK packages an earlier build left in out/local are kept there.
REUSE_DIR="$OUT/dcmtk-reuse"
rm -rf "$REUSE_DIR"
if [ $INSTALLED -eq 1 ]
then
	rpm -q "primal-dcmtk-${DCMTK_VERSION}" "primal-dcmtk-devel-${DCMTK_VERSION}" >/dev/null \
		|| fDie "--installed-dcmtk: primal-dcmtk ${DCMTK_VERSION} and primal-dcmtk-devel ${DCMTK_VERSION} must both be installed."
	echo "== Using the installed $(rpm -q "primal-dcmtk-${DCMTK_VERSION}") and $(rpm -q "primal-dcmtk-devel-${DCMTK_VERSION}")"
	if ls "$OUT"/local/primal-dcmtk-*${DCMTK_VERSION}-*.rpm >/dev/null 2>&1
	then
		mkdir -p "$REUSE_DIR"
		cp "$OUT"/local/primal-dcmtk-*${DCMTK_VERSION}-*.rpm "$REUSE_DIR/"
	fi
elif [ $REUSE -eq 1 ]
then
	DIST=$(rpm --eval '%{?dist}')
	REUSE_RPM=$(ls "$OUT"/local/primal-dcmtk-${DCMTK_VERSION}-*${DIST}.x86_64.rpm 2>/dev/null | head -1)
	REUSE_DEVEL=$(ls "$OUT"/local/primal-dcmtk-devel-${DCMTK_VERSION}-*${DIST}.x86_64.rpm 2>/dev/null | head -1)
	[ -n "$REUSE_RPM" ] && [ -n "$REUSE_DEVEL" ] || fDie "--reuse-dcmtk: no primal-dcmtk ${DCMTK_VERSION} and -devel for this release (${DIST#.}) in $OUT/local."
	rm -rf "$REUSE_DIR"; mkdir -p "$REUSE_DIR"
	cp "$REUSE_RPM" "$REUSE_DEVEL" "$REUSE_DIR/"
	cp "$OUT"/local/primal-dcmtk-${DCMTK_VERSION}-*.src.rpm "$REUSE_DIR/" 2>/dev/null || true
	echo "== Reusing $(basename "$REUSE_RPM") and $(basename "$REUSE_DEVEL")"
fi

rm -rf "$TOP"
mkdir -p "$TOP"/{SOURCES,SPECS,SRPMS,RPMS,BUILD,BUILDROOT}

echo "== Sources"
DCMTK_TGZ="$OUT/dcmtk-${DCMTK_VERSION}.tar.gz"
if [ $SKIP_DCMTK -eq 1 ]
then
	: #DCMTK is not compiled, so its source isn't needed.
elif [ -n "$DCMTK_GIVEN" ]
then
	#The given file is checked before it is used, and never deleted.
	[ -f "$DCMTK_GIVEN" ] || fDie "$DCMTK_GIVEN is not a file."
	echo "${DCMTK_SHA256}  $DCMTK_GIVEN" | sha256sum -c --status || fDie "$DCMTK_GIVEN is not DCMTK ${DCMTK_VERSION} (its SHA-256 does not match)."
	[ "$(readlink -f "$DCMTK_GIVEN")" == "$(readlink -f "$DCMTK_TGZ" 2>/dev/null)" ] || cp "$DCMTK_GIVEN" "$DCMTK_TGZ"
elif [ ! -e "$DCMTK_TGZ" ] && [ -e "$REPO/dcmtk-${DCMTK_VERSION}.tar.gz" ]
then
	cp "$REPO/dcmtk-${DCMTK_VERSION}.tar.gz" "$DCMTK_TGZ"
fi
if [ $SKIP_DCMTK -eq 0 ]
then
	if [ ! -e "$DCMTK_TGZ" ]
	then
		curl -fL --retry 3 -o "$DCMTK_TGZ.part" "$DCMTK_URL" && mv "$DCMTK_TGZ.part" "$DCMTK_TGZ"
	fi
	echo "${DCMTK_SHA256}  $DCMTK_TGZ" | sha256sum -c --status || { rm -f "$DCMTK_TGZ"; fDie "dcmtk-${DCMTK_VERSION}.tar.gz does not match its SHA-256; deleted it.  Run again to download it."; }
	cp "$DCMTK_TGZ" "$TOP/SOURCES/"
fi

#The files the packages are built from, as they are in this working tree.
FILES="LICENSE CHANGELOG.md etc/primal/primal.db etc/primal/primal.version etc/primal/keyimage.conf.example etc/primal/config.php
	home/source/prim_server.cpp home/source/file_crypto.cpp home/source/file_crypto.h home/source/get_key_image.bash
	home/dicom/install/install.sql home/dicom/install/db home/dicom/install/primal_db.bash var/www/html/primal
	packaging/rpm/prim_server.service packaging/rpm/primal.sudoers packaging/rpm/primal.logrotate
	packaging/rpm/primal-profile.sh packaging/rpm/primal-httpd.conf packaging/rpm/README.rpm
	packaging/rpm/primal_selinux packaging/rpm/primal_setup packaging/rpm/prim_service_web"
(cd "$REPO" && tar -czf "$TOP/SOURCES/primal-$VERSION.tar.gz" --transform "s,^,primal-$VERSION/," $FILES)
cp "$HERE/primal-dcmtk.spec" "$TOP/SPECS/"
#mock rebuilds from the source RPM, so the version goes into the spec itself.
{ echo "%global primal_version $VERSION"; cat "$HERE/primal.spec"; } > "$TOP/SPECS/primal.spec"

echo "== Source RPMs"
[ $SKIP_DCMTK -eq 1 ] || rpmbuild -bs --define "_topdir $TOP" "$TOP/SPECS/primal-dcmtk.spec" >/dev/null
rpmbuild -bs --define "_topdir $TOP" "$TOP/SPECS/primal.spec" >/dev/null
SRPM_DCMTK=$(ls "$TOP"/SRPMS/primal-dcmtk-*.src.rpm 2>/dev/null || true)
SRPM_PRIMAL=$(ls "$TOP"/SRPMS/primal-${VERSION}-*.src.rpm)
ls -1 "$TOP/SRPMS"

if [ $LOCAL -eq 1 ]
then
	echo "== rpmbuild on this machine"
	SUDO=""; [ "$(id -u)" -eq 0 ] || SUDO="sudo"
	if [ $REUSE -eq 1 ]
	then
		#Installed so prim_server builds against it (nothing to do if these are installed already).
		$SUDO dnf install -y "$REUSE_DIR"/primal-dcmtk-*.x86_64.rpm
	elif [ $INSTALLED -eq 1 ]
	then
		: #prim_server builds against the installed primal-dcmtk-devel (checked above).
	else
		rpmbuild --rebuild --define "_topdir $TOP" "$SRPM_DCMTK"
		$SUDO dnf install -y "$TOP"/RPMS/x86_64/primal-dcmtk-${DCMTK_VERSION}-*.rpm "$TOP"/RPMS/x86_64/primal-dcmtk-devel-${DCMTK_VERSION}-*.rpm
	fi
	rpmbuild --rebuild --define "_topdir $TOP" "$SRPM_PRIMAL"
	DEST="$OUT/local"
	rm -rf "$DEST"; mkdir -p "$DEST"
	find "$TOP/RPMS" -name '*.rpm' -exec cp {} "$DEST/" \;
	cp "$TOP"/SRPMS/*.src.rpm "$DEST/"
	if [ -d "$REUSE_DIR" ]
	then
		cp "$REUSE_DIR"/*.rpm "$DEST/" 2>/dev/null || true
		rm -rf "$REUSE_DIR"
	fi
	echo "== Packages in $DEST"
	ls -1 "$DEST"
	exit 0
fi

command -v mock >/dev/null || fDie "mock is not installed (dnf install mock, from EPEL), or use --local."
for TARGET in $TARGETS
do
	echo "== mock $TARGET"
	DEST="$OUT/$TARGET"
	rm -rf "$DEST"; mkdir -p "$DEST"
	#--chain builds primal-dcmtk first and makes it available to the primal build.
	mock -r "$TARGET" --chain --localrepo "$DEST/repo" "$SRPM_DCMTK" "$SRPM_PRIMAL" > "$DEST/mock.log" 2>&1 \
		|| fDie "mock $TARGET failed; see $DEST/mock.log and the build.log files under $DEST/repo."
	find "$DEST/repo" -name '*.rpm' -exec cp {} "$DEST/" \;
	echo "Packages in $DEST:"
	ls -1 "$DEST"/*.rpm | sed 's#.*/#  #'
done
