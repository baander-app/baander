#include "app/now_playing.h"

#include "app/app_controller.h"
#include "core/bridge/convert.h"

#include "baander/client/library/images.h"

#include <QFile>
#include <QFuture>
#include <QImage>
#include <QPointer>

namespace baander::app {

using platform::MediaState;

namespace {

constexpr int kArtworkPixels = 512;
constexpr qsizetype kMaxArtworkBytes = 20 * 1024 * 1024;

MediaState stateOf(const client::PlayingItem &item, const QString &artwork)
{
    if (item.kind == client::PlayingItem::Kind::None) return {};
    const bool isSpoken = item.kind == client::PlayingItem::Kind::Spoken;
    return {
        .status = item.playing ? MediaState::Status::Playing : MediaState::Status::Paused,
        .id = core::toQt(item.id),
        .title = core::toQt(item.title),
        .artist = core::toQt(item.subtitle),
        .album = core::toQt(item.album),
        .artwork = artwork,
        .duration = item.duration,
        .volume = item.volume,
        .rate = item.rate,
        .pace = item.pace(),
        .slowest = isSpoken ? client::kSlowestSpeech : 1,
        .fastest = isSpoken ? client::kFastestSpeech : 1,
        .skipBack = isSpoken ? client::kSkipBackSeconds : MediaState().skipBack,
        .skipForward = isSpoken ? client::kSkipForwardSeconds : MediaState().skipForward,
        .canSkip = item.canSkip,
        .canSeek = item.canSeek,
    };
}

bool writeArtwork(const QByteArray &bytes, const QString &path)
{
    QImage image = QImage::fromData(bytes);
    if (image.width() > kArtworkPixels || image.height() > kArtworkPixels) {
        image = image.scaled(kArtworkPixels, kArtworkPixels, Qt::KeepAspectRatio, Qt::SmoothTransformation);
    }
    return !image.isNull() && image.save(path);
}

} // namespace

NowPlaying::NowPlaying(AppController *controller, QObject *parent)
    : MediaPlayer(parent)
    , controller_(controller)
    , playing_(controller->nowPlayingCore())
{
    scope_.connect(playing_.changed, [this] { refresh(); });
    scope_.connect(playing_.jumped, [this] { emit positionJumped(); });
    refresh();
}

void NowPlaying::refresh()
{
    const QString source = core::toQt(playing_.item().artworkUrl);
    if (source != artworkSource_) readArtwork(source);
    const MediaState state = stateOf(playing_.controlsItem(), artwork_);
    if (state == state_) return;
    state_ = state;
    emit stateChanged();
}

void NowPlaying::readArtwork(const QString &source)
{
    artworkSource_ = source;
    artwork_.clear();
    core::ApiClient *api = controller_->mediaApi();
    if (source.isEmpty() || api == nullptr) return;
    core::ApiRequest request;
    request.path = core::toQt(client::sizedImage(core::toCore(source), kArtworkPixels));
    request.headers = {{QByteArrayLiteral("Accept"), QByteArrayLiteral("image/*")}};
    // A radio station's logo comes from whatever host the station names.
    request.maximumBody = kMaxArtworkBytes;
    api->send(request, [self = QPointer(this), source](const core::ApiResponse &response) {
        if (self && self->artworkSource_ == source && response.ok) self->storeArtwork(source, response.body);
    });
}

void NowPlaying::storeArtwork(const QString &source, const QByteArray &bytes)
{
    // Panels keep a picture under its name, so each gets its own.
    const QString path = artworkDirectory_.filePath(QStringLiteral("%1.png").arg(++artworkCount_));
    // Writing a PNG takes longer than a frame.
    QtFuture::makeReadyValueFuture(bytes)
        .then(QtFuture::Launch::Async, [path](const QByteArray &picture) { return writeArtwork(picture, path); })
        .then(this, [this, source, path](bool written) {
            if (!written || artworkSource_ != source) {
                QFile::remove(path);
                return;
            }
            if (!shownFile_.isEmpty()) QFile::remove(shownFile_);
            artwork_ = shownFile_ = path;
            refresh();
        });
}

} // namespace baander::app
