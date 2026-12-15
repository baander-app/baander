#!/usr/bin/env bash
# Checks the hardening properties readelf can show on each disc helper:
#
#   hardening_check.sh BINARY...
#
# GNU_RELRO with immediate binding leaves the GOT read-only once the loader has
# resolved it, an import of __stack_chk_fail shows the stack protector, and an
# import of a __*_chk function shows FORTIFY. IBT and shadow-stack notes,
# stack-clash protection and _GLIBCXX_ASSERTIONS leave no marker this check can
# rely on, so it does not look for them.
set -euo pipefail

failed=0
fail() {
  echo "hardening: $1" >&2
  failed=1
}

for binary in "$@"; do
  name=$(basename "$binary")
  if ! headers=$(readelf -lW "$binary") || ! dynamic=$(readelf -dW "$binary") \
    || ! symbols=$(readelf --dyn-syms -W "$binary"); then
    fail "readelf cannot read $binary"
    continue
  fi
  missing=0
  grep -q '\bGNU_RELRO\b' <<<"$headers" || { fail "$name lacks GNU_RELRO"; missing=1; }
  grep -Eq '\(BIND_NOW\)|\(FLAGS\).*\bBIND_NOW\b|\(FLAGS_1\).*\bNOW\b' <<<"$dynamic" \
    || { fail "$name lacks BIND_NOW"; missing=1; }
  # The name follows the UND section index; a versioned import carries @VERSION.
  imports=$(awk '{ for (i = 1; i < NF; i++) if ($i == "UND") { name = $(i + 1); sub(/@.*/, "", name); print name } }' \
    <<<"$symbols" | sort -u)
  grep -qx '__stack_chk_fail' <<<"$imports" || { fail "$name does not import __stack_chk_fail"; missing=1; }
  fortified=$(grep -E '^__[A-Za-z0-9_]+_chk$' <<<"$imports" | paste -sd ' ' -) || fortified=''
  [ -n "$fortified" ] || { fail "$name imports no __*_chk function"; missing=1; }
  [ "$missing" != 0 ] || echo "hardening: $name has GNU_RELRO, BIND_NOW, __stack_chk_fail and $fortified"
done

if [ "$failed" != 0 ]; then
  echo "hardening: FAIL" >&2
  exit 1
fi
echo "hardening: OK ($# binaries)"
