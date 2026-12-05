#!/bin/sh
#
# Hostile-input check for the rebuilt libbluray.
#
# Usage: run-check.sh <libbluray-source-tree>
#
# Given an extracted libbluray source tree, this script:
#
#   1. compiles that tree a second time, with AddressSanitizer and
#      UndefinedBehaviorSanitizer, into a scratch build directory;
#   2. writes the five hostile inputs the check owns;
#   3. runs the driver on each input;
#   4. exits 0 with one PASS line per input, or exits non-zero naming the
#      input and printing its sanitizer report.
#
# The inputs and what each one exercises:
#
#   mark-clip-ref          a playlist chapter mark whose play item
#                          reference is out of range; the mark reader
#                          indexes the clip list with it before checking.
#                          Walked through the public API the way the
#                          metadata reader, FFmpeg and the menu runtime
#                          read a disc.
#
#   fine-index-past-table  a clip whose coarse entry-point table holds a
#                          fine-table index pointing past the fine table;
#                          the entry-point lookup reads the fine table at
#                          that index.
#
#   empty-fine-table       a clip whose entry-point map has a coarse table
#                          and an empty fine table; the first entry-point
#                          lookup reads the empty table.
#
#   fragment-pair          an interactive-graphics segment split in two,
#                          the second fragment shorter than the segment
#                          header; the fragment join subtracts the header
#                          offset from the short length, the unsigned
#                          subtraction wraps, and the copy that follows
#                          runs about 4 GiB. Fed to the graphics decoder
#                          one aligned unit per call, the way the menu
#                          runtime's player thread feeds it.
#
#   crop-effect            a page effect whose crop rectangle starts far
#                          past the object it crops; the cropper walks the
#                          object's run list without an end check.
#
# The disc inputs are written by write_bdmv.c, the stream inputs by
# write_ig_stream.c, and both are walked by driver.c. The graphics mode
# calls the graphics controller's internal entry points, so the driver is
# linked against the library's own compiled objects, not the installed
# library.
#
# The library build skips the Java archive build (the one step that needs ant),
# examples, documentation and the optional external libraries, and compiles the
# bundled libudfread so the archive needs no system copy a host may or may not
# carry: only the C library is under test here. Leak checking
# is off for the runs: the inputs prove out-of-bounds accesses, and the
# unpatched library has unrelated known leaks that would otherwise end the
# runs before the reports this check exists for.
#
# Set CHECK_BUILD_DIR to reuse a build directory (it is not cleaned), or
# unset it for a fresh scratch directory every run.

set -eu

usage() {
    echo "usage: $0 <libbluray-source-tree>" >&2
    exit 2
}

[ $# -eq 1 ] || usage

SRCTREE=$(cd "$1" && pwd) || usage
[ -f "$SRCTREE/src/libbluray/bluray.c" ] || {
    echo "$SRCTREE does not look like a libbluray source tree" >&2
    exit 2
}

CHECKDIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
CC=${CC:-gcc}
SANFLAGS="-fsanitize=address,undefined -fno-sanitize-recover=undefined -fno-omit-frame-pointer -g -O1"

BUILD=${CHECK_BUILD_DIR:-$(mktemp -d "${TMPDIR:-/tmp}/libbluray-check.XXXXXX")}
INPUTS="$BUILD/inputs"
LOGS="$BUILD/logs"
mkdir -p "$INPUTS/bdmv" "$LOGS"

# The stage that runs this script sees nothing but its own output: a failure
# before or during the build leaves its cause in the build logs, so their
# tails follow the failure. The run logs are not tailed here; a failed run
# prints its own sanitizer report.
trap 'status=$?; if [ "$status" -ne 0 ]; then for log in "$LOGS"/configure.log "$LOGS"/make.log "$LOGS"/distclean.log; do [ -f "$log" ] || continue; echo "--- $log" >&2; tail -n 20 "$log" >&2; done; fi' EXIT

if [ ! -f "$SRCTREE/configure" ]; then
    if [ -f "$SRCTREE/bootstrap" ]; then
        echo "no configure script in the tree: running bootstrap first" >&2
        (cd "$SRCTREE" && ./bootstrap) >"$LOGS/bootstrap.log" 2>&1
    else
        echo "$SRCTREE has neither configure nor bootstrap" >&2
        exit 2
    fi
fi

# 1. The sanitizer build, out of tree, in the scratch directory.

# A package build configures the given tree in place, and configure refuses a
# source directory that carries configure state once the build runs out of
# tree. Clearing the state serves both: distclean for a tree that still has
# its Makefile, the explicit removal for one cleaned halfway.
if [ -f "$SRCTREE/config.status" ]; then
    make -C "$SRCTREE" -k distclean >"$LOGS/distclean.log" 2>&1 || true
    rm -f "$SRCTREE/config.status"
fi

echo "building sanitized library in $BUILD" >&2
mkdir -p "$BUILD/build"
cd "$BUILD/build"
"$SRCTREE/configure" \
    CC="$CC" \
    CFLAGS="$SANFLAGS" \
    LDFLAGS="-fsanitize=address,undefined" \
    --disable-shared --enable-static \
    --disable-bdjava-jar \
    --disable-examples --disable-doxygen-doc \
    --without-libxml2 --without-fontconfig --without-freetype \
    --without-external-libudfread \
    >"$LOGS/configure.log" 2>&1
JOBS=$(nproc 2>/dev/null || echo 4)
make -j"$JOBS" >"$LOGS/make.log" 2>&1

# 2. The input writers and the driver.

echo "compiling writers and driver" >&2
$CC $SANFLAGS -o "$BUILD/write_bdmv" "$CHECKDIR/write_bdmv.c"
$CC $SANFLAGS -o "$BUILD/write_ig_stream" "$CHECKDIR/write_ig_stream.c"
$CC $SANFLAGS \
    -I"$SRCTREE/src" -I"$SRCTREE/src/libbluray" \
    -o "$BUILD/driver" \
    "$CHECKDIR/driver.c" \
    "$BUILD/build/.libs/libbluray.a" \
    -lpthread -ldl

"$BUILD/write_bdmv" "$INPUTS/bdmv"
"$BUILD/write_ig_stream" "$INPUTS/fragment-pair.bin" "$INPUTS/crop-effect.bin"

# 3. The runs.

export ASAN_OPTIONS="detect_leaks=0:exitcode=1"

run_one() {
    name=$1
    mode=$2
    arg=$3
    description=$4
    log="$LOGS/$name.log"

    if "$BUILD/driver" "$mode" "$arg" >"$log" 2>&1; then
        echo "PASS $name: $description"
        return 0
    fi

    echo "FAIL $name: $description" >&2
    echo "the run did not complete cleanly; full log: $log" >&2
    echo >&2
    # Print the sanitizer report: from the first error line to the end.
    sed -n '/ERROR: AddressSanitizer\|runtime error:/,$p' "$log" >&2 || true
    return 1
}

status=0

run_one mark-clip-ref \
    disc "$INPUTS/bdmv/mark-clip-ref" \
    "playlist mark with an out-of-range play item reference" || status=1

run_one fine-index-past-table \
    disc "$INPUTS/bdmv/fine-index-past-table" \
    "clip whose coarse fine index points past its fine table" || status=1

run_one empty-fine-table \
    disc "$INPUTS/bdmv/empty-fine-table" \
    "clip with an empty fine table" || status=1

run_one fragment-pair \
    graphics "$INPUTS/fragment-pair.bin" \
    "graphics segment whose second fragment is shorter than its header" || status=1

run_one crop-effect \
    graphics "$INPUTS/crop-effect.bin" \
    "page effect whose crop rectangle exceeds its object" || status=1

if [ "$status" -ne 0 ]; then
    exit 1
fi

echo "all five hostile inputs passed under the sanitizers"
exit 0
