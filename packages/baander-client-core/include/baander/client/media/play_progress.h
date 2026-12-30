#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/time.h"

#include <algorithm>
#include <cmath>
#include <cstdint>
#include <deque>
#include <functional>
#include <optional>
#include <string_view>
#include <utility>

namespace baander::client {

/**
 * Reports how far a member came in a title: after every 30 seconds of played time and on a pause, a seek and
 * the end. A report keeps the time of its observation. One that was not taken stays at the head of the
 * queue, so the server gets them in order, and is sent again with the next report or when the client is
 * online again.
 *
 * `Title` names what plays. Its `Report` is what goes to the server, report() makes one, and isReported() is false
 * for a title whose progress nobody keeps.
 */
template<class Title>
class PlayProgress
{
public:
    using Report = typename Title::Report;

    static constexpr milliseconds kInterval{30'000};

    /** Sends one report. `done` may be called at once, with whether the server took the report. */
    using Sender = std::function<void(const Report &report, std::function<void(bool taken)> done)>;

    PlayProgress(Loop &loop, Sender sender) : loop_(loop), sender_(std::move(sender)) {}

    /** Reports of the title before stay queued. */
    void watch(Title title)
    {
        title_ = std::move(title);
        lastTick_.reset();
        wasPlaying_ = isUnreported_ = false;
        played_ = {};
    }

    void setOnline(bool online)
    {
        online_ = online;
        flush();
    }

    /** Counts the time since the last call as played when the title played at both. */
    void tick(double positionSeconds, bool playing, WallTime now)
    {
        if (lastTick_ && wasPlaying_ && playing) played_ += std::max(milliseconds(0), now - *lastTick_);
        lastTick_ = now;
        wasPlaying_ = playing;
        isUnreported_ = isUnreported_ || playing;
        if (playing && played_ >= kInterval) report("progress", positionSeconds, now);
    }

    /** Reports a pause here if the title has played since the last report, before somebody else has the player or the session. */
    void leave(double positionSeconds, WallTime now)
    {
        if (isUnreported_) report("pause", positionSeconds, now);
    }

    /** The action is `progress`, `pause`, `seek` or `end`. */
    void report(std::string_view action, double positionSeconds, WallTime now)
    {
        if (!title_.isReported() || !std::isfinite(positionSeconds) || positionSeconds < 0) return;
        played_ = {};
        isUnreported_ = false;
        // The server drops a report that has the same time as the one before it.
        if (lastReport_) now = std::max(now, *lastReport_ + milliseconds(1));
        lastReport_ = now;
        const Report made = title_.report(action, positionSeconds, now);
        pending_.push_back(made);
        // A listener may destroy this.
        auto send = scope_.callback([this] { flush(); });
        reported(made);
        send();
    }

    void flush()
    {
        if (!online_ || sending_ != 0 || pending_.empty()) return;
        sending_ = ++lastSent_;
        const Report first = pending_.front();
        sender_(first, scope_.callback([this, id = sending_](bool taken) { answered(id, taken); }));
    }

    /** Forgets the queued reports and the one on its way; the next ones are of another account. */
    void discardPending()
    {
        pending_.clear();
        sending_ = 0;
    }

    const std::deque<Report> &pending() const { return pending_; }

    Signal<const Report &> reported;

private:
    void answered(std::uint64_t id, bool taken)
    {
        if (id != sending_) return;
        sending_ = 0;
        if (!taken) return;
        pending_.pop_front();
        // A sender that answers at once would otherwise send the whole queue inside one call.
        scope_.post(loop_, [this] { flush(); });
    }

    Loop &loop_;
    Sender sender_;
    Title title_;
    bool online_ = true;

    std::deque<Report> pending_;
    /** The report on its way, 0 for none. */
    std::uint64_t sending_ = 0;
    std::uint64_t lastSent_ = 0;

    std::optional<WallTime> lastTick_;
    std::optional<WallTime> lastReport_;
    bool wasPlaying_ = false;
    /** It has played since the last report. */
    bool isUnreported_ = false;
    milliseconds played_{0};
    Scope scope_;
};

} // namespace baander::client
