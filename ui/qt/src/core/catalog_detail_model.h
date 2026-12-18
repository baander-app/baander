#pragma once

#include "core/api_client.h"

#include <QObject>
#include <QString>
#include <QVariantList>

namespace baander::core {

class PlaybackQueue;

/**
 * One catalog detail screen's item: album, artist, playlist or song. It loads the item and
 * the tracks that Play queues, and hands playback to the PlaybackQueue when one is attached.
 */
class CatalogDetailModel : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString kind READ kind NOTIFY kindChanged)
    Q_PROPERTY(QString publicId READ publicId NOTIFY publicIdChanged)
    Q_PROPERTY(QString title READ title NOTIFY titleChanged)
    Q_PROPERTY(QString subtitle READ subtitle NOTIFY subtitleChanged)
    Q_PROPERTY(QString description READ description NOTIFY descriptionChanged)
    Q_PROPERTY(QVariantList tracks READ tracks NOTIFY tracksChanged)
    Q_PROPERTY(QVariantList albums READ albums NOTIFY albumsChanged)
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY errorMessageChanged)

public:
    explicit CatalogDetailModel(QObject *parent = nullptr);
    explicit CatalogDetailModel(ApiClient *api, QObject *parent = nullptr);

    void setApiClient(ApiClient *api);
    ApiClient *apiClient() const { return api_; }
    void setPlaybackQueue(PlaybackQueue *queue);
    PlaybackQueue *playbackQueue() const { return queue_; }

    QString kind() const { return kind_; }
    QString publicId() const { return publicId_; }
    QString title() const { return title_; }
    QString subtitle() const { return subtitle_; }
    QString description() const { return description_; }
    QVariantList tracks() const { return tracks_; }
    QVariantList albums() const { return albums_; }
    QString state() const { return state_; }
    QString errorMessage() const { return errorMessage_; }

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
    void tracksChanged();
    void albumsChanged();
    void stateChanged();
    void errorMessageChanged();
    void playbackRequested(const QString &kind, const QString &publicId, const QString &title,
                           const QVariantList &tracks);

private:
    void setState(const QString &state);
    void setErrorMessage(const QString &message);
    void clearResult();
    void finishArtistLoad();
    void noteFailure(const ApiResponse &response, const QString &fallback);

    ApiClient *api_ = nullptr;
    PlaybackQueue *queue_ = nullptr;
    QString kind_;
    QString publicId_;
    QString title_;
    QString subtitle_;
    QString description_;
    QVariantList tracks_;
    QVariantList albums_;
    QString state_ = QStringLiteral("loading");
    QString errorMessage_;
    quint64 generation_ = 0;

    int artistPending_ = 0;
    bool artistFailed_ = false;
    bool artistUnreachable_ = false;
    QString artistError_;
    QString artistTitle_;
    QString artistSubtitle_;
};

} // namespace baander::core
