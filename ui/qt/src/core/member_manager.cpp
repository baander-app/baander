#include "core/member_manager.h"

#include "core/bridge/convert.h"
#include "core/member_api.h"

namespace baander::core {

MemberManager::MemberManager(MemberStore &store, KeyStorage &keys, const QUrl &serverBaseUrl, QObject *parent)
    : QObject(parent)
    , manager_(memberAccess(http_, store, keys))
{
    scope_.connect(manager_.removed, [this](const std::string &memberId) { emit memberRemoved(toQt(memberId)); });
    setServerBaseUrl(serverBaseUrl);
}

void MemberManager::setServerBaseUrl(const QUrl &url)
{
    manager_.setServer(urlToCore(url).value_or(client::Url()));
}

void MemberManager::removeMember(const QString &memberId, MemberDone callback)
{
    manager_.remove(toCore(memberId), memberDoneToCore(std::move(callback)));
}

} // namespace baander::core
