#include "baander/client/admin/intros.h"

#include "baander/client/admin/figures.h"

#include <algorithm>
#include <string>
#include <utility>

namespace baander::client {

namespace {

/** A number, or the text that a person has entered for one. */
Json secondsIn(const Json &entry)
{
    return entry.isNumber() ? entry : enteredNumber(entry.string()).value_or(Json());
}

std::string statusOf(const Json &intro)
{
    const Json &start = intro["startSeconds"];
    const Json &end = intro["endSeconds"];
    if (intro["noIntro"].boolean()) return "No intro — manual decision";
    if (start.isNull() || end.isNull()) return "No verified intro yet";
    const std::string source = intro["source"].string();
    const char *origin = source == "manual" ? "Manual correction" : source == "chapter" ? "Chapter" : "Audio match";
    return start.dump() + "–" + end.dump() + " seconds · " + origin;
}

} // namespace

void describeIntroSettings(Json &settings)
{
    if (!settings["seasons"].isArray()) return;
    for (Json &season : settings.member("seasons").mutableItems()) {
        season.set("label", season["seriesTitle"].string() + " · Season " + season["seasonNumber"].dump());
    }
}

void describeIntro(Json &intro)
{
    const Json &number = intro["episodeNumber"];
    std::string title = "Episode " + (number.isNull() ? "?" : number.dump()) + ": " + intro["episodeTitle"].string();
    intro.set("key", intro["episodeId"].string() + ':' + intro["placementId"].string());
    intro.set("title", std::move(title));
    intro.set("statusText", statusOf(intro));
}

std::expected<Json, Failure> introCorrection(const Json &form)
{
    if (form["noIntro"].boolean()) return Json::object({{"noIntro", true}});
    Json start = secondsIn(form["startSeconds"]);
    Json end = secondsIn(form["endSeconds"]);
    if (start.isNull() || end.isNull() || start.number() < 0 || end.number() <= start.number()) {
        return std::unexpected(failure("invalid_input", "Enter an end after the start, or mark this edition as having no intro."));
    }
    return Json::object({{"noIntro", false}, {"startSeconds", std::move(start)}, {"endSeconds", std::move(end)}});
}

Json introIn(const Json &season, const Json &form)
{
    const auto &intros = season["episodes"].items();
    const auto found = std::ranges::find_if(intros, [&form](const Json &intro) {
        return intro["episodeId"] == form["episodeId"] && intro["placementId"] == form["placementId"];
    });
    if (found == intros.end()) return {};
    Json intro = *found;
    describeIntro(intro);
    return intro;
}

} // namespace baander::client
