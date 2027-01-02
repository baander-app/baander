#!/usr/bin/env bash
# Checks the TV box packaging files and scripts without calling rpmbuild.
set -euo pipefail

script_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
packaging_dir=$(cd "$script_dir/.." && pwd)

fail() {
    echo "packaging check failed: $*" >&2
    exit 1
}

require_file() {
    local path="$1"
    [ -f "$path" ] || fail "missing file: ${path#"$packaging_dir"/}"
}

require_executable() {
    local path="$1"
    require_file "$path"
    [ -x "$path" ] || fail "not executable: ${path#"$packaging_dir"/}"
}

require_text() {
    local path="$1"
    local pattern="$2"
    grep -Fq -- "$pattern" "$path" || fail "${path#"$packaging_dir"/} lacks: $pattern"
}

require_file "$packaging_dir/baander-tv.spec"
require_executable "$packaging_dir/build-rpm.sh"
require_executable "$packaging_dir/bin/baander"
require_executable "$packaging_dir/bin/baander-qualify"
require_executable "$packaging_dir/libexec/baander-tv-session"
require_executable "$packaging_dir/libexec/baander-tv-client"
require_file "$packaging_dir/app.baander.desktop"
require_file "$packaging_dir/baander-tv-session.desktop"
require_file "$packaging_dir/icons/app.baander.svg"
require_file "$packaging_dir/box.conf"
require_file "$packaging_dir/sddm/10-baander-autologin.conf"
require_file "$packaging_dir/sysusers/baander-tv.conf"
require_file "$packaging_dir/tmpfiles/baander-tv.conf"
require_executable "$packaging_dir/systemd/baander-cec-configure"
require_file "$packaging_dir/systemd/baander-cec-adapter.service"
require_file "$packaging_dir/systemd/baander-cec-inputattach@.service"
require_file "$packaging_dir/udev/99-baander-cec.rules"
require_file "$packaging_dir/../src/app/input.conf"
require_file "$packaging_dir/../fonts/licenses/Geist-OFL.txt"
require_file "$packaging_dir/../fonts/licenses/Noto-OFL.txt"
require_file "$packaging_dir/../icons/Lucide-LICENSE.txt"
require_file "$packaging_dir/../../../packages/baander-client-core/third_party/qrcodegen/NOTICE.md"
require_file "$packaging_dir/../../../packages/baander-client-core/third_party/nlohmann/LICENSE.MIT"

bash -n "$packaging_dir/build-rpm.sh" || fail "build-rpm.sh syntax"
for script in \
    "$packaging_dir/bin/baander" \
    "$packaging_dir/bin/baander-qualify" \
    "$packaging_dir/libexec/baander-tv-session" \
    "$packaging_dir/libexec/baander-tv-client" \
    "$packaging_dir/systemd/baander-cec-configure"; do
    sh -n "$script" || fail "${script#"$packaging_dir"/} syntax"
done

# Desktop identity and session entry.
require_text "$packaging_dir/app.baander.desktop" "Type=Application"
require_text "$packaging_dir/app.baander.desktop" "Name=Bånder"
require_text "$packaging_dir/app.baander.desktop" "Exec=/usr/bin/baander %u"
require_text "$packaging_dir/app.baander.desktop" "MimeType=x-scheme-handler/baander;"
require_text "$packaging_dir/app.baander.desktop" "Icon=app.baander"
require_text "$packaging_dir/baander-tv-session.desktop" "Exec=/usr/libexec/baander-tv-session"
require_text "$packaging_dir/baander-tv-session.desktop" "Name=Bånder"
grep -Fq '<svg' "$packaging_dir/icons/app.baander.svg" || fail "icon is not SVG"

if command -v desktop-file-validate >/dev/null 2>&1; then
    desktop-file-validate "$packaging_dir/app.baander.desktop"
    desktop-file-validate "$packaging_dir/baander-tv-session.desktop"
fi

# Session launcher uses KWin Wayland with the client as its only session application and
# the crash-restart wrapper; it must not start a Plasma/desktop shell.
session_launcher="$packaging_dir/libexec/baander-tv-session"
require_text "$session_launcher" "/usr/bin/kwin_wayland"
require_text "$session_launcher" "--no-lockscreen"
require_text "$session_launcher" "--exit-with-session=/usr/libexec/baander-tv-client"
require_text "$session_launcher" "XDG_SESSION_DESKTOP=baander-tv"
require_text "$session_launcher" "KDE_FULL_SESSION=true"
require_text "$session_launcher" "BAANDER_TV_KIOSK=1"
if grep -Eq 'startplasma|plasmashell' "$session_launcher"; then
    fail "session launcher starts a Plasma desktop"
fi

client_wrapper="$packaging_dir/libexec/baander-tv-client"
require_text "$client_wrapper" "/usr/bin/baander"
require_text "$client_wrapper" "while :; do"
require_text "$client_wrapper" "sleep 2"

client_launcher="$packaging_dir/bin/baander"
require_text "$client_launcher" "LD_LIBRARY_PATH"
require_text "$client_launcher" "BAANDER_QT_MEDIA_ROOT"
require_text "$client_launcher" "BAANDER_QT_MEDIA_PATH"
require_text "$client_launcher" "exec /usr/libexec/baander-tv/baander"

# SDDM boots the baander user straight into the session and logs it back in after exit.
require_text "$packaging_dir/sddm/10-baander-autologin.conf" "[Autologin]"
require_text "$packaging_dir/sddm/10-baander-autologin.conf" "User=baander"
require_text "$packaging_dir/sddm/10-baander-autologin.conf" "Session=baander-tv-session.desktop"
require_text "$packaging_dir/sddm/10-baander-autologin.conf" "Relogin=true"

# box.conf must carry every key the client reads.
for key in server_url device_name refresh_rate_matching cec_device cec_physical_address; do
    grep -Eq "^[[:space:]]*${key}[[:space:]]*=[[:space:]]*[^[:space:]#]+" "$packaging_dir/box.conf" \
        || fail "box.conf lacks a value for $key"
done
grep -Eq '^server_url=https?://' "$packaging_dir/box.conf" || fail "box.conf server_url is not an HTTP URL"

require_text "$packaging_dir/sysusers/baander-tv.conf" "baander"
require_text "$packaging_dir/tmpfiles/baander-tv.conf" "/var/lib/baander"
require_text "$packaging_dir/tmpfiles/baander-tv.conf" "/var/lib/baander/.config/baander"
if grep -Fq "/etc/baander" "$packaging_dir/tmpfiles/baander-tv.conf"; then
    fail "tmpfiles still creates a system-wide box configuration directory"
fi
require_text "$packaging_dir/systemd/baander-cec-configure" "/var/lib/baander/.config/baander/box.conf"
require_text "$packaging_dir/systemd/baander-cec-adapter.service" "ExecStart=/usr/libexec/baander-cec-configure"
require_text "$packaging_dir/udev/99-baander-cec.rules" 'KERNEL=="cec[0-9]*"'
require_text "$packaging_dir/udev/99-baander-cec.rules" 'OWNER="baander"'

# Spec installs the client, media prefix, session pieces, config and CEC files.
spec="$packaging_dir/baander-tv.spec"
for text in \
    "%{_baander_app_binary}" \
    "%{_libdir}/baander/qt-media" \
    "%{_datadir}/applications/app.baander.desktop" \
    "%{_datadir}/wayland-sessions/baander-tv-session.desktop" \
    "%{_datadir}/icons/hicolor/scalable/apps/app.baander.svg" \
    "%{_datadir}/licenses/baander-tv/Geist-OFL.txt" \
    "%{_datadir}/licenses/baander-tv/Noto-OFL.txt" \
    "%{_datadir}/licenses/baander-tv/Lucide-LICENSE.txt" \
    "%{_datadir}/licenses/baander-tv/nlohmann-json-LICENSE.txt" \
    "%{_datadir}/licenses/baander-tv/qrcodegen-NOTICE.md" \
    "%{_datadir}/licenses/baander-tv" \
    "%{_sysconfdir}/sddm.conf.d/10-baander-autologin.conf" \
    "%{_localstatedir}/lib/baander/.config/baander/box.conf" \
    "%{_sysusersdir}/baander-tv.conf" \
    "%{_tmpfilesdir}/baander-tv.conf" \
    "%{_udevrulesdir}/99-baander-cec.rules" \
    "%{_unitdir}/baander-cec-adapter.service" \
    "%{_unitdir}/baander-cec-inputattach@.service" \
    "%{_libexecdir}/baander-cec-configure" \
    "%{_libexecdir}/baander-tv-session" \
    "%{_libexecdir}/baander-tv-client" \
    "%config(noreplace)" \
    "usermod -a -G tss baander" \
    "Requires:       gpm" \
    "Provides:       group(baander)" \
    "Provides:       user(baander)" \
    "%package -n baander-books" \
    "Requires:       %{name}%{?_isa} = %{version}-%{release}" \
    "Requires:       qt6-webengine-imports" \
    "%{_libdir}/baander/baander-book-view.so"; do
    require_text "$spec" "$text"
done
if ! grep -Fq '%attr(0664,root,baander) %{_localstatedir}/lib/baander/.config/baander/box.conf' "$spec"; then
    fail "box.conf is not writable by the baander group"
fi
if grep -Fq "/etc/baander" "$spec"; then
    fail "the TV box package still installs the box configuration under /etc"
fi
if sed '/^%package -n baander-books/,$d' "$spec" | grep -Eqi '^(Requires|Recommends):.*web(engine|channel)'; then
    fail "the TV box package must not require Qt WebEngine"
fi
require_text "$packaging_dir/build-rpm.sh" "--media-prefix"
require_text "$packaging_dir/build-rpm.sh" "rpmbuild -bb"
require_text "$packaging_dir/build-rpm.sh" "__requires_exclude"
require_text "$packaging_dir/build-rpm.sh" "GPL/non-free"
require_text "$spec" "License:        Apache-2.0 AND LGPL-2.1-or-later"
if grep -Fq 'AND GPL-2.0-or-later' "$spec"; then
    fail "the Qt box package must not declare GPL media"
fi

# Native desktop packaging for macOS and Windows.
require_file "$packaging_dir/../icons/app.baander.svg"
require_file "$packaging_dir/../icons/app.baander.ico"
require_file "$packaging_dir/../icons/app.baander.icns"
[ -s "$packaging_dir/../icons/app.baander.ico" ] || fail "empty ICO icon"
[ -s "$packaging_dir/../icons/app.baander.icns" ] || fail "empty ICNS icon"
[ "$(head -c 4 "$packaging_dir/../icons/app.baander.icns")" = "icns" ] || fail "ICNS icon has no icns magic"
require_file "$packaging_dir/../src/app/Info.plist.in"
require_file "$packaging_dir/../src/app/baander.rc.in"
require_executable "$packaging_dir/build-macos.sh"
require_file "$packaging_dir/build-windows.ps1"
require_file "$packaging_dir/windows/installer.iss.in"
require_executable "$packaging_dir/check-start-macos.sh"
require_file "$packaging_dir/check-start-windows.ps1"
bash -n "$packaging_dir/build-macos.sh" || fail "build-macos.sh syntax"
bash -n "$packaging_dir/check-start-macos.sh" || fail "check-start-macos.sh syntax"

# CMake bundle metadata, Windows GUI subsystem and resource files, and CLI output.
app_cmake="$packaging_dir/../src/app/CMakeLists.txt"
for text in \
    "MACOSX_BUNDLE TRUE" \
    "MACOSX_BUNDLE_GUI_IDENTIFIER \"app.baander\"" \
    "MACOSX_BUNDLE_ICON_FILE \"app.baander.icns\"" \
    "MACOSX_BUNDLE_INFO_PLIST" \
    "Info.plist.in" \
    "WIN32_EXECUTABLE TRUE" \
    "baander.rc.in" \
    "app.baander.ico" \
    "BAANDER_QT_VERSION"; do
    require_text "$app_cmake" "$text"
done
plist="$packaging_dir/../src/app/Info.plist.in"
for text in \
    "CFBundleIdentifier" \
    "CFBundleIconFile" \
    "CFBundleURLSchemes" \
    "CFBundleShortVersionString" \
    "LSMinimumSystemVersion" \
    "LSApplicationCategoryType" \
    "NSHighResolutionCapable"; do
    require_text "$plist" "$text"
done
rc_template="$packaging_dir/../src/app/baander.rc.in"
for text in \
    "VERSIONINFO" \
    "ICON \"@BAANDER_APP_ICON@\"" \
    "FILEVERSION" \
    "StringFileInfo" \
    "Bånder"; do
    require_text "$rc_template" "$text"
done
main_source="$packaging_dir/../src/app/main.cpp"
for text in \
    "AttachConsole(ATTACH_PARENT_PROCESS)" \
    "CONOUT\$" \
    "\"--help\"" \
    "\"--version\"" \
    "BAANDER_QT_VERSION" \
    "app.baander.ico"; do
    require_text "$main_source" "$text"
done

# macOS DMG builder: app bundle, Qt deployment, media rpaths, licenses and signing.
macos_script="$packaging_dir/build-macos.sh"
for text in \
    "macdeployqt" \
    "install_name_tool" \
    "otool -L" \
    "@rpath" \
    "LSMinimumSystemVersion" \
    "libraries.txt" \
    "hdiutil create" \
    "ditto" \
    "codesign" \
    "notarytool" \
    "stapler" \
    "Geist-OFL.txt" \
    "Noto-OFL.txt" \
    "Lucide-LICENSE.txt" \
    "nlohmann-json-LICENSE.txt" \
    "qrcodegen-NOTICE.md" \
    "qt-media-provenance.txt" \
    "--sign-identity" \
    "--notary-profile" \
    "baander-book-view.dylib" \
    "QtWebEngineProcess.entitlements" \
    "libmpv" \
    "provenance.txt"; do
    require_text "$macos_script" "$text"
done

# Windows portable ZIP and optional Inno Setup installer.
windows_script="$packaging_dir/build-windows.ps1"
for text in \
    "windeployqt" \
    "--compiler-runtime" \
    "Compress-Archive" \
    "objdump.exe" \
    "libraries.txt" \
    "ISCC" \
    "libmpv" \
    "qt-media-provenance.txt" \
    "Geist-OFL.txt" \
    "Noto-OFL.txt" \
    "Lucide-LICENSE.txt" \
    "nlohmann-json-LICENSE.txt" \
    "qrcodegen-NOTICE.md" \
    "[switch]\$Installer" \
    "[string]\$Version" \
    "[string]\$Windeployqt" \
    "baander-book-view.dll" \
    "QtWebEngineProcess.exe" \
    "installer.iss.in"; do
    require_text "$windows_script" "$text"
done
iss_template="$packaging_dir/windows/installer.iss.in"
for text in \
    "AppId=" \
    "PrivilegesRequired=lowest" \
    "LicenseFile=" \
    "SetupIconFile=" \
    "@APP_VERSION@" \
    "@NUMERIC_VERSION@" \
    "@STAGE_DIR@" \
    "@ARCH@" \
    "Software\\Classes\\baander\\shell\\open\\command" \
    "baander.exe"; do
    require_text "$iss_template" "$text"
done

# Package workflow: triggers, jobs, shared media caches, the start of the finished packages, assets and prerelease.
workflow="$packaging_dir/../../../.github/workflows/qt-packages.yaml"
require_file "$workflow"
for text in \
    "tags:" \
    "'v*'" \
    "workflow_dispatch:" \
    "tag:" \
    "build-linux-rpm:" \
    "desktop:" \
    "publish-release:" \
    "SHA256SUMS.txt" \
    "--prerelease" \
    "gh release" \
    "qt-media-ffmpeg-\${{ hashFiles(" \
    "qt-media-\${{ matrix.target }}-" \
    "build-rpm.sh" \
    "build-macos.sh" \
    "build-windows.ps1" \
    "check-start-macos.sh" \
    "check-start-windows.ps1" \
    "docker/ffmpeg/qt-media-check.sh" \
    "check-api-routes.mjs"; do
    require_text "$workflow" "$text"
done
# Each platform brings the browser view for books, and a build without it has to fail.
[ "$(grep -c -- "-DBAANDER_QT_REQUIRE_BOOKS=ON" "$workflow")" -eq 2 ] || fail "a release build does not require the browser view for books"
# The client names the package with the view by its version, and takes no view of another one.
[ "$(grep -c -- '-DBAANDER_QT_VERSION="$VERSION"' "$workflow")" -eq 2 ] || fail "a release build does not get the version of the release"

# ffmpeg.yaml saves the Linux media prefix under the key that ci.yaml and qt-packages.yaml restore.
workflows=$(dirname "$workflow")
media_keys=$(grep -ho "qt-media-ffmpeg-\${{ hashFiles([^}]*}}" "$workflows/ffmpeg.yaml" "$workflows/ci.yaml" "$workflow" | sort -u)
[ "$(wc -l <<< "$media_keys")" -eq 1 ] || fail "the workflows name different keys for the media prefix: $media_keys"
for name in ffmpeg.yaml ci.yaml; do
    require_text "$workflows/$name" "$media_keys"
done

echo "packaging check passed"
