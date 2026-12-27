#!/usr/bin/env bash
# check-apk.sh VERSION VERSION_CODE: checks the APK that `./gradlew :app:assembleRelease` has built.
set -euo pipefail
version=$1
code=$2

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)
outputs="$root/ui/android/app/build/outputs"
apk="$outputs/apk/release/app-release-unsigned.apk"
mapping="$outputs/mapping/release/mapping.txt"
tools=$(printf '%s\n' "$ANDROID_HOME"/build-tools/* | sort -V | tail -n 1)
libraries=$(mktemp -d)
trap 'rm -rf "$libraries"' EXIT

fail() {
    echo "::error::$*" >&2
    exit 1
}

badging=$("$tools/aapt2" dump badging "$apk")
grep -q "^package: name='app.baander' versionCode='$code' versionName='$version' " <<< "$badging" \
    || fail "The APK is not app.baander $version with the version code $code."
grep -qx "native-code: 'arm64-v8a' 'armeabi-v7a' 'x86_64'" <<< "$badging" \
    || fail "The APK does not hold the libraries of exactly arm64-v8a, armeabi-v7a and x86_64."
if grep -q '^application-debuggable' <<< "$badging"; then fail "The APK is a debug build."; fi

"$tools/zipalign" -c -P 16 4 "$apk" || fail "A library in the APK does not begin at a page of 16 KB."
unzip -q "$apk" 'lib/*' -d "$libraries"
for library in "$libraries"/lib/*/*.so; do
    name=${library#"$libraries"/}
    if readelf -SW "$library" | grep '\.debug_info' > /dev/null; then fail "$name still has its symbols."; fi
    case "$name" in lib/armeabi-v7a/*) continue ;; esac
    # Android maps no segment that is aligned to less than the device's pages.
    if readelf -lW "$library" | awk '$1 == "LOAD" { print $NF }' | grep -vxE '0x(4|10)000' > /dev/null; then
        fail "$name is not built for pages of 16 KB."
    fi
done

if grep -E '^(androidx\.compose\.material|androidx\.tv\.material|com\.google\.android\.material)' "$mapping"; then
    fail "The APK holds the Material classes above."
fi
# The app ends when it starts if one of these has another name.
native="$root/packages/baander-client-core/kotlin/src/main/cpp"
for class in $(grep -ohE 'app/baander/client/\w+' "$native"/*.cpp | sort -u | tr / .); do
    grep -qxF "$class -> $class:" "$mapping" || fail "Native code finds $class by its name, which R8 has changed or removed."
done
