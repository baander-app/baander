#include "downloads/transfer_engine.h"

#include <QCryptographicHash>
#include <QDir>
#include <QFileInfo>
#include <QNetworkReply>
#include <QNetworkRequest>
#include <QPromise>
#include <QRegularExpression>
#include <QStorageInfo>

#include <algorithm>
#include <chrono>
#include <utility>

namespace baander::downloads {

namespace {

using namespace std::chrono_literals;

constexpr qint64 kBlockBytes = 1024 * 1024;
constexpr qint64 kSpaceCheckBytes = 8 * kBlockBytes;
constexpr auto kProgressInterval = 250ms;

/** The file's SHA-256 in lowercase hex, or empty when it cannot be read or the work was cancelled. */
QByteArray sha256Of(const QString &path, const std::atomic_bool &cancelled)
{
    QFile file(path);
    if (!file.open(QIODevice::ReadOnly | QIODevice::Unbuffered)) return {};
    QCryptographicHash hash(QCryptographicHash::Sha256);
    QByteArray block(kBlockBytes, Qt::Uninitialized);
    for (;;) {
        if (cancelled) return {};
        const qint64 length = file.read(block.data(), block.size());
        if (length < 0) return {};
        if (length == 0) return hash.result().toHex();
        hash.addData(QByteArrayView(block).first(length));
    }
}

QStringView refusalCode(int status)
{
    switch (status) {
    case 403: return failure::urlRefused;
    case 409: return failure::sourceChanged;
    case 410: return failure::released;
    default: return failure::httpError;
    }
}

struct ContentRange {
    qint64 start = 0;
    /** 0 when the server sent `*`. */
    qint64 total = 0;
};

std::optional<ContentRange> contentRange(const QNetworkReply &reply)
{
    static const QRegularExpression pattern(QStringLiteral(R"(\Abytes (\d+)-\d+/(?:(\d+)|\*)\z)"));
    const auto match = pattern.match(QString::fromLatin1(reply.rawHeader("Content-Range")).trimmed());
    if (!match.hasMatch()) return std::nullopt;
    return ContentRange{match.captured(1).toLongLong(), match.captured(2).toLongLong()};
}

/** The file name in Content-Disposition; its extension names an Original's container. */
QString attachmentName(const QNetworkReply &reply)
{
    static const QRegularExpression pattern(QStringLiteral(R"(\bfilename="?([^";]+))"));
    return pattern.match(QString::fromLatin1(reply.rawHeader("Content-Disposition"))).captured(1).trimmed();
}

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

} // namespace

std::optional<qint64> TransferEngine::availableBytes(const QString &folder)
{
    // The folder is created with the first download, so ask for its nearest existing parent.
    QString existing = QDir::cleanPath(folder);
    while (!QFileInfo::exists(existing) && existing != QFileInfo(existing).path()) existing = QFileInfo(existing).path();
    const QStorageInfo storage(existing);
    return storage.isValid() ? std::optional(storage.bytesAvailable()) : std::nullopt;
}

TransferEngine::TransferEngine(DownloadManifest &manifest, FreeSpace freeSpace, QObject *parent)
    : QObject(parent)
    , manifest_(manifest)
    , freeSpace_(std::move(freeSpace))
{
    // Two hashes at once would only make one disk seek between two files.
    hashing_.setMaxThreadCount(1);
}

TransferEngine::~TransferEngine()
{
    for (const auto &task : tasks_) release(task.get());
    writing_.waitForDone();
    hashing_.waitForDone();
}

bool TransferEngine::start(const Account &account, const TransferRequest &request, QString *error)
{
    static const QRegularExpression checksum(QStringLiteral("\\A[0-9a-f]{64}\\z"));
    const QString sha256 = request.sha256.toLower();
    if (!isValidId(request.downloadId) || !isValidId(request.videoPublicId) || !checksum.match(sha256).hasMatch()
        || request.url.isEmpty()) {
        setError(error, QStringLiteral("The server has not prepared this download."));
        return false;
    }
    const QUrl url = QUrl(account.serverOrigin).resolved(request.url);
    if (urlOrigin(url) != account.serverOrigin) {
        setError(error, QStringLiteral("The download address is not on this account's server."));
        return false;
    }
    if (find(account, request.downloadId) != nullptr) return true;

    auto existing = manifest_.entry(account, request.downloadId);
    if (existing && existing->status == DownloadStatus::Ready) {
        if (QFileInfo(existing->path()).isFile()) return true;
        existing.reset();
    }
    const QString folder = existing ? existing->folder : manifest_.folder();
    if (!QDir().mkpath(folder)) {
        setError(error, QStringLiteral("Could not create the downloads folder %1.").arg(folder));
        return false;
    }

    DownloadEntry entry = existing.value_or(DownloadEntry{});
    if (!existing) {
        entry.downloadId = request.downloadId;
        entry.title = request.videoPublicId;
        entry.folder = folder;
        entry.createdAt = QDateTime::currentDateTimeUtc();
    }
    if (!request.title.trimmed().isEmpty()) entry.title = request.title;
    if (!request.titleKind.isEmpty()) {
        entry.titleKind = request.titleKind;
        entry.titleId = request.titleId;
    }
    if (request.sizeBytes > 0) entry.sizeBytes = request.sizeBytes;
    entry.videoPublicId = request.videoPublicId;
    entry.url = url;
    entry.original = request.original;
    if (existing && existing->sha256 != sha256) {
        // The partial file holds bytes of a file the server has since prepared again.
        QFile::remove(entry.partPath());
        entry.etag.clear();
    }
    entry.sha256 = sha256;

    if (!existing) {
        // Frees the name of a finished file that is gone.
        manifest_.remove(account, entry.downloadId);
        entry.fileName = chooseFileName(entry.folder, entry.title, mediaExtension({}, entry.original),
                                        manifest_.usedPaths());
        if (!manifest_.put(account, entry, error)) {
            manifest_.remove(account, entry.downloadId);
            return false;
        }
    }
    launch(account, entry);
    return true;
}

bool TransferEngine::resume(const Account &account, const QString &downloadId)
{
    if (find(account, downloadId) != nullptr) return true;
    const auto entry = manifest_.entry(account, downloadId);
    if (!entry || entry->status == DownloadStatus::Ready) return false;
    launch(account, *entry);
    return true;
}

void TransferEngine::pause(const Account &account, const QString &downloadId)
{
    if (Task *task = find(account, downloadId)) endPaused(task, PauseReason::User);
}

bool TransferEngine::remove(const Account &account, const QString &downloadId)
{
    pause(account, downloadId);
    const auto entry = manifest_.entry(account, downloadId);
    if (!entry) return false;
    const QString file = entry->status == DownloadStatus::Ready ? entry->path() : entry->partPath();
    if (QFileInfo::exists(file) && !QFile::remove(file)) return false;
    manifest_.remove(account, downloadId);
    QMetaObject::invokeMethod(this, [this, account, downloadId] { emit changed(account, downloadId); }, Qt::QueuedConnection);
    return true;
}

TransferEngine::Task *TransferEngine::find(const Account &account, const QString &downloadId)
{
    const auto found = std::ranges::find_if(tasks_, [&](const std::unique_ptr<Task> &task) {
        return task->entry.downloadId == downloadId && task->account == account;
    });
    return found == tasks_.end() ? nullptr : found->get();
}

void TransferEngine::launch(const Account &account, const DownloadEntry &entry)
{
    auto task = std::make_unique<Task>();
    task->account = account;
    task->entry = entry;
    request(tasks_.emplace_back(std::move(task)).get());
}

void TransferEngine::request(Task *task)
{
    DownloadEntry &entry = task->entry;
    if (entry.failure == failure::checksumMismatch) discardPart(task);
    entry.status = DownloadStatus::Transferring;
    entry.pauseReason = PauseReason::None;
    entry.failure.clear();
    entry.receivedBytes = QFileInfo(entry.partPath()).size();
    store(task->account, entry);

    if (entry.receivedBytes > 0 && entry.receivedBytes == entry.sizeBytes) return verify(task);
    if (lacksSpace(entry)) return endPaused(task, PauseReason::LowSpace);

    QNetworkRequest networkRequest(entry.url);
    networkRequest.setAttribute(QNetworkRequest::RedirectPolicyAttribute, QNetworkRequest::ManualRedirectPolicy);
    networkRequest.setAttribute(QNetworkRequest::CookieLoadControlAttribute, QNetworkRequest::Manual);
    networkRequest.setAttribute(QNetworkRequest::CookieSaveControlAttribute, QNetworkRequest::Manual);
    // The read buffer limit below holds back the sender only over HTTP/1.1, where the connection carries one file.
    networkRequest.setAttribute(QNetworkRequest::Http2AllowedAttribute, false);
    // Without keep-alive probes a peer that vanished, as after a suspend, leaves the transfer waiting forever.
    networkRequest.setTcpKeepAliveIdleTimeBeforeProbes(30s);
    networkRequest.setTcpKeepAliveIntervalBetweenProbes(10s);
    networkRequest.setTcpKeepAliveProbeCount(3);
    // A content coding would make the byte ranges and the checksum describe other bytes.
    networkRequest.setRawHeader("Accept-Encoding", "identity");
    if (entry.receivedBytes > 0) {
        networkRequest.setRawHeader("Range", "bytes=" + QByteArray::number(entry.receivedBytes) + '-');
        if (!entry.etag.isEmpty()) networkRequest.setRawHeader("If-Range", entry.etag);
    }

    task->reply = network_.get(networkRequest);
    task->reply->setReadBufferSize(kBlockBytes);
    connect(task->reply, &QNetworkReply::metaDataChanged, this, [this, task] { answered(task); });
    connect(task->reply, &QNetworkReply::readyRead, this, [this, task] { writeNextBlock(task); });
    connect(task->reply, &QNetworkReply::finished, this, [this, task] {
        if (task->part.isOpen()) writeNextBlock(task);
        else endFailed(task, failure::networkError);
    });
}

void TransferEngine::answered(Task *task)
{
    if (task->part.isOpen()) return;
    DownloadEntry &entry = task->entry;
    const QNetworkReply &reply = *task->reply;
    const int status = reply.attribute(QNetworkRequest::HttpStatusCodeAttribute).toInt();
    if (status == 416 && entry.receivedBytes > 0 && !std::exchange(task->restartedAfter416, true)) {
        release(task);
        discardPart(task);
        return request(task);
    }

    if (status == 206) {
        const auto range = contentRange(reply);
        if (!range || range->start != entry.receivedBytes) return endFailed(task, failure::httpError);
        if (range->total > 0) entry.sizeBytes = range->total;
        if (entry.etag.isEmpty()) entry.etag = reply.rawHeader("ETag");
    } else if (status == 200) {
        const qint64 length = reply.header(QNetworkRequest::ContentLengthHeader).toLongLong();
        if (length > 0) entry.sizeBytes = length;
        entry.etag = reply.rawHeader("ETag");
        if (entry.original && entry.receivedBytes == 0) {
            const QString extension = mediaExtension(attachmentName(reply), true);
            if (QFileInfo(entry.fileName).suffix() != extension) {
                entry.fileName = chooseFileName(entry.folder, entry.title, extension, manifest_.usedPaths());
            }
        }
        entry.receivedBytes = 0;
    } else {
        return endFailed(task, refusalCode(status));
    }

    store(task->account, entry);
    if (lacksSpace(entry)) return endPaused(task, PauseReason::LowSpace);
    task->part.setFileName(entry.partPath());
    const auto mode = status == 206 ? QIODevice::ReadWrite : QIODevice::WriteOnly | QIODevice::Truncate;
    if (!task->part.open(mode | QIODevice::Unbuffered) || !task->part.seek(entry.receivedBytes)) {
        return endFailed(task, failure::storageError);
    }
    task->sinceProgress.start();
}

void TransferEngine::writeNextBlock(Task *task)
{
    // One block at a time: what is not read stays in the reply's bounded buffer and slows the sender.
    if (task->writing || !task->part.isOpen()) return;
    const QByteArray block = task->reply->read(kBlockBytes);
    if (block.isEmpty()) {
        if (task->reply->isFinished()) received(task);
        return;
    }
    task->writing = true;
    QPromise<bool> promise;
    promise.start();
    task->write = promise.future();
    writing_.start([this, task, block, stopped = task->stopped, promise = std::move(promise)]() mutable {
        const bool complete = task->part.write(block) == block.size();
        QMetaObject::invokeMethod(
            this,
            [this, task, stopped, length = block.size(), complete] {
                if (!*stopped) written(task, length, complete);
            },
            Qt::QueuedConnection);
        promise.addResult(complete);
        promise.finish();
    });
}

void TransferEngine::written(Task *task, qint64 length, bool complete)
{
    DownloadEntry &entry = task->entry;
    task->writing = false;
    if (!complete) {
        // The partial file may hold a part of the block, and its size is what a resume continues from.
        entry.receivedBytes = task->part.size();
        return lacksSpace(entry) ? endPaused(task, PauseReason::LowSpace) : endFailed(task, failure::storageError);
    }
    entry.receivedBytes += length;
    task->bytesSinceSpaceCheck += length;
    if (task->bytesSinceSpaceCheck >= kSpaceCheckBytes) {
        task->bytesSinceSpaceCheck = 0;
        if (lacksSpace(entry)) return endPaused(task, PauseReason::LowSpace);
    }
    if (task->sinceProgress.durationElapsed() >= kProgressInterval) {
        task->sinceProgress.start();
        manifest_.update(task->account, entry);
        QMetaObject::invokeMethod(
            this,
            [this, account = task->account, id = entry.downloadId, received = entry.receivedBytes,
             size = entry.sizeBytes] { emit progressed(account, id, received, size); },
            Qt::QueuedConnection);
    }
    writeNextBlock(task);
}

void TransferEngine::received(Task *task)
{
    DownloadEntry &entry = task->entry;
    if (task->reply->error() != QNetworkReply::NoError || entry.receivedBytes < entry.sizeBytes) {
        return endFailed(task, failure::networkError);
    }
    entry.sizeBytes = entry.receivedBytes;
    release(task);
    store(task->account, entry);
    verify(task);
}

void TransferEngine::verify(Task *task)
{
    hashing_.start([this, task, stopped = task->stopped, path = task->entry.partPath()] {
        const QByteArray sha256 = sha256Of(path, *stopped);
        QMetaObject::invokeMethod(
            this,
            [this, task, stopped, sha256] {
                if (!*stopped) verified(task, sha256);
            },
            Qt::QueuedConnection);
    });
}

void TransferEngine::verified(Task *task, const QByteArray &sha256)
{
    DownloadEntry &entry = task->entry;
    if (sha256.isEmpty()) return endFailed(task, failure::storageError);
    if (QString::fromLatin1(sha256) != entry.sha256) return endFailed(task, failure::checksumMismatch);

    DownloadEntry placed = entry;
    if (QFileInfo::exists(placed.path())) {
        // Another program took the name since the transfer started.
        placed.fileName = chooseFileName(placed.folder, placed.title, QFileInfo(placed.fileName).suffix(),
                                         manifest_.usedPaths());
    }
    if (!QFile::rename(entry.partPath(), placed.path())) return endFailed(task, failure::storageError);
    entry = placed;
    entry.status = DownloadStatus::Ready;
    entry.confirmationPending = true;
    end(task);
}

void TransferEngine::discardPart(Task *task)
{
    QFile::remove(task->entry.partPath());
    task->entry.receivedBytes = 0;
    task->entry.etag.clear();
}

bool TransferEngine::lacksSpace(const DownloadEntry &entry) const
{
    const qint64 missing = entry.sizeBytes - entry.receivedBytes;
    if (missing <= 0) return false;
    const auto free = freeSpace_(entry.folder);
    return free && *free < missing;
}

void TransferEngine::endPaused(Task *task, PauseReason reason)
{
    task->entry.status = DownloadStatus::Paused;
    task->entry.pauseReason = reason;
    end(task);
}

void TransferEngine::endFailed(Task *task, QStringView code)
{
    task->entry.status = DownloadStatus::Failed;
    task->entry.failure = code.toString();
    end(task);
}

void TransferEngine::end(Task *task)
{
    release(task);
    store(task->account, task->entry);
    std::erase_if(tasks_, [task](const std::unique_ptr<Task> &candidate) { return candidate.get() == task; });
}

void TransferEngine::release(Task *task)
{
    if (QNetworkReply *reply = std::exchange(task->reply, nullptr)) {
        reply->disconnect(this);
        reply->abort();
        reply->deleteLater();
    }
    *std::exchange(task->stopped, std::make_shared<std::atomic_bool>(false)) = true;
    if (task->writing) {
        // Waits for at most one block, which the partial file then holds.
        task->write.waitForFinished();
        task->writing = false;
        task->entry.receivedBytes = task->part.size();
    }
    task->part.close();
}

void TransferEngine::store(const Account &account, DownloadEntry &entry)
{
    entry.updatedAt = QDateTime::currentDateTimeUtc();
    QString error;
    if (!manifest_.put(account, entry, &error)) {
        qWarning("Could not save the state of download %s: %s", qPrintable(entry.downloadId), qPrintable(error));
    }
    QMetaObject::invokeMethod(this, [this, account, id = entry.downloadId] { emit changed(account, id); }, Qt::QueuedConnection);
}

} // namespace baander::downloads
