#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/media/delivery.h"
#include "baander/client/platform/player.h"

#include <cstdint>
#include <expected>
#include <functional>
#include <map>
#include <memory>
#include <optional>
#include <set>
#include <string>
#include <vector>

namespace baander::client {

/**
 * Where the tracks of a queue play from. The server answers for each track with a signed address or
 * says that it encodes the track. An encode takes the member's token and a new proof with every
 * request, which a player cannot make, so its bytes are requested here, into a buffer of the player,
 * once the player wants them. A running encode has no byte ranges.
 *
 * Under a limit a track with more bits comes as an encode, for which the server is not asked how its file plays.
 * A server that makes none is asked for the file after all.
 *
 * A file of a book or an episode, whose `kind` is `spoken`, always has an address. The server may have to copy its
 * sound first, or to convert it, which can take minutes: the answer waits for that.
 */
class TrackSources
{
public:
    /** Why a track cannot play now. */
    struct Refusal
    {
        std::string message;
        /** The server's code. */
        std::string reason;
        /** Asking again may help: no answer came, or the server is busy or failing. */
        bool temporary = false;
        /** It will help once the server is back, which has gone. */
        bool outage = false;
        /** The reason lies in the track, so that the server may well play another one. */
        bool ofTrack = false;
    };

    /** The signed address of the track; empty for an encode. */
    using Address = std::expected<std::string, Refusal>;
    using Callback = std::function<void(const Address &)>;

    TrackSources(Loop &loop, Player &player, DestinationCapabilities capabilities);

    /** Another member's client, which stays alive until it is replaced, or none. */
    void setApiClient(ApiClient *api);
    /** Asks as part of this party from now on; empty for the member alone. */
    void setParty(const std::string &party);

    /**
     * The most kilobits in a second that a track may have from now on; nothing for no limit. Forgets every answer and
     * every encode but those in `read`, and asks again for whoever waits.
     */
    void setLimit(std::optional<int> kilobits, const std::set<BufferId> &read);
    std::optional<int> limit() const { return limit_; }
    /** The track plays with more bits than the limit allows, because the server has nothing smaller. */
    bool exceedsLimit(const std::string &track) const;
    /**
     * Gives the limit up for a track whose encode the server has refused. False when the limit was not the reason
     * for the encode, or was given up for it before. Otherwise resolve() asks for the file.
     */
    bool liftLimit(const std::string &track);

    /** Whether resolve() has an answer that is good for another minute. */
    bool isKnown(const std::string &track, double start = 0) const;
    /** Takes a track of the queue. Calls back at once when the answer is known. A spoken file has to play from `start`. */
    void resolve(const Json &track, Callback done, double start = 0);
    /** The server converted this spoken file when it gave the address, which therefore plays from the beginning only. */
    bool isConverting(const std::string &track) const;
    /** Whoever waits for the server to copy or convert a spoken file waits no longer. */
    void stopPreparing();
    /** Forgets the answer, and whoever waits for one. Returns whether the address had expired. */
    bool forget(const std::string &track);
    /** The track's own file does not play here, so that an encode is asked for from now on. */
    void refuseFile(const std::string &track);
    /** The player takes the file after all. */
    void acceptFile(const std::string &track) { refusedFiles_.erase(track); }

    /** The encode has arrived whole. */
    bool isWhole(const std::string &track) const;
    /** Why the encode did not arrive. */
    const Failure *failure(const std::string &track) const;
    /** The server does not encode this track: it converts none, or the file or the access to it is missing. */
    bool isRefused(const std::string &track) const;
    /** The buffer to play the encode from: the one there is, unless that has failed. */
    BufferId buffer(const std::string &track);
    /** Drops what has arrived of the encode, so that the next buffer() begins again. */
    void dropEncode(const std::string &track);
    /** Requests the encode of a buffer. The latest four stay, and all that items still read. */
    void fill(BufferId id, const std::set<BufferId> &read);
    /** The player could not keep the bytes. */
    void lose(BufferId id);
    void announceProgress(BufferId id);

    /** The server said how the track plays. */
    Signal<const std::string &> resolved;
    /** Bytes of the encode arrived, or the server asked to wait for a free slot. */
    Signal<const std::string &> progressed;
    /** The answer for this spoken file waits until the server has copied or converted it. */
    Signal<const std::string &> preparing;

private:
    struct Answer
    {
        std::optional<std::string> address;
        std::optional<WallTime> expires;
        /** The number of the running request; 0 without one. */
        std::uint64_t request = 0;
        std::vector<Callback> waiting;
        /** The bits of the track's file in a second; 0 when unknown. */
        double bitrate = 0;
        /** What plays from the address has more bits than the limit allows. */
        bool exceeds = false;
        bool spoken = false;
        /** From where whoever waits for a spoken file wants to play it. */
        double start = 0;
        bool converting = false;
        /** The server has refused the copy that it was to make. */
        bool copyFailed = false;
        std::unique_ptr<Timer> again;
        Connection copy;
    };

    struct Encode
    {
        std::string track;
        BufferId buffer = 0;
        bool wanted = false;
        bool whole = false;
        /** It was requested within a limit. */
        bool limited = false;
        std::optional<Failure> failure;
        /** When the wait for a free slot ends. */
        MonotonicTime patience{};
        std::unique_ptr<Timer> retry;
        Connection request;
    };

    void resolve(const std::string &track, double bitrate, Callback done);
    /** A track without a known bitrate is above every limit. */
    bool isAboveLimit(double bitrate) const;
    /** The server has not refused to make an encode of this track within the limit. */
    bool servesLimit(const std::string &track) const { return servesLimit_ && !lifted_.contains(track); }
    void answered(const std::string &track, std::uint64_t request, const std::expected<Delivery, Failure> &delivery);
    void negotiate(const std::string &track, Answer &answer);

    void resolveSpoken(const std::string &file, double start, Callback done);
    void answeredSpoken(const std::string &file, Answer &answer, const std::expected<Delivery, Failure> &delivery);
    void awaitCopy(const std::string &file, Answer &answer, const std::string &address);
    void copyAnswered(const std::string &file, const std::string &address, const ApiAnswer &answer);
    void askLater(const std::string &file, Answer &answer, milliseconds delay);
    void settleSpoken(const std::string &file, const Address &address, bool converting = false);
    std::vector<Encode>::iterator find(const std::string &track);
    std::vector<Encode>::const_iterator find(const std::string &track) const;
    std::vector<Encode>::iterator find(BufferId id);
    void request(BufferId id);
    void arrived(BufferId id, const ApiAnswer &answer);
    void fail(Encode &encode, Failure failure);
    void drop(std::vector<Encode>::iterator encode);
    void dropEncodes(const std::set<BufferId> &read = {});

    Loop &loop_;
    Player &player_;
    DestinationCapabilities capabilities_;
    ApiClient *api_ = nullptr;
    std::string party_;
    std::optional<int> limit_;
    /** False once the server has shown that it makes no encodes, so that no other track is asked for in vain. */
    bool servesLimit_ = true;
    /** The tracks that the limit was given up for, and whether the reason lies in the server and not in the track. */
    std::map<std::string, bool> lifted_;
    std::map<std::string, Answer> answers_;
    std::uint64_t lastRequest_ = 0;
    std::set<std::string> refusedFiles_;
    /** In the order in which the player wanted them. */
    std::vector<Encode> encodes_;
    BufferId lastBuffer_ = 0;
    /** Ends with each client. */
    Scope asking_;
};

} // namespace baander::client
