#include "core/member_manager.h"

#include "core/device_flow.h"
#include "core/pin_store.h"

#include <QJsonObject>
#include <QPointer>

namespace baander::core {

MemberManager::MemberManager(MemberStore &store, KeyStorage &keys, QUrl serverBaseUrl,
                             QNetworkAccessManager *manager, QObject *parent)
    : QObject(parent)
    , store_(store)
    , keys_(keys)
    , serverBaseUrl_(std::move(serverBaseUrl))
    , manager_(manager)
{
}

bool MemberManager::deleteLocal(const Member &member, QString *error)
{
    if (!keys_.removeKey(member.keyId, member.keyBackend, error)) return false;
    if (!store_.remove(member.id, error)) return false;
    if (pins_ != nullptr && !pins_->erasePin(member.id, error)) return false;
    return true;
}

void MemberManager::removeMember(const QString &memberId, RemovedCallback callback)
{
    const auto member = store_.find(memberId);
    if (!member) {
        if (callback) callback(false, QStringLiteral("The member entry does not exist."));
        return;
    }

    QString tokenError;
    const auto tokens = store_.loadTokens(memberId, &tokenError);
    if (!tokens || tokens->refreshToken.isEmpty()) {
        QString error;
        if (!deleteLocal(*member, &error)) {
            if (callback) callback(false, error);
            return;
        }
        emit memberRemoved(memberId);
        if (callback) callback(true, QString());
        return;
    }

    QString keyError;
    const auto key = keys_.loadKey(member->keyId, member->keyBackend, &keyError);
    if (!key) {
        if (callback) {
            callback(false, keyError.isEmpty() ? QStringLiteral("Could not load the member's key.") : keyError);
        }
        return;
    }

    auto *client = new ApiClient(manager_, this);
    client->setBaseUrl(serverBaseUrl_);
    client->setClientId(QString::fromLatin1(kTvDeviceClientId));
    client->setDpopKey(key);
    client->setTokens(*tokens);

    const Member memberCopy = *member;
    QPointer<MemberManager> self(this);
    client->postJson(QStringLiteral("/api/oauth/revoke"),
                     QJsonObject{{QStringLiteral("token"), tokens->refreshToken}},
                     [self, client, memberCopy, callback](const ApiResponse &response) {
        client->deleteLater();
        if (!self) return;
        const bool chainAlreadyGone = response.status == 400
                                      && response.oauthError() == QStringLiteral("invalid_grant");
        if (!response.ok && !chainAlreadyGone) {
            QString message = response.error;
            if (message.isEmpty()) message = response.oauthErrorDescription();
            if (message.isEmpty()) message = response.oauthError();
            if (message.isEmpty()) message = QStringLiteral("Could not revoke the member's sign-in.");
            if (callback) callback(false, message);
            return;
        }
        QString error;
        if (!self->deleteLocal(memberCopy, &error)) {
            if (callback) callback(false, error);
            return;
        }
        emit self->memberRemoved(memberCopy.id);
        if (callback) callback(true, QString());
    });
}

bool MemberManager::markNeedsApproval(const QString &memberId, const QString &oauthError, QString *error)
{
    if (oauthError != QStringLiteral("invalid_grant")) {
        if (error != nullptr) *error = QString();
        return true;
    }
    QString updateError;
    if (!store_.setNeedsApproval(memberId, true, &updateError)) {
        if (error != nullptr) *error = updateError;
        return false;
    }
    emit memberNeedsApproval(memberId);
    if (error != nullptr) *error = QString();
    return true;
}

void MemberManager::trackClient(const QString &memberId, ApiClient *client)
{
    if (client == nullptr) return;
    connect(client, &ApiClient::tokensChanged, this, [this, memberId, client]() {
        QString ignored;
        store_.saveTokens(memberId, client->tokens(), &ignored);
    });
    connect(client, &ApiClient::refreshRejected, this,
            [this, memberId](const QString &error, const QString &) {
        QString ignored;
        markNeedsApproval(memberId, error, &ignored);
    });
}

} // namespace baander::core
