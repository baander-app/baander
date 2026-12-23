#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/auth/key_storage.h"
#include "baander/client/auth/member_store.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/platform/log.h"

#include <expected>
#include <memory>
#include <string>

namespace baander::client {

/** What it takes to speak to the server for a stored member. What it refers to has to outlive its users. */
struct MemberAccess
{
    Loop &loop;
    Http &http;
    MemberStore &members;
    KeyStorage &keys;
    Log &log;
    /** The client that the members approved, as the server knows it. */
    std::string oauthClient;
};

/**
 * The API client of one stored member. It stores new tokens before the requests that waited for them are
 * sent, and when the server has ended the sign-in it marks the member as one who has to approve the
 * device again.
 */
class MemberApi
{
public:
    /** Fails with `member_not_found`, `signed_out` without stored tokens, or `key_failed`. */
    static std::expected<std::unique_ptr<MemberApi>, Failure> open(const MemberAccess &access, const std::string &memberId, const Url &server);

    /** The member as they were stored when this was made. */
    const Member &member() const { return member_; }
    ApiClient &client() { return client_; }

    /** The server ended the sign-in and the member is marked. Not emitted when a listener of the store destroyed this. */
    Signal<> signInEnded;

private:
    MemberApi(const MemberAccess &access, Member member);

    /** Otherwise the member has gone, or their tokens belong to a later sign-in, which came with a key of its own. */
    bool isCurrent() const;

    MemberStore &members_;
    Log &log_;
    Member member_;
    ApiClient client_;
    Scope scope_;
};

} // namespace baander::client
