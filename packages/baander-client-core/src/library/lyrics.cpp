#include "baander/client/library/lyrics.h"

#include "baander/client/api/fetch.h"
#include "baander/client/api/query.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <utility>

namespace baander::client {

namespace {

constexpr std::size_t kShortestSearch = 2;
constexpr std::size_t kExcerptCharacters = 120;

struct Refusal
{
    std::string_view reason;
    const char *sentence;
};

constexpr auto kRefusals = std::to_array<Refusal>({
    {"song_has_lyrics", "This song already has lyrics. They were left unchanged."},
    {"song_has_no_artist", "This song has no artist, which LRCLIB needs to look up its lyrics."},
    {"song_has_no_length", "This song has no length, which LRCLIB needs to look up its lyrics."},
    {"lrclib_rejected", "LRCLIB rejected the request."},
});

std::string songPath(const std::string &song)
{
    return "/api/songs/" + percentEncoded(song) + "/lyrics";
}

/** In the words of the client, for what the server says of LRCLIB and of the song. */
Failure explained(Failure refused)
{
    if (refused.status == 503) refused.message = "LRCLIB is unavailable. Try again later.";
    if (refused.status == 409) {
        const auto known = std::ranges::find(kRefusals, refused.reason, &Refusal::reason);
        refused.message = known == kRefusals.end() ? "The lyrics request could not be completed." : known->sentence;
    }
    return refused;
}

/** One line of it, cut after some characters. */
std::string excerptOf(std::string_view text)
{
    std::string excerpt;
    std::size_t characters = 0;
    bool space = false;
    for (const char c : trimmed(text)) {
        const bool isSpace = std::string_view(" \t\r\n").contains(c);
        if (isSpace && std::exchange(space, true)) continue;
        if (!isSpace) space = false;
        if ((static_cast<unsigned char>(c) & 0xC0) != 0x80 && characters++ == kExcerptCharacters) break;
        excerpt += isSpace ? ' ' : c;
    }
    return excerpt;
}

bool isBlank(std::string_view text)
{
    return trimmed(text).empty();
}

} // namespace

void describeLyrics(Json &lyrics)
{
    Json lines = Json::array();
    for (LyricLine &line : parseLrc(lyrics["syncedLyrics"].string())) {
        lines.append(Json::object({{"timestamp", line.timestamp}, {"timeText", std::move(line.timeText)}, {"content", std::move(line.text)}}));
    }
    lyrics.set("hasText", !lines.empty() || !isBlank(lyrics["plainLyrics"].string()));
    lyrics.set("lines", std::move(lines));
}

void describeLyricsResult(Json &result)
{
    result.set("detailText", dotted({result["artistName"].string(), result["albumName"].string(), knownLength(result["duration"].number()),
                                     result["instrumental"].boolean() ? "Instrumental" : ""}));
    result.set("excerpt", excerptOf(result["plainLyrics"].string()));
}

Connection LyricsFinder::search(std::string_view words, Report report)
{
    words = trimmed(words);
    if (characterCount(words) < kShortestSearch) {
        report(std::unexpected(failure("search_too_short", "Search for at least two characters.")));
        return {};
    }
    const std::string path = withQuery("/api/lyrics/search", Json::object({{"q", words}}));
    return api_.cancelAtEnd(api_.send(getRequest(path), [&loop = loop_, report = std::move(report)](const ApiAnswer &answer) {
        if (!answer.ok()) {
            return report(std::unexpected(explained(withFallback(failureOf(answer, loop.wallNow()), "The search failed. Try again."))));
        }
        Json rows = answer.json()["data"].isArray() ? answer.json()["data"] : Json::array();
        std::ranges::for_each(rows.mutableItems(), describeLyricsResult);
        report(Json::object({{"rows", std::move(rows)}}));
    }));
}

void LyricsFinder::fetch(const std::string &song, Report report)
{
    store(jsonRequest("POST", songPath(song) + "/fetch", Json::object()), "Lyrics fetched", "Failed to fetch lyrics.", std::move(report));
}

void LyricsFinder::apply(const std::string &result, const std::string &song, Report report)
{
    store(jsonRequest("POST", "/api/lyrics/search/" + percentEncoded(result) + "/apply", Json::object({{"songPublicId", song}})),
          "Lyrics applied", "Failed to apply lyrics.", std::move(report));
}

void LyricsFinder::store(ApiRequest request, std::string message, std::string sentence, Report report)
{
    changes_.send(std::move(request), std::move(sentence),
                  [message = std::move(message), report = std::move(report)](std::expected<Json, Failure> outcome) {
        if (!outcome) return report(std::unexpected(explained(std::move(outcome.error()))));
        // An empty list says that LRCLIB does not know the song.
        const bool found = !outcome->isArray() || !outcome->empty();
        report(Json::object({{"found", found}, {"message", found ? message : "No lyrics found on LRCLIB"}}));
    });
}

void PlayingLyrics::setApiClient(ApiClient *api)
{
    const ApiClient *before = std::exchange(api_, api);
    if (before == api) return;
    asking_ = {};
    const bool failedWithoutClient = before == nullptr && state_ == State::Error;
    if (state_ != State::Loading && !failedWithoutClient) return;
    forget();
    ask();
    changed();
}

void PlayingLyrics::load(std::string_view song)
{
    song_ = trimmed(song);
    asking_ = {};
    forget();
    if (song_.empty()) state_ = State::Idle;
    else ask();
    changed();
}

void PlayingLyrics::reload()
{
    if (!song_.empty()) load(std::string(song_));
}

void PlayingLyrics::ask()
{
    if (api_ == nullptr) {
        state_ = State::Error;
        errorMessage_ = "No API client is available.";
        return;
    }
    state_ = State::Loading;
    asking_ = api_->cancelAtEnd(api_->send(getRequest(songPath(song_)), [this](const ApiAnswer &answer) { answered(answer); }));
}

void PlayingLyrics::forget()
{
    errorMessage_.clear();
    take({});
}

void PlayingLyrics::take(const Json &lyrics)
{
    plain_ = lyrics["plainLyrics"].string();
    synced_ = lyrics["syncedLyrics"].string();
    source_ = lyrics["source"].string();
    instrumental_ = lyrics["isInstrumental"].boolean();
    lines_ = parseLrc(synced_);
}

void PlayingLyrics::answered(const ApiAnswer &answer)
{
    if (answer.ok()) {
        take(answer.json()["data"]);
        state_ = instrumental_ || !isBlank(plain_) || !isBlank(synced_) ? State::Ready : State::Empty;
    } else if (const Failure refused = failureOf(answer, loop_.wallNow()); refused.status == 404) {
        state_ = State::Empty;
    } else {
        state_ = State::Error;
        errorMessage_ = refused.explained ? refused.message : "The lyrics could not be loaded.";
    }
    changed();
}

void PlayingLyrics::setPosition(double position)
{
    if (std::isfinite(position)) position_ = position;
}

} // namespace baander::client
