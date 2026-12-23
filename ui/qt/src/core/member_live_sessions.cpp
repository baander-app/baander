#include "core/member_live_sessions.h"

#include "core/box_config.h"
#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "core/member_api.h"

namespace baander::core {

MemberLiveSessions::MemberLiveSessions(MemberStore &store, KeyStorage &keys, const QUrl &serverBaseUrl, const QString &deviceId,
                                       const QString &deviceName, QObject *parent)
    : QObject(parent)
    , device_{.id = deviceId.isEmpty() ? appLoop().uuid() : toCore(deviceId),
              .name = toCore(deviceName.isEmpty() ? defaultDeviceName() : deviceName),
              .capabilities = {"song", "video", "volume", "subtitle-rendering"},
              .pageId = toCore(processPageIdentity())}
    , sessions_(memberAccess(http_, store, keys), webSocket_, device_)
{
    scope_.connect(sessions_.started, [this](const std::string &memberId) {
        const QString id = toQt(memberId);
        shown_.insert(id, new MemberLiveSession(sessions_.find(memberId), device_, this));
        emit sessionStarted(id);
    });
    scope_.connect(sessions_.ended, [this](const std::string &memberId) { shown_.take(toQt(memberId))->deleteLater(); });
    scope_.connect(sessions_.failed, [this](const std::string &memberId, const std::string &message) {
        emit memberError(toQt(memberId), toQt(message));
    });
    setServerBaseUrl(serverBaseUrl);
}

MemberLiveSessions::~MemberLiveSessions()
{
    // They hold sessions of the core, which use the network of this object, also those that wait for their deletion.
    qDeleteAll(findChildren<MemberLiveSession *>(Qt::FindDirectChildrenOnly));
}

void MemberLiveSessions::setServerBaseUrl(const QUrl &url)
{
    sessions_.setServer(urlToCore(url).value_or(client::Url()));
}

void MemberLiveSessions::setWebSocketUrl(const QUrl &url)
{
    sessions_.setSocketAddress(url.isValid() ? urlToCore(url) : std::nullopt);
}

void MemberLiveSessions::leaveMember(const QString &memberId, MemberDone callback)
{
    sessions_.leave(toCore(memberId), memberDoneToCore(std::move(callback)));
}

void MemberLiveSessions::shutdown(MemberDone callback)
{
    sessions_.shutDown([done = std::move(callback)] {
        if (done) done(true, {});
    });
}

} // namespace baander::core
