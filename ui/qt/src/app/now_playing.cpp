#include "app/now_playing.h"

#include "app/app_controller.h"
#include "core/bridge/convert.h"

#include <QFile>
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
    return {
        .status = item.playing ? MediaState::Status::Playing : MediaState::Status::Paused,
        .id = core::toQt(item.id),
        .title = core::toQt(item.title),
        .artist = core::toQt(item.subtitle),
        .album = core::toQt(item.album),
        .artwork = artwork,
        .duration = item.duration,
        .volume = item.volume,
        .canSkip = item.canSkip,
        .canSeek = item.canSeek,
    };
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
    const MediaState state = stateOf(playing_.item(), artwork_);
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
    request.path = source;
    request.headers = {{QByteArrayLiteral("Accept"), QByteArrayLiteral("image/*")}};
    // A radio station's logo comes from whatever host the station names.
    request.maximumBody = kMaxArtworkBytes;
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
    refresh();
}

} // namespace baander::app
