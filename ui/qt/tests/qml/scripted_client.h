#pragma once

#include "desktop/client_names.h"

#include "baander/client/auth/account_session.h"
#include "baander/client/base/scope.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/party/party_client.h"

#include "support/fake_keys.h"
#include "support/fake_storage.h"

#include <QJSValue>
#include <QPointer>
#include <QTimer>
#include <QVariantMap>

#include <functional>
#include <map>
#include <memory>

namespace baander::desktop::test {

class ScriptedDownloads;

/**
 * The client core over a server that a QML test writes in JavaScript, so a page test covers the names, the
 * routes behind them and how their answers are read. `server` has the functions of the `FakeServer`:
 * `get(path, callback)` or `getWithQuery(path, query, callback)`, and so on, or `request` for all of them. A
 * number in a query arrives as one, and a name such as `channels[]` holds an array. A file in the body of a request
 * arrives as its `text`. An answer with a `file` in place of `data` has the bytes of that file, a picture for example, and
 * one with a `text` has that. The client is signed in, and answers itself what the server says of the account.
 */
class ScriptedClient : public ClientNames, private client::Http, private client::WebSocket
{
    Q_OBJECT
    Q_PROPERTY(QJSValue server READ server WRITE setServer NOTIFY serverChanged)
    /** The files of this computer, which ScriptedDownloads describes. Without it there are no `downloads` names. */
    Q_PROPERTY(QJSValue downloads READ downloads WRITE setDownloads NOTIFY downloadsChanged)
    /** What the account may follow. */
    Q_PROPERTY(QStringList families READ families WRITE setFamilies NOTIFY familiesChanged)
    /** What the server says of the account that is signed in, over an administrator with a password. */
    Q_PROPERTY(QVariantMap account READ account WRITE setAccount NOTIFY accountChanged)
    /** How often the client asked for it. */
    Q_PROPERTY(int accountReads READ accountReads NOTIFY accountReadsChanged)

    /** False for a server without a live session, on which a page reads again for reasons of its own only. To be set at the start. */
    Q_PROPERTY(bool connects MEMBER connects_)
    /** Changes are announced. A page that opens earlier reads its data a second time when this comes. */
    Q_PROPERTY(bool current READ isCurrent NOTIFY currentChanged)

public:
    explicit ScriptedClient(QObject *parent = nullptr);
    ~ScriptedClient() override;

    QJSValue server() const { return server_; }
    void setServer(const QJSValue &server);
    QJSValue downloads() const { return downloadService_; }
    void setDownloads(const QJSValue &downloads);
    QStringList families() const { return families_; }
    void setFamilies(const QStringList &families);

    QVariantMap account() const { return account_; }
    /** The client reads it again at once. */
    void setAccount(const QVariantMap &account);
    int accountReads() const { return accountReads_; }

    bool isCurrent() const { return live_.state().ready; }

    /** The one that a test made last, or null. */
    static ScriptedClient *latest();

    /** Tells of a change in these families, which are read again a moment later. */
    Q_INVOKABLE void change(const QStringList &families);
    /**
     * An operation that the application adds itself, such as the player's `spoken.start`. `function` gets the parameters
     * and returns the value, or `{ refusal }` with a sentence and perhaps its `code`.
     */
    Q_INVOKABLE void provide(const QString &name, const QJSValue &function);
    /** A state that the application adds itself, such as the player's `spoken`. Called again, it tells of the new value. */
    Q_INVOKABLE void provideState(const QString &name, const QVariantMap &value);
    /** Takes part in parties, as an application that plays them does. It asks the server which party that is. */
    Q_INVOKABLE void followParty();
    /** What the live session says of a party, such as `{ type: "party.notice", sessionId, notice }`. */
    Q_INVOKABLE void tellParty(const QVariantMap &message);

signals:
    void serverChanged();
    void downloadsChanged();
    void familiesChanged();
    void accountChanged();
    void accountReadsChanged();
    void currentChanged();

private:
    struct State
    {
        client::Json value;
        client::Signal<> changed;
    };
    struct Call;
    struct Connection;

    std::unique_ptr<client::HttpCall> start(client::HttpRequest request, client::HttpHandlers handlers) override;
    std::unique_ptr<client::WebSocketConnection> open(client::WebSocketRequest request, client::WebSocketHandlers handlers) override;
    void ask(const std::shared_ptr<Call> &call);
    void tell(const char *type, const QStringList &families);
    client::Json accountData() const;

    QJSValue server_;
    std::map<QString, std::unique_ptr<State>> states_;
    QJSValue downloadService_;
    std::unique_ptr<ScriptedDownloads> downloads_;
    QStringList families_;
    bool connects_ = true;
    std::shared_ptr<Connection> connection_;
    QTimer health_;
    QVariantMap account_;
    int accountReads_ = 0;
    client::test::FakeStorage storage_;
    client::test::FakeKeyStore keys_{"file"};
    client::test::FakeLog log_;
    client::KeyStorage keyStorage_{{&keys_}};
    client::AccountSession session_;
    client::LiveSocket socket_;
    client::LiveUpdates live_;
    client::PartyClient party_;
    client::Scope scope_;
};

} // namespace baander::desktop::test
