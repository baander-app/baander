#pragma once

#include "core/api_client.h"
#include "core/key_storage.h"
#include "core/member_store.h"

#include <QNetworkAccessManager>
#include <QObject>
#include <QString>
#include <QUrl>

#include <functional>

namespace baander::core {

class PinStore;

/**
 * Member lifecycle beside the key store and member store: removing a member revokes its
 * token chain on the server and then deletes its key and token files; a token refresh
 * rejected with invalid_grant marks only that member for approval again.
 */
class MemberManager : public QObject
{
    Q_OBJECT

public:
    using RemovedCallback = std::function<void(bool ok, const QString &error)>;

    MemberManager(MemberStore &store, KeyStorage &keys, QUrl serverBaseUrl,
                  QNetworkAccessManager *manager = nullptr, QObject *parent = nullptr);

    QUrl serverBaseUrl() const { return serverBaseUrl_; }
    void setServerBaseUrl(const QUrl &url) { serverBaseUrl_ = url; }
    /** When set, removing a member also removes that member's entry PIN. */
    void setPinStore(PinStore *pins) { pins_ = pins; }

    void removeMember(const QString &memberId, RemovedCallback callback = {});

    bool markNeedsApproval(const QString &memberId, const QString &oauthError, QString *error = nullptr);

    /** Persists refreshed tokens and marks the member for approval on an invalid_grant refresh. */
    void trackClient(const QString &memberId, ApiClient *client);

signals:
    void memberRemoved(const QString &memberId);
    void memberNeedsApproval(const QString &memberId);

private:
    bool deleteLocal(const Member &member, QString *error);

    MemberStore &store_;
    KeyStorage &keys_;
    QUrl serverBaseUrl_;
    QNetworkAccessManager *manager_ = nullptr;
    PinStore *pins_ = nullptr;
};

} // namespace baander::core
