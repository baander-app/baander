#pragma once

#include "core/bridge/member_done.h"
#include "core/bridge/qt_http.h"
#include "core/key_storage.h"
#include "core/member_store.h"
#include "core/pin_store.h"

#include "baander/client/base/scope.h"
#include "baander/client/members/member_manager.h"

#include <QNetworkAccessManager>
#include <QObject>
#include <QString>
#include <QUrl>

namespace baander::core {

/** The client core's MemberManager in Qt's types. */
class MemberManager : public QObject
{
    Q_OBJECT

public:
    MemberManager(MemberStore &store, KeyStorage &keys, const QUrl &serverBaseUrl, QObject *parent = nullptr);

    void setServerBaseUrl(const QUrl &url);
    void setPinStore(PinStore *pins) { manager_.setPinStore(&pins->core()); }

    void removeMember(const QString &memberId, MemberDone callback = {});

signals:
    void memberRemoved(const QString &memberId);

private:
    QNetworkAccessManager network_;
    QtHttp http_{&network_};
    client::MemberManager manager_;
    client::Scope scope_;
};

} // namespace baander::core
