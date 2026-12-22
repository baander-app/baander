#include "playback/loudness_measure.h"

#include "core/bridge/convert.h"

#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QSaveFile>
#include <QStandardPaths>

#include <vector>

#ifdef BAANDER_QT_HAVE_FFMPEG
extern "C" {
#include <libavcodec/avcodec.h>
#include <libavformat/avformat.h>
#include <libavutil/channel_layout.h>
#include <libavutil/mathematics.h>
#include <libavutil/opt.h>
#include <libavutil/samplefmt.h>
#include <libswresample/swresample.h>
}
#endif

namespace baander::playback {

LoudnessMeasurement LoudnessMeasurement::fromCore(const std::optional<client::Loudness> &loudness)
{
    if (!loudness) return {};
    return {.valid = true,
            .integratedLufs = loudness->integratedLufs,
            .samplePeakDbfs = loudness->samplePeakDbfs,
            .truePeakDbtp = loudness->truePeakDbtp,
            .sampleRate = loudness->sampleRate,
            .channels = loudness->channels,
            .sampleFormat = core::toQt(loudness->sampleFormat)};
}

std::optional<client::Loudness> LoudnessMeasurement::toCore() const
{
    if (!valid) return std::nullopt;
    return client::Loudness{.integratedLufs = integratedLufs,
                            .samplePeakDbfs = samplePeakDbfs,
                            .truePeakDbtp = truePeakDbtp,
                            .sampleRate = sampleRate,
                            .channels = channels,
                            .sampleFormat = core::toCore(sampleFormat)};
}

#ifdef BAANDER_QT_HAVE_FFMPEG

namespace {

/** Turns decoded frames into the meter's samples, also when the source changes its format on the way. */
class Resampler
{
public:
    Resampler(int sampleRate, int channels) : sampleRate_(sampleRate), channels_(channels) {}
    ~Resampler() { reset(); }
    Resampler(const Resampler &) = delete;
    Resampler &operator=(const Resampler &) = delete;

    bool convert(const AVFrame *frame, const client::SampleSink &sink)
    {
        if (!configure(frame)) return false;
        if (frame->nb_samples <= 0) return true;
        const int room = static_cast<int>(av_rescale_rnd(swr_get_delay(context_, frame->sample_rate) + frame->nb_samples,
                                                         sampleRate_, frame->sample_rate, AV_ROUND_UP));
        std::vector<float> samples(static_cast<std::size_t>(room) * static_cast<std::size_t>(channels_));
        uint8_t *out[] = {reinterpret_cast<uint8_t *>(samples.data())};
        const int produced = swr_convert(context_, out, room, const_cast<const uint8_t **>(frame->extended_data), frame->nb_samples);
        if (produced < 0) return false;
        sink(std::span(samples).first(static_cast<std::size_t>(produced) * static_cast<std::size_t>(channels_)));
        return true;
    }

private:
    void reset()
    {
        swr_free(&context_);
        av_channel_layout_uninit(&layout_);
    }

    bool configure(const AVFrame *frame)
    {
        const auto format = static_cast<AVSampleFormat>(frame->format);
        if (frame->ch_layout.nb_channels <= 0 || frame->sample_rate <= 0 || format == AV_SAMPLE_FMT_NONE) return false;
        if (context_ != nullptr && rate_ == frame->sample_rate && format_ == format
            && av_channel_layout_compare(&layout_, &frame->ch_layout) == 0) {
            return true;
        }
        reset();
        if (av_channel_layout_copy(&layout_, &frame->ch_layout) < 0) return false;
        rate_ = frame->sample_rate;
        format_ = format;
        AVChannelLayout wanted{};
        av_channel_layout_default(&wanted, channels_);
        const AVChannelLayout *out = frame->ch_layout.nb_channels == channels_ ? &frame->ch_layout : &wanted;
        const int allocated = swr_alloc_set_opts2(&context_, out, AV_SAMPLE_FMT_FLT, sampleRate_, &layout_, format, rate_, 0, nullptr);
        return allocated >= 0 && swr_init(context_) >= 0;
    }

    int sampleRate_;
    int channels_;
    SwrContext *context_ = nullptr;
    /** The format of the frames the context takes. */
    AVChannelLayout layout_{};
    int rate_ = 0;
    AVSampleFormat format_ = AV_SAMPLE_FMT_NONE;
};

} // namespace

bool FfmpegLoudnessMeasurer::available()
{
    return true;
}

LoudnessMeasurement FfmpegLoudnessMeasurer::measure(const QString &url)
{
    LoudnessMeasurement result;
    if (url.isEmpty()) return result;
    static bool networkInitialized = false;
    if (!networkInitialized) {
        avformat_network_init();
        networkInitialized = true;
    }

    AVFormatContext *format = nullptr;
    const QByteArray encoded = url.toUtf8();
    if (avformat_open_input(&format, encoded.constData(), nullptr, nullptr) < 0 || format == nullptr) {
        return result;
    }
    AVCodecContext *codec = nullptr;
    AVPacket *packet = nullptr;
    AVFrame *frame = nullptr;

    do {
        if (avformat_find_stream_info(format, nullptr) < 0) break;
        const AVCodec *decoder = nullptr;
        const int streamIndex = av_find_best_stream(format, AVMEDIA_TYPE_AUDIO, -1, -1, &decoder, 0);
        if (streamIndex < 0 || decoder == nullptr) break;
        AVStream *stream = format->streams[streamIndex];
        codec = avcodec_alloc_context3(decoder);
        if (codec == nullptr || avcodec_parameters_to_context(codec, stream->codecpar) < 0) break;
        if (avcodec_open2(codec, decoder, nullptr) < 0) break;
        packet = av_packet_alloc();
        frame = av_frame_alloc();
        if (packet == nullptr || frame == nullptr) break;

        const int sampleRate = codec->sample_rate;
        const int channels = codec->ch_layout.nb_channels > 0 && codec->ch_layout.nb_channels <= client::kMostLoudnessChannels
            ? codec->ch_layout.nb_channels : 2;
        Resampler resampler(sampleRate, channels);
        const auto loudness = client::measureLoudness(sampleRate, channels, [&](const client::SampleSink &sink) {
            const auto drain = [&] {
                while (true) {
                    const int received = avcodec_receive_frame(codec, frame);
                    if (received == AVERROR(EAGAIN) || received == AVERROR_EOF) return true;
                    if (received < 0) return false;
                    const bool converted = resampler.convert(frame, sink);
                    av_frame_unref(frame);
                    if (!converted) return false;
                }
            };
            while (av_read_frame(format, packet) >= 0) {
                const bool sent = packet->stream_index != streamIndex || avcodec_send_packet(codec, packet) >= 0;
                av_packet_unref(packet);
                if (!sent || !drain()) return false;
            }
            avcodec_send_packet(codec, nullptr);
            return drain();
        });
        if (!loudness) break;
        result = LoudnessMeasurement::fromCore(loudness);
        result.sampleFormat = QString::fromLatin1(av_get_sample_fmt_name(codec->sample_fmt));
    } while (false);

    av_frame_free(&frame);
    av_packet_free(&packet);
    avcodec_free_context(&codec);
    avformat_close_input(&format);
    return result;
}

#else

bool FfmpegLoudnessMeasurer::available()
{
    return false;
}

LoudnessMeasurement FfmpegLoudnessMeasurer::measure(const QString &)
{
    return {};
}

#endif

LoudnessCache::LoudnessCache(QString path)
    : path_(std::move(path))
{
    if (path_.isEmpty()) path_ = defaultPath();
    load();
}

QString LoudnessCache::defaultPath()
{
    return QDir(QStandardPaths::writableLocation(QStandardPaths::AppDataLocation))
        .filePath(QStringLiteral("loudness-cache.json"));
}

bool LoudnessCache::load(QString *error)
{
    entries_ = {};
    if (path_.isEmpty() || !QFileInfo::exists(path_)) {
        if (error != nullptr) error->clear();
        return true;
    }
    QFile file(path_);
    if (!file.open(QIODevice::ReadOnly)) {
        if (error != nullptr) *error = QStringLiteral("Could not read the loudness cache %1.").arg(path_);
        return false;
    }
    const auto stored = client::Json::parse(core::bytesToCore(file.readAll()));
    if (!stored || !stored->isObject()) {
        if (error != nullptr) *error = QStringLiteral("The loudness cache %1 is malformed.").arg(path_);
        return false;
    }
    entries_ = client::LoudnessCache(*stored);
    if (error != nullptr) error->clear();
    return true;
}

bool LoudnessCache::save(QString *error) const
{
    if (path_.isEmpty()) {
        if (error != nullptr) *error = QStringLiteral("The loudness cache has no path.");
        return false;
    }
    const QFileInfo info(path_);
    if (!QDir().mkpath(info.absolutePath())) {
        if (error != nullptr) *error = QStringLiteral("Could not create the loudness cache directory.");
        return false;
    }
    QSaveFile file(path_);
    if (!file.open(QIODevice::WriteOnly)) {
        if (error != nullptr) *error = QStringLiteral("Could not write the loudness cache %1.").arg(path_);
        return false;
    }
    file.write(core::bytesToQt(entries_.toJson().dump()));
    if (!file.commit()) {
        if (error != nullptr) *error = QStringLiteral("Could not commit the loudness cache %1.").arg(path_);
        return false;
    }
    if (error != nullptr) error->clear();
    return true;
}

std::optional<LoudnessMeasurement> LoudnessCache::measurement(const QString &trackId) const
{
    const auto found = entries_.find(core::toCore(trackId));
    return found ? std::optional(LoudnessMeasurement::fromCore(found)) : std::nullopt;
}

void LoudnessCache::store(const QString &trackId, const LoudnessMeasurement &measurement)
{
    auto loudness = measurement.toCore();
    if (trackId.isEmpty() || !loudness) return;
    entries_.store(core::toCore(trackId), *std::move(loudness));
    save();
}

void LoudnessCache::remove(const QString &trackId)
{
    if (entries_.remove(core::toCore(trackId))) save();
}

void LoudnessCache::clear()
{
    if (entries_.size() == 0) return;
    entries_ = {};
    save();
}

} // namespace baander::playback
