#pragma once

#include "baander/client/party/party_client.h"

#include <QObject>
#include <QString>

#include <memory>

namespace baander::core {

class ApiClient;
class LiveSocket;

/** The client core's PartyClient for the desktop account, on the app's loop. PartyPlayback shows it to QML. */
class PartyClient
{
public:
    PartyClient();

    /**
     * Follows the account's parties until its API client or live socket is destroyed. Without an API
     * client, user or socket it follows none.
     */
    void attach(ApiClient *api, const QString &userId, LiveSocket *socket);
    void handleSessionEnded() { client_.handleSessionEnded(); }

    client::PartyClient &coreClient() { return client_; }

private:
    client::PartyClient client_;
    /** Receives the end of the attached objects. */
    std::unique_ptr<QObject> attached_;
};

} // namespace baander::core
