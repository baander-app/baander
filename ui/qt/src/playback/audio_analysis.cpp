#include "playback/audio_analysis.h"

#include "baander/client/media/sound_chain.h"

#include <QByteArray>
#include <QDebug>
#include <QStringList>

#include <algorithm>
#include <chrono>
#include <cmath>
#include <limits>
#include <mutex>
#include <string>
#include <utility>
#include <vector>

#if BAANDER_QT_HAVE_FFMPEG
#include <locale.h>
#ifdef Q_OS_MACOS
#include <xlocale.h>
#endif
extern "C" {
#include <libavfilter/avfilter.h>
#include <libavfilter/buffersink.h>
#include <libavfilter/buffersrc.h>
#include <libavutil/channel_layout.h>
#include <libavutil/frame.h>
}
#endif

namespace baander::playback {

namespace {

using namespace std::chrono_literals;

/** The band around 1 kHz; the lowest is 20 Hz and the highest 20 kHz. */
constexpr int kReferenceBand = 17;
/** 40 ms at the 48 kHz that the samples are measured at. */
constexpr int kFrameSamples = 1920;
/** The width of a third of an octave. */
constexpr double kThirdOctaveQ = 4.318473;
/** A frame further ahead than the audio buffer reaches belongs to a position the listener left. */
constexpr double kLongestLeadSeconds = 3.0;

double decibels(const char *value)
{
    bool ok = false;
    const double number = QByteArray(value).toDouble(&ok);
    return ok && !std::isnan(number) ? std::clamp(number, AudioAnalysis::kFloorDb, 24.0) : AudioAnalysis::kFloorDb;
}

double power(double db)
{
    return db <= AudioAnalysis::kFloorDb ? 0.0 : std::pow(10.0, db / 10.0);
}

/** The filters that measure, from samples of any format to frames whose metadata has the figures. */
QString filters()
{
    // Each band gets a channel of its own, because one `bandpass` filters only the channel `c` names.
    const QList<double> centres = AudioAnalysis::frequencies();
    QStringList channels;
    QStringList copies;
    QStringList bands;
    for (qsizetype band = 0; band < centres.size(); ++band) {
        const QString channel = QStringLiteral("USR%1").arg(100 + band);
        channels.append(channel);
        copies.append(QStringLiteral("c%1=0.5*c0+0.5*c1").arg(band));
        bands.append(QStringLiteral("bandpass=f=%1:t=q:w=%2:c=%3").arg(centres.at(band), 0, 'f', 4).arg(kThirdOctaveQ).arg(channel));
    }
    return QStringList{
        QStringLiteral("aresample=48000"),
        QStringLiteral("aformat=channel_layouts=stereo"),
        QStringLiteral("ebur128=metadata=1"),
        QStringLiteral("asetnsamples=n=%1:p=0").arg(kFrameSamples),
        QStringLiteral("pan=quad|c0=c0|c1=c1|c2=0.5*c0+0.5*c1|c3=0.5*c0-0.5*c1"),
        QStringLiteral("astats=metadata=1:reset=1:measure_perchannel=RMS_level:measure_overall=none"),
        QStringLiteral("pan=%1|%2").arg(channels.join(QLatin1Char('+')), copies.join(QLatin1Char('|'))),
        bands.join(QLatin1Char(',')),
        bands.join(QLatin1Char(',')),
        QStringLiteral("astats=metadata=1:reset=1:measure_perchannel=Peak_level:measure_overall=none"),
    }.join(QLatin1Char(','));
}

} // namespace

struct AudioAnalysis::Arrivals
{
    void add(Frame frame)
    {
        const std::scoped_lock lock(mutex);
        frames.push_back(std::move(frame));
        if (frames.size() == 1 && receiver != nullptr) QMetaObject::invokeMethod(receiver, &AudioAnalysis::receive, Qt::QueuedConnection);
    }

    std::vector<Frame> take()
    {
        const std::scoped_lock lock(mutex);
        return std::exchange(frames, {});
    }

    std::mutex mutex;
    std::vector<Frame> frames;
    AudioAnalysis *receiver = nullptr;
};

#if BAANDER_QT_HAVE_FFMPEG
/**
 * The C locale for this thread. FFmpeg reads the arguments of its filters with sscanf, which takes the decimal point
 * from the locale, and on macOS the order of letters as well: there `[A-Z]` also matches the `c` of a channel's number.
 */
class CLocale
{
public:
    CLocale() = default;
    Q_DISABLE_COPY_MOVE(CLocale)
#ifdef Q_OS_WIN
    ~CLocale()
    {
        setlocale(LC_ALL, previous_.c_str());
        _configthreadlocale(ownLocales_);
    }

private:
    int ownLocales_ = _configthreadlocale(_ENABLE_PER_THREAD_LOCALE);
    std::string previous_ = setlocale(LC_ALL, nullptr);
    const char *locale_ = setlocale(LC_ALL, "C");
#else
    ~CLocale()
    {
        uselocale(previous_);
        freelocale(locale_);
    }

private:
    locale_t locale_ = newlocale(LC_ALL_MASK, "C", nullptr);
    locale_t previous_ = uselocale(locale_);
#endif
};

class AudioAnalysis::Measurement
{
public:
    Measurement(int sampleRate, const AVChannelLayout &layout, std::shared_ptr<Arrivals> arrivals)
        : sampleRate_(sampleRate)
        , arrivals_(std::move(arrivals))
        , graph_(avfilter_graph_alloc())
        , in_(av_frame_alloc())
        , out_(av_frame_alloc())
    {
        av_channel_layout_copy(&layout_, &layout);
        char name[128];
        av_channel_layout_describe(&layout, name, sizeof(name));
        // mpv's thread has time for it, as it had for the same filters in mpv.
        graph_->nb_threads = 1;
        const QString text = QStringLiteral("abuffer@in=time_base=1/%1:sample_rate=%1:sample_fmt=flt:channel_layout=%2,%3,abuffersink@out")
                                 .arg(QString::number(sampleRate), QString::fromUtf8(name), filters());
        [[maybe_unused]] const CLocale locale;
        AVFilterInOut *inputs = nullptr;
        AVFilterInOut *outputs = nullptr;
        const int parsed = avfilter_graph_parse2(graph_.get(), text.toUtf8().constData(), &inputs, &outputs);
        avfilter_inout_free(&inputs);
        avfilter_inout_free(&outputs);
        if (parsed < 0 || avfilter_graph_config(graph_.get(), nullptr) < 0) {
            qWarning() << "The audio analysis could not measure" << name << "at" << sampleRate;
            return;
        }
        source_ = avfilter_graph_get_filter(graph_.get(), "abuffer@in");
        sink_ = avfilter_graph_get_filter(graph_.get(), "abuffersink@out");
    }

    ~Measurement() { av_channel_layout_uninit(&layout_); }
    Measurement(const Measurement &) = delete;
    Measurement &operator=(const Measurement &) = delete;

    bool isReady() const { return source_ != nullptr && sink_ != nullptr; }

    void measure(std::span<const float> samples, double seconds)
    {
        in_->format = AV_SAMPLE_FMT_FLT;
        in_->sample_rate = sampleRate_;
        in_->nb_samples = static_cast<int>(samples.size()) / layout_.nb_channels;
        av_channel_layout_copy(&in_->ch_layout, &layout_);
        if (std::isfinite(seconds)) next_ = std::llround(seconds * sampleRate_);
        in_->pts = next_;
        next_ += in_->nb_samples;
        if (av_frame_get_buffer(in_.get(), 0) >= 0) {
            std::ranges::transform(samples, reinterpret_cast<float *>(in_->data[0]), client::withoutDamage);
            // It takes the samples and leaves an empty frame.
            av_buffersrc_add_frame(source_, in_.get());
        }
        av_frame_unref(in_.get());
        while (av_buffersink_get_frame(sink_, out_.get()) >= 0) {
            arrivals_->add(read(*out_));
            av_frame_unref(out_.get());
        }
    }

private:
    Frame read(const AVFrame &measured) const
    {
        const auto figure = [&measured](const QByteArray &key) {
            const AVDictionaryEntry *const entry = av_dict_get(measured.metadata, key.constData(), nullptr, 0);
            return entry != nullptr ? decibels(entry->value) : kFloorDb;
        };
        const auto figures = [&figure](const char *name, QList<double> &of) {
            for (qsizetype channel = 0; channel < of.size(); ++channel) {
                of[channel] = figure("lavfi.astats." + QByteArray::number(channel + 1) + '.' + name);
            }
        };
        Frame frame;
        frame.seconds = std::max(0.0, static_cast<double>(measured.pts) * av_q2d(av_buffersink_get_time_base(sink_)));
        frame.momentaryLufs = figure("lavfi.r128.M");
        figures("RMS_level", frame.levels);
        figures("Peak_level", frame.bands);
        return frame;
    }

    struct Free
    {
        void operator()(AVFilterGraph *graph) const { avfilter_graph_free(&graph); }
        void operator()(AVFrame *frame) const { av_frame_free(&frame); }
    };

    int sampleRate_;
    AVChannelLayout layout_{};
    std::shared_ptr<Arrivals> arrivals_;
    std::unique_ptr<AVFilterGraph, Free> graph_;
    std::unique_ptr<AVFrame, Free> in_;
    std::unique_ptr<AVFrame, Free> out_;
    AVFilterContext *source_ = nullptr;
    AVFilterContext *sink_ = nullptr;
    /** The time of the next sample, counted in samples. */
    std::int64_t next_ = 0;
};
#endif

AudioAnalysis::AudioAnalysis(QObject *parent)
    : QObject(parent)
    , arrivals_(std::make_shared<Arrivals>())
    , playhead_([] { return std::numeric_limits<double>::infinity(); })
{
    arrivals_->receiver = this;
    timer_.setInterval(20ms);
    connect(&timer_, &QTimer::timeout, this, &AudioAnalysis::showDueFrames);
}

AudioAnalysis::~AudioAnalysis()
{
    const std::scoped_lock lock(arrivals_->mutex);
    arrivals_->receiver = nullptr;
}

QList<double> AudioAnalysis::frequencies()
{
    QList<double> centres;
    for (int band = 0; band < kBandCount; ++band) centres.append(1000.0 * std::exp2((band - kReferenceBand) / 3.0));
    return centres;
}

SampleTap AudioAnalysis::tap() const
{
    return [arrivals = arrivals_]([[maybe_unused]] int sampleRate, [[maybe_unused]] const AVChannelLayout &layout) -> SampleListener {
#if BAANDER_QT_HAVE_FFMPEG
        const auto measurement = std::make_shared<Measurement>(sampleRate, layout, arrivals);
        if (measurement->isReady()) return [measurement](std::span<const float> samples, double seconds) { measurement->measure(samples, seconds); };
#endif
        return {};
    };
}

void AudioAnalysis::setAvailable(bool available)
{
    if (available_ == available) return;
    available_ = available;
    if (!available) reset();
    emit availableChanged();
}

void AudioAnalysis::reset()
{
    waiting_.clear();
    timer_.stop();
    current_ = {};
    emit updated();
}

void AudioAnalysis::watch(QObject *viewer)
{
    if (viewer == nullptr || viewers_.contains(viewer)) return;
    viewers_.insert(viewer);
    connect(viewer, &QObject::destroyed, this, &AudioAnalysis::unwatch);
    if (viewers_.size() > 1) return;
    emit watchedChanged();
}

void AudioAnalysis::unwatch(QObject *viewer)
{
    if (!viewers_.remove(viewer)) return;
    disconnect(viewer, &QObject::destroyed, this, &AudioAnalysis::unwatch);
    if (!viewers_.isEmpty()) return;
    emit watchedChanged();
    reset();
}

double AudioAnalysis::correlation() const
{
    // With mid = (L+R)/2 and side = (L-R)/2, the mean of L*R is the mean of mid² - side².
    const double channels = std::sqrt(power(leftDb()) * power(rightDb()));
    return channels > 0 ? std::clamp((power(midDb()) - power(sideDb())) / channels, -1.0, 1.0) : 0.0;
}

void AudioAnalysis::receive()
{
    // Some may still arrive when the last viewer has gone.
    for (Frame &frame : arrivals_->take()) {
        if (isWatched()) waiting_.enqueue(std::move(frame));
    }
    if (!waiting_.isEmpty() && !timer_.isActive()) timer_.start();
}

void AudioAnalysis::showDueFrames()
{
    const double now = playhead_();
    bool shown = false;
    while (!waiting_.isEmpty() && (waiting_.head().seconds <= now || waiting_.head().seconds > now + kLongestLeadSeconds)) {
        const Frame frame = waiting_.dequeue();
        if (frame.seconds > now) continue;
        current_ = frame;
        shown = true;
    }
    if (waiting_.isEmpty()) timer_.stop();
    if (shown) emit updated();
}

} // namespace baander::playback
