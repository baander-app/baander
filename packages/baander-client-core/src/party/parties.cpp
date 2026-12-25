#include "baander/client/party/parties.h"

#include "baander/client/party/standing.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

const Json &knownIn(const std::map<std::string, Json, std::less<>> &parties, std::string_view party)
{
    static const Json kUnknown;
    const auto known = parties.find(party);
    return known == parties.end() ? kUnknown : known->second;
}

} // namespace

Parties::Parties(SignedInAccount &session, PartyClient *followed)
    : session_(session)
    , followed_(followed)
{
    scope_.connect(session_.authenticatedChanged, [this] {
        states_.clear();
        invitations_.clear();
        changed();
    });
    scope_.connect(session_.profileChanged, [this] { changed(); });
    if (followed_ == nullptr) return;
    scope_.connect(followed_->changed, [this] {
        if (isFollowed(followed_->sessionId())) take(followed_->state());
        // A party that is not followed any more has to be read from now on.
        changed();
    });
    scope_.connect(followed_->noticeReceived, [this](const std::string &, const std::string &) { touched(); });
    if (isFollowed(followed_->sessionId())) take(followed_->state());
}

const Json &Parties::state(std::string_view party) const
{
    return knownIn(states_, party);
}

const Json &Parties::invitations(std::string_view party) const
{
    return knownIn(invitations_, party);
}

void Parties::takeInvitations(const std::string &party, Json invitations)
{
    Json &known = invitations_[party];
    if (known == invitations) return;
    known = std::move(invitations);
    changed();
}

void Parties::take(const Json &state)
{
    const std::string id = state["publicId"].string();
    // A listing leaves the members out.
    if (id.empty() || !state["members"].isArray()) return;
    Json &known = states_[id];
    // Revisions only grow, and some of what members report changes without one.
    if (state["revision"].integer() < known["revision"].integer() || state == known) return;
    known = state;
    changed();
}

void Parties::forget(const std::string &party)
{
    const auto forgotten = states_.erase(party) + invitations_.erase(party);
    if (forgotten > 0) changed();
}

bool Parties::isFollowed(std::string_view party) const
{
    return followed_ != nullptr && !party.empty() && followed_->isConnected() && followed_->sessionId() == party && !followed_->state().isNull();
}

std::optional<WallTime> Parties::serverNow() const
{
    return followed_ == nullptr ? std::nullopt : followed_->serverNow();
}

Json Parties::described(std::string_view party) const
{
    Json known = state(party);
    if (!known.isNull()) describeParty(known, account());
    return known;
}

std::optional<Failure> Parties::hostOnly(std::string_view party, const std::string &deed) const
{
    if (account().guest) return failure("guest_account", "Guest accounts cannot " + deed + ".");
    const Json known = described(party);
    if (known.isNull() || known["isHost"].boolean()) return std::nullopt;
    return failure("not_host", "Only the party host can " + deed + ".");
}

std::optional<Failure> Parties::controlOnly(std::string_view party) const
{
    const Json known = described(party);
    if (known.isNull() || known["hasControl"].boolean()) return std::nullopt;
    return failure("no_control", "Only the party host can steer playback unless playback control is shared.");
}

std::optional<Failure> Parties::mayMakeHost(std::string_view party, const std::string &user) const
{
    if (auto refusal = hostOnly(party, "transfer host")) return refusal;
    if (user.empty() || user == account().id) return failure("same_host", "Choose another member to become host.");
    const Json *member = partyMember(state(party), user);
    if (member == nullptr || (*member)["state"].string() != "away") return std::nullopt;
    return failure("member_away", "An away member cannot become host.");
}

std::optional<Failure> Parties::mayRemove(std::string_view party, const std::string &user) const
{
    if (auto refusal = hostOnly(party, "remove members")) return refusal;
    if (!user.empty() && user != account().id) return std::nullopt;
    return failure("host_stays", "The host cannot remove themself; transfer the host role or leave instead.");
}

std::optional<Failure> Parties::mayMove(std::string_view party, std::int64_t index) const
{
    if (auto refusal = hostOnly(party, "reorder the queue")) return refusal;
    const Json known = described(party);
    const auto last = std::max<std::int64_t>(0, static_cast<std::int64_t>(known["waiting"].size()) - 1);
    if (index >= 0 && (known.isNull() || index <= last)) return std::nullopt;
    return failure("no_such_place", "The queue position is out of range.");
}

std::optional<Failure> Parties::mayStepOut(std::string_view party) const
{
    if (!described(party)["steppedOut"].boolean()) return std::nullopt;
    return failure("stepped_out", "You have already stepped out.");
}

std::optional<Failure> Parties::mayReturn(std::string_view party) const
{
    const Json known = described(party);
    if (known.isNull() || known["steppedOut"].boolean()) return std::nullopt;
    return failure("not_stepped_out", "You are not stepped out of the party.");
}

} // namespace baander::client
