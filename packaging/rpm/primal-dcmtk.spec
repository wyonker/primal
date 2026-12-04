# Version 1.00.01
# 2026-12-03
# DCMTK for PRIMAL, in /opt/primal.  PRIMAL's own copy, so it never mixes with another DCMTK on the server:
# its programs and prim_server find its libraries through their built-in run path (RPATH), and the
# package doesn't offer its libraries to the rest of the system.
# Upgrading DCMTK: change Version and the SHA-256 in build_rpms.bash together, after testing prim_server
# against the new release.

%global primal_root /opt/primal
%global debug_package %{nil}
# The libraries are private to PRIMAL: don't advertise them, and don't require them by soname
# (primal-server requires this package instead).
%global __provides_exclude_from ^%{primal_root}/.*$
%global __requires_exclude ^lib(dcm|of|ijg|i2d|cmr)[A-Za-z0-9_]*\\.so.*$

Name:           primal-dcmtk
Version:        3.7.1
Release:        1%{?dist}
Summary:        DCMTK DICOM toolkit built for PRIMAL
License:        BSD-3-Clause
URL:            https://dicom.offis.de/dcmtk
Source0:        https://dicom.offis.de/download/dcmtk/dcmtk371/dcmtk-%{version}.tar.gz

BuildRequires:  gcc-c++
BuildRequires:  cmake
BuildRequires:  make
BuildRequires:  openssl-devel
BuildRequires:  libpng-devel
BuildRequires:  libtiff-devel
BuildRequires:  libxml2-devel
BuildRequires:  zlib-devel

%description
OFFIS DCMTK %{version}, installed in %{primal_root} for PRIMAL: the DICOM programs PRIMAL runs
(storescp, storescu, dcmsend, dcmdump, dcmodify, img2dcm and the rest) and the libraries prim_server
is linked with.  It doesn't conflict with a DCMTK package from the operating system.

%package devel
Summary:        Headers and link libraries for building against PRIMAL's DCMTK
Requires:       %{name}%{?_isa} = %{version}-%{release}

%description devel
Headers, link libraries, CMake and pkg-config files for building programs (such as prim_server)
against the DCMTK in %{primal_root}.

%prep
%autosetup -n dcmtk-%{version}

%build
mkdir -p build
cd build
cmake \
    -D CMAKE_BUILD_TYPE=Release \
    -D CMAKE_C_FLAGS="%{optflags}" \
    -D CMAKE_CXX_FLAGS="%{optflags}" \
    -D CMAKE_EXE_LINKER_FLAGS="%{build_ldflags}" \
    -D CMAKE_SHARED_LINKER_FLAGS="%{build_ldflags}" \
    -D CMAKE_CXX_STANDARD=20 \
    -D DCMTK_ENABLE_BUILTIN_OFICONV_DATA:BOOL=ON \
    -D DCMTK_ENABLE_PRIVATE_TAGS=ON \
    -D DCMTK_ENABLE_STL=ON \
    -D DCMTK_WITH_PNG=ON \
    -D DCMTK_WITH_TIFF=ON \
    -D DCMTK_WITH_XML=ON \
    -D DCMTK_WITH_OPENSSL=ON \
    -D DCMTK_WITH_ZLIB=ON \
    -D BUILD_SHARED_LIBS:BOOL=ON \
    -D CMAKE_INSTALL_PREFIX=%{primal_root} \
    -D CMAKE_INSTALL_LIBDIR=lib64 \
    -D CMAKE_INSTALL_RPATH=%{primal_root}/lib64 \
    ..
%make_build

%install
# The programs find the private libraries through the RPATH /opt/primal/lib64; EL10's rpath check
# calls any RPATH outside the system folders invalid (0x0002).
export QA_RPATHS=$(( 0x0002 ))
cd build
%make_install
# The .cfg folder is named for the version; prim_server and the web pages use this version-free link.
ln -s dcmtk-%{version} %{buildroot}%{primal_root}/etc/dcmtk

%files
%license COPYRIGHT
%dir %{primal_root}
%dir %{primal_root}/bin
%dir %{primal_root}/lib64
%dir %{primal_root}/etc
%dir %{primal_root}/share
%{primal_root}/bin/*
%{primal_root}/lib64/*.so.*
%dir %{primal_root}/etc/dcmtk-%{version}
%config(noreplace) %{primal_root}/etc/dcmtk-%{version}/*
%{primal_root}/etc/dcmtk
%{primal_root}/share/dcmtk-%{version}
%{primal_root}/share/doc
%{primal_root}/share/man

%files devel
%{primal_root}/include
%{primal_root}/lib64/*.so
%{primal_root}/lib64/cmake
%{primal_root}/lib64/pkgconfig

%changelog
* Thu Dec 03 2026 Will Yonker - 3.7.1-1
- DCMTK 3.7.1 in /opt/primal for PRIMAL.
