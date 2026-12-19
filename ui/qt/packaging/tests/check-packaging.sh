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
require_text "$packaging_dir/app.baander.desktop" "Exec=/usr/bin/baander"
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
require_text "$packaging_dir/tmpfiles/baander-tv.conf" "/etc/baander"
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
    "%{_datadir}/licenses/baander-tv" \
    "%{_sysconfdir}/sddm.conf.d/10-baander-autologin.conf" \
    "%{_sysconfdir}/baander/box.conf" \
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
    "Provides:       user(baander)"; do
    require_text "$spec" "$text"
done
if ! grep -Fq '%attr(0664,root,baander) %{_sysconfdir}/baander/box.conf' "$spec"; then
    fail "box.conf is not writable by the baander group"
fi
require_text "$packaging_dir/build-rpm.sh" "--media-prefix"
require_text "$packaging_dir/build-rpm.sh" "rpmbuild -bb"
require_text "$packaging_dir/build-rpm.sh" "__requires_exclude"
require_text "$packaging_dir/build-rpm.sh" "GPL/non-free"
require_text "$spec" "License:        Apache-2.0 AND LGPL-2.1-or-later"
if grep -Fq 'AND GPL-2.0-or-later' "$spec"; then
    fail "the Qt box package must not declare GPL media"
fi

echo "packaging check passed"
