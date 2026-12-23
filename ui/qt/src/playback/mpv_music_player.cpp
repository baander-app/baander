#include "playback/mpv_music_player.h"

#include "core/bridge/convert.h"
#include "playback/equalizer_chain.h"
#include "playback/mpv_player.h"
#include "playback/trusted_roots.h"

#include <QScopedValueRollback>
#include <QVariantMap>

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::playback {

namespace {

const QString kAudioDevice = QStringLiteral("audio-device");
const QString kAudioDeviceList = QStringLiteral("audio-device-list");
const QString kAudioFilter = QStringLiteral("af");

using Command = QScopedValueRollback<bool>;

QString yesNo(bool value)
{
    return value ? QStringLiteral("yes") : QStringLiteral("no");
}

QString deviceOption(const QString &output)
{
    return output.isEmpty() ? QStringLiteral("auto") : output;
}

bool isOff(const MediaBackend &mpv, const QString &option)
{
    const QString value = mpv.propertyString(option);
    return value == QStringLiteral("no") || value == QStringLiteral("false");
}

double sampleRateOf(const QVariant &audioParameters)
{
    return audioParameters.toMap().value(QStringLiteral("samplerate")).toDouble();
}

/** mpv sends the samples to the output in the format they were decoded to. */
bool isSameFormat(const QVariant &decoded, const QVariant &output)
{
    const QVariantMap in = decoded.toMap();
    const QVariantMap out = output.toMap();
    const QString format = in.value(QStringLiteral("format")).toString();
    return !format.isEmpty() && sampleRateOf(decoded) > 0
        && std::ranges::all_of(QStringList{QStringLiteral("format"), QStringLiteral("samplerate"), QStringLiteral("channel-count"),
                                           QStringLiteral("channels")},
                               [&](const QString &name) { return in.value(name) == out.value(name); });
}

} // namespace

MpvMusicPlayer::MpvMusicPlayer(QObject *parent)
    : QObject(parent)
    , factory_([] { return std::make_unique<MpvPlayer>(); })
{
    connect(&analysis_, &AudioAnalysis::filterChanged, this, [this] {
        if (main_.initialized) writeFilters(main_, false);
    });
    connect(&buffers_, &EncodedTrackStreams::wanted, this, [this](client::BufferId id) { tell(handlers_.bufferWanted, id); });
    connect(&buffers_, &EncodedTrackStreams::grew, this, [this](client::BufferId id) { tell(handlers_.bufferGrew, id); });
    connect(&buffers_, &EncodedTrackStreams::failed, this, [this](client::BufferId id) { tell(handlers_.bufferFailed, id); });
}

MpvMusicPlayer::~MpvMusicPlayer()
{
    handlers_ = {};
    // A handle waits for its reader when it ends.
    buffers_.clear();
}

client::PlayerAbilities MpvMusicPlayer::abilities() const
{
    return {.followingItems = true, .gapless = true, .secondItem = true, .processing = true,
            .exclusiveOutput = true, .audioDelay = true, .outputs = true, .analysis = true};
}

// The two handles.

QMap<QString, QString> MpvMusicPlayer::options(const Handle &handle, const std::vector<client::SoundStage> &sound) const
{
    QMap<QString, QString> options{
        {QStringLiteral("config"), QStringLiteral("no")},
        {QStringLiteral("vo"), QStringLiteral("null")},
        {QStringLiteral("vid"), QStringLiteral("no")},
        {QStringLiteral("force-window"), QStringLiteral("no")},
        {QStringLiteral("idle"), QStringLiteral("yes")},
        {QStringLiteral("prefetch-playlist"), QStringLiteral("yes")},
        {QStringLiteral("cache"), QStringLiteral("yes")},
        {QStringLiteral("gapless-audio"), exclusive_ ? QStringLiteral("weak") : QStringLiteral("yes")},
        {QStringLiteral("audio-exclusive"), yesNo(exclusive_)},
        {QStringLiteral("replaygain"), QStringLiteral("no")},
        {QStringLiteral("mute"), yesNo(muted_)},
        {QStringLiteral("volume"), QString::number(volume_ * handle.level * 100, 'f', 4)},
        {QStringLiteral("speed"), QString::number(speed_)},
    };
    if (!audioDriver_.isEmpty()) options.insert(QStringLiteral("ao"), audioDriver_);
    if (!output_.isEmpty()) options.insert(kAudioDevice, output_);
    if (!sound.empty()) options.insert(kAudioFilter, EqualizerChain::build(sound).mpvAudioFilter);
    options.insert(optionOverrides_);
    return options;
}

std::expected<void, std::string> MpvMusicPlayer::initialize(Handle &handle, const std::vector<client::SoundStage> &sound)
{
    if (handle.initialized) return {};
    if (!handle.backend && factory_) handle.backend = factory_();
    if (!handle.backend) return std::unexpected("No playback backend is available.");
    handle.backend->setStreamOpener([buffers = &buffers_](const QString &url) { return buffers->open(url); });
    QString error;
    if (!handle.backend->initialize(options(handle, sound), &error)) {
        return std::unexpected(error.isEmpty() ? "The playback backend could not be initialized." : core::toCore(error));
    }
    handle.initialized = true;
    listen(handle.backend.get());
    if (followingOutputs_) handle.backend->observeProperty(kAudioDeviceList);
    return {};
}

const MpvMusicPlayer::Handle *MpvMusicPlayer::find(client::ItemId id) const
{
    if (id == 0) return nullptr;
    return id == main_.current ? &main_ : id == second_.current ? &second_ : nullptr;
}

QString MpvMusicPlayer::urlOf(const client::PlayerItem &item)
{
    if (item.buffer == 0) return core::toQt(item.url);
    buffers_.add(item.buffer);
    return EncodedTrackStreams::url(item.buffer, item.start > 0);
}

void MpvMusicPlayer::take(Handle &handle, client::ItemId id)
{
    handle.items = {{handle.backend->lastEntryId(), id}};
    handle.current = id;
    handle.opened = false;
}

void MpvMusicPlayer::release(Handle &handle)
{
    handle.items.clear();
    handle.current = 0;
    handle.opened = false;
    handle.level = 1;
    if (!handle.initialized) return;
    handle.backend->stop();
    writeVolume(handle);
}

std::expected<void, std::string> MpvMusicPlayer::open(const client::PlayerItem &item, bool paused)
{
    const Command command(commanded_, true);
    if (second_.current != 0) release(second_);
    main_.level = item.level;
    if (auto ready = initialize(main_, item.sound); !ready) return ready;
    writeVolume(main_);
    setFilters(main_, EqualizerChain::build(item.sound).stages, true);
    if (!main_.backend->load(urlOf(item), item.start, paused)) return std::unexpected("mpv could not load the track.");
    main_.paused = paused;
    take(main_, item.id);
    return {};
}

bool MpvMusicPlayer::append(const client::PlayerItem &item)
{
    const Command command(commanded_, true);
    refreshTrustedRoots(urlOf(item));
    if (main_.current == 0
        || !main_.backend->command({QStringLiteral("loadfile"), urlOf(item), QStringLiteral("append-play"), QStringLiteral("-1"),
                                    MpvPlayer::loadOptions(item.start)})) {
        return false;
    }
    main_.items.insert(main_.backend->lastEntryId(), item.id);
    return true;
}

void MpvMusicPlayer::dropFollowing()
{
    const Command command(commanded_, true);
    // It keeps the entry mpv plays, which may be one it moved on to a moment ago. That one's event is on its way,
    // so its item stays in `items`.
    if (main_.initialized) main_.backend->command({QStringLiteral("playlist-clear")});
}

bool MpvMusicPlayer::openBeside(const client::PlayerItem &item)
{
    const Command command(commanded_, true);
    if (main_.current == 0) return false;
    second_.level = item.level;
    if (!initialize(second_, item.sound)) return false;
    writeVolume(second_);
    setFilters(second_, EqualizerChain::build(item.sound).stages, true);
    if (!second_.backend->load(urlOf(item), item.start, false)) return false;
    second_.paused = false;
    take(second_, item.id);
    return true;
}

void MpvMusicPlayer::close(client::ItemId id)
{
    const Command command(commanded_, true);
    Handle *handle = find(id);
    if (handle == nullptr) return;
    if (handle == &main_ && second_.current != 0) {
        std::swap(main_, second_);
        handle = &second_;
    }
    release(*handle);
}

void MpvMusicPlayer::setPaused(client::ItemId id, bool paused)
{
    const Command command(commanded_, true);
    Handle *handle = find(id);
    if (handle == nullptr) return;
    handle->paused = paused;
    handle->backend->setPaused(paused);
}

void MpvMusicPlayer::seek(client::ItemId id, double seconds)
{
    const Command command(commanded_, true);
    Handle *handle = find(id);
    if (handle == nullptr) return;
    renewFilters(*handle);
    handle->backend->seek(seconds);
}

double MpvMusicPlayer::position(client::ItemId id) const
{
    const Handle *handle = find(id);
    return handle == nullptr ? 0 : handle->backend->position();
}

// The sound.

void MpvMusicPlayer::setEach(const QString &property, const QString &value)
{
    for (Handle *handle : {&main_, &second_}) {
        if (handle->initialized) handle->backend->setPropertyString(property, value);
    }
}

void MpvMusicPlayer::writeVolume(Handle &handle)
{
    handle.backend->setPropertyString(QStringLiteral("volume"), QString::number(volume_ * handle.level * 100, 'f', 4));
}

void MpvMusicPlayer::setLevel(client::ItemId id, double level)
{
    const Command command(commanded_, true);
    Handle *handle = find(id);
    if (handle == nullptr) return;
    handle->level = level;
    writeVolume(*handle);
}

void MpvMusicPlayer::setVolume(double volume)
{
    const Command command(commanded_, true);
    volume_ = volume;
    for (Handle *handle : {&main_, &second_}) {
        if (handle->backend) writeVolume(*handle);
    }
}

void MpvMusicPlayer::setMuted(bool muted)
{
    const Command command(commanded_, true);
    muted_ = muted;
    setEach(QStringLiteral("mute"), yesNo(muted));
}

void MpvMusicPlayer::setSpeed(double speed)
{
    const Command command(commanded_, true);
    speed_ = speed;
    setEach(QStringLiteral("speed"), QString::number(speed));
}

void MpvMusicPlayer::setExclusive(bool exclusive)
{
    const Command command(commanded_, true);
    exclusive_ = exclusive;
    setEach(QStringLiteral("audio-exclusive"), yesNo(exclusive));
    // The samples of the next track may be of another format, and `yes` would convert them.
    setEach(QStringLiteral("gapless-audio"), exclusive ? QStringLiteral("weak") : QStringLiteral("yes"));
}

void MpvMusicPlayer::setAudioDelay(client::ItemId id, double seconds)
{
    const Command command(commanded_, true);
    if (Handle *handle = find(id)) handle->backend->setPropertyString(QStringLiteral("audio-delay"), QString::number(seconds, 'f', 3));
}

bool MpvMusicPlayer::isExact(client::ItemId id) const
{
    if (id == 0 || id != main_.current || !exclusive_) return false;
    const MediaBackend &mpv = *main_.backend;
    return std::abs(mpv.propertyDouble(QStringLiteral("volume")) - 100) <= 0.01
        && isOff(mpv, QStringLiteral("mute")) && isOff(mpv, QStringLiteral("replaygain"))
        && isSameFormat(mpv.property(QStringLiteral("audio-params")), mpv.property(QStringLiteral("audio-out-params")));
}

void MpvMusicPlayer::setSound(client::ItemId id, const std::vector<client::SoundStage> &sound)
{
    const Command command(commanded_, true);
    if (Handle *handle = find(id)) setFilters(*handle, EqualizerChain::build(sound).stages, false);
}

void MpvMusicPlayer::setFilters(Handle &handle, const QStringList &filters, bool rebuild)
{
    const auto commands = rebuild || handle.builtFilters.isEmpty() || filters.isEmpty()
        ? std::nullopt : EqualizerChain::commandsBetween(handle.runningFilters, filters);
    const bool sent = commands && std::ranges::all_of(*commands, [&handle](const FilterCommand &command) {
        return handle.backend->command({QStringLiteral("af-command"), QStringLiteral("baander"), command.key, command.value, command.target});
    });
    handle.runningFilters = filters;
    if (!sent) handle.builtFilters = filters;
    writeFilters(handle, rebuild);
}

void MpvMusicPlayer::renewFilters(Handle &handle)
{
    if (handle.runningFilters != handle.builtFilters) setFilters(handle, handle.runningFilters, true);
}

void MpvMusicPlayer::writeFilters(Handle &handle, bool always)
{
    QString property;
    if (!handle.builtFilters.isEmpty()) {
        // mpv keeps the running filter for an entry whose text is the same, so the analysis can come and
        // go without a rebuild of the equalizer.
        QStringList entries{&handle == &main_ ? analysis_.mpvAudioFilter() : QString(),
                            EqualizerChain::graphOf(handle.builtFilters).mpvAudioFilter};
        entries.removeAll(QString());
        property = entries.join(QLatin1Char(','));
    }
    if (property == handle.audioFilter && (!always || property.isEmpty())) return;
    handle.audioFilter = property;
    handle.backend->setPropertyString(kAudioFilter, property);
}

// The outputs.

void MpvMusicPlayer::setOutput(const std::string &name)
{
    const Command command(commanded_, true);
    output_ = core::toQt(name);
    setEach(kAudioDevice, deviceOption(output_));
    for (Handle *handle : {&main_, &second_}) {
        if (handle->initialized) renewFilters(*handle);
    }
}

void MpvMusicPlayer::followOutputs()
{
    const Command command(commanded_, true);
    if (!std::exchange(followingOutputs_, true)) {
        for (Handle *handle : {&main_, &second_}) {
            if (handle->initialized) handle->backend->observeProperty(kAudioDeviceList);
        }
    }
    // Without a handle there is no list. One that cannot start says why when an item is opened.
    if (!initialize(main_, {})) return;
    // mpv itself reports the list only when it changes.
    QMetaObject::invokeMethod(this, [this] {
        if (const QVariant devices = main_.backend->property(kAudioDeviceList); devices.isValid()) reportOutputs(devices);
    }, Qt::QueuedConnection);
}

void MpvMusicPlayer::reportOutputs(const QVariant &devices)
{
    std::vector<client::AudioOutput> outputs;
    for (const QVariant &value : devices.toList()) {
        const QVariantMap device = value.toMap();
        const QString name = device.value(QStringLiteral("name")).toString();
        if (!name.startsWith(audioDriver_ + QLatin1Char('/'))) continue;
        const QString description = device.value(QStringLiteral("description")).toString();
        outputs.push_back({.name = core::toCore(name), .label = core::toCore(description.isEmpty() ? name : description)});
    }
    tell(handlers_.outputsChanged, std::move(outputs));
}

// What mpv reports.

template<class... Arguments, class... Values>
void MpvMusicPlayer::tell(const std::function<void(Arguments...)> &handler, Values &&...values)
{
    if (commanded_ || !handler) return;
    // The core may set other handlers in this one.
    const auto call = handler;
    call(std::forward<Values>(values)...);
}

void MpvMusicPlayer::listen(MediaBackend *backend)
{
    connect(backend, &MediaBackend::positionChanged, this, [this, backend](double position) {
        const Handle &handle = handleOf(backend);
        if (handle.opened) tell(handlers_.position, handle.current, position);
    });
    connect(backend, &MediaBackend::durationChanged, this, [this, backend](double duration) {
        const Handle &handle = handleOf(backend);
        if (handle.opened) tell(handlers_.duration, handle.current, duration);
    });
    connect(backend, &MediaBackend::playbackRestarted, this, [this, backend] {
        const Handle &handle = handleOf(backend);
        if (handle.opened) tell(handlers_.settled, handle.current);
    });
    connect(backend, &MediaBackend::pauseChanged, this, [this, backend] { pauseChanged(handleOf(backend)); });
    connect(backend, &MediaBackend::fileLoaded, this, [this, backend](qint64 entry) { fileLoaded(handleOf(backend), entry); });
    connect(backend, &MediaBackend::endFile, this,
            [this, backend](const QString &reason, qint64 entry) { fileEnded(handleOf(backend), reason, entry); });
    connect(backend, &MediaBackend::entryReplaced, this,
            [this, backend](qint64 entry, qint64 first, int count) { entryReplaced(handleOf(backend), entry, first, count); });
    connect(backend, &MediaBackend::propertyChanged, this,
            [this, backend](const QString &name, const QVariant &value) { propertyChanged(handleOf(backend), name, value); });
}

void MpvMusicPlayer::fileLoaded(Handle &handle, qint64 entry)
{
    const client::ItemId id = handle.items.value(entry);
    if (id == 0) return;
    // mpv built the graph of a following item from the property.
    if (id != handle.current) handle.runningFilters = handle.builtFilters;
    handle.current = id;
    handle.opened = true;
    tell(handlers_.started, id);
    // What mpv found out as it opened the item. The core may have closed it since.
    if (const Handle *now = find(id)) {
        if (const double duration = now->backend->duration(); duration > 0) tell(handlers_.duration, id, duration);
    }
    if (const Handle *now = find(id); now != nullptr && now->waiting) tell(handlers_.waitingChanged, id, true);
}

void MpvMusicPlayer::fileEnded(Handle &handle, const QString &reason, qint64 entry)
{
    static const QHash<QString, client::PlayerEnd> ends{
        {QStringLiteral("eof"), client::PlayerEnd::Finished},
        {QStringLiteral("error"), client::PlayerEnd::Failed},
        {QStringLiteral("no-output"), client::PlayerEnd::NoOutput},
    };
    const client::ItemId id = handle.items.take(entry);
    // Until mpv opens the next one, its position may already be that one's.
    if (id == handle.current) handle.opened = false;
    // Any other reason answers a command.
    const auto end = ends.constFind(reason);
    if (id == 0 || end == ends.cend()) return;
    // mpv goes on to the next entry of the item's playlist.
    if (*end != client::PlayerEnd::NoOutput && std::ranges::contains(handle.items, id)) return;
    tell(handlers_.ended, id, *end);
}

void MpvMusicPlayer::entryReplaced(Handle &handle, qint64 entry, qint64 first, int count)
{
    const client::ItemId id = handle.items.take(entry);
    if (id == 0) return;
    for (int i = 0; i < count; ++i) handle.items.insert(first + i, id);
    if (id == handle.current) handle.opened = false;
    if (count == 0) tell(handlers_.ended, id, client::PlayerEnd::Failed);
}

void MpvMusicPlayer::pauseChanged(Handle &handle)
{
    // The events of several commands arrive one by one, so only the present state says whether another one paused.
    const bool paused = handle.backend->isPaused();
    if (commanded_ || !handle.opened || paused == handle.paused) return;
    handle.paused = paused;
    tell(handlers_.pauseChanged, handle.current, paused);
}

void MpvMusicPlayer::propertyChanged(Handle &handle, const QString &name, const QVariant &value)
{
    static const QStringList decidingExactness{
        QStringLiteral("audio-params"), QStringLiteral("audio-out-params"), QStringLiteral("volume"),
        QStringLiteral("mute"), QStringLiteral("replaygain"), QStringLiteral("audio-exclusive"),
    };
    const client::ItemId id = handle.current;
    if (name == kAudioDeviceList) {
        if (&handle == &main_) reportOutputs(value);
    } else if (name == QStringLiteral("paused-for-cache")) {
        handle.waiting = value.toBool();
        if (id != 0) tell(handlers_.waitingChanged, id, handle.waiting);
    } else if (decidingExactness.contains(name)) {
        const double rate = name == QStringLiteral("audio-params") ? sampleRateOf(value) : 0;
        if (id != 0 && rate >= 8000 && rate <= 384000) tell(handlers_.sampleRate, id, static_cast<int>(std::lround(rate)));
        if (&handle == &main_) tell(handlers_.exactnessChanged);
    }
}

} // namespace baander::playback
