#pragma once

#include "baander/client/api/tokens.h"
#include "baander/client/auth/key_storage.h"
#include "baander/client/base/json.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/url.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <expected>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** One of the people who share a device, such as a television. */
struct Member
{
    std::string id;
    /** The public id of the account at its server. */
    std::string subject;
    std::string displayName;
    std::string avatar;
    KeyRef key;
    /** The server ended the sign-in, and the member has to approve the device again. */
    bool needsApproval = false;

    /** The id of a member without a name. */
    const std::string &shownName() const { return displayName.empty() ? id : displayName; }

    friend bool operator==(const Member &, const Member &) = default;
};

/**
 * The members of a shared device, in the private entry `members/members.json`, and the tokens and the waiting
 * reports of each in entries of their own.
 *
 * Every member belongs to one server. Those of another server than the configured one stay stored but
 * are not among the members here, so nothing of theirs is sent, until its address returns.
 */
class MemberStore
{
public:
    MemberStore(Storage &storage, Log &log);

    /**
     * Reads the stored members again. After a failure there are none. While storage cannot be read, none
     * can be stored either, because that would replace those that are there; a damaged entry is replaced
     * by the next member that is stored.
     */
    std::expected<void, std::string> reload();

    /** Members stored without a server are taken to be of the first one that is set. */
    void setServer(const Url &server);
    /** Whether the members here may be named to this server. */
    bool serves(const Url &server) const { return server_.empty() || server.origin() == server_; }

    std::vector<Member> members() const;
    std::optional<Member> find(std::string_view id) const;
    std::optional<Member> findBySubject(std::string_view subject) const;

    /** A member without a key id has their own id as key id. */
    std::expected<void, std::string> add(Member member);
    std::expected<void, std::string> update(Member member);
    std::expected<void, std::string> setNeedsApproval(std::string_view id, bool needsApproval);
    /** Removes the member's tokens and waiting reports too. */
    std::expected<void, std::string> remove(std::string_view id);

    std::expected<void, std::string> saveTokens(std::string_view memberId, const Tokens &tokens);
    std::expected<Tokens, std::string> loadTokens(std::string_view memberId) const;

    /** What the member watched and played here and the server has yet to hear, in an entry of their own. */
    std::expected<void, std::string> saveReports(std::string_view memberId, const Json &reports);
    /** Null without any. */
    std::expected<Json, std::string> loadReports(std::string_view memberId) const;

    static std::string tokenEntry(std::string_view memberId);
    static std::string reportEntry(std::string_view memberId);

    Signal<> changed;

private:
    struct Entry
    {
        Member member;
        /** The origin, empty until a server is known. */
        std::string server;
    };

    bool isShown(const Entry &entry) const { return server_.empty() || entry.server == server_; }
    /** Gives the entries without a server the one that is set. */
    void claimEntries();
    std::vector<Entry>::iterator entryOf(std::string_view id);
    std::expected<void, std::string> replace(std::vector<Entry> entries);
    std::expected<void, std::string> write(const std::vector<Entry> &entries);

    Storage &storage_;
    Log &log_;
    std::string server_;
    std::vector<Entry> entries_;
    /** Why the stored members could not be read. */
    std::optional<std::string> unreadable_;
};

} // namespace baander::client
