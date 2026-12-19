#include <bac/aac.h>

extern "C" {
#include <libavcodec/avcodec.h>
#include <libavformat/avformat.h>
#include <libavutil/avutil.h>
#include <libswresample/swresample.h>
#include <mpv/client.h>
}

#include <cstdio>

// Smoke target for a cross-platform qt-media prefix: links libmpv, the shared
// FFmpeg libraries and the static Bånder Audio Core archive and checks their
// runtime entry points exist.
int main()
{
    const unsigned long api = mpv_client_api_version();
    if (api == 0) {
        std::fprintf(stderr, "mpv client API version is 0\n");
        return 1;
    }
    if (avformat_version() == 0 || avcodec_version() == 0 || avutil_version() == 0
        || swresample_version() == 0) {
        std::fprintf(stderr, "FFmpeg library version is 0\n");
        return 1;
    }
    AacEncoderHandle encoder = aac_encoder_create(48000, 2, 128000, AAC_AOT_LC, AAC_RC_ABR);
    if (encoder == nullptr) {
        std::fprintf(stderr, "Bånder Audio Core encoder creation failed\n");
        return 1;
    }
    aac_encoder_destroy(encoder);
    std::printf("qt-media smoke linked mpv API %lu, FFmpeg %s, bac %d channels\n",
                api, av_version_info(), 2);
    return 0;
}
