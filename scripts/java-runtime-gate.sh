#!/usr/bin/env bash
# Checks the Java runtime that BD-J disc menus run on against what libbluray needs
# from it.
#
#   java-runtime-gate.sh link <runtime-home> <archive-dir> <jdk-home>
#   java-runtime-gate.sh image <runtime-home> <archive-dir>
#
# `link` runs where the runtime is linked and still has its launcher: every JRE
# module libbluray's two Java archives reference is in the runtime, the JVM starts
# with the module options libbluray passes and resolves those modules, and no
# symbolic link leaves the runtime home.
# `image` runs in the image that ships the runtime: libbluray finds the JVM
# library, every shared object in the runtime resolves, and the archives carry
# the version of the installed libbluray, which looks them up by that version.
set -euo pipefail

MODE=${1:?mode: link or image}
RUNTIME=${2:?runtime home}
ARCHIVES=${3:?directory holding the libbluray Java archives}

failed=0
fail() {
  echo "gate: $1" >&2
  failed=1
}

archive() {
  local found
  found=$(find "$ARCHIVES" -maxdepth 1 -name "libbluray-$1-*.jar" | sort)
  [ "$(grep -c . <<<"$found")" = 1 ] || { echo "gate: expected one libbluray-$1 archive in $ARCHIVES, found: ${found:-none}" >&2; exit 2; }
  echo "$found"
}

BASE_ARCHIVE=$(archive j2se)
DESKTOP_ARCHIVE=$(archive awt-j2se)

check_link() {
  local JDK=$1
  linked=$(sed -n 's/^MODULES="\(.*\)"$/\1/p' "$RUNTIME/release" | tr ' ' '\n')
  [ -n "$linked" ] || { echo "gate: $RUNTIME/release lists no modules" >&2; exit 2; }
  # The archives define classes in packages of java.base and java.desktop, so
  # jdeps warns about split packages; only its `archive -> module` lines count.
  referenced=$("$JDK/bin/jdeps" --ignore-missing-deps -summary "$BASE_ARCHIVE" "$DESKTOP_ARCHIVE" \
    | awk '$2 == "->" && $3 ~ /^(java|jdk)\./ { print $3 }' | sort -u)
  [ -n "$referenced" ] || { echo "gate: jdeps reported no module for libbluray's archives" >&2; exit 2; }
  while read -r module; do
    grep -qx "$module" <<<"$linked" || fail "libbluray's archives reference $module, which the runtime lacks"
  done <<<"$referenced"

  # libbluray's options in bdj.c. An --add-reads target the runtime lacks is
  # only a warning to the JVM, so the warning fails the gate here.
  started=0
  resolution=$("$RUNTIME/bin/java" \
    "--patch-module=java.base=$BASE_ARCHIVE" "--patch-module=java.desktop=$DESKTOP_ARCHIVE" \
    --add-reads=java.base=java.desktop --add-reads=java.base=java.rmi --add-reads=java.base=java.xml \
    -Djava.awt.headless=false --show-module-resolution -version 2>&1) || started=$?
  [ "$started" = 0 ] || fail "the JVM exited $started with libbluray's module options"
  if grep -q 'Unknown module' <<<"$resolution"; then
    fail "the JVM does not know a module libbluray names: $(grep 'Unknown module' <<<"$resolution" | tr '\n' ' ')"
  fi
  # No match is a result here, not an error: the loop below names each module.
  resolved=$(grep -oE 'jrt:/[a-z.]+' <<<"$resolution" | sed 's|jrt:/||' | sort -u || true)
  while read -r module; do
    grep -qx "$module" <<<"$resolved" || fail "the JVM did not resolve $module with libbluray's module options"
  done <<<"$referenced"

  # The menu runtime may read inside the runtime home only once it is confined.
  while read -r link; do
    [ -n "$link" ] || continue
    case "$(readlink -f "$link")" in
      "$RUNTIME"/*) ;;
      *) fail "$link points outside the runtime home" ;;
    esac
  done < <(find "$RUNTIME" -type l)
  summary="$(grep -c . <<<"$referenced") referenced modules linked and resolved, no link leaves $RUNTIME"
}

check_image() {
  # libbluray opens libjvm from lib/server or lib/client of its Java home.
  [ -f "$RUNTIME/lib/server/libjvm.so" ] || fail "$RUNTIME/lib/server/libjvm.so is missing"
  # The JDK's libraries name libjvm.so without a search path to it: the process
  # has it loaded before it opens them. A name the runtime provides is resolved.
  provided=$(find "$RUNTIME" -name '*.so' -printf '%f\n' | sort -u)
  libraries=0
  while read -r library; do
    libraries=$((libraries + 1))
    unresolved=$(ldd "$library" 2>&1 | awk '/not found/ { print $1 }' | sort -u | grep -vxF "$provided" | tr '\n' ' ' || true)
    [ -z "$unresolved" ] || fail "$library needs ${unresolved% }, which this image lacks"
  done < <(find "$RUNTIME" -name '*.so' | sort)
  [ "$libraries" -gt 0 ] || fail "$RUNTIME holds no shared objects"

  # Debian's version is epoch:upstream-revision; the archive names carry upstream.
  packaged=$(dpkg-query -W -f='${Version}' libbluray2)
  library_version=${packaged#*:}
  library_version=${library_version%%-*}
  for found in "$BASE_ARCHIVE" "$DESKTOP_ARCHIVE"; do
    case "$found" in
      *"-$library_version.jar") ;;
      *) fail "$(basename "$found") does not match the installed libbluray $library_version" ;;
    esac
  done
  summary="$libraries shared objects resolved, archives match libbluray $library_version"
}

case "$MODE" in
  link) check_link "${4:?JDK home}" ;;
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
