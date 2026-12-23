#pragma once

#include "desktop/client_names.h"

#include "baander/client/api/api_client.h"
#include "baander/client/base/scope.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/live/live_updates.h"

#include <QJSValue>
#include <QPointer>
#include <QTimer>

#include <functional>
#include <memory>

namespace baander::desktop::test {

/**
 * The client core over a server that a QML test writes in JavaScript, so a page test covers the names, the
 * routes behind them and how their answers are read. `server` has the functions of the `DesktopApi` fakes:
 * `get(path, callback)` or `getWithQuery(path, query, callback)`, and so on, or `request` for all of them. A
 * number in a query arrives as one.
 */
class ScriptedClient : public ClientNames, private client::Http, private client::WebSocket
{
    Q_OBJECT
    Q_PROPERTY(QJSValue server READ server WRITE setServer NOTIFY serverChanged)
    /** What the account may follow. */
    Q_PROPERTY(QStringList families READ families WRITE setFamilies NOTIFY familiesChanged)
    /** Changes are announced. A page that opens earlier reads its data a second time when this comes. */
    Q_PROPERTY(bool current READ isCurrent NOTIFY currentChanged)

public:
    explicit ScriptedClient(QObject *parent = nullptr);
    ~ScriptedClient() override;

    QJSValue server() const { return server_; }
    void setServer(const QJSValue &server);
    QStringList families() const { return families_; }
    void setFamilies(const QStringList &families);

    bool isCurrent() const { return live_.state().ready; }

    /** Tells of a change in these families, which are read again a moment later. */
    Q_INVOKABLE void change(const QStringList &families);

signals:
    void serverChanged();
    void familiesChanged();
    void currentChanged();

private:
    struct Call;
    struct Connection;

    std::unique_ptr<client::HttpCall> start(client::HttpRequest request, client::HttpHandlers handlers) override;
    std::unique_ptr<client::WebSocketConnection> open(client::WebSocketRequest request, client::WebSocketHandlers handlers) override;
    void ask(const std::shared_ptr<Call> &call);
    void tell(const char *type, const QStringList &families);

    QJSValue server_;
    QStringList families_;
    std::shared_ptr<Connection> connection_;
    QTimer health_;
    client::ApiClient api_;
    client::LiveSocket socket_;
    client::LiveUpdates live_;
    client::Scope scope_;
};

} // namespace baander::desktop::test
