#include "playback/encoded_track_streams.h"

#include <QDebug>
#include <QDir>
#include <QPointer>
#include <QStandardPaths>
#include <QTemporaryFile>
#include <QUrl>
#include <QUrlQuery>
#include <QWaitCondition>

#include <algorithm>
#include <utility>

namespace baander::playback {

namespace {

constexpr auto kUrlPrefix = "baander://buffer/";

QString cacheDirectory()
{
    const QString path = QStandardPaths::writableLocation(QStandardPaths::CacheLocation);
    return !path.isEmpty() && QDir().mkpath(path) ? path : QDir::tempPath();
}

} // namespace

struct EncodedTrackStreams::Buffer
{
    explicit Buffer(client::BufferId number)
        : id(number)
        , file(QDir(cacheDirectory()).filePath(QStringLiteral("encoded-track-XXXXXX")))
    {
    }

    const client::BufferId id;
    QMutex mutex;
    QWaitCondition changed;
    // Guarded by `mutex`.
    QTemporaryFile file;
    qint64 received = 0;
    bool wanted = false;
    bool complete = false;
    bool failed = false;

    void fail()
    {
        const QMutexLocker lock(&mutex);
        failed = true;
        changed.wakeAll();
    }
};

class EncodedTrackStreams::Reader : public MediaByteStream
{
public:
    Reader(BufferPtr buffer, bool whole)
        : buffer_(std::move(buffer))
        , whole_(whole)
    {
    }

    qint64 read(char *bytes, qint64 capacity) override
    {
        const QMutexLocker lock(&buffer_->mutex);
        waitUntil([this] { return offset_ < buffer_->received; });
        if (cancelled_) return -1;
        if (offset_ >= buffer_->received) return buffer_->complete ? 0 : -1;
        if (!buffer_->file.seek(offset_)) return -1;
        const qint64 count = buffer_->file.read(bytes, std::min(capacity, buffer_->received - offset_));
        if (count > 0) offset_ += count;
        return count;
    }

    qint64 seek(qint64 offset) override
    {
        const QMutexLocker lock(&buffer_->mutex);
        waitUntil([this, offset] { return offset <= buffer_->received; });
        if (cancelled_ || offset < 0 || offset > buffer_->received) return -1;
        offset_ = offset;
        return offset_;
    }

    qint64 size() override
    {
        const QMutexLocker lock(&buffer_->mutex);
        if (whole_) waitUntil([] { return false; });
        return buffer_->complete ? buffer_->received : -1;
    }

    void cancel() override
    {
        const QMutexLocker lock(&buffer_->mutex);
        cancelled_ = true;
        buffer_->changed.wakeAll();
    }

private:
    /** Waits for `reached`, the end of the buffer or cancel(). The caller holds the mutex. */
    template <typename Condition>
    void waitUntil(Condition reached)
    {
        while (!cancelled_ && !buffer_->complete && !buffer_->failed && !reached()) {
            buffer_->changed.wait(&buffer_->mutex);
        }
    }

    const BufferPtr buffer_;
    const bool whole_;
    qint64 offset_ = 0;
    bool cancelled_ = false;
};

/** A request may outlive the buffer that its body is for. */
class EncodedTrackStreams::Sink : public core::QtHttpSink
{
public:
    Sink(EncodedTrackStreams *streams, const BufferPtr &buffer)
        : streams_(streams)
        , buffer_(buffer)
    {
    }

    void write(const QByteArray &bytes) override
    {
        const BufferPtr buffer = buffer_.lock();
        if (streams_ && buffer) streams_->write(buffer, bytes);
    }

private:
    const QPointer<EncodedTrackStreams> streams_;
    const std::weak_ptr<Buffer> buffer_;
};

EncodedTrackStreams::~EncodedTrackStreams()
{
    clear();
}

QString EncodedTrackStreams::url(client::BufferId id, bool whole)
{
    const QString url = QLatin1String(kUrlPrefix) + QString::number(id);
    return whole ? url + QStringLiteral("?whole=1") : url;
}

bool EncodedTrackStreams::handles(const QString &url)
{
    return url.startsWith(QLatin1String(kUrlPrefix));
}

EncodedTrackStreams::BufferPtr EncodedTrackStreams::find(client::BufferId id) const
{
    const QMutexLocker lock(&mutex_);
    return buffers_.value(id);
}

void EncodedTrackStreams::add(client::BufferId id)
{
    const QMutexLocker lock(&mutex_);
    if (!buffers_.contains(id)) buffers_.insert(id, std::make_shared<Buffer>(id));
}

std::shared_ptr<MediaByteStream> EncodedTrackStreams::open(const QString &url)
{
    if (!handles(url)) return nullptr;
    const QUrl address(url);
    const BufferPtr buffer = find(address.path().mid(1).toULongLong());
    if (!buffer) return nullptr;
    bool first = false;
    {
        const QMutexLocker lock(&buffer->mutex);
        first = !std::exchange(buffer->wanted, true);
    }
    if (first) QMetaObject::invokeMethod(this, [this, id = buffer->id] { emit wanted(id); }, Qt::QueuedConnection);
    return std::make_shared<Reader>(buffer, QUrlQuery(address).hasQueryItem(QStringLiteral("whole")));
}

std::shared_ptr<core::QtHttpSink> EncodedTrackStreams::fill(client::BufferId id)
{
    const BufferPtr buffer = find(id);
    if (!buffer) return nullptr;
    const QMutexLocker lock(&buffer->mutex);
    buffer->received = 0;
    return std::make_shared<Sink>(this, buffer);
}

void EncodedTrackStreams::write(const BufferPtr &buffer, const QByteArray &bytes)
{
    {
        const QMutexLocker lock(&buffer->mutex);
        if (buffer->failed) return;
        QTemporaryFile &file = buffer->file;
        buffer->failed = !(file.isOpen() || file.open()) || !file.seek(buffer->received) || file.write(bytes) != bytes.size()
            || !file.flush();
        if (buffer->failed) qWarning().noquote() << "An encoded track could not be stored:" << file.errorString();
        else buffer->received += bytes.size();
        buffer->changed.wakeAll();
        if (buffer->failed) {
            // The request that is writing here ends with the failure, so that has to come after this call.
            QMetaObject::invokeMethod(this, [this, id = buffer->id] { emit failed(id); }, Qt::QueuedConnection);
            return;
        }
    }
    emit grew(buffer->id);
}

void EncodedTrackStreams::end(client::BufferId id, bool whole)
{
    const BufferPtr buffer = find(id);
    if (!buffer) return;
    if (!whole) return buffer->fail();
    const QMutexLocker lock(&buffer->mutex);
    buffer->complete = !buffer->failed;
    buffer->changed.wakeAll();
}

void EncodedTrackStreams::drop(client::BufferId id)
{
    BufferPtr buffer;
    {
        const QMutexLocker lock(&mutex_);
        buffer = buffers_.take(id);
    }
    if (buffer) buffer->fail();
}

void EncodedTrackStreams::clear()
{
    QHash<client::BufferId, BufferPtr> dropped;
    {
        const QMutexLocker lock(&mutex_);
        dropped.swap(buffers_);
    }
    for (const BufferPtr &buffer : std::as_const(dropped)) buffer->fail();
}

} // namespace baander::playback
