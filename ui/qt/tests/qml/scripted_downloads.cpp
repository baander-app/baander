#include "scripted_downloads.h"

#include "core/bridge/convert.h"
#include "desktop/client_script.h"

#include <QJsonValue>
#include <QMetaMethod>
#include <QMetaProperty>

#include <algorithm>

namespace baander::desktop::test {

using namespace Qt::StringLiterals;

namespace {

client::Json jsonOf(const QJSValue &value)
{
    return core::jsonToCore(QJsonValue::fromVariant(value.toVariant()));
}

client::DownloadTitle titleFrom(const client::Json &title)
{
    return {.kind = title["titleKind"].string(), .id = title["titleId"].string(), .name = title["title"].string()};
}

client::DownloadRow rowFrom(const client::Json &entry)
{
    return {
        .downloadId = entry["downloadId"].string(),
        .videoId = entry["videoPublicId"].string(),
        .title = titleFrom(entry),
        .folder = entry["folder"].string(),
        .fileName = entry["fileName"].string(),
        .path = entry["path"].string(),
        .original = entry["original"].boolean(),
        .status = entry["status"].string(),
        .pauseReason = entry["pauseReason"].string(),
        .failure = entry["failure"].string(),
        .sizeBytes = entry["sizeBytes"].integer(),
        .receivedBytes = entry["receivedBytes"].integer(),
        .positionSeconds = entry["positionSeconds"].number(),
        .createdAt = client::parseIsoTime(entry["createdAt"].string()).value_or(client::WallTime()),
        .updatedAt = client::parseIsoTime(entry["updatedAt"].string()).value_or(client::WallTime()),
    };
}

} // namespace

ScriptedDownloads::ScriptedDownloads(const QJSValue &service) : service_(service)
{
    readRows();
    const QObject *object = service.toQObject();
    if (object == nullptr) return;
    const auto follow = [this, object](const QMetaMethod &signal, const char *slot) {
        if (signal.isValid()) connect(object, signal, this, metaObject()->method(metaObject()->indexOfSlot(slot)));
    };
    const QMetaObject *type = object->metaObject();
    const auto followProperty = [&](const char *property, const char *slot) {
        if (const int index = type->indexOfProperty(property); index >= 0) follow(type->property(index).notifySignal(), slot);
    };
    followProperty("online", "tellAccount()");
    followProperty("account", "tellAccount()");
    followProperty("downloads", "readRows()");
    followProperty("folder", "tellFolder()");
    followProperty("totalBytes", "tellStorage()");
    followProperty("freeBytes", "tellStorage()");
    follow(type->method(type->indexOfSignal("transferProgress(QString,double,double)")), "tellProgress(QString,double,double)");
    follow(type->method(type->indexOfSignal("fetchConfirmed(QString)")), "tellConfirmed(QString)");
}

client::DownloadDevice ScriptedDownloads::device() const
{
    return {
        .id = core::toCore(service_.property(u"deviceId"_s).toString()),
        .name = core::toCore(service_.property(u"deviceName"_s).toString()),
        .capabilities = [this] { return jsonOf(call(u"deviceCapabilities"_s)); },
    };
}

QJSValue ScriptedDownloads::call(const QString &function, const QJSValueList &arguments) const
{
    const QJSValue callable = service_.property(function);
    if (!callable.isCallable()) return {};
    QJSValue returned = callable.callWithInstance(service_, arguments);
    if (returned.isError()) qWarning().noquote() << function << returned.toString();
    return returned;
}

std::expected<void, client::Failure> ScriptedDownloads::act(const QString &function, const QJSValueList &arguments)
{
    if (!call(function, arguments).toBool()) return std::unexpected(client::failure("refused", "The test refuses " + core::toCore(function) + '.'));
    return {};
}

void ScriptedDownloads::readRows()
{
    rows_.clear();
    const client::Json entries = jsonOf(service_.property(u"downloads"_s));
    for (const client::Json &entry : entries.items()) rows_.push_back(rowFrom(entry));
    rowsChanged();
}

std::string ScriptedDownloads::folder() const
{
    return core::toCore(service_.property(u"folder"_s).toString());
}

std::int64_t ScriptedDownloads::storedBytes() const
{
    return static_cast<std::int64_t>(service_.property(u"totalBytes"_s).toNumber());
}

std::optional<std::int64_t> ScriptedDownloads::freeBytes() const
{
    const double bytes = service_.property(u"freeBytes"_s).toNumber();
    return bytes >= 0 ? std::optional(static_cast<std::int64_t>(bytes)) : std::nullopt;
}

void ScriptedDownloads::rememberTitle(std::string_view downloadId, client::DownloadTitle title)
{
    const client::Json kept = client::Json::object({{"title", title.name}, {"titleKind", title.kind}, {"titleId", title.id}});
    call(u"rememberTitle"_s, {core::toQt(downloadId), scriptOf(service_.toQObject(), kept)});
}

std::optional<client::DownloadTitle> ScriptedDownloads::titleOf(std::string_view downloadId) const
{
    const client::Json title = jsonOf(call(u"titleOf"_s, {core::toQt(downloadId)}));
    return title["title"].string().empty() ? std::nullopt : std::optional(titleFrom(title));
}

std::expected<void, client::Failure> ScriptedDownloads::start(const client::Json &download, std::optional<client::DownloadTitle>)
{
    return act(u"startTransfer"_s, {scriptOf(service_.toQObject(), download)});
}

std::expected<void, client::Failure> ScriptedDownloads::resume(std::string_view downloadId)
{
    return act(u"resume"_s, {core::toQt(downloadId)});
}

std::expected<void, client::Failure> ScriptedDownloads::remove(std::string_view downloadId)
{
    return act(u"remove"_s, {core::toQt(downloadId)});
}

void ScriptedDownloads::tellProgress(const QString &downloadId, double receivedBytes, double sizeBytes)
{
    const std::string id = core::toCore(downloadId);
    const auto row = std::ranges::find(rows_, id, &client::DownloadRow::downloadId);
    if (row == rows_.end()) return;
    row->receivedBytes = static_cast<std::int64_t>(receivedBytes);
    row->sizeBytes = static_cast<std::int64_t>(sizeBytes);
    progressed(id, row->receivedBytes, row->sizeBytes);
}

void ScriptedDownloads::tellConfirmed(const QString &downloadId)
{
    confirmed(core::toCore(downloadId));
}

} // namespace baander::desktop::test
