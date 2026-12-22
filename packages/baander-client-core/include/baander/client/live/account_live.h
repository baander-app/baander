#pragma once

#include "baander/client/auth/account_session.h"
#include "baander/client/base/scope.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/** Runs LiveUpdates while an account is signed in that the server lets follow changes. */
class AccountLive
{
public:
    AccountLive(AccountSession &session, LiveUpdates &updates);

    LiveUpdates &updates() { return updates_; }

    /** For an app that is about to be suspended. After resume() every family counts as changed. */
    void pause();
    void resume();

private:
    void follow();

    AccountSession &session_;
    LiveUpdates &updates_;
    bool paused_ = false;
    Scope scope_;
};

} // namespace baander::client
