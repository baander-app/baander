#include <mpv/client.h>

#include <cstdio>
#include <cstring>

int main()
{
    const unsigned long api = mpv_client_api_version();
    if (api == 0) {
        std::fprintf(stderr, "mpv client API version is 0\n");
        return 1;
    }

    mpv_handle *handle = mpv_create();
    if (!handle) {
        std::fprintf(stderr, "mpv_create failed\n");
        return 1;
    }

    if (mpv_set_option_string(handle, "config", "no") < 0
        || mpv_set_option_string(handle, "vo", "null") < 0
        || mpv_set_option_string(handle, "ao", "null") < 0
        || mpv_initialize(handle) < 0) {
        std::fprintf(stderr, "mpv initialization failed\n");
        mpv_terminate_destroy(handle);
        return 1;
    }

    char *configuration = mpv_get_property_string(handle, "mpv-configuration");
    char *version = mpv_get_property_string(handle, "mpv-version");
    char *ffmpeg = mpv_get_property_string(handle, "ffmpeg-version");
    const bool ok = configuration && std::strstr(configuration, "-Dlibmpv=true")
        && std::strstr(configuration, "-Dgpl=false")
        && version && std::strstr(version, "mpv ")
        && ffmpeg && std::strstr(ffmpeg, "8.1");

    if (!ok) {
        std::fprintf(stderr,
                     "libmpv does not report the expected docker/ffmpeg media build: "
                     "configuration %s, FFmpeg %s\n",
                     configuration ? configuration : "(no configuration)",
                     ffmpeg ? ffmpeg : "(no FFmpeg version)");
    } else {
        std::printf("linked docker/ffmpeg libmpv %s against FFmpeg %s\n", version, ffmpeg);
    }

    mpv_free(configuration);
    mpv_free(version);
    mpv_free(ffmpeg);
    mpv_terminate_destroy(handle);
    return ok ? 0 : 1;
}
