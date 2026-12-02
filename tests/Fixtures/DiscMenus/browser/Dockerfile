ARG BAANDER_PROOF_BASE=baander-worker:local

FROM ${BAANDER_PROOF_BASE} AS runtime
USER root
ARG VLC_DEB_VERSION=3.0.24-0+deb13u1
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        vlc-bin=${VLC_DEB_VERSION} vlc-plugin-base=${VLC_DEB_VERSION} \
        vlc-plugin-video-output=${VLC_DEB_VERSION} libbluray-bdj openjdk-21-jre \
        xvfb libgl1-mesa-dri python3 python3-pil curl \
    && rm -rf /var/lib/apt/lists/*
COPY probe.py /disc-browser-probe.py
USER www-data

FROM runtime AS builder
USER root
ARG VLC_DEB_VERSION=3.0.24-0+deb13u1
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        build-essential pkg-config libvlccore-dev=${VLC_DEB_VERSION} libbluray-dev ca-certificates xz-utils
WORKDIR /work
RUN curl --fail --silent --show-error --location \
        https://deb.debian.org/debian/pool/main/v/vlc/vlc_3.0.24.orig.tar.xz -o source.tar.xz \
    && printf '%s  source.tar.xz\n' e7cab503d1d7d5849b89d2cf0e1ee60d0ef6d012407791b644b9cfc0cc225fdf \
        | sha256sum --check \
    && tar xf source.tar.xz --strip-components=1 && rm source.tar.xz
COPY vlc-bluray-navigation.patch /navigation.patch
RUN patch --batch --fuzz=0 -p1 < /navigation.patch \
    && plugin="/usr/lib/$(dpkg-architecture -qDEB_HOST_MULTIARCH)/vlc/plugins/access/liblibbluray_plugin.so" \
    && test -f "$plugin" \
    && mkdir -p "/out$(dirname "$plugin")" \
    && cc -std=gnu11 -O2 -Wall -Wextra -Werror -fPIC -shared \
        -D_GNU_SOURCE -D_FILE_OFFSET_BITS=64 -DHAVE_GETMNTENT_R \
        '-DMODULE_STRING="libbluray"' '-DN_(text)=text' '-D_(text)=vlc_gettext(text)' \
        $(pkg-config --cflags vlc-plugin libbluray) -Iinclude modules/access/bluray.c \
        -o "/out$plugin" $(pkg-config --libs vlc-plugin libbluray) -pthread \
    && cp -p "/out$plugin" "$plugin" \
    && plugins="$(dirname "$(dirname "$plugin")")" \
    && "$(dirname "$plugins")/vlc-cache-gen" "$plugins" \
    && cp "$plugins/plugins.dat" "/out$plugins/plugins.dat"

FROM runtime AS patched
COPY --from=builder /out/ /
