#pragma once

#include "downloads/download_manifest.h"

#include <QElapsedTimer>
#include <QFile>
#include <QFuture>
#include <QNetworkAccessManager>
#include <QObject>
#include <QThreadPool>

#include <atomic>
#include <functional>
#include <memory>
#include <optional>
#include <vector>

class QNetworkReply;

namespace baander::downloads {

/** Codes in DownloadEntry::failure. */
namespace failure {
inline constexpr QStringView checksumMismatch = u"checksum_mismatch";
/** 403: the sign-in session that read the URL ended, or the member may no longer download the video. */
inline constexpr QStringView urlRefused = u"url_refused";
/** 409: an Original's library file changed after its checksum was taken. */
inline constexpr QStringView sourceChanged = u"source_changed";
/** 410: the server no longer keeps the file. */
inline constexpr QStringView released = u"released";
/** Any other answer that is not the file, a redirect included. */
inline constexpr QStringView httpError = u"http_error";
inline constexpr QStringView networkError = u"network_error";
/** The partial or finished file could not be written, read or renamed. */
inline constexpr QStringView storageError = u"storage_error";
} // namespace failure

struct TransferRequest {
    QString downloadId;
    QString videoPublicId;
    /** Empty title fields keep what an existing entry has. */
    QString titleKind;
    QString titleId;
    QString title;
    /** Absolute, or a path on the account's server. */
    QUrl url;
    QString sha256;
    bool original = false;
    /** 0 when the server did not say. */
    qint64 sizeBytes = 0;
};

/**
 * Moves files from the server into the downloads folder. A transfer writes `<name>.part`, resumes
 * it with Range and If-Range, verifies its SHA-256 and then renames it. Writing and hashing run on
 * worker threads, because a slow disk would otherwise hold up the caller's event loop. The URL is a
 * capability, so requests carry no credentials or cookies, stay on the account's origin and follow
 * no redirect.
 *
 * Signals are queued, so no call into the engine emits before it returns.
 */
class TransferEngine : public QObject
{
    Q_OBJECT

public:
    /** Bytes available to this user in a folder, or nullopt when unknown. */
    using FreeSpace = std::function<std::optional<qint64>(const QString &folder)>;

    static std::optional<qint64> availableBytes(const QString &folder);

    explicit TransferEngine(DownloadManifest &manifest, FreeSpace freeSpace = availableBytes, QObject *parent = nullptr);
    /** Stops every transfer. Its partial file stays, and the manifest loads it as interrupted. */
    ~TransferEngine() override;

    /**
     * Starts a new entry, or continues an existing one with this request's URL and checksum. A
     * running transfer and a finished file are left as they are. False with a message in `error`
     * when the request is unusable or the entry cannot be stored.
     */
    bool start(const Account &account, const TransferRequest &request, QString *error = nullptr);
    /** Continues a paused or failed entry with the URL it has; false without such an entry. */
    bool resume(const Account &account, const QString &downloadId);
    void pause(const Account &account, const QString &downloadId);
    /** Deletes the entry and its files. False, with the entry kept, when a file cannot be deleted. */
    bool remove(const Account &account, const QString &downloadId);

signals:
    /** An entry was added, removed or changed its status. */
    void changed(const baander::downloads::Account &account, const QString &downloadId);
    void progressed(const baander::downloads::Account &account, const QString &downloadId, qint64 receivedBytes,
                    qint64 sizeBytes);

private:
    struct Task {
        Account account;
        DownloadEntry entry;
        QNetworkReply *reply = nullptr;
        QFile part;
        /** The block a worker thread is writing; the next one is read when it is on the disk. */
        QFuture<bool> write;
        bool writing = false;
        bool restartedAfter416 = false;
        qint64 bytesSinceSpaceCheck = 0;
        QElapsedTimer sinceProgress;
        /** Set by release(), replaced for the next step; work that finds it set has no task to report to. */
        std::shared_ptr<std::atomic_bool> stopped = std::make_shared<std::atomic_bool>(false);
    };

    Task *find(const Account &account, const QString &downloadId);
    void launch(const Account &account, const DownloadEntry &entry);
    void request(Task *task);
    void answered(Task *task);
    void writeNextBlock(Task *task);
    void written(Task *task, qint64 length, bool complete);
    void received(Task *task);
    void verify(Task *task);
    void verified(Task *task, const QByteArray &sha256);
    void discardPart(Task *task);
    bool lacksSpace(const DownloadEntry &entry) const;
    void endPaused(Task *task, PauseReason reason);
    void endFailed(Task *task, QStringView code);
    void end(Task *task);
    /** Stops the request, the write and the hash in progress and closes the partial file. */
    void release(Task *task);
    void store(const Account &account, DownloadEntry &entry);

    DownloadManifest &manifest_;
    FreeSpace freeSpace_;
    QNetworkAccessManager network_;
    QThreadPool writing_;
    QThreadPool hashing_;
    std::vector<std::unique_ptr<Task>> tasks_;
};

} // namespace baander::downloads
