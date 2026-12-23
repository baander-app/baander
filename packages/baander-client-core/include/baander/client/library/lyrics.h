#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/own_changes.h"
#include "baander/client/library/resource.h"
#include "baander/client/media/lyrics.h"

#include <functional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/**
 * The lyrics of a song get `lines`, each with `timestamp`, `timeText` and `content`, when they are timed,
 * and `hasText`, which is false for a song that has none, as an instrumental one.
 */
void describeLyrics(Json &lyrics);
/** A result of a search gets `detailText`, whose it is and how long, and `excerpt`, how it begins. */
void describeLyricsResult(Json &result);

/** Finds lyrics at LRCLIB and stores them with a song. The server lets administrators do so. */
class LyricsFinder
{
public:
    using Report = OwnChanges::Report;

    /** Both have to outlive it. */
    LyricsFinder(Loop &loop, ApiClient &api) : loop_(loop), api_(api), changes_(loop, api) {}

    void follow(Resource &resource, Scope &scope) { changes_.follow(resource, scope); }

    /** `rows` of results. The connection ends the search. */
    [[nodiscard]] Connection search(std::string_view words, Report report);
    /** Looks the song up. The value has `found`, and a `message` for the member. */
    void fetch(const std::string &song, Report report);
    /** Stores a result of the search with the song. */
    void apply(const std::string &result, const std::string &song, Report report);

private:
    void store(ApiRequest request, std::string message, std::string sentence, Report report);

    Loop &loop_;
    ApiClient &api_;
    OwnChanges changes_;
};

/** The lyrics of the song that plays, and the line that is being sung. */
class PlayingLyrics
{
public:
    enum class State { Idle, Loading, Ready, Empty, Error };

    explicit PlayingLyrics(Loop &loop) : loop_(loop) {}

    /** Another member's client, which stays alive until it is replaced, or none. */
    void setApiClient(ApiClient *api);

    /** Reads the lyrics of this song. No song has none. */
    void load(std::string_view song);
    void reload();
    void clear() { load({}); }
    /** In seconds. */
    void setPosition(double position);

    const std::string &song() const { return song_; }
    State state() const { return state_; }
    const std::string &errorMessage() const { return errorMessage_; }
    const std::string &plain() const { return plain_; }
    const std::string &synced() const { return synced_; }
    const std::string &source() const { return source_; }
    bool isInstrumental() const { return instrumental_; }
    const std::vector<LyricLine> &lines() const { return lines_; }
    double position() const { return position_; }
    /** -1 before the first line. */
    int currentLine() const { return lyricLineAt(lines_, position_); }

    /** The song, the state or the lyrics have changed. */
    Signal<> changed;

private:
    void ask();
    void forget();
    void take(const Json &lyrics);
    void answered(const ApiAnswer &answer);

    Loop &loop_;
    ApiClient *api_ = nullptr;
    std::string song_;
    State state_ = State::Idle;
    std::string errorMessage_;
    std::string plain_;
    std::string synced_;
    std::string source_;
    bool instrumental_ = false;
    std::vector<LyricLine> lines_;
    double position_ = 0;
    /** The request on its way. */
    Connection asking_;
};

} // namespace baander::client
