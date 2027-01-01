#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/media/play_progress.h"
#include "baander/client/members/offline_report_queue.h"
#include "baander/client/playback/music_playback.h"
#include "baander/client/playback/playback_authority.h"
#include "baander/client/playback/spoken_item.h"

#include <expected>
#include <functional>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** A book or an episode that a member listens to. A report names the file and the place in it, which stay right when files are added. */
struct HeardItem
{
    using Report = QueuedReport;

    std::optional<SpokenItem> item;

    bool isReported() const { return item.has_value(); }
    QueuedReport report(std::string_view action, double seconds, WallTime at) const;
};

/** The media of a book or an episode in the playback protocol's form. */
Json spokenMedia(std::string_view publicId);

/**
 * Plays a book or an episode as one item, however many files it has, on the music playback and beside its queue. Times
 * count from the beginning of the item.
 *
 * It tells the server where the member is, as PlayProgress does it. Nothing is told while the server still prepares a
 * file, so the position before stays. The item stays open at its end and closes when something else plays.
 *
 * It carries out what it is told and asks no PlaybackAuthority: SpokenControls and PlaybackCommands decide.
 */
class SpokenPlayer
{
public:
    /** All of them outlive it. */
    SpokenPlayer(Loop &loop, MusicPlayback &music, const PlaybackAuthority &authority);

    /** Another member's client, which stays alive until it is replaced, or none. */
    void setApiClient(ApiClient *api);
    /** Takes the reports for this account from now on, and those that found no queue. */
    void setReports(OfflineReportQueue *reports);
    /** Reports what was heard since the last report, while the item plays on, because the account is about to leave. */
    void reportPlace() { leave(); }
    /** Forgets the reports that found no queue; the next ones are of another account. */
    void discardPending() { progress_.discardPending(); }

    /** Reads what an item has. The last one is kept for a few minutes. */
    void read(const std::string &publicId, std::function<void(const std::expected<SpokenItem, Failure> &)> done);
    using Done = std::function<void(const std::expected<void, Failure> &)>;
    /** Reads the item and opens it. When the listener does something else meanwhile, this fails as `overtaken`. */
    void start(const std::string &publicId, double seconds, double rate, bool paused, Done done = {});
    void open(SpokenItem item, double seconds, double rate, bool paused);
    /** Goes on, from the beginning when the item has ended. */
    void play();
    void pause();
    void seek(double seconds);
    void setRate(double rate);

    const std::optional<SpokenItem> &item() const { return item_; }
    bool isOpen(std::string_view publicId) const { return item_ && item_->publicId == publicId; }
    /** When the last report about the open item was made. */
    std::optional<WallTime> reportedAt() const { return reportedAt_; }
    double position() const { return position_; }
    double rate() const { return rate_; }
    /** `Idle` without an item, and `Paused` at its end. */
    MusicState state() const;
    /** The server still copies or converts the file that is to play. */
    bool isPreparing() const { return item_ && music_.isPreparing(); }

    /** The item, its state or its rate. */
    Signal<> changed;
    /** Another client asks the server from now on, or none, and the one before answers nothing any more. */
    Signal<> clientChanged;
    Signal<> positionChanged;

private:
    /** Lets go of a start that waits for its item. */
    void dropStart();
    void endStart(const std::expected<void, Failure> &outcome);
    void follow(const MusicChange &change);
    void followPosition();
    /** The files in the player are those of the item before when it `isAnother`. */
    void moveTo(double seconds, bool paused, bool isAnother = false);
    /** Reports what was heard since the last report, before the item goes. */
    void leave();

    Loop &loop_;
    MusicPlayback &music_;
    const PlaybackAuthority &authority_;
    ApiClient *api_ = nullptr;
    OfflineReportQueue *reports_ = nullptr;
    PlayProgress<HeardItem> progress_;

    std::optional<SpokenItem> item_;
    double position_ = 0;
    double rate_ = 1;
    /** The next play begins at the beginning. */
    bool ended_ = false;
    std::optional<WallTime> reportedAt_;
    /** The next place that the player reaches is where the member went. */
    bool seeks_ = false;

    std::optional<SpokenItem> read_;
    MonotonicTime readAt_{};
    Done started_;
    /** Ends with each start. */
    Scope starting_;
    /** Ends with each client. */
    Scope asking_;
    Scope scope_;
};

} // namespace baander::client
