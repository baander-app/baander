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
the Qt runtime, the media libraries and what they need with macdeployqt, checks that
the bundle refers to nothing outside of itself and the system, adds the license texts
and writes a DMG into --output-dir.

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
for tool in codesign otool install_name_tool lipo hdiutil ditto file realpath; do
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

# The libraries that the programs link go into Contents/Frameworks, whoever made them: Qt with its plugins and QML modules,
# Qt WebEngine for the view of books, the media libraries and those that come from Homebrew or MacPorts.
"$macdeployqt_tool" "$app" -always-overwrite -executable="$book_module" -libpath="$media_lib_dir" \
    -qmldir="$repo_root/ui/qt/qml" -qmldir="$repo_root/ui/qt/src/books"

# macdeployqt takes along every plugin of the modules that Qt WebEngine links. The app has no database and no position, and
# some of these want libraries that only a server for databases brings.
rm -rf "$app/Contents/PlugIns/sqldrivers" "$app/Contents/PlugIns/position"

web_engine="$app/Contents/Frameworks/QtWebEngineCore.framework"
web_process=$(find "$web_engine" -type d -name 'QtWebEngineProcess.app' -print -quit 2>/dev/null || true)
[ -n "$web_process" ] || fail "macdeployqt did not copy QtWebEngineProcess"
web_entitlements="$web_process/Contents/Resources/QtWebEngineProcess.entitlements"
[ -f "$web_entitlements" ] || fail "QtWebEngineProcess has no entitlements at $web_entitlements"

frameworks="$app/Contents/Frameworks"
find "$frameworks" -maxdepth 1 -type f -name 'libmpv*.dylib' -print -quit | grep -q . \
    || fail "media deployment did not copy libmpv"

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

# What a program or library loads at its start.
dependencies_of() {
    otool -L "$1" | awk '/^\t/ { sub(/ \(compat.*/, ""); sub(/^\t/, ""); print }'
}

# Qt's libraries hold the code for both kinds of Mac, and a package is for one.
keep_own_architecture() {
    local target="$1"
    case "$(lipo -archs "$target")" in
        "$arch"|"$arch ") ;;
        *"$arch"*)
            lipo "$target" -thin "$arch" -output "$work_dir/thin"
            # In place, so that the file keeps its permissions.
            cat "$work_dir/thin" > "$target"
            rm "$work_dir/thin"
            ;;
        *) fail "$target has no code for $arch" ;;
    esac
}

# The name under which a library of the media prefix is loaded, for any of its names.
media_library_name() {
    local original="$media_lib_dir/$1"
    [ -e "$original" ] || return 1
    basename "$(otool -D "$original" | tail -1)"
}

# macdeployqt leads the program to its libraries through the name of the bundle, which a user may change, and to the media
# libraries by another name than they use among themselves, so that two copies of FFmpeg would be in one process.
name_dependencies() {
    local target="$1"
    local dependency wanted
    while IFS= read -r dependency; do
        case "$dependency" in
            *QtWebEngineProcess.app/*) continue ;;
            @loader_path/*.app/Contents/Frameworks/*) wanted="${dependency##*.app/Contents/Frameworks/}" ;;
            @rpath/*.dylib) wanted="${dependency#@rpath/}" ;;
            *) continue ;;
        esac
        wanted="@rpath/$(media_library_name "$wanted" || printf '%s' "$wanted")"
        [ "$dependency" = "$wanted" ] || install_name_tool -change "$dependency" "$wanted" "$target"
    done < <(dependencies_of "$target")
}

# A package works on another computer only when nothing in it names a folder of this one.
remove_build_rpaths() {
    local target="$1"
    local rpath
    while IFS= read -r rpath; do
        case "$rpath" in
            ''|@*) ;;
            *) install_name_tool -delete_rpath "$rpath" "$target" ;;
        esac
    done < <(current_rpaths "$target")
}

# Every program and library in the bundle, each once.
bundle_binaries() {
    find "$app/Contents" -type f \( -perm -u+x -o -name '*.dylib' -o -name '*.so' \) -print | while IFS= read -r file; do
        if file -b "$file" | grep -q '^Mach-O'; then printf '%s\n' "$file"; fi
    done
}

app_executable="$app/Contents/MacOS/baander"
[ -f "$app_executable" ] || fail "no executable inside $app/Contents/MacOS"
for library in "$frameworks"/*.dylib; do
    own_name=$(media_library_name "$(basename "$library")") || continue
    if [ "$(basename "$library")" != "$own_name" ]; then
        [ -e "$frameworks/$own_name" ] || mv "$library" "$frameworks/$own_name"
        rm -f "$library"
    fi
done
while IFS= read -r binary; do
    keep_own_architecture "$binary"
    remove_build_rpaths "$binary"
    name_dependencies "$binary"
    # A library from Homebrew or MacPorts names itself by its place there.
    case "$binary" in
        "$frameworks"/*.dylib) install_name_tool -id "@rpath/${binary#"$frameworks"/}" "$binary" ;;
    esac
done < <(bundle_binaries)
add_rpath_if_missing "$app_executable" "@executable_path/../Frameworks"
add_rpath_if_missing "$book_module" "@executable_path/../Frameworks"

minimum_system=$(/usr/libexec/PlistBuddy -c "Print :LSMinimumSystemVersion" "$app/Contents/Info.plist") \
    || fail "Info.plist names no minimum macOS"

# Whether the first version is at most the second.
version_at_most() {
    [ "$(printf '%s\n%s\n' "$1" "$2" | sort -t. -k1,1n -k2,2n -k3,3n | tail -1)" = "$2" ]
}

# Names what a program or library of the bundle needs and neither the bundle nor the system has.
check_binary() {
    local target="$1"
    local label="${target#"$app/Contents/"}"
    local dependency minimum inside
    while IFS= read -r dependency; do
        case "$dependency" in
            /usr/lib/*|/System/Library/*) continue ;;
            @rpath/*) inside="$frameworks/${dependency#@rpath/}" ;;
            @executable_path/*) inside="$app/Contents/MacOS/${dependency#@executable_path/}" ;;
            @loader_path/*) inside="$(dirname "$target")/${dependency#@loader_path/}" ;;
            *) inside="" ;;
        esac
        # The process of Qt WebEngine has a bundle of its own, from which its paths lead to the same frameworks.
        if [ -n "$inside" ] && [ ! -e "$inside" ]; then inside="$frameworks/${dependency##*/Frameworks/}"; fi
        if [ -z "$inside" ] || [ ! -e "$inside" ]; then
            echo "build-macos.sh: $label needs $dependency, which the bundle lacks" >&2
            return 1
        fi
    done < <(dependencies_of "$target")
    minimum=$(otool -l "$target" | awk '
        $1 == "cmd" { build = ($2 == "LC_BUILD_VERSION"); older = ($2 == "LC_VERSION_MIN_MACOSX") }
        (build && $1 == "minos") || (older && $1 == "version") { print $2; exit }')
    if [ -n "$minimum" ] && ! version_at_most "$minimum" "$minimum_system"; then
        echo "build-macos.sh: $label needs macOS $minimum, and the app says $minimum_system" >&2
        return 1
    fi
}

incomplete=0
while IFS= read -r binary; do
    check_binary "$binary" || incomplete=1
done < <(bundle_binaries)
[ "$incomplete" -eq 0 ] || fail "the bundle is not complete"

numeric_version=$(printf '%s\n' "$version" | sed -E 's/^([0-9]+\.[0-9]+\.[0-9]+).*/\1/')
/usr/libexec/PlistBuddy -c "Set :CFBundleShortVersionString $numeric_version" -c "Set :CFBundleVersion $numeric_version" "$app/Contents/Info.plist"

licenses_dir="$app/Contents/Resources/licenses"
mkdir -p "$licenses_dir"
cp "$repo_root/LICENSE.md" "$licenses_dir/LICENSE.md"
cp "$repo_root/ui/qt/fonts/licenses/Geist-OFL.txt" "$licenses_dir/Geist-OFL.txt"
cp "$repo_root/ui/qt/fonts/licenses/Noto-OFL.txt" "$licenses_dir/Noto-OFL.txt"
cp "$repo_root/ui/qt/icons/Lucide-LICENSE.txt" "$licenses_dir/Lucide-LICENSE.txt"
cp "$repo_root/packages/baander-client-core/third_party/nlohmann/LICENSE.MIT" "$licenses_dir/nlohmann-json-LICENSE.txt"
cp "$repo_root/packages/baander-client-core/third_party/qrcodegen/NOTICE.md" "$licenses_dir/qrcodegen-NOTICE.md"
cp "$provenance" "$licenses_dir/qt-media-provenance.txt"

# The licences of the libraries that Homebrew or MacPorts made, by the name of the library.
port_tool=$(command -v port 2>/dev/null || true)
brew_root=$(brew --prefix 2>/dev/null || true)
copy_package_licenses() {
    local package="$1"
    shift
    local text
    for text in "$@"; do
        [ -f "$text" ] || continue
        mkdir -p "$licenses_dir/libraries/$package"
        cp "$text" "$licenses_dir/libraries/$package/"
    done
}
while IFS= read -r library; do
    name=$(basename "$library")
    case "$name" in
        # The media prefix builds these from source, and its provenance names their licences.
        libavcodec*|libavdevice*|libavfilter*|libavformat*|libavutil*|libswresample*|libswscale*|libmpv*|libplacebo*) continue ;;
    esac
    if [ -n "$port_tool" ]; then
        root=$(cd "$(dirname "$port_tool")/.." && pwd)
        source=$(find "$root/lib" "$root/libexec" -name "$name" -print -quit 2>/dev/null || true)
        [ -n "$source" ] || fail "no port supplies $name, so its licence is unknown"
        package=$(port -q provides "$source")
        [ -n "$package" ] || fail "no port supplies $name, so its licence is unknown"
        port -q info --name --version --license --homepage --line "$package" >> "$licenses_dir/libraries.txt"
        copy_package_licenses "$package" "$root/share/doc/$package"/COPYING* "$root/share/doc/$package"/LICENSE* \
            "$root/share/doc/$package"/COPYRIGHT* "$root/share/licenses/$package"/*
    else
        source=$(find -L "$brew_root/lib" "$brew_root/opt" -maxdepth 3 -name "$name" -print -quit 2>/dev/null || true)
        [ -n "$source" ] || fail "no formula supplies $name, so its licence is unknown"
        keg=$(cd "$(dirname "$(realpath "$source")")/.." && pwd)
        package=$(basename "$(dirname "$keg")")
        printf '%s %s\n' "$package" "$(basename "$keg")" >> "$licenses_dir/libraries.txt"
        copy_package_licenses "$package" "$keg"/COPYING* "$keg"/LICENSE* "$keg"/COPYRIGHT* "$keg"/NOTICE*
    fi
done < <(find "$frameworks" -maxdepth 1 -type f -name '*.dylib' -print)
if [ -f "$licenses_dir/libraries.txt" ]; then sort -u -o "$licenses_dir/libraries.txt" "$licenses_dir/libraries.txt"; fi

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
# macOS looks through new files for malware, and until it has, hdiutil may find its own image busy.
for attempt in 1 2 3 4 5; do
    hdiutil create -volname "Bånder" -srcfolder "$stage_dir" -ov -format UDZO "$dmg" && break
    [ "$attempt" -lt 5 ] || fail "hdiutil made no image in five attempts"
    sleep $((attempt * 10))
done
if [ -n "$sign_identity" ]; then
    codesign --force --timestamp --sign "$sign_identity" "$dmg"
fi
if [ -n "$notary_profile" ]; then
    xcrun notarytool submit "$dmg" --keychain-profile "$notary_profile" --wait
    xcrun stapler staple "$dmg"
fi

echo "Built $dmg"
