#include "core/catalog_detail_model.h"

#include "core/catalog_items.h"
#include "core/catalog_util.h"
#include "core/playback_queue.h"

#include <QJsonArray>
#include <QJsonObject>
#include <QPointer>
#include <QStringList>

namespace baander::core {

namespace {

QString artistNames(const QJsonValue &artistsValue)
{
    QStringList names;
    for (const QJsonValue &value : artistsValue.toArray()) {
        QString name;
        if (value.isObject()) name = value.toObject().value(QStringLiteral("name")).toString();
        else if (value.isString()) name = value.toString();
        if (!name.isEmpty()) names.append(name);
    }
    return names.join(QStringLiteral(", "));
}

QString songCountLabel(int count)
{
    return count == 1 ? QStringLiteral("1 song") : QStringLiteral("%1 songs").arg(count);
}

} // namespace

CatalogDetailModel::CatalogDetailModel(QObject *parent)
    : QObject(parent)
{
}

CatalogDetailModel::CatalogDetailModel(ApiClient *api, QObject *parent)
    : QObject(parent)
    , api_(api)
{
}

void CatalogDetailModel::setApiClient(ApiClient *api)
{
    api_ = api;
    ++generation_;
}

void CatalogDetailModel::setPlaybackQueue(PlaybackQueue *queue)
{
    queue_ = queue;
}

void CatalogDetailModel::setState(const QString &state)
{
    if (state_ == state) return;
    state_ = state;
    emit stateChanged();
}

void CatalogDetailModel::setErrorMessage(const QString &message)
{
    if (errorMessage_ == message) return;
    errorMessage_ = message;
    emit errorMessageChanged();
}

void CatalogDetailModel::clearResult()
{
    kind_.clear();
    publicId_.clear();
    title_.clear();
    subtitle_.clear();
    description_.clear();
    tracks_.clear();
    albums_.clear();
    emit kindChanged();
    emit publicIdChanged();
    emit titleChanged();
    emit subtitleChanged();
    emit descriptionChanged();
    emit tracksChanged();
    emit albumsChanged();
}

void CatalogDetailModel::noteFailure(const ApiResponse &response, const QString &fallback)
{
    if (artistFailed_) return;
    artistFailed_ = true;
    artistUnreachable_ = isUnreachable(response) || artistUnreachable_;
    artistError_ = apiErrorMessage(response, fallback);
}

void CatalogDetailModel::load(const QString &kind, const QString &publicId)
{
    const QString normalized = kind.trimmed().toLower();
    const quint64 generation = ++generation_;
    clearResult();
    kind_ = normalized;
    publicId_ = publicId;
    emit kindChanged();
    emit publicIdChanged();
    setErrorMessage({});
    setState(QStringLiteral("loading"));

    if (normalized != QStringLiteral("album") && normalized != QStringLiteral("artist")
        && normalized != QStringLiteral("playlist") && normalized != QStringLiteral("song")) {
        setErrorMessage(QStringLiteral("Unknown detail kind: %1").arg(kind));
        setState(QStringLiteral("rowError"));
        return;
    }
    if (publicId.isEmpty()) {
        setErrorMessage(QStringLiteral("The item has no public id."));
        setState(QStringLiteral("rowError"));
        return;
    }
    if (api_ == nullptr) {
        setErrorMessage(QStringLiteral("No API client is available."));
        setState(QStringLiteral("rowError"));
        return;
    }

    QPointer<CatalogDetailModel> self(this);
    if (normalized == QStringLiteral("album")) {
        api_->get(QStringLiteral("/api/albums/") + publicId, [self, generation](const ApiResponse &response) {
            if (!self || self->generation_ != generation) return;
            if (!response.ok) {
                self->setErrorMessage(apiErrorMessage(response, QStringLiteral("The album could not be loaded.")));
                self->setState(isUnreachable(response) ? QStringLiteral("serverUnreachable")
                                                       : QStringLiteral("rowError"));
                return;
            }
            const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
            self->title_ = data.value(QStringLiteral("title")).toString();
            QString subtitle = artistNames(data.value(QStringLiteral("artists")));
            if (subtitle.isEmpty()) {
                const QJsonValue year = data.value(QStringLiteral("year"));
                if (year.isDouble()) subtitle = QString::number(year.toInt());
            }
            if (subtitle.isEmpty()) subtitle = data.value(QStringLiteral("type")).toString();
            self->subtitle_ = subtitle;
            self->description_ = data.value(QStringLiteral("label")).toString();
            self->tracks_ = songItemsFromJsonArray(data.value(QStringLiteral("songs")).toArray());
            const QString artworkUrl = data.value(QStringLiteral("coverImage")).toObject()
                                           .value(QStringLiteral("url")).toString();
            if (!artworkUrl.isEmpty()) {
                for (QVariant &value : self->tracks_) {
                    QVariantMap track = value.toMap();
                    track.insert(QStringLiteral("artworkUrl"), artworkUrl);
                    value = track;
                }
            }
            self->albums_.clear();
            emit self->titleChanged();
            emit self->subtitleChanged();
            emit self->descriptionChanged();
            emit self->tracksChanged();
            emit self->albumsChanged();
            self->setErrorMessage({});
            self->setState(QStringLiteral("ready"));
        });
        return;
    }
    if (normalized == QStringLiteral("playlist")) {
        api_->get(QStringLiteral("/api/playlists/") + publicId, [self, generation](const ApiResponse &response) {
            if (!self || self->generation_ != generation) return;
            if (!response.ok) {
                self->setErrorMessage(apiErrorMessage(response, QStringLiteral("The playlist could not be loaded.")));
                self->setState(isUnreachable(response) ? QStringLiteral("serverUnreachable")
                                                       : QStringLiteral("rowError"));
                return;
            }
            const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
            self->title_ = data.value(QStringLiteral("name")).toString();
            self->description_ = data.value(QStringLiteral("description")).toString();
            const QJsonArray songs = data.value(QStringLiteral("songs")).toArray();
            self->tracks_ = songItemsFromJsonArray(songs);
            self->subtitle_ = songCountLabel(self->tracks_.size());
            self->albums_.clear();
            emit self->titleChanged();
            emit self->subtitleChanged();
            emit self->descriptionChanged();
            emit self->tracksChanged();
            emit self->albumsChanged();
            self->setErrorMessage({});
            self->setState(QStringLiteral("ready"));
        });
        return;
    }
    if (normalized == QStringLiteral("song")) {
        api_->get(QStringLiteral("/api/songs/") + publicId, [self, generation](const ApiResponse &response) {
            if (!self || self->generation_ != generation) return;
            if (!response.ok) {
                self->setErrorMessage(apiErrorMessage(response, QStringLiteral("The song could not be loaded.")));
                self->setState(isUnreachable(response) ? QStringLiteral("serverUnreachable")
                                                       : QStringLiteral("rowError"));
                return;
            }
            const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
            QVariantMap track = songItemFromJson(data);
            self->title_ = track.value(QStringLiteral("title")).toString();
            const QString artist = track.value(QStringLiteral("artistName")).toString();
            const QString album = track.value(QStringLiteral("albumName")).toString();
            self->subtitle_ = !artist.isEmpty() ? artist : album;
            self->description_ = !artist.isEmpty() ? album : QString();
            self->tracks_ = QVariantList{track};
            self->albums_.clear();
            emit self->titleChanged();
            emit self->subtitleChanged();
            emit self->descriptionChanged();
            emit self->tracksChanged();
            emit self->albumsChanged();
            self->setErrorMessage({});
            self->setState(QStringLiteral("ready"));
        });
        return;
    }

    // Artist: identity, visible albums and songs for Play.
    artistPending_ = 3;
    artistFailed_ = false;
    artistUnreachable_ = false;
    artistError_.clear();
    artistTitle_.clear();
    artistSubtitle_.clear();

    api_->get(QStringLiteral("/api/artists/") + publicId, [self, generation](const ApiResponse &response) {
        if (!self || self->generation_ != generation) return;
        if (response.ok) {
            const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
            self->artistTitle_ = data.value(QStringLiteral("name")).toString();
            QString subtitle = data.value(QStringLiteral("disambiguation")).toString();
            if (subtitle.isEmpty()) subtitle = data.value(QStringLiteral("type")).toString();
            self->artistSubtitle_ = subtitle;
        } else {
            self->noteFailure(response, QStringLiteral("The artist could not be loaded."));
        }
        if (--self->artistPending_ <= 0) self->finishArtistLoad();
    });
    api_->get(QStringLiteral("/api/albums/?artistId=") + publicId + QStringLiteral("&limit=100&sort=title&order=asc"),
              [self, generation](const ApiResponse &response) {
                  if (!self || self->generation_ != generation) return;
                  if (response.ok) {
                      QVariantList items;
                      const QJsonArray data = response.json.object().value(QStringLiteral("data")).toArray();
                      for (const QJsonValue &value : data) {
                          if (value.isObject()) items.append(albumItemFromJson(value.toObject()));
                      }
                      self->albums_ = items;
                  } else {
                      self->noteFailure(response, QStringLiteral("The artist's albums could not be loaded."));
                  }
                  if (--self->artistPending_ <= 0) self->finishArtistLoad();
              });
    api_->get(QStringLiteral("/api/songs/?artistId=") + publicId + QStringLiteral("&limit=100&sort=title&order=asc"),
              [self, generation](const ApiResponse &response) {
                  if (!self || self->generation_ != generation) return;
                  if (response.ok) {
                      QVariantList items;
                      const QJsonArray data = response.json.object().value(QStringLiteral("data")).toArray();
                      for (const QJsonValue &value : data) {
                          if (value.isObject()) items.append(songItemFromJson(value.toObject()));
                      }
                      self->tracks_ = items;
                  } else {
                      self->noteFailure(response, QStringLiteral("The artist's songs could not be loaded."));
                  }
                  if (--self->artistPending_ <= 0) self->finishArtistLoad();
              });
}

void CatalogDetailModel::finishArtistLoad()
{
    if (artistFailed_) {
        setErrorMessage(artistError_);
        setState(artistUnreachable_ ? QStringLiteral("serverUnreachable") : QStringLiteral("rowError"));
        return;
    }
    title_ = artistTitle_;
    subtitle_ = artistSubtitle_.isEmpty() ? QStringLiteral("Artist") : artistSubtitle_;
    description_.clear();
    emit titleChanged();
    emit subtitleChanged();
    emit descriptionChanged();
    emit albumsChanged();
    emit tracksChanged();
    setErrorMessage({});
    setState(QStringLiteral("ready"));
}

void CatalogDetailModel::reload()
{
    load(kind_, publicId_);
}

bool CatalogDetailModel::play()
{
    if (state_ != QStringLiteral("ready") || tracks_.isEmpty()) return false;
    emit playbackRequested(kind_, publicId_, title_, tracks_);
    if (queue_ != nullptr) queue_->startPlaylist(publicId_, title_, tracks_);
    return true;
}

bool CatalogDetailModel::playFrom(int index)
{
    if (state_ != QStringLiteral("ready") || tracks_.isEmpty()) return false;
    const int clamped = qBound(0, index, static_cast<int>(tracks_.size()) - 1);
    emit playbackRequested(kind_, publicId_, title_, tracks_);
    if (queue_ != nullptr) {
        queue_->startPlaylist(publicId_, title_, tracks_);
        queue_->playAt(clamped);
    }
    return true;
}

} // namespace baander::core
