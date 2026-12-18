#include "core/member_api.h"

#include "core/device_flow.h"
#include "core/member_manager.h"

namespace baander::core {

MemberApi::MemberApi(MemberStore &store, KeyStorage &keys, QUrl baseUrl, QString memberId,
                     QNetworkAccessManager *manager, QObject *parent)
    : QObject(parent)
    , memberId_(std::move(memberId))
{
    const auto member = store.find(memberId_);
    if (!member) {
        error_ = QStringLiteral("The member entry does not exist.");
        return;
    }

    QString keyError;
    const auto key = keys.loadKey(member->keyId, member->keyBackend, &keyError);
    if (!key) {
        error_ = keyError.isEmpty() ? QStringLiteral("Could not load the member's DPoP key.") : keyError;
        return;
    }

    QString tokenError;
    const auto tokens = store.loadTokens(memberId_, &tokenError);
    if (!tokens) {
        error_ = tokenError.isEmpty() ? QStringLiteral("The member has no saved tokens.") : tokenError;
        return;
    }

    auto *client = new ApiClient(manager, this);
    client->setBaseUrl(baseUrl);
    client->setClientId(QString::fromLatin1(kTvDeviceClientId));
    client->setDpopKey(key);
    client->setTokens(*tokens);
    client_ = client;

    auto *memberManager = new MemberManager(store, keys, baseUrl, manager, this);
    memberManager->trackClient(memberId_, client);
    connect(memberManager, &MemberManager::memberNeedsApproval, this, &MemberApi::memberNeedsApproval);
}

} // namespace baander::core
