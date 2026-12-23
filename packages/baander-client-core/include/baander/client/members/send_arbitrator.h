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

/** What a member was at when another one took over. */
struct InterruptedPlayback
{
    std::string member;
    std::string name;
    /** Null when their session held nothing. */
    Json media;
    double position = 0;
    /** What the choice to go on with it says. */
    std::string resumeText;

    friend bool operator==(const InterruptedPlayback &, const InterruptedPlayback &) = default;
};

/** A send was let in and did not play. */
struct SendFailure
{
    /** The sender's name. */
    std::string name;
    std::string message;
    /** Nothing once that member is no longer signed in here. */
    std::optional<InterruptedPlayback> interrupted;

    friend bool operator==(const SendFailure &, const SendFailure &) = default;
};

/** The PIN that somebody has to enter before the player closes. */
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
 */
class SendArbitrator
{
public:
    static constexpr seconds kAnswerTime{30};

    SendArbitrator(Loop &loop, MemberStore &members, ActiveMember &active, MemberLiveSessions &sessions, PinStore &pins, WatchTogether &group);

    /** While the device does not receive, every send is refused as busy, the one that is asked about included. */
    void setReceiving(bool receiving);

    std::optional<SendQuestion> question() const;
    /** Without a question, which may have ended meanwhile, this and decline() are false. */
    bool accept();
    bool decline();

    /** Stays until it is dismissed, another send plays or the interrupted member goes on. */
    const std::optional<SendFailure> &failure() const { return failure_; }
    void dismissFailure();
    /** Dismisses the failure and gives the device back to the interrupted member. False without one. */
    bool resume();

    /**
     * The player is about to close. False when the member came in by a send, which does not ask for a PIN, and
     * has one: it is due now.
     */
    bool leavePlayer();
    const std::optional<DuePin> &duePin() const { return pin_; }
    /** True lets the player close. */
    bool enterPin(std::string_view pin);
    /** Nobody enters the PIN, so the player stays open. */
    void cancelPin();
    /** The member was picked at the device, which asked for their PIN. */
    void memberPicked(std::string_view memberId);

    /** Also follows each second that a question is open. */
    Signal<> questionChanged;
    Signal<> failureChanged;
    Signal<> pinChanged;
    /** A send plays or asks now, so the screen has to be on. */
    Signal<> wanted;
    /** The interrupted member uses the device again. Nothing plays by itself. */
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
    std::optional<InterruptedPlayback> playbackOf(const std::string &memberId) const;

    Loop &loop_;
    MemberStore &members_;
    ActiveMember &active_;
    MemberLiveSessions &sessions_;
    PinStore &pins_;
    WatchTogether &group_;

    bool receiving_ = true;
    std::optional<Send> send_;
    std::optional<SendFailure> failure_;
    /** The member who came in by a send and whose PIN nobody has entered. */
    std::string unverified_;
    std::optional<DuePin> pin_;
    /** Ends the question, and after a yes the wait for the `prepare`. */
    Timer deadline_;
    Timer tick_;
    Scope scope_;
};

} // namespace baander::client
