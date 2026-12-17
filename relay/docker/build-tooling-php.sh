#!/bin/sh
# SPDX-License-Identifier: Apache-2.0
set -eu
version=8.5.14
checksum=1aa2b57cb65747377cb76c54c21780b6fb5b1906af431f8e2812e5ab3435e17e
curl --fail --silent --show-error --location --max-time 180 \
    "https://www.php.net/distributions/php-${version}.tar.xz" -o /tmp/php.tar.xz
printf '%s  /tmp/php.tar.xz\n' "$checksum" | sha256sum -c -
mkdir /tmp/php
tar -xJf /tmp/php.tar.xz -C /tmp/php --strip-components=1
cd /tmp/php
./configure --prefix=/opt/php --disable-all --enable-cli --disable-cgi --disable-phpdbg --without-pear
make -j2
make install
/opt/php/bin/php -r 'if (PHP_VERSION !== $argv[1] || PHP_ZTS) { exit(1); }' "$version"
