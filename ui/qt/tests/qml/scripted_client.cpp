#include "scripted_client.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "desktop/client_script.h"
#include "support/fake_keys.h"

#include "baander/client/app/server_names.h"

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

client::Json queryOf(const client::Url &url)
{
    client::Json query = client::Json::object();
    for (const auto &[name, value] : QUrlQuery(core::urlToQt(url)).queryItems(QUrl::FullyDecoded)) {
        bool isNumber = false;
        const qint64 number = value.toLongLong(&isNumber);
        if (isNumber && QString::number(number) == value) query.set(core::toCore(name), number);
        else if (value == u"true" || value == u"false") query.set(core::toCore(name), value == u"true");
        else query.set(core::toCore(name), core::toCore(value));
    }
    return query;
}

} // namespace

ScriptedClient::ScriptedClient(QObject *parent)
    : ClientNames(parent)
    , families_{u"playlists"_s, u"activity"_s, u"notifications"_s, u"catalog"_s, u"libraries"_s, u"preferences"_s, u"admin-runtime"_s,
                u"admin-jobs"_s, u"admin-metadata"_s, u"admin-media"_s, u"admin-security"_s, u"admin-users"_s, u"admin-alerts"_s,
                u"admin-settings"_s, u"radio"_s}
    , api_(core::appLoop(), *this)
    , socket_(core::appLoop(), api_, *this)
    , live_(core::appLoop(), api_, socket_)
{
    health_.setInterval(5000);
    connect(&health_, &QTimer::timeout, this, [this] { tell("live.health", {}); });
    api_.setServer(*client::Url::parse("https://music.baander.app"));
    api_.setKey(std::make_shared<client::test::FakeKey>());
    api_.setTokens({.accessToken = "access", .refreshToken = {}, .expiresAt = {}, .scope = {}});
    client::addServerNames(registry_, core::appLoop(), api_, live_);
    scope_.connect(live_.stateChanged, [this] { emit currentChanged(); });
    live_.start();
}

ScriptedClient::~ScriptedClient()
{
    emit ending();
}

void ScriptedClient::setServer(const QJSValue &server)
{
    server_ = server;
    emit serverChanged();
}

void ScriptedClient::setFamilies(const QStringList &families)
{
    families_ = families;
    emit familiesChanged();
}

void ScriptedClient::change(const QStringList &families)
{
    tell("live.changed", families);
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
    if (path == "/api/ws/tickets") {
        return call->answer(201, client::Json::object({{"data", client::Json::object({
            {"ticket", std::string(64, 'a')}, {"expiresAt", "2100-01-01T00:00:00+00:00"}})}}));
    }
    QQmlEngine *engine = qmlEngine(this);
    if (engine == nullptr || !server_.isObject()) return call->fail("The test has no server.");

    auto *answer = new Answer([call](const client::Json &response) {
        const auto status = static_cast<int>(response["status"].integer(response["ok"].boolean() ? 200 : 0));
        if (status == 0) return call->fail(response["error"].string());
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
    const QJSValue body = scriptOf(this, client::Json::parse(call->request.body).value_or(client::Json::object()));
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
