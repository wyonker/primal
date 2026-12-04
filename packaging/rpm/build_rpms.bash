#!/bin/bash
#Version 1.00.01
#2026-12-03
# Author:  Will Yonker
# License GPLv3
#
# Builds the PRIMAL RPMs: primal-dcmtk (+ -devel), primal-server and primal-web.
#
#   packaging/rpm/build_rpms.bash [target ...]   build in clean mock build roots, one per target
#                                                (default: almalinux-9-x86_64 almalinux-10-x86_64)
#   packaging/rpm/build_rpms.bash --local        build on this machine with rpmbuild; installs the
#                                                built primal-dcmtk-devel with sudo (needed to build
#                                                prim_server) and needs the BuildRequires installed
#
# mock: dnf install mock (EPEL) and add yourself to the mock group.  Results go to packaging/rpm/out/<target>/.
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
TARGETS=""
for ARG in "$@"
do
	case "$ARG" in
		--local) LOCAL=1 ;;
		-*) fDie "Unknown option $ARG" ;;
		*) TARGETS="$TARGETS $ARG" ;;
	esac
done
TARGETS=${TARGETS:-"almalinux-9-x86_64 almalinux-10-x86_64"}

rm -rf "$TOP"
mkdir -p "$TOP"/{SOURCES,SPECS,SRPMS,RPMS,BUILD,BUILDROOT}

echo "== Sources"
DCMTK_TGZ="$OUT/dcmtk-${DCMTK_VERSION}.tar.gz"
if [ ! -e "$DCMTK_TGZ" ] && [ -e "$REPO/dcmtk-${DCMTK_VERSION}.tar.gz" ]
then
	cp "$REPO/dcmtk-${DCMTK_VERSION}.tar.gz" "$DCMTK_TGZ"
fi
if [ ! -e "$DCMTK_TGZ" ]
then
	curl -fL --retry 3 -o "$DCMTK_TGZ.part" "$DCMTK_URL" && mv "$DCMTK_TGZ.part" "$DCMTK_TGZ"
fi
echo "${DCMTK_SHA256}  $DCMTK_TGZ" | sha256sum -c --status || { rm -f "$DCMTK_TGZ"; fDie "dcmtk-${DCMTK_VERSION}.tar.gz does not match its SHA-256; deleted it.  Run again to download it."; }
cp "$DCMTK_TGZ" "$TOP/SOURCES/"

#The files the packages are built from, as they are in this working tree.
FILES="LICENSE etc/primal/primal.db etc/primal/primal.version etc/primal/keyimage.conf.example
	home/source/prim_server.cpp home/source/file_crypto.cpp home/source/file_crypto.h home/source/get_key_image.bash
	home/dicom/install/install.sql home/dicom/install/primal_db.bash var/www/html/primal
	packaging/rpm/prim_server.service packaging/rpm/primal.sudoers packaging/rpm/primal.logrotate
	packaging/rpm/primal-profile.sh packaging/rpm/README.rpm"
(cd "$REPO" && tar -czf "$TOP/SOURCES/primal-$VERSION.tar.gz" --transform "s,^,primal-$VERSION/," $FILES)
cp "$HERE/primal-dcmtk.spec" "$TOP/SPECS/"
#mock rebuilds from the source RPM, so the version goes into the spec itself.
{ echo "%global primal_version $VERSION"; cat "$HERE/primal.spec"; } > "$TOP/SPECS/primal.spec"

echo "== Source RPMs"
rpmbuild -bs --define "_topdir $TOP" "$TOP/SPECS/primal-dcmtk.spec" >/dev/null
rpmbuild -bs --define "_topdir $TOP" "$TOP/SPECS/primal.spec" >/dev/null
SRPM_DCMTK=$(ls "$TOP"/SRPMS/primal-dcmtk-*.src.rpm)
SRPM_PRIMAL=$(ls "$TOP"/SRPMS/primal-${VERSION}-*.src.rpm)
ls -1 "$TOP/SRPMS"

if [ $LOCAL -eq 1 ]
then
	echo "== rpmbuild on this machine"
	rpmbuild --rebuild --define "_topdir $TOP" "$SRPM_DCMTK"
	sudo dnf install -y "$TOP"/RPMS/x86_64/primal-dcmtk-${DCMTK_VERSION}-*.rpm "$TOP"/RPMS/x86_64/primal-dcmtk-devel-${DCMTK_VERSION}-*.rpm
	rpmbuild --rebuild --define "_topdir $TOP" "$SRPM_PRIMAL"
	DEST="$OUT/local"
	rm -rf "$DEST"; mkdir -p "$DEST"
	find "$TOP/RPMS" -name '*.rpm' -exec cp {} "$DEST/" \;
	cp "$TOP"/SRPMS/*.src.rpm "$DEST/"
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
