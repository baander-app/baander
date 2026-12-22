#pragma once

#include "core/api_client.h"
#include "playback/media_backend.h"

#include <QList>
#include <QMutex>
#include <QObject>
#include <QPointer>
#include <QString>

#include <memory>
#include <optional>

namespace baander::playback {

/**
 * Plays tracks the server encodes. `/api/stream/track?format=` takes the member's token and a new
 * DPoP proof with every request, which mpv cannot make, so the client requests the track itself and
 * writes the body to a temporary file that mpv reads while it grows. A running encode has no byte
 * ranges; once the file is complete, mpv can seek in all of it.
 */
class EncodedTrackStreams : public QObject
{
    Q_OBJECT

public:
    explicit EncodedTrackStreams(QObject *parent = nullptr);
    ~EncodedTrackStreams() override;

    /** The URL a backend opens. `whole` waits for the complete file, which a start position needs. */
    static QString url(const QString &trackId, bool whole = false);
    static bool handles(const QString &url);

    void setApiClient(core::ApiClient *api);
    /** Asks for tracks as part of this party from now on; an empty one asks for the member alone. */
    void setParty(const QString &party);
    /** Opens a URL from url(). Called on a backend thread. */
    std::shared_ptr<MediaByteStream> open(const QString &url);

    bool isComplete(const QString &trackId) const;
    /** The answer that ended the track's request, while the track is failed. */
    std::optional<core::ApiResponse> failure(const QString &trackId) const;
    /** Drops what was received of a track, so opening it again requests it again. */
    void forget(const QString &trackId);
    void clear();

signals:
    /** Bytes arrived, or the server asked to wait for a free encoding slot. */
    void progressed(const QString &trackId);

private:
    struct Transfer;
    class Reader;
    using TransferPtr = std::shared_ptr<Transfer>;

    TransferPtr find(const QString &trackId) const;
    void request(const TransferPtr &transfer);
    void receive(const TransferPtr &transfer, const QByteArray &bytes);
    void finish(const TransferPtr &transfer, const core::ApiResponse &response);
    void dropOldTransfers();

    QPointer<core::ApiClient> api_;
    QString party_;
    /** Guards `transfers_`, which open() changes on a backend thread. */
    mutable QMutex mutex_;
    QList<TransferPtr> transfers_;
};

} // namespace baander::playback
