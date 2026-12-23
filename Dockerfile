# =============================================================================
# Multi-stage Dockerfile for Baander
# Stages: php-base -> toolchain -> {builder-php, builder-swoole, builder-tsduck, base};
#         base -> builder -> runtime -> {dev, production}
#
# Heavy build steps (Swoole, TSDuck) run in parallel via BuildKit.
# Requires BuildKit for RUN mounts and parallel stages: DOCKER_BUILDKIT=1
# =============================================================================

# -----------------------------------------------------------------------------
# Stage 1: base
# FFmpeg and the rebuilt libbluray on top of the toolchain stage's system
# packages; the foundation for both builder and runtime.
# FFmpeg comes from the project's static image (docker/ffmpeg/Dockerfile),
# selected through the FFMPEG_IMAGE build argument that the tooling fills
# from its image catalog. Every external image is pinned by digest and every
# downloaded source by SHA-256 or commit.
# -----------------------------------------------------------------------------
ARG OPERATOR_HELPER_IMAGE=scratch
ARG FFMPEG_IMAGE=scratch
ARG LIBURING_VERSION=2.13
ARG LIBURING_SHA256=618e34dbea408fc9e33d7c4babd746036dbdedf7fce2496b1178ced0f9b5b357
FROM ${FFMPEG_IMAGE} AS ffmpeg-dist

FROM node:24.22.2-trixie-slim@sha256:0820eaa85e07d0490446dd01d14707e17e6108a36988cf374899cd057eb3812d AS node-dist

# -----------------------------------------------------------------------------
# Stage 1a: builder-libbluray
# Debian's libbluray source package, rebuilt with the upstream fixes the
# shipped 1.3.4 lacks and two local entry-point guards, as a patch series in
# debian/patches (docker/libbluray/series names them). The stage starts from
# php-base, not from base: base installs what this stage builds, and a stage
# cannot copy from a stage built on itself. The source
# version is pinned and the fetch fails when Debian moves past it, because a
# newer Debian version reopens which library the images should ship instead
# of silently answering it.
# -----------------------------------------------------------------------------
FROM php:8.5.14-zts-trixie@sha256:84b4f663b01778bee5dab2e248b7dc6f76a1ba5dfa1d9fe2bf56d7f2f6573fbf AS php-base

FROM php-base AS builder-libbluray

COPY docker/libbluray/series docker/libbluray/changelog-entry /opt/baander/libbluray/
COPY docker/libbluray/patches/ /opt/baander/libbluray/patches/
COPY docker/libbluray/check/ /opt/baander/libbluray-check/
COPY scripts/retain-build-evidence.php /usr/local/bin/retain-build-evidence.php

# The pinned image's apt configuration lists no source packages. Only trixie
# main carries this library's source, so deb-src there is all the stage needs
# to fetch the pinned version; apt checks the fetched files against the signed
# Sources index, so the pin is the version and the archive's signatures carry
# the integrity.
RUN printf '%s\n' \
        'Types: deb-src' \
        'URIs: http://deb.debian.org/debian' \
        'Suites: trixie' \
        'Components: main' \
        'Signed-By: /usr/share/keyrings/debian-archive-keyring.pgp' \
        > /etc/apt/sources.list.d/debian-src.sources && \
    set -xe && \
    DEBIAN_FRONTEND=noninteractive apt-get update -qq && \
    DEBIAN_FRONTEND=noninteractive apt-get install -yqq -o=Dpkg::Use-Pty=0 \
        build-essential dpkg-dev debhelper pkg-config default-jdk \
        libfreetype-dev libfontconfig-dev libudfread-dev libxml2-dev \
        git bzip2 xz-utils

WORKDIR /src
RUN set -xe && \
    DEBIAN_FRONTEND=noninteractive apt-get source -qq --only-source libbluray=1:1.3.4-1

# The series is proven against this source before the build applies it: each
# patch is checked with git apply against a copy of the tree that holds the
# earlier patches, so drift in Debian's source or in the series fails the
# build naming the patch that no longer applies. The build then applies the
# same series from debian/patches through dpkg-source, whose quilt state the
# package format keeps consistent. The changelog entry names the local
# version, and the build fails unless it sorts above Debian's, so a stale
# suffix cannot quietly take Debian's package's place.
RUN set -xe && \
    cd /src/libbluray-1.3.4 && \
    test "$(dpkg-parsechangelog -S version)" = 1:1.3.4-1 && \
    cat /opt/baander/libbluray/series >> debian/patches/series && \
    cp /opt/baander/libbluray/patches/*.patch debian/patches/ && \
    for patch in /opt/baander/libbluray/patches/*.patch; do \
        grep -qxF "$(basename "$patch")" /opt/baander/libbluray/series || { echo "patches/ holds a patch the series does not name: $(basename "$patch")" >&2; exit 1; } ; \
    done && \
    for patch in $(grep -v '^#' /opt/baander/libbluray/series); do \
        test -f "debian/patches/$patch" || { echo "the series names a patch patches/ does not hold: $patch" >&2; exit 1; } ; \
    done && \
    cp -a /src/libbluray-1.3.4 /tmp/libbluray-series-check && \
    cd /tmp/libbluray-series-check && \
    for patch in $(grep -v '^#' /opt/baander/libbluray/series); do \
        git apply --check "debian/patches/$patch" || { echo "patch no longer applies: $patch" >&2; exit 1; } ; \
        git apply "debian/patches/$patch" ; \
    done && \
    rm -rf /tmp/libbluray-series-check && \
    cd /src/libbluray-1.3.4 && \
    cat /opt/baander/libbluray/changelog-entry debian/changelog > debian/changelog.new && \
    mv debian/changelog.new debian/changelog && \
    dpkg --compare-versions "$(dpkg-parsechangelog -S version)" gt 1:1.3.4-1 && \
    dpkg-buildpackage -us -uc -B && \
    mkdir -p /opt/baander/libbluray-packages && \
    mv /src/libbluray2_*.deb /src/libbluray-dev_*.deb /src/libbluray-bin_*.deb /opt/baander/libbluray-packages/ && \
    php /usr/local/bin/retain-build-evidence.php collect \
        --output /tmp/build-evidence-libbluray --id libbluray --name libbluray \
        --version "$(dpkg-parsechangelog -S version)" \
        --source-dir /src/libbluray-1.3.4 \
        --source-url 'https://deb.debian.org/debian/pool/main/libb/libbluray/libbluray_1.3.4-1.dsc' \
        --source-archive /src/libbluray_1.3.4.orig.tar.bz2 \
        --artifact '/usr/lib/*/libbluray.so.*' \
        --metadata debian_tar_sha256="$(sha256sum /src/libbluray_1.3.4-1.debian.tar.xz | cut -d' ' -f1)" \
        --metadata source_package=libbluray_1.3.4-1.dsc

# The fixes are proven on hostile inputs before the stage is done: the check
# compiles the patched source with AddressSanitizer and UndefinedBehaviorSanitizer
# and walks crafted disc structures through it, failing on any sanitizer report.
# dpkg-buildpackage unapplies the series when it finishes, so --before-build
# applies it again for the check to run against.
RUN set -xe && \
    cd /src/libbluray-1.3.4 && \
    dpkg-source --before-build . && \
    bash /opt/baander/libbluray-check/run-check.sh /src/libbluray-1.3.4

# -----------------------------------------------------------------------------
# Stage 1b: toolchain
# The Debian packages every compiling stage and the runtime share. FFmpeg and
# the rebuilt libbluray join in base, so a change to either rebuilds base and
# the stages after it, but not the PHP, Swoole and TSDuck builders.
# -----------------------------------------------------------------------------
FROM php-base AS toolchain

# Install system dependencies.
RUN set -xe && \
    DEBIAN_FRONTEND=noninteractive apt-get update -qq && \
    DEBIAN_FRONTEND=noninteractive apt-get upgrade -yqq && \
    DEBIAN_FRONTEND=noninteractive apt-get install -yqq -o=Dpkg::Use-Pty=0 \
        build-essential \
        git \
        python3 \
        libyaml-dev \
        ca-certificates \
        bison \
        cron \
        curl \
        wget \
        nano \
        procps \
        sudo \
        gnupg \
        supervisor \
        unzip \
        iputils-ping \
        libavif-dev \
        libbrotli-dev \
        libbz2-dev \
        libc-ares-dev \
        libcurl4-openssl-dev \
        libfreetype6-dev \
        libgmp-dev \
        libicu-dev \
        libjpeg-dev \
        libjpeg62-turbo-dev \
        liblz4-dev \
        libmagickwand-dev \
        libpng-dev \
        libpq-dev \
        libreadline-dev \
        libsqlite3-dev \
        libssh2-1-dev \
        libwebp-dev \
        libxml2-dev \
        libxpm-dev \
        libzip-dev \
        libzstd-dev \
        libuv1-dev \
        postgresql-client \
        redis-tools \
        jq \
        tree \
        zlib1g-dev

# TSDuck build dependencies (needed by builder stages)
RUN set -xe && \
    DEBIAN_FRONTEND=noninteractive apt-get update -qq && \
    DEBIAN_FRONTEND=noninteractive apt-get install -yqq -o=Dpkg::Use-Pty=0 \
        g++ \
        make \
        cmake \
        locales-all \
        flex \
        bison \
        dos2unix \
        zip \
        dpkg-dev \
        openssl \
        libssl-dev \
        libedit-dev \
        pcscd \
        libpcsclite-dev \
        libcurl4-openssl-dev \
        librist-dev \
        libsrt-openssl-dev \
        libusb-1.0-0-dev

FROM toolchain AS base

ARG TARGETPLATFORM

# The project's FFmpeg build replaces Debian's package at the path the native
# execution daemon allows; its shared-library needs come from the list the
# static image derived from the built binaries, and the Vulkan list adds the
# loader and Mesa's drivers that FFmpeg loads with dlopen for libplacebo.
ARG FFMPEG_IMAGE
RUN test "$FFMPEG_IMAGE" != scratch || { echo 'FFMPEG_IMAGE is required. Use php scripts/build-application.php, which fills it from the tooling image catalog.' >&2; exit 1; }
COPY --from=ffmpeg-dist /usr/local/bin/ffmpeg /usr/local/bin/ffprobe /usr/bin/
# Dolby Vision known-answer clips (a PQ reference and its profile 5 and 8.1
# encodes) for the media tests of the libplacebo conversion.
COPY --from=ffmpeg-dist /opt/baander/dolby-vision/ /opt/baander/dolby-vision/
COPY docker/ffmpeg/runtime-packages.txt /opt/baander/ffmpeg-runtime-packages.txt
COPY docker/ffmpeg/vulkan-runtime-packages.txt /opt/baander/ffmpeg-vulkan-runtime-packages.txt
RUN set -xe && \
    DEBIAN_FRONTEND=noninteractive apt-get update -qq && \
    grep -hv '^#' /opt/baander/ffmpeg-runtime-packages.txt /opt/baander/ffmpeg-vulkan-runtime-packages.txt | DEBIAN_FRONTEND=noninteractive xargs apt-get install -yqq -o=Dpkg::Use-Pty=0 && \
    rm -rf /var/lib/apt/lists/*

# The Blu-ray library is the project's rebuild of Debian's 1.3.4 source
# (builder-libbluray above): the stock version lacks the upstream fixes to
# its navigation parsers, entry-point lookups and graphics decoders that a
# crafted disc backup reaches through every disc consumer. The rebuild's
# version sorts above Debian's binary version, so installing it here is an
# upgrade of the package the list above installed, and it keeps the soname
# and file layout that list, the runtime gate and the linked Java archives
# rely on.
COPY --from=builder-libbluray /opt/baander/libbluray-packages/libbluray2_*.deb /tmp/libbluray-package/
RUN set -xe && \
    DEBIAN_FRONTEND=noninteractive apt-get update -qq && \
    DEBIAN_FRONTEND=noninteractive apt-get install -yqq -o=Dpkg::Use-Pty=0 /tmp/libbluray-package/libbluray2_*.deb && \
    rm -rf /var/lib/apt/lists/* /tmp/libbluray-package

# Build the disc metadata reader and the DVD and Blu-ray menu runtime against
# the same libraries as the worker.
FROM base AS builder-disc-probe
# The development package is the rebuild's, so the checks below compile and run
# against the patched library, not Debian's.
COPY --from=builder-libbluray /opt/baander/libbluray-packages/libbluray-dev_*.deb /tmp/libbluray-package/
RUN set -xe && \
    DEBIAN_FRONTEND=noninteractive apt-get update -qq && \
    DEBIAN_FRONTEND=noninteractive apt-get install -yqq --no-install-recommends -o=Dpkg::Use-Pty=0 \
        g++ libdvdnav-dev libdvdread-dev pkg-config zlib1g-dev /tmp/libbluray-package/libbluray-dev_*.deb && \
    rm -rf /var/lib/apt/lists/* /tmp/libbluray-package
COPY packages/baander-disc-runtime /usr/src/baander-disc-runtime
RUN make -C /usr/src/baander-disc-runtime OUTPUT=/opt/baander/bin/baander-disc-probe check

# Link the Java runtime that BD-J disc menus run on. libbluray starts the JVM
# inside the menu runtime's process and patches java.base and java.desktop with
# its own classes, which also reach java.rmi and java.xml. jlink adds the three
# modules those four require and leaves out the rest of the JDK. The module
# image carries no class-data archive: HotSpot disables class-data sharing when
# java.base is patched. The launcher exists only for the gate and is deleted.
FROM base AS builder-java-runtime
RUN set -xe && \
    DEBIAN_FRONTEND=noninteractive apt-get update -qq && \
    DEBIAN_FRONTEND=noninteractive apt-get install -yqq --no-install-recommends -o=Dpkg::Use-Pty=0 \
        libbluray-bdj openjdk-21-jdk-headless && \
    rm -rf /var/lib/apt/lists/*
COPY scripts/java-runtime-gate.sh /usr/local/bin/java-runtime-gate
RUN set -xe && \
    JDK="/usr/lib/jvm/java-21-openjdk-$(dpkg --print-architecture)" && \
    "$JDK/bin/jlink" --add-modules java.base,java.desktop,java.rmi,java.xml \
        --strip-debug --no-man-pages --no-header-files --compress zip-9 \
        --output /opt/baander/java && \
    mkdir -p /opt/baander/java-archives /opt/baander/java-notices && \
    cp /usr/share/java/libbluray-j2se-*.jar /usr/share/java/libbluray-awt-j2se-*.jar /opt/baander/java-archives/ && \
    cp /usr/share/doc/libbluray-bdj/copyright /opt/baander/java-notices/libbluray-bdj && \
    cp /usr/share/doc/openjdk-21-jre-headless/copyright /opt/baander/java-notices/openjdk-21 && \
    chmod +x /usr/local/bin/java-runtime-gate && \
    java-runtime-gate link /opt/baander/java /opt/baander/java-archives "$JDK" && \
    rm -rf /opt/baander/java/bin

# -----------------------------------------------------------------------------
# Stage 2a: builder-php
# PHP core extensions, liburing, PECL extensions, and Composer.
# Runs in parallel with builder-swoole and builder-tsduck.
# -----------------------------------------------------------------------------
FROM toolchain AS builder-php

ARG LIBURING_VERSION
ARG LIBURING_SHA256

# Configure PHP extensions
RUN set -xe && \
    docker-php-ext-configure gd --with-webp --with-jpeg --with-xpm --with-freetype && \
    docker-php-ext-configure pgsql -with-pgsql=/usr/local/pgsql && \
    docker-php-ext-configure intl

# Install PHP core extensions.
RUN set -xe && \
    docker-php-ext-install -j "$(nproc)" \
      exif \
      ffi \
      gd \
      gettext \
      gmp \
      intl \
      pcntl \
      pdo_pgsql \
      pgsql \
      sockets \
      zip \
      shmop \
      sysvmsg

# Compile liburing from source.
COPY scripts/retain-build-evidence.php /usr/local/bin/retain-build-evidence.php
RUN set -xe && \
    curl -fsSL "https://github.com/axboe/liburing/archive/refs/tags/liburing-${LIBURING_VERSION}.tar.gz" -o "liburing-${LIBURING_VERSION}.tar.gz" && \
    echo "${LIBURING_SHA256}  liburing-${LIBURING_VERSION}.tar.gz" | sha256sum -c - && \
    tar zxf liburing-${LIBURING_VERSION}.tar.gz && \
    cd liburing-liburing-${LIBURING_VERSION} && \
    ./configure && \
    make -j$(nproc) install && \
    cd .. && \
    php /usr/local/bin/retain-build-evidence.php collect \
        --output /tmp/build-evidence-php --id liburing --name liburing \
        --version "${LIBURING_VERSION}" --source-dir "liburing-liburing-${LIBURING_VERSION}" \
        --source-url "https://github.com/axboe/liburing/archive/refs/tags/liburing-${LIBURING_VERSION}.tar.gz" \
        --source-archive "liburing-${LIBURING_VERSION}.tar.gz" \
        --artifact '/usr/lib/liburing*' && \
    rm -rf "liburing-liburing-${LIBURING_VERSION}" && rm -f "liburing-${LIBURING_VERSION}.tar.gz"

# Install PECL extensions from release archives pinned by version and SHA-256.
# Each archive holds package.xml beside a <name>-<version>/ source directory;
# both land in /tmp/pecl/<name>, the layout `pecl bundle` produced.
# /tmp/pecl is a tmpfs private to this RUN: the build trees stay out of the
# layer, and nothing in them is reused. A shared cache mount let concurrent
# builds on one builder delete each other's trees while they compiled.
RUN --mount=type=tmpfs,target=/tmp/pecl \
    set -e \
    && for archive in \
        'imagick 3.8.1 3a3587c0a524c17d0dad9673a160b90cd776e836838474e173b549ed864352ee' \
        'igbinary 3.2.17RC1 91da821443db125282a6aea039f24588dd28ff5d71e8187f6ecc41165bceafbc' \
        'redis 6.3.0 0d5141f634bd1db6c1ddcda053d25ecf2c4fc1c395430d534fd3f8d51dd7f0b5' \
        'mailparse 3.2.0 cc5111ae17bfa36efcc5ef23dcf75b6501593ac264c196aad3e39cd4ad765332' \
        'inotify 3.0.1 fbb7240abae502ea8f4b3c68264c6425fb46647402a8f93916482845394ad124' \
        'excimer 1.2.6 7b5fe1f68f2b1a62bd0394d4bf165eafe6b7ceb3fc20ab885e733d356db0d034' \
        'yaml 2.3.0 bc8404807a3a4dc896b310af21a7f8063aa238424ff77f27eb6ffa88b5874b8a' \
        'uv 0.3.1 1b18d961543f76eebae300893987b3f198874d9f039cf472ac6257f85a28db77'; do \
        set -- $archive; \
        curl -fsSL "https://pecl.php.net/get/$1-$2.tgz" -o "/tmp/pecl/$1.tgz"; \
        echo "$3  /tmp/pecl/$1.tgz" | sha256sum -c -; \
        mkdir "/tmp/pecl/$1"; \
        tar -xzf "/tmp/pecl/$1.tgz" -C "/tmp/pecl/$1" --strip-components=1 "$1-$2"; \
        tar -xzf "/tmp/pecl/$1.tgz" -C "/tmp/pecl/$1" package.xml; \
    done \
    && set -x \
    # imagick
    && docker-php-ext-configure /tmp/pecl/imagick \
    && docker-php-ext-install -j$(nproc) /tmp/pecl/imagick \
    # igbinary
    && docker-php-ext-configure /tmp/pecl/igbinary \
    && docker-php-ext-install -j$(nproc) /tmp/pecl/igbinary \
    # redis
    && docker-php-ext-configure /tmp/pecl/redis --enable-redis-igbinary --enable-redis-lzf --enable-redis-zstd --with-liblz4 \
    && docker-php-ext-install -j$(nproc) /tmp/pecl/redis \
    # mailparse
    && docker-php-ext-configure /tmp/pecl/mailparse \
    && docker-php-ext-install -j$(nproc) /tmp/pecl/mailparse \
    # inotify
    && docker-php-ext-configure /tmp/pecl/inotify \
    && docker-php-ext-install -j$(nproc) /tmp/pecl/inotify \
    # excimer
    && docker-php-ext-configure /tmp/pecl/excimer \
    && docker-php-ext-install -j$(nproc) /tmp/pecl/excimer \
    # yaml
    && docker-php-ext-configure /tmp/pecl/yaml \
    && docker-php-ext-install -j$(nproc) /tmp/pecl/yaml \
    # uv
    && docker-php-ext-configure /tmp/pecl/uv \
    && docker-php-ext-install -j$(nproc) /tmp/pecl/uv \
    && for extension in imagick igbinary redis mailparse inotify excimer yaml uv; do \
        php /usr/local/bin/retain-build-evidence.php collect \
            --output /tmp/build-evidence-php --id "pecl-${extension}" --name "${extension}" \
            --source-dir "/tmp/pecl/${extension}" --package-xml "/tmp/pecl/${extension}/package.xml" \
            --source-url "https://pecl.php.net/package/${extension}" --source-archive "/tmp/pecl/${extension}.tgz" \
            --artifact "/usr/local/lib/php/extensions/*/${extension}.so"; \
    done

RUN set -xe && \
    docker-php-source extract && \
    php /usr/local/bin/retain-build-evidence.php collect \
        --output /tmp/build-evidence-php --id php --name PHP \
        --version "${PHP_VERSION}" --source-dir /usr/src/php \
        --source-url "${PHP_URL}" --source-archive /usr/src/php.tar.xz \
        --artifact '/usr/local/bin/php*' \
        --artifact /usr/local/lib/libphp.so \
        --artifact '/usr/local/lib/php/extensions/*/exif.so' \
        --artifact '/usr/local/lib/php/extensions/*/ffi.so' \
        --artifact '/usr/local/lib/php/extensions/*/gd.so' \
        --artifact '/usr/local/lib/php/extensions/*/gettext.so' \
        --artifact '/usr/local/lib/php/extensions/*/gmp.so' \
        --artifact '/usr/local/lib/php/extensions/*/intl.so' \
        --artifact '/usr/local/lib/php/extensions/*/pcntl.so' \
        --artifact '/usr/local/lib/php/extensions/*/pdo_pgsql.so' \
        --artifact '/usr/local/lib/php/extensions/*/pgsql.so' \
        --artifact '/usr/local/lib/php/extensions/*/sockets.so' \
        --artifact '/usr/local/lib/php/extensions/*/zip.so' \
        --artifact '/usr/local/lib/php/extensions/*/shmop.so' \
        --artifact '/usr/local/lib/php/extensions/*/sysvmsg.so' \
        --artifact '/usr/local/lib/php/extensions/*/sodium.so' && \
    docker-php-source delete

# Install Composer from official image
COPY --from=composer:2.11.1@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0 /usr/bin/composer /usr/bin/composer
RUN chmod +x /usr/bin/composer

# -----------------------------------------------------------------------------
# Stage 2b: builder-swoole
# Swoole extension with io_uring support.
# Builds liburing first (small, ~30s) then Swoole.
# Runs in parallel with builder-php and builder-tsduck.
# -----------------------------------------------------------------------------
FROM toolchain AS builder-swoole

ARG LIBURING_VERSION
ARG LIBURING_SHA256
ARG SWOOLE_VERSION=6.2.4
ARG SWOOLE_SHA256=cb41348708cb3a360672cd4ffe84b9a6b4efee61773be7d76a11c39949b95334

# Compile liburing (duplicated — avoids cross-stage dependency, ~30s build)
RUN set -xe && \
    curl -fsSL "https://github.com/axboe/liburing/archive/refs/tags/liburing-${LIBURING_VERSION}.tar.gz" -o "liburing-${LIBURING_VERSION}.tar.gz" && \
    echo "${LIBURING_SHA256}  liburing-${LIBURING_VERSION}.tar.gz" | sha256sum -c - && \
    tar zxf liburing-${LIBURING_VERSION}.tar.gz && \
    cd liburing-liburing-${LIBURING_VERSION} && \
    ./configure && \
    make -j$(nproc) install && \
    cd .. && \
    rm -rf "liburing-liburing-${LIBURING_VERSION}" && rm -f "liburing-${LIBURING_VERSION}.tar.gz"

# Install sockets extension (required by Swoole's --enable-sockets)
RUN set -xe && \
    docker-php-ext-install -j "$(nproc)" sockets

# Match the exact native API required by Composer and the Swoole bundle stubs.
# Install Swoole from its PECL release archive with custom flags.
# Keep the async thread file backend: io_uring requires syscalls denied by the
# deployment container's default seccomp profile and has no runtime fallback.
COPY scripts/retain-build-evidence.php /usr/local/bin/retain-build-evidence.php
RUN set -xe && \
    curl -fsSL "https://pecl.php.net/get/swoole-${SWOOLE_VERSION}.tgz" -o /tmp/swoole.tgz && \
    echo "${SWOOLE_SHA256}  /tmp/swoole.tgz" | sha256sum -c - && \
    mkdir /tmp/swoole && \
    tar -xzf /tmp/swoole.tgz -C /tmp/swoole --strip-components=1 "swoole-${SWOOLE_VERSION}" && \
    tar -xzf /tmp/swoole.tgz -C /tmp/swoole package.xml && \
    php /usr/local/bin/retain-build-evidence.php collect \
        --output /tmp/build-evidence-swoole --id swoole --name Swoole \
        --source-dir /tmp/swoole --package-xml /tmp/swoole/package.xml \
        --source-url "https://pecl.php.net/get/swoole-${SWOOLE_VERSION}.tgz" --source-archive /tmp/swoole.tgz \
        --artifact '/usr/local/lib/php/extensions/*/swoole.so' && \
    docker-php-ext-configure /tmp/swoole \
        --enable-swoole-thread \
        --enable-sockets \
        --enable-swoole-curl \
        --enable-cares \
        --enable-swoole-pgsql \
        --enable-swoole-sqlite \
        --enable-zstd && \
    docker-php-ext-install -j "$(nproc)" /tmp/swoole && \
    php -r 'if (phpversion("swoole") !== $argv[1]) { exit(1); }' "${SWOOLE_VERSION}" && \
    rm -rf /tmp/swoole /tmp/swoole.tgz

# -----------------------------------------------------------------------------
# Stage 2c: builder-tsduck
# TSDuck MPEG-TS toolkit (C++ library + CLI tools for PHP FFI bindings).
# Runs in parallel with builder-php and builder-swoole.
# -----------------------------------------------------------------------------
FROM toolchain AS builder-tsduck

ARG TARGETARCH
ARG TSDUCK_VERSION=v3.43-4549
ARG TSDUCK_COMMIT=a88644421b7a576fce1e9fde412459bc5cde6d43
# The VATek and Dektec plugins build against these SDK releases. TSDuck's
# scripts/vatek-config.sh would otherwise ask GitHub's API, without a token, for the latest
# vatek_sdk_2 release, and scripts/dtapi-config.sh would take whichever LinuxSDK tarball
# dektec.com's SDK page links first; both download unverified. Each script takes the
# tarball its link names instead (bin/vatek/bin-tarball, bin/dektec-tarball) and expands
# it (bin/vatek/install, bin/LinuxSDK). Neither vendor publishes a digest. If a vendor stops
# serving its file, the download fails here: move both values to the release it then
# serves. TSDUCK_HARDWARE_SDKS=false builds TSDuck without both plugins and downloads
# neither SDK, for build machines that cannot reach the vendors.
ARG VATEK_SDK_VERSION=3.12.1
ARG VATEK_SDK_SHA256=95708c32d30284c1244d7956e663d6224a74cb388ec532f75eb9b94f7d678385
ARG DEKTEC_SDK_VERSION=2026.12.0
ARG DEKTEC_SDK_SHA256=1902287a0c4214801b0256c0ccbea3ac349b63eb00842c21369418c32e4a6681
ARG TSDUCK_HARDWARE_SDKS=true

# Build TSDuck from source (shared library + CLI tools for PHP FFI bindings)
RUN set -xe && \
    git clone --depth 1 --branch ${TSDUCK_VERSION} https://github.com/tsduck/tsduck.git /tmp/tsduck-src && \
    test "$(git -C /tmp/tsduck-src rev-parse HEAD)" = "${TSDUCK_COMMIT}" && \
    case "${TSDUCK_HARDWARE_SDKS}:${TARGETARCH}" in \
        true:amd64) \
            sdks="" && \
            vatek="VATek-Linux-x86_64-${VATEK_SDK_VERSION}.tgz" && \
            mkdir -p /tmp/tsduck-src/bin/vatek && \
            curl -fsSL "https://github.com/VisionAdvanceTechnologyInc/vatek_sdk_2/releases/download/v${VATEK_SDK_VERSION}/${vatek}" -o "/tmp/tsduck-src/bin/vatek/${vatek}" && \
            echo "${VATEK_SDK_SHA256}  /tmp/tsduck-src/bin/vatek/${vatek}" | sha256sum -c - && \
            ln -s "${vatek}" /tmp/tsduck-src/bin/vatek/bin-tarball && \
            dektec="LinuxSDK_v${DEKTEC_SDK_VERSION}.tar.gz" && \
            curl -fsSL "https://www.dektec.com/products/SDK/DTAPI/Downloads/${dektec}" -o "/tmp/tsduck-src/bin/${dektec}" && \
            echo "${DEKTEC_SDK_SHA256}  /tmp/tsduck-src/bin/${dektec}" | sha256sum -c - && \
            ln -s "${dektec}" /tmp/tsduck-src/bin/dektec-tarball ;; \
        true:arm64) \
            echo "TSDUCK_HARDWARE_SDKS=true: the vendor SDKs are x86-64 only; building arm64 TSDuck without them." && \
            sdks="NODTAPI=true NOVATEK=true" ;; \
        true:*) echo "Unsupported TSDuck hardware SDK architecture: ${TARGETARCH}" >&2 && exit 1 ;; \
        false:*) sdks="NODTAPI=true NOVATEK=true" ;; \
        *) echo "TSDUCK_HARDWARE_SDKS must be true or false" >&2 && exit 1 ;; \
    esac && \
    cd /tmp/tsduck-src && \
    make -j$(nproc) NOSTATIC=true NOJAVA=true NOPYTHON=true NOPHP=true $sdks CXXFLAGS_EXTRA="-Wno-restrict -Wno-deprecated-copy" && \
    make -j$(nproc) NOTEST=true $sdks -C src install-tools && \
    ldconfig

COPY scripts/retain-build-evidence.php /usr/local/bin/retain-build-evidence.php
RUN set -e; \
    set --; \
    for source in /tmp/tsduck-src/src/tstools/ts*.cpp; do \
        tool="/usr/bin/$(basename "$source" .cpp)"; \
        if [ -f "$tool" ]; then set -- "$@" --artifact "$tool"; fi; \
    done; \
    php /usr/local/bin/retain-build-evidence.php collect \
    --output /tmp/build-evidence-tsduck --id tsduck --name TSDuck \
    --version "${TSDUCK_VERSION}" --source-dir /tmp/tsduck-src \
    --source-url https://github.com/tsduck/tsduck.git \
    --source-revision "$(git -C /tmp/tsduck-src rev-parse HEAD)" \
    --metadata hardware_sdks="$(if [ "${TSDUCK_HARDWARE_SDKS}" = true ] && [ "${TARGETARCH}" = amd64 ]; then echo true; else echo false; fi)" \
    --metadata vatek_sdk_version="${VATEK_SDK_VERSION}" \
    --metadata vatek_sdk_sha256="${VATEK_SDK_SHA256}" \
    --metadata dektec_sdk_version="${DEKTEC_SDK_VERSION}" \
    --metadata dektec_sdk_sha256="${DEKTEC_SDK_SHA256}" \
    --artifact '/usr/lib/libtsduck*' --artifact '/usr/lib/libtscore*' "$@"

# -----------------------------------------------------------------------------
# Stage 3: builder
# Merges compiled artifacts from all parallel builder stages.
# Fast — only COPY operations, no compilation.
# -----------------------------------------------------------------------------
FROM base AS builder

# Merge PHP extensions from builder-php and builder-swoole
COPY --from=builder-php /usr/local/lib/php/ /usr/local/lib/php/
COPY --from=builder-php /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
COPY --from=builder-swoole /usr/local/lib/php/ /usr/local/lib/php/
COPY --from=builder-swoole /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/

# Copy liburing shared libraries
COPY --from=builder-php /usr/local/lib/liburing* /usr/local/lib/
COPY --from=builder-php /usr/lib/liburing* /usr/lib/

# Copy TSDuck shared libraries and CLI tools
COPY --from=builder-tsduck /usr/lib/libtsduck* /usr/lib/
COPY --from=builder-tsduck /usr/lib/libtscore* /usr/lib/
COPY --from=builder-tsduck /usr/bin/ts* /usr/bin/

# Copy Composer
COPY --from=builder-php /usr/bin/composer /usr/bin/composer

# Update linker cache for copied libraries
RUN ldconfig

FROM builder AS application-evidence

COPY scripts/retain-build-evidence.php /usr/local/bin/retain-build-evidence.php
COPY --from=builder-php /tmp/build-evidence-php /tmp/build-evidence-php
COPY --from=builder-swoole /tmp/build-evidence-swoole /tmp/build-evidence-swoole
COPY --from=builder-tsduck /tmp/build-evidence-tsduck /tmp/build-evidence-tsduck
COPY --from=builder-libbluray /tmp/build-evidence-libbluray /tmp/build-evidence-libbluray
RUN php /usr/local/bin/retain-build-evidence.php phar \
        --output /tmp/build-evidence-tools --id composer --name Composer \
        --archive /usr/bin/composer --artifact /usr/bin/composer && \
    php /usr/local/bin/retain-build-evidence.php finalize \
        --output /usr/share/baander-build-evidence \
        --input /tmp/build-evidence-php --input /tmp/build-evidence-swoole \
        --input /tmp/build-evidence-tsduck --input /tmp/build-evidence-tools \
        --input /tmp/build-evidence-libbluray

# -----------------------------------------------------------------------------
# Stage 4: runtime
# Adds compiled artifacts and runtime libraries to the common base.
# Build tools and development libraries installed in base remain in this image.
# -----------------------------------------------------------------------------
FROM base AS runtime

# Runtime ARGs
ARG HOST_UID=1000
ARG HOST_GID=1000
ARG INSIDE_DOCKER_CONTAINER=1

ARG APP_HOME
RUN test -n "$APP_HOME" || { echo 'APP_HOME is required. Use php scripts/build-application.php --target production --tag baander:local' >&2; exit 1; }
ENV APP_HOME=${APP_HOME} \
    USERNAME=www-data \
    INSIDE_DOCKER_CONTAINER=$INSIDE_DOCKER_CONTAINER \
    COMPOSER_ALLOW_SUPERUSER=1

# Install additional runtime library packages.
RUN set -xe && \
    DEBIAN_FRONTEND=noninteractive apt-get update -qq && \
    DEBIAN_FRONTEND=noninteractive apt-get install -yqq -o=Dpkg::Use-Pty=0 \
        ca-certificates \
        cron \
        curl \
        wget \
        nano \
        procps \
        sudo \
        gnupg \
        supervisor \
        unzip \
        iputils-ping \
        postgresql-client \
        redis-tools \
        jq \
        tree \
        git \
        # Runtime library packages for compiled extensions
        libpq5 \
        libssl3t64 \
        libmagickwand-7.q16-10 \
        libjpeg62-turbo \
        libpng16-16t64 \
        libwebp7 \
        libxpm4 \
        libfreetype6 \
        libgmp10 \
        libzip5 \
        libbrotli1 \
        liblz4-1 \
        libzstd1 \
        zlib1g \
        libcurl4t64 \
        libxml2 \
        libicu76 \
        libsqlite3-0 \
        libyaml-0-2 \
        libuv1t64 \
        libc-ares2 \
        libssh2-1t64 \
        # libavif runtime
        libavif16 \
        # TSDuck runtime dependencies
        libedit2 \
        libpcsclite1 \
        librist4 \
        libsrt1.5-openssl \
        # Intel QSV / VAAPI and AMD VAAPI; Mesa's VAAPI driver serves AMD GPUs.
        # The oneVPL dispatcher links into FFmpeg; iHD serves Intel VAAPI and QSV. Debian has both for x86 only.
        $(test "$(dpkg --print-architecture)" != amd64 || echo libvpl2 intel-media-va-driver) \
        libva2 \
        libdrm2 \
        mesa-va-drivers \
        vainfo \
        && rm -rf /var/lib/apt/lists/* && \
    apt-get clean

# The disc binaries land ahead of the gates: the disc library gate resolves
# their libbluray.so.2 together with FFmpeg's.
COPY --from=builder-disc-probe /opt/baander/bin/baander-disc-probe /opt/baander/bin/baander-disc-menu /usr/bin/

# The project FFmpeg must list every accelerator and hardware encoder the
# application can select, and the DVD and Blu-ray title inputs, and resolve all
# of its shared objects here, where the runtime libraries are installed.
# The disc library gate holds the same line for the rebuilt library: the
# installed package is the rebuilt version, every disc consumer resolves
# libbluray.so.2 to it, and the decryption libraries the images state they
# ship are installed.
COPY scripts/ffmpeg-capability-gate.sh /usr/local/bin/ffmpeg-capability-gate
COPY scripts/disc-library-gate.sh /usr/local/bin/disc-library-gate
COPY docker/ffmpeg/expected-capabilities.txt /opt/baander/ffmpeg-expected-capabilities.txt
COPY docker/ffmpeg/disc/expected-capabilities.txt /opt/baander/ffmpeg-disc-capabilities.txt
RUN chmod +x /usr/local/bin/ffmpeg-capability-gate /usr/local/bin/disc-library-gate && \
    ffmpeg-capability-gate /usr/bin/ffmpeg /opt/baander/ffmpeg-expected-capabilities.txt && \
    ffmpeg-capability-gate /usr/bin/ffmpeg /opt/baander/ffmpeg-disc-capabilities.txt && \
    disc-library-gate image

# Copy compiled PHP extensions (entire directory tree)
COPY --from=builder /usr/local/lib/php/ /usr/local/lib/php/

# Copy extension .ini configuration files
COPY --from=builder /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/

# Standalone images carry the CLI opcode cache settings; development mounts
# may replace php.ini without disabling the shared runtime configuration.
RUN cp /usr/local/etc/php/php.ini-development /usr/local/etc/php/php.ini
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/baander-opcache.ini
# conf.d is read after php.ini, so the URL wrappers stay off under whichever
# php.ini an image built on this stage installs or a deployment mounts.
COPY docker/php/url-wrappers.ini /usr/local/etc/php/conf.d/baander-url-wrappers.ini
RUN php -r '\
    $probe = tempnam(sys_get_temp_dir(), "baander-opcache-"); \
    try { \
        file_put_contents($probe, "<?php return 42;\n"); \
        touch($probe, time() - 10); \
        if (!(opcache_get_status(false)["opcache_enabled"] ?? false) \
            || !opcache_compile_file($probe) || !opcache_is_script_cached($probe)) { \
            throw new RuntimeException("CLI OPcache must cache scripts in the runtime image."); \
        } \
    } finally { unlink($probe); }'

# Copy compiled liburing shared libraries
COPY --from=builder /usr/local/lib/liburing* /usr/local/lib/
COPY --from=builder /usr/lib/liburing* /usr/lib/

# Copy TSDuck shared libraries and CLI tools
COPY --from=builder /usr/lib/libtsduck* /usr/lib/
COPY --from=builder /usr/lib/libtscore* /usr/lib/
COPY --from=builder /usr/bin/ts* /usr/bin/

# Update linker cache for copied libraries
RUN ldconfig

# A process role that loads less than the default configuration (docker/php/roles.php)
# starts with `php -n -c` and reads only its role ini. The generator writes each one from
# this stage's php.ini, its settings files and the role's extension loaders, then gates it:
# the file loads without a diagnostic, with exactly the static extensions and the role's,
# OPcache as the role sets it, the URL wrappers off and the default memory limit. Every
# later stage that changes php.ini or conf.d (dev, production, ci and dev-runtime) runs the
# generator again after its last such change; worker and dev-operator change neither and
# keep production's role inis.
COPY docker/php/roles.php docker/php/role-inis.php /opt/baander/php/
RUN php /opt/baander/php/role-inis.php /usr/local/etc/php/roles

# The log agent indexes retained records and reads gzip/ZIP archives, under the default
# configuration and under its role ini.
RUN for options in '' '-n -c /usr/local/etc/php/roles/log-agent.ini'; do \
        php $options -r 'foreach (["curl", "mbstring", "sqlite3", "xml", "zip", "zlib"] as $name) { if (!extension_loaded($name)) { throw new RuntimeException("Missing log viewer extension: " . $name); } } $db = new SQLite3(":memory:"); $db->exec("CREATE VIRTUAL TABLE logs USING fts5(message, tokenize=trigram)");' || exit 1; \
    done

# Set up user permissions
RUN set -xe && \
    mkdir -p ${APP_HOME}/public && \
    mkdir -p /home/${USERNAME} && \
    chown ${USERNAME}:${USERNAME} /home/${USERNAME} && \
    usermod -o -u ${HOST_UID} ${USERNAME} -d /home/${USERNAME} && \
    groupmod -o -g ${HOST_GID} ${USERNAME} && \
    chown -R ${USERNAME}:${USERNAME} ${APP_HOME}

# Web and worker roles run as foreground container processes.
COPY --chmod=755 ./docker/general/start-web.sh ./docker/general/start-worker.sh ./docker/general/start-operator.sh /usr/local/bin/

# Set working directory
WORKDIR ${APP_HOME}

# Switch to app user
USER ${USERNAME}

CMD ["/usr/local/bin/start-web.sh"]

# -----------------------------------------------------------------------------
# Stage 5: dev
# Development target. Adds Node.js, Xdebug, CA certificates, and debug aliases.
# Designed for use with docker-compose volume mount workflow.
# -----------------------------------------------------------------------------
FROM runtime AS dev

ENV APP_ENV=dev

ARG HOST_UID=1000
ARG HOST_GID=1000
ARG XDEBUG_CONFIG=main
ARG XDEBUG_VERSION=3.5.0
ARG XDEBUG_SHA256=f6daf55a5c7adadb07dd2af25ff78b1cc9b1c58d6cc442a463eba015b678aabf

ENV XDEBUG_CONFIG=$XDEBUG_CONFIG \
    XDEBUG_VERSION=$XDEBUG_VERSION

# Switch to root for setup
USER root

# Nothing in the production or worker images runs Node.js, so only this target and
# the ci and dev-runtime targets built on it carry it. It keeps the layout of
# Debian's nodejs package, so /usr/bin/node and the global npm and corepack under
# /usr/lib/node_modules stay where tooling expects them.
COPY --from=node-dist /usr/local/bin/node /usr/bin/node
COPY --from=node-dist /usr/local/lib/node_modules /usr/lib/node_modules
COPY --from=node-dist /usr/local/include/node /usr/include/node
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/bin/npm && \
    ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/bin/npx && \
    ln -s ../lib/node_modules/corepack/dist/corepack.js /usr/bin/corepack && \
    node --version && \
    corepack enable

# Copy Composer from builder
COPY --from=builder /usr/bin/composer /usr/bin/composer

# Install the release archive pinned by version and SHA-256, building in a
# RUN-private tmpfs for the same reason as the PECL extensions in builder-php.
RUN --mount=type=tmpfs,target=/tmp/pecl \
    set -xe && \
    curl -fsSL "https://pecl.php.net/get/xdebug-${XDEBUG_VERSION}.tgz" -o /tmp/pecl/xdebug.tgz && \
    echo "${XDEBUG_SHA256}  /tmp/pecl/xdebug.tgz" | sha256sum -c - && \
    mkdir /tmp/pecl/xdebug && \
    tar -xzf /tmp/pecl/xdebug.tgz -C /tmp/pecl/xdebug --strip-components=1 "xdebug-${XDEBUG_VERSION}" \
    && docker-php-ext-configure /tmp/pecl/xdebug \
    && docker-php-ext-install -j$(nproc) /tmp/pecl/xdebug

# Copy runtime entrypoint (disables Xdebug before supervisord starts)
COPY --chmod=755 ./docker/dev/entrypoint.sh /usr/local/bin/entrypoint.sh

# Copy Xdebug config directly to the correct location (one step)
COPY ./docker/dev/xdebug-main.ini /usr/local/etc/php/conf.d/xdebug.ini

# Copy Swoole config (runtime settings only — extension= is in the docker-php-ext-swoole.ini that docker-php-ext-install wrote)
COPY ./docker/dev/swoole-runtime.ini /usr/local/etc/php/conf.d/swoole-runtime.ini

# Set up HOST_UID/HOST_GID remapping
RUN set -xe && \
    usermod -o -u ${HOST_UID} www-data && \
    groupmod -o -g ${HOST_GID} www-data

# Set up bash aliases
RUN echo 'alias sf="php ${APP_HOME}/bin/console"' >> /home/www-data/.bashrc && \
    echo 'alias sf-dev="php ${APP_HOME}/bin/console app:serve"' >> /home/www-data/.bashrc && \
    echo '' >> /home/www-data/.bashrc && \
    echo '# ----- Xdebug quick toggle (entrypoint disables it at boot) -----' >> /home/www-data/.bashrc && \
    echo 'alias debug-on="sed -i \"s/^;zend_extension/zend_extension/\" /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini; sed -i \"s/^xdebug\\.mode.*/xdebug.mode = debug,develop/\" /usr/local/etc/php/conf.d/xdebug.ini; echo \"Xdebug ON — restart Swoole or start a new PHP process to activate\""' >> /home/www-data/.bashrc && \
    echo 'alias debug-off="sed -i \"s/^zend_extension/;zend_extension/\" /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini; sed -i \"s/^xdebug\\.mode.*/xdebug.mode = off/\" /usr/local/etc/php/conf.d/xdebug.ini; echo \"Xdebug OFF — restart Swoole or start a new PHP process to take effect\""' >> /home/www-data/.bashrc

# Make xdebug conf.d directory and ini files writable by www-data (for entrypoint sed toggle)
RUN chown www-data:www-data /usr/local/etc/php/conf.d && \
    chown www-data:www-data /usr/local/etc/php/conf.d/xdebug.ini /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini

# The role inis repeat php.ini and conf.d, so they are written and gated again with this
# stage's settings files. No role loads Xdebug, so the entrypoint's toggle does not reach them.
RUN php /opt/baander/php/role-inis.php /usr/local/etc/php/roles

# Switch back to app user
USER www-data

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/local/bin/start-web.sh"]

# -----------------------------------------------------------------------------
# Stage 6: production
# Production target. Copies source and installs Composer dependencies.
# Designed for standalone use (CI deploys, image registry pushes).
# When used with docker-compose.yml volume mount, host files overlay this.
# -----------------------------------------------------------------------------
FROM runtime AS production

ARG BAANDER_SOURCE_REVISION
LABEL org.opencontainers.image.revision="${BAANDER_SOURCE_REVISION}"

ENV APP_ENV=prod APP_DEBUG=0

# Switch to root to install the Composer executable.
USER root

# Copy Composer from builder (already installed there)
COPY --from=builder /usr/bin/composer /usr/bin/composer
COPY --from=application-evidence /usr/share/baander-build-evidence /usr/share/baander-build-evidence

# Path repositories, patches and application classes must exist before Composer
# resolves local packages and generates the optimized application autoloader.
COPY --chown=www-data:www-data . ${APP_HOME}/
COPY --chown=www-data:www-data .env.example ${APP_HOME}/.env

# Standalone production must not inherit development error-display settings.
# Never ship a cache generated in the build context's environment.
# Every PHP process in the image reads the same memory_limit from conf.d, or from a role ini
# written from it: the web server's memory check measures each worker against it.
# php.ini-production's default of 128M is too small for a web worker. The worker supervisor
# passes its own limits to its children with -d.
RUN cp /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini && \
    printf 'memory_limit=512M\n' > /usr/local/etc/php/conf.d/zz-baander-production-memory.ini && \
    rm -rf var/cache && \
    mkdir -p var/cache var/log && \
    chown www-data:www-data var var/cache var/log

# The role inis repeat php.ini and conf.d, so they are written and gated again from this
# stage's.
RUN php /opt/baander/php/role-inis.php /usr/local/etc/php/roles

# Dependency files and any later cache/assets generation belong to the app user.
USER www-data

# Auto-scripts boot Symfony for cache clearing and asset installation. Defer them
# until runtime configuration is available instead of warming a build-time kernel.
# A separate dump runs the Runtime plugin's autoload hook without post-install
# auto-scripts, so bin/console still receives vendor/autoload_runtime.php.
RUN COMPOSER_MEMORY_LIMIT=-1 composer install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts && \
    COMPOSER_MEMORY_LIMIT=-1 composer dump-autoload --no-dev --optimize --no-interaction && \
    COMPOSER_MEMORY_LIMIT=-1 composer --working-dir=scripts install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts --no-plugins && \
    rm -rf /home/www-data/.cache/composer packages/baander-dev-* packages/baander-*/tests tests/Support/Tooling tests/Tooling scripts/tests

# The application build identity: a content hash of the application tree, which the worker
# image inherits unchanged. A deployment compiles its container once per start into a shared
# cache, and only processes of the build that compiled it may boot from it.
USER root
RUN mkdir -p /usr/share/baander && \
    find . -path ./var -prune -o -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum | sha256sum | cut -d' ' -f1 \
        > /usr/share/baander/application-build
USER www-data

# Docker asks the running web server whether it is ready: /ready answers 200 when PostgreSQL
# and Redis do, the predicate app:health:check's exit code applies, and the probe starts no
# PHP process. 127.0.0.1 reaches the server listening on 0.0.0.0 or on ::. The probe passes
# only once the server answers, so the start period covers web's start, and Docker's start
# interval, 5 s by default, polls within it.
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD ["curl", "--fail", "--silent", "--show-error", "--noproxy", "*", "--max-time", "4", "http://127.0.0.1:9501/ready"]

CMD ["/usr/local/bin/start-web.sh"]

# The trusted deployment controller supplies immutable identity, explicit budgets
# and restart=no. No wrapper or init process may sit above the worker supervisor.
FROM production AS worker
# BD-J disc menus run inside the menu runtime's process on the linked Java
# runtime, with libbluray's Java archives copied from the stage that linked it:
# the libbluray-bdj package depends on a Debian JRE. libbluray starts the JVM
# with java.awt.headless=false, so the runtime's X11 AWT library loads without a
# display and needs libXi and libXtst; the runtime's sound and splash-screen
# libraries need libasound and libgif.
USER root
RUN set -xe && \
    DEBIAN_FRONTEND=noninteractive apt-get update -qq && \
    DEBIAN_FRONTEND=noninteractive apt-get install -yqq --no-install-recommends -o=Dpkg::Use-Pty=0 \
        libasound2t64 libgif7 libxi6 libxtst6 && \
    rm -rf /var/lib/apt/lists/*
COPY --from=builder-java-runtime /opt/baander/java /opt/baander/java
COPY --from=builder-java-runtime /opt/baander/java-archives/ /usr/share/java/
COPY --from=builder-java-runtime /opt/baander/java-notices/libbluray-bdj /usr/share/doc/libbluray-bdj/copyright
COPY --from=builder-java-runtime /opt/baander/java-notices/openjdk-21 /opt/baander/java/legal/debian-copyright
COPY scripts/java-runtime-gate.sh /usr/local/bin/java-runtime-gate
RUN chmod +x /usr/local/bin/java-runtime-gate && \
    java-runtime-gate image /opt/baander/java /usr/share/java
USER www-data
HEALTHCHECK NONE
STOPSIGNAL SIGTERM
ENTRYPOINT ["/usr/local/bin/start-worker.sh"]
CMD []

# -----------------------------------------------------------------------------
# Stage 7: ci
# CI target. Dev image with full source and dev dependencies baked in.
# Avoids Docker-out-of-Docker volume mount issues in CI pipelines.
# -----------------------------------------------------------------------------
FROM dev AS ci

USER root

# Validate both nginx configurations with the real binary in integration tests, and
# give the CI package store's tests the zstd command that `tar --zstd` runs.
RUN apt-get update -qq \
    && DEBIAN_FRONTEND=noninteractive apt-get install -yqq --no-install-recommends nginx zstd \
    && rm -rf /var/lib/apt/lists/*

# Copy PHP config with higher memory limit for CI
COPY ./docker/dev/php.ini /usr/local/etc/php/conf.d/zzz-baander.ini

# Copy full source tree
COPY --chown=www-data:www-data . ${APP_HOME}/
COPY --chown=www-data:www-data .env.example ${APP_HOME}/.env

# PHPUnit's isolated child processes read PHP ini rather than the parent's -d flags.
# Give them the same memory ceiling as the sharded runner, and leave writable
# cache and coverage directories for the unprivileged test process.
RUN COMPOSER_MEMORY_LIMIT=-1 composer install --optimize-autoloader --no-interaction --no-progress \
    && composer tooling:autoload \
    && mkdir -p ${APP_HOME}/coverage \
    && printf 'memory_limit=512M\n' > /usr/local/etc/php/conf.d/zzzz-baander-ci-memory.ini \
    && chown -R www-data:www-data ${APP_HOME}/var ${APP_HOME}/coverage

# The role inis repeat php.ini and conf.d, so they are written and gated again from this
# stage's, with its memory limit.
RUN php /opt/baander/php/role-inis.php /usr/local/etc/php/roles

USER www-data

FROM node-dist AS dev-tools
RUN corepack enable && corepack prepare yarn@4.18.1 --activate && mkdir -p /work
WORKDIR /work

FROM dev AS dev-runtime
USER root
RUN printf 'memory_limit=512M\n' > /usr/local/etc/php/conf.d/zz-baander-development-memory.ini
# The role inis repeat php.ini and conf.d, so they are written and gated again with this
# stage's memory limit.
RUN php /opt/baander/php/role-inis.php /usr/local/etc/php/roles
COPY --chown=www-data:www-data . ${APP_HOME}/
COPY --chown=www-data:www-data .env.example ${APP_HOME}/.env
USER www-data
RUN COMPOSER_MEMORY_LIMIT=-1 composer install --optimize-autoloader --no-interaction --no-progress --no-scripts && \
    composer dump-autoload --optimize --no-interaction && \
    composer tooling:autoload

FROM ${OPERATOR_HELPER_IMAGE} AS operator-helper

FROM production AS dev-operator
USER root
ARG OPERATOR_HELPER_IMAGE
RUN test "$OPERATOR_HELPER_IMAGE" != scratch || { echo 'Use php scripts/build-application.php --target dev-operator --tag baander-operator:local' >&2; exit 1; }
COPY --from=operator-helper /usr/local/bin/docker /usr/local/bin/docker
COPY --from=operator-helper /usr/local/libexec/docker/cli-plugins /usr/local/libexec/docker/cli-plugins
COPY --chmod=755 ./docker/general/start-installer.sh /usr/local/bin/start-installer.sh
HEALTHCHECK NONE
ENTRYPOINT ["/usr/local/bin/start-operator.sh"]
CMD []
