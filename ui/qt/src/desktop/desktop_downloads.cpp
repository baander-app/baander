#include "desktop/desktop_downloads.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "desktop/file_manager.h"

#include <QDateTime>
#include <QDir>
#include <QJsonObject>
#include <QStandardPaths>
#include <QSysInfo>
#include <QTimeZone>

#include <utility>

namespace baander::desktop {

using namespace baander::core;

namespace {

QString defaultFolder(const QString &injected)
{
    return injected.isEmpty()
        ? QStandardPaths::writableLocation(QStandardPaths::MoviesLocation) + QStringLiteral("/Baander")
        : injected;
}

QDateTime timeToQt(client::WallTime time)
{
    return QDateTime::fromMSecsSinceEpoch(time.time_since_epoch().count(), QTimeZone::UTC);
}

QVariant accountMap(const client::DownloadAccount &account)
{
    return QVariantMap{
        {QStringLiteral("serverOrigin"), toQt(account.serverOrigin)},
        {QStringLiteral("userId"), toQt(account.userId)},
    };
}

QVariantMap rowMap(const client::DownloadRow &row)
{
    return QVariantMap{
        {QStringLiteral("downloadId"), toQt(row.downloadId)},
        {QStringLiteral("videoPublicId"), toQt(row.videoId)},
        {QStringLiteral("titleKind"), toQt(row.title.kind)},
        {QStringLiteral("titleId"), toQt(row.title.id)},
        {QStringLiteral("title"), toQt(row.title.name)},
        {QStringLiteral("path"), toQt(row.path)},
        {QStringLiteral("fileName"), toQt(row.fileName)},
        {QStringLiteral("folder"), toQt(row.folder)},
        {QStringLiteral("original"), row.original},
        {QStringLiteral("status"), toQt(row.status)},
        {QStringLiteral("pauseReason"), toQt(row.pauseReason)},
        {QStringLiteral("failure"), toQt(row.failure)},
        {QStringLiteral("sizeBytes"), static_cast<qint64>(row.sizeBytes)},
        {QStringLiteral("receivedBytes"), static_cast<qint64>(row.receivedBytes)},
        {QStringLiteral("createdAt"), timeToQt(row.createdAt)},
        {QStringLiteral("updatedAt"), timeToQt(row.updatedAt)},
    };
}

} // namespace

DesktopDownloads::DesktopDownloads(DesktopAuthController *auth, DesktopDownloadsOptions options, QObject *parent)
    : QObject(parent)
    , auth_(auth)
    , options_(std::move(options))
    , device_(auth->dataDirectory())
    , storage_(auth->dataDirectory())
    , files_(options_.freeSpace)
    , core_(appLoop(), auth->apiClient()->coreClient(), http_, storage_, &files_, log_,
            {.defaultFolder = toCore(defaultFolder(options_.defaultFolder)), .retryInterval = options_.retryInterval})
{
    if (!options_.reveal) options_.reveal = showInFileManager;
    scope_.connect(core_.accountChanged, [this] { emit accountChanged(); });
    scope_.connect(core_.accountsChanged, [this] { emit accountsChanged(); });
    scope_.connect(core_.progressDropped, [this](const std::string &videoId) { emit progressDropped(toQt(videoId)); });
    connect(auth_, &DesktopAuthController::authenticatedChanged, this, &DesktopDownloads::followMember);
    // The profile of a stored session can bring the member's id later.
    connect(auth_, &DesktopAuthController::profileChanged, this, [this] {
        if (auth_->isAuthenticated() && auth_->publicId() != member_) followMember();
    });
    if (auth_->isAuthenticated()) followMember();
}

QVariantMap DesktopDownloads::account() const
{
    return core_.shown() ? accountMap(*core_.shown()).toMap() : QVariantMap();
}

QVariantList DesktopDownloads::accounts() const
{
    return listToQt(core_.accounts(), accountMap);
}

void DesktopDownloads::selectAccount(const QString &serverOrigin, const QString &userId)
{
    const auto server = urlToCore(QUrl(serverOrigin));
    core_.show(server ? client::downloadAccount(*server, toCore(userId)) : std::nullopt);
}

QVariantMap DesktopDownloads::download(const QString &downloadId) const
{
    const client::DownloadRow *row = core_.find(toCore(downloadId));
    return row ? rowMap(*row) : QVariantMap();
}

client::DownloadDevice DesktopDownloads::device() const
{
    const QString host = QSysInfo::machineHostName();
    client::DownloadDevice device{
        .id = toCore(device_.id()),
        .name = toCore(host.isEmpty() ? QStringLiteral("Bånder") : QStringLiteral("Bånder on %1").arg(host)),
        .capabilities = {},
    };
    if (const auto capabilities = options_.deviceCapabilities) {
        device.capabilities = [capabilities] { return jsonToCore(QJsonObject::fromVariantMap(capabilities())); };
    }
    return device;
}

void DesktopDownloads::pause(const QString &downloadId)
{
    core_.pause(toCore(downloadId));
}

bool DesktopDownloads::resume(const QString &downloadId)
{
    return done(core_.resume(toCore(downloadId)));
}

bool DesktopDownloads::reveal(const QString &downloadId)
{
    const auto file = core_.file(toCore(downloadId));
    if (!done(file)) return false;
    options_.reveal(toQt(*file));
    return true;
}

bool DesktopDownloads::setFolder(const QUrl &folder)
{
    return done(core_.setFolder(folder.isLocalFile() ? toCore(QDir::cleanPath(folder.toLocalFile())) : std::string()));
}

void DesktopDownloads::refresh()
{
    core_.refresh();
}

bool DesktopDownloads::reportProgress(const QString &downloadId, double positionSeconds, const QString &action)
{
    return core_.reportProgress(toCore(downloadId), positionSeconds, toCore(action));
}

void DesktopDownloads::sync()
{
    core_.sync();
}

void DesktopDownloads::followMember()
{
    member_ = auth_->isAuthenticated() ? auth_->publicId() : QString();
    core_.setMember(auth_->isAuthenticated() ? std::optional(toCore(member_)) : std::nullopt);
}

template<class Value>
bool DesktopDownloads::done(const std::expected<Value, client::Failure> &result)
{
    if (!result) emit actionFailed(toQt(result.error().message));
    return result.has_value();
}

} // namespace baander::desktop
