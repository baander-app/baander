#!/usr/bin/env bash
# Rebuilds the workspace's external static libraries that were compiled without
# position-independent code, so the shared FFmpeg libraries for the Qt client
# can link the same dependency set as ffmpeg-final.
#
# Runs in the qt-media-pic-deps Docker stage with the pinned source archives in
# FFMPEG_PACKAGES and ffmpeg-final's /usr/src/ffmpeg-build-script/workspace.
set -euo pipefail

WORKSPACE=${FFMPEG_WORKSPACE:-/usr/src/ffmpeg-build-script/workspace}
PACKAGES=${FFMPEG_PACKAGES:-/usr/src/ffmpeg-build-script/packages}
BAC_SOURCE=${BAC_SOURCE:-/tmp/baander-audio-core}
EXTRA_ARCHIVES=${QT_MEDIA_EXTRA_ARCHIVES:-/build/qt-media-archives}
BUILD_DIR=${QT_MEDIA_PIC_BUILD_DIR:-/build/qt-media-pic}
SRC="$BUILD_DIR/src"
JOBS=${JOBS:-$(nproc 2>/dev/null || echo 2)}

rm -rf "$BUILD_DIR"
mkdir -p "$SRC"

# Prefer the distribution's nasm 2.16: the build-script workspace carries nasm
# 3.01, which stalls on the x86 assembly in this tree. The workspace still backs
# libtoolize/pkg-config when the base image lacks one.
export PATH="$PATH:$WORKSPACE/bin"
export PKG_CONFIG_PATH="$WORKSPACE/lib/pkgconfig:/usr/local/lib/x86_64-linux-gnu/pkgconfig:/usr/local/lib/pkgconfig:/usr/local/share/pkgconfig:/usr/lib/x86_64-linux-gnu/pkgconfig:/usr/lib/pkgconfig:/usr/share/pkgconfig:/usr/lib64/pkgconfig"
export CFLAGS="-O2 -fPIC -I$WORKSPACE/include"
export CXXFLAGS="-O2 -fPIC -I$WORKSPACE/include"
export LDFLAGS="-L$WORKSPACE/lib"

extract() {
    local archive="$1" name="$2"
    mkdir -p "$SRC/$name"
    tar -xf "$archive" -C "$SRC/$name" --strip-components 1
}

# Bånder Audio Core's static libbac archive is built by CMake without PIC in the
# workspace's own stage; rebuild it from packages/baander-audio-core.
cmake -S "$BAC_SOURCE" -B "$BUILD_DIR/bac" -G Ninja \
    -DCMAKE_BUILD_TYPE=Release \
    -DCMAKE_INSTALL_PREFIX="$WORKSPACE" \
    -DCMAKE_INSTALL_LIBDIR=lib \
    -DCMAKE_POSITION_INDEPENDENT_CODE=ON \
    -DBAC_AAC_BUILD_TESTS=OFF -DBAC_AAC_BUILD_TOOLS=OFF -DBAC_AAC_SHARED=OFF
cmake --build "$BUILD_DIR/bac"
cmake --install "$BUILD_DIR/bac"

# zimg 3.0.6
extract "$PACKAGES/zimg-3.0.6.tar.gz" zimg
(
    cd "$SRC/zimg"
    libtoolize -i -f -q
    ./autogen.sh --prefix="$WORKSPACE" >/dev/null
    CFLAGS="-O2 -fPIC -I$WORKSPACE/include" CXXFLAGS="-O2 -fPIC -I$WORKSPACE/include" \
        ./configure --prefix="$WORKSPACE" --enable-static --disable-shared --with-pic
    make -j"$JOBS"
    make install
)

# OpenCL ICD loader
extract "$PACKAGES/OpenCL-ICD-Loader-2025.07.22.tar.gz" opencl
cmake -S "$SRC/opencl" -B "$BUILD_DIR/opencl" \
    -DCMAKE_PREFIX_PATH="$WORKSPACE" \
    -DCMAKE_INSTALL_PREFIX="$WORKSPACE" \
    -DCMAKE_POSITION_INDEPENDENT_CODE=ON \
    -DCMAKE_POLICY_VERSION_MINIMUM=3.5 \
    -DENABLE_SHARED=OFF -DBUILD_SHARED_LIBS=OFF
cmake --build "$BUILD_DIR/opencl" -j "$JOBS"
cmake --install "$BUILD_DIR/opencl"

# libpng 1.6.55 (libpng16.a and the libpng.a link)
extract "$PACKAGES/libpng-1.6.55.tar.gz" libpng
(
    cd "$SRC/libpng"
    CPPFLAGS="-I$WORKSPACE/include" ./configure --prefix="$WORKSPACE" --disable-shared --enable-static
    make -j"$JOBS"
    make install
)
ln -sf libpng16.a "$WORKSPACE/lib/libpng.a"

# FreeType 2.14.2
extract "$PACKAGES/freetype-2.14.2.tar.xz" freetype
(
    cd "$SRC/freetype"
    ./configure --prefix="$WORKSPACE" --disable-shared --enable-static \
        --with-zlib=yes --with-bzip2=yes --with-png=yes --with-harfbuzz=yes --with-brotli=yes
    make -j"$JOBS"
    make install
)

# fdk-aac 2.0.3
extract "$PACKAGES/fdk-aac-2.0.3.tar.gz" fdk-aac
(
    cd "$SRC/fdk-aac"
    ./configure --prefix="$WORKSPACE" --disable-shared --enable-static --enable-pic
    make -j"$JOBS"
    make install
)

# opencore-amr 0.1.6 (AMR-NB and AMR-WB)
extract "$PACKAGES/opencore-amr-0.1.6.tar.gz" opencore
(
    cd "$SRC/opencore"
    ./configure --prefix="$WORKSPACE" --disable-shared --enable-static
    make -j"$JOBS"
    make install
)

# LAME 3.100 (libmp3lame)
extract "$PACKAGES/lame-3.100.tar.gz" lame
(
    cd "$SRC/lame"
    ./configure --prefix="$WORKSPACE" --disable-shared --enable-static
    make -j"$JOBS"
    make install
)

# Opus 1.6.1
extract "$PACKAGES/opus-1.6.1.tar.gz" opus
(
    cd "$SRC/opus"
    ./configure --prefix="$WORKSPACE" --disable-shared --enable-static
    make -j"$JOBS"
    make install
)

# libogg 1.3.6
extract "$PACKAGES/libogg-1.3.6.tar.xz" ogg
(
    cd "$SRC/ogg"
    ./configure --prefix="$WORKSPACE" --disable-shared --enable-static
    make -j"$JOBS"
    make install
)

# libvorbis 1.3.7
extract "$PACKAGES/libvorbis-1.3.7.tar.gz" vorbis
(
    cd "$SRC/vorbis"
    sed 's/-force_cpusubtype_ALL//g' configure.ac > configure.ac.patched
    mv configure.ac.patched configure.ac
    ./autogen.sh --prefix="$WORKSPACE" >/dev/null
    ./configure --prefix="$WORKSPACE" \
        --with-ogg-libraries="$WORKSPACE/lib" --with-ogg-includes="$WORKSPACE/include" \
        --enable-static --disable-shared --disable-oggtest
    make -j"$JOBS"
    make install
)

# libtheora 1.2.0
extract "$PACKAGES/libtheora-1.2.0.tar.gz" theora
(
    cd "$SRC/theora"
    ./configure --prefix="$WORKSPACE" \
        --with-ogg-libraries="$WORKSPACE/lib" --with-ogg-includes="$WORKSPACE/include" \
        --with-vorbis-libraries="$WORKSPACE/lib" --with-vorbis-includes="$WORKSPACE/include" \
        --enable-static --disable-shared --disable-oggtest --disable-vorbistest \
        --disable-examples --disable-spec
    make -j"$JOBS"
    make install
)

# libsoxr 0.1.3
extract "$PACKAGES/soxr-0.1.3.tar.xz" soxr
cmake -S "$SRC/soxr" -B "$BUILD_DIR/soxr" \
    -DCMAKE_BUILD_TYPE=Release \
    -DCMAKE_INSTALL_PREFIX="$WORKSPACE" \
    -DCMAKE_POSITION_INDEPENDENT_CODE=ON \
    -DCMAKE_POLICY_VERSION_MINIMUM=3.5 \
    -DBUILD_SHARED_LIBS=OFF -DWITH_OPENMP=OFF -DBUILD_TESTS=OFF
cmake --build "$BUILD_DIR/soxr" -j "$JOBS"
cmake --install "$BUILD_DIR/soxr"

# libsrt 1.5.4
extract "$PACKAGES/srt-1.5.4.tar.gz" srt
cmake -S "$SRC/srt" -B "$BUILD_DIR/srt" \
    -DCMAKE_BUILD_TYPE=Release \
    -DCMAKE_INSTALL_PREFIX="$WORKSPACE" \
    -DCMAKE_INSTALL_LIBDIR=lib -DCMAKE_INSTALL_BINDIR=bin -DCMAKE_INSTALL_INCLUDEDIR=include \
    -DCMAKE_POSITION_INDEPENDENT_CODE=ON \
    -DCMAKE_POLICY_VERSION_MINIMUM=3.5 \
    -DENABLE_SHARED=OFF -DENABLE_STATIC=ON -DENABLE_APPS=OFF -DUSE_STATIC_LIBSTDCXX=ON \
    -DOPENSSL_ROOT_DIR="$WORKSPACE" -DOPENSSL_LIB_DIR="$WORKSPACE/lib" \
    -DOPENSSL_INCLUDE_DIR="$WORKSPACE/include"
cmake --build "$BUILD_DIR/srt" -j "$JOBS"
cmake --install "$BUILD_DIR/srt"

# chromaprint 1.5.1 (source archive copied from chromaprint-builder)
extract "$EXTRA_ARCHIVES/chromaprint.tar.gz" chromaprint
cmake -S "$SRC/chromaprint" -B "$BUILD_DIR/chromaprint" \
    -DCMAKE_BUILD_TYPE=Release \
    -DCMAKE_INSTALL_PREFIX="$WORKSPACE" \
    -DCMAKE_INSTALL_LIBDIR=lib \
    -DCMAKE_POSITION_INDEPENDENT_CODE=ON \
    -DBUILD_SHARED_LIBS=OFF -DBUILD_TOOLS=OFF -DFFT_LIB=fftw3 \
    -DCMAKE_POLICY_VERSION_MINIMUM=3.5
cmake --build "$BUILD_DIR/chromaprint" -j "$JOBS"
cmake --install "$BUILD_DIR/chromaprint"
grep -q '^Libs.private:.*-lfftw3' "$WORKSPACE/lib/pkgconfig/libchromaprint.pc" \
    || printf 'Libs.private: -lfftw3 -lstdc++ -lm\n' >> "$WORKSPACE/lib/pkgconfig/libchromaprint.pc"

# libspeex 1.2.1 (source archive copied from libspeex-builder)
extract "$EXTRA_ARCHIVES/speex.tar.gz" speex
(
    cd "$SRC/speex"
    ./configure --prefix="$WORKSPACE" --disable-shared --enable-static
    make -j"$JOBS"
    make install
)

# libtwolame 0.4.0 (source archive copied from libtwolame-builder)
extract "$EXTRA_ARCHIVES/twolame.tar.gz" twolame
(
    cd "$SRC/twolame"
    ./configure --prefix="$WORKSPACE" --disable-shared --enable-static
    make -j"$JOBS"
    make install
)

# zvbi 0.2.44
extract "$PACKAGES/zvbi-0.2.44.tar.gz" zvbi
(
    cd "$SRC/zvbi"
    ./autogen.sh --prefix="$WORKSPACE" >/dev/null
    ./configure CFLAGS="-O2 -fPIC -I$WORKSPACE/include -I$WORKSPACE/include/libpng16" \
        --prefix="$WORKSPACE" --enable-static --disable-shared
    make -j"$JOBS"
    make install
)

# libzmq 4.3.5
extract "$PACKAGES/zeromq-4.3.5.tar.gz" zeromq
(
    cd "$SRC/zeromq"
    ./configure --prefix="$WORKSPACE" --disable-shared --enable-static
    sed "s/stats_proxy stats = {0}/stats_proxy stats = {{{0, 0}, {0, 0}}, {{0, 0}, {0, 0}}}/g" src/proxy.cpp > src/proxy.cpp.patched
    mv src/proxy.cpp.patched src/proxy.cpp
    make -j"$JOBS"
    make install
)

# xvidcore 1.3.7
extract "$PACKAGES/xvidcore-1.3.7.tar.gz" xvid
(
    cd "$SRC/xvid/build/generic"
    ./configure --prefix="$WORKSPACE" --disable-shared --enable-static
    make -j"$JOBS"
    make install
)
# xvid's build installs a shared library despite --disable-shared; remove it so
# shared FFmpeg links the workspace static archive instead of depending on it.
rm -f "$WORKSPACE"/lib/libxvidcore.so* "$WORKSPACE"/lib/libxvidcore.*.dylib

echo "PIC dependency rebuild installed into $WORKSPACE"
