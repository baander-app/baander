#pragma once

#include "baander/client/auth/member_store.h"
#include "baander/client/base/json.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/members/active_member.h"
#include "baander/client/members/member_live_sessions.h"
#include "baander/client/members/pin_store.h"
#include "baander/client/members/watch_together.h"
#include "baander/client/playback/playback_queue.h"
#include "baander/client/playback/video_playback.h"

#include <cstdint>
#include <functional>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** Somebody sent playback to a device that another member uses. */
struct SendQuestion
{
    /** The sender's id and name. */
    std::string member;
    std::string name;
    std::string title;
    std::string message;
    /** Until the answer is no. */
    seconds left{0};

    friend bool operator==(const SendQuestion &, const SendQuestion &) = default;
};

/** What plays on the device and where it is. */
struct PlayingMedia
{
    /** In the playback protocol's form. */
    Json media;
    double position = 0;
    /** What starts it again: the request of a video, the queue that the song is in, or the speed of a book or an episode. */
    std::optional<VideoRequest> video{};
    QueueState queue{};
    double rate = 1;

    friend bool operator==(const PlayingMedia &, const PlayingMedia &) = default;
};

/** What a member was at when another one took over. */
struct InterruptedPlayback
{
    std::string member;
    std::string name;
    PlayingMedia playing;
    /** What the choice to go on with it says. */
    std::string resumeText;
    /** They had come in by a send themselves, and nobody has entered their PIN. */
    bool owesPin = false;

    friend bool operator==(const InterruptedPlayback &, const InterruptedPlayback &) = default;
};

/** A send was let in and did not play. */
struct SendFailure
{
    /** The sender's name. */
    std::string name;
    std::string message;
    /** Nothing when nothing played, and once that member is no longer signed in here. */
    std::optional<InterruptedPlayback> interrupted;

    friend bool operator==(const SendFailure &, const SendFailure &) = default;
};

/** The PIN that somebody has to enter before the pages of its member show. */
struct DuePin
{
    std::string member;
    std::string name;
    /** Why the last one was refused. */
    std::string message;
    /** No PIN is taken for so long. */
    seconds lockedFor{0};

    friend bool operator==(const DuePin &, const DuePin &) = default;
};

/**
 * Decides at a shared device what a send from another device does. It plays at once for the member who uses
 * the device, for one who watches together with them, and where nobody uses it. For anybody else the people at
 * the device are asked, and a yes makes the sender the member who uses it.
 *
 * The server holds the sender's transfer until its `prepare` is answered. It drops the command when the
 * session moves on to another revision, so a question ends with that revision too.
 *
 * A send opens only the player. Nobody has entered the PIN of a sender who has one, so it is due as soon as no
 * player covers their pages any more: when it is to be left, when what it played has ended, and when nothing
 * came of the send.
 */
class SendArbitrator
{
public:
    static constexpr seconds kAnswerTime{30};

    SendArbitrator(Loop &loop, MemberStore &members, ActiveMember &active, MemberLiveSessions &sessions, PinStore &pins, WatchTogether &group);

    /** While the device does not receive, every send is refused as busy, the one that is asked about included. */
    void setReceiving(bool receiving);
    /** Tells what plays on the device, where a member can start something without their session. */
    void setPlaying(std::function<std::optional<PlayingMedia>()> playing) { playing_ = std::move(playing); }

    std::optional<SendQuestion> question() const;
    /** Without a question, which may have ended meanwhile, this and decline() are false. */
    bool accept();
    bool decline();

    /** Stays until it is dismissed, another send plays, the interrupted member goes on or nobody uses the device any more. */
    const std::optional<SendFailure> &failure() const { return failure_; }
    void dismissFailure();
    /** Dismisses the failure and gives the device back to the interrupted member. False without one. */
    bool resume();

    /** Whether a player covers the pages of the member who uses the device. */
    void setPlayerOpen(bool open);
    /** The member came in by a send and has a PIN that nobody has entered, so the app shows no page of theirs. */
    bool showsOnlyPlayer() const { return onlyPlayer_; }
    /** The player is about to close. False when the PIN is due first. */
    bool leavePlayer();
    const std::optional<DuePin> &duePin() const { return pin_; }
    /** True lets the player close. */
    bool enterPin(std::string_view pin);
    /** Nobody enters the PIN. An open player stays, and without one nobody uses the device any more. */
    void cancelPin();
    /** The member was picked at the device, which asked for their PIN. */
    void memberPicked(std::string_view memberId);

    /** Also follows each second that a question is open. */
    Signal<> questionChanged;
    Signal<> failureChanged;
    /** Also when showsOnlyPlayer() has changed. */
    Signal<> pinChanged;
    /** A send plays or asks now, so the screen has to be on. */
    Signal<> wanted;
    /** The interrupted member uses the device again, so that what they were at can go on. */
    Signal<const InterruptedPlayback &> resumed;

private:
    using Answer = std::function<void(std::string_view reason)>;

    /** The send that the device is occupied with, from the question until its `prepare` is over. */
    struct Send
    {
        std::string member;
        std::string name;
        std::string commandId;
        std::int64_t revision = 0;
        WallTime expiresAt{};
        std::string message;
        Answer answer;
        bool accepted = false;
        std::optional<InterruptedPlayback> interrupted{};
    };

    void follow(const std::string &memberId);
    void receive(const std::string &memberId, const PlaybackCommand &command, Answer answer);
    void ask(const Member &sender, const PlaybackCommand &command, Answer answer);
    void letIn(const std::string &memberId, const Answer &answer);
    /** Releases the starter of a group too, who can be another one than the member who uses the device. */
    void handOver(const std::string &memberId, const std::string &starter, MemberDone done);
    bool refuse(std::string_view reason);
    /** The sender's session no longer waits for an answer. */
    void lapse();
    void fail(std::string_view reason);
    /**
     * Nobody uses the device any more, so whoever comes next has to be chosen: neither an accepted send nor what it
     * interrupted gives the device to a member.
     */
    void forget();
    std::optional<InterruptedPlayback> playbackOf(const std::string &memberId) const;
    std::optional<PlayingMedia> playingOf(const std::string &memberId) const;
    /** The send of the member who came in by it has not reached the player yet. */
    bool isStarting() const;
    /** Finds out whether the PIN is due. */
    void checkPin();

    Loop &loop_;
    MemberStore &members_;
    ActiveMember &active_;
    MemberLiveSessions &sessions_;
    PinStore &pins_;
    WatchTogether &group_;

    bool receiving_ = true;
    std::optional<Send> send_;
    std::optional<SendFailure> failure_;
    std::function<std::optional<PlayingMedia>()> playing_;
    /** The member who came in by a send and whose PIN nobody has entered. */
    std::string unverified_;
    bool playerOpen_ = false;
    /** Somebody wants to leave the open player. */
    bool leaving_ = false;
    bool onlyPlayer_ = false;
    std::optional<DuePin> pin_;
    /** Ends the question, and after a yes the wait for the `prepare`. */
    Timer deadline_;
    Timer tick_;
    Scope scope_;
};

} // namespace baander::client
