#include "baander/client/app/personal_player.h"

#include <algorithm>
#include <utility>
#include <vector>

namespace baander::client {

PersonalPlayer::PersonalPlayer(DevicePlayer &player, AccountSession &account, LiveSocket &socket, LiveUpdates &updates, Storage &storage,
                               Log &log)
    : player_(player), account_(account), socket_(socket), reports_(storage, log)
{
    scope_.connect(account_.profileChanged, [this] { useAccount(); });
    scope_.connect(account_.authenticatedChanged, [this] { useAccount(); });
    scope_.connect(account_.signingOut, [this] {
        // These reports need the session that signing out revokes.
        player_.players().spoken.reportPlace();
        player_.players().video.reportPlace();
        player_.session().leave();
        reports_.discard();
    });
    scope_.connect(socket_.connected, [this] { reports_.flush(); });
    scope_.connect(updates.stopped, [this] { player_.coordinator().handleSessionEnded(); });
    scope_.connect(updates.changed, [this](const std::vector<std::string> &families) {
        if (std::ranges::contains(families, std::string("preferences"))) player_.players().music.refreshPreferences();
    });
    useAccount();
}

std::string PersonalPlayer::signedInAs() const
{
    const std::string &user = account_.account().id;
    return !account_.isAuthenticated() || user.empty() ? std::string() : account_.api().server().origin() + " " + user;
}

void PersonalPlayer::useAccount()
{
    PlaybackAccount account;
    account.name = signedInAs();
    if (account.name != reports_.account()) {
        // What the player of the earlier account still reports belongs into that one's queue and entry.
        if (reports_.queue() != nullptr) player_.coordinator().setAccount({});
        reports_.close();
        // The API client is the one of whoever is signed in, and no report may go out for somebody else.
        if (!account.name.empty()) reports_.open(account.name, account_.api(), [this, name = account.name] { return signedInAs() == name; });
    }
    if (account_.isAuthenticated()) {
        account.api = &account_.api();
        account.socket = &socket_;
        account.user = account_.account().id;
        account.reports = reports_.queue();
    }
    player_.coordinator().setAccount(std::move(account));
    reports_.flush();
}

void PersonalPlayer::networkChanged()
{
    reports_.networkChanged();
}

} // namespace baander::client
