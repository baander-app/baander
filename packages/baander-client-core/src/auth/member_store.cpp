#include "baander/client/auth/member_store.h"

#include "baander/client/base/encoding.h"
#include "baander/client/base/json.h"
#include "baander/client/base/sha256.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr std::string_view kEntry = "members/members.json";

std::unexpected<std::string> unknownMember(std::string_view id)
{
    return std::unexpected("Member " + std::string(id) + " does not exist.");
}

void completeKey(Member &member)
{
    if (member.key.id.empty()) member.key.id = member.id;
}

} // namespace

MemberStore::MemberStore(Storage &storage, Log &log) : storage_(storage), log_(log)
{
    if (const auto read = reload(); !read) log_.warning(read.error());
}

std::string MemberStore::tokenEntry(std::string_view memberId)
{
    return "members/" + hexEncode(sha256(memberId)) + ".tokens.json";
}

std::string MemberStore::reportEntry(std::string_view memberId)
{
    return "members/" + hexEncode(sha256(memberId)) + ".reports.json";
}

std::expected<void, std::string> MemberStore::reload()
{
    entries_.clear();
    unreadable_.reset();
    const auto bytes = storage_.read(kEntry);
    if (!bytes) {
        unreadable_ = "The members of this device cannot be read: " + bytes.error();
        return std::unexpected(*unreadable_);
    }
    if (!*bytes) return {};
    const auto json = Json::parse(**bytes);
    if (!json || !json->isObject()) return std::unexpected("The members of this device are stored in a damaged file.");
    for (const Json &item : (*json)["members"].items()) {
        Entry entry{
            .member = {
                .id = item["id"].string(),
                .subject = item["subject"].string(),
                .displayName = item["displayName"].string(),
                .avatar = item["avatar"].string(),
                .key = keyRefFromJson(item),
                .needsApproval = item["needsApproval"].boolean(),
            },
            .server = item["server"].string(),
        };
        completeKey(entry.member);
        if (!entry.member.id.empty() && !entry.member.subject.empty()) entries_.push_back(std::move(entry));
    }
    claimEntries();
    return {};
}

void MemberStore::claimEntries()
{
    if (server_.empty()) return;
    bool claimed = false;
    for (Entry &entry : entries_) {
        if (!entry.server.empty()) continue;
        entry.server = server_;
        claimed = true;
    }
    if (!claimed) return;
    if (const auto written = write(entries_); !written) log_.warning(written.error());
}

void MemberStore::setServer(const Url &server)
{
    const std::string origin = server.origin();
    if (origin == server_) return;
    const std::vector<Member> before = members();
    server_ = origin;
    claimEntries();
    if (members() != before) changed();
}

std::vector<Member> MemberStore::members() const
{
    std::vector<Member> shown;
    for (const Entry &entry : entries_) {
        if (isShown(entry)) shown.push_back(entry.member);
    }
    return shown;
}

std::optional<Member> MemberStore::find(std::string_view id) const
{
    for (const Entry &entry : entries_) {
        if (isShown(entry) && entry.member.id == id) return entry.member;
    }
    return std::nullopt;
}

std::optional<Member> MemberStore::findBySubject(std::string_view subject) const
{
    for (const Entry &entry : entries_) {
        if (isShown(entry) && entry.member.subject == subject) return entry.member;
    }
    return std::nullopt;
}

std::vector<MemberStore::Entry>::iterator MemberStore::entryOf(std::string_view id)
{
    return std::ranges::find_if(entries_, [&](const Entry &entry) { return isShown(entry) && entry.member.id == id; });
}

std::expected<void, std::string> MemberStore::add(Member member)
{
    if (member.id.empty() || member.subject.empty()) return std::unexpected("A member needs an id and a subject.");
    if (std::ranges::contains(entries_, member.id, [](const Entry &entry) { return entry.member.id; })) {
        return std::unexpected("A member with id " + member.id + " already exists.");
    }
    completeKey(member);
    std::vector<Entry> entries = entries_;
    entries.push_back({.member = std::move(member), .server = server_});
    return replace(std::move(entries));
}

std::expected<void, std::string> MemberStore::update(Member member)
{
    const auto entry = entryOf(member.id);
    if (entry == entries_.end()) return unknownMember(member.id);
    completeKey(member);
    std::vector<Entry> entries = entries_;
    entries[static_cast<std::size_t>(entry - entries_.begin())].member = std::move(member);
    return replace(std::move(entries));
}

std::expected<void, std::string> MemberStore::setNeedsApproval(std::string_view id, bool needsApproval)
{
    auto member = find(id);
    if (!member) return unknownMember(id);
    if (member->needsApproval == needsApproval) return {};
    member->needsApproval = needsApproval;
    return update(std::move(*member));
}

std::expected<void, std::string> MemberStore::remove(std::string_view id)
{
    const auto entry = entryOf(id);
    if (entry == entries_.end()) return unknownMember(id);
    if (unreadable_) return std::unexpected(*unreadable_);
    for (const std::string &own : {tokenEntry(id), reportEntry(id)}) {
        if (auto removed = storage_.remove(own); !removed) return removed;
    }
    std::vector<Entry> entries = entries_;
    entries.erase(entries.begin() + (entry - entries_.begin()));
    return replace(std::move(entries));
}

std::expected<void, std::string> MemberStore::replace(std::vector<Entry> entries)
{
    if (auto written = write(entries); !written) return written;
    entries_ = std::move(entries);
    changed();
    return {};
}

std::expected<void, std::string> MemberStore::write(const std::vector<Entry> &entries)
{
    if (unreadable_) return std::unexpected(*unreadable_);
    if (entries.empty()) return storage_.remove(kEntry);
    Json members = Json::array();
    for (const auto &[member, server] : entries) {
        members.append(Json::object({
            {"id", member.id},
            {"subject", member.subject},
            {"displayName", member.displayName},
            {"avatar", member.avatar},
            {"keyId", member.key.id},
            {"keyBackend", member.key.store},
            {"needsApproval", member.needsApproval},
            {"server", server},
        }));
    }
    return storage_.write(kEntry, Json::object({{"version", 1}, {"members", std::move(members)}}).dump());
}

std::expected<void, std::string> MemberStore::saveTokens(std::string_view memberId, const Tokens &tokens)
{
    if (!find(memberId)) return unknownMember(memberId);
    return storage_.write(tokenEntry(memberId), tokensToJson(tokens).dump());
}

std::expected<void, std::string> MemberStore::saveReports(std::string_view memberId, const Json &reports)
{
    if (!find(memberId)) return unknownMember(memberId);
    if (reports.items().empty()) return storage_.remove(reportEntry(memberId));
    return storage_.write(reportEntry(memberId), Json::object({{"member", memberId}, {"reports", reports}}).dump());
}

std::expected<Json, std::string> MemberStore::loadReports(std::string_view memberId) const
{
    const auto bytes = storage_.read(reportEntry(memberId));
    if (!bytes) return std::unexpected(bytes.error());
    if (!*bytes) return Json();
    return Json::parse(**bytes).value_or(Json())["reports"];
}

std::expected<Tokens, std::string> MemberStore::loadTokens(std::string_view memberId) const
{
    const std::string of = " for member " + std::string(memberId);
    const auto bytes = storage_.read(tokenEntry(memberId));
    if (!bytes) return std::unexpected(bytes.error());
    if (!*bytes) return std::unexpected("There are no saved tokens" + of + ".");
    const auto json = Json::parse(**bytes);
    if (!json || !json->isObject()) return std::unexpected("The token file" + of + " is malformed.");
    Tokens tokens = tokensFromJson(*json);
    if (tokens.empty()) return std::unexpected("The token file" + of + " holds no token.");
    return tokens;
}

} // namespace baander::client
