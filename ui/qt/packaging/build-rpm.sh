#!/usr/bin/env bash
# Builds the baander-tv and baander-books RPMs from an existing client build and an existing media prefix.
set -euo pipefail

script_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
repo_root=$(cd "$script_dir/../../.." && pwd)

usage() {
    cat <<'EOF'
Usage: build-rpm.sh --media-prefix DIR [options]

Builds ui/qt/packaging/baander-tv.spec with rpmbuild. The client binary comes from
--app FILE or --build-dir DIR (default: ui/qt/build, binary under src/app/baander).
The media prefix installed at /usr/lib64/baander/qt-media is given by --media-prefix.

Options:
  --build-dir DIR       Existing client CMake build directory (default: ui/qt/build)
  --app FILE            Existing built client binary (overrides --build-dir binary)
  --media-prefix DIR    Existing FFmpeg and libmpv prefix to install (required)
  --qualify FILE        Optional existing baander-qualify binary to include
  --book-module FILE    Existing browser view for books, for the package baander-books
                        (default: src/app/baander-book-view.so of the build directory; without it there is no such package)
  --output-dir DIR      Where the finished RPM is copied (default: ui/qt/build/rpm)
  --version VERSION     Package version (default: 0.1.0)
  --topdir DIR          Keep rpmbuild's top directory there instead of a temporary one
  -h, --help            Show this help
EOF
}

build_dir="$repo_root/ui/qt/build"
app_binary=""
media_prefix=""
qualify_binary=""
book_module=""
output_dir="$repo_root/ui/qt/build/rpm"
version="0.1.0"
topdir=""

while [ "$#" -gt 0 ]; do
    case "$1" in
        --build-dir)
            build_dir="${2:-}"
            shift 2
            ;;
        --app)
            app_binary="${2:-}"
            shift 2
            ;;
        --media-prefix)
            media_prefix="${2:-}"
            shift 2
            ;;
        --qualify)
            qualify_binary="${2:-}"
            shift 2
            ;;
        --book-module)
            book_module="${2:-}"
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
        --topdir)
            topdir="${2:-}"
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

if ! command -v rpmbuild >/dev/null 2>&1; then
    echo "build-rpm.sh: rpmbuild is not installed" >&2
    exit 2
fi
if [ -z "$media_prefix" ]; then
    echo "build-rpm.sh: --media-prefix is required" >&2
    exit 2
fi
if [ ! -d "$media_prefix" ]; then
    echo "build-rpm.sh: media prefix $media_prefix is not a directory" >&2
    exit 1
fi
media_prefix=$(cd "$media_prefix" && pwd)

if [ -z "$app_binary" ]; then
    if [ ! -d "$build_dir" ]; then
        echo "build-rpm.sh: build directory $build_dir does not exist" >&2
        exit 1
    fi
    build_dir=$(cd "$build_dir" && pwd)
    for candidate in "$build_dir/src/app/baander" "$build_dir/baander" "$build_dir/bin/baander"; do
        if [ -x "$candidate" ]; then
            app_binary="$candidate"
            break
        fi
    done
fi
if [ -z "$app_binary" ] || [ ! -x "$app_binary" ]; then
    echo "build-rpm.sh: no executable client binary found; pass --app or --build-dir" >&2
    exit 1
fi
app_binary=$(cd "$(dirname "$app_binary")" && pwd)/$(basename "$app_binary")

if [ -n "$qualify_binary" ]; then
    if [ ! -x "$qualify_binary" ]; then
        echo "build-rpm.sh: qualification binary $qualify_binary is not executable" >&2
        exit 1
    fi
    qualify_binary=$(cd "$(dirname "$qualify_binary")" && pwd)/$(basename "$qualify_binary")
fi

if [ -z "$book_module" ] && [ -f "$build_dir/src/app/baander-book-view.so" ]; then
    book_module="$build_dir/src/app/baander-book-view.so"
fi
if [ -n "$book_module" ]; then
    if [ ! -f "$book_module" ]; then
        echo "build-rpm.sh: there is no browser view for books at $book_module" >&2
        exit 1
    fi
    book_module=$(cd "$(dirname "$book_module")" && pwd)/$(basename "$book_module")
fi

if ! printf '%s\n' "$version" | grep -Eq '^[0-9][A-Za-z0-9._+~]*$'; then
    echo "build-rpm.sh: invalid version: $version" >&2
    exit 2
fi

# Check the prefix has the libmpv library the client loads at runtime.
if ! find "$media_prefix/lib" "$media_prefix/lib64" -maxdepth 1 -name 'libmpv.so*' \
    -print -quit 2>/dev/null | grep -q .; then
    echo "build-rpm.sh: no libmpv.so found under $media_prefix/lib or $media_prefix/lib64" >&2
    exit 1
fi

# Refuse to package a GPL/non-free media prefix: the Qt client prefix must be
# the LGPLv2.1+/Apache-2.0 build recorded in its provenance.
provenance="$media_prefix/share/baander-qt-media/provenance.txt"
if [ ! -f "$provenance" ]; then
    echo "build-rpm.sh: missing media prefix provenance $provenance" >&2
    exit 1
fi
if ! grep -Eqi 'lgpl' "$provenance" || ! grep -Eqi 'apache' "$provenance"; then
    echo "build-rpm.sh: media prefix provenance does not record LGPL/Apache-2.0 terms" >&2
    exit 1
fi
if grep -Eq -- '--enable-(gpl|nonfree)|--enable-libfdk-aac|libfdk_aac' "$provenance"; then
    echo "build-rpm.sh: refusing a media prefix with GPL/non-free FFmpeg provenance" >&2
    exit 1
fi

# Exclude the prefix's own sonames from RPM's generated requirements so the bundled
# libraries are not required from the distribution.
bundled_names=()
while IFS= read -r library; do
    name=$(basename "$library")
    base=${name%%.so*}
    [ -n "$base" ] || continue
    bundled_names+=("$base")
done < <(find "$media_prefix/lib" "$media_prefix/lib64" -maxdepth 1 \( -type f -o -type l \) -name '*.so*' 2>/dev/null)
if [ "${#bundled_names[@]}" -gt 0 ]; then
    bundled_alternation=$(printf '%s\n' "${bundled_names[@]}" | sort -u | paste -sd '|' -)
    requires_exclude="^(${bundled_alternation})[.]so.*"
else
    requires_exclude='^(libmpv|libav(codec|device|filter|format|util)|libsw(resample|scale))[.]so.*'
fi

if [ -n "$topdir" ]; then
    topdir=$(mkdir -p "$topdir" && cd "$topdir" && pwd)
    cleanup_topdir=false
else
    topdir=$(mktemp -d "${TMPDIR:-/tmp}/baander-tv-rpm.XXXXXX")
    cleanup_topdir=true
fi
cleanup() {
    if [ "$cleanup_topdir" = true ]; then
        rm -rf "$topdir"
    fi
}
trap cleanup EXIT
mkdir -p "$topdir"/{BUILD,BUILDROOT,RPMS,SOURCES,SPECS,SRPMS}

rpm_macros=(
    --define "_topdir $topdir"
    --define "baander_version $version"
    --define "_baander_packaging_dir $script_dir"
    --define "_baander_app_binary $app_binary"
    --define "_baander_media_prefix $media_prefix"
    --define "_baander_input_conf $script_dir/../src/app/input.conf"
    --define "__requires_exclude $requires_exclude"
)
if [ -n "$qualify_binary" ]; then
    rpm_macros+=(--define "_baander_qualify_binary $qualify_binary")
fi
if [ -n "$book_module" ]; then
    rpm_macros+=(--define "_baander_book_module $book_module")
fi

rpmbuild -bb "${rpm_macros[@]}" "$script_dir/baander-tv.spec"

packages=(baander-tv)
if [ -n "$book_module" ]; then
    packages+=(baander-books)
fi
mkdir -p "$output_dir"
for package in "${packages[@]}"; do
    rpm_file=$(find "$topdir/RPMS" -type f -name "$package-*.rpm" -print -quit)
    if [ -z "$rpm_file" ]; then
        echo "build-rpm.sh: rpmbuild produced no $package RPM" >&2
        exit 1
    fi
    if [ "$package" = baander-tv ] && rpm -qp --requires "$rpm_file" | grep -qi 'webengine\|webchannel'; then
        echo "build-rpm.sh: baander-tv requires Qt WebEngine, which belongs to baander-books alone" >&2
        exit 1
    fi
    cp -f "$rpm_file" "$output_dir/"
    echo "Built $output_dir/$(basename "$rpm_file")"
done
