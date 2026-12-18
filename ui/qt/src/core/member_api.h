#pragma once

#include "core/api_client.h"
#include "core/key_storage.h"
#include "core/member_store.h"

#include <QNetworkAccessManager>
#include <QObject>
#include <QString>
#include <QUrl>

#include <memory>

namespace baander::core {

/**
 * An ApiClient configured for one stored member: loads that member's DPoP key from the
 * recorded backend and its token pair from the member store, signs requests with the TV
 * device client id and persists token refreshes back to the member store.
 */
class MemberApi : public QObject
{
    Q_OBJECT
    Q_PROPERTY(bool ready READ isReady NOTIFY readyChanged)
    Q_PROPERTY(QString error READ error NOTIFY readyChanged)
    Q_PROPERTY(QString memberId READ memberId CONSTANT)

public:
    MemberApi(MemberStore &store, KeyStorage &keys, QUrl baseUrl, QString memberId,
              QNetworkAccessManager *manager = nullptr, QObject *parent = nullptr);

    bool isReady() const { return client_ != nullptr && error_.isEmpty(); }
    QString error() const { return error_; }
    QString memberId() const { return memberId_; }
    ApiClient *client() const { return client_; }

signals:
    void readyChanged();
    void memberNeedsApproval(const QString &memberId);

private:
    QString memberId_;
    ApiClient *client_ = nullptr;
    QString error_;
};

} // namespace baander::core
