#include "playback/video_player_session.h"

#include "core/bridge/qt_loop_host.h"
#include "core/watch_together_reporter.h"

#include "baander/client/media/playback_information.h"

namespace baander::playback {

namespace {

const QString kNoSubtitles = QStringLiteral("off");

/** What the two kinds of track have in common. */
template<class Track>
QVariantMap trackToQt(const Track &track, const std::string &label, const std::string &selected)
{
    QVariantMap map{
        {QStringLiteral("key"), core::toQt(track.key)},
        {QStringLiteral("label"), core::toQt(label)},
        {QStringLiteral("language"), core::toQt(track.language)},
        {QStringLiteral("title"), core::toQt(track.title)},
        {QStringLiteral("codec"), core::toQt(track.codec)},
        {QStringLiteral("isDefault"), track.isDefault},
        {QStringLiteral("selected"), track.key == selected},
    };
    if (track.index) map.insert(QStringLiteral("index"), *track.index);
    return map;
}

} // namespace

VideoPlayerSession::VideoPlayerSession(VideoPlaybackEngine *engine, QObject *parent)
    : QObject(parent)
    , engine_(engine)
    , session_(core::appLoop(), engine->coreVideo(), engine->progressReporter()->coreProgress())
{
    scope_.connect(session_.changed, [this](const client::VideoSessionChange &change) { sessionChanged(change); });
}

void VideoPlayerSession::setApiClient(core::ApiClient *api)
{
    api_ = api;
    disconnect(apiDestroyed_);
    session_.setApiClient(api == nullptr ? nullptr : &api->coreClient());
    if (api != nullptr) apiDestroyed_ = connect(api, &QObject::destroyed, this, [this] { setApiClient(nullptr); });
}

void VideoPlayerSession::setWatchTogetherReporter(core::WatchTogetherReporter *reporter)
{
    session_.setWatchTogether(reporter == nullptr ? nullptr : &reporter->coreReporter());
}

void VideoPlayerSession::open(const VideoPlaybackRequest &request)
{
    session_.open(request.toCore());
}

bool VideoPlayerSession::retry()
{
    return session_.retry();
}

bool VideoPlayerSession::jumpWithinDiscTitle(const VideoPlaybackRequest &request)
{
    return session_.jumpWithinDiscTitle(request.toCore());
}

bool VideoPlayerSession::selectAudioTrack(const QString &key)
{
    return session_.selectAudio(core::toCore(key));
}

bool VideoPlayerSession::selectSubtitleTrack(const QString &key, bool remember)
{
    return session_.selectSubtitle(key == kNoSubtitles ? std::string() : core::toCore(key), remember);
}

bool VideoPlayerSession::selectQuality(const QString &key)
{
    const QString quality = key.trimmed();
    return session_.selectQuality(quality.isEmpty() ? client::VideoSession::kAutomaticQuality : core::toCore(quality));
}

void VideoPlayerSession::skipIntro()
{
    session_.skipIntro();
}

void VideoPlayerSession::startOver()
{
    session_.startOver();
}

void VideoPlayerSession::sessionChanged(const client::VideoSessionChange &change)
{
    if (change.nextEpisode) {
        emit nextEpisodeStarted(core::toQt(change.nextEpisode->episodeId), core::toQt(change.nextEpisode->videoId),
                                core::toQt(change.nextEpisode->title));
    }
    if (change.state) {
        emit stateChanged();
        emit errorMessageChanged();
    }
    if (change.information) emit informationChanged();
    if (change.tracks) emit tracksChanged();
    if (change.quality) emit qualityChanged();
    if (change.intro) emit skipIntroChanged();
    if (change.countdown) emit countdownChanged();
    if (change.settings) emit settingsChanged();
    if (change.notice) emit noticeChanged();
    if (change.resumed) emit resumedAtChanged();
}

QString VideoPlayerSession::state() const
{
    switch (session_.state()) {
    case client::VideoSession::State::Idle: return QStringLiteral("idle");
    case client::VideoSession::State::Loading: return QStringLiteral("loading");
    case client::VideoSession::State::Ready: return QStringLiteral("ready");
    case client::VideoSession::State::Failed: return QStringLiteral("error");
    }
    return {};
}

QString VideoPlayerSession::informationState() const
{
    switch (session_.informationState()) {
    case client::VideoSession::Information::None: return {};
    case client::VideoSession::Information::Loading: return QStringLiteral("loading");
    case client::VideoSession::Information::Ready: return QStringLiteral("ready");
    case client::VideoSession::Information::Failed: return QStringLiteral("failed");
    }
    return {};
}

QString VideoPlayerSession::selectedSubtitleKey() const
{
    return session_.subtitleKey().empty() ? kNoSubtitles : core::toQt(session_.subtitleKey());
}

QVariantList VideoPlayerSession::audioTracks() const
{
    return core::listToQt(session_.information().audioTracks, [this](const client::AudioTrack &track) -> QVariant {
        QVariantMap map = trackToQt(track, client::audioTrackLabel(track), session_.audioKey());
        map.insert(QStringLiteral("channels"), track.channels);
        map.insert(QStringLiteral("isCommentary"), track.isCommentary);
        return map;
    });
}

QVariantList VideoPlayerSession::subtitleTracks() const
{
    return core::listToQt(session_.information().subtitleTracks, [this](const client::SubtitleTrack &track) -> QVariant {
        QVariantMap map = trackToQt(track, client::subtitleTrackLabel(track), session_.subtitleKey());
        map.insert(QStringLiteral("sourceKind"), core::toQt(track.sourceKind));
        map.insert(QStringLiteral("listingRevision"), core::toQt(track.listingRevision));
        map.insert(QStringLiteral("isForced"), track.isForced);
        map.insert(QStringLiteral("isSdh"), track.isSdh);
        map.insert(QStringLiteral("isText"), track.isText);
        return map;
    });
}

QVariantList VideoPlayerSession::qualityChoices() const
{
    return core::listToQt(session_.information().qualityChoices, [](const client::QualityChoice &choice) -> QVariant {
        return QVariantMap{
            {QStringLiteral("id"), core::toQt(choice.id)},
            {QStringLiteral("label"), core::toQt(choice.label)},
            {QStringLiteral("width"), choice.width},
            {QStringLiteral("height"), choice.height},
        };
    });
}

QVariantList VideoPlayerSession::chapters() const
{
    return core::listToQt(session_.information().chapters, [](const client::Chapter &chapter) -> QVariant {
        return QVariantMap{
            {QStringLiteral("start"), chapter.start},
            {QStringLiteral("end"), chapter.end},
            {QStringLiteral("title"), core::toQt(chapter.title)},
        };
    });
}

QVariantMap VideoPlayerSession::timelinePreview() const
{
    const std::optional<client::TimelinePreview> &preview = session_.information().preview;
    if (!preview) return {};
    return {
        {QStringLiteral("path"), core::toQt(session_.previewPath())},
        {QStringLiteral("interval"), preview->interval},
        {QStringLiteral("width"), preview->width},
        {QStringLiteral("height"), preview->height},
        {QStringLiteral("columns"), preview->columns},
        {QStringLiteral("count"), preview->count},
    };
}

int VideoPlayerSession::countdownSeconds() const
{
    return static_cast<int>((session_.countdown().count() + 999) / 1000);
}

QString VideoPlayerSession::nextEpisodeTitle() const
{
    return session_.nextEpisode() ? core::toQt(session_.nextEpisode()->title) : QString();
}

} // namespace baander::playback
