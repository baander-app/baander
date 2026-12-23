#pragma once

#include "core/bridge/qt_files.h"
#include "core/bridge/qt_http.h"
#include "core/bridge/qt_storage.h"
#include "core/device_identity.h"
#include "desktop/desktop_auth_controller.h"

#include "baander/client/downloads/account_downloads.h"

#include <QNetworkAccessManager>
#include <QObject>
#include <QString>
#include <QUrl>
#include <QVariantList>
#include <QVariantMap>

#include <chrono>
#include <functional>

namespace baander::desktop {

struct DesktopDownloadsOptions {
    /** Used until the person picks a folder; `Baander` in the videos folder when empty. */
    QString defaultFolder;
    baander::core::QtFiles::FreeSpace freeSpace = baander::core::QtFiles::availableBytes;
    /** Shows a finished file in the file manager. */
    std::function<void(const QString &path)> reveal;
    /** What this computer plays, as a download request's `device`. */
    std::function<QVariantMap()> deviceCapabilities;
    /** How long an undelivered fetch confirmation or progress report waits for the next attempt. */
    std::chrono::milliseconds retryInterval = std::chrono::minutes(1);
};

/**
 * The client core's AccountDownloads for QML, with the files of this computer. Every member works on
 * the shown account, except startTransfer() and sync(), which belong to the signed-in account, and
 * reportProgress(), which finds the account that owns the file.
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
     * `pauseReason` (`user`, `low_space`, `interrupted`), `failure` (a code of the core's
     * `transfer_failure`), `sizeBytes`, `receivedBytes`, `createdAt` and `updatedAt`. An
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
    bool isOnline() const { return core_.online(); }
    QVariantList accounts() const;
    QVariantList downloads() const;
    QString folder() const;
    qint64 totalBytes() const { return core_.storedBytes(); }
    qint64 freeBytes() const { return core_.freeBytes().value_or(-1); }
    QString deviceId() const { return device_.id(); }
    QString deviceName() const;

    /** Shows one of `accounts` while nobody is signed in, until a sign-in or sign-out shows the default again. */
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
    void followMember();
    /** Whether it was done; a refusal is told to the person. */
    template<class Value>
    bool done(const std::expected<Value, baander::client::Failure> &result);

    DesktopAuthController *auth_ = nullptr;
    DesktopDownloadsOptions options_;
    baander::core::DeviceIdentity device_;
    baander::core::QtPrivateStorage storage_;
    baander::core::QtFiles files_;
    baander::core::QtLog log_;
    /** Shares no connections, cookies or credentials with the member's requests. */
    QNetworkAccessManager network_;
    baander::core::QtHttp http_{&network_};
    /** The member the core was told about, empty while nobody is signed in. */
    QString member_;
    baander::client::AccountDownloads core_;
    baander::client::Scope scope_;
};

} // namespace baander::desktop
