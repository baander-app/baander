#include "playback/sound_filter.h"

#include "baander/client/media/sound_chain.h"

#include <atomic>
#include <cmath>
#include <mutex>
#include <optional>
#include <span>
#include <unordered_map>
#include <utility>
#include <variant>

#if BAANDER_QT_HAVE_FFMPEG
extern "C" {
#include <libavfilter/baander_sound.h>
#include <libavutil/channel_layout.h>
}
#endif

namespace baander::playback {

struct SoundLine::State
{
    struct Ended
    {
        std::int64_t key;
        client::SoundChain chain;
        std::vector<std::uint8_t> opposite;
    };

    /** The chain is for the song that follows without a gap. */
    void keep(Ended last)
    {
        const std::scoped_lock lock(mutex);
        ended.emplace(std::move(last));
    }

    /** The chain of the song before this one, if it is for the same format. A song that ended and begins again has jumped. */
    std::optional<client::SoundChain> take(std::int64_t key, int sampleRate, const std::vector<std::uint8_t> &opposite)
    {
        const std::scoped_lock lock(mutex);
        auto last = std::exchange(ended, std::nullopt);
        if (!last || last->key == key || last->chain.sampleRate() != sampleRate || last->opposite != opposite) return std::nullopt;
        return std::move(last->chain);
    }

    std::mutex mutex;
    std::optional<Ended> ended;
    SampleTap tap;
    /** Of the tap. */
    std::atomic<unsigned> version = 0;
};

SoundLine::SoundLine() : state_(std::make_unique<State>()) {}
SoundLine::~SoundLine() = default;

void SoundLine::setTap(SampleTap tap)
{
    const std::scoped_lock lock(state_->mutex);
    state_->tap = std::move(tap);
    state_->version.fetch_add(1, std::memory_order_release);
}

/** Written by the player and read where mpv filters. */
struct EntrySound::Shared
{
    explicit Shared(std::shared_ptr<SoundLine> of) : line(std::move(of)) {}

    std::vector<client::SoundStage> read(unsigned &seen)
    {
        const std::scoped_lock lock(mutex);
        seen = version.load(std::memory_order_relaxed);
        return stages;
    }

    void write(std::vector<client::SoundStage> to)
    {
        const std::scoped_lock lock(mutex);
        stages = std::move(to);
        version.fetch_add(1, std::memory_order_release);
    }

    const std::shared_ptr<SoundLine> line;
    std::mutex mutex;
    std::vector<client::SoundStage> stages;
    std::atomic<unsigned> version = 0;
};

/** The functions of the filter, and the entries it may ask for. */
struct SoundFilter
{
    using Shared = EntrySound::Shared;
    using Line = SoundLine::State;

    std::int64_t add(std::shared_ptr<Shared> entry)
    {
        const std::scoped_lock lock(mutex);
        entries.emplace(++lastKey, std::move(entry));
        return lastKey;
    }

    void remove(std::int64_t key)
    {
        const std::scoped_lock lock(mutex);
        entries.erase(key);
    }

    std::shared_ptr<Shared> find(std::int64_t key)
    {
        const std::scoped_lock lock(mutex);
        const auto entry = entries.find(key);
        return entry == entries.end() ? nullptr : entry->second;
    }

    static SoundFilter &instance();
    static Line &lineOf(const Shared &entry) { return *entry.line->state_; }

    std::mutex mutex;
    std::unordered_map<std::int64_t, std::shared_ptr<Shared>> entries;
    std::int64_t lastKey = 0;
};

#if BAANDER_QT_HAVE_FFMPEG
namespace {

/** The channel on the other side, or the channel itself for one in the middle. */
AVChannel oppositeOf(AVChannel channel)
{
    static constexpr std::pair<AVChannel, AVChannel> kPairs[] = {
        {AV_CHAN_FRONT_LEFT, AV_CHAN_FRONT_RIGHT},
        {AV_CHAN_BACK_LEFT, AV_CHAN_BACK_RIGHT},
        {AV_CHAN_FRONT_LEFT_OF_CENTER, AV_CHAN_FRONT_RIGHT_OF_CENTER},
        {AV_CHAN_SIDE_LEFT, AV_CHAN_SIDE_RIGHT},
        {AV_CHAN_TOP_FRONT_LEFT, AV_CHAN_TOP_FRONT_RIGHT},
        {AV_CHAN_TOP_BACK_LEFT, AV_CHAN_TOP_BACK_RIGHT},
        {AV_CHAN_STEREO_LEFT, AV_CHAN_STEREO_RIGHT},
        {AV_CHAN_WIDE_LEFT, AV_CHAN_WIDE_RIGHT},
        {AV_CHAN_SURROUND_DIRECT_LEFT, AV_CHAN_SURROUND_DIRECT_RIGHT},
        {AV_CHAN_TOP_SIDE_LEFT, AV_CHAN_TOP_SIDE_RIGHT},
        {AV_CHAN_BOTTOM_FRONT_LEFT, AV_CHAN_BOTTOM_FRONT_RIGHT},
    };
    for (const auto &[left, right] : kPairs) {
        if (channel == left) return right;
        if (channel == right) return left;
    }
    return channel;
}

std::vector<std::uint8_t> oppositesOf(const AVChannelLayout &layout)
{
    std::vector<std::uint8_t> opposites;
    for (int channel = 0; channel < layout.nb_channels; ++channel) {
        const AVChannel other = oppositeOf(av_channel_layout_channel_from_index(&layout, static_cast<unsigned>(channel)));
        const int index = av_channel_layout_index_from_channel(&layout, other);
        opposites.push_back(static_cast<std::uint8_t>(index < 0 ? channel : index));
    }
    return opposites;
}

/** What mpv plays of an entry until it jumps or ends. */
struct Stream
{
    explicit Stream(const AVChannelLayout &of) : opposite(oppositesOf(of)) { av_channel_layout_copy(&layout, &of); }
    ~Stream() { av_channel_layout_uninit(&layout); }
    Stream(const Stream &) = delete;
    Stream &operator=(const Stream &) = delete;

    SoundFilter::Line &line() const { return SoundFilter::lineOf(*sound); }

    std::int64_t key = 0;
    int sampleRate = 0;
    AVChannelLayout layout{};
    std::shared_ptr<SoundFilter::Shared> sound;
    std::vector<std::uint8_t> opposite;
    unsigned version = 0;
    std::optional<client::SoundChain> chain;
    SampleListener listener;
    /** Of the tap that the listener is from. */
    unsigned tapVersion = 0;
    bool ended = false;
};

void *begin(std::int64_t key, int sampleRate, const AVChannelLayout *layout) noexcept
{
    auto sound = SoundFilter::instance().find(key);
    // A channel's number has eight bits.
    if (sound == nullptr || sampleRate <= 0 || layout->nb_channels <= 0 || layout->nb_channels > 256) return nullptr;
    auto *const stream = new Stream(*layout);
    stream->key = key;
    stream->sampleRate = sampleRate;
    stream->sound = std::move(sound);
    const std::vector<client::SoundStage> stages = stream->sound->read(stream->version);
    stream->chain = stream->line().take(key, sampleRate, stream->opposite);
    if (stream->chain) stream->chain->set(stages);
    else stream->chain.emplace(stages, sampleRate, stream->opposite);
    return stream;
}

std::span<float> samplesOf(const Stream &stream, float *samples, int frames)
{
    return {samples, static_cast<std::size_t>(frames) * stream.opposite.size()};
}

void listen(Stream &stream, std::span<const float> samples, double seconds)
{
    SoundFilter::Line &line = stream.line();
    if (stream.tapVersion != line.version.load(std::memory_order_acquire)) {
        SampleTap tap;
        {
            const std::scoped_lock lock(line.mutex);
            stream.tapVersion = line.version.load(std::memory_order_relaxed);
            tap = line.tap;
        }
        stream.listener = tap ? tap(stream.sampleRate, stream.layout) : SampleListener();
    }
    if (stream.listener) stream.listener(samples, seconds);
}

int process(void *opened, float *samples, int frames, double seconds) noexcept
{
    Stream &stream = *static_cast<Stream *>(opened);
    listen(stream, samplesOf(stream, samples, frames), seconds);
    if (stream.version != stream.sound->version.load(std::memory_order_acquire)) stream.chain->set(stream.sound->read(stream.version));
    return static_cast<int>(stream.chain->process(std::span<const float>(samplesOf(stream, samples, frames)), samples));
}

int end(void *opened, float *samples, int) noexcept
{
    Stream &stream = *static_cast<Stream *>(opened);
    stream.ended = true;
    // The chain holds back the frames that the filter has not got from it, and so writes as many.
    return static_cast<int>(stream.chain->end(samples));
}

void close(void *opened) noexcept
{
    const std::unique_ptr<Stream> stream(static_cast<Stream *>(opened));
    if (stream->ended) {
        stream->line().keep({.key = stream->key, .chain = std::move(*stream->chain), .opposite = std::move(stream->opposite)});
    }
}

} // namespace
#endif

SoundFilter &SoundFilter::instance()
{
    // mpv's threads may outlive the static objects of the process.
    static SoundFilter *const filter = [] {
#if BAANDER_QT_HAVE_FFMPEG
        static const AVBaanderSound functions{.begin = begin, .process = process, .end = end, .close = close};
        avfilter_baander_sound_set(&functions);
#endif
        return new SoundFilter;
    }();
    return *filter;
}

EntrySound::EntrySound(std::shared_ptr<SoundLine> line, std::vector<client::SoundStage> stages)
    : shared_(std::make_shared<Shared>(std::move(line)))
{
    shared_->write(std::move(stages));
    key_ = SoundFilter::instance().add(shared_);
}

EntrySound::~EntrySound()
{
    if (shared_ != nullptr) SoundFilter::instance().remove(key_);
}

EntrySound::EntrySound(EntrySound &&other) noexcept = default;

EntrySound &EntrySound::operator=(EntrySound &&other) noexcept
{
    std::swap(key_, other.key_);
    std::swap(shared_, other.shared_);
    return *this;
}

QString EntrySound::mpvAudioFilter() const
{
    return QStringLiteral("@baander:lavfi=[baander_sound=key=%1]").arg(key_);
}

void EntrySound::set(std::vector<client::SoundStage> stages)
{
    shared_->write(std::move(stages));
}

namespace {

QString number(double value, int decimals)
{
    return QString::number(value, 'f', decimals);
}

QString decibels(double value)
{
    return (value < 0 ? QStringLiteral("%1 dB") : QStringLiteral("+%1 dB")).arg(number(value, 1));
}

struct StageText
{
    QString operator()(const client::Gain &gain) const
    {
        return QStringLiteral("Gain: %1").arg(decibels(20 * std::log10(gain.factor)));
    }

    QString operator()(const client::Biquad &filter) const
    {
        return QStringLiteral("Filter: %1 %2 %3 / %4 %5")
            .arg(number(filter.b0, 6), number(filter.b1, 6), number(filter.b2, 6), number(filter.a1, 6), number(filter.a2, 6));
    }

    QString operator()(const client::Compressor &compressor) const
    {
        return QStringLiteral("Compressor: %1, %2:1, knee %3 dB, %4 ms, %5 ms")
            .arg(decibels(compressor.threshold), number(compressor.ratio, 1), number(compressor.knee, 0), number(compressor.attack, 0),
                 number(compressor.release, 0));
    }

    QString operator()(const client::ChannelMatrix &matrix) const
    {
        return QStringLiteral("Channels: %1 of each, %2 of the opposite one").arg(number(matrix.direct, 3), number(matrix.cross, 3));
    }

    QString operator()(const client::Limiter &limiter) const
    {
        return QStringLiteral("Limiter: %1").arg(decibels(20 * std::log10(limiter.limit)));
    }
};

} // namespace

QStringList describeSound(const std::vector<client::SoundStage> &stages)
{
    QStringList lines;
    for (const client::SoundStage &stage : stages) lines.append(std::visit(StageText(), stage));
    return lines;
}

} // namespace baander::playback
