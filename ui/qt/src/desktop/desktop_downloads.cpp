#include "desktop/desktop_downloads.h"

#include "desktop/file_manager.h"

#include <QDir>
#include <QFileInfo>
#include <QJsonObject>
#include <QPointer>
#include <QStandardPaths>
#include <QSysInfo>
#include <QTemporaryFile>

#include <algorithm>
#include <utility>

namespace baander::desktop {

using baander::core::ApiResponse;
using baander::downloads::DownloadEntry;
using baander::downloads::DownloadStatus;
using baander::downloads::DownloadTitle;
using baander::downloads::ProgressReport;
using baander::downloads::TransferEngine;
using baander::downloads::TransferRequest;

namespace {

QString defaultFolder(const QString &injected)
{
    return injected.isEmpty()
        ? QStandardPaths::writableLocation(QStandardPaths::MoviesLocation) + QStringLiteral("/Baander")
        : injected;
}

QVariantMap accountMap(const baander::downloads::Account &account)
{
    return {
        {QStringLiteral("serverOrigin"), account.serverOrigin},
        {QStringLiteral("userId"), account.userId},
    };
}

QVariantMap entryMap(const DownloadEntry &entry)
{
    const bool missing = entry.status == DownloadStatus::Ready && !QFileInfo(entry.path()).isFile();
    return {
        {QStringLiteral("downloadId"), entry.downloadId},
        {QStringLiteral("videoPublicId"), entry.videoPublicId},
        {QStringLiteral("titleKind"), entry.titleKind},
        {QStringLiteral("titleId"), entry.titleId},
        {QStringLiteral("title"), entry.title},
        {QStringLiteral("path"), entry.path()},
        {QStringLiteral("fileName"), entry.fileName},
        {QStringLiteral("folder"), entry.folder},
        {QStringLiteral("original"), entry.original},
        {QStringLiteral("status"), missing ? QStringLiteral("missing") : statusName(entry.status)},
        {QStringLiteral("pauseReason"), pauseReasonName(entry.pauseReason)},
        {QStringLiteral("failure"), entry.failure},
        {QStringLiteral("sizeBytes"), entry.sizeBytes},
        {QStringLiteral("receivedBytes"), missing ? 0 : entry.receivedBytes},
        {QStringLiteral("createdAt"), entry.createdAt},
        {QStringLiteral("updatedAt"), entry.updatedAt},
    };
}

DownloadTitle titleFrom(const QVariantMap &title)
{
    return {
        title.value(QStringLiteral("titleKind")).toString(),
        title.value(QStringLiteral("titleId")).toString(),
        title.value(QStringLiteral("title")).toString(),
    };
}

enum class Delivery { Accepted, Refused, Later };

Delivery deliveryOf(const ApiResponse &response)
{
    if (response.ok) return Delivery::Accepted;
    const int status = response.status;
    const bool later = status < 400 || status >= 500 || status == 401 || status == 408 || status == 409 || status == 429;
    return later ? Delivery::Later : Delivery::Refused;
}

} // namespace

DesktopDownloads::DesktopDownloads(DesktopAuthController *auth, DesktopDownloadsOptions options, QObject *parent)
    : QObject(parent)
    , auth_(auth)
    , options_(std::move(options))
    , device_(auth->dataDirectory())
    , manifest_(QDir(auth->dataDirectory()).filePath(QStringLiteral("downloads.json")),
                defaultFolder(options_.defaultFolder))
    , progress_(manifest_)
    , engine_(manifest_, options_.freeSpace)
{
    if (!options_.reveal) options_.reveal = showInFileManager;
    retry_.setSingleShot(true);
    retry_.setInterval(options_.retryInterval);
    connect(&retry_, &QTimer::timeout, this, &DesktopDownloads::sync);
    connect(&engine_, &TransferEngine::changed, this, &DesktopDownloads::handleChanged);
    connect(&engine_, &TransferEngine::progressed, this, &DesktopDownloads::handleProgress);
    connect(auth_, &DesktopAuthController::authenticatedChanged, this, &DesktopDownloads::resetForSession);
    resetForSession();
}

QVariantMap DesktopDownloads::account() const
{
    return shown_ ? accountMap(*shown_) : QVariantMap();
}

QVariantList DesktopDownloads::accounts() const
{
    QVariantList maps;
    for (const Account &account : knownAccounts_) maps.append(accountMap(account));
    return maps;
}

void DesktopDownloads::selectAccount(const QString &serverOrigin, const QString &userId)
{
    selected_ = baander::downloads::makeAccount(QUrl(serverOrigin), userId);
    refresh();
}

QVariantMap DesktopDownloads::download(const QString &downloadId) const
{
    for (const QVariant &row : downloads_) {
        const QVariantMap entry = row.toMap();
        if (entry.value(QStringLiteral("downloadId")) == downloadId) return entry;
    }
    return {};
}

QString DesktopDownloads::deviceName() const
{
    const QString host = QSysInfo::machineHostName();
    return host.isEmpty() ? QStringLiteral("Bånder") : QStringLiteral("Bånder on %1").arg(host);
}

QVariantMap DesktopDownloads::deviceCapabilities() const
{
    return options_.deviceCapabilities ? options_.deviceCapabilities() : QVariantMap();
}

void DesktopDownloads::rememberTitle(const QString &downloadId, const QVariantMap &title)
{
    if (const auto account = signedInAccount()) manifest_.putTitle(*account, downloadId, titleFrom(title));
}

QVariantMap DesktopDownloads::titleOf(const QString &downloadId) const
{
    const auto title = shown_ ? manifest_.title(*shown_, downloadId) : std::nullopt;
    if (!title) return {};
    return {
        {QStringLiteral("titleKind"), title->kind},
        {QStringLiteral("titleId"), title->id},
        {QStringLiteral("title"), title->name},
    };
}

bool DesktopDownloads::startTransfer(const QVariantMap &download, const QVariantMap &title)
{
    const auto account = signedInAccount();
    if (!account) return fail(QStringLiteral("Sign in to fetch this download."));
    const QString downloadId = download.value(QStringLiteral("id")).toString();
    const DownloadTitle named = title.isEmpty() ? manifest_.title(*account, downloadId).value_or(DownloadTitle())
                                                : titleFrom(title);
    const TransferRequest request{
        .downloadId = downloadId,
        .videoPublicId = download.value(QStringLiteral("video")).toString(),
        .titleKind = named.kind,
        .titleId = named.id,
        .title = named.name,
        .url = QUrl(download.value(QStringLiteral("transferUrl")).toString()),
        .sha256 = download.value(QStringLiteral("sha256")).toString(),
        .original = download.value(QStringLiteral("selection")).toMap().value(QStringLiteral("original")).toBool(),
        .sizeBytes = download.value(QStringLiteral("fileBytes")).toLongLong(),
    };
    QString error;
    return engine_.start(*account, request, &error) || fail(error);
}

void DesktopDownloads::pause(const QString &downloadId)
{
    if (shown_) engine_.pause(*shown_, downloadId);
}

bool DesktopDownloads::resume(const QString &downloadId)
{
    return (shown_ && engine_.resume(*shown_, downloadId))
        || fail(QStringLiteral("This download can no longer be resumed."));
}

bool DesktopDownloads::remove(const QString &downloadId)
{
    return (shown_ && engine_.remove(*shown_, downloadId))
        || fail(QStringLiteral("Could not delete the file from the downloads folder."));
}

bool DesktopDownloads::reveal(const QString &downloadId)
{
    refresh();
    const QVariantMap entry = download(downloadId);
    if (entry.value(QStringLiteral("status")) != QStringLiteral("ready")) {
        return fail(QStringLiteral("The file is no longer in its folder."));
    }
    options_.reveal(entry.value(QStringLiteral("path")).toString());
    return true;
}

bool DesktopDownloads::setFolder(const QUrl &folder)
{
    if (!folder.isLocalFile()) return fail(QStringLiteral("Choose a folder on this computer."));
    const QString path = QDir::cleanPath(folder.toLocalFile());
    // Only a written file shows that a read-only mount or a sandbox lets the client store here.
    QTemporaryFile probe(QDir(path).filePath(QStringLiteral(".baander-XXXXXX")));
    if (!QDir().mkpath(path) || !probe.open()) {
        return fail(QStringLiteral("Bånder cannot store files in %1. Choose another folder.").arg(path));
    }
    if (!manifest_.setFolder(path)) return fail(QStringLiteral("Could not save the downloads folder."));
    emit folderChanged();
    updateStorage();
    return true;
}

void DesktopDownloads::refresh()
{
    const auto shown = accountToShow();
    const bool online = shown && shown == signedInAccount();
    QVariantList rows;
    if (shown) {
        for (const DownloadEntry &entry : manifest_.entries(*shown)) rows.append(entryMap(entry));
    }
    // Every value is current before the first signal, because a handler may read any of them.
    const bool accountDiffers = std::exchange(shown_, shown) != shown;
    const bool onlineDiffers = std::exchange(online_, online) != online;
    const QList<Account> known = manifest_.accounts();
    const bool accountsDiffer = std::exchange(knownAccounts_, known) != known;
    const bool rowsDiffer = std::exchange(downloads_, rows) != rows;
    if (accountDiffers || onlineDiffers) emit accountChanged();
    if (accountsDiffer) emit accountsChanged();
    if (rowsDiffer) emit downloadsChanged();
    updateStorage();
}

bool DesktopDownloads::reportProgress(const QString &downloadId, double positionSeconds, const QString &action)
{
    const auto owner = manifest_.ownerOf(downloadId);
    if (!owner) return false;
    const DownloadEntry entry = *manifest_.entry(*owner, downloadId);
    const ProgressReport report{entry.videoPublicId, entry.titleKind, entry.titleId,
                                positionSeconds,     action,          QDateTime::currentDateTimeUtc()};
    if (!progress_.enqueue(*owner, report)) return false;
    if (owner == signedInAccount()) sync();
    return true;
}

void DesktopDownloads::sync()
{
    retry_.stop();
    const auto account = signedInAccount();
    if (!account) return;
    for (const DownloadEntry &entry : manifest_.entries(*account)) {
        if (entry.confirmationPending && !confirming_.contains(entry.downloadId)) confirm(*account, entry);
    }
    if (!replaying_) sendNextReport(*account);
}

std::optional<DesktopDownloads::Account> DesktopDownloads::signedInAccount() const
{
    return auth_->isAuthenticated() ? baander::downloads::makeAccount(QUrl(auth_->serverUrl()), auth_->publicId())
                                    : std::nullopt;
}

std::optional<DesktopDownloads::Account> DesktopDownloads::accountToShow() const
{
    if (selected_) return selected_;
    if (const auto signedIn = signedInAccount()) return signedIn;
    const QList<Account> known = manifest_.accounts();
    return known.size() == 1 ? std::optional(known.first()) : std::nullopt;
}

void DesktopDownloads::resetForSession()
{
    ++session_;
    selected_.reset();
    confirming_.clear();
    replaying_ = false;
    refresh();
    sync();
}

void DesktopDownloads::updateStorage()
{
    qint64 total = 0;
    for (const QVariant &row : std::as_const(downloads_)) {
        total += row.toMap().value(QStringLiteral("receivedBytes")).toLongLong();
    }
    const qint64 free = options_.freeSpace(folder()).value_or(-1);
    if (total == totalBytes_ && free == freeBytes_) return;
    totalBytes_ = total;
    freeBytes_ = free;
    emit storageChanged();
}

void DesktopDownloads::handleChanged(const Account &account, const QString &downloadId)
{
    refresh();
    const auto entry = manifest_.entry(account, downloadId);
    if (entry && entry->confirmationPending) sync();
}

void DesktopDownloads::handleProgress(const Account &account, const QString &downloadId, qint64 receivedBytes,
                                      qint64 sizeBytes)
{
    if (account != shown_) return;
    for (QVariant &row : downloads_) {
        QVariantMap entry = row.toMap();
        if (entry.value(QStringLiteral("downloadId")) != downloadId) continue;
        entry.insert(QStringLiteral("receivedBytes"), receivedBytes);
        entry.insert(QStringLiteral("sizeBytes"), sizeBytes);
        row = entry;
    }
    emit transferProgress(downloadId, receivedBytes, sizeBytes);
    updateStorage();
}

void DesktopDownloads::confirm(const Account &account, const DownloadEntry &entry)
{
    confirming_.insert(entry.downloadId);
    const QPointer<DesktopDownloads> self(this);
    auth_->apiClient()->postJson(
        QStringLiteral("/api/downloads/%1/fetched").arg(entry.downloadId),
        {{QStringLiteral("sha256"), entry.sha256}},
        [self, account, confirmed = entry, session = session_](const ApiResponse &response) {
            if (!self) return;
            const bool current = self->session_ == session;
            if (current) self->confirming_.remove(confirmed.downloadId);
            const Delivery delivery = deliveryOf(response);
            if (delivery == Delivery::Later) {
                // 409: the server is preparing the file again, which can take hours; the next sync() asks.
                if (current && response.status != 409) self->deliverLater();
                return;
            }
            auto stored = self->manifest_.entry(account, confirmed.downloadId);
            if (stored && stored->sha256 == confirmed.sha256) {
                stored->confirmationPending = false;
                self->manifest_.put(account, *stored);
            }
            if (delivery == Delivery::Accepted) emit self->fetchConfirmed(confirmed.downloadId);
        });
}

void DesktopDownloads::sendNextReport(const Account &account)
{
    const QList<ProgressReport> pending = progress_.pending(account);
    replaying_ = !pending.isEmpty();
    if (!replaying_) return;
    const QPointer<DesktopDownloads> self(this);
    const ProgressReport report = pending.first();
    auth_->apiClient()->postJson(
        QStringLiteral("/api/activity/videos/%1/progress").arg(report.videoPublicId),
        {
            {QStringLiteral("titleKind"), report.titleKind},
            {QStringLiteral("titleId"), report.titleId},
            {QStringLiteral("positionSeconds"), report.positionSeconds},
            {QStringLiteral("action"), report.action},
            {QStringLiteral("reportedAt"), report.reportedAt.toString(Qt::ISODateWithMs)},
        },
        [self, account, report, session = session_](const ApiResponse &response) {
            if (!self) return;
            const Delivery delivery = deliveryOf(response);
            if (delivery != Delivery::Later) {
                self->progress_.settle(account, report);
                self->refresh();
            }
            if (delivery == Delivery::Refused) emit self->progressDropped(report.videoPublicId);
            if (self->session_ != session) return;
            if (delivery != Delivery::Later) return self->sendNextReport(account);
            self->replaying_ = false;
            self->deliverLater();
        });
}

void DesktopDownloads::deliverLater()
{
    if (!retry_.isActive()) retry_.start();
}

bool DesktopDownloads::fail(const QString &message)
{
    emit actionFailed(message);
    return false;
}

} // namespace baander::desktop
