#include "baander/client/app/personal_player.h"

#include <algorithm>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

PersonalPlayer::PersonalPlayer(DevicePlayer &player, AccountSession &account, LiveSocket &socket, LiveUpdates &updates)
    : player_(player), account_(account), socket_(socket)
{
    scope_.connect(account_.profileChanged, [this] { useAccount(); });
    scope_.connect(account_.authenticatedChanged, [this] { useAccount(); });
    // The report that playback here ends needs the session that signing out revokes.
    scope_.connect(account_.signingOut, [this] { player_.session().leave(); });
    scope_.connect(updates.stopped, [this] { player_.coordinator().handleSessionEnded(); });
    scope_.connect(updates.changed, [this](const std::vector<std::string> &families) {
        if (std::ranges::contains(families, std::string("preferences"))) player_.players().music.refreshPreferences();
    });
    useAccount();
}

void PersonalPlayer::useAccount()
{
    PlaybackAccount account;
    if (account_.isAuthenticated()) {
        account.api = &account_.api();
        account.socket = &socket_;
        account.user = account_.account().id;
        if (!account.user.empty()) account.name = account_.api().server().origin() + " " + account.user;
    }
    player_.coordinator().setAccount(std::move(account));
}

} // namespace baander::client
