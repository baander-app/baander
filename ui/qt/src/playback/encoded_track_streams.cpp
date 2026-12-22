#include "playback/encoded_track_streams.h"

#include <QDeadlineTimer>
#include <QDir>
#include <QStandardPaths>
#include <QTemporaryFile>
#include <QTimer>
#include <QUrl>
#include <QUrlQuery>
#include <QWaitCondition>

#include <algorithm>
#include <atomic>

namespace baander::playback {

namespace {

constexpr auto kUrlPrefix = "baander://track/";
/** The current, previous and next two tracks. */
constexpr qsizetype kKeptTransfers = 4;
constexpr int kBusyWaitMs = 120'000;
constexpr int kDefaultRetrySeconds = 5;

QString trackIdOf(const QString &url)
{
    return QUrl(url).path().mid(1);
}

int retryAfterMs(const core::ApiResponse &response)
{
    for (const auto &[name, value] : response.headers) {
        bool ok = false;
        const int seconds = value.toInt(&ok);
        if (ok && seconds >= 0 && name.compare("Retry-After", Qt::CaseInsensitive) == 0) return seconds * 1000;
    }
    return kDefaultRetrySeconds * 1000;
}

} // namespace

struct EncodedTrackStreams::Transfer
{
    explicit Transfer(QString id)
        : trackId(std::move(id))
        , file(QDir(cacheDirectory()).filePath(QStringLiteral("encoded-track-XXXXXX")))
        , busyDeadline(kBusyWaitMs)
    {
    }

    static QString cacheDirectory()
    {
        const QString path = QStandardPaths::writableLocation(QStandardPaths::CacheLocation);
        return !path.isEmpty() && QDir().mkpath(path) ? path : QDir::tempPath();
    }

    const QString trackId;
    std::atomic<int> readers = 0;

    QMutex mutex;
    QWaitCondition changed;
    // Guarded by `mutex`.
    QTemporaryFile file;
    qint64 received = 0;
    bool complete = false;
    std::optional<core::ApiResponse> failure;

    // Used on the client's thread only.
    std::unique_ptr<core::ApiStream> stream;
    QDeadlineTimer busyDeadline;

    void fail(const core::ApiResponse &response)
    {
        const QMutexLocker lock(&mutex);
        failure = response;
        changed.wakeAll();
    }
};

class EncodedTrackStreams::Reader : public MediaByteStream
{
public:
    Reader(TransferPtr transfer, bool whole)
        : transfer_(std::move(transfer))
        , whole_(whole)
    {
        ++transfer_->readers;
    }

    ~Reader() override { --transfer_->readers; }

    qint64 read(char *buffer, qint64 capacity) override
    {
        const QMutexLocker lock(&transfer_->mutex);
        waitUntil([this] { return offset_ < transfer_->received; });
        if (cancelled_) return -1;
        if (offset_ >= transfer_->received) return transfer_->complete ? 0 : -1;
        if (!transfer_->file.seek(offset_)) return -1;
        const qint64 count = transfer_->file.read(buffer, std::min(capacity, transfer_->received - offset_));
        if (count > 0) offset_ += count;
        return count;
    }

    qint64 seek(qint64 offset) override
    {
        const QMutexLocker lock(&transfer_->mutex);
        waitUntil([this, offset] { return offset <= transfer_->received; });
        if (cancelled_ || offset < 0 || offset > transfer_->received) return -1;
        offset_ = offset;
        return offset_;
    }

    qint64 size() override
    {
        const QMutexLocker lock(&transfer_->mutex);
        if (whole_) waitUntil([] { return false; });
        return transfer_->complete ? transfer_->received : -1;
    }

    void cancel() override
    {
        const QMutexLocker lock(&transfer_->mutex);
        cancelled_ = true;
        transfer_->changed.wakeAll();
    }

private:
    /** Waits for `reached`, the end of the transfer or cancel(). The caller holds the mutex. */
    template <typename Condition>
    void waitUntil(Condition reached)
    {
        while (!cancelled_ && !transfer_->complete && !transfer_->failure && !reached()) {
            transfer_->changed.wait(&transfer_->mutex);
        }
    }

    const TransferPtr transfer_;
    const bool whole_;
    qint64 offset_ = 0;
    bool cancelled_ = false;
};

EncodedTrackStreams::EncodedTrackStreams(QObject *parent)
    : QObject(parent)
{
}

EncodedTrackStreams::~EncodedTrackStreams()
{
    clear();
}

QString EncodedTrackStreams::url(const QString &trackId, bool whole)
{
    const QString url = QLatin1String(kUrlPrefix) + QString::fromLatin1(QUrl::toPercentEncoding(trackId));
    return whole ? url + QStringLiteral("?whole=1") : url;
}

bool EncodedTrackStreams::handles(const QString &url)
{
    return url.startsWith(QLatin1String(kUrlPrefix));
}

void EncodedTrackStreams::setApiClient(core::ApiClient *api)
{
    if (api_ == api) return;
    clear();
    api_ = api;
}

void EncodedTrackStreams::setParty(const QString &party)
{
    if (party_ == party) return;
    clear();
    party_ = party;
}

EncodedTrackStreams::TransferPtr EncodedTrackStreams::find(const QString &trackId) const
{
    const QMutexLocker lock(&mutex_);
    const auto it = std::ranges::find(transfers_, trackId, &Transfer::trackId);
    return it == transfers_.end() ? nullptr : *it;
}

std::shared_ptr<MediaByteStream> EncodedTrackStreams::open(const QString &url)
{
    if (!handles(url)) return nullptr;
    const QString trackId = trackIdOf(url);
    const bool whole = QUrlQuery(QUrl(url)).hasQueryItem(QStringLiteral("whole"));
    const QMutexLocker lock(&mutex_);
    const auto it = std::ranges::find(transfers_, trackId, &Transfer::trackId);
    if (it != transfers_.end()) return std::make_shared<Reader>(*it, whole);
    const auto transfer = std::make_shared<Transfer>(trackId);
    transfers_.append(transfer);
    QMetaObject::invokeMethod(this, [this, transfer] {
        dropOldTransfers();
        request(transfer);
    }, Qt::QueuedConnection);
    return std::make_shared<Reader>(transfer, whole);
}

bool EncodedTrackStreams::isComplete(const QString &trackId) const
{
    const TransferPtr transfer = find(trackId);
    if (!transfer) return false;
    const QMutexLocker lock(&transfer->mutex);
    return transfer->complete;
}

std::optional<core::ApiResponse> EncodedTrackStreams::failure(const QString &trackId) const
{
    const TransferPtr transfer = find(trackId);
    if (!transfer) return std::nullopt;
    const QMutexLocker lock(&transfer->mutex);
    return transfer->failure;
}

void EncodedTrackStreams::forget(const QString &trackId)
{
    const TransferPtr transfer = find(trackId);
    if (!transfer) return;
    {
        const QMutexLocker lock(&mutex_);
        transfers_.removeOne(transfer);
    }
    if (transfer->stream) transfer->fail({});
    transfer->stream.reset();
}

void EncodedTrackStreams::clear()
{
    QList<TransferPtr> dropped;
    {
        const QMutexLocker lock(&mutex_);
        dropped.swap(transfers_);
    }
    for (const TransferPtr &transfer : dropped) {
        transfer->fail({});
        transfer->stream.reset();
    }
}

void EncodedTrackStreams::dropOldTransfers()
{
    QStringList unused;
    {
        const QMutexLocker lock(&mutex_);
        qsizetype surplus = transfers_.size() - kKeptTransfers;
        for (const TransferPtr &transfer : transfers_) {
            if (surplus <= 0) break;
            if (transfer->readers > 0) continue;
            unused.append(transfer->trackId);
            --surplus;
        }
    }
    for (const QString &trackId : unused) forget(trackId);
}

void EncodedTrackStreams::request(const TransferPtr &transfer)
{
    // Forgotten while the request was on its way to this thread or waited for a slot.
    if (find(transfer->trackId) != transfer) {
        transfer->fail({});
        return;
    }
    if (!api_) {
        core::ApiResponse response;
        response.error = QStringLiteral("No authenticated API client is available.");
        transfer->fail(response);
        return;
    }
    QUrlQuery query;
    query.addQueryItem(QStringLiteral("id"), transfer->trackId);
    query.addQueryItem(QStringLiteral("format"), QStringLiteral("opus"));
    if (!party_.isEmpty()) query.addQueryItem(QStringLiteral("party"), party_);
    transfer->stream = api_->stream(QStringLiteral("/api/stream/track?") + query.toString(QUrl::FullyEncoded));
    // The transfer owns the stream, so the connections must not own the transfer.
    const std::weak_ptr<Transfer> weak = transfer;
    connect(transfer->stream.get(), &core::ApiStream::received, this, [this, weak](const QByteArray &bytes) {
        if (const TransferPtr current = weak.lock()) receive(current, bytes);
    });
    connect(transfer->stream.get(), &core::ApiStream::finished, this, [this, weak](const core::ApiResponse &response) {
        if (const TransferPtr current = weak.lock()) finish(current, response);
    });
}

void EncodedTrackStreams::receive(const TransferPtr &transfer, const QByteArray &bytes)
{
    {
        const QMutexLocker lock(&transfer->mutex);
        if (transfer->failure) return;
        QTemporaryFile &file = transfer->file;
        const bool stored = (file.isOpen() || file.open()) && file.seek(transfer->received)
            && file.write(bytes) == bytes.size() && file.flush();
        if (!stored) {
            core::ApiResponse response;
            response.status = 507;
            response.error = QStringLiteral("The track could not be stored: %1").arg(file.errorString());
            transfer->failure = response;
        } else {
            transfer->received += bytes.size();
        }
        transfer->changed.wakeAll();
    }
    emit progressed(transfer->trackId);
}

void EncodedTrackStreams::finish(const TransferPtr &transfer, const core::ApiResponse &response)
{
    if (response.ok) {
        const QMutexLocker lock(&transfer->mutex);
        transfer->complete = !transfer->failure;
        transfer->changed.wakeAll();
        return;
    }
    const int delay = retryAfterMs(response);
    if (response.status == 503 && transfer->busyDeadline.remainingTime() > delay) {
        QTimer::singleShot(delay, this, [this, transfer] { request(transfer); });
        emit progressed(transfer->trackId);
        return;
    }
    transfer->fail(response);
}

} // namespace baander::playback
