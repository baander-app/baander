#pragma once

#include "core/device_identity.h"
#include "desktop/desktop_auth_controller.h"
#include "downloads/download_manifest.h"
#include "downloads/offline_progress_queue.h"
#include "downloads/transfer_engine.h"

#include <QObject>
#include <QSet>
#include <QString>
#include <QTimer>
#include <QUrl>
#include <QVariantList>
#include <QVariantMap>

#include <chrono>
#include <functional>
#include <optional>

namespace baander::desktop {

struct DesktopDownloadsOptions {
    /** Used until the person picks a folder; `Baander` in the videos folder when empty. */
    QString defaultFolder;
    baander::downloads::TransferEngine::FreeSpace freeSpace = baander::downloads::TransferEngine::availableBytes;
    /** Shows a finished file in the file manager. */
    std::function<void(const QString &path)> reveal;
    /** What this computer plays, as a download request's `device`. */
    std::function<QVariantMap()> deviceCapabilities;
    /** How long an undelivered fetch confirmation or progress report waits for the next attempt. */
    std::chrono::milliseconds retryInterval = std::chrono::minutes(1);
};

/**
 * The downloads on this device for QML. The shown account is the signed-in one; signed out it is
 * the only account with downloads here, or the one passed to selectAccount(). Every other member
 * of this object works on the shown account, except startTransfer() and sync(), which belong to
 * the signed-in account, and reportProgress(), which finds the account that owns the file.
 *
 * It confirms verified files to the server and replays offline progress with the signed-in
 * account's ApiClient: at start, after sign-in, after each finished file or new report, and every
 * `retryInterval` while a delivery fails. Nothing of another account is ever sent.
 *
 * An invokable that returns false has emitted actionFailed() with a message for the person.
 */
class DesktopDownloads : public QObject
{
    Q_OBJECT
    /** `{serverOrigin, userId}`, empty while no account is shown. */
    Q_PROPERTY(QVariantMap account READ account NOTIFY accountChanged)
    /** Whether the shown account is the signed-in one, so its server can be asked about it. */
    Q_PROPERTY(bool online READ isOnline NOTIFY accountChanged)
    /** Accounts with downloads or undelivered progress on this device, each `{serverOrigin, userId}`. */
    Q_PROPERTY(QVariantList accounts READ accounts NOTIFY accountsChanged)
    /**
     * The shown account's entries, oldest first: `downloadId`, `videoPublicId`, `titleKind`,
     * `titleId`, `title`, `path`, `fileName`, `folder`, `original`, `status` (`transferring`,
     * `paused`, `ready`, `failed`, or `missing` when a finished file is no longer in its folder),
     * `pauseReason` (`user`, `low_space`, `interrupted`), `failure` (a code of
     * baander::downloads::failure), `sizeBytes`, `receivedBytes`, `createdAt` and `updatedAt`. An
     * entry that is `transferring` with every byte received is being verified. Bytes that arrive
     * change the values but do not emit downloadsChanged, so a list keeps its delegates; a row
     * follows transferProgress().
     */
    Q_PROPERTY(QVariantList downloads READ downloads NOTIFY downloadsChanged)
    /** Where new downloads go. */
    Q_PROPERTY(QString folder READ folder NOTIFY folderChanged)
    /** Bytes the shown account's downloads take on the disk. */
    Q_PROPERTY(qint64 totalBytes READ totalBytes NOTIFY storageChanged)
    /** Free bytes in the folder, -1 when unknown. */
    Q_PROPERTY(qint64 freeBytes READ freeBytes NOTIFY storageChanged)
    /** This installation's ID for registering it as a device. */
    Q_PROPERTY(QString deviceId READ deviceId CONSTANT)
    /** The name it registers under, which the member can change in the settings. */
    Q_PROPERTY(QString deviceName READ deviceName CONSTANT)

public:
    explicit DesktopDownloads(DesktopAuthController *auth, DesktopDownloadsOptions options = {},
                              QObject *parent = nullptr);

    QVariantMap account() const;
    bool isOnline() const { return online_; }
    QVariantList accounts() const;
    QVariantList downloads() const { return downloads_; }
    QString folder() const { return manifest_.folder(); }
    qint64 totalBytes() const { return totalBytes_; }
    qint64 freeBytes() const { return freeBytes_; }
    QString deviceId() const { return device_.id(); }
    QString deviceName() const;

    /** Shows one of `accounts`, until a sign-in or sign-out shows the default again. */
    Q_INVOKABLE void selectAccount(const QString &serverOrigin, const QString &userId);

    /** The shown account's entry, or an empty map. */
    Q_INVOKABLE QVariantMap download(const QString &downloadId) const;

    /** Read on each call, because screens can be connected and removed. */
    Q_INVOKABLE QVariantMap deviceCapabilities() const;

    /**
     * Keeps `title`, `titleKind` and `titleId` of a download that the signed-in account has just
     * created: the server's row names only the video, and the file may be ready hours later.
     */
    Q_INVOKABLE void rememberTitle(const QString &downloadId, const QVariantMap &title);
    /** What rememberTitle() keeps for a download of the shown account, or an empty map. */
    Q_INVOKABLE QVariantMap titleOf(const QString &downloadId) const;

    /**
     * Fetches the file of a download as `GET /api/downloads` answers it, in state `ready` or
     * `fetched`. For an entry that exists it continues with the answer's transfer URL, which is how
     * a transfer refused after a new sign-in goes on. `title` holds `title`, `titleKind` and
     * `titleId`, by default what rememberTitle() keeps; what it leaves out stays as the entry has it.
     */
    Q_INVOKABLE bool startTransfer(const QVariantMap &download, const QVariantMap &title = {});
    Q_INVOKABLE void pause(const QString &downloadId);
    /** Continues with the transfer URL the entry has. */
    Q_INVOKABLE bool resume(const QString &downloadId);
    /** Deletes the file and the entry on this device; the server's copy is the caller's to delete. */
    Q_INVOKABLE bool remove(const QString &downloadId);
    Q_INVOKABLE bool reveal(const QString &downloadId);
    /** Stores later downloads in a local folder; files that exist stay where they are. */
    Q_INVOKABLE bool setFolder(const QUrl &folder);
    /** Looks for files that were removed or came back outside the app, and reads the free space again. */
    Q_INVOKABLE void refresh();

    /**
     * Records the position of an offline playback, observed now, and sends it when the file's
     * account is signed in. `action` is `pause` or `end`. False without a message when the title
     * behind the file is unknown, which the server needs.
     */
    Q_INVOKABLE bool reportProgress(const QString &downloadId, double positionSeconds, const QString &action);

    /** Delivers the signed-in account's pending confirmations and progress now. */
    Q_INVOKABLE void sync();

signals:
    void accountChanged();
    void accountsChanged();
    void downloadsChanged();
    void folderChanged();
    void storageChanged();
    void transferProgress(const QString &downloadId, qint64 receivedBytes, qint64 sizeBytes);
    /** The server marked the download as fetched, so its row there changed. */
    void fetchConfirmed(const QString &downloadId);
    /** The server refused a progress report for good, such as for a deleted video. */
    void progressDropped(const QString &videoPublicId);
    void actionFailed(const QString &message);

private:
    using Account = baander::downloads::Account;

    std::optional<Account> signedInAccount() const;
    std::optional<Account> accountToShow() const;
    void resetForSession();
    void updateStorage();
    void handleChanged(const Account &account, const QString &downloadId);
    void handleProgress(const Account &account, const QString &downloadId, qint64 receivedBytes, qint64 sizeBytes);
    void confirm(const Account &account, const baander::downloads::DownloadEntry &entry);
    void sendNextReport(const Account &account);
    void deliverLater();
    bool fail(const QString &message);

    DesktopAuthController *auth_ = nullptr;
    DesktopDownloadsOptions options_;
    baander::core::DeviceIdentity device_;
    baander::downloads::DownloadManifest manifest_;
    baander::downloads::OfflineProgressQueue progress_;
    baander::downloads::TransferEngine engine_;
    QTimer retry_;

    std::optional<Account> selected_;
    std::optional<Account> shown_;
    bool online_ = false;
    QVariantList downloads_;
    QList<Account> knownAccounts_;
    qint64 totalBytes_ = 0;
    qint64 freeBytes_ = -1;

    /** Counts sign-ins and sign-outs, so an answer to an earlier session starts nothing in this one. */
    quint64 session_ = 0;
    QSet<QString> confirming_;
    bool replaying_ = false;
};

} // namespace baander::desktop
