#include "baander/client/library/video_match.h"

#include <algorithm>
#include <array>
#include <span>
#include <utility>

namespace baander::client {

namespace {

struct Word
{
    std::string_view value;
    std::string_view label;
};

constexpr std::array kKinds{Word{"series", "Series"}, Word{"movie", "Movie"}, Word{"file", "File"}};

constexpr std::array kProviders{Word{"tmdb", "TMDB"}, Word{"tvdb", "TheTVDB"}, Word{"local", "Local files"}};

constexpr std::array kReasons{
    Word{"no_candidates", "No candidates found"},
    Word{"low_score", "Best score too low"},
    Word{"close_runner_up", "Runner-up scores too close"},
    Word{"duplicate_in_library", "Duplicate in library"},
    Word{"duplicate_file", "Duplicate file"},
    Word{"episode_collision", "Episode collision"},
    Word{"name_disagreement", "Filename disagrees with episode"},
    Word{"assignment_reset", "Assignment needs review after rematch"},
    Word{"ordering_unavailable", "Episode ordering unavailable"},
    Word{"login_failed", "Provider login failed"},
    Word{"unavailable", "Provider unavailable"},
    Word{"provider_paused", "Provider matching paused"},
    Word{"refused", "Provider refused request"},
};

constexpr std::array kProblems{
    Word{"disabled", "This provider is switched off."},
    Word{"not_configured", "This provider has no configured key."},
    Word{"unavailable", "This provider is unavailable. Try again later."},
    Word{"login_failed", "The provider could not authenticate. Check its configured key."},
    Word{"refused", "The provider refused this request."},
    Word{"unmatched", "Match this series before choosing an ordering."},
    Word{"not_found", "The saved entry no longer exists at this provider."},
};

constexpr std::array kExtraKinds{
    Word{"behind_the_scenes", "behind the scenes"},
    Word{"deleted_scene", "deleted scene"},
    Word{"featurette", "featurette"},
    Word{"interview", "interview"},
    Word{"scene", "scene"},
    Word{"short", "short"},
    Word{"trailer", "trailer"},
    Word{"clip", "clip"},
    Word{"sample", "sample"},
    Word{"theme_music", "theme music"},
    Word{"backdrop", "backdrop"},
    Word{"other", "other"},
};

/** The label of a value, or the value itself when this client does not know it. */
std::string labelOf(std::span<const Word> words, const std::string &value)
{
    const auto word = std::ranges::find(words, value, &Word::value);
    return word == words.end() ? value : std::string(word->label);
}

Json toJson(std::span<const Word> words)
{
    Json list = Json::array();
    for (const Word &word : words) list.append(Json::object({{"value", word.value}, {"label", word.label}}));
    return list;
}

/** Null without a problem. */
Json sentenceOf(const Json &problem)
{
    const std::string name = problem.string();
    if (name.empty()) return {};
    const auto known = std::ranges::find(kProblems, name, &Word::value);
    return known != kProblems.end() ? Json(known->label) : Json("The provider could not complete the request (" + name + ").");
}

std::unexpected<Failure> refused(const char *code, const char *message)
{
    return std::unexpected(failure(code, message));
}

} // namespace

std::string videoProviderLabel(const std::string &provider)
{
    return labelOf(kProviders, provider);
}

Json videoMatchWords()
{
    return Json::object({{"reasons", toJson(kReasons)}, {"extraKinds", toJson(kExtraKinds)}});
}

void describeVideoReview(Json &review)
{
    const std::string kind = review["kind"].string();
    review.set("key", kind + ":" + review["publicId"].string());
    review.set("kindLabel", labelOf(kKinds, kind));
    review.set("reasonLabel", labelOf(kReasons, review["reason"].string()));
    review.set("ownerKind", review["ownerKind"].string("movie"));
    if (!review["ownerPublicId"].maybeString()) review.set("ownerPublicId", review["publicId"]);
}

std::expected<Json, Failure> videoCandidates(const Json &data)
{
    if (!data["providers"].isArray()) return refused("invalid_answer", "The video candidate response has no candidates.");
    Json providers = Json::array();
    for (const Json &answer : data["providers"].items()) {
        const Json problem = sentenceOf(answer["problem"]);
        Json candidates = Json::array();
        for (const Json &candidate : answer["candidates"].items()) {
            if (!problem.isNull()) break;
            const auto year = candidate["year"].maybeInteger();
            candidates.append(Json::object({
                {"id", candidate["id"]},
                {"text", candidate["title"].string() + (year ? " (" + std::to_string(*year) + ")" : "")},
            }));
        }
        const std::string provider = answer["provider"].string();
        providers.append(Json::object({
            {"provider", provider}, {"label", labelOf(kProviders, provider)}, {"problem", problem}, {"candidates", std::move(candidates)},
        }));
    }
    return Json::object({{"providers", std::move(providers)}});
}

std::expected<Json, Failure> videoOrderings(const Json &data)
{
    if (data["view"].string() != "choices") return refused("invalid_answer", "The video edit response has no orderings.");
    Json orderings = Json::array();
    for (const Json &ordering : data["orderings"].items()) {
        const std::string id = ordering["id"].string();
        orderings.append(Json::object({{"id", id}, {"label", ordering["label"].maybeString().value_or(id)}}));
    }
    return Json::object({
        {"orderings", std::move(orderings)}, {"current", data["currentOrdering"].string()}, {"problem", sentenceOf(data["orderingProblem"])},
    });
}

void describeEpisodeChoices(Json &data)
{
    if (!data["episodes"].isObject()) return;
    for (Json &episode : data.member("episodes").member("items").mutableItems()) {
        const auto season = episode["seasonNumber"].maybeInteger();
        const auto number = episode["episodeNumber"].maybeInteger();
        const std::string place = season && number ? "S" + std::to_string(*season) + " E" + std::to_string(*number) + " · " : "";
        episode.set("label", place + episode["title"].string());
    }
}

std::expected<Json, Failure> fileAssignment(const Json &chosen)
{
    const std::string assignment = chosen["assignment"].string();
    if (assignment.empty()) return refused("invalid_value", "Choose an assignment.");
    if (assignment != "episodes") return Json::object({{"extraKind", assignment}});
    if (chosen["ownerKind"].string() != "series") return refused("invalid_value", "Only series files can be assigned to episodes.");
    if (chosen["episodePublicIds"].empty()) return refused("invalid_value", "Select at least one episode.");
    if (!chosen["episodesShown"].boolean()) return refused("invalid_value", "Episodes must load before saving the assignment.");
    return Json::object({{"episodePublicIds", chosen["episodePublicIds"]}});
}

} // namespace baander::client
