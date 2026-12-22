#include "downloads/download_manifest.h"

#include "core/secure_file.h"

#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>

#include <algorithm>
#include <utility>

namespace baander::downloads {

namespace {

constexpr int kVersion = 1;

QString timeText(const QDateTime &time)
{
    return time.toUTC().toString(Qt::ISODateWithMs);
}

QDateTime timeFrom(const QJsonValue &value)
{
    return QDateTime::fromString(value.toString(), Qt::ISODateWithMs).toUTC();
}

std::optional<DownloadStatus> statusFrom(const QString &name)
{
    for (const auto status : {DownloadStatus::Transferring, DownloadStatus::Paused, DownloadStatus::Ready,
                              DownloadStatus::Failed}) {
        if (statusName(status) == name) return status;
    }
    return std::nullopt;
}

PauseReason pauseReasonFrom(const QString &name)
{
    for (const auto reason : {PauseReason::User, PauseReason::LowSpace, PauseReason::Interrupted}) {
        if (pauseReasonName(reason) == name) return reason;
    }
    return PauseReason::None;
}

QJsonObject toJson(const DownloadEntry &entry)
{
    return {
        {QStringLiteral("downloadId"), entry.downloadId},
        {QStringLiteral("videoPublicId"), entry.videoPublicId},
        {QStringLiteral("titleKind"), entry.titleKind},
        {QStringLiteral("titleId"), entry.titleId},
        {QStringLiteral("title"), entry.title},
        {QStringLiteral("folder"), entry.folder},
        {QStringLiteral("fileName"), entry.fileName},
        {QStringLiteral("url"), entry.url.toString(QUrl::FullyEncoded)},
        {QStringLiteral("original"), entry.original},
        {QStringLiteral("sha256"), entry.sha256},
        {QStringLiteral("status"), statusName(entry.status)},
        {QStringLiteral("pauseReason"), pauseReasonName(entry.pauseReason)},
        {QStringLiteral("failure"), entry.failure},
        {QStringLiteral("sizeBytes"), entry.sizeBytes},
        {QStringLiteral("receivedBytes"), entry.receivedBytes},
        {QStringLiteral("etag"), QString::fromLatin1(entry.etag)},
        {QStringLiteral("confirmationPending"), entry.confirmationPending},
        {QStringLiteral("createdAt"), timeText(entry.createdAt)},
        {QStringLiteral("updatedAt"), timeText(entry.updatedAt)},
    };
}

std::optional<DownloadEntry> entryFrom(const QJsonObject &json)
{
    const auto text = [&json](QLatin1StringView key) { return json.value(key).toString(); };
    const auto status = statusFrom(text(QLatin1StringView("status")));
    DownloadEntry entry;
    entry.downloadId = text(QLatin1StringView("downloadId"));
    entry.folder = text(QLatin1StringView("folder"));
    entry.fileName = text(QLatin1StringView("fileName"));
    if (!status || !isValidId(entry.downloadId) || entry.folder.isEmpty() || entry.fileName.isEmpty()) {
        return std::nullopt;
    }
    entry.videoPublicId = text(QLatin1StringView("videoPublicId"));
    entry.titleKind = text(QLatin1StringView("titleKind"));
    entry.titleId = text(QLatin1StringView("titleId"));
    entry.title = text(QLatin1StringView("title"));
    entry.url = QUrl(text(QLatin1StringView("url")));
    entry.original = json.value(QLatin1StringView("original")).toBool();
    entry.sha256 = text(QLatin1StringView("sha256"));
    entry.status = *status;
    entry.pauseReason = pauseReasonFrom(text(QLatin1StringView("pauseReason")));
    entry.failure = text(QLatin1StringView("failure"));
    entry.sizeBytes = json.value(QLatin1StringView("sizeBytes")).toInteger();
    entry.receivedBytes = json.value(QLatin1StringView("receivedBytes")).toInteger();
    entry.etag = text(QLatin1StringView("etag")).toLatin1();
    entry.confirmationPending = json.value(QLatin1StringView("confirmationPending")).toBool();
    entry.createdAt = timeFrom(json.value(QLatin1StringView("createdAt")));
    entry.updatedAt = timeFrom(json.value(QLatin1StringView("updatedAt")));
    if (entry.status == DownloadStatus::Transferring) {
        entry.status = DownloadStatus::Paused;
        entry.pauseReason = PauseReason::Interrupted;
        entry.receivedBytes = QFileInfo(entry.partPath()).size();
    }
    return entry;
}

QJsonObject toJson(const ProgressReport &report)
{
    return {
        {QStringLiteral("videoPublicId"), report.videoPublicId},
        {QStringLiteral("titleKind"), report.titleKind},
        {QStringLiteral("titleId"), report.titleId},
        {QStringLiteral("positionSeconds"), report.positionSeconds},
        {QStringLiteral("action"), report.action},
        {QStringLiteral("reportedAt"), timeText(report.reportedAt)},
    };
}

std::optional<ProgressReport> reportFrom(const QJsonObject &json)
{
    ProgressReport report{
        json.value(QLatin1StringView("videoPublicId")).toString(),
        json.value(QLatin1StringView("titleKind")).toString(),
        json.value(QLatin1StringView("titleId")).toString(),
        json.value(QLatin1StringView("positionSeconds")).toDouble(),
        json.value(QLatin1StringView("action")).toString(),
        timeFrom(json.value(QLatin1StringView("reportedAt"))),
    };
    if (!isValidId(report.videoPublicId) || !report.reportedAt.isValid()) return std::nullopt;
    return report;
}

QJsonObject toJson(const DownloadTitle &title)
{
    return {
        {QStringLiteral("titleKind"), title.kind},
        {QStringLiteral("titleId"), title.id},
        {QStringLiteral("title"), title.name},
    };
}

QHash<QString, DownloadTitle> titlesFrom(const QJsonObject &json)
{
    QHash<QString, DownloadTitle> titles;
    for (auto it = json.begin(); it != json.end(); ++it) {
        const QJsonObject title = it.value().toObject();
        titles.insert(it.key(), {
            title.value(QLatin1StringView("titleKind")).toString(),
            title.value(QLatin1StringView("titleId")).toString(),
            title.value(QLatin1StringView("title")).toString(),
        });
    }
    return titles;
}

/** Appends every readable item and says whether all of them were. */
template <typename Item>
bool readAll(const QJsonValue &array, std::optional<Item> (*parse)(const QJsonObject &), QList<Item> &items)
{
    bool complete = array.isArray();
    for (const QJsonValue &value : array.toArray()) {
        if (auto item = parse(value.toObject())) items.append(*std::move(item));
        else complete = false;
    }
    return complete;
}

template <typename Item>
QJsonArray writeAll(const QList<Item> &items)
{
    QJsonArray array;
    for (const Item &item : items) array.append(toJson(item));
    return array;
}

} // namespace

QString statusName(DownloadStatus status)
{
    switch (status) {
    case DownloadStatus::Transferring: return QStringLiteral("transferring");
    case DownloadStatus::Paused: return QStringLiteral("paused");
    case DownloadStatus::Ready: return QStringLiteral("ready");
    case DownloadStatus::Failed: return QStringLiteral("failed");
    }
    std::unreachable();
}

QString pauseReasonName(PauseReason reason)
{
    switch (reason) {
    case PauseReason::None: return {};
    case PauseReason::User: return QStringLiteral("user");
    case PauseReason::LowSpace: return QStringLiteral("low_space");
    case PauseReason::Interrupted: return QStringLiteral("interrupted");
    }
    std::unreachable();
}

QString DownloadEntry::path() const
{
    return QDir(folder).filePath(fileName);
}

QString DownloadEntry::partPath() const
{
    return path() + QStringLiteral(".part");
}

DownloadManifest::DownloadManifest(QString storePath, QString defaultFolder)
    : storePath_(std::move(storePath))
    , defaultFolder_(std::move(defaultFolder))
{
    load();
}

QString DownloadManifest::folder() const
{
    return folder_.isEmpty() ? defaultFolder_ : folder_;
}

bool DownloadManifest::setFolder(const QString &folder, QString *error)
{
    const QString previous = std::exchange(folder_, folder);
    if (save(error)) return true;
    folder_ = previous;
    return false;
}

QList<DownloadEntry> DownloadManifest::entries(const Account &account) const
{
    const AccountState *found = find(account);
    return found == nullptr ? QList<DownloadEntry>() : found->entries;
}

std::optional<DownloadEntry> DownloadManifest::entry(const Account &account, const QString &downloadId) const
{
    const QList<DownloadEntry> all = entries(account);
    const auto found = std::ranges::find(all, downloadId, &DownloadEntry::downloadId);
    return found == all.end() ? std::nullopt : std::optional(*found);
}

std::optional<Account> DownloadManifest::ownerOf(const QString &downloadId) const
{
    const auto owner = std::ranges::find_if(accounts_, [&downloadId](const AccountState &state) {
        return std::ranges::contains(state.entries, downloadId, &DownloadEntry::downloadId);
    });
    return owner == accounts_.end() ? std::nullopt : std::optional(owner->account);
}

bool DownloadManifest::put(const Account &account, const DownloadEntry &entry, QString *error)
{
    update(account, entry);
    return save(error);
}

void DownloadManifest::update(const Account &account, const DownloadEntry &entry)
{
    QList<DownloadEntry> &all = state(account).entries;
    const auto found = std::ranges::find(all, entry.downloadId, &DownloadEntry::downloadId);
    if (found == all.end()) all.append(entry);
    else *found = entry;
}

bool DownloadManifest::remove(const Account &account, const QString &downloadId, QString *error)
{
    state(account).entries.removeIf([&downloadId](const DownloadEntry &entry) { return entry.downloadId == downloadId; });
    return save(error);
}

std::optional<DownloadTitle> DownloadManifest::title(const Account &account, const QString &downloadId) const
{
    const AccountState *found = find(account);
    if (found == nullptr || !found->titles.contains(downloadId)) return std::nullopt;
    return found->titles.value(downloadId);
}

bool DownloadManifest::putTitle(const Account &account, const QString &downloadId, const DownloadTitle &title, QString *error)
{
    state(account).titles.insert(downloadId, title);
    return save(error);
}

QList<ProgressReport> DownloadManifest::progress(const Account &account) const
{
    const AccountState *found = find(account);
    return found == nullptr ? QList<ProgressReport>() : found->progress;
}

bool DownloadManifest::putProgress(const Account &account, const ProgressReport &report, QString *error)
{
    QList<ProgressReport> &all = state(account).progress;
    const auto found = std::ranges::find(all, report.videoPublicId, &ProgressReport::videoPublicId);
    if (found == all.end()) all.append(report);
    else *found = report;
    return save(error);
}

bool DownloadManifest::removeProgress(const Account &account, const QString &videoPublicId, QString *error)
{
    state(account).progress.removeIf(
        [&videoPublicId](const ProgressReport &report) { return report.videoPublicId == videoPublicId; });
    return save(error);
}

QList<Account> DownloadManifest::accounts() const
{
    QList<Account> found;
    for (const AccountState &state : accounts_) {
        if (!state.entries.isEmpty() || !state.progress.isEmpty()) found.append(state.account);
    }
    return found;
}

QSet<QString> DownloadManifest::usedPaths() const
{
    QSet<QString> paths;
    for (const AccountState &state : accounts_) {
        for (const DownloadEntry &entry : state.entries) paths.insert(entry.path().toCaseFolded());
    }
    return paths;
}

const DownloadManifest::AccountState *DownloadManifest::find(const Account &account) const
{
    const auto found = std::ranges::find(accounts_, account, &AccountState::account);
    return found == accounts_.end() ? nullptr : &*found;
}

DownloadManifest::AccountState &DownloadManifest::state(const Account &account)
{
    const auto found = std::ranges::find(accounts_, account, &AccountState::account);
    return found == accounts_.end() ? accounts_.emplaceBack(account) : *found;
}

void DownloadManifest::load()
{
    if (!QFileInfo::exists(storePath_)) return;
    QString error;
    const auto contents = baander::core::readPrivateFile(storePath_, &error);
    if (contents && read(*contents)) return;
    const QString aside = QStringLiteral("%1.damaged-%2")
                              .arg(storePath_, QDateTime::currentDateTimeUtc().toString(QStringLiteral("yyyyMMddHHmmsszzz")));
    const bool moved = QFile::rename(storePath_, aside);
    qWarning("The downloads list %s could not be read in full. %s %s", qPrintable(storePath_),
             moved ? qPrintable(QStringLiteral("It is kept as %1.").arg(aside)) : "It could not be set aside.",
             qPrintable(error));
}

bool DownloadManifest::read(const QByteArray &contents)
{
    const QJsonObject root = QJsonDocument::fromJson(contents).object();
    if (root.value(QLatin1StringView("version")).toInt() != kVersion) return false;
    folder_ = root.value(QLatin1StringView("folder")).toString();
    const QJsonValue stored = root.value(QLatin1StringView("accounts"));
    bool complete = stored.isArray();
    for (const QJsonValue &value : stored.toArray()) {
        const QJsonObject json = value.toObject();
        const auto account = makeAccount(QUrl(json.value(QLatin1StringView("serverOrigin")).toString()),
                                         json.value(QLatin1StringView("userId")).toString());
        if (!account) {
            complete = false;
            continue;
        }
        AccountState &target = state(*account);
        const bool entriesRead = readAll(json.value(QLatin1StringView("downloads")), entryFrom, target.entries);
        const bool progressRead = readAll(json.value(QLatin1StringView("progress")), reportFrom, target.progress);
        target.titles = titlesFrom(json.value(QLatin1StringView("titles")).toObject());
        complete = complete && entriesRead && progressRead;
    }
    return complete;
}

bool DownloadManifest::save(QString *error) const
{
    QJsonArray stored;
    for (const AccountState &state : accounts_) {
        if (state.entries.isEmpty() && state.progress.isEmpty() && state.titles.isEmpty()) continue;
        QJsonObject titles;
        for (auto it = state.titles.cbegin(); it != state.titles.cend(); ++it) titles.insert(it.key(), toJson(it.value()));
        stored.append(QJsonObject{
            {QStringLiteral("serverOrigin"), state.account.serverOrigin},
            {QStringLiteral("userId"), state.account.userId},
            {QStringLiteral("downloads"), writeAll(state.entries)},
            {QStringLiteral("progress"), writeAll(state.progress)},
            {QStringLiteral("titles"), titles},
        });
    }
    const QJsonObject root{
        {QStringLiteral("version"), kVersion},
        {QStringLiteral("folder"), folder_},
        {QStringLiteral("accounts"), stored},
    };
    return baander::core::writePrivateFile(storePath_, QJsonDocument(root).toJson(), true, error);
}

} // namespace baander::downloads
