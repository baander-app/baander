#include "playback/mpv_video_player.h"

#include "core/bridge/convert.h"
#include "playback/mpv_player.h"

#include <QDir>
#include <QFile>
#include <QScopedValueRollback>
#include <QStringList>
#include <QTemporaryDir>
#include <QVariantMap>

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::playback {

namespace {

// mpv sizes subtitles for a 720-line picture; 36 is five percent of its height.
constexpr double kSubtitleFontSize = 36.0;

using Command = QScopedValueRollback<bool>;

QString secondsText(double seconds)
{
    return QString::number(seconds, 'f', 3);
}

bool writeFile(const QString &path, const std::string &bytes)
{
    QFile file(path);
    return file.open(QIODevice::WriteOnly) && file.write(bytes.data(), static_cast<qint64>(bytes.size())) == static_cast<qint64>(bytes.size());
}

client::ItemContents contentsOf(const QVariantList &tracks, const QVariantList &chapters, double duration)
{
    static const QStringList pictures{QStringLiteral("hdmv_pgs_subtitle"), QStringLiteral("dvd_subtitle"),
                                      QStringLiteral("dvb_subtitle"), QStringLiteral("xsub")};
    client::ItemContents contents;
    for (const QVariant &value : tracks) {
        const QVariantMap track = value.toMap();
        // An external track counts its streams from zero again.
        if (track.value(QStringLiteral("external")).toBool()) continue;
        const auto text = [&track](const QString &name) { return core::toCore(track.value(name).toString()); };
        const QVariantMap raw = track.value(QStringLiteral("raw")).toMap();
        const int index = track.value(QStringLiteral("ffIndex")).toInt();
        const QString type = track.value(QStringLiteral("type")).toString();
        if (type == QStringLiteral("audio")) {
            contents.audioTracks.push_back({
                .key = std::to_string(index),
                .index = index,
                .language = text(QStringLiteral("language")),
                .title = text(QStringLiteral("title")),
                .codec = text(QStringLiteral("codec")),
                .channels = track.value(QStringLiteral("demuxChannelCount")).toInt(),
                .isDefault = raw.value(QStringLiteral("default")).toBool(),
                .isCommentary = raw.value(QStringLiteral("commentary")).toBool(),
            });
            if (track.value(QStringLiteral("selected")).toBool()) contents.playingAudio = index;
        } else if (type == QStringLiteral("sub")) {
            contents.subtitleTracks.push_back({
                .key = std::to_string(index),
                .sourceKind = "embedded",
                .listingRevision = {},
                .fontKeys = {},
                .index = index,
                .language = text(QStringLiteral("language")),
                .title = text(QStringLiteral("title")),
                .codec = text(QStringLiteral("codec")),
                .isDefault = raw.value(QStringLiteral("default")).toBool(),
                .isForced = track.value(QStringLiteral("forced")).toBool(),
                .isSdh = track.value(QStringLiteral("hearingImpaired")).toBool(),
                .isText = !pictures.contains(track.value(QStringLiteral("codec")).toString()),
            });
        }
    }
    // A chapter ends where the next one starts.
    for (const QVariant &value : chapters) {
        const QVariantMap chapter = value.toMap();
        const double start = chapter.value(QStringLiteral("time")).toDouble();
        if (!contents.chapters.empty()) contents.chapters.back().end = start;
        contents.chapters.push_back({.start = start, .end = std::max(start, duration),
                                     .title = core::toCore(chapter.value(QStringLiteral("title")).toString())});
    }
    return contents;
}

} // namespace

MpvVideoPlayer::MpvVideoPlayer(Options options, QObject *parent)
    : QObject(parent)
    , options_(std::move(options))
    , factory_([] { return std::make_unique<MpvPlayer>(); })
{
    connect(&sound_, &SoundOutputWatch::lostChanged, this, [this](bool lost) { tell(&client::PlayerHandlers::silentChanged, lost); });
}

MpvVideoPlayer::~MpvVideoPlayer() = default;

client::PlayerAbilities MpvVideoPlayer::abilities() const
{
    client::PlayerAbilities abilities;
    abilities.audioDelay = abilities.trackSelection = abilities.subtitles = abilities.styledSubtitles = true;
    return abilities;
}

// The handle.

void MpvVideoPlayer::setBackend(std::unique_ptr<MediaBackend> backend)
{
    backend_ = std::move(backend);
    prepared_ = false;
    ownSubtitleStyle_.clear();
}

std::expected<void, std::string> MpvVideoPlayer::prepare()
{
    const Command command(commanded_, true);
    if (!backend_ && factory_) backend_ = factory_();
    if (!backend_) return std::unexpected("No playback backend is available.");
    const QMap<QString, QString> options = options_();
    QString error;
    if (!backend_->initialize(options, &error)) {
        return std::unexpected(error.isEmpty() ? "The playback backend could not be initialized." : core::toCore(error));
    }
    const bool first = !std::exchange(prepared_, true);
    if (first) {
        listen();
        for (const char *property : {"demuxer-cache-time", "paused-for-cache", "video-target-params"}) {
            backend_->observeProperty(QString::fromLatin1(property));
        }
        sound_.follow(backend_.get(), options.value(QStringLiteral("ao")));
        for (auto it = properties_.cbegin(); it != properties_.cend(); ++it) backend_->setPropertyString(it.key(), it.value());
    }
    // The handle outlives a video and ignores later options.
    if (options.contains(QStringLiteral("fs-screen-name"))) setScreen(options.value(QStringLiteral("fs-screen-name")));
    writeOutput(options);
    applySubtitleAppearance();
    if (first) emit prepared();
    return {};
}

void MpvVideoPlayer::changeOutput()
{
    if (!prepared_) return;
    const Command command(commanded_, true);
    const QString before = output_;
    const double position = target_.value_or(backend_->position());
    writeOutput(options_());
    if (output_ == before || !opened_) return;
    // mpv keeps the file open, but seeks to where the sound is without a picture: off by the audio
    // delay, and at the end of the file before it.
    target_ = position;
    backend_->seek(position);
}

void MpvVideoPlayer::writeOutput(const QMap<QString, QString> &options)
{
    const QString output = options.value(QStringLiteral("vo"));
    const auto openOutput = [&] {
        if (output.isEmpty()) return;
        output_ = output;
        backend_->setPropertyString(QStringLiteral("vo"), output);
    };
    const bool closes = output == QStringLiteral("null");
    if (closes) openOutput();
    for (const QString &name : {QStringLiteral("hwdec"), QStringLiteral("gpu-hwdec-interop"), QStringLiteral("target-colorspace-hint"),
                                QStringLiteral("video-timing-offset")}) {
        if (options.contains(name)) backend_->setPropertyString(name, options.value(name));
    }
    // An output reads the others when it opens.
    if (!closes) openOutput();
}

void MpvVideoPlayer::listen()
{
    MediaBackend *backend = backend_.get();
    connect(backend, &MediaBackend::positionChanged, this, [this](double position) {
        if (opened_ && std::isfinite(position) && position >= 0) tell(&client::PlayerHandlers::position, position);
    });
    connect(backend, &MediaBackend::durationChanged, this, [this](double duration) {
        if (!opened_ || !std::isfinite(duration) || duration < 0) return;
        tell(&client::PlayerHandlers::duration, duration);
        // The last chapter lasts until the end.
        if (!tracks_.isEmpty() && !chapters().isEmpty()) reportContents();
    });
    connect(backend, &MediaBackend::pauseChanged, this, [this](bool paused) {
        if (!opened_ || paused == paused_) return;
        paused_ = paused;
        tell(&client::PlayerHandlers::pauseChanged, paused);
    });
    connect(backend, &MediaBackend::playbackRestarted, this, [this] {
        target_.reset();
        if (opened_) tell(&client::PlayerHandlers::settled);
    });
    connect(backend, &MediaBackend::fileLoaded, this, &MpvVideoPlayer::fileLoaded);
    connect(backend, &MediaBackend::endFile, this, &MpvVideoPlayer::fileEnded);
    connect(backend, &MediaBackend::tracksChanged, this, [this](const QVariantList &tracks) {
        tracks_ = tracks;
        emit tracksChanged();
        if (opened_) reportContents();
        refreshStatistics();
    });
    connect(backend, &MediaBackend::propertyChanged, this, &MpvVideoPlayer::propertyChanged);
    connect(backend, &MediaBackend::clientMessage, this, &MpvVideoPlayer::clientMessage);
    connect(backend, &MediaBackend::renderUpdate, this, &MpvVideoPlayer::renderUpdateRequested);
}

void MpvVideoPlayer::write(const QString &property, const QString &value)
{
    properties_.insert(property, value);
    if (backend_) backend_->setPropertyString(property, value);
}

// The item.

std::expected<void, std::string> MpvVideoPlayer::open(const client::PlayerItem &item, bool paused)
{
    if (!prepared_) {
        if (auto ready = prepare(); !ready) return ready;
    }
    const Command command(commanded_, true);
    item_ = item.id;
    opened_ = false;
    paused_ = paused;
    loops_ = item.loops;
    frameRateGiven_ = item.frameRate > 0;
    frameRateSeen_ = false;
    sourceHdr_ = targetHdr_ = false;
    target_ = item.start;
    emit opening(item.frameRate);
    write(QStringLiteral("loop-file"), loops_ ? QStringLiteral("inf") : QStringLiteral("no"));
    if (!backend_->load(core::toQt(item.url), item.start, paused)) return std::unexpected("mpv could not load the delivered media.");
    entry_ = backend_->lastEntryId();
    sound_.start();
    return {};
}

void MpvVideoPlayer::close(client::ItemId id)
{
    if (!isCurrent(id)) return;
    const Command command(commanded_, true);
    item_ = 0;
    opened_ = false;
    subtitle_.reset();
    sound_.stop();
    backend_->stop();
    write(QStringLiteral("loop-file"), QStringLiteral("no"));
    tracks_.clear();
    decoder_.clear();
    droppedFrames_ = 0;
    emit closed();
    emit tracksChanged();
    emit statisticsChanged();
}

void MpvVideoPlayer::setPaused(client::ItemId id, bool paused)
{
    if (!isCurrent(id)) return;
    const Command command(commanded_, true);
    paused_ = paused;
    backend_->setPaused(paused);
}

void MpvVideoPlayer::seek(client::ItemId id, double seconds)
{
    if (!isCurrent(id)) return;
    const Command command(commanded_, true);
    target_ = seconds;
    backend_->seek(seconds);
}

double MpvVideoPlayer::position(client::ItemId id) const
{
    if (!isCurrent(id)) return 0;
    const double position = backend_->position();
    return std::isfinite(position) ? std::max(0.0, position) : 0;
}

void MpvVideoPlayer::setVolume(double volume)
{
    write(QStringLiteral("volume"), QString::number(volume * 100, 'f', 4));
}

void MpvVideoPlayer::setMuted(bool muted)
{
    write(QStringLiteral("mute"), muted ? QStringLiteral("yes") : QStringLiteral("no"));
}

void MpvVideoPlayer::setSpeed(double speed)
{
    write(QStringLiteral("speed"), QString::number(speed));
}

void MpvVideoPlayer::setAudioDelay(client::ItemId id, double seconds)
{
    if (isCurrent(id)) write(QStringLiteral("audio-delay"), secondsText(seconds));
}

// Tracks and subtitles.

QVariantList MpvVideoPlayer::chapters() const
{
    return backend_ ? backend_->property(QStringLiteral("chapter-list")).toList() : QVariantList();
}

bool MpvVideoPlayer::selectTrack(client::ItemId id, const client::TrackChoice &choice)
{
    if (!isCurrent(id) || !opened_) return false;
    const Command command(commanded_, true);
    if (!choice.stream) return choice.kind == client::TrackKind::Subtitle && backend_->selectSubtitleTrack(-1);
    const QString type = choice.kind == client::TrackKind::Video ? QStringLiteral("video")
        : choice.kind == client::TrackKind::Audio ? QStringLiteral("audio") : QStringLiteral("sub");
    return backend_->selectTrackByStreamIndex(type, *choice.stream);
}

bool MpvVideoPlayer::showSubtitleFile(client::ItemId id, const client::SubtitleFile &file)
{
    if (!isCurrent(id)) return false;
    hideSubtitleFile(id);
    const Command command(commanded_, true);
    auto directory = std::make_unique<QTemporaryDir>();
    const QDir fonts(directory->filePath(QStringLiteral("fonts")));
    const QString path = directory->filePath(file.format == "ass" ? QStringLiteral("subtitle.ass") : QStringLiteral("subtitle.vtt"));
    if (!directory->isValid() || !writeFile(path, file.bytes)) return false;
    if (!file.fonts.empty()) {
        if (!fonts.mkpath(QStringLiteral("."))) return false;
        for (const client::SubtitleFont &font : file.fonts) {
            const bool isOpenType = font.mimeType.contains("otf") || font.mimeType.contains("opentype");
            const QString name = core::toQt(font.key) + (isOpenType ? QStringLiteral(".otf") : QStringLiteral(".ttf"));
            if (!writeFile(fonts.filePath(name), font.bytes)) return false;
        }
        backend_->setPropertyString(QStringLiteral("sub-fonts-dir"), fonts.path());
    }
    if (!backend_->addSubtitleFile(path, core::toQt(file.title), core::toQt(file.language))) return false;
    subtitle_ = std::move(directory);
    return true;
}

void MpvVideoPlayer::hideSubtitleFile(client::ItemId id)
{
    if (!isCurrent(id) || !subtitle_) return;
    const Command command(commanded_, true);
    backend_->removeExternalSubtitles();
    subtitle_.reset();
}

void MpvVideoPlayer::setSubtitleDelay(client::ItemId id, double seconds)
{
    if (isCurrent(id)) write(QStringLiteral("sub-delay"), secondsText(seconds));
}

void MpvVideoPlayer::setSubtitleAppearance(const QString &size, bool background)
{
    const double scale = size == QStringLiteral("small") ? 0.8 : size == QStringLiteral("large") ? 1.25 : 1.0;
    subtitleStyle_ = {
        {QStringLiteral("sub-font-size"), QString::number(kSubtitleFontSize * scale)},
        {QStringLiteral("sub-border-style"),
         background ? QStringLiteral("background-box") : QStringLiteral("outline-and-shadow")},
        {QStringLiteral("sub-back-color"),
         background ? QStringLiteral("#CC000000") : QStringLiteral("#00000000")},
    };
    applySubtitleAppearance();
}

void MpvVideoPlayer::resetSubtitleAppearance()
{
    subtitleStyle_.clear();
    applySubtitleAppearance();
}

void MpvVideoPlayer::raiseSubtitles(double share)
{
    write(QStringLiteral("sub-pos"), QString::number(100 * (1 - std::clamp(share, 0.0, 1.0)), 'f', 2));
}

void MpvVideoPlayer::applySubtitleAppearance()
{
    if (!prepared_) return;
    if (!subtitleStyle_.isEmpty() && ownSubtitleStyle_.isEmpty()) {
        for (auto it = subtitleStyle_.cbegin(); it != subtitleStyle_.cend(); ++it) {
            ownSubtitleStyle_.insert(it.key(), backend_->propertyString(it.key()));
        }
    }
    const QMap<QString, QString> &style = subtitleStyle_.isEmpty() ? ownSubtitleStyle_ : subtitleStyle_;
    for (auto it = style.cbegin(); it != style.cend(); ++it) backend_->setPropertyString(it.key(), it.value());
}

// What mpv reports.

template<class... Arguments, class... Values>
void MpvVideoPlayer::tell(std::function<void(client::ItemId, Arguments...)> client::PlayerHandlers::*handler, Values... values)
{
    events_.enqueue([this, handler, id = item_, ... values = std::move(values)] {
        // The core may set other handlers in this one.
        const auto receiver = handlers_.*handler;
        if (receiver) receiver(id, values...);
    });
    if (commanded_) QMetaObject::invokeMethod(this, &MpvVideoPlayer::deliver, Qt::QueuedConnection);
    else deliver();
}

void MpvVideoPlayer::deliver()
{
    while (!events_.isEmpty()) events_.dequeue()();
}

void MpvVideoPlayer::fileLoaded(qint64 entry)
{
    // During load() the backend does not say yet which entry it made.
    if (item_ == 0 || (!commanded_ && entry != entry_)) return;
    opened_ = true;
    const client::ItemId id = item_;
    tell(&client::PlayerHandlers::started);
    if (id != item_) return;
    if (const double duration = backend_->duration(); duration > 0) tell(&client::PlayerHandlers::duration, duration);
    if (!tracks_.isEmpty()) reportContents();
    refreshStatistics();
}

void MpvVideoPlayer::fileEnded(const QString &reason, qint64 entry)
{
    // Any other reason answers a command.
    if (item_ == 0 || entry != entry_ || (reason != QStringLiteral("eof") && reason != QStringLiteral("error") && reason != QStringLiteral("no-output"))) return;
    if (reason == QStringLiteral("eof")) {
        if (!loops_) tell(&client::PlayerHandlers::ended, client::PlayerEnd::Finished);
        return;
    }
    opened_ = false;
    tell(&client::PlayerHandlers::ended, reason == QStringLiteral("error") ? client::PlayerEnd::Failed : client::PlayerEnd::NoOutput);
}

void MpvVideoPlayer::propertyChanged(const QString &name, const QVariant &value)
{
    sound_.propertyChanged(name, value);
    if (name == QStringLiteral("hwdec-current") || name == QStringLiteral("frame-drop-count")) return refreshStatistics();
    if (item_ == 0) return;
    if (name == QStringLiteral("estimated-vf-fps") || name == QStringLiteral("container-fps")) {
        const double rate = value.toDouble();
        if (!(rate > 0) || std::exchange(frameRateSeen_, true)) return;
        if (!frameRateGiven_) emit frameRateFound(rate);
        tell(&client::PlayerHandlers::frameRate, rate);
    } else if (name == QStringLiteral("eof-reached")) {
        // With keep-open mpv sends no end-file event for a file that has played through.
        if (value.toBool() && opened_) fileEnded(QStringLiteral("eof"), entry_);
    } else if (name == QStringLiteral("demuxer-cache-time")) {
        const double until = value.toDouble();
        tell(&client::PlayerHandlers::buffered, std::isfinite(until) ? std::max(0.0, until) : 0.0);
    } else if (name == QStringLiteral("paused-for-cache")) {
        tell(&client::PlayerHandlers::waitingChanged, value.toBool());
    } else if (name == QStringLiteral("video-params") || name == QStringLiteral("video-target-params")) {
        const QString transfer = value.toMap().value(QStringLiteral("gamma")).toString();
        // mpv sends SDR in the HDR format of a screen that is in HDR.
        (name == QStringLiteral("video-params") ? sourceHdr_ : targetHdr_)
            = transfer == QStringLiteral("pq") || transfer == QStringLiteral("hlg");
        tell(&client::PlayerHandlers::hdrChanged, sourceHdr_ && targetHdr_);
    } else if (name == QStringLiteral("audio-out-params")) {
        const QString format = value.toMap().value(QStringLiteral("format")).toString();
        tell(&client::PlayerHandlers::passthroughChanged, format.startsWith(QStringLiteral("spdif")));
    }
}

void MpvVideoPlayer::reportContents()
{
    tell(&client::PlayerHandlers::contentsChanged, contentsOf(tracks_, chapters(), backend_->duration()));
}

void MpvVideoPlayer::refreshStatistics()
{
    QString decoder = backend_->propertyString(QStringLiteral("hwdec-current"));
    if (decoder.isEmpty() || decoder == QStringLiteral("no")) {
        decoder.clear();
        for (const QVariant &entry : std::as_const(tracks_)) {
            const QVariantMap track = entry.toMap();
            if (track.value(QStringLiteral("type")).toString() != QStringLiteral("video")) continue;
            decoder = track.value(QStringLiteral("decoder")).toString();
            if (decoder.isEmpty()) decoder = track.value(QStringLiteral("codec")).toString();
            break;
        }
    }
    const int dropped = static_cast<int>(backend_->propertyDouble(QStringLiteral("frame-drop-count"), droppedFrames_));
    if (decoder == decoder_ && dropped == droppedFrames_) return;
    decoder_ = decoder;
    droppedFrames_ = dropped;
    emit statisticsChanged();
}

} // namespace baander::playback
