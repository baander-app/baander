#include <bac/aac.h>

extern "C" {
#include <libavcodec/avcodec.h>
#include <libavfilter/avfilter.h>
#include <libavfilter/baander_sound.h>
#include <libavfilter/buffersink.h>
#include <libavfilter/buffersrc.h>
#include <libavformat/avformat.h>
#include <libavutil/avutil.h>
#include <libswresample/swresample.h>
#include <mpv/client.h>
}

#include <algorithm>
#include <cmath>
#include <cstdio>
#include <memory>
#include <vector>

namespace {

/** Runs 100 samples behind its input, as a chain with a limiter does. */
struct Late
{
    static constexpr int kFrames = 100;
    std::vector<float> held = std::vector<float>(kFrames);
    int early = kFrames;

    int run(float *samples, int frames)
    {
        held.insert(held.end(), samples, samples + frames);
        const int dropped = std::min(early, frames);
        early -= dropped;
        std::copy(held.begin() + dropped, held.begin() + frames, samples);
        held.erase(held.begin(), held.begin() + frames);
        return frames - dropped;
    }
};

struct Calls
{
    int begun = 0;
    int ended = 0;
    int closed = 0;
    /** Of the first sample in the block that came last. */
    double seconds = 0;
} calls;

const AVBaanderSound kSound{
    .begin = [](int64_t key, int rate, const AVChannelLayout *layout) -> void * {
        if (key != 7 || rate != 48000 || layout->nb_channels != 1) return nullptr;
        ++calls.begun;
        return new Late;
    },
    .process = [](void *stream, float *samples, int frames, double seconds) {
        calls.seconds = seconds;
        return static_cast<Late *>(stream)->run(samples, frames);
    },
    .end = [](void *stream, float *samples, int frames) {
        ++calls.ended;
        std::copy_n(static_cast<Late *>(stream)->held.end() - frames, frames, samples);
        return frames;
    },
    .close = [](void *stream) {
        ++calls.closed;
        delete static_cast<Late *>(stream);
    },
};

/** Whether a ramp comes out of the filter whole and in time. */
bool passes(const char *filter)
{
    constexpr int kBlock = 60;
    constexpr int kBlocks = 11;
    const auto freeGraph = [](AVFilterGraph *graph) { avfilter_graph_free(&graph); };
    const auto freeFrame = [](AVFrame *frame) { av_frame_free(&frame); };
    const std::unique_ptr<AVFilterGraph, decltype(freeGraph)> graph(avfilter_graph_alloc(), freeGraph);
    AVFilterContext *source = nullptr;
    AVFilterContext *middle = nullptr;
    AVFilterContext *sink = nullptr;
    if (avfilter_graph_create_filter(&source, avfilter_get_by_name("abuffer"), "in",
                                     "time_base=1/48000:sample_rate=48000:sample_fmt=flt:channel_layout=mono", nullptr, graph.get()) < 0
        || avfilter_graph_create_filter(&middle, avfilter_get_by_name("baander_sound"), "sound", filter, nullptr, graph.get()) < 0
        || avfilter_graph_create_filter(&sink, avfilter_get_by_name("abuffersink"), "out", nullptr, nullptr, graph.get()) < 0
        || avfilter_link(source, 0, middle, 0) < 0 || avfilter_link(middle, 0, sink, 0) < 0
        || avfilter_graph_config(graph.get(), nullptr) < 0) {
        return false;
    }
    int next = 0;
    const auto drain = [&] {
        const std::unique_ptr<AVFrame, decltype(freeFrame)> out(av_frame_alloc(), freeFrame);
        while (av_buffersink_get_frame(sink, out.get()) >= 0) {
            if (out->pts != next) return false;
            for (int i = 0; i < out->nb_samples; ++i) {
                if (reinterpret_cast<const float *>(out->data[0])[i] != static_cast<float>(next++)) return false;
            }
            av_frame_unref(out.get());
        }
        return true;
    };
    for (int block = 0; block < kBlocks; ++block) {
        const std::unique_ptr<AVFrame, decltype(freeFrame)> in(av_frame_alloc(), freeFrame);
        in->nb_samples = kBlock;
        in->format = AV_SAMPLE_FMT_FLT;
        in->sample_rate = 48000;
        in->pts = block * kBlock;
        av_channel_layout_default(&in->ch_layout, 1);
        if (av_frame_get_buffer(in.get(), 0) < 0) return false;
        for (int i = 0; i < kBlock; ++i) reinterpret_cast<float *>(in->data[0])[i] = static_cast<float>(block * kBlock + i);
        if (av_buffersrc_add_frame(source, in.get()) < 0 || !drain()) return false;
    }
    return av_buffersrc_add_frame(source, nullptr) >= 0 && drain() && next == kBlock * kBlocks;
}

} // namespace

// Smoke target for a cross-platform qt-media prefix: links libmpv, the shared
// FFmpeg libraries and the static Bånder Audio Core archive, checks that their
// runtime entry points exist and that the filter for the sound chain calls it.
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
    if (!passes("key=7") || calls.begun != 0) {
        std::fprintf(stderr, "baander_sound does not pass samples on without functions\n");
        return 1;
    }
    avfilter_baander_sound_set(&kSound);
    if (!passes("key=7") || calls.begun != 1 || calls.ended != 1 || calls.closed != 1
        || std::lround(calls.seconds * 48000) != 600) {
        std::fprintf(stderr, "baander_sound does not hand samples over\n");
        return 1;
    }
    if (!passes("key=8") || calls.begun != 1) {
        std::fprintf(stderr, "baander_sound does not pass samples on for a stream that nobody takes\n");
        return 1;
    }
    std::printf("qt-media smoke linked mpv API %lu, FFmpeg %s, bac %d channels\n",
                api, av_version_info(), 2);
    return 0;
}
