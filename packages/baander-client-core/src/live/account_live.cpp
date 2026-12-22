#include "baander/client/live/account_live.h"

namespace baander::client {

AccountLive::AccountLive(AccountSession &session, LiveUpdates &updates) : session_(session), updates_(updates)
{
    scope_.connect(session_.authenticatedChanged, [this] {
        // Another account can take the place of this one without a sign-out between.
        updates_.stop();
        follow();
    });
    scope_.connect(session_.profileChanged, [this] { follow(); });
    follow();
}

void AccountLive::pause()
{
    paused_ = true;
    follow();
}

void AccountLive::resume()
{
    paused_ = false;
    follow();
}

void AccountLive::follow()
{
    if (!paused_ && session_.isAuthenticated() && !session_.account().awaitsVerification) updates_.start();
    else updates_.stop();
}

} // namespace baander::client
