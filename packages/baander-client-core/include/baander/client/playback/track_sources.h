#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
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

    /** Whether resolve() has an answer that is good for another minute. */
    bool isKnown(const std::string &track) const;
    /** Calls back at once when the answer is known. */
    void resolve(const std::string &track, Callback done);
    /** Forgets the answer, and whoever waits for one. Returns whether the address had expired. */
    bool forget(const std::string &track);
    /** The track's own file does not play here, so that an encode is asked for from now on. */
    void refuseFile(const std::string &track);

    /** The server encodes this track. */
    bool isEncoded(const std::string &track) const;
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

private:
    struct Answer
    {
        std::optional<std::string> address;
        std::optional<WallTime> expires;
        /** The number of the running request; 0 without one. */
        std::uint64_t request = 0;
        std::vector<Callback> waiting;
    };

    struct Encode
    {
        std::string track;
        BufferId buffer = 0;
        bool wanted = false;
        bool whole = false;
        std::optional<Failure> failure;
        /** When the wait for a free slot ends. */
        MonotonicTime patience{};
        std::unique_ptr<Timer> retry;
        Connection request;
    };

    void answered(const std::string &track, std::uint64_t request, const std::expected<Delivery, Failure> &delivery);
    std::vector<Encode>::iterator find(const std::string &track);
    std::vector<Encode>::const_iterator find(const std::string &track) const;
    std::vector<Encode>::iterator find(BufferId id);
    void request(BufferId id);
    void arrived(BufferId id, const ApiAnswer &answer);
    void fail(Encode &encode, Failure failure);
    void drop(std::vector<Encode>::iterator encode);
    void dropEncodes();

    Loop &loop_;
    Player &player_;
    DestinationCapabilities capabilities_;
    ApiClient *api_ = nullptr;
    std::string party_;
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
