#include "baander/client/library/podcasts.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/correction_form.h"
#include "baander/client/library/listening.h"
#include "baander/client/library/media_facts.h"

#include <algorithm>
#include <array>
#include <chrono>
#include <cstdint>
#include <optional>
#include <utility>

namespace baander::client {

namespace {

using Kind = CorrectionField::Kind;

constexpr const char *kNoTitle = "A title cannot be empty.";
/** The highest season and number that the server takes. */
constexpr std::int64_t kHighest = 99'999;

constexpr auto kShowFields = std::to_array<CorrectionField>({{"title"}, {"author"}, {"description"}});
constexpr auto kEpisodeFields = std::to_array<CorrectionField>({
    {"title"},
    {"date"},
    {"season", Kind::Number},
    {"number", Kind::Number},
    {"description"},
});

std::string numbered(const char *word, const Json &number)
{
    return number.isNull() ? std::string() : word + asText(number);
}

/** Why the date of an episode is no fact, or an empty text where something states it. */
std::string dateDoubt(const Json &episode)
{
    const std::string source = episode["dateSource"].string();
    if (source == "file") return "Uncertain date: only the time of the file tells it, which a copy changes.";
    if (source == "year") return "Only the year " + asText(episode["year"]) + " is known.";
    return {};
}

void describeNotes(Json &item)
{
    if (item.contains("description")) item.set("notes", noteParts(item["description"].string()));
}

/** What the form of an episode begins with. A date that only the time of the file tells is no fact to start from. */
Json storedEpisode(Json episode)
{
    episode.set("date", episode["dateSource"].string() == "file" ? Json() : episode["publishedOn"]);
    return episode;
}

/** A day that the calendar has, written as `2026-12-17`. */
bool isDay(const std::string &text)
{
    const auto parts = split(text, '-');
    if (text.size() != 10 || parts.size() != 3 || parts[0].size() != 4 || parts[1].size() != 2) return false;
    const auto year = wholeNumber(parts[0]);
    const auto month = wholeNumber(parts[1]);
    const auto day = wholeNumber(parts[2]);
    if (!year || !month || !day) return false;
    return std::chrono::year_month_day(std::chrono::year(static_cast<int>(*year)), std::chrono::month(static_cast<unsigned>(*month)),
                                       std::chrono::day(static_cast<unsigned>(*day))).ok();
}

/** White space of ASCII, and the two spaces of Unicode that stand between words of a line. */
std::size_t spaceAt(std::string_view text, std::size_t place)
{
    if (static_cast<unsigned char>(text[place]) <= ' ') return 1;
    for (const std::string_view space : {std::string_view("\u00a0"), std::string_view("\u3000")}) {
        if (text.substr(place).starts_with(space)) return space.size();
    }
    return 0;
}

/** The web address that begins here, without the sign that ends the sentence around it, or an empty text. */
std::string_view addressAt(std::string_view text)
{
    static constexpr auto kSchemes = std::to_array<std::string_view>({"https://", "http://"});
    const auto scheme = std::ranges::find_if(kSchemes, [text](std::string_view one) { return equalsIgnoringCase(text.substr(0, one.size()), one); });
    if (scheme == kSchemes.end()) return {};
    std::size_t end = scheme->size();
    while (end < text.size() && spaceAt(text, end) == 0 && std::string_view("<>\"").find(text[end]) == std::string_view::npos) ++end;
    std::string_view address = text.substr(0, end);
    const auto last = address.find_last_not_of("'.,;:!?)]");
    address = address.substr(0, last + 1);
    return address.size() > scheme->size() && Url::parse(address) ? address : std::string_view();
}

} // namespace

void describePodcastShow(Json &show)
{
    const std::int64_t count = show["episodeCount"].integer();
    show.set("episodesText", groupedText(count) + (count == 1 ? " episode" : " episodes"));
    describeNotes(show);
}

void describePodcastEpisode(Json &episode, const DateWords &words)
{
    describeListening(episode);
    const std::string published = episode["publishedOn"].string();
    const std::string year = asText(episode["year"]);
    const std::string date = published.empty() ? year : dayText(published, words);
    const std::string shortDate = published.empty() ? year : shortDayText(published, words);
    const std::string number = numbered("Episode ", episode["number"]);
    const std::string season = numbered("Season ", episode["season"]);
    const std::string place = season.empty() || number.empty() ? season + number : season + ", " + lowered(number);
    const std::string show = episode["show"]["title"].string();
    episode.set("dateText", date);
    episode.set("placeText", place);
    episode.set("fullName", episode["title"].string() + ", " + show);
    episode.set("lineText", dotted({shortDate, number}));
    episode.set("showLineText", dotted({show, shortDate}));
    episode.set("factsText", dotted({date, place, episode["lengthText"].string(), episode["leftText"].string()}));
    if (episode["isNext"].boolean()) episode.set("progressText", "Up next, " + episode["lengthText"].string());
    describeNotes(episode);
    if (episode["path"].isNull()) return;
    describeSpokenFile(episode);
    episode.set("dateDoubt", dateDoubt(episode));
}

void describePodcastReview(Json &review, const DateWords &words)
{
    const std::string reason = review["reason"].string();
    const bool isDate = reason == "uncertain_date";
    describePodcastEpisode(review.member("episode"), words);
    review.set("reasonText", isDate ? "Only the time of the file tells the date" : spokenFileReason(reason));
    // A file that does not play needs another file, and no correction.
    review.set("isCorrectable", isDate);
}

Json::Array episodesBySeason(const Json::Array &episodes)
{
    Json::Array seasons;
    for (const Json &episode : episodes) {
        const Json &season = episode["season"];
        if (seasons.empty() || (!season.isNull() && season != seasons.back()["season"])) {
            seasons.push_back(Json::object({
                {"key", episode["publicId"]}, {"season", season}, {"label", numbered("Season ", season)}, {"episodes", Json::array()},
            }));
        }
        seasons.back().member("episodes").append(episode);
    }
    return seasons;
}

Json noteParts(std::string_view notes)
{
    Json parts = Json::array();
    const auto add = [&parts](std::string_view text, bool isAddress) {
        if (text.empty()) return;
        parts.append(Json::object({{"text", std::string(text)}, {"address", isAddress ? Json(std::string(text)) : Json()}}));
    };
    std::size_t told = 0;
    for (std::size_t place = 0; place < notes.size();) {
        const std::string_view address = addressAt(notes.substr(place));
        if (address.empty()) {
            ++place;
            continue;
        }
        add(notes.substr(told, place - told), false);
        add(address, true);
        place += address.size();
        told = place;
    }
    add(notes.substr(told), false);
    return parts;
}

Json podcastShowForm(const Json &stored, const Json &entered)
{
    return correctionForm(kShowFields, stored, entered, [](const CorrectionEntry &entry, Json &problems, Json &) {
        if (entry("title").empty()) problems.set("title", kNoTitle);
    });
}

Json podcastEpisodeForm(const Json &stored, const Json &entered)
{
    const Json episode = storedEpisode(stored);
    return correctionForm(kEpisodeFields, episode, entered, [&episode](const CorrectionEntry &entry, Json &problems, Json &) {
        if (entry("title").empty()) problems.set("title", kNoTitle);
        const std::string date = entry("date");
        if (date.empty() && !episode["date"].isNull()) problems.set("date", "A date cannot be empty.");
        else if (!date.empty() && !isDay(date)) problems.set("date", "Write the day as 2026-12-17.");
        for (const char *field : {"season", "number"}) {
            const std::string text = entry(field);
            const std::int64_t number = wholeNumber(text).value_or(-1);
            if (!text.empty() && (number < 0 || number > kHighest)) problems.set(field, "Write it in digits.");
        }
    });
}

std::expected<Json, Failure> podcastShowChanges(const Json &stored, const Json &entered)
{
    return correctionChanges(kShowFields, podcastShowForm(stored, entered));
}

std::expected<Json, Failure> podcastEpisodeChanges(const Json &stored, const Json &entered)
{
    return correctionChanges(kEpisodeFields, podcastEpisodeForm(stored, entered));
}

} // namespace baander::client
