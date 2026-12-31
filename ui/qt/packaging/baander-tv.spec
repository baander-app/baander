%{!?baander_version:%global baander_version 0.1.0}
%{!?_baander_packaging_dir:%global _baander_packaging_dir .}
%{!?_baander_input_conf:%global _baander_input_conf %{_baander_packaging_dir}/../src/app/input.conf}
%{!?_baander_qualify_binary:%global _baander_qualify_binary %{nil}}
%if "%{_baander_qualify_binary}" != ""
%global _baander_with_qualify 1
%else
%global _baander_with_qualify 0
%endif
%{!?_baander_book_module:%global _baander_book_module %{nil}}
%if "%{_baander_book_module}" != ""
%global _baander_with_books 1
%else
%global _baander_with_books 0
%endif

# The bundled libmpv and FFmpeg libraries live in the package's private directory and
# satisfy their own NEEDED entries through their $ORIGIN rpaths. Do not turn them into
# system soname requires or provides.
%global __provides_exclude_from ^%{_libdir}/baander/qt-media/.*$
%{!?__requires_exclude:%global __requires_exclude ^(libmpv|libav(codec|device|filter|format|util)|libsw(resample|scale))[.]so.*}

Name:           baander-tv
Version:        %{baander_version}
Release:        1%{?dist}
Summary:        Bånder TV box client and single-app session
License:        Apache-2.0 AND LGPL-2.1-or-later AND OFL-1.1 AND ISC AND MIT
URL:            https://baander.app
ExclusiveArch:  x86_64

# The client binary, media prefix and optional qualification binary are supplied as
# existing build artifacts through rpmbuild --define macros by build-rpm.sh.
Provides:       group(baander)
Provides:       user(baander)
Requires(pre):  shadow
Requires:       kwin6
Requires:       libkscreen6-plugin
Requires:       sddm
Requires:       dbus-1-daemon
Requires:       v4l-utils
Requires:       gpm
Requires:       system-user-tss
Requires:       libvulkan1
Recommends:     intel-media-driver
Recommends:     Mesa-dri

%description
The Bånder client for a living-room TV box, its bundled FFmpeg and libmpv libraries,
a KWin Wayland single-app session with no desktop shell, an SDDM autologin drop-in,
the HDMI-CEC adapter units and the box configuration file.

Install this package on an openSUSE Tumbleweed TV box and set server_url in
/var/lib/baander/.config/baander/box.conf before the first boot into the Bånder session.

%if %{_baander_with_books}
%package -n baander-books
Summary:        Reads EPUB books in the Bånder client
License:        Apache-2.0
Requires:       %{name}%{?_isa} = %{version}-%{release}
Requires:       qt6-webengine-imports
Requires:       qt6-webchannel-imports

%description -n baander-books
The browser view that shows books in the desktop mode of the Bånder client. It needs Qt WebEngine, which a TV box can do
without, so it is a package of its own.
%endif

%prep

%build

%install
install -Dpm0755 %{_baander_app_binary} %{buildroot}%{_libexecdir}/baander-tv/baander
install -Dpm0755 %{_baander_packaging_dir}/bin/baander %{buildroot}%{_bindir}/baander
install -Dpm0755 %{_baander_packaging_dir}/libexec/baander-tv-session %{buildroot}%{_libexecdir}/baander-tv-session
install -Dpm0755 %{_baander_packaging_dir}/libexec/baander-tv-client %{buildroot}%{_libexecdir}/baander-tv-client
install -Dpm0644 %{_baander_input_conf} %{buildroot}%{_datadir}/baander-tv/input.conf
install -Dpm0644 %{_baander_packaging_dir}/../fonts/licenses/Geist-OFL.txt %{buildroot}%{_datadir}/licenses/baander-tv/Geist-OFL.txt
install -Dpm0644 %{_baander_packaging_dir}/../fonts/licenses/Noto-OFL.txt %{buildroot}%{_datadir}/licenses/baander-tv/Noto-OFL.txt
install -Dpm0644 %{_baander_packaging_dir}/../icons/Lucide-LICENSE.txt %{buildroot}%{_datadir}/licenses/baander-tv/Lucide-LICENSE.txt
install -Dpm0644 %{_baander_packaging_dir}/../../../packages/baander-client-core/third_party/nlohmann/LICENSE.MIT %{buildroot}%{_datadir}/licenses/baander-tv/nlohmann-json-LICENSE.txt
install -Dpm0644 %{_baander_packaging_dir}/../../../packages/baander-client-core/third_party/qrcodegen/NOTICE.md %{buildroot}%{_datadir}/licenses/baander-tv/qrcodegen-NOTICE.md

install -Dpm0644 %{_baander_packaging_dir}/app.baander.desktop %{buildroot}%{_datadir}/applications/app.baander.desktop
install -Dpm0644 %{_baander_packaging_dir}/icons/app.baander.svg %{buildroot}%{_datadir}/icons/hicolor/scalable/apps/app.baander.svg
install -Dpm0644 %{_baander_packaging_dir}/baander-tv-session.desktop %{buildroot}%{_datadir}/wayland-sessions/baander-tv-session.desktop
install -Dpm0644 %{_baander_packaging_dir}/sddm/10-baander-autologin.conf %{buildroot}%{_sysconfdir}/sddm.conf.d/10-baander-autologin.conf
install -d -m 0700 %{buildroot}%{_localstatedir}/lib/baander
install -d -m 0700 %{buildroot}%{_localstatedir}/lib/baander/.config
install -d -m 0700 %{buildroot}%{_localstatedir}/lib/baander/.config/baander
install -Dpm0644 %{_baander_packaging_dir}/box.conf %{buildroot}%{_localstatedir}/lib/baander/.config/baander/box.conf
install -Dpm0644 %{_baander_packaging_dir}/sysusers/baander-tv.conf %{buildroot}%{_sysusersdir}/baander-tv.conf
install -Dpm0644 %{_baander_packaging_dir}/tmpfiles/baander-tv.conf %{buildroot}%{_tmpfilesdir}/baander-tv.conf

install -Dpm0644 %{_baander_packaging_dir}/udev/99-baander-cec.rules %{buildroot}%{_udevrulesdir}/99-baander-cec.rules
install -Dpm0644 %{_baander_packaging_dir}/systemd/baander-cec-adapter.service %{buildroot}%{_unitdir}/baander-cec-adapter.service
install -Dpm0644 %{_baander_packaging_dir}/systemd/baander-cec-inputattach@.service %{buildroot}%{_unitdir}/baander-cec-inputattach@.service
install -Dpm0755 %{_baander_packaging_dir}/systemd/baander-cec-configure %{buildroot}%{_libexecdir}/baander-cec-configure

install -d %{buildroot}%{_libdir}/baander/qt-media
cp -a %{_baander_media_prefix}/. %{buildroot}%{_libdir}/baander/qt-media/
find %{buildroot}%{_libdir}/baander/qt-media -type d -exec chmod 0755 {} +
find %{buildroot}%{_libdir}/baander/qt-media -type f -exec chmod u+rw,go+r,go-w {} +

%if %{_baander_with_books}
install -Dpm0755 %{_baander_book_module} %{buildroot}%{_libdir}/baander/baander-book-view.so
%endif

%if %{_baander_with_qualify}
install -Dpm0755 %{_baander_qualify_binary} %{buildroot}%{_libexecdir}/baander-tv/baander-qualify
install -Dpm0755 %{_baander_packaging_dir}/bin/baander-qualify %{buildroot}%{_bindir}/baander-qualify
%endif

%pre
getent group baander >/dev/null 2>&1 || groupadd -r baander
getent passwd baander >/dev/null 2>&1 || useradd -r -g baander -d /var/lib/baander -s /bin/bash -c "Bånder TV box" baander

%post
systemd-sysusers %{_sysusersdir}/baander-tv.conf >/dev/null 2>&1 || :
if ! getent group tss >/dev/null 2>&1; then
    systemd-sysusers >/dev/null 2>&1 || :
fi
if getent group tss >/dev/null 2>&1; then
    usermod -a -G tss baander >/dev/null 2>&1 || :
fi
systemd-tmpfiles --create %{_tmpfilesdir}/baander-tv.conf >/dev/null 2>&1 || :
udevadm control --reload-rules >/dev/null 2>&1 || :
systemctl daemon-reload >/dev/null 2>&1 || :

%postun
udevadm control --reload-rules >/dev/null 2>&1 || :
systemctl daemon-reload >/dev/null 2>&1 || :

%files
%defattr(-,root,root,-)

%{_bindir}/baander
%if %{_baander_with_qualify}
%{_bindir}/baander-qualify
%endif
%dir %{_libexecdir}/baander-tv
%{_libexecdir}/baander-tv/baander
%if %{_baander_with_qualify}
%{_libexecdir}/baander-tv/baander-qualify
%endif
%{_libexecdir}/baander-tv-session
%{_libexecdir}/baander-tv-client
%{_libexecdir}/baander-cec-configure
%{_datadir}/baander-tv/input.conf
%{_datadir}/licenses/baander-tv
%{_datadir}/applications/app.baander.desktop
%{_datadir}/icons/hicolor/scalable/apps/app.baander.svg
%{_datadir}/wayland-sessions/baander-tv-session.desktop
%dir %{_libdir}/baander
%{_libdir}/baander/qt-media

%dir %attr(0700,baander,baander) %{_localstatedir}/lib/baander
%dir %attr(0700,baander,baander) %{_localstatedir}/lib/baander/.config
%dir %attr(0700,baander,baander) %{_localstatedir}/lib/baander/.config/baander
%config(noreplace) %attr(0664,root,baander) %{_localstatedir}/lib/baander/.config/baander/box.conf
%config(noreplace) %{_sysconfdir}/sddm.conf.d/10-baander-autologin.conf
%config(noreplace) %{_sysusersdir}/baander-tv.conf
%config(noreplace) %{_tmpfilesdir}/baander-tv.conf
%config(noreplace) %{_udevrulesdir}/99-baander-cec.rules
%{_unitdir}/baander-cec-adapter.service
%{_unitdir}/baander-cec-inputattach@.service

%if %{_baander_with_books}
%files -n baander-books
%{_libdir}/baander/baander-book-view.so
%endif
