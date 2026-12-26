#include "baander/client/members/member_live_sessions.h"

#include <algorithm>
#include <cstddef>
#include <utility>

namespace baander::client {

MemberLiveSessions::MemberLiveSessions(MemberAccess access, WebSocket &webSocket, PlaybackDevice device, bool keepsReports)
    : access_(std::move(access)), webSocket_(webSocket), device_(std::move(device)), keepsReports_(keepsReports)
{
    scope_.connect(access_.members.changed, [this] { reconcile(); });
}

void MemberLiveSessions::setServer(Url server)
{
    server_ = std::move(server);
    reconcile();
}

void MemberLiveSessions::setSocketAddress(std::optional<Url> address)
{
    socketAddress_ = std::move(address);
    for (const auto &[id, session] : sessions_) session->socket().setAddress(socketAddress_);
}

void MemberLiveSessions::start()
{
    const auto earlier = std::exchange(running_, true) ? std::vector<std::shared_ptr<MemberLiveSession>>() : all();
    auto startAgain = scope_.callback([this](const std::shared_ptr<MemberLiveSession> &session) {
        if (find(session->member().id) == session) session->start();
    });
    reconcile();
    for (const auto &session : earlier) startAgain(session);
}

void MemberLiveSessions::reconcile()
{
    if (!running_) return;
    std::vector<Member> members;
    // A session keeps the server it began with, so there is none before the server is known.
    if (!server_.origin().empty() && access_.members.serves(server_)) members = access_.members.members();
    std::vector<std::string> gone;
    for (const auto &[id, session] : sessions_) {
        const auto member = std::ranges::find(members, id, &Member::id);
        // A member who signed in anew has another key, and the tokens of the session belong to the one before.
        const bool stays = member != members.end() && !member->needsApproval && member->key == session->member().key;
        if (!stays) gone.push_back(id);
    }
    // A listener may change the members again or destroy this.
    auto endOne = scope_.callback([this](const std::string &id) { end(id); });
    for (const std::string &id : gone) endOne(id);
    auto openOne = scope_.callback([this](const std::string &id) { open(id); });
    for (const Member &member : members) openOne(member.id);
}

void MemberLiveSessions::open(const std::string &memberId)
{
    const auto member = access_.members.find(memberId);
    if (!running_ || !member || member->needsApproval || sessions_.contains(memberId)) return;
    auto api = MemberApi::open(access_, memberId, server_);
    if (!api) {
        // A new member is stored before their tokens are, and announced again with them.
        if (api.error().code != "signed_out") failed(memberId, api.error().message);
        return;
    }
    const auto session = std::make_shared<MemberLiveSession>(access_.loop, webSocket_, std::move(*api), device_);
    session->socket().setAddress(socketAddress_);
    if (keepsReports_) keepReports(memberId, session->reports());
    sessions_.emplace(memberId, session);
    session->start();
    started(memberId);
}

void MemberLiveSessions::keepReports(const std::string &memberId, OfflineReportQueue &reports)
{
    const auto stored = access_.members.loadReports(memberId);
    // What cannot be read is not replaced.
    if (!stored) return access_.log.warning("The waiting reports of a member could not be read: " + stored.error());
    reports.keep(*stored, [&members = access_.members, &log = access_.log, memberId](const Json &waiting) {
        // The playback of a member who was removed ends after that.
        if (!members.find(memberId)) return;
        if (const auto saved = members.saveReports(memberId, waiting); !saved) {
            log.warning("The waiting reports of a member could not be saved: " + saved.error());
        }
    });
}

void MemberLiveSessions::end(const std::string &memberId)
{
    const auto session = sessions_.extract(memberId);
    if (!session) return;
    session.mapped()->end();
    ended(memberId);
}

std::shared_ptr<MemberLiveSession> MemberLiveSessions::find(std::string_view memberId) const
{
    const auto found = sessions_.find(memberId);
    return found == sessions_.end() ? nullptr : found->second;
}

std::vector<std::shared_ptr<MemberLiveSession>> MemberLiveSessions::all() const
{
    std::vector<std::shared_ptr<MemberLiveSession>> sessions;
    for (const auto &[id, session] : sessions_) sessions.push_back(session);
    return sessions;
}

void MemberLiveSessions::networkChanged()
{
    auto connectAnew = scope_.callback([](const std::shared_ptr<MemberLiveSession> &session) {
        session->reports().networkChanged();
        session->socket().networkChanged();
    });
    for (const auto &session : all()) connectAnew(session);
}

void MemberLiveSessions::leave(std::string_view memberId, MemberDone done)
{
    if (const auto session = find(memberId)) return session->leave(std::move(done));
    answerLater(access_.loop, scope_, std::move(done), failure("no_live_session", "The member has no live session."));
}

void MemberLiveSessions::shutDown(std::function<void()> done)
{
    running_ = false;
    auto sessions = all();
    if (sessions.empty()) {
        if (done) scope_.post(access_.loop, std::move(done));
        return;
    }
    // The members share one player, and the first stop learns where it is.
    std::ranges::stable_partition(sessions, [](const auto &session) { return session->playsHere(); });
    const auto remaining = std::make_shared<std::size_t>(sessions.size());
    for (const auto &session : sessions) {
        session->shutDown(scope_.callback([remaining, done] {
            if (--*remaining == 0 && done) done();
        }));
    }
}

} // namespace baander::client
