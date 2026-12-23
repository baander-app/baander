#include "baander/client/party/party_attendance.h"

#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/party/party_countdown.h"
#include "baander/client/party/reasons.h"
#include "baander/client/party/standing.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::client {

namespace {

/** What a notice says to an account that has no part in the party any more, or gets none. */
constexpr auto kFarewells = std::to_array<std::pair<std::string_view, std::string_view>>({
    {"removed", "party_removed_by_host"},
    {"removed_by_administrator", "party_removed_by_administrator"},
    {"declined", "party_join_declined"},
});
constexpr const char *kAccessEnded = "Your account was disabled, so you are no longer in the party. Ask an administrator to enable it.";

const Json *memberOf(const Json &party, const std::string &user)
{
    const Json::Array &members = party["members"].items();
    const auto member = std::ranges::find_if(members, [&](const Json &entry) { return entry["userId"].string() == user; });
    return member == members.end() ? nullptr : &*member;
}

} // namespace

PartyAttendance::PartyAttendance(Loop &loop, ApiClient &api, LiveUpdates &live, Parties &parties, PartyClient &followed)
    : loop_(loop)
    , parties_(parties)
    , followed_(followed)
    , requests_(loop, api, live)
    , connected_(followed.isConnected())
{
    requests_.setShown(true);
    scope_.connect(followed_.changed, [this] { look(); });
    scope_.connect(parties_.touched, [this] { requests_.expire(); });
    scope_.connect(requests_.changed, [this] { requestsRead(); });
    scope_.connect(followed_.memberEvent, [this](const std::string &user, const std::string &action, const std::string &reason) {
        if (action == "leave") memberLeft(user, reason);
    });
    scope_.connect(followed_.noticeReceived, [this](const std::string &party, const std::string &notice) { noticed(party, notice); });
    look();
}

Json PartyAttendance::brief() const
{
    if (shown_.isNull()) return {};
    const auto members = static_cast<std::int64_t>(shown_["members"].size());
    const auto requests = static_cast<std::int64_t>(requests_.state().rows.size());
    std::string label = "Open the party, " + countText(members, "member", "members");
    if (requests > 0) label += ", " + countText(requests, "person asks to join", "people ask to join");
    return Json::object({
        {"publicId", shown_["publicId"]}, {"kind", shown_["kind"]}, {"roomId", shown_["roomId"]},
        {"members", members}, {"requests", requests}, {"label", std::move(label)},
    });
}

void PartyAttendance::look()
{
    auto announce = scope_.callback([this] { changed(); });
    const Json before = std::exchange(shown_, followed_.state());
    const bool same = !shown_.isNull() && before["publicId"] == shown_["publicId"];
    if (same) compare(before, shown_);
    else if (!shown_.isNull()) names_.clear();
    for (const Json &member : shown_["members"].items()) names_[member["userId"].string()] = member["displayName"].string();

    const bool hosts = shown_["isActive"].boolean(true) && !shown_.isNull() && shown_["hostUserId"].string() == parties_.account().id;
    const bool reconnected = !std::exchange(connected_, followed_.isConnected()) && connected_;
    const std::string hosted = hosts ? shown_["publicId"].string() : std::string();
    if (std::exchange(hosted_, hosted) != hosted) {
        asking_.reset();
        requests_.open({.path = hosted.empty() ? std::string() : "/api/party/sessions/" + percentEncoded(hosted) + "/requests/", .failure = kPartyFailure});
    } else if (reconnected) {
        requests_.expire();
    }
    announce();
}

void PartyAttendance::compare(const Json &before, const Json &now)
{
    const std::string party = now["publicId"].string();
    for (const Json &member : now["members"].items()) {
        const std::string user = member["userId"].string();
        if (user == parties_.account().id) continue;
        const Json *earlier = memberOf(before, user);
        if (earlier == nullptr) tell("event", member["displayName"].string() + " joined the party.", party);
        else if (member["state"].string() == "stepped_out" && (*earlier)["state"].string() != "stepped_out") {
            tell("event", member["displayName"].string() + " stepped out.", party);
        }
    }
    const auto end = partyCountdownEnd(now);
    const std::string title = nextPartyItem(now)["title"].string();
    if (!end || partyCountdownEnd(before) || title.empty()) return;
    const std::int64_t left = secondsUntil(*end, parties_.serverNow().value_or(loop_.wallNow()));
    tell("event", title + " starts in " + secondsText(left) + ".", party);
}

void PartyAttendance::requestsRead()
{
    auto announce = scope_.callback([this] { changed(); });
    const ResourceState &read = requests_.state();
    if (!hosted_.empty() && !read.loading && !read.failure) {
        std::set<std::string> asking;
        for (const Json &request : read.rows) asking.insert(request["userId"].string());
        const auto before = std::exchange(asking_, asking);
        for (const Json &request : read.rows) {
            if (before && !before->contains(request["userId"].string())) tell("request", request["displayName"].string() + " asks to join the party.", hosted_);
        }
    }
    announce();
}

void PartyAttendance::memberLeft(const std::string &user, const std::string &reason)
{
    const auto name = names_.find(user);
    if (user == parties_.account().id || name == names_.end()) return;
    const std::string &party = followed_.sessionId();
    if (reason == "removed_by_administrator") tell("notice", "An administrator removed " + name->second + " from the party.", party);
    else tell("event", name->second + (reason == "removed" ? " was removed from the party." : " left the party."), party);
}

void PartyAttendance::noticed(const std::string &party, const std::string &notice)
{
    if (notice == "party_ended") return ended("The party has ended.", party, false);
    if (notice == "party_ended_by_administrator") return ended("An administrator ended the party.", party, true);
    if (notice == "access_ended") return tell("farewell", kAccessEnded, party);
    const auto farewell = std::ranges::find(kFarewells, notice, &std::pair<std::string_view, std::string_view>::first);
    if (farewell != kFarewells.end()) tell("farewell", std::string(partySentence(farewell->second)), party);
}

void PartyAttendance::ended(std::string text, const std::string &party, bool byAdministrator)
{
    tell(Json::object({{"kind", "ended"}, {"publicId", party}, {"text", std::move(text)}, {"byAdministrator", byAdministrator}}));
}

void PartyAttendance::tell(std::string_view kind, std::string text, const std::string &party)
{
    tell(Json::object({{"kind", kind}, {"publicId", party}, {"text", std::move(text)}}));
}

void PartyAttendance::tell(Json news)
{
    scope_.post(loop_, [this, news = std::move(news)] { happened(news); });
}

} // namespace baander::client
