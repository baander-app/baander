#include "desktop/client_actions.h"

#include "core/bridge/convert.h"
#include "desktop/client_script.h"

#include "baander/client/api/failure.h"

#include <QFile>
#include <QFileInfo>
#include <QQmlContext>
#include <QQmlEngine>

namespace baander::desktop {

namespace {

/** More than the core lets through, so it is the core that refuses a larger one. */
constexpr qint64 kReadLimit = 10 * 1024 * 1024 + 1;

std::string pictureType(const QString &path)
{
    const QString suffix = QFileInfo(path).suffix().toLower();
    return "image/" + core::toCore(suffix == u"jpg" ? QStringLiteral("jpeg") : suffix);
}

} // namespace

ClientActions::ClientActions(QObject *parent) : QObject(parent) {}

void ClientActions::setClient(QObject *client)
{
    if (client_ == client) return;
    if (client_) disconnect(client_, nullptr, this, nullptr);
    client_ = client;
    if (const auto *names = qobject_cast<ClientNames *>(client)) {
        connect(names, &ClientNames::ending, this, [this] {
            const bool wasBusy = isBusy();
            running_.clear();
            setClient(nullptr);
            if (wasBusy) emit busyChanged();
        });
    }
    emit clientChanged();
}

void ClientActions::componentComplete()
{
    if (client_) return;
    const QQmlContext *context = qmlContext(this);
    if (context != nullptr) setClient(context->contextProperty(QStringLiteral("desktopClient")).value<QObject *>());
}

void ClientActions::call(const QString &name, const QVariantMap &parameters, const QJSValue &callback)
{
    start(name, {.parameters = parametersToCore(parameters)}, callback);
}

void ClientActions::upload(const QString &name, const QVariantMap &parameters, const QUrl &file, const QJSValue &callback)
{
    const QString path = file.isLocalFile() ? file.toLocalFile() : file.toString();
    QFile picture(path);
    if (!picture.open(QIODevice::ReadOnly)) {
        return answer(callback, std::unexpected(client::failure("file_unreadable", "Cannot read the selected image file.")));
    }
    start(name, {.parameters = parametersToCore(parameters), .body = picture.read(kReadLimit).toStdString(), .bodyType = pictureType(path)},
          callback);
}

void ClientActions::uploadFile(const QString &name, const QVariantMap &parameters, const QUrl &file, const QJSValue &callback)
{
    QFile source(file.toLocalFile());
    QByteArray bytes;
    if (source.open(QIODevice::ReadOnly)) bytes = source.read(kReadLimit);
    if (source.error() != QFileDevice::NoError) bytes.clear();
    start(name, {.parameters = parametersToCore(parameters), .body = bytes.toStdString()}, callback);
}

void ClientActions::saveTo(const QString &name, QVariantMap parameters, const QUrl &file, const QJSValue &callback)
{
    parameters.insert(QStringLiteral("path"), file.toLocalFile());
    call(name, parameters, callback);
}

void ClientActions::start(const QString &name, client::NamedCall call, const QJSValue &callback)
{
    const auto *names = qobject_cast<ClientNames *>(client_);
    if (names == nullptr) return answer(callback, std::unexpected(client::failure("no_client", "You are not signed in.")));
    const int id = ++lastCall_;
    const bool wasBusy = isBusy();
    running_.emplace(id, client::Connection());
    client::Connection connection = names->registry().call(core::toCore(name), call, [this, id, callback](const client::NamedOutcome &outcome) {
        // Ends after the answer, whose callback may delete this.
        const auto ended = running_.extract(id);
        const QPointer guard(this);
        if (!isBusy()) emit busyChanged();
        if (guard) answer(callback, outcome);
    });
    const auto running = running_.find(id);
    if (running == running_.end()) return;
    running->second = std::move(connection);
    if (!wasBusy) emit busyChanged();
}

void ClientActions::answer(QJSValue callback, const client::NamedOutcome &outcome)
{
    if (!callback.isCallable()) return;
    client::Json result = client::Json::object({{"ok", outcome.has_value()}, {"value", {}}, {"error", ""}, {"code", ""}, {"status", 0}, {"reason", ""}});
    if (outcome) {
        result.set("value", outcome->value);
    } else {
        const client::Json failure = toJson(outcome.error());
        for (const auto &[name, value] : failure.members()) result.set(name, value);
        result.set("error", core::toCore(failureText(failure)));
    }
    QJSValue given = scriptOf(this, result);
    given.setProperty(QStringLiteral("text"), outcome ? QString::fromStdString(outcome->body) : QString());
    const QJSValue returned = callback.call({given});
    if (returned.isError()) qWarning().noquote() << returned.toString() << returned.property(QStringLiteral("stack")).toString();
}

} // namespace baander::desktop
