#include "core/send_arbitrator.h"

#include "core/bridge/qt_loop_host.h"

namespace baander::core {

SendArbitrator::SendArbitrator(MemberStore &store, ActiveMember &active, MemberLiveSessions &sessions, PinStore &pins, WatchTogether &group,
                               QObject *parent)
    : QObject(parent)
    , arbitrator_(appLoop(), store.core(), active.core(), sessions.core(), pins.core(), group.coreGroup())
{
    scope_.connect(arbitrator_.questionChanged, [this] { emit promptChanged(); });
    scope_.connect(arbitrator_.failureChanged, [this] { emit failureChanged(); });
}

QString SendArbitrator::resumeText() const
{
    const QString text = toQt(interrupted().resumeText);
    return text.isEmpty() ? QStringLiteral("Resume previous playback") : text;
}

} // namespace baander::core
