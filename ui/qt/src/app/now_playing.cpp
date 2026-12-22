#include "app/now_playing.h"

#include "app/app_controller.h"
#include "core/video_title.h"

#include <QFile>
#include <QImage>
#include <QPointer>
#include <QUrl>

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::app {

using platform::MediaState;

namespace {

/** Positions of a running player arrive late by up to about a second. */
constexpr double kJumpSeconds = 1.5;
constexpr int kArtworkPixels = 512;

bool isActive(const QString &state)
{
    return state == QStringLiteral("playing") || state == QStringLiteral("loading")
        || state == QStringLiteral("negotiating");
}

bool sameOrigin(const QUrl &left, const QUrl &right)
{
    constexpr auto kPath = QUrl::RemovePath | QUrl::RemoveQuery | QUrl::RemoveFragment | QUrl::RemoveUserInfo;
    return left.adjusted(kPath) == right.adjusted(kPath);
}

} // namespace

NowPlaying::NowPlaying(AppController *controller, QObject *parent)
    : MediaPlayer(parent)
    , controller_(controller)
{
    refreshTimer_.setSingleShot(true);
    refreshTimer_.setInterval(0);
    connect(&refreshTimer_, &QTimer::timeout, this, &NowPlaying::refresh);
    const auto changed = qOverload<>(&QTimer::start);

    playback::MusicEngine *music = &controller->musicEngine();
    connect(music, &playback::MusicEngine::stateChanged, &refreshTimer_, changed);
    connect(music, &playback::MusicEngine::currentTrackChanged, &refreshTimer_, changed);
    connect(music, &playback::MusicEngine::durationChanged, &refreshTimer_, changed);
    connect(music, &playback::MusicEngine::volumeChanged, &refreshTimer_, changed);
    connect(music, &playback::MusicEngine::positionChanged, this, &NowPlaying::followPosition);
    core::PlaybackQueue *queue = &controller->playbackQueue();
    connect(queue, &core::PlaybackQueue::queueChanged, &refreshTimer_, changed);
    connect(queue, &core::PlaybackQueue::currentIndexChanged, &refreshTimer_, changed);

    playback::VideoPlaybackEngine *video = &controller->videoEngine();
    connect(video, &playback::VideoPlaybackEngine::stateChanged, &refreshTimer_, changed);
    connect(video, &playback::VideoPlaybackEngine::durationChanged, &refreshTimer_, changed);
    connect(video, &playback::VideoPlaybackEngine::volumeChanged, &refreshTimer_, changed);
    connect(video, &playback::VideoPlaybackEngine::positionChanged, this, &NowPlaying::followPosition);
    connect(&controller->videoSession(), &playback::VideoPlayerSession::stateChanged, &refreshTimer_, changed);
    connect(controller, &AppController::playerOpenChanged, &refreshTimer_, changed);

    core::PlaybackSessionClient *session = &controller->playbackSession();
    connect(session, &core::PlaybackSessionClient::changed, &refreshTimer_, changed);
    connect(session, &core::PlaybackSessionClient::positionChanged, this, &NowPlaying::followPosition);
    connect(&controller->party(), &playback::PartyPlayback::changed, &refreshTimer_, changed);
    core::PlaybackAuthority *authority = &controller->playbackAuthority();
    connect(authority, &core::PlaybackAuthority::ownerChanged, &refreshTimer_, changed);
    connect(authority, &core::PlaybackAuthority::partyControlChanged, &refreshTimer_, changed);
    sinceLastPosition_.start();
    refresh();
}

bool NowPlaying::showsVideo() const
{
    if (controller_->playbackSession().isRemote() || !controller_->playerOpen()) return false;
    const playback::VideoPlaybackEngine &video = controller_->videoEngine();
    return !video.title().isEmpty() || isActive(video.state()) || video.paused();
}

double NowPlaying::position() const
{
    const double position = controller_->playbackSession().isRemote() ? controller_->playbackSession().position()
        : showsVideo() ? controller_->videoEngine().position()
                       : controller_->musicEngine().position();
    return std::max(0.0, position);
}

MediaState NowPlaying::read() const
{
    core::PlaybackSessionClient &session = controller_->playbackSession();
    playback::MusicEngine &music = controller_->musicEngine();
    const bool remote = session.isRemote();
    const bool remoteVideo = remote && session.remoteKind() == QStringLiteral("video");
    const bool video = showsVideo();
    const bool control = controller_->playbackAuthority().hasControl();

    MediaState state;
    bool playing = false;
    if (remoteVideo) {
        state.title = session.videoTitle();
        state.id = QStringLiteral("video:") + state.title;
    } else if (video) {
        const playback::VideoPlaybackEngine &engine = controller_->videoEngine();
        state.id = QStringLiteral("video:") + engine.videoId();
        state.title = engine.title().isEmpty() ? controller_->playerTitle() : engine.title();
        state.duration = engine.duration();
        state.volume = engine.volume();
        playing = isActive(engine.state());
        // The menu of a disc loops through scenes that have no place to seek to.
        state.canSeek = control && state.duration > 0 && !engine.presentationActive();
    } else {
        QVariantMap track = music.currentTrack();
        // Nothing is loaded after a start or a stop, but the queue still has its place.
        if (track.isEmpty()) track = controller_->playbackQueue().currentTrack();
        if (track.isEmpty()) return state;
        state.id = track.value(QStringLiteral("publicId")).toString();
        state.title = track.value(QStringLiteral("title")).toString();
        state.artist = track.value(QStringLiteral("artistName")).toString();
        state.album = track.value(QStringLiteral("albumName")).toString();
        state.volume = music.volume();
        playing = isActive(music.state());
        // mpv reports a duration for some live streams too.
        if (!music.isRadioActive()) {
            state.duration = music.duration() > 0 ? music.duration() : track.value(QStringLiteral("length")).toDouble();
            state.canSkip = control;
            state.canSeek = control && state.duration > 0;
        }
    }
    if (video || remoteVideo) {
        state.artist = QStringLiteral("Video");
        if (state.title.isEmpty()) state.title = QStringLiteral("Video");
    }
    if (remote) {
        playing = session.isPlaying();
        state.duration = session.duration();
        state.volume = session.volume() >= 0 ? session.volume() : 1;
        state.canSeek = control && state.duration > 0;
    }
    state.status = playing ? MediaState::Status::Playing : MediaState::Status::Paused;
    return state;
}

void NowPlaying::refresh()
{
    followPosition();
    const QString source = artworkSource();
    if (source != artworkSource_) readArtwork(source);
    MediaState state = read();
    state.artwork = artwork_;
    if (state == state_) return;
    state_ = state;
    emit stateChanged();
}

void NowPlaying::followPosition()
{
    const double elapsed = state_.status == MediaState::Status::Playing ? sinceLastPosition_.elapsed() / 1000.0 : 0;
    const double expected = lastPosition_ + elapsed;
    lastPosition_ = position();
    sinceLastPosition_.start();
    if (std::abs(lastPosition_ - expected) > kJumpSeconds) emit positionJumped();
}

void NowPlaying::play()
{
    if (showsVideo()) controller_->videoEngine().resume();
    else controller_->musicEngine().play();
}

void NowPlaying::pause()
{
    if (showsVideo()) controller_->videoEngine().pause();
    else controller_->musicEngine().pause();
}

void NowPlaying::togglePause()
{
    if (showsVideo()) controller_->videoEngine().togglePause();
    else controller_->musicEngine().togglePause();
}

void NowPlaying::next()
{
    if (state_.canSkip) controller_->musicEngine().next();
}

void NowPlaying::previous()
{
    if (state_.canSkip) controller_->musicEngine().previous();
}

void NowPlaying::seek(double seconds)
{
    if (!state_.canSeek || !std::isfinite(seconds)) return;
    const double target = std::clamp(seconds, 0.0, state_.duration);
    if (showsVideo()) controller_->videoEngine().seek(target);
    else controller_->musicEngine().seek(target);
}

void NowPlaying::setVolume(double volume)
{
    if (showsVideo()) controller_->videoEngine().setVolume(volume);
    else controller_->musicEngine().setVolume(volume);
}

// Artwork

core::ApiClient *NowPlaying::artworkApi() const
{
    return showsVideo() ? controller_->videoSession().apiClient() : controller_->musicEngine().apiClient();
}

QString NowPlaying::artworkSource()
{
    const core::PlaybackSessionClient &session = controller_->playbackSession();
    if (session.isRemote() && session.remoteKind() == QStringLiteral("video")) return session.videoArtworkUrl();
    if (const QString party = controller_->party().artworkPath(); !party.isEmpty()) return party;
    if (!showsVideo()) {
        const playback::MusicEngine &music = controller_->musicEngine();
        const QVariantMap track = music.currentTrack().isEmpty() ? controller_->playbackQueue().currentTrack()
                                                                 : music.currentTrack();
        if (music.isRadioActive()) return track.value(QStringLiteral("artworkUrl")).toString();
        const QString album = track.value(QStringLiteral("albumId"), track.value(QStringLiteral("albumPublicId"))).toString();
        return album.isEmpty() ? QString() : QStringLiteral("/api/albums/%1/cover?preset=small").arg(album);
    }
    const playback::VideoPlayerSession &video = controller_->videoSession();
    if (artworkVideoId_ != video.videoId()) {
        artworkVideoId_ = video.videoId();
        videoArtworkUrl_.clear();
        const QJsonObject media{{QStringLiteral("viewing"), QJsonObject{
            {QStringLiteral("titleKind"), video.titleKind()}, {QStringLiteral("titleId"), video.titleId()}}}};
        core::readVideoTitle(video.apiClient(), media,
                             [self = QPointer(this), id = artworkVideoId_](const core::VideoTitle &title) {
            if (!self || self->artworkVideoId_ != id) return;
            self->videoArtworkUrl_ = title.artworkUrl;
            self->refreshTimer_.start();
        });
    }
    return videoArtworkUrl_;
}

void NowPlaying::readArtwork(const QString &source)
{
    artworkSource_ = source;
    artwork_.clear();
    core::ApiClient *api = artworkApi();
    if (source.isEmpty() || api == nullptr) return;
    core::ApiRequest request;
    request.path = source;
    // A radio station's logo lies on the station's own host, which gets no credentials.
    request.authenticated = request.dpop = sameOrigin(api->baseUrl().resolved(QUrl(source)), api->baseUrl());
    request.headers = {{QByteArrayLiteral("Accept"), QByteArrayLiteral("image/*")}};
    api->send(request, [self = QPointer(this), source](const core::ApiResponse &response) {
        if (self && self->artworkSource_ == source && response.ok) self->storeArtwork(response.body);
    });
}

void NowPlaying::storeArtwork(const QByteArray &bytes)
{
    QImage image = QImage::fromData(bytes);
    if (image.isNull()) return;
    if (image.width() > kArtworkPixels || image.height() > kArtworkPixels) {
        image = image.scaled(kArtworkPixels, kArtworkPixels, Qt::KeepAspectRatio, Qt::SmoothTransformation);
    }
    // Panels keep a picture under its name, so each gets its own.
    if (artworkCount_ > 0) QFile::remove(artworkDirectory_.filePath(QStringLiteral("%1.png").arg(artworkCount_)));
    const QString path = artworkDirectory_.filePath(QStringLiteral("%1.png").arg(++artworkCount_));
    if (!image.save(path)) return;
    artwork_ = path;
    refreshTimer_.start();
}

} // namespace baander::app
