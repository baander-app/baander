#pragma once

#include "core/catalog_model.h"

#include <QString>
#include <QStringList>
#include <QVariantList>

namespace baander::core {

class PlaybackQueue;

/**
 * One catalog detail screen's item: album, artist, playlist or song. It loads the item and
 * the tracks that Play queues, and hands playback to the PlaybackQueue when one is attached.
 */
class CatalogDetailModel : public CatalogModel
{
    Q_OBJECT
    Q_PROPERTY(QString kind READ kind NOTIFY kindChanged)
    Q_PROPERTY(QString publicId READ publicId NOTIFY publicIdChanged)
    Q_PROPERTY(QString title READ title NOTIFY titleChanged)
    Q_PROPERTY(QString subtitle READ subtitle NOTIFY subtitleChanged)
    Q_PROPERTY(QString description READ description NOTIFY descriptionChanged)
    Q_PROPERTY(QStringList artworkUrls READ artworkUrls NOTIFY artworkUrlsChanged)
    Q_PROPERTY(QVariantList tracks READ tracks NOTIFY tracksChanged)
    Q_PROPERTY(QVariantList albums READ albums NOTIFY albumsChanged)

public:
    explicit CatalogDetailModel(QObject *parent = nullptr);
    explicit CatalogDetailModel(ApiClient *api, QObject *parent = nullptr);

    void setPlaybackQueue(PlaybackQueue *queue);
    PlaybackQueue *playbackQueue() const { return queue_; }

    QString kind() const { return kind_; }
    QString publicId() const { return publicId_; }
    QString title() const { return title_; }
    QString subtitle() const { return subtitle_; }
    QString description() const { return description_; }
    /** The cover or photo, the four covers of a playlist, or nothing. */
    QStringList artworkUrls() const { return artworkUrls_; }
    QVariantList tracks() const { return tracks_; }
    QVariantList albums() const { return albums_; }

    Q_INVOKABLE void load(const QString &kind, const QString &publicId);
    Q_INVOKABLE void reload();
    Q_INVOKABLE bool play();
    Q_INVOKABLE bool playFrom(int index);

signals:
    void kindChanged();
    void publicIdChanged();
    void titleChanged();
    void subtitleChanged();
    void descriptionChanged();
    void artworkUrlsChanged();
    void tracksChanged();
    void albumsChanged();
    void playbackRequested(const QString &kind, const QString &publicId, const QString &title,
                           const QVariantList &tracks);

private:
    /** Shows the core's page of an item, or nothing for an empty one. */
    void show(const client::Json &item);

    PlaybackQueue *queue_ = nullptr;
    QString kind_;
    QString publicId_;
    QString title_;
    QString subtitle_;
    QString description_;
    QStringList artworkUrls_;
    QVariantList tracks_;
    QVariantList albums_;
};

} // namespace baander::core
