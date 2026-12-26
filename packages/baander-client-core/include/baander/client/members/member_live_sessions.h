#pragma once

#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/members/member_live_session.h"

#include <functional>
#include <map>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/**
 * The live sessions of all members who are signed in on a shared device. They follow the member store: a
 * member who signs in gets one, and the session of a member who left, whose sign-in ended or who belongs
 * to another server ends.
 */
class MemberLiveSessions
{
public:
    /**
     * The device is the same one for every member. `keepsReports` has the reports that wait outlive the app, in the
     * member store.
     */
    MemberLiveSessions(MemberAccess access, WebSocket &webSocket, PlaybackDevice device, bool keepsReports = false);

    /** No member's token goes to another server, whether this or the member store hears of a new address first. */
    void setServer(Url server);
    /** Connects to this address instead of the server's. */
    void setSocketAddress(std::optional<Url> address);

    /** From now on the members have sessions, those from before shutDown() again. */
    void start();
    /** A caller may keep a session longer than its member stays. It is then over and does nothing more. */
    std::shared_ptr<MemberLiveSession> find(std::string_view memberId) const;
    std::vector<std::shared_ptr<MemberLiveSession>> all() const;

    /** The device has another connection, over which every member connects anew. */
    void networkChanged();

    void leave(std::string_view memberId, MemberDone done);
    /** Reports for every member that the app ends or sleeps. No session starts before the next start(). */
    void shutDown(std::function<void()> done);

    Signal<const std::string &> started;
    /** The member no longer has a session. After the end of the app they keep one that is over. */
    Signal<const std::string &> ended;
    /** The member's id, and why they have no session. */
    Signal<const std::string &, const std::string &> failed;

private:
    void reconcile();
    void open(const std::string &memberId);
    void keepReports(const std::string &memberId, OfflineReportQueue &reports);
    void end(const std::string &memberId);

    MemberAccess access_;
    WebSocket &webSocket_;
    PlaybackDevice device_;
    const bool keepsReports_;
    Url server_;
    std::optional<Url> socketAddress_;
    bool running_ = false;
    std::map<std::string, std::shared_ptr<MemberLiveSession>, std::less<>> sessions_;
    Scope scope_;
};

} // namespace baander::client
