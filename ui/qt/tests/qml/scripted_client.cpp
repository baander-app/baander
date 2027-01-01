#include "scripted_client.h"

#include "scripted_downloads.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "desktop/client_script.h"
#include "baander/client/app/download_names.h"
#include "baander/client/app/server_names.h"
#include "baander/client/auth/session_store.h"

#include <QFile>
#include <QMimeDatabase>
#include <QQmlEngine>
#include <QUrlQuery>

namespace baander::desktop::test {

using namespace Qt::StringLiterals;

struct ScriptedClient::Call
{
    client::HttpRequest request;
    client::HttpHandlers handlers;
    bool ended = false;

    void answer(int status, const client::Json &body, const client::HttpHeaders &headers = {})
    {
        if (ended) return;
        // The first handler may cancel the call.
        const client::HttpHandlers to = handlers;
        client::HttpHead head{.status = status, .headers = headers};
        head.headers.emplace_back("Content-Type", "application/json");
        to.head(head);
        if (!std::exchange(ended, true)) to.done({.error = client::HttpError::None, .detail = {}, .body = body.dump()});
    }
    void give(const QString &path)
    {
        QFile file(path);
        if (!file.open(QIODevice::ReadOnly)) return fail("The test has no file " + core::toCore(path) + ".");
        if (std::exchange(ended, true)) return;
        const client::HttpHandlers to = handlers;
        to.head({.status = 200, .headers = {{"Content-Type", core::toCore(QMimeDatabase().mimeTypeForFile(path).name())}}});
        to.done({.error = client::HttpError::None, .detail = {}, .body = file.readAll().toStdString()});
    }
    void giveText(std::string text)
    {
        if (std::exchange(ended, true)) return;
        const client::HttpHandlers to = handlers;
        to.head({.status = 200, .headers = {{"Content-Type", "text/plain"}}});
        to.done({.error = client::HttpError::None, .detail = {}, .body = std::move(text)});
    }
    void fail(const std::string &detail)
    {
        if (!std::exchange(ended, true)) client::HttpHandlers(handlers).done({.error = client::HttpError::Unreachable, .detail = detail, .body = {}});
    }
};

struct ScriptedClient::Connection
{
    client::WebSocketHandlers handlers;
    std::function<void()> subscribed;
    bool ended = false;
};

namespace {

/** Takes the answer that the test's server gives to a callback. */
class Answer : public QObject
{
    Q_OBJECT

public:
    explicit Answer(std::function<void(const client::Json &)> take) : take_(std::move(take)) {}

    Q_INVOKABLE void give(const QJSValue &response)
    {
        QJSEngine *engine = qjsEngine(this);
        const QJSValue json = engine->globalObject().property(u"JSON"_s).property(u"stringify"_s).call({response});
        if (auto take = std::exchange(take_, nullptr)) take(client::Json::parse(core::toCore(json.toString())).value_or(client::Json()));
    }

private:
    std::function<void(const client::Json &)> take_;
};

QPointer<ScriptedClient> latestClient;

client::Json queryOf(const client::Url &url)
{
    client::Json query = client::Json::object();
    for (const auto &[name, value] : QUrlQuery(core::urlToQt(url)).queryItems(QUrl::FullyDecoded)) {
        bool isNumber = false;
        const qint64 number = value.toLongLong(&isNumber);
        client::Json given = core::toCore(value);
        if (isNumber && QString::number(number) == value) given = number;
        else if (value == u"true" || value == u"false") given = value == u"true";
        const std::string key = core::toCore(name);
        if (key.ends_with("[]") && !query.contains(key)) query.set(key, client::Json::array());
        if (query[key].isArray()) query.member(key).append(std::move(given));
        else query.set(key, std::move(given));
    }
    return query;
}

} // namespace

ScriptedClient::ScriptedClient(QObject *parent)
    : ClientNames(parent)
    , families_{u"playlists"_s, u"activity"_s, u"marks"_s, u"notifications"_s, u"catalog"_s, u"libraries"_s, u"preferences"_s, u"admin-runtime"_s,
                u"admin-jobs"_s, u"admin-metadata"_s, u"admin-media"_s, u"admin-security"_s, u"admin-users"_s, u"admin-alerts"_s,
                u"admin-settings"_s, u"radio"_s, u"account"_s, u"devices"_s}
    , session_(core::appLoop(), *this, *this, storage_, keyStorage_, log_)
    , socket_(core::appLoop(), session_.api(), *this)
    , live_(core::appLoop(), session_.api(), socket_)
    , party_(core::appLoop())
{
    health_.setInterval(5000);
    connect(&health_, &QTimer::timeout, this, [this] { tell("live.health", {}); });
    client::addServerNames(registry_, core::appLoop(), session_, live_, storage_, log_, &party_);
    scope_.connect(live_.stateChanged, [this] { emit currentChanged(); });
    const client::Url address = *client::Url::parse("https://music.baander.app");
    const auto key = keys_.create("key");
    const auto stored = client::SessionStore(storage_).save({
        .key = {.id = "key", .store = "file"},
        .tokens = {.accessToken = "access", .refreshToken = {}, .expiresAt = {}, .scope = {}},
        .profile = accountData(),
        .nonce = {},
        .server = address.origin(),
    });
    Q_ASSERT(key && stored);
    session_.start(address);
    live_.start();
    latestClient = this;
}

ScriptedClient *ScriptedClient::latest()
{
    return latestClient;
}

ScriptedClient::~ScriptedClient()
{
    emit ending();
    // The names go before the session that they ask.
    registry_ = client::Registry();
    party_.detach();
}

void ScriptedClient::setServer(const QJSValue &server)
{
    server_ = server;
    emit serverChanged();
}

void ScriptedClient::setDownloads(const QJSValue &downloads)
{
    downloadService_ = downloads;
    // The names before go with the files that they ask.
    const auto before = std::exchange(downloads_, std::make_unique<ScriptedDownloads>(downloads));
    client::addDownloadNames(registry_, core::appLoop(), session_.api(), live_, *downloads_, downloads_->device());
    emit downloadsChanged();
}

void ScriptedClient::setFamilies(const QStringList &families)
{
    families_ = families;
    emit familiesChanged();
}

void ScriptedClient::setAccount(const QVariantMap &account)
{
    account_ = account;
    session_.refreshProfileSilently([](bool) {});
    emit accountChanged();
}

client::Json ScriptedClient::accountData() const
{
    client::Json account = client::Json::object({
        {"publicId", "user_anna"}, {"name", "Anna"}, {"email", "anna@baander.app"}, {"emailVerifiedAt", "2026-01-02T03:04:05Z"},
        {"roles", client::Json::array({"ROLE_ADMIN"})}, {"hasPassword", true}, {"totpEnabled", false},
    });
    for (const auto &[name, value] : parametersToCore(account_).members()) account.set(name, value);
    return account;
}

void ScriptedClient::change(const QStringList &families)
{
    tell("live.changed", families);
}

void ScriptedClient::provide(const QString &name, const QJSValue &function)
{
    registry_.addOperation(core::toCore(name), [this, function](const client::NamedCall &call, const client::Registry::Report &report) {
        const client::Json value = parametersToCore(function.call({scriptOf(this, call.parameters)}).toVariant().toMap());
        const auto refusal = value["refusal"].maybeString();
        if (refusal) report(std::unexpected(client::failure(value["code"].string("refused"), *refusal)));
        else report(client::NamedReply{.value = value});
        return client::Connection();
    });
}

void ScriptedClient::provideState(const QString &name, const QVariantMap &value)
{
    std::unique_ptr<State> &state = states_[name];
    const bool isNew = !state;
    if (isNew) state = std::make_unique<State>();
    state->value = parametersToCore(value);
    if (isNew) registry_.addState(core::toCore(name), core::appLoop(), [state = state.get()] { return state->value; }, state->changed);
    else state->changed();
}

void ScriptedClient::followParty()
{
    party_.attach(session_.api(), session_.account().id, socket_);
}

void ScriptedClient::tellParty(const QVariantMap &message)
{
    const auto connection = connection_;
    if (connection && !connection->ended) std::function(connection->handlers.received)(parametersToCore(message).dump());
}

std::unique_ptr<client::HttpCall> ScriptedClient::start(client::HttpRequest request, client::HttpHandlers handlers)
{
    struct Handle final : client::HttpCall
    {
        explicit Handle(std::shared_ptr<Call> started) : call(std::move(started)) {}
        ~Handle() override { call->ended = true; }
        void receive(client::HttpBody) override {}
        std::shared_ptr<Call> call;
    };
    auto call = std::make_shared<Call>(std::move(request), std::move(handlers));
    core::appLoop().post([self = QPointer(this), call] {
        if (self) self->ask(call);
    });
    return std::make_unique<Handle>(call);
}

void ScriptedClient::ask(const std::shared_ptr<Call> &call)
{
    if (call->ended) return;
    const std::string path(call->request.url.path());
    if (!connects_ && (path == "/api/ws/tickets" || path == "/api/live/recovery")) return call->fail("The test has no live session.");
    if (path == "/api/ws/tickets") {
        return call->answer(201, client::Json::object({{"data", client::Json::object({
            {"ticket", std::string(64, 'a')}, {"expiresAt", "2100-01-01T00:00:00+00:00"}})}}));
    }
    if (path == "/api/auth/me" && call->request.method == "GET") {
        ++accountReads_;
        emit accountReadsChanged();
        return call->answer(200, client::Json::object({{"data", accountData()}}));
    }
    QQmlEngine *engine = qmlEngine(this);
    if (engine == nullptr || !server_.isObject()) return call->fail("The test has no server.");

    auto *answer = new Answer([call](const client::Json &response) {
        const auto status = static_cast<int>(response["status"].integer(response["ok"].boolean() ? 200 : 0));
        if (status == 0) return call->fail(response["error"].string());
        if (const auto file = response["file"].maybeString()) return call->give(QUrl(core::toQt(*file)).toLocalFile());
        if (const auto text = response["text"].maybeString()) return call->giveText(*text);
        if (response["ok"].boolean() || !response["data"].isNull()) return call->answer(status, response["data"]);
        client::HttpHeaders headers;
        if (response["retryAfterSeconds"].integer() > 0) headers.emplace_back("Retry-After", std::to_string(response["retryAfterSeconds"].integer()));
        call->answer(status, client::Json::object({{"error", client::Json::object({
            {"message", response["error"].string()}, {"code", response["errorCode"].string()},
            {"details", client::Json::object({{"reason", response["errorReason"].string()}})}})}}), headers);
    });
    const QJSValue callback = engine->newQObject(answer).property(u"give"_s);
    const client::Json query = queryOf(call->request.url);
    const QJSValue parameters = scriptOf(this, query);
    const bool isFile = client::headerValue(call->request.headers, "Content-Type") == "application/octet-stream";
    const QJSValue body = scriptOf(this, isFile ? client::Json::object({{"text", call->request.body}})
                                                : client::Json::parse(call->request.body).value_or(client::Json::object()));
    const QString address = core::toQt(path);
    const QString method = core::toQt(call->request.method);

    const auto send = [this, call](const QString &function, const QJSValueList &arguments) {
        const QJSValue returned = server_.property(function).callWithInstance(server_, arguments);
        if (returned.isError()) call->fail(core::toCore(returned.toString()));
    };
    if (server_.hasProperty(u"request"_s)) return send(u"request"_s, {method, address, body, parameters, callback});
    const QString function = method == u"DELETE" ? u"remove"_s : method.toLower();
    const bool withQuery = !query.empty() && server_.hasProperty(function + u"WithQuery"_s);
    QJSValueList arguments{address};
    if (method != u"GET") arguments.append(body);
    if (withQuery) arguments.append(parameters);
    arguments.append(callback);
    send(withQuery ? function + u"WithQuery"_s : function, arguments);
}

std::unique_ptr<client::WebSocketConnection> ScriptedClient::open(client::WebSocketRequest, client::WebSocketHandlers handlers)
{
    struct Handle final : client::WebSocketConnection
    {
        explicit Handle(std::shared_ptr<Connection> opened) : connection(std::move(opened)) {}
        ~Handle() override { connection->ended = true; }
        bool send(std::string_view text) override
        {
            if (text.find("live.subscribe") != std::string_view::npos) core::appLoop().post(connection->subscribed);
            return true;
        }
        std::shared_ptr<Connection> connection;
    };
    connection_ = std::make_shared<Connection>(Connection{.handlers = std::move(handlers), .subscribed = {}});
    connection_->subscribed = [self = QPointer(this)] {
        if (!self) return;
        self->tell("live.ready", self->families_);
        self->health_.start();
    };
    core::appLoop().post([connection = connection_] {
        if (!connection->ended) std::function(connection->handlers.opened)();
    });
    return std::make_unique<Handle>(connection_);
}

void ScriptedClient::tell(const char *type, const QStringList &families)
{
    const auto connection = connection_;
    if (!connection || connection->ended) return;
    client::Json names = client::Json::array();
    for (const QString &family : families) names.append(core::toCore(family));
    std::function(connection->handlers.received)(client::Json::object({
        {"type", type}, {"version", 1}, {"subscriptionId", std::string(32, 'a')}, {"authorizationGeneration", "1"},
        {"families", std::move(names)}, {"authorizationFingerprint", "bbbbbbbbbbbbbbbb"},
        {"health", client::Json::object({{"state", "current"}, {"oldestPendingAgeMs", 0}})},
    }).dump());
}

} // namespace baander::desktop::test

#include "scripted_client.moc"
