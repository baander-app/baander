#pragma once

#include "downloads/download_paths.h"

#include <QByteArray>
#include <QDateTime>
#include <QHash>
#include <QList>
#include <QSet>
#include <QString>
#include <QUrl>

#include <optional>

namespace baander::downloads {

enum class DownloadStatus { Transferring, Paused, Ready, Failed };
enum class PauseReason { None, User, LowSpace, Interrupted };

/** `transferring`, `paused`, `ready` or `failed`. */
QString statusName(DownloadStatus status);
/** `user`, `low_space`, `interrupted`, or empty for None. */
QString pauseReasonName(PauseReason reason);

struct DownloadEntry {
    QString downloadId;
    QString videoPublicId;
    /** `movie`, `episode` or `extra` with the title's public ID; both empty when the title is unknown. */
    QString titleKind;
    QString titleId;
    QString title;
    QString folder;
    QString fileName;
    /** A transfer capability: whoever holds it can fetch the file, so it is never logged or shown. */
    QUrl url;
    bool original = false;
    /** Expected SHA-256 of the file in lowercase hex. */
    QString sha256;
    DownloadStatus status = DownloadStatus::Transferring;
    PauseReason pauseReason = PauseReason::None;
    /** Why a failed transfer stopped, one of the codes in namespace `failure`. */
    QString failure;
    /** The file's size, 0 while unknown. */
    qint64 sizeBytes = 0;
    qint64 receivedBytes = 0;
    QByteArray etag;
    /** The file is verified and the server has not yet answered the fetch confirmation. */
    bool confirmationPending = false;
    QDateTime createdAt;
    QDateTime updatedAt;

    QString path() const;
    QString partPath() const;
};

struct DownloadTitle {
    /** `movie`, `episode` or `extra` with the title's public ID; both empty when the title is unknown. */
    QString kind;
    QString id;
    QString name;

    bool operator==(const DownloadTitle &) const = default;
};

struct ProgressReport {
    QString videoPublicId;
    QString titleKind;
    QString titleId;
    double positionSeconds = 0;
    /** `pause` or `end`. */
    QString action;
    /** When the player observed the position. */
    QDateTime reportedAt;
};

/**
 * The downloads and undelivered progress of every account on this device, in one JSON file with
 * mode 0600 because entries hold transfer capabilities. A file that cannot be read in full is
 * renamed to `<name>.damaged-<time>` before the first write, and what could be read is kept.
 * An entry stored as transferring belongs to a process that ended, so it loads as paused with
 * the reason `interrupted` and the size of its partial file.
 */
class DownloadManifest
{
public:
    DownloadManifest(QString storePath, QString defaultFolder);

    /** Where new downloads are stored; an entry keeps the folder it started in. */
    QString folder() const;
    bool setFolder(const QString &folder, QString *error = nullptr);

    /** The account's entries, oldest first. */
    QList<DownloadEntry> entries(const Account &account) const;
    std::optional<DownloadEntry> entry(const Account &account, const QString &downloadId) const;
    std::optional<Account> ownerOf(const QString &downloadId) const;
    bool put(const Account &account, const DownloadEntry &entry, QString *error = nullptr);
    /** Replaces an entry in memory only, for transfer progress that the partial file already records. */
    void update(const Account &account, const DownloadEntry &entry);
    bool remove(const Account &account, const QString &downloadId, QString *error = nullptr);

    /** The title a download was started for, which the server's row does not carry. */
    std::optional<DownloadTitle> title(const Account &account, const QString &downloadId) const;
    bool putTitle(const Account &account, const QString &downloadId, const DownloadTitle &title, QString *error = nullptr);

    QList<ProgressReport> progress(const Account &account) const;
    /** Replaces the report for the same video. */
    bool putProgress(const Account &account, const ProgressReport &report, QString *error = nullptr);
    bool removeProgress(const Account &account, const QString &videoPublicId, QString *error = nullptr);

    /** Accounts that hold downloads or undelivered progress. */
    QList<Account> accounts() const;
    /** Case-folded paths of every account's entries, which share one folder. */
    QSet<QString> usedPaths() const;

private:
    struct AccountState {
        Account account;
        QList<DownloadEntry> entries;
        QList<ProgressReport> progress;
        QHash<QString, DownloadTitle> titles;
    };

    const AccountState *find(const Account &account) const;
    AccountState &state(const Account &account);
    void load();
    bool read(const QByteArray &contents);
    bool save(QString *error) const;

    QString storePath_;
    QString defaultFolder_;
    QString folder_;
    QList<AccountState> accounts_;
};

} // namespace baander::downloads
