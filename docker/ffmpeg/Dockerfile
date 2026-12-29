# Stage: System dependencies + Rust toolchain (shared base for all builder stages)
FROM buildpack-deps:trixie@sha256:9ee2912b56201d736f585ef31f2ded84cd003b072c500d771d754d02c7f66dcc AS base-builder

ARG TARGETARCH

RUN set -xe \
    && DEBIAN_FRONTEND=noninteractive apt-get update -qq \
    && DEBIAN_FRONTEND=noninteractive apt-get install -yqq -o=Dpkg::Use-Pty=0 \
      python3 \
      python3-pip \
      python-is-python3 \
      cmake \
      ninja-build \
      meson \
      nasm \
      yasm \
      gettext \
      libfontconfig1-dev \
      libfftw3-dev \
      libva-dev \
      libdrm-dev \
    && rm -rf /var/lib/apt/lists/* \
    && apt-get clean

ENV RUSTUP_HOME=/usr/local/rustup \
    CARGO_HOME=/usr/local/cargo
RUN set -xe \
    && case "${TARGETARCH}" in \
         amd64) rustup_target=x86_64-unknown-linux-gnu; rustup_sha256=b1c8cb14e30889e7e2999e6b69e62d9e9b9ffc0f4df8180564d306d9680e6c55 ;; \
         arm64) rustup_target=aarch64-unknown-linux-gnu; rustup_sha256=9f608c142e0e38a78957d0661ba1dfaf0b6fb37184cfaa4b9a0aa57af6184282 ;; \
         *) echo "Unsupported build architecture: ${TARGETARCH}" >&2; exit 1 ;; \
       esac \
    && curl -fsSL "https://static.rust-lang.org/rustup/archive/1.29.3/${rustup_target}/rustup-init" -o /tmp/rustup-init \
    && echo "${rustup_sha256}  /tmp/rustup-init" | sha256sum -c - \
    && chmod +x /tmp/rustup-init \
    && /tmp/rustup-init -y --profile minimal --no-modify-path --default-toolchain 1.100.0 \
    && rm /tmp/rustup-init \
    && ln -s /usr/local/cargo/bin/* /usr/local/bin/

# Intermediate stage: shared env for library builds that install to /dist
FROM base-builder AS lib-builder
ENV PKG_CONFIG_PATH=/dist/lib/pkgconfig:/usr/local/lib/pkgconfig:/usr/local/share/pkgconfig:/usr/lib/pkgconfig:/usr/share/pkgconfig \
    CFLAGS=-I/dist/include \
    LDFLAGS=-L/dist/lib

# Stage: Run ffmpeg-build-script to produce the base workspace
FROM base-builder AS ffmpeg-base

# The patches, each checked before it is applied, make the script refuse every download,
# build rav1e from its lock file, build rav1e and zix for a portable baseline instead of
# the build machine's CPU, unpack the dependency trees libjxl and glslang would fetch
# from the packages directory, and build the FFmpeg release that sources.txt pins.
WORKDIR /usr/src
COPY docker/ffmpeg/build-script /usr/src/build-script
RUN git clone --depth 1 --branch v1.59 https://github.com/markus-perl/ffmpeg-build-script.git \
    && test "$(git -C ffmpeg-build-script rev-parse HEAD)" = d22553c89e1d403c058ebbb9060d2b848f83b36d \
    && cd ffmpeg-build-script \
    && for patch in /usr/src/build-script/*.patch; do git apply --check -p1 "$patch" && git apply -p1 "$patch" || exit 1; done

# Sources come from the manifest and crates from lock files, cargo-c at a reviewed
# version, so the script runs without network.
WORKDIR /usr/src/ffmpeg-build-script
RUN /usr/src/build-script/fetch-sources.sh /usr/src/build-script/sources.txt packages \
    && cargo install cargo-c --version =0.10.26 --locked \
    && mkdir /tmp/rav1e \
    && tar -xzf packages/v0.8.1.tar.gz -C /tmp/rav1e --strip-components 1 \
    && cargo fetch --locked --manifest-path /tmp/rav1e/Cargo.toml \
    && rm -rf /tmp/rav1e
RUN --network=none CARGO_NET_OFFLINE=true ./build-ffmpeg --build --enable-gpl-and-non-free --skip-install

# ============================================================
# Parallel library stages (BuildKit builds these concurrently)
# Each installs to /dist with lib/, include/, lib/pkgconfig/ layout.
# ============================================================

# --- librist v0.2.13 ---
FROM lib-builder AS librist-builder
WORKDIR /build
RUN git clone --depth 1 --branch v0.2.13 https://code.videolan.org/rist/librist.git \
    && test "$(git -C librist rev-parse HEAD)" = b57c1ae18c343def47117b18131fe4077e18ccb0 \
    && cd librist \
    && meson setup build --prefix=/dist --buildtype=release --default-library=static --libdir=/dist/lib \
        -Dbuiltin_mbedtls=true -Dbuilt_tools=false -Dtest=false \
    && meson compile -C build \
    && meson install -C build

# --- libfribidi v1.0.16 ---
FROM lib-builder AS libfribidi-builder
WORKDIR /build
RUN curl -fsSL https://github.com/fribidi/fribidi/archive/refs/tags/v1.0.16.tar.gz -o fribidi.tar.gz \
    && echo '5a1d187a33daa58fcee2ad77f0eb9d136dd6fa4096239199ba31e850d397e8a8  fribidi.tar.gz' | sha256sum -c - \
    && mkdir fribidi && tar xzf fribidi.tar.gz -C fribidi --strip-components 1 \
    && cd fribidi \
    && meson setup build --prefix=/dist --buildtype=release --default-library=static --libdir=/dist/lib -Ddocs=false \
    && meson compile -C build \
    && meson install -C build

# --- libharfbuzz 9.0.0 ---
FROM lib-builder AS libharfbuzz-builder
WORKDIR /build
RUN curl -fsSL https://github.com/harfbuzz/harfbuzz/archive/refs/tags/9.0.0.tar.gz -o harfbuzz.tar.gz \
    && echo 'b7e481b109d19aefdba31e9f5888aa0cdfbe7608fed9a43494c060ce1f8a34d2  harfbuzz.tar.gz' | sha256sum -c - \
    && mkdir harfbuzz && tar xzf harfbuzz.tar.gz -C harfbuzz --strip-components 1 \
    && cd harfbuzz \
    && meson setup build --prefix=/dist --buildtype=release --default-library=static --libdir=/dist/lib \
        -Ddocs=disabled -Dtests=disabled -Dbenchmark=disabled -Dglib=disabled \
    && meson compile -C build \
    && meson install -C build

# --- libass 0.17.3 (depends on fribidi + harfbuzz) ---
FROM lib-builder AS libass-builder
COPY --from=libfribidi-builder /dist/ /dist/
COPY --from=libharfbuzz-builder /dist/ /dist/
WORKDIR /build
RUN curl -fsSL https://github.com/libass/libass/releases/download/0.17.3/libass-0.17.3.tar.xz -o libass.tar.xz \
    && echo 'eae425da50f0015c21f7b3a9c7262a910f0218af469e22e2931462fed3c50959  libass.tar.xz' | sha256sum -c - \
    && mkdir libass && tar xf libass.tar.xz -C libass --strip-components 1 \
    && cd libass \
    && meson setup build --prefix=/dist --buildtype=release --default-library=static --libdir=/dist/lib \
    && meson compile -C build \
    && meson install -C build

# --- chromaprint 1.5.1 ---
FROM lib-builder AS chromaprint-builder
WORKDIR /build
RUN curl -fsSL https://github.com/acoustid/chromaprint/releases/download/v1.5.1/chromaprint-1.5.1.tar.gz -o chromaprint.tar.gz \
    && echo 'a1aad8fa3b8b18b78d3755b3767faff9abb67242e01b478ec9a64e190f335e1c  chromaprint.tar.gz' | sha256sum -c - \
    && mkdir chromaprint && tar xzf chromaprint.tar.gz -C chromaprint --strip-components 1 \
    && cd chromaprint && mkdir build && cd build \
    && cmake -DCMAKE_BUILD_TYPE=Release -DCMAKE_INSTALL_PREFIX=/dist -DCMAKE_INSTALL_LIBDIR=lib \
        -DBUILD_SHARED_LIBS=OFF -DBUILD_TOOLS=OFF -DFFT_LIB=fftw3 -DCMAKE_POLICY_VERSION_MINIMUM=3.5 .. \
    && make -j"$(nproc)" \
    && make install \
    && printf 'Libs.private: -lfftw3 -lstdc++ -lm\n' >> /dist/lib/pkgconfig/libchromaprint.pc

# --- libspeex 1.2.1 ---
FROM lib-builder AS libspeex-builder
WORKDIR /build
RUN curl -fsSL https://ftp.osuosl.org/pub/xiph/releases/speex/speex-1.2.1.tar.gz -o speex.tar.gz \
    && echo '4b44d4f2b38a370a2d98a78329fefc56a0cf93d1c1be70029217baae6628feea  speex.tar.gz' | sha256sum -c - \
    && mkdir speex && tar xzf speex.tar.gz -C speex --strip-components 1 \
    && cd speex \
    && ./configure --prefix=/dist --disable-shared --enable-static \
    && make -j"$(nproc)" \
    && make install

# --- libtwolame 0.4.0 ---
FROM lib-builder AS libtwolame-builder
WORKDIR /build
RUN curl -fsSL "https://sourceforge.net/projects/twolame/files/twolame/0.4.0/twolame-0.4.0.tar.gz/download" -o twolame.tar.gz \
    && echo 'cc35424f6019a88c6f52570b63e1baf50f62963a3eac52a03a800bb070d7c87d  twolame.tar.gz' | sha256sum -c - \
    && mkdir twolame && tar xzf twolame.tar.gz -C twolame --strip-components 1 \
    && cd twolame \
    && ./configure --prefix=/dist --disable-shared --enable-static \
    && make -j"$(nproc)" \
    && make install

# --- libvmaf 3.2.1 ---
# meson compiles the built-in models only when it finds xxd, and leaves them out
# without an error otherwise; the base image has no xxd. The config.h check turns
# a missing xxd into a stage failure instead of a library that loads no model.
FROM lib-builder AS libvmaf-builder
RUN set -xe \
    && DEBIAN_FRONTEND=noninteractive apt-get update -qq \
    && DEBIAN_FRONTEND=noninteractive apt-get install -yqq -o=Dpkg::Use-Pty=0 xxd \
    && rm -rf /var/lib/apt/lists/* \
    && apt-get clean
WORKDIR /build
RUN curl -fsSL https://github.com/Netflix/vmaf/archive/refs/tags/v3.2.1.tar.gz -o vmaf.tar.gz \
    && echo '5df7386911bc15fd1ca783132528748d219768ae4fc5f8e0b61184f041648092  vmaf.tar.gz' | sha256sum -c - \
    && mkdir vmaf && tar xzf vmaf.tar.gz -C vmaf --strip-components 1 \
    && cd vmaf/libvmaf \
    && meson setup build --prefix=/dist --buildtype=release --default-library=static --libdir=/dist/lib \
        -Dbuilt_in_models=true \
    && grep -qx '#define VMAF_BUILT_IN_MODELS 1' build/src/config.h \
    && meson compile -C build \
    && meson install -C build

# --- libaribb24 1.0.3 ---
FROM lib-builder AS libaribb24-builder
WORKDIR /build
RUN curl -fsSL https://github.com/nkoriyama/aribb24/archive/refs/tags/v1.0.3.tar.gz -o libaribb24.tar.gz \
    && echo 'f61560738926e57f9173510389634d8c06cabedfa857db4b28fb7704707ff128  libaribb24.tar.gz' | sha256sum -c - \
    && mkdir libaribb24 && tar xzf libaribb24.tar.gz -C libaribb24 --strip-components 1 \
    && cd libaribb24 \
    && autoreconf -fiv \
    && ./configure --prefix=/dist --disable-shared --enable-static \
    && make -j"$(nproc)" \
    && make install

# --- nv-codec-headers 13.0.19.0 ---
# The build script installs these only when nvcc is present, which it is not
# here; NVENC, NVDEC and CUVID need the headers alone.
FROM lib-builder AS nvcodec-builder
WORKDIR /build
RUN curl -fsSL https://github.com/FFmpeg/nv-codec-headers/releases/download/n13.0.19.0/nv-codec-headers-13.0.19.0.tar.gz -o nvcodec.tar.gz \
    && echo '13da39edb3a40ed9713ae390ca89faa2f1202c9dda869ef306a8d4383e242bee  nvcodec.tar.gz' | sha256sum -c - \
    && mkdir nvcodec && tar xzf nvcodec.tar.gz -C nvcodec --strip-components 1 \
    && cd nvcodec \
    && make install PREFIX=/dist

# --- libvpl 2.15.0 (QSV dispatcher; the runtime is loaded on the host) ---
FROM lib-builder AS libvpl-builder
WORKDIR /build
RUN curl -fsSL https://github.com/intel/libvpl/archive/refs/tags/v2.15.0.tar.gz -o libvpl.tar.gz \
    && echo '7218c3b8206b123204c3827ce0cf7c008d5c693c1f58ab461958d05fe6f847b3  libvpl.tar.gz' | sha256sum -c - \
    && mkdir libvpl && tar xzf libvpl.tar.gz -C libvpl --strip-components 1 \
    && cmake -S libvpl -B libvpl/build -G Ninja -DCMAKE_BUILD_TYPE=Release \
        -DCMAKE_INSTALL_PREFIX=/dist -DCMAKE_INSTALL_LIBDIR=lib -DBUILD_SHARED_LIBS=OFF \
        -DBUILD_TOOLS=OFF -DBUILD_EXAMPLES=OFF -DBUILD_TESTS=OFF -DINSTALL_EXAMPLE_CODE=OFF \
    && cmake --build libvpl/build \
    && cmake --install libvpl/build

# --- Bånder Audio Core (packages/baander-audio-core, repository checkout) ---
# Installed with the workspace prefix through DESTDIR so that bac.pc
# points at the paths FFmpeg's configure sees after the merge below.
FROM lib-builder AS bac-builder
WORKDIR /build
COPY packages/baander-audio-core /build/baander-audio-core
RUN cmake -S /build/baander-audio-core -B /build/baander-audio-core-build -G Ninja \
        -DCMAKE_BUILD_TYPE=Release \
        -DCMAKE_INSTALL_PREFIX=/usr/src/ffmpeg-build-script/workspace \
        -DCMAKE_INSTALL_LIBDIR=lib \
        -DBAC_AAC_BUILD_TESTS=OFF -DBAC_AAC_BUILD_TOOLS=OFF -DBAC_AAC_SHARED=OFF \
    && cmake --build /build/baander-audio-core-build \
    && DESTDIR=/dist cmake --install /build/baander-audio-core-build \
    && PKG_CONFIG_PATH=/dist/usr/src/ffmpeg-build-script/workspace/lib/pkgconfig \
       PKG_CONFIG_SYSROOT_DIR=/dist pkg-config --static --libs bac

# --- libplacebo v7.387.0 (the libplacebo filter; depends on the build script's glslang) ---
# Built on the build script's stage, against the glslang it installed, from the sources
# and submodules the manifest pre-seeds. vk-proc-addr links the Vulkan loader directly
# for vkGetInstanceProcAddr, which libmpv's gpu-next Vulkan output needs to create its
# own Vulkan instance; FFmpeg's Vulkan device creation continues to load the loader
# (libvulkan1 is in the runtime image). dovi builds the Dolby Vision reshaping shader.
# meson lists the static glslang archives in libplacebo.pc by path, which FFmpeg's
# configure places ahead of the test object, where they resolve nothing. As -l flags
# they follow -lplacebo, with SPIRV-Tools-opt moved ahead of the SPIRV-Tools it calls.
FROM ffmpeg-base AS libplacebo-builder
WORKDIR /build
RUN set -xe \
    && DEBIAN_FRONTEND=noninteractive apt-get update -qq \
    && DEBIAN_FRONTEND=noninteractive apt-get install -yqq -o=Dpkg::Use-Pty=0 libvulkan-dev \
    && rm -rf /var/lib/apt/lists/* \
    && apt-get clean
RUN --network=none set -xe \
    && export LIBRARY_PATH=/usr/src/ffmpeg-build-script/workspace/lib \
              CPATH=/usr/src/ffmpeg-build-script/workspace/include \
    && PACKAGES=/usr/src/ffmpeg-build-script/packages \
    && mkdir libplacebo \
    && tar -xzf "$PACKAGES/libplacebo-7.387.0.tar.gz" -C libplacebo --strip-components 1 \
    && for module in Vulkan-Headers:vulkan-headers fast_float:fast-float jinja:jinja markupsafe:markupsafe; do \
         mkdir -p "libplacebo/3rdparty/${module%%:*}" \
         && tar -xzf "$PACKAGES/libplacebo-7.387.0-${module#*:}.tar.gz" -C "libplacebo/3rdparty/${module%%:*}" --strip-components 1 \
         || exit 1; \
       done \
    && cd libplacebo \
    && meson setup build --prefix=/dist --buildtype=release --default-library=static --prefer-static --libdir=/dist/lib \
        -Dvulkan=enabled -Dvk-proc-addr=enabled -Dglslang=enabled -Dshaderc=disabled -Ddovi=enabled \
        -Dlibdovi=disabled -Dlcms=disabled -Dopengl=disabled -Dd3d11=disabled -Dxxhash=disabled \
        -Dunwind=disabled -Ddemos=false -Dtests=false \
    && meson compile -C build \
    && meson install -C build \
    && sed -i -E -e 's#[^ ]*/lib([^ /]+)\.a#-l\1#g' \
        -e 's#-lSPIRV-Tools -lSPIRV-Tools-opt#-lSPIRV-Tools-opt -lSPIRV-Tools#' /dist/lib/pkgconfig/libplacebo.pc \
    && grep -- '^Libs: .*-lSPIRV-Tools-opt -lSPIRV-Tools$' /dist/lib/pkgconfig/libplacebo.pc

# --- libvvenc 1.14.0 (H.266/VVC software encoder) ---
# Built as a static PIC library for ffmpeg-final's GPL worker build and its native VVC
# decoder. The Qt media prefix keeps the native VVC decoder and does not need the encoder.
FROM lib-builder AS libvvenc-builder
WORKDIR /build
RUN curl -fsSL https://github.com/fraunhoferhhi/vvenc/archive/refs/tags/v1.14.0.tar.gz -o vvenc.tar.gz \
    && echo 'dd43d061d59dbc0d9b9ae5b99cb40672877dd811646228938f065798939ee174  vvenc.tar.gz' | sha256sum -c - \
    && mkdir vvenc && tar xzf vvenc.tar.gz -C vvenc --strip-components 1 \
    && cmake -S vvenc -B vvenc/build -G Ninja \
        -DCMAKE_BUILD_TYPE=Release \
        -DCMAKE_INSTALL_PREFIX=/dist \
        -DCMAKE_INSTALL_LIBDIR=lib \
        -DCMAKE_POSITION_INDEPENDENT_CODE=ON \
        -DBUILD_SHARED_LIBS=OFF \
        -DVVENC_LIBRARY_ONLY=ON \
        -DVVENC_ENABLE_WERROR=OFF \
    && cmake --build vvenc/build -j"$(nproc)" \
    && cmake --install vvenc/build

# --- dovi_tool 2.3.4 (Dolby Vision RPU generator and injector, builder only) ---
# The CLI is released for both Linux architectures. Select the archive the target
# architecture runs so the Dolby Vision test clips can be authored in the image.
FROM base-builder AS dovi-tool
COPY --from=ffmpeg-base /usr/src/ffmpeg-build-script/packages/dovi_tool-2.3.4-x86_64-unknown-linux-musl.tar.gz /usr/src/ffmpeg-build-script/packages/dovi_tool-2.3.4-aarch64-unknown-linux-musl.tar.gz /tmp/
RUN set -xe \
    && case "$(dpkg --print-architecture)" in \
         amd64) archive=dovi_tool-2.3.4-x86_64-unknown-linux-musl.tar.gz ;; \
         arm64) archive=dovi_tool-2.3.4-aarch64-unknown-linux-musl.tar.gz ;; \
         *) echo "Unsupported dovi_tool architecture: $(dpkg --print-architecture)" >&2; exit 1 ;; \
       esac \
    && mkdir /tmp/dovi_tool \
    && tar -xzf "/tmp/${archive}" -C /tmp/dovi_tool \
    && install -m 0755 /tmp/dovi_tool/dovi_tool /usr/local/bin/dovi-tool

# --- Dolby Vision pictures (PHP from the application image's base, by the same digest) ---
# The RPUs, written by dovi_tool from the build script's packages, and the raw pictures
# the clips are made from: the profile 5 picture is converted with the matrices its RPU
# declares. PHP stays in this stage, and ffmpeg-final copies /pictures after its compile,
# so a change here does not rebuild FFmpeg. php-dependencies.json declares this FROM, so
# check:php-dependencies fails when its PHP version and the application's differ.
FROM php:8.5.14-zts-trixie@sha256:c48539d87533b65640dd032f6ade448882bb107fbb8f4e6dbd9d33cc07fbcf7d AS dolby-vision-pictures
COPY --from=dovi-tool /usr/local/bin/dovi-tool /usr/local/bin/dovi-tool
COPY docker/ffmpeg/dolby-vision /usr/src/dolby-vision
RUN --network=none set -xe \
    && bash /usr/src/dolby-vision/make-clips.sh pictures /usr/local/bin/dovi-tool /pictures

# ============================================================
# FFmpeg final: merge all library artifacts and rebuild
# ============================================================
# ffmpeg-prepared holds the merged workspace and the patched tree inputs
# without running configure, so a failing configure can be reproduced in a
# container built from this stage.
FROM ffmpeg-base AS ffmpeg-prepared

# libxml2 gives FFmpeg its DASH demuxer, which probes the published manifests;
# clang compiles the CUDA filters (scale_cuda, yadif_cuda) the NVENC path uses.
# They are installed here rather than in base-builder so that the library
# stages above keep their cache.
RUN set -xe \
    && DEBIAN_FRONTEND=noninteractive apt-get update -qq \
    && DEBIAN_FRONTEND=noninteractive apt-get install -yqq -o=Dpkg::Use-Pty=0 \
        libxml2-dev clang libbluray-dev libdvdnav-dev libdvdread-dev libvulkan-dev \
    && rm -rf /var/lib/apt/lists/* \
    && apt-get clean

# Merge library artifacts into workspace (COPY adds files, does not clobber)
COPY --from=librist-builder    /dist/ /usr/src/ffmpeg-build-script/workspace/
COPY --from=libass-builder     /dist/ /usr/src/ffmpeg-build-script/workspace/
COPY --from=chromaprint-builder /dist/ /usr/src/ffmpeg-build-script/workspace/
COPY --from=libspeex-builder   /dist/ /usr/src/ffmpeg-build-script/workspace/
COPY --from=libtwolame-builder /dist/ /usr/src/ffmpeg-build-script/workspace/
COPY --from=libvmaf-builder    /dist/ /usr/src/ffmpeg-build-script/workspace/
COPY --from=libaribb24-builder /dist/ /usr/src/ffmpeg-build-script/workspace/
COPY --from=nvcodec-builder    /dist/ /usr/src/ffmpeg-build-script/workspace/
COPY --from=libvpl-builder     /dist/ /usr/src/ffmpeg-build-script/workspace/
COPY --from=libplacebo-builder /dist/ /usr/src/ffmpeg-build-script/workspace/
COPY --from=libvvenc-builder /dist/ /usr/src/ffmpeg-build-script/workspace/
COPY --from=bac-builder        /dist/usr/src/ffmpeg-build-script/workspace/ /usr/src/ffmpeg-build-script/workspace/

# The Bånder Audio Core wrapper: sources copied into the FFmpeg tree, the registration
# patch checked before it is applied so that drift fails the build.
COPY docker/ffmpeg/bac /usr/src/bac
COPY docker/ffmpeg/disc/ffmpeg-8.1-explicit-bluray-playlist.patch /usr/src/ffmpeg-disc-playlist.patch

FROM ffmpeg-prepared AS ffmpeg-final
RUN set -xe \
    && WORKSPACE=/usr/src/ffmpeg-build-script/workspace \
    && export PKG_CONFIG_PATH="$WORKSPACE/lib/pkgconfig:/usr/local/lib/pkgconfig:/usr/local/share/pkgconfig:/usr/lib/pkgconfig:/usr/share/pkgconfig" \
    && sed -i "s#/dist#$WORKSPACE#g" "$WORKSPACE"/lib/pkgconfig/*.pc \
    && FFMPEG_SRC="$(ls -d /usr/src/ffmpeg-build-script/packages/FFmpeg-* | head -1)" \
    && cd "$FFMPEG_SRC" \
    && printf '%s\n' "${FFMPEG_SRC##*-}" > VERSION \
    && cp /usr/src/bac/libavcodec/*.c libavcodec/ \
    && git apply --check -p1 /usr/src/bac/ffmpeg-8.1-libbac.patch \
    && git apply -p1 /usr/src/bac/ffmpeg-8.1-libbac.patch \
    && git apply --check -p1 /usr/src/ffmpeg-disc-playlist.patch \
    && git apply -p1 /usr/src/ffmpeg-disc-playlist.patch \
    && FFMPEG_CONFIGURATION="$(grep '^FFMPEG_CONFIGURATION=' ffbuild/config.mak | cut -d= -f2-)" \
    && { make distclean || true; } \
    && eval "./configure $FFMPEG_CONFIGURATION \
        --enable-libbac \
        --extra-libs=-lstdc++ \
        --enable-vaapi \
        --enable-libdrm \
        --disable-xlib \
        --disable-libxcb \
        --enable-libxml2 \
        --enable-libbluray \
        --enable-libdvdnav \
        --enable-libdvdread \
        --enable-cuda-llvm \
        --enable-ffnvcodec \
        --enable-nvenc \
        --enable-nvdec \
        --enable-cuvid \
        --enable-libvpl \
        --enable-libfribidi \
        --enable-libharfbuzz \
        --enable-libass \
        --enable-chromaprint \
        --enable-libspeex \
        --enable-libtwolame \
        --enable-libvmaf \
        --enable-libplacebo \
        --enable-libvvenc \
        --enable-librist \
        --enable-libaribb24" \
    && make -j"$(nproc)" \
    && make install

# The smoke, its lists, its fixtures and the clips are copied after the build, so that a
# change to them does not rebuild FFmpeg. The Vulkan loader and lavapipe let the smoke run
# libplacebo without a GPU.
COPY docker/ffmpeg/vulkan-runtime-packages.txt /usr/src/smoke/
RUN set -xe \
    && DEBIAN_FRONTEND=noninteractive apt-get update -qq \
    && grep -v '^#' /usr/src/smoke/vulkan-runtime-packages.txt \
       | DEBIAN_FRONTEND=noninteractive xargs apt-get install -yqq -o=Dpkg::Use-Pty=0 --no-install-recommends \
    && rm -rf /var/lib/apt/lists/* \
    && apt-get clean

# The Dolby Vision known-answer clips (profiles 5 and 8.1) and their reference picture,
# which the runtime image ships for the smoke, worker qualification and the media tests,
# made from the dolby-vision-pictures stage's RPUs and pictures. dovi_tool stays in the
# builder stages.
COPY --from=dovi-tool /usr/local/bin/dovi-tool /usr/local/bin/dovi-tool
COPY docker/ffmpeg/dolby-vision /usr/src/dolby-vision
COPY --from=dolby-vision-pictures /pictures /usr/src/dolby-vision-pictures
RUN --network=none set -xe \
    && bash /usr/src/dolby-vision/make-clips.sh clips /usr/src/ffmpeg-build-script/workspace/bin/ffmpeg \
       /usr/local/bin/dovi-tool /usr/src/dolby-vision-pictures /opt/baander/dolby-vision

COPY docker/ffmpeg/smoke.sh docker/ffmpeg/expected-capabilities.txt /usr/src/smoke/
COPY docker/ffmpeg/smoke-fixtures /usr/src/smoke/smoke-fixtures
RUN set -xe \
    && WORKSPACE=/usr/src/ffmpeg-build-script/workspace \
    && SMOKE_EXPECT_FDK=1 SMOKE_EXPECT_VVC=1 SMOKE_CAPABILITIES=/usr/src/smoke/expected-capabilities.txt \
       SMOKE_VULKAN_DEVICE=llvmpipe SMOKE_DOLBY_VISION=/opt/baander/dolby-vision \
       bash /usr/src/smoke/smoke.sh "$WORKSPACE/bin/ffmpeg" "$WORKSPACE/bin/ffprobe" /tmp/smoke

# ============================================================
# Qt media export: shared FFmpeg from the patched build and libmpv 0.42.0
# ============================================================
# Builds from ffmpeg-prepared (before the GPL server worker FFmpeg build) and
# rebuilds only the shared-library dependencies needed by the LGPL client prefix.
FROM ffmpeg-prepared AS qt-media-pic-deps
RUN set -xe \
    && DEBIAN_FRONTEND=noninteractive apt-get update -qq \
    && DEBIAN_FRONTEND=noninteractive apt-get install -yqq -o=Dpkg::Use-Pty=0 \
        patchelf \
        libwayland-dev libwayland-bin wayland-protocols libxkbcommon-dev \
        libpipewire-0.3-dev libasound2-dev libvulkan-dev \
    && rm -rf /var/lib/apt/lists/* \
    && apt-get clean
COPY --from=chromaprint-builder /build/chromaprint.tar.gz /build/qt-media-archives/
COPY --from=libspeex-builder /build/speex.tar.gz /build/qt-media-archives/
COPY --from=libtwolame-builder /build/twolame.tar.gz /build/qt-media-archives/
COPY docker/ffmpeg/qt-media-pic-deps.sh /usr/local/bin/
COPY packages/baander-audio-core /tmp/baander-audio-core
RUN /usr/local/bin/qt-media-pic-deps.sh

FROM qt-media-pic-deps AS qt-media-export
RUN set -xe \
    && DEBIAN_FRONTEND=noninteractive apt-get update -qq \
    && DEBIAN_FRONTEND=noninteractive apt-get install -yqq -o=Dpkg::Use-Pty=0 --no-install-recommends \
        libegl-dev \
    && rm -rf /var/lib/apt/lists/* \
    && apt-get clean
COPY docker/ffmpeg/client /usr/src/ffmpeg-client
COPY docker/ffmpeg/qt-media-build.sh /usr/local/bin/
COPY docker/ffmpeg/qt-media-check.sh docker/ffmpeg/qt-media-check.py /usr/local/bin/
RUN chmod +x /usr/local/bin/qt-media-build.sh /usr/local/bin/qt-media-check.sh /usr/local/bin/qt-media-check.py \
    && /usr/local/bin/qt-media-build.sh \
    && mkdir -p /opt/baander/qt-media/share/baander-qt-media \
    && cp /usr/local/bin/qt-media-check.sh /opt/baander/qt-media/share/baander-qt-media/check-qt-media.sh \
    && cp /usr/local/bin/qt-media-check.py /opt/baander/qt-media/share/baander-qt-media/qt-media-check.py \
    && /usr/local/bin/qt-media-check.sh --prefix /opt/baander/qt-media

# Small output stage so buildx --output type=local exports only the prefix.
FROM scratch AS qt-media-dist
COPY --from=qt-media-export /opt/baander/qt-media /opt/baander/qt-media

# ============================================================
# Runtime image
# ============================================================
FROM debian:trixie-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979

# The binaries link Debian's shared libva, libdrm and the libraries behind
# the builder's -dev packages; the list is what ldd on the built binaries
# reports, plus libaacs0 and libbdplus0, which libbluray opens with dlopen,
# and the gate proves the linked ones resolve. The Vulkan list adds what
# FFmpeg loads with dlopen.
COPY docker/ffmpeg/runtime-packages.txt docker/ffmpeg/vulkan-runtime-packages.txt docker/ffmpeg/expected-capabilities.txt /opt/baander/
COPY docker/ffmpeg/disc/expected-capabilities.txt /opt/baander/ffmpeg-disc-capabilities.txt
COPY scripts/ffmpeg-capability-gate.sh /usr/local/bin/ffmpeg-capability-gate
COPY --from=ffmpeg-final /usr/src/ffmpeg-build-script/workspace/bin/ffmpeg /usr/local/bin/ffmpeg
COPY --from=ffmpeg-final /usr/src/ffmpeg-build-script/workspace/bin/ffprobe /usr/local/bin/ffprobe
COPY --from=ffmpeg-final /opt/baander/dolby-vision/ /opt/baander/dolby-vision/

RUN set -xe \
    && DEBIAN_FRONTEND=noninteractive apt-get update -qq \
    && grep -hv '^#' /opt/baander/runtime-packages.txt /opt/baander/vulkan-runtime-packages.txt \
       | xargs apt-get install -yqq --no-install-recommends \
    && rm -rf /var/lib/apt/lists/* \
    && chmod +x /usr/local/bin/ffmpeg /usr/local/bin/ffprobe /usr/local/bin/ffmpeg-capability-gate \
    && ffmpeg-capability-gate /usr/local/bin/ffmpeg /opt/baander/expected-capabilities.txt \
    && ffmpeg-capability-gate /usr/local/bin/ffmpeg /opt/baander/ffmpeg-disc-capabilities.txt

ENTRYPOINT ["/usr/local/bin/ffmpeg"]
