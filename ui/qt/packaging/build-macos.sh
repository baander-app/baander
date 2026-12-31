#!/usr/bin/env bash
# Builds a signed (and optionally notarized) macOS DMG from an existing client build
# and an existing native media prefix.
set -euo pipefail

script_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
repo_root=$(cd "$script_dir/../../.." && pwd)

usage() {
    cat <<'USAGE'
Usage: build-macos.sh --media-prefix DIR [options]

Builds a Bånder.app from an existing macOS CMake build and media prefix, deploys
the Qt runtime with macdeployqt, normalizes the bundled media dylib install names
and rpaths, adds the license texts and writes a DMG into --output-dir.

Options:
  --build-dir DIR        Existing client CMake build directory (default: ui/qt/build)
  --app PATH             Existing baander.app (or binary inside it); overrides --build-dir
  --media-prefix DIR     Existing native FFmpeg and libmpv prefix (required)
  --output-dir DIR       Where the finished DMG is written (default: ui/qt/build/release)
  --version VERSION      Application version (default: BAANDER_VERSION or 0.1.0)
  --sign-identity NAME   Developer ID Application identity; defaults to BAANDER_MACOS_IDENTITY
  --notary-profile NAME  notarytool keychain profile; defaults to BAANDER_NOTARY_PROFILE
  -h, --help             Show this help
USAGE
}

fail() {
    echo "build-macos.sh: $*" >&2
    exit 1
}

require_tool() {
    command -v "$1" >/dev/null 2>&1 || fail "required tool not found: $1"
}

build_dir="$repo_root/ui/qt/build"
app_input=""
media_prefix="${BAANDER_QT_MEDIA_PREFIX:-}"
output_dir="$repo_root/ui/qt/build/release"
version="${BAANDER_VERSION:-0.1.0}"
sign_identity="${BAANDER_MACOS_IDENTITY:-}"
notary_profile="${BAANDER_NOTARY_PROFILE:-}"

while [ "$#" -gt 0 ]; do
    case "$1" in
        --build-dir)
            build_dir="${2:-}"
            shift 2
            ;;
        --app)
            app_input="${2:-}"
            shift 2
            ;;
        --media-prefix)
            media_prefix="${2:-}"
            shift 2
            ;;
        --output-dir)
            output_dir="${2:-}"
            shift 2
            ;;
        --version)
            version="${2:-}"
            shift 2
            ;;
        --sign-identity)
            sign_identity="${2:-}"
            shift 2
            ;;
        --notary-profile)
            notary_profile="${2:-}"
            shift 2
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            echo "unknown argument: $1" >&2
            usage >&2
            exit 2
            ;;
    esac
done

[ "$(uname -s)" = "Darwin" ] || fail "build-macos.sh must run on macOS"
printf '%s\n' "$version" | grep -Eq '^[0-9][A-Za-z0-9._+~-]*$' || fail "invalid version: $version"
if [ -z "$media_prefix" ]; then
    fail "--media-prefix is required"
fi
[ -d "$media_prefix" ] || fail "media prefix $media_prefix is not a directory"
media_prefix=$(cd "$media_prefix" && pwd)
if [ -n "$notary_profile" ] && [ -z "$sign_identity" ]; then
    fail "--notary-profile requires --sign-identity"
fi

media_lib_dir=""
for candidate in "$media_prefix/lib" "$media_prefix/lib64"; do
    if [ -d "$candidate" ]; then
        media_lib_dir="$candidate"
        break
    fi
done
[ -n "$media_lib_dir" ] || fail "no lib directory under $media_prefix"
if ! find "$media_lib_dir" -maxdepth 1 \( -type f -o -type l \) -name 'libmpv*.dylib' \
    -print -quit | grep -q .; then
    fail "no libmpv*.dylib found under $media_prefix/lib or $media_prefix/lib64"
fi

provenance="$media_prefix/share/baander-qt-media/provenance.txt"
[ -f "$provenance" ] || fail "missing media prefix provenance $provenance"
if ! grep -Eqi 'lgpl' "$provenance" || ! grep -Eqi 'apache' "$provenance"; then
    fail "media prefix provenance does not record LGPL/Apache-2.0 terms"
fi
if grep -Eq -- '--enable-(gpl|nonfree)|--enable-libfdk-aac|libfdk_aac' "$provenance"; then
    fail "refusing a media prefix with GPL/non-free FFmpeg provenance"
fi

app_source=""
if [ -n "$app_input" ]; then
    candidate=$(cd "$(dirname "$app_input")" 2>/dev/null && pwd)/$(basename "$app_input")
    if [ -d "$candidate" ] && [ "${candidate%.app}" != "$candidate" ]; then
        app_source="$candidate"
    else
        parent=$(dirname "$candidate")
        while [ "$parent" != "/" ] && [ "$parent" != "." ]; do
            if [ -d "$parent" ] && [ "${parent%.app}" != "$parent" ]; then
                app_source="$parent"
                break
            fi
            parent=$(dirname "$parent")
        done
    fi
    [ -n "$app_source" ] || fail "--app must name a .app bundle or a binary inside one"
else
    [ -d "$build_dir" ] || fail "build directory $build_dir does not exist"
    for candidate in \
        "$build_dir/src/app/baander.app" \
        "$build_dir/src/app/Release/baander.app" \
        "$build_dir/bin/baander.app" \
        "$build_dir/Release/src/app/baander.app"; do
        if [ -d "$candidate" ]; then
            app_source="$candidate"
            break
        fi
    done
    if [ -z "$app_source" ]; then
        app_source=$(find "$build_dir" -maxdepth 6 -type d -name '*.app' -print -quit 2>/dev/null || true)
    fi
    [ -n "$app_source" ] || fail "no .app bundle found under $build_dir; pass --app"
fi
[ -d "$app_source/Contents/MacOS" ] || fail "$app_source is not a macOS application bundle"

macdeployqt_tool="${MACDEPLOYQT:-}"
if [ -z "$macdeployqt_tool" ]; then
    macdeployqt_tool=$(command -v macdeployqt 2>/dev/null || true)
fi
[ -n "$macdeployqt_tool" ] && [ -x "$macdeployqt_tool" ] || fail "macdeployqt not found; set MACDEPLOYQT"
for tool in codesign otool install_name_tool hdiutil ditto; do
    require_tool "$tool"
done

output_dir=$(mkdir -p "$output_dir" && cd "$output_dir" && pwd)
arch=$(uname -m)
work_dir=$(mktemp -d "${TMPDIR:-/tmp}/baander-macos.XXXXXX")
cleanup() {
    rm -rf "$work_dir"
}
trap cleanup EXIT

app="$work_dir/Bånder.app"
ditto "$app_source" "$app"

# The browser view for books stands beside the bundle in a build. The app loads it with the first book.
book_source="$(dirname "$app_source")/baander-book-view.dylib"
[ -f "$book_source" ] || fail "no browser view for books at $book_source; build the target book_view_module"
book_module="$app/Contents/PlugIns/baander/baander-book-view.dylib"
mkdir -p "$(dirname "$book_module")"
ditto "$book_source" "$book_module"

# Deploy the linked Qt frameworks, plugins and QML runtime into the bundle, with Qt WebEngine for the view of books.
"$macdeployqt_tool" "$app" -always-overwrite -executable="$book_module" \
    -qmldir="$repo_root/ui/qt/qml" -qmldir="$repo_root/ui/qt/src/books"

web_engine="$app/Contents/Frameworks/QtWebEngineCore.framework"
web_process=$(find "$web_engine" -type d -name 'QtWebEngineProcess.app' -print -quit 2>/dev/null || true)
[ -n "$web_process" ] || fail "macdeployqt did not copy QtWebEngineProcess"
web_entitlements="$web_process/Contents/Resources/QtWebEngineProcess.entitlements"
[ -f "$web_entitlements" ] || fail "QtWebEngineProcess has no entitlements at $web_entitlements"

qt_frameworks="$app/Contents/Frameworks"
media_dest="$qt_frameworks/qt-media/lib"
mkdir -p "$media_dest"
while IFS= read -r library; do
    cp -pR "$library" "$media_dest/"
done < <(find "$media_lib_dir" -maxdepth 1 \( -type f -o -type l \) -name '*.dylib*' -print)

if ! find "$media_dest" -maxdepth 1 \( -type f -o -type l \) -name 'libmpv*.dylib' \
    -print -quit | grep -q .; then
    fail "media deployment did not copy libmpv"
fi

current_rpaths() {
    otool -l "$1" 2>/dev/null | awk '
        $1 == "cmd" && $2 == "LC_RPATH" { inrp = 1; next }
        inrp && $1 == "path" { print $2; inrp = 0 }
    '
}

add_rpath_if_missing() {
    local target="$1"
    local rpath="$2"
    if ! current_rpaths "$target" | grep -Fxq "$rpath"; then
        install_name_tool -add_rpath "$rpath" "$target"
    fi
}

remove_build_rpaths() {
    local target="$1"
    local rpath
    while IFS= read -r rpath; do
        [ -n "$rpath" ] || continue
        case "$rpath" in
            "$media_prefix"/*|"$build_dir"/*|"$app_source"/*)
                install_name_tool -delete_rpath "$rpath" "$target" 2>/dev/null || true
                ;;
        esac
    done < <(current_rpaths "$target")
}

rewrite_media_dependencies() {
    local target="$1"
    local dep name
    while IFS= read -r dep; do
        [ -n "$dep" ] || continue
        name=$(basename "$dep")
        case "$dep" in
            @*)
                ;;
            "$media_prefix"/*)
                if [ -e "$media_dest/$name" ] || [ -L "$media_dest/$name" ]; then
                    install_name_tool -change "$dep" "@rpath/$name" "$target"
                fi
                ;;
            /*)
                if [ -e "$media_dest/$name" ] || [ -L "$media_dest/$name" ]; then
                    install_name_tool -change "$dep" "@rpath/$name" "$target"
                fi
                ;;
        esac
    done < <(otool -L "$target" | tail -n +2 | awk '{print $1}')
}

while IFS= read -r dylib; do
    name=$(basename "$dylib")
    install_name_tool -id "@rpath/$name" "$dylib"
    rewrite_media_dependencies "$dylib"
    add_rpath_if_missing "$dylib" "@loader_path"
    remove_build_rpaths "$dylib"
done < <(find "$media_dest" -maxdepth 1 -type f -name '*.dylib' -print)

app_executable="$app/Contents/MacOS/baander"
if [ ! -f "$app_executable" ]; then
    app_executable=$(find "$app/Contents/MacOS" -maxdepth 1 -type f -print -quit)
fi
[ -n "$app_executable" ] && [ -f "$app_executable" ] || fail "no executable inside $app/Contents/MacOS"
rewrite_media_dependencies "$app_executable"
add_rpath_if_missing "$app_executable" "@executable_path/../Frameworks/qt-media/lib"
add_rpath_if_missing "$app_executable" "@executable_path/../Frameworks"
remove_build_rpaths "$app_executable"
add_rpath_if_missing "$book_module" "@executable_path/../Frameworks"
remove_build_rpaths "$book_module"

if otool -L "$app_executable" | grep -Fq "$media_prefix"; then
    fail "the app executable still references the build media prefix"
fi
if otool -l "$app_executable" | grep -Fq "$media_prefix"; then
    fail "the app executable still carries the build media rpath"
fi

numeric_version=$(printf '%s\n' "$version" | sed -E 's/^([0-9]+\.[0-9]+\.[0-9]+).*/\1/')
if [ -x /usr/libexec/PlistBuddy ]; then
    /usr/libexec/PlistBuddy -c "Set :CFBundleShortVersionString $numeric_version" "$app/Contents/Info.plist" >/dev/null 2>&1 || true
    /usr/libexec/PlistBuddy -c "Set :CFBundleVersion $numeric_version" "$app/Contents/Info.plist" >/dev/null 2>&1 || true
fi

licenses_dir="$app/Contents/Resources/licenses"
mkdir -p "$licenses_dir"
cp "$repo_root/LICENSE.md" "$licenses_dir/LICENSE.md"
cp "$repo_root/ui/qt/fonts/licenses/Geist-OFL.txt" "$licenses_dir/Geist-OFL.txt"
cp "$repo_root/ui/qt/fonts/licenses/Noto-OFL.txt" "$licenses_dir/Noto-OFL.txt"
cp "$repo_root/ui/qt/icons/Lucide-LICENSE.txt" "$licenses_dir/Lucide-LICENSE.txt"
cp "$repo_root/packages/baander-client-core/third_party/nlohmann/LICENSE.MIT" "$licenses_dir/nlohmann-json-LICENSE.txt"
cp "$repo_root/packages/baander-client-core/third_party/qrcodegen/NOTICE.md" "$licenses_dir/qrcodegen-NOTICE.md"
cp "$provenance" "$licenses_dir/qt-media-provenance.txt"

sign_options=(--force)
if [ -n "$sign_identity" ]; then
    sign_options+=(--options runtime --timestamp --sign "$sign_identity")
else
    echo "build-macos.sh: no signing identity; using an ad-hoc signature" >&2
    sign_options+=(--sign -)
fi
codesign "${sign_options[@]}" --deep "$app"
# The process of the browser view makes code at run time, which the hardened runtime allows with Qt's entitlements alone. The
# signatures around it count its own, so they follow from the inside out.
codesign "${sign_options[@]}" --entitlements "$web_entitlements" "$web_process"
codesign "${sign_options[@]}" "$web_engine"
codesign "${sign_options[@]}" "$app"
codesign --verify --deep --strict "$app"

dmg="$output_dir/baander-${version}-macos-${arch}.dmg"
stage_dir="$work_dir/dmg"
mkdir -p "$stage_dir"
ditto "$app" "$stage_dir/Bånder.app"
ln -s /Applications "$stage_dir/Applications"
rm -f "$dmg"
hdiutil create -volname "Bånder" -srcfolder "$stage_dir" -ov -format UDZO "$dmg"
if [ -n "$sign_identity" ]; then
    codesign --force --timestamp --sign "$sign_identity" "$dmg"
fi
if [ -n "$notary_profile" ]; then
    xcrun notarytool submit "$dmg" --keychain-profile "$notary_profile" --wait
    xcrun stapler staple "$dmg"
fi

echo "Built $dmg"
