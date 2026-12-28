#include "core/catalog_detail_model.h"

#include "core/bridge/convert.h"
#include "core/playback_queue.h"

#include <utility>

namespace baander::core {

CatalogDetailModel::CatalogDetailModel(QObject *parent) : CatalogDetailModel(nullptr, parent) {}

CatalogDetailModel::CatalogDetailModel(ApiClient *api, QObject *parent) : CatalogModel(api, parent) {}

void CatalogDetailModel::setPlaybackQueue(PlaybackQueue *queue)
{
    queue_ = queue;
}

void CatalogDetailModel::show(const client::Json &item)
{
    title_ = toQt(item["title"].string());
    subtitle_ = toQt(item["subtitle"].string());
    description_ = toQt(item["description"].string());
    artworkUrls_.clear();
    for (const client::Json &url : item["artworkUrls"].items()) artworkUrls_.append(toQt(url.string()));
    tracks_ = tracksToQt(item["tracks"].items());
    albums_ = tracksToQt(item["albums"].items());
    emit titleChanged();
    emit subtitleChanged();
    emit descriptionChanged();
    emit artworkUrlsChanged();
    emit tracksChanged();
    emit albumsChanged();
}

void CatalogDetailModel::load(const QString &kind, const QString &publicId)
{
    static const QStringList kinds{QStringLiteral("album"), QStringLiteral("artist"), QStringLiteral("playlist"), QStringLiteral("song")};
    kind_ = kind.trimmed().toLower();
    publicId_ = publicId;
    emit kindChanged();
    emit publicIdChanged();
    show({});
    if (!kinds.contains(kind_) || publicId.isEmpty()) {
        drop();
        return settle(QStringLiteral("rowError"), publicId.isEmpty() ? QStringLiteral("The item has no public id.")
                                                                     : QStringLiteral("Unknown detail kind: %1").arg(kind));
    }
    read([kind = toCore(kind_), id = toCore(publicId)](client::Catalog &catalog, client::Catalog::Done done) { catalog.item(kind, id, std::move(done)); },
         [this](const client::CatalogPage &page) {
             if (page.failure) return settle(*page.failure);
             show(page.value);
             settle(QStringLiteral("ready"));
         });
}

void CatalogDetailModel::reload()
{
    load(kind_, publicId_);
}

bool CatalogDetailModel::play()
{
    if (state() != QStringLiteral("ready") || tracks_.isEmpty()) return false;
    emit playbackRequested(kind_, publicId_, title_, tracks_);
    if (queue_ != nullptr) queue_->startPlaylist(publicId_, title_, tracks_);
    return true;
}

bool CatalogDetailModel::playFrom(int index)
{
    if (state() != QStringLiteral("ready") || tracks_.isEmpty()) return false;
    const int clamped = qBound(0, index, static_cast<int>(tracks_.size()) - 1);
    emit playbackRequested(kind_, publicId_, title_, tracks_);
    if (queue_ != nullptr) {
        queue_->startPlaylist(publicId_, title_, tracks_);
        queue_->playAt(clamped);
    }
    return true;
}

} // namespace baander::core
