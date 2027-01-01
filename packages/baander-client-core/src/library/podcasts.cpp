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

/** Why the feed of a show could not be read, by the server's names for the reasons. */
constexpr auto kFeedFailures = std::to_array<Label>({
    {"no_address", "This is no address."},
    {"needs_password", "The address asks for a name and a password."},
    {"not_public", "No public address was found under this name."},
    {"no_answer", "Nothing answered at this address."},
    {"refused", "The publisher refused. The address may hold a key that is no longer valid."},
    {"not_found", "There is nothing at this address."},
    {"gone", "The publisher took this podcast away."},
    {"too_large", "What is at this address is too large for the list of a podcast."},
    {"no_podcast", "There is no podcast at this address."},
});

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
    if (source == "seen") return "Uncertain date: the feed states none, so it is the day on which Bånder found the episode.";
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

/** When the server read a feed last and when it reads it next, each with the moment for the app to write behind it. */
Json readingsOf(const Json &feed)
{
    Json lines = Json::array();
    const auto add = [&lines](const char *text, const Json &at) { lines.append(Json::object({{"text", text}, {"at", at}})); };
    add(feed["readAt"].isNull() ? "Not read yet." : "Read last on", feed["readAt"]);
    add(feed["nextReadAt"].isNull() ? "Not read any more, unless somebody scans the library." : "Read next on", feed["nextReadAt"]);
    if (!feed["failingSince"].isNull()) add("Fails since", feed["failingSince"]);
    return lines;
}

/** `1 podcast` or `1,234 podcasts` */
std::string podcastsText(std::int64_t count)
{
    return groupedText(count) + (count == 1 ? " podcast" : " podcasts");
}

/** What a page shows of the podcasts from other apps that are still to come or could not be added. */
Json describedList(const Json &list)
{
    const std::int64_t waiting = list["waiting"].integer();
    Json refused = Json::array();
    for (const Json &podcast : list["refused"].items()) {
        refused.append(Json::object({{"name", podcast["name"]}, {"message", podcast["message"]}}));
    }
    const auto count = static_cast<std::int64_t>(refused.size());
    return Json::object({
        {"waiting", waiting},
        {"waitingText", waiting == 0 ? std::string() : podcastsText(waiting) + " of your list " + (waiting == 1 ? "is" : "are") + " still to come."},
        {"refused", std::move(refused)},
        {"refusedText", count == 0 ? std::string() : podcastsText(count) + " of your list could not be added."},
        {"refusedAction", count == 0 ? "" : count == 1 ? "Show it" : "Show them"},
    });
}

/** `2026-12-24`, which is the day of the time by this clock. */
std::string dayOf(WallTime time, std::chrono::minutes utcOffset)
{
    return isoTime(time + utcOffset).substr(0, 10);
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

void describeFeed(Json &show, const ShowViewer &viewer, WallTime now)
{
    const Json &feed = show["feed"];
    const bool mayEnd = feed.isObject() && (viewer.isAdministrator || feed["isOwn"].boolean());
    std::string unanswered;
    if (const auto since = parseIsoTime(feed["unansweredSince"].string())) {
        const std::string day = dayOf(*since, viewer.utcOffset);
        const bool isThisYear = day.substr(0, 4) == dayOf(now, viewer.utcOffset).substr(0, 4);
        unanswered = "Not reached since " + (isThisYear ? dayOfYearText(day, viewer.words) : dayText(day, viewer.words));
    }
    show.set("mayEnd", mayEnd);
    show.set("unansweredText", std::move(unanswered));
}

void describeAdministeredShow(Json &show)
{
    describePodcastShow(show);
    if (!show["feed"].isObject()) return;
    Json &feed = show.member("feed");
    const std::string reason = feed["failure"].string();
    feed.set("failureText", reason.empty() ? std::string() : labelIn(kFeedFailures, reason, "The feed could not be read."));
    feed.set("lines", readingsOf(feed));
}

void describeSubscriptions(Json &subscriptions, bool isAdministrator)
{
    const bool may = subscriptions["maySubscribe"].boolean();
    const bool hasLibrary = !subscriptions["libraries"].items().empty();
    subscriptions.set("canSubscribe", may && hasLibrary);
    subscriptions.set("canCreateLibrary", isAdministrator && !hasLibrary);
    subscriptions.set("emptyText", may && hasLibrary ? "Subscribe to a podcast with its address."
        : hasLibrary                                 ? "Your account may not subscribe to podcasts."
        : isAdministrator                            ? "Subscribing needs a podcast library that Bånder keeps itself."
                                                     : "An administrator can create a podcast library that Bånder keeps itself.");
    subscriptions.set("canExport", !subscriptions["subscriptions"].items().empty());
    subscriptions.set("list", describedList(subscriptions["list"]));
    if (!hasLibrary) return;
    for (Json &library : subscriptions.member("libraries").mutableItems()) {
        library.set("sharedText", "Everybody who can open " + library["name"].string() + " will see this podcast.");
    }
}

std::string broughtText(const Json &brought)
{
    // The server subscribes to one podcast every six seconds.
    constexpr std::int64_t kPodcastsInMinute = 10;
    const std::int64_t added = brought["added"].integer();
    const std::int64_t known = brought["known"].integer();
    if (added == 1) return "Bånder adds 1 podcast. You need not wait here.";
    if (added > 1) {
        const std::int64_t minutes = (added + kPodcastsInMinute - 1) / kPodcastsInMinute;
        return "Bånder adds " + podcastsText(added) + ", which takes about " + (minutes == 1 ? "a minute" : std::to_string(minutes) + " minutes")
            + ". You need not wait here.";
    }
    if (known == 0 || known != brought["found"].integer()) return "No podcast of this list could be added.";
    return known == 1 ? "Your library has the podcast of this list already." : "Your library has all " + podcastsText(known) + " of this list already.";
}

std::expected<Json, Failure> newSubscription(const Json &entered)
{
    std::string address = enteredText(entered, "address");
    if (address.empty()) return refused("no_address", "Enter the address of a podcast. It begins with https://.");
    return Json::object({{"address", std::move(address)}, {"library", entered["library"]}});
}

Json endQuestion(const Json &show, const Json &libraries)
{
    const auto library = std::ranges::find(libraries.items(), show["libraryPublicId"], [](const Json &one) { return one["publicId"]; });
    const std::string name = library == libraries.items().end() ? "its library" : (*library)["name"].string();
    return Json::object({
        {"question", "End the subscription to " + show["title"].string() + "?"},
        {"text", "The podcast goes for everybody who can open " + name + ", with its episodes, their files and everybody's places in them."},
        {"confirmText", "End subscription"},
        {"cancelText", "Keep it"},
    });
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
    if (episode["isNext"].boolean()) episode.set("progressText", joinPresent({"Up next", episode["lengthText"].string()}, ", "));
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
