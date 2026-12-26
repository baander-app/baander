#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/media/viewing_progress.h"
#include "baander/client/members/offline_report_queue.h"
#include "baander/client/party/party_client.h"
#include "baander/client/party/party_playback.h"
#include "baander/client/playback/device_party_player.h"
#include "baander/client/playback/device_players.h"
#include "baander/client/playback/playback_commands.h"
#include "baander/client/playback/session_client.h"

#include <functional>
#include <map>
#include <optional>
#include <string>

namespace baander::client {

/** Whom this device plays for. */
struct PlaybackAccount
{
    /** Stays alive until another account takes its place; none for nobody. */
    ApiClient *api = nullptr;
    /** For the account's playback session and its parties, which a device without a socket takes no part in. */
    LiveSocket *socket = nullptr;
    /** Names the queue and the preferences that this device keeps for the account; empty until it is known. */
    std::string name;
    /** The public user ID, by which the parties name the account. */
    std::string user;
    /** The listener starts what plays here. A box that only plays what it is sent has no part in a session. */
    bool local = true;
    /** Holds the reports of what the account watches and hears while they cannot go out. Without it nothing waits for a connection. */
    OfflineReportQueue *reports = nullptr;

    friend bool operator==(const PlaybackAccount &, const PlaybackAccount &) = default;
};

/** Sends a report of what plays for its account. `done` hears whether it is settled or in the account's queue. */
void sendProgress(const PlaybackAccount &account, const ProgressReport &report, std::function<void(bool taken)> done);

/** The menus of a disc, which only some apps can show. */
struct DiscMenus
{
    /** Shows the menu of the disc that this video is on. `request` is a new id for it. */
    std::function<void(const std::string &videoId, const std::string &request)> open = [](const std::string &, const std::string &) {};
    std::function<void()> close = [] {};
};

/**
 * Decides which player of this device plays, and for which account: a start ends what plays until then,
 * whether music, a radio station or a video, and asks the PlaybackAuthority first, so that another device
 * or a party that has playback gets it instead. It also holds what is on the screen of the video player.
 *
 * A listener may call this object or destroy it.
 */
class PlaybackCoordinator
{
public:
    /** What decides about playback besides the players. They outlive the coordinator. */
    struct Parts
    {
        PlaybackCommands &commands;
        PlaybackSessionClient &session;
        PartyClient &parties;
        DevicePartyPlayer &partyPlayer;
        PartyPlayback &party;
    };

    PlaybackCoordinator(Loop &loop, const DevicePlayers &players, const Parts &parts, DiscMenus discMenus = {});

    const PlaybackAccount &account() const { return account_; }
    /** Whether it is the account that is set now, also after it signed in again. */
    bool isSameAccount(const PlaybackAccount &account) const;
    /**
     * Plays for this account from now on. A video goes on when it is the one from before, whose name or
     * connection only became known; another one finds nothing playing, and the queue it has on this device.
     */
    void setAccount(PlaybackAccount account);
    /** The client or the socket of the account is gone. The account stays, but nothing can be told to the server. */
    void forgetClient();
    /** The account's live session ended without the socket reporting it. */
    void handleSessionEnded();
    /** Ends playback for good. `done` follows once the account's session knows of it. */
    void shutDown(std::function<void()> done);

    /** Plays a video in place of what plays now. */
    void playVideo(const VideoRequest &request);
    /**
     * Opens a disc of a film at its menu: the disc of `discVideoId`, or the one the film is on when it is empty. `extras`
     * holds the titles of the disc's other videos by their id.
     */
    void openDiscMenu(const VideoRequest &film, std::map<std::string, std::string> extras = {}, const std::string &discVideoId = {});
    /** What the menu of the open disc plays. */
    void playDiscTitle(const VideoRequest &title);
    /** Plays the film of the open menu without the menu. */
    void playDiscFilm();
    /** Carries out what was held back, or was left to this device. */
    void play(const PlaybackIntent &intent);

    /** The video player is on the screen: with a video, the menu of its disc, or the reason why neither plays. */
    bool isVideoOpen() const { return shown_.open; }
    const std::string &videoTitle() const { return shown_.title; }
    /** Why the video does not play, or empty. */
    const std::string &videoError() const { return shown_.error; }
    /** The video player shows what a party watches. */
    bool showsParty() const { return parts_.partyPlayer.hasVideo(); }
    /** Closes the video player. A party goes on, and the member comes back to it with backToParty(). */
    void leaveVideo();
    void retryVideo();

    /** The state of the video player above. */
    Signal<> changed;

private:
    struct Shown
    {
        bool open = false;
        std::string title;
        std::string error;

        friend bool operator==(const Shown &, const Shown &) = default;
    };

    struct Disc
    {
        VideoRequest film;
        std::map<std::string, std::string> extras;
    };

    /** Tells the listeners once what a whole action or event changed, when it is over. */
    class Update
    {
    public:
        explicit Update(PlaybackCoordinator &coordinator) : coordinator_(coordinator) { ++coordinator_.updates_; }
        ~Update() { coordinator_.endUpdate(); }
        Update(const Update &) = delete;
        Update &operator=(const Update &) = delete;

    private:
        PlaybackCoordinator &coordinator_;
    };

    void endUpdate();
    void followPlayers();
    void followSession();
    void followParty();

    /** Hands the account to everything that plays for it. */
    void bind();
    void leaveAccount(std::function<void()> done = {});
    void reset();
    /** Whether somebody else has playback and takes the start of this video, or holds it back. */
    bool isTaken(const VideoRequest &request, std::function<void()> start) const;
    /** Ends the music and shows the video player. */
    void show(const std::string &title);
    void showParty();
    void closeVideo();
    void closeDisc();

    Loop &loop_;
    const DevicePlayers players_;
    const Parts parts_;
    const DiscMenus discMenus_;
    PlaybackAccount account_;
    std::optional<Disc> disc_;
    Shown shown_;
    /** What the listeners know. */
    Shown told_;
    int updates_ = 0;
    Scope scope_;
};

} // namespace baander::client
