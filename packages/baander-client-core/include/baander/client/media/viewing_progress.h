#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"

#include <cstdint>
#include <deque>
#include <functional>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** What a member watches, as the server's history names it. */
struct WatchedTitle
{
    std::string videoId;
    /** `movie`, `episode` or `extra` */
    std::string titleKind;
    std::string titleId;
    std::string sourceGeneration;
};

struct ProgressReport
{
    std::string videoId;
    Json body;

    friend bool operator==(const ProgressReport &, const ProgressReport &) = default;
};

/** The place a member was at in a title, observed at this time. The action is `progress`, `pause`, `seek` or `end`. */
ProgressReport progressReport(const WatchedTitle &title, std::string_view action, double positionSeconds, WallTime at);

/** Where the reports about a video go. */
std::string progressPath(std::string_view videoId);
/** The request that sends a report for its member. */
ApiRequest progressRequest(const ProgressReport &report);
/**
 * Whether the server has taken a report or refused it for good. A refused one would never succeed later and would
 * hold back every report after it, unless the reason lies in the sign-in, in the clock or the address of this
 * device, or in a server that is busy or away. An answer that is not the server's own says nothing about the report.
 */
bool settlesReport(const ApiAnswer &answer);
/** Sends a report for the member of this client. `done` hears whether it is settled. */
void sendProgress(ApiClient *api, const ProgressReport &report, std::function<void(bool taken)> done);

/**
 * Reports how far a member watched: after every 30 seconds of played time and on a pause, a seek and
 * the end. A report keeps the time of its observation. One that was not taken stays at the head of the
 * queue, so the server gets them in order, and is sent again with the next report or when the client is
 * online again.
 */
class ViewingProgress
{
public:
    static constexpr milliseconds kInterval{30'000};

    /** Sends one report. `done` may be called at once, with whether the server took the report. */
    using Sender = std::function<void(const ProgressReport &report, std::function<void(bool taken)> done)>;

    ViewingProgress(Loop &loop, Sender sender) : loop_(loop), sender_(std::move(sender)) {}

    /** Reports of the title before stay queued. Without a video nothing is reported. */
    void watch(WatchedTitle title);
    void setOnline(bool online);

    /** Counts the time since the last call as played when the video played at both. */
    void tick(double positionSeconds, bool playing, WallTime now);
    /** The action is `progress`, `pause`, `seek` or `end`. */
    void report(std::string_view action, double positionSeconds, WallTime now);

    void flush();
    /** Forgets the queued reports and the one on its way; the next ones are of another account. */
    void discardPending();
    const std::deque<ProgressReport> &pending() const { return pending_; }

    Signal<const ProgressReport &> reported;

private:
    void answered(std::uint64_t id, bool taken);

    Loop &loop_;
    Sender sender_;
    WatchedTitle title_;
    bool online_ = true;

    std::deque<ProgressReport> pending_;
    /** The report on its way, 0 for none. */
    std::uint64_t sending_ = 0;
    std::uint64_t lastSent_ = 0;

    std::optional<WallTime> lastTick_;
    std::optional<WallTime> lastReport_;
    bool wasPlaying_ = false;
    milliseconds played_{0};
    Scope scope_;
};

} // namespace baander::client
