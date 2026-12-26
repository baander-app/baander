#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/members/active_member.h"
#include "baander/client/members/member_live_sessions.h"
#include "baander/client/members/send_arbitrator.h"
#include "baander/client/members/watch_together.h"
#include "baander/client/members/watch_together_access.h"
#include "baander/client/members/watch_together_reporter.h"
#include "baander/client/playback/device_players.h"
#include "baander/client/playback/playback_adapter.h"
#include "baander/client/playback/playback_coordinator.h"

#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * Has the players of a shared device play for the member who uses it. Every member can send playback to the
 * device, and what plays belongs to one of them: their account pays for it and their history has it. It ends
 * with their turn.
 *
 * A group that watches together lasts while its starter uses the device. The exclusions of its reports are
 * those of the title that plays, whoever started it, and otherwise those of the page that is open.
 *
 * It can be off, while the device plays for an account that is no member of it.
 */
class HouseholdPlayback
{
public:
    /** All of them outlive it. */
    struct Parts
    {
        Loop &loop;
        MemberLiveSessions &sessions;
        ActiveMember &active;
        SendArbitrator &sends;
        WatchTogether &group;
        WatchTogetherReporter &reporter;
        WatchTogetherAccess &access;
        const DevicePlayers &players;
        /** What carries out the commands of the members' sessions. */
        PlaybackAdapter &commands;
        PlaybackCoordinator &coordinator;
        /** The app shows the pages of the member beside the music, so that only a video covers them. */
        bool showsPagesBesideMusic = false;
    };

    explicit HouseholdPlayback(const Parts &parts);
    ~HouseholdPlayback();
    HouseholdPlayback(const HouseholdPlayback &) = delete;
    HouseholdPlayback &operator=(const HouseholdPlayback &) = delete;

    /** While it is off, nobody can send anything here and the coordinator gets its account from somebody else. */
    void setOn(bool on);
    /** While the app shows no picture, every send is refused as busy: nobody would see it or the question about it. */
    void setShowsPicture(bool shows);

    /** Calls `start` once it is known which members of a group can see the title, at once without a group. */
    void beforeStart(const VideoRequest &title, std::function<void()> start);
    void playVideo(const VideoRequest &request);
    /** The page of this `movie`, `series` or `episode` is open. */
    void look(std::string_view titleKind, std::string_view titleId);

    /** Hands the device to the starter of the group that has begun, which ends when they cannot take over. */
    void beginGroup(MemberDone done);

    /** Closes the video player. False when a PIN is due first, which SendArbitrator then has. */
    bool leavePlayer();
    /** False for a wrong one. The right one closes a player that was to be left. */
    bool enterPin(std::string_view pin);
    /** The device asked for the PIN of this member, or they have none. */
    void memberPicked(std::string_view memberId);

    /**
     * Ends what plays and tells the server for every member that the device is gone, for the end of the app or
     * while it sleeps. `done` follows the answers.
     */
    void suspend(std::function<void()> done);
    /** The members can send playback to the device again. What played before does not go on. */
    void resume();

private:
    struct Page
    {
        std::string titleKind;
        std::string titleId;

        friend bool operator==(const Page &, const Page &) = default;
    };

    void givePlayer(const std::string &memberId);
    void followReceiving();
    /** Plays for the member who uses the device, with the session they have now. */
    void followMember();
    void followPlayers();
    std::optional<PlayingMedia> playing() const;
    void goOn(const PlayingMedia &earlier);

    const Parts parts_;
    GatedPlaybackAdapter player_;
    bool on_ = true;
    bool showsPicture_ = true;
    /** Of the coordinator's account, whose client it keeps alive. */
    std::shared_ptr<MemberLiveSession> session_;
    Page page_;
    /** What the open video player shows. */
    std::optional<Page> title_;
    Scope scope_;
};

} // namespace baander::client
