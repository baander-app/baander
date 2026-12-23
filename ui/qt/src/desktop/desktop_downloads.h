#pragma once

#include "core/bridge/qt_files.h"
#include "core/bridge/qt_http.h"
#include "core/bridge/qt_storage.h"
#include "core/device_identity.h"
#include "desktop/desktop_auth_controller.h"

#include "baander/client/downloads/account_downloads.h"
#include "baander/client/downloads/requests.h"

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
    /** What this computer plays, as a download request's `device`. Read each time, because screens come and go. */
    std::function<QVariantMap()> deviceCapabilities;
    /** How long an undelivered fetch confirmation or progress report waits for the next attempt. */
    std::chrono::milliseconds retryInterval = std::chrono::minutes(1);
};

/**
 * The client core's AccountDownloads with the files of this computer, and for QML what concerns no server:
 * whose downloads are shown, their transfers and their folder. The lists and the requests are names of
 * DesktopClient. reportProgress() finds the account that owns the file; everything else works on the shown one.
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

public:
    explicit DesktopDownloads(DesktopAuthController *auth, DesktopDownloadsOptions options = {},
                              QObject *parent = nullptr);

    client::AccountDownloads &core() { return core_; }
    const client::AccountDownloads &core() const { return core_; }

    QVariantMap account() const;
    bool isOnline() const { return core_.online(); }
    QVariantList accounts() const;
    /** This installation's ID for registering it as a device. */
    QString deviceId() const { return device_.id(); }
    /** This computer as one of the member's devices. */
    client::DownloadDevice device() const;

    /** Shows one of `accounts` while nobody is signed in, until a sign-in or sign-out shows the default again. */
    Q_INVOKABLE void selectAccount(const QString &serverOrigin, const QString &userId);

    /**
     * What the player needs to know of the shown account's file, or an empty map: `downloadId`,
     * `videoPublicId`, `titleKind`, `titleId`, `title`, `path`, `fileName`, `folder`, `original`, `status`,
     * `pauseReason`, `failure`, `sizeBytes`, `receivedBytes`, `createdAt` and `updatedAt` of the core's
     * DownloadRow.
     */
    Q_INVOKABLE QVariantMap download(const QString &downloadId) const;

    Q_INVOKABLE void pause(const QString &downloadId);
    /** Continues with the transfer URL the entry has. */
    Q_INVOKABLE bool resume(const QString &downloadId);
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
