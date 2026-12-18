#include "playback/loudness_measure.h"

#include "aac.h"

#include <QDateTime>
#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QJsonDocument>
#include <QJsonValue>
#include <QMap>
#include <QSaveFile>
#include <QStandardPaths>

#include <algorithm>
#include <cmath>
#include <cstring>
#include <limits>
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

QJsonObject LoudnessMeasurement::toJson() const
{
    return QJsonObject{
        {QStringLiteral("integratedLufs"), integratedLufs},
        {QStringLiteral("samplePeakDbfs"), samplePeakDbfs},
        {QStringLiteral("truePeakDbtp"), truePeakDbtp},
        {QStringLiteral("sampleRate"), sampleRate},
        {QStringLiteral("channels"), channels},
        {QStringLiteral("sampleFormat"), sampleFormat},
    };
}

std::optional<LoudnessMeasurement> LoudnessMeasurement::fromJson(const QJsonObject &json)
{
    const QJsonValue integrated = json.value(QStringLiteral("integratedLufs"));
    if (!integrated.isDouble()) return std::nullopt;
    const double lufs = integrated.toDouble();
    if (!std::isfinite(lufs)) return std::nullopt;
    LoudnessMeasurement measurement;
    measurement.valid = true;
    measurement.integratedLufs = lufs;
    measurement.samplePeakDbfs = json.value(QStringLiteral("samplePeakDbfs")).toDouble();
    measurement.truePeakDbtp = json.value(QStringLiteral("truePeakDbtp")).toDouble();
    measurement.sampleRate = json.value(QStringLiteral("sampleRate")).toInt();
    measurement.channels = json.value(QStringLiteral("channels")).toInt();
    measurement.sampleFormat = json.value(QStringLiteral("sampleFormat")).toString();
    return measurement;
}

LoudnessMeasurement measureLoudnessPcm(const float *interleaved, qint64 frames, int sampleRate,
                                       int channels, const QString &sampleFormat)
{
    LoudnessMeasurement result;
    if (interleaved == nullptr || frames <= 0 || channels < 1 || channels > 6
        || sampleRate < 8000 || sampleRate > 384000) {
        return result;
    }
    AacLoudnessMeter *meter = aac_loudness_create(sampleRate, channels);
    if (meter == nullptr) return result;
    constexpr qint64 chunkFrames = 4096;
    for (qint64 offset = 0; offset < frames; offset += chunkFrames) {
        const qint64 count = std::min(chunkFrames, frames - offset);
        aac_loudness_feed(meter, interleaved + offset * channels, static_cast<int>(count));
    }
    AacLoudnessInfo info;
    std::memset(&info, 0, sizeof(info));
    const int status = aac_loudness_result(meter, &info);
    aac_loudness_destroy(meter);
    if (status != AAC_OK) return result;
    result.valid = true;
    result.integratedLufs = info.integrated_lkfs;
    result.samplePeakDbfs = info.sample_peak_dbfs;
    result.truePeakDbtp = info.true_peak_dbtp;
    result.sampleRate = sampleRate;
    result.channels = channels;
    result.sampleFormat = sampleFormat;
    return result;
}

#ifdef BAANDER_QT_HAVE_FFMPEG

namespace {

struct SwrState
{
    SwrContext *context = nullptr;
    AVChannelLayout inLayout{};
    AVChannelLayout outLayout{};
    int inRate = 0;
    AVSampleFormat inFormat = AV_SAMPLE_FMT_NONE;
    int outChannels = 0;

    ~SwrState() { reset(); }

    void reset()
    {
        if (context != nullptr) swr_free(&context);
        av_channel_layout_uninit(&inLayout);
        av_channel_layout_uninit(&outLayout);
        inRate = 0;
        inFormat = AV_SAMPLE_FMT_NONE;
        outChannels = 0;
    }

    bool configure(const AVFrame *frame)
    {
        const int channels = frame->ch_layout.nb_channels;
        const int rate = frame->sample_rate;
        const auto format = static_cast<AVSampleFormat>(frame->format);
        if (channels <= 0 || rate <= 0 || format == AV_SAMPLE_FMT_NONE) return false;
        if (context != nullptr && inRate == rate && inFormat == format && outChannels == channels
            && av_channel_layout_compare(&inLayout, &frame->ch_layout) == 0) {
            return true;
        }
        reset();
        if (av_channel_layout_copy(&inLayout, &frame->ch_layout) < 0) return false;
        inRate = rate;
        inFormat = format;
        outChannels = channels <= 6 ? channels : 2;
        if (channels <= 6) {
            if (av_channel_layout_copy(&outLayout, &frame->ch_layout) < 0) return false;
        } else {
            av_channel_layout_default(&outLayout, 2);
        }
        if (swr_alloc_set_opts2(&context, &outLayout, AV_SAMPLE_FMT_FLT, rate,
                                &inLayout, format, rate, 0, nullptr) < 0
            || context == nullptr || swr_init(context) < 0) {
            reset();
            return false;
        }
        return true;
    }
};

bool feedFrame(AacLoudnessMeter *meter, SwrState &swr, const AVFrame *frame)
{
    if (!swr.configure(frame)) return false;
    const int inputSamples = frame->nb_samples;
    if (inputSamples <= 0) return true;
    const int outSamples = static_cast<int>(av_rescale_rnd(
        swr_get_delay(swr.context, frame->sample_rate) + inputSamples,
        frame->sample_rate, frame->sample_rate, AV_ROUND_UP));
    std::vector<float> converted(static_cast<size_t>(outSamples) * swr.outChannels);
    uint8_t *out[] = {reinterpret_cast<uint8_t *>(converted.data())};
    const int produced = swr_convert(swr.context, out, outSamples,
                                     const_cast<const uint8_t **>(frame->extended_data), inputSamples);
    if (produced < 0) return false;
    if (produced > 0) aac_loudness_feed(meter, converted.data(), produced);
    return true;
}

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
    AacLoudnessMeter *meter = nullptr;
    AVCodecContext *codec = nullptr;
    AVPacket *packet = nullptr;
    AVFrame *frame = nullptr;
    SwrState swr;
    bool ok = false;

    do {
        if (avformat_find_stream_info(format, nullptr) < 0) break;
        const AVCodec *decoder = nullptr;
        const int streamIndex = av_find_best_stream(format, AVMEDIA_TYPE_AUDIO, -1, -1, &decoder, 0);
        if (streamIndex < 0 || decoder == nullptr) break;
        AVStream *stream = format->streams[streamIndex];
        codec = avcodec_alloc_context3(decoder);
        if (codec == nullptr || avcodec_parameters_to_context(codec, stream->codecpar) < 0) break;
        if (avcodec_open2(codec, decoder, nullptr) < 0) break;
        const int channels = codec->ch_layout.nb_channels > 0 ? codec->ch_layout.nb_channels : 2;
        if (codec->sample_rate < 8000 || codec->sample_rate > 384000) break;
        const int meterChannels = channels > 6 ? 2 : channels;
        // The meter follows L, R, C, LFE, Ls, Rs; wider layouts are downmixed to stereo.
        meter = aac_loudness_create(codec->sample_rate, meterChannels);
        if (meter != nullptr) result.channels = meterChannels;
        if (meter == nullptr) break;
        result.sampleFormat = QString::fromLatin1(av_get_sample_fmt_name(codec->sample_fmt));
        packet = av_packet_alloc();
        frame = av_frame_alloc();
        if (packet == nullptr || frame == nullptr) break;

        bool decodeFailed = false;
        auto drain = [&]() -> bool {
            while (true) {
                const int received = avcodec_receive_frame(codec, frame);
                if (received == AVERROR(EAGAIN) || received == AVERROR_EOF) return true;
                if (received < 0) return false;
                const bool fed = feedFrame(meter, swr, frame);
                av_frame_unref(frame);
                if (!fed) return false;
            }
        };

        while (av_read_frame(format, packet) >= 0) {
            if (packet->stream_index != streamIndex) {
                av_packet_unref(packet);
                continue;
            }
            if (avcodec_send_packet(codec, packet) < 0) {
                av_packet_unref(packet);
                decodeFailed = true;
                break;
            }
            av_packet_unref(packet);
            if (!drain()) {
                decodeFailed = true;
                break;
            }
        }
        if (!decodeFailed) {
            avcodec_send_packet(codec, nullptr);
            decodeFailed = !drain();
        }
        if (decodeFailed) break;

        AacLoudnessInfo info;
        std::memset(&info, 0, sizeof(info));
        if (aac_loudness_result(meter, &info) != AAC_OK) break;
        result.valid = true;
        result.integratedLufs = info.integrated_lkfs;
        result.samplePeakDbfs = info.sample_peak_dbfs;
        result.truePeakDbtp = info.true_peak_dbtp;
        result.sampleRate = codec->sample_rate;
        ok = true;
    } while (false);

    if (meter != nullptr) aac_loudness_destroy(meter);
    if (frame != nullptr) av_frame_free(&frame);
    if (packet != nullptr) av_packet_free(&packet);
    if (codec != nullptr) avcodec_free_context(&codec);
    if (format != nullptr) avformat_close_input(&format);
    return ok ? result : LoudnessMeasurement{};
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
    entries_.clear();
    if (path_.isEmpty() || !QFileInfo::exists(path_)) {
        if (error != nullptr) error->clear();
        return true;
    }
    QFile file(path_);
    if (!file.open(QIODevice::ReadOnly)) {
        if (error != nullptr) *error = QStringLiteral("Could not read the loudness cache %1.").arg(path_);
        return false;
    }
    QJsonParseError parseError{};
    const QJsonDocument document = QJsonDocument::fromJson(file.readAll(), &parseError);
    if (parseError.error != QJsonParseError::NoError || !document.isObject()) {
        if (error != nullptr) *error = QStringLiteral("The loudness cache %1 is malformed.").arg(path_);
        return false;
    }
    const QJsonObject tracks = document.object().value(QStringLiteral("tracks")).toObject();
    for (auto it = tracks.constBegin(); it != tracks.constEnd(); ++it) {
        if (!it.value().isObject()) continue;
        const auto measurement = LoudnessMeasurement::fromJson(it.value().toObject());
        if (measurement) entries_.insert(it.key(), *measurement);
    }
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
    QJsonObject tracks;
    for (auto it = entries_.cbegin(); it != entries_.cend(); ++it) {
        tracks.insert(it.key(), it.value().toJson());
    }
    const QJsonObject root{
        {QStringLiteral("version"), 1},
        {QStringLiteral("tracks"), tracks},
    };
    QSaveFile file(path_);
    if (!file.open(QIODevice::WriteOnly)) {
        if (error != nullptr) *error = QStringLiteral("Could not write the loudness cache %1.").arg(path_);
        return false;
    }
    file.write(QJsonDocument(root).toJson(QJsonDocument::Compact));
    if (!file.commit()) {
        if (error != nullptr) *error = QStringLiteral("Could not commit the loudness cache %1.").arg(path_);
        return false;
    }
    if (error != nullptr) error->clear();
    return true;
}

std::optional<LoudnessMeasurement> LoudnessCache::measurement(const QString &trackId) const
{
    const auto it = entries_.constFind(trackId);
    if (it == entries_.constEnd()) return std::nullopt;
    return *it;
}

void LoudnessCache::store(const QString &trackId, const LoudnessMeasurement &measurement)
{
    if (trackId.isEmpty() || !measurement.valid) return;
    entries_.insert(trackId, measurement);
    save();
}

void LoudnessCache::remove(const QString &trackId)
{
    if (entries_.remove(trackId) > 0) save();
}

void LoudnessCache::clear()
{
    if (entries_.isEmpty()) return;
    entries_.clear();
    save();
}

} // namespace baander::playback
