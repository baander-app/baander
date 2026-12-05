#!/usr/bin/env bash
# Checks the Blu-ray library the images ship: the locally rebuilt libbluray
# package, the two decryption packages libbluray resolves by name, and the
# file the disc consumers load.
#
#   disc-library-gate.sh image
#
# `image` runs in the shipped image. dpkg must report libbluray2 as the
# locally rebuilt version, because Debian's own package lacks the fixes to
# its navigation parsers and entry-point lookups that a crafted disc backup
# reaches through every disc consumer; libaacs0 and libbdplus0 must be
# installed, because libbluray resolves both by name when a disc carries
# AACS or BD+ protection; and ffmpeg, ffprobe and both disc binaries must
# resolve libbluray.so.2 to the file the rebuilt package owns, because a
# copy placed beside the package would leave the unpatched library on disk
# while dpkg still reports the rebuild.
set -euo pipefail

MODE=${1:?mode: image}

failed=0
fail() {
  echo "gate: $1" >&2
  failed=1
}

# The rebuild keeps Debian's epoch: without it the version sorts below
# Debian's own binary package, and dpkg refuses to install it as a downgrade.
# The comparison is dpkg's verbatim version string, epoch included.
REBUILT_VERSION='1:1.3.4-1+baander1'

check_image() {
  # dpkg-query exits non-zero for a package the image does not know.
  packaged=$(dpkg-query -W -f='${Version}' libbluray2 2>/dev/null) || packaged=''
  if [ -n "$packaged" ]; then
    [ "$packaged" = "$REBUILT_VERSION" ] \
      || fail "libbluray2 is $packaged, not the locally rebuilt $REBUILT_VERSION"
  else
    fail "libbluray2 is not installed"
  fi

  for package in libaacs0 libbdplus0; do
    status=$(dpkg-query -W -f='${db:Status-Status}' "$package" 2>/dev/null) || status=''
    [ "$status" = installed ] \
      || fail "$package is not installed, and libbluray resolves it by name for a protected disc"
  done

  # The version checks read dpkg's database; the loader reads the file system.
  # ldd names the file the dynamic loader would pick, but on a merged-usr
  # image it names the /lib alias of usr/lib, while dpkg's database records
  # the canonical /usr/lib path and dpkg -S does not normalize its query: the
  # loader's path is resolved to the file's canonical location before the
  # database is asked. A file copied beside the package keeps its real path
  # and fails the ownership query.
  consumers=0
  for bin in /usr/bin/ffmpeg /usr/bin/ffprobe /usr/bin/baander-disc-probe /usr/bin/baander-disc-menu; do
    resolution=$(ldd "$bin" 2>/dev/null | awk '$1 == "libbluray.so.2" && $2 == "=>" { if ($3 == "not" && $4 == "found") print "not found"; else print $3 }') || resolution=''
    if [ -z "$resolution" ]; then
      fail "$bin does not resolve libbluray.so.2"
      continue
    fi
    [ -f "$resolution" ] || { fail "$bin resolves libbluray.so.2 to $resolution, which is not a file"; continue; }
    resolution=$(readlink -f "$resolution")
    owner=$(dpkg -S "$resolution" 2>/dev/null) || owner=''
    case "$owner" in
      libbluray2:*) consumers=$((consumers + 1)) ;;
      *) fail "$bin resolves libbluray.so.2 to $resolution, which the installed libbluray2 does not own" ;;
    esac
  done

  summary="libbluray2 $packaged with libaacs0 and libbdplus0 installed, $consumers disc consumers resolve it"
}

case "$MODE" in
  image) check_image ;;
  *)
    echo "gate: unknown mode '$MODE'" >&2
    exit 2
    ;;
esac

if [ "$failed" != 0 ]; then
  echo "gate: FAIL" >&2
  exit 1
fi
echo "gate: OK ($summary)"
