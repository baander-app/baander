#pragma once

#include "core/bridge/qt_http.h"
#include "playback/media_backend.h"

#include "baander/client/platform/player.h"

#include <QHash>
#include <QMutex>
#include <QObject>
#include <QString>

#include <memory>

namespace baander::playback {

/**
 * The player's buffers for media that the client core requests, such as a track the server encodes.
 * Each is a temporary file that mpv reads through a URL while it grows. Media that is still arriving
 * has no byte ranges; once the file is complete, mpv can seek in all of it.
 */
class EncodedTrackStreams : public QObject
{
    Q_OBJECT

public:
    explicit EncodedTrackStreams(QObject *parent = nullptr) : QObject(parent) {}
    ~EncodedTrackStreams() override;

    /** The URL a backend opens. `whole` waits for the complete file, which a start position needs. */
    static QString url(client::BufferId id, bool whole = false);
    static bool handles(const QString &url);

    /** Makes the buffer, unless it exists, so that its URL can be opened. */
    void add(client::BufferId id);
    /** Opens a URL from url(). Called on a backend thread. */
    std::shared_ptr<MediaByteStream> open(const QString &url);
    /** Takes a body from now on, in place of what the buffer has. */
    std::shared_ptr<core::QtHttpSink> fill(client::BufferId id);
    void end(client::BufferId id, bool whole);
    /** Ends what reads the buffer, unless it is complete. */
    void drop(client::BufferId id);
    void clear();

signals:
    /** A backend has opened the buffer for the first time. */
    void wanted(client::BufferId id);
    void grew(client::BufferId id);
    /** The buffer could not be stored. */
    void failed(client::BufferId id);

private:
    struct Buffer;
    class Reader;
    class Sink;
    using BufferPtr = std::shared_ptr<Buffer>;

    BufferPtr find(client::BufferId id) const;
    void write(const BufferPtr &buffer, const QByteArray &bytes);

    /** Guards `buffers_`, which open() reads on a backend thread. */
    mutable QMutex mutex_;
    QHash<client::BufferId, BufferPtr> buffers_;
};

} // namespace baander::playback
