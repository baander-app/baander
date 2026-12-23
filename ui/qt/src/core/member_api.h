#pragma once

#include "core/api_client.h"
#include "core/bridge/qt_http.h"
#include "core/key_storage.h"
#include "core/member_store.h"

#include "baander/client/members/member_api.h"

#include <QNetworkAccessManager>
#include <QObject>
#include <QString>
#include <QUrl>

#include <memory>

namespace baander::core {

/** What the client core's member classes share here: the app's loop and log, and the TV client. */
client::MemberAccess memberAccess(client::Http &http, MemberStore &store, KeyStorage &keys);

/** The client core's MemberApi in Qt's types. */
class MemberApi : public QObject
{
    Q_OBJECT

public:
    MemberApi(MemberStore &store, KeyStorage &keys, const QUrl &baseUrl, const QString &memberId, QObject *parent = nullptr);

    bool isReady() const { return client_ != nullptr; }
    /** Why there is no client. */
    QString error() const { return error_; }
    ApiClient *client() const { return client_.get(); }

private:
    QNetworkAccessManager network_;
    QtHttp http_{&network_};
    std::unique_ptr<client::MemberApi> api_;
    std::unique_ptr<ApiClient> client_;
    QString error_;
};

} // namespace baander::core
