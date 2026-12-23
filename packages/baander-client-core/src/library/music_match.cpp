#include "baander/client/library/music_match.h"

#include "baander/client/api/query.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/music_comparison.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kChanged = "This item changed since you opened the comparison.";

bool isStale(const Failure &failure)
{
    return failure.status == 409 && (failure.reason == "match_stale" || failure.code == "match_stale" || lowered(failure.message).contains("stale"));
}

/** Says a refusal in the words of a match, which name the next step. `fallback` stands for one that the server does not explain. */
Failure explained(Failure failure, const char *fallback)
{
    const std::string &reason = failure.reason.empty() ? failure.code : failure.reason;
    const auto known = [&]() -> const char * {
        if (failure.status == 503) return "MusicBrainz is unavailable. Try again later.";
        if (failure.status == 422) return "The server did not accept the selection. Reload the page and match again.";
        if (failure.status == 409) {
            if (reason == "match_stale") return "This item changed since you opened the comparison. Nothing was written."
                                                " Reload the comparison to see what changed; every tick goes back to its default.";
            if (reason == "match_busy") return "Another change to this item was being saved at the same time. Nothing was written; apply again.";
            if (reason == "cover_refused") return "The Cover Art Archive refused the cover. Nothing was written; untick the cover to apply the rest.";
            if (reason == "musicbrainz_rejected") return "MusicBrainz rejected the request.";
            return failure.explained ? nullptr : "The match could not be completed.";
        }
        if (failure.status == 404) {
            if (reason == "item_not_found") return "This item no longer exists. Close this dialog and reload the page.";
            if (reason == "candidate_not_found") return "MusicBrainz no longer has this candidate. Go back and search again.";
        }
        return failure.explained ? nullptr : fallback;
    }();
    if (known != nullptr) {
        failure.message = known;
        failure.retryAfter = {};
    }
    return failure;
}

std::string nothingFound(const MusicMatchState &state)
{
    if (!state.candidates.isArray() || !state.candidates.empty()) return {};
    const bool isArtist = state.itemType == "artist";
    return std::string("No MusicBrainz ") + (state.itemType == "album" ? "release" : isArtist ? "artist" : "recording") + " matches “" + state.title + "”"
        + (state.artist.empty() ? "" : " by “" + state.artist + "”") + ". Edit the " + (isArtist ? "name" : "title or artist") + " below and search again.";
}

} // namespace

Json toJson(const MusicMatchState &state)
{
    Json ticks = Json::object();
    for (const auto &[key, on] : state.ticks) ticks.set(key, on);
    Json artistActions = Json::array();
    for (const std::string &key : state.artistActions) artistActions.append(key);
    return Json::object({
        {"itemType", state.itemType},
        {"publicId", state.publicId},
        {"title", state.title},
        {"artist", state.artist},
        {"searching", state.searching},
        {"searchError", state.searchError},
        {"candidates", state.candidates},
        {"nothingFound", nothingFound(state)},
        {"candidate", state.candidate},
        {"comparing", state.comparing},
        {"comparisonError", state.comparisonError},
        {"compared", state.compared},
        {"notice", state.notice},
        {"ticks", std::move(ticks)},
        {"artistActions", std::move(artistActions)},
        {"applying", state.applying},
        {"applyError", state.applyError},
        {"stale", state.stale},
    });
}

MusicMatch::~MusicMatch()
{
    drop();
}

void MusicMatch::open(std::string itemType, std::string publicId, std::string title, std::string artist)
{
    ++opening_;
    state_ = {};
    clearComparison();
    state_.itemType = std::move(itemType);
    state_.publicId = std::move(publicId);
    state_.title = std::move(title);
    if (state_.itemType != "artist") state_.artist = std::move(artist);
    readCandidates(Json::object());
}

void MusicMatch::close()
{
    ++opening_;
    drop();
    state_ = {};
    clearComparison();
    changed();
}

void MusicMatch::search(std::string title, std::string artist)
{
    if (state_.itemType.empty() || state_.searching) return;
    state_.title = std::move(title);
    Json query = Json::object();
    // Without a title the server goes by the tags of the item.
    if (const std::string_view searched = trimmed(state_.title); !searched.empty()) query.set("title", searched);
    if (state_.itemType != "artist") {
        state_.artist = std::move(artist);
        if (!query.empty()) query.set("artist", trimmed(state_.artist));
    }
    readCandidates(query);
}

void MusicMatch::readCandidates(const Json &query)
{
    state_.searching = true;
    state_.searchError.clear();
    read("candidates", query, [this](const ApiAnswer &answer) {
        state_.searching = false;
        if (answer.ok()) {
            const Json &data = answer.json()["data"];
            state_.title = data["title"].string(state_.title);
            if (state_.itemType != "artist") state_.artist = data["artist"].string();
            state_.candidates = musicCandidates(state_.itemType, data["candidates"]);
        } else {
            state_.searchError = sentence(explained(failureOf(answer, loop_.wallNow()), "The search failed. Try again."));
        }
        changed();
    });
    changed();
}

void MusicMatch::pick(std::string candidate)
{
    if (state_.itemType.empty() || state_.applying) return;
    clearComparison();
    state_.candidate = std::move(candidate);
    compare();
}

void MusicMatch::compare()
{
    if (state_.candidate.empty() || state_.applying) return;
    state_.searching = false;
    state_.comparing = true;
    state_.comparisonError.clear();
    state_.applyError.clear();
    state_.stale = false;
    read("comparison", Json::object({{"candidate", state_.candidate}}), [this](const ApiAnswer &answer) {
        state_.comparing = false;
        if (answer.ok()) show(answer.json()["data"]);
        else state_.comparisonError = sentence(explained(failureOf(answer, loop_.wallNow()), "The comparison failed. Try again."));
        changed();
    });
    changed();
}

void MusicMatch::back()
{
    if (state_.applying) return;
    drop();
    clearComparison();
    changed();
}

void MusicMatch::tick(const std::string &key, bool on)
{
    const auto tick = state_.ticks.find(key);
    if (tick == state_.ticks.end() || state_.applying) return;
    tick->second = on;
    findStanding();
    changed();
}

bool MusicMatch::apply(Applied applied)
{
    if (!state_.compared || state_.applying) return false;
    const Json body = applyBody();
    state_.applying = true;
    state_.applyError.clear();
    api_.send(jsonRequest("POST", path("apply"), body),
              scope_.callback([this, opening = opening_, itemType = state_.itemType, applied = std::move(applied)](const ApiAnswer &answer) {
                  const bool isOpen = opening == opening_;
                  if (isOpen) state_.applying = false;
                  if (answer.ok()) {
                      if (isOpen) changed();
                      Json result = answer.json()["data"];
                      result.set("message", matchOutcome(itemType, result));
                      return applied(std::move(result));
                  }
                  const Failure failure = failureOf(answer, loop_.wallNow());
                  const Failure refusal = explained(failure, "The match could not be applied.");
                  if (isOpen) {
                      state_.stale = isStale(failure);
                      state_.applyError = sentence(refusal);
                      changed();
                  }
                  applied(std::unexpected(refusal));
              }));
    changed();
    return true;
}

void MusicMatch::read(const char *what, const Json &query, std::function<void(const ApiAnswer &)> answered)
{
    api_.cancel(asked_);
    ApiRequest request;
    request.path = withQuery(path(what), query);
    asked_ = api_.send(std::move(request), [this, answered = std::move(answered)](const ApiAnswer &answer) {
        asked_ = 0;
        answered(answer);
    });
}

void MusicMatch::drop()
{
    api_.cancel(std::exchange(asked_, 0));
    state_.searching = false;
    state_.comparing = false;
}

void MusicMatch::show(const Json &comparison)
{
    const auto currentValues = [this] {
        std::map<std::string, Json> values;
        for (const bool credits : {false, true}) {
            for (const Json *row : writable(credits)) values.emplace((*row)["key"].string(), (*row)["current"]);
        }
        return values;
    };
    const auto before = currentValues();
    const bool isReloaded = state_.compared;
    comparison_ = comparison;
    rows_ = comparisonRows(comparison_);
    state_.compared = comparison_.isObject();
    state_.ticks.clear();
    state_.notice.clear();
    std::vector<std::string> changes;
    const auto labels = comparisonLabels(comparison_);
    for (const bool credits : {false, true}) {
        for (const Json *row : writable(credits)) {
            const std::string key = (*row)["key"].string();
            state_.ticks[key] = (*row)["ticked"].boolean();
            const auto old = before.find(key);
            if (old != before.end() && old->second != (*row)["current"]) changes.push_back(labels.at(key));
        }
    }
    for (const Json &action : comparison_["artistActions"].items()) state_.ticks[artistActionKey(action)] = action["ticked"].boolean();
    findStanding();
    if (isReloaded && state_.compared) {
        state_.notice = std::string(kChanged) + " Every tick is back to its default."
            + (changes.empty() ? "" : " Changed since then: " + join(changes, ", ") + ".");
    }
    rowsChanged();
}

void MusicMatch::clearComparison()
{
    state_.candidate.clear();
    state_.comparisonError.clear();
    state_.compared = false;
    state_.notice.clear();
    state_.ticks.clear();
    state_.artistActions.clear();
    state_.applyError.clear();
    state_.stale = false;
    comparison_ = {};
    if (rows_.empty()) return;
    rows_ = Json::array();
    rowsChanged();
}

std::vector<const Json *> MusicMatch::writable(bool credits) const
{
    std::vector<const Json *> rows;
    const auto add = [&](const Json &holder) {
        if (credits && holder["credits"].isObject()) rows.push_back(&holder["credits"]);
        if (credits) return;
        for (const Json &row : holder["fields"].items()) rows.push_back(&row);
    };
    add(comparison_);
    for (const Json &track : comparison_["tracks"].items()) {
        if (track["song"].isObject() && track["release"].isObject()) add(track);
    }
    return rows;
}

void MusicMatch::findStanding()
{
    state_.artistActions.clear();
    for (const Json &action : comparison_["artistActions"].items()) {
        const bool stands = std::ranges::all_of(action["requiredRows"].items(), [this](const Json &key) {
            const auto tick = state_.ticks.find(key.string());
            return tick != state_.ticks.end() && tick->second;
        });
        if (stands) state_.artistActions.push_back(artistActionKey(action));
    }
}

/** The ticked rows that would change something, each with the value it showed, and every merge or removal, applied or kept. */
Json MusicMatch::applyBody() const
{
    const auto isTicked = [this](const Json &row) { return state_.ticks.at(row["key"].string()) && row["changes"].boolean(); };
    Json fields = Json::array();
    for (const Json *row : writable(false)) {
        if (isTicked(*row) && !(*row)["locked"].boolean()) fields.append(Json::object({{"key", (*row)["key"]}, {"current", (*row)["current"]}}));
    }
    Json credits = Json::array();
    for (const Json *row : writable(true)) {
        if (!isTicked(*row)) continue;
        Json current = Json::array();
        for (const Json &credit : (*row)["current"].items()) {
            current.append(Json::object({{"artistPublicId", credit["artistPublicId"]}, {"role", credit["role"]}, {"creditedName", credit["creditedName"]}}));
        }
        credits.append(Json::object({{"key", (*row)["key"]}, {"current", std::move(current)}}));
    }
    Json changedArtists = Json::array();
    Json keptArtists = Json::array();
    for (const Json &action : comparison_["artistActions"].items()) {
        const std::string key = artistActionKey(action);
        const bool applies = std::ranges::contains(state_.artistActions, key) && state_.ticks.at(key);
        (applies ? changedArtists : keptArtists).append(action["artistPublicId"]);
    }
    return Json::object({
        {"candidate", comparison_["candidateId"].string(state_.candidate)},
        {"fields", std::move(fields)},
        {"credits", std::move(credits)},
        {"artistActions", std::move(changedArtists)},
        {"keptArtists", std::move(keptArtists)},
    });
}

std::string MusicMatch::path(const char *what) const
{
    return "/api/admin/metadata/match/" + percentEncoded(state_.itemType) + "/" + percentEncoded(state_.publicId) + "/" + what;
}

} // namespace baander::client
