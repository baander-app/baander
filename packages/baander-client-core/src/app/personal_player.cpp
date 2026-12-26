#include "baander/client/app/personal_player.h"

#include <algorithm>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr std::string_view kReports = "reports.json";

} // namespace

PersonalPlayer::PersonalPlayer(DevicePlayer &player, AccountSession &account, LiveSocket &socket, LiveUpdates &updates, Storage &storage,
                               Log &log)
    : player_(player), account_(account), socket_(socket), storage_(storage), log_(log)
{
    scope_.connect(account_.profileChanged, [this] { useAccount(); });
    scope_.connect(account_.authenticatedChanged, [this] { useAccount(); });
    scope_.connect(account_.signingOut, [this] {
        // The report that playback here ends needs the session that signing out revokes.
        player_.session().leave();
        if (reports_) reports_->discard();
        if (const auto removed = storage_.remove(kReports); !removed) log_.warning("The waiting reports could not be removed: " + removed.error());
    });
    scope_.connect(socket_.connected, [this] {
        if (reports_) reports_->flush();
    });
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
    if (account.name != reportsOf_) {
        // What the player of the earlier account still reports belongs into that one's queue and entry.
        if (reports_) player_.coordinator().setAccount({});
        reports_.reset();
        reportsOf_ = account.name;
        if (!account.name.empty()) openReports(account.name);
    }
    if (account_.isAuthenticated()) {
        account.api = &account_.api();
        account.socket = &socket_;
        account.user = account_.account().id;
        account.reports = reports_ ? &*reports_ : nullptr;
    }
    player_.coordinator().setAccount(std::move(account));
    if (reports_) reports_->flush();
}

void PersonalPlayer::openReports(const std::string &account)
{
    // The API client is the one of whoever is signed in, and no report may go out for somebody else.
    reports_.emplace(account_.api(), [this, account] { return signedInAs() == account; });
    const auto bytes = storage_.read(kReports);
    // What cannot be read is not replaced.
    if (!bytes) return log_.warning("The waiting reports could not be read: " + bytes.error());
    const auto save = [this, account](const Json &waiting) {
        const auto saved = waiting.items().empty() ? storage_.remove(kReports)
                                                   : storage_.write(kReports, Json::object({{"account", account}, {"reports", waiting}}).dump());
        if (!saved) log_.warning("The waiting reports could not be saved: " + saved.error());
    };
    const Json stored = *bytes ? Json::parse(**bytes).value_or(Json()) : Json();
    const bool isTheirs = stored["account"].string() == account;
    if (*bytes && !isTheirs) save({});
    reports_->keep(isTheirs ? stored["reports"] : Json(), save);
}

void PersonalPlayer::networkChanged()
{
    if (reports_) reports_->networkChanged();
}

} // namespace baander::client
