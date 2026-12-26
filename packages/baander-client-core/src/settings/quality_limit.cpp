#include "baander/client/settings/quality_limit.h"

#include <algorithm>
#include <array>
#include <string>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kEntry = "quality-limit.json";
/** The server makes its streams with so many lines, and its Opus files with so many kilobits. */
constexpr std::array kVideoChoices{360, 480, 720, 1080};
constexpr std::array kMusicChoices{64, 96, 128, 160, 192, 256};

/** Nothing when one of the values is no choice. */
std::optional<QualityLimit::Choice> withChanges(QualityLimit::Choice choice, const Json &given)
{
    choice.on = given["on"].boolean(choice.on);
    choice.video = static_cast<int>(given["video"].integer(choice.video));
    choice.music = static_cast<int>(given["music"].integer(choice.music));
    const bool isOffered = std::ranges::contains(kVideoChoices, choice.video) && std::ranges::contains(kMusicChoices, choice.music);
    return isOffered ? std::optional(choice) : std::nullopt;
}

Json valuesOf(const QualityLimit::Choice &choice)
{
    return Json::object({{"on", choice.on}, {"video", choice.video}, {"music", choice.music}});
}

Json offered(const auto &values, const char *unit)
{
    Json choices = Json::array();
    for (const int value : values) choices.append(Json::object({{"value", value}, {"label", std::to_string(value) + unit}}));
    return choices;
}

} // namespace

QualityLimit::QualityLimit(Storage &storage, Log &log)
    : storage_(storage)
    , log_(log)
{
    const auto stored = storage_.read(kEntry);
    if (!stored) log_.warning("The quality limit could not be read: " + stored.error());
    else if (*stored) chosen_ = withChanges(chosen_, Json::parse(**stored).value_or(Json())).value_or(chosen_);
}

bool QualityLimit::choose(const Json &given)
{
    const auto choice = withChanges(chosen_, given);
    if (!choice) return false;
    if (chosen_ == *choice) return true;
    chosen_ = *choice;
    if (const auto written = storage_.write(kEntry, valuesOf(chosen_).dump()); !written) {
        log_.warning("The quality limit could not be saved: " + written.error());
    }
    changed();
    return true;
}

void QualityLimit::setMetered(bool metered)
{
    if (std::exchange(metered_, metered) != metered) changed();
}

Json toJson(const QualityLimit &limit)
{
    Json value = valuesOf(limit.chosen());
    return value.set("videoChoices", offered(kVideoChoices, "p")).set("musicChoices", offered(kMusicChoices, " kbps"));
}

} // namespace baander::client
