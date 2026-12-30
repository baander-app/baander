#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/live/live_updates.h"

#include <functional>
#include <optional>
#include <string>
#include <vector>

namespace baander::client {

/**
 * Says when to read again what a screen shows: when the server has told of a change in one of its
 * families of data, while the screen is shown and nobody holds it. The changes of one operation on the
 * server become one read, reads in a burst keep a distance, and a failed one is repeated with a growing
 * delay.
 *
 * Its owner reports every read it starts, also one that a person asked for.
 */
class ReloadSchedule
{
public:
    /** Both services have to outlive it. */
    ReloadSchedule(Loop &loop, LiveUpdates &live, std::function<void()> read);

    /** Data without a family is read again without a live session too. */
    void follow(std::vector<std::string> families);
    /** Reads this often as well, for data whose changes the server does not announce; 0 ends that. */
    void sampleEvery(seconds interval);

    /** From the start of one read to that of the next, half a second at first. A longer one is for data that no screen shows. */
    void setDistance(milliseconds distance);

    void setShown(bool shown);
    bool isShown() const { return shown_; }
    /** Hold it during a person's unsaved edits and the screen's own writes. */
    void setHeld(bool held);
    bool isHeld() const { return held_; }

    /** Changes on the server are announced, and what has expired is read again. */
    bool isLive() const { return live_.state().ready; }

    /** What is shown is out of date. */
    void expire();
    bool isExpired() const { return expired_; }
    /** The server has newer data, which only a hold keeps from being read. */
    bool isNewerHeld() const { return held_ && expired_; }

    /** With false it leaves what is shown as old as it is. */
    void started(bool again = true);
    /** With false the read is repeated, after `wait` at the earliest. */
    void ended(bool settled, seconds wait = seconds(0));
    /** What is shown was read again, but not the part whose read had failed, so the delay before that one goes on growing. */
    void endedWithoutPart();
    /** The answer of the read will not be shown. */
    void dropped();

    /** isNewerHeld() has another value, which this tells in a later turn of the loop. */
    Signal<> newerHeldChanged;

private:
    bool mayRead() const;
    void update();

    Loop &loop_;
    LiveUpdates &live_;
    std::function<void()> read_;
    std::vector<std::string> families_;
    seconds interval_{0};
    bool shown_ = false;
    bool held_ = false;
    bool expired_ = false;
    bool reading_ = false;
    bool newerHeld_ = false;
    int failures_ = 0;
    milliseconds distance_;
    std::optional<MonotonicTime> lastStart_;
    /** When the read after a failed one may start. */
    MonotonicTime earliest_{};
    Timer collect_;
    Timer sample_;
    Scope scope_;
};

} // namespace baander::client
