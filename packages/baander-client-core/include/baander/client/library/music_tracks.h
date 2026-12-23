#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"

#include <cstddef>
#include <expected>
#include <functional>
#include <memory>
#include <optional>
#include <string>

namespace baander::client {

/** What a person wants to hear. */
struct MusicChoice
{
    enum class What { Song, Album, Artist, Songs };

    What what = What::Songs;
    /** The song, album or artist, as a list or its page has it. */
    Json item{};
    /** The songs of a list. An album or an artist without them is read. */
    Json::Array songs{};
    /** Of a list: the name and the id under which a queue shows it, and what its songs do not say themselves. */
    std::string name{};
    std::string sourceId{};
    Json from{};
    /** The song to begin with: its place in `songs`, or its id. */
    std::optional<std::size_t> index{};
    std::string songId{};
    bool shuffled = false;
    /** The tracks join the queue that plays. */
    bool queued = false;
};

/**
 * Turns what a person wants to hear into the tracks of a queue: it reads the songs of an album and every
 * part of an artist's, leaves out the ones that cannot be played, and says where the chosen one is.
 *
 * A play whose songs are being read ends as `overtaken` when the person asks to play something else.
 */
class MusicTracks
{
public:
    /** `sourceId`, `name`, `tracks`, `index` of the first one to play, and `notice`, a sentence to show or nothing. */
    using Report = std::function<void(std::expected<Json, Failure>)>;

    /** The longest queue a playback session takes. */
    static constexpr std::size_t kLongestQueue = 10'000;

    /** Both have to outlive it. */
    MusicTracks(Loop &loop, ApiClient &api) : loop_(loop), api_(api) {}

    /** Reports at once when the songs are there already. The connection ends a read. */
    [[nodiscard]] Connection collect(MusicChoice choice, Report report);

private:
    struct Reading;

    void read(const std::shared_ptr<Reading> &reading);
    void answered(const std::shared_ptr<Reading> &reading, const ApiAnswer &answer);

    Loop &loop_;
    ApiClient &api_;
    /** The play whose songs are being read. */
    std::weak_ptr<Reading> playing_;
    Scope scope_;
};

} // namespace baander::client
