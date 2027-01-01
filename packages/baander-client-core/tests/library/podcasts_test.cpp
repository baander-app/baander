#include "baander/client/library/podcasts.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json json(const char *text)
{
    const auto parsed = Json::parse(text);
    REQUIRE(parsed);
    return *parsed;
}

/** An hour and a half in season 2, with these members beside or instead of its own. */
Json episode(const char *more = "{}")
{
    Json episode = json(R"({"publicId": "pier", "title": "The Old Pier", "show": {"publicId": "talk", "title": "Harbour Talk"}, "publishedOn": "2026-12-28",
        "year": 2026, "season": 2, "number": 7, "durationMs": 5400000, "listening": {"position": null, "finishedAt": null, "speed": null, "updatedAt": null}})");
    const Json given = json(more);
    for (const auto &[name, value] : given.members()) episode.set(name, value);
    return episode;
}

Json described(const char *more = "{}", const DateWords &words = {})
{
    Json one = episode(more);
    describePodcastEpisode(one, words);
    return one;
}

} // namespace

TEST_CASE("a show counts its episodes")
{
    const auto counted = [](const char *show) {
        Json one = json(show);
        describePodcastShow(one);
        return one["episodesText"].string();
    };
    CHECK(counted(R"({"episodeCount": 1})") == "1 episode");
    CHECK(counted(R"({"episodeCount": 1234})") == "1,234 episodes");
}

TEST_CASE("an episode says when it came out, where it belongs and what of it is left")
{
    const Json fresh = described();
    CHECK(fresh["dateText"] == Json("28 December 2026"));
    CHECK(fresh["placeText"] == Json("Season 2, episode 7"));
    CHECK(fresh["fullName"] == Json("The Old Pier, Harbour Talk"));
    CHECK(fresh["lineText"] == Json("28 Dec 2026 · Episode 7"));
    CHECK(fresh["showLineText"] == Json("Harbour Talk · 28 Dec 2026"));
    CHECK(fresh["factsText"] == Json("28 December 2026 · Season 2, episode 7 · 1 h 30 min"));
    CHECK(fresh["progressText"] == Json("1 h 30 min"));
    CHECK(fresh["playText"] == Json("Play"));

    const Json started = described(R"({"season": null, "listening": {"position": {"timeMs": 1800000}, "finishedAt": null}})");
    CHECK(started["placeText"] == Json("Episode 7"));
    CHECK(started["progressText"] == Json("1 h left"));
    CHECK(started["factsText"] == Json("28 December 2026 · Episode 7 · 1 h 30 min · 1 h left"));

    // Nothing states the day.
    const Json ofYear = described(R"({"publishedOn": null, "number": null})");
    CHECK(ofYear["dateText"] == Json("2026"));
    CHECK(ofYear["placeText"] == Json("Season 2"));
    CHECK(ofYear["lineText"] == Json("2026"));
    CHECK(described(R"({"season": null, "number": null})")["placeText"] == Json(""));
}

TEST_CASE("an episode is dated in the words of the device")
{
    const DateWords danish = dateWordsOf(json(R"({"day": "d. MMMM y", "months": ["januar", "februar", "marts", "april", "maj", "juni", "juli", "august", "september", "oktober", "november", "december"],
        "shortMonths": ["jan.", "feb.", "mar.", "apr.", "maj", "jun.", "jul.", "aug.", "sep.", "okt.", "nov.", "dec."]})"));
    CHECK(described("{}", danish)["dateText"] == Json("28. december 2026"));
    CHECK(described("{}", danish)["lineText"] == Json("28. dec. 2026 · Episode 7"));
}

TEST_CASE("the next episode of a show says that it is up next")
{
    CHECK(described(R"({"isNext": true, "durationMs": 3480000})")["progressText"] == Json("Up next, 58 min"));
    CHECK(described(R"({"isNext": false, "durationMs": 3480000})")["progressText"] == Json("58 min"));
}

TEST_CASE("an episode whose length nobody states shows none")
{
    const Json fresh = described(R"({"durationMs": null})");
    CHECK(fresh["lengthText"] == Json(""));
    CHECK(fresh["progressText"] == Json(""));
    CHECK(fresh["factsText"] == Json("28 December 2026 · Season 2, episode 7"));
    CHECK(described(R"({"durationMs": null, "isNext": true})")["progressText"] == Json("Up next"));
    const Json started = described(R"({"durationMs": null, "listening": {"position": {"timeMs": 1800000}, "finishedAt": null}})");
    CHECK(started["leftText"] == Json(""));
    CHECK(started["progress"] == Json(0.0));
    CHECK(started["playText"] == Json("Continue"));
}

TEST_CASE("a show says since when its feed has not answered, and who may end the subscription")
{
    const WallTime now = *parseIsoTime("2027-03-01T12:00:00Z");
    const auto feed = [&](const char *feed, const ShowViewer &viewer = {}) {
        Json show = Json::object({{"feed", json(feed)}});
        describeFeed(show, viewer, now);
        return show;
    };
    CHECK(feed("null") == json(R"({"feed": null, "mayEnd": false, "unansweredText": ""})"));
    CHECK(feed("null", {.isAdministrator = true, .words = {}})["mayEnd"] == Json(false));
    const char *others = R"({"isOwn": false, "unansweredSince": null})";
    CHECK(feed(others)["mayEnd"] == Json(false));
    CHECK(feed(others)["unansweredText"] == Json(""));
    CHECK(feed(others, {.isAdministrator = true, .words = {}})["mayEnd"] == Json(true));
    CHECK(feed(R"({"isOwn": true, "unansweredSince": null})")["mayEnd"] == Json(true));

    CHECK(feed(R"({"isOwn": true, "unansweredSince": "2027-02-24T10:00:00+00:00"})")["unansweredText"] == Json("Not reached since 24 February"));
    CHECK(feed(R"({"isOwn": true, "unansweredSince": "2026-12-24T10:00:00+00:00"})")["unansweredText"] == Json("Not reached since 24 December 2026"));
    // The day is that of the member's clock.
    const char *lateInYear = R"({"isOwn": true, "unansweredSince": "2026-12-31T23:30:00+00:00"})";
    CHECK(feed(lateInYear, {.words = {}, .utcOffset = std::chrono::minutes(60)})["unansweredText"] == Json("Not reached since 1 January"));
}

TEST_CASE("the page without podcasts says what is missing")
{
    const auto of = [](const char *subscriptions, bool isAdministrator = false) {
        Json all = json(subscriptions);
        describeSubscriptions(all, isAdministrator);
        return all;
    };
    const char *none = R"({"maySubscribe": true, "libraries": [], "subscriptions": []})";
    const char *allowed = R"({"maySubscribe": true, "libraries": [{"publicId": "pod", "name": "Podcasts"}], "subscriptions": []})";
    const char *guest = R"({"maySubscribe": false, "libraries": [{"publicId": "pod", "name": "Podcasts"}], "subscriptions": []})";
    CHECK(of(allowed)["canSubscribe"] == Json(true));
    CHECK(of(allowed)["emptyText"] == Json("Subscribe to a podcast with its address."));
    CHECK(of(allowed)["libraries"].at(0)["sharedText"] == Json("Everybody who can open Podcasts will see this podcast."));
    CHECK(of(none)["canSubscribe"] == Json(false));
    CHECK(of(none)["canCreateLibrary"] == Json(false));
    CHECK(of(none)["emptyText"] == Json("An administrator can create a podcast library that Bånder keeps itself."));
    CHECK(of(none, true)["canCreateLibrary"] == Json(true));
    CHECK(of(none, true)["emptyText"] == Json("Subscribing needs a podcast library that Bånder keeps itself."));
    CHECK(of(allowed, true)["canCreateLibrary"] == Json(false));
    CHECK(of(guest)["canSubscribe"] == Json(false));
    CHECK(of(guest)["emptyText"] == Json("Your account may not subscribe to podcasts."));
}

TEST_CASE("a page says what is left of a list from another app")
{
    const auto of = [](const char *list) {
        Json all = json(list);
        describeSubscriptions(all, false);
        return all;
    };
    // An address can hold a key, and a server of an earlier version has no list.
    const Json several = of(R"({"list": {"waiting": 1000, "refused": [{"name": "Harbour Talk", "address": "https://key@baander.app/harbour.xml", "message": "Nothing answered at this address."},
        {"name": "Night Tales", "address": null, "message": "This is no address."}]}, "subscriptions": [{"show": "talk"}]})");
    CHECK(several["list"] == json(R"({"waiting": 1000, "waitingText": "1,000 podcasts of your list are still to come.",
        "refused": [{"name": "Harbour Talk", "message": "Nothing answered at this address."}, {"name": "Night Tales", "message": "This is no address."}],
        "refusedText": "2 podcasts of your list could not be added.", "refusedAction": "Show them"})"));
    CHECK(several["canExport"] == Json(true));
    const Json one = of(R"({"list": {"waiting": 1, "refused": [{"name": "Night Tales", "address": null, "message": "This is no address."}]}, "subscriptions": []})");
    CHECK(one["list"]["waitingText"] == Json("1 podcast of your list is still to come."));
    CHECK(one["list"]["refusedText"] == Json("1 podcast of your list could not be added."));
    CHECK(one["list"]["refusedAction"] == Json("Show it"));
    CHECK(one["canExport"] == Json(false));
    const Json nothing = json(R"({"waiting": 0, "waitingText": "", "refused": [], "refusedText": "", "refusedAction": ""})");
    CHECK(of(R"({"list": {"waiting": 0, "refused": []}})")["list"] == nothing);
    CHECK(of("{}")["list"] == nothing);
}

TEST_CASE("the answer to a list says what becomes of its podcasts")
{
    const auto brought = [](const char *counts) { return broughtText(json(counts)); };
    CHECK(brought(R"({"found": 1, "known": 0, "added": 1})") == "Bånder adds 1 podcast. You need not wait here.");
    CHECK(brought(R"({"found": 9, "known": 4, "added": 2})") == "Bånder adds 2 podcasts, which takes about a minute. You need not wait here.");
    CHECK(brought(R"({"found": 10, "known": 0, "added": 10})") == "Bånder adds 10 podcasts, which takes about a minute. You need not wait here.");
    CHECK(brought(R"({"found": 11, "known": 0, "added": 11})") == "Bånder adds 11 podcasts, which takes about 2 minutes. You need not wait here.");
    CHECK(brought(R"({"found": 1000, "known": 0, "added": 1000})") == "Bånder adds 1,000 podcasts, which takes about 100 minutes. You need not wait here.");
    CHECK(brought(R"({"found": 5, "known": 5, "added": 0})") == "Your library has all 5 podcasts of this list already.");
    CHECK(brought(R"({"found": 1, "known": 1, "added": 0})") == "Your library has the podcast of this list already.");
    CHECK(brought(R"({"found": 5, "known": 4, "added": 0})") == "No podcast of this list could be added.");
    CHECK(brought(R"({"found": 2, "known": 0, "added": 0})") == "No podcast of this list could be added.");
    CHECK(brought("{}") == "No podcast of this list could be added.");
}

TEST_CASE("the end of a subscription names what goes")
{
    const Json show = json(R"({"title": "Harbour Talk", "libraryPublicId": "pod"})");
    const Json question = endQuestion(show, json(R"([{"publicId": "other", "name": "Others"}, {"publicId": "pod", "name": "Podcasts"}])"));
    CHECK(question["question"] == Json("End the subscription to Harbour Talk?"));
    CHECK(question["text"] == Json("The podcast goes for everybody who can open Podcasts, with its episodes, their files and everybody's places in them."));
    CHECK(question["confirmText"] == Json("End subscription"));
    CHECK(question["cancelText"] == Json("Keep it"));
    CHECK(endQuestion(show, {})["text"].string().starts_with("The podcast goes for everybody who can open its library, with"));
}

TEST_CASE("an administrator reads what is wrong with a feed, and that a file has yet to come")
{
    Json show = json(R"({"episodeCount": 1, "feed": {"address": "https://podcasts.baander.app/harbour.xml", "failure": "no_answer"}})");
    describeAdministeredShow(show);
    CHECK(show["feed"]["failureText"] == Json("Nothing answered at this address."));
    CHECK(show["feed"]["lines"] == json(R"([{"text": "Not read yet.", "at": null}, {"text": "Not read any more, unless somebody scans the library.", "at": null}])"));
    show = json(R"({"episodeCount": 1, "feed": {"failure": null, "readAt": "2027-01-01T10:00:00+00:00", "nextReadAt": "2027-01-01T11:00:00+00:00", "failingSince": "2026-12-31T10:00:00+00:00"}})");
    describeAdministeredShow(show);
    CHECK(show["feed"]["failureText"] == Json(""));
    CHECK(show["feed"]["lines"] == json(R"([{"text": "Read last on", "at": "2027-01-01T10:00:00+00:00"}, {"text": "Read next on", "at": "2027-01-01T11:00:00+00:00"},
        {"text": "Fails since", "at": "2026-12-31T10:00:00+00:00"}])"));
    show = json(R"({"episodeCount": 1, "feed": null})");
    describeAdministeredShow(show);
    CHECK(show["feed"].isNull());
    CHECK(show["episodesText"] == Json("1 episode"));

    CHECK(described(R"({"path": "a.mp3", "dateSource": "seen"})")["dateDoubt"] == Json("Uncertain date: the feed states none, so it is the day on which Bånder found the episode."));
    const Json awaited = described(R"({"path": "", "size": 0, "condition": "awaited", "available": false, "dateSource": "feed", "durationMs": null})");
    CHECK(awaited["plays"] == Json("Not on the server yet"));
    CHECK(awaited["sizeText"] == Json(""));
    CHECK(awaited["name"] == Json(""));
}

TEST_CASE("an administrator reads where an episode lies and what is doubtful about its date")
{
    const auto lies = [](const char *more) { return described(more); };
    const Json known = lies(R"({"path": "Harbour Talk/s02e07.mp3", "size": 1048576, "condition": "readable", "available": true, "dateSource": "tag"})");
    CHECK(known["name"] == Json("s02e07.mp3"));
    CHECK(known["folder"] == Json("Harbour Talk"));
    CHECK(known["sizeText"] == Json("1.0 MB"));
    CHECK(known["dateDoubt"] == Json(""));
    CHECK(lies(R"({"path": "a.mp3", "dateSource": "file", "publishedOn": null})")["dateDoubt"] == Json("Uncertain date: only the time of the file tells it, which a copy changes."));
    CHECK(lies(R"({"path": "a.mp3", "dateSource": "year", "publishedOn": null})")["dateDoubt"] == Json("Only the year 2026 is known."));
    CHECK(described()["dateDoubt"].isNull());

    const auto review = [](const char *reason) {
        Json one = Json::object({{"episode", episode(R"({"path": "a.mp3"})")}, {"reason", reason}});
        describePodcastReview(one, {});
        return one;
    };
    CHECK(review("uncertain_date")["reasonText"] == Json("Only the time of the file tells the date"));
    CHECK(review("uncertain_date")["isCorrectable"] == Json(true));
    CHECK(review("damaged")["reasonText"] == Json("File is damaged. Replace it and scan again"));
    CHECK(review("damaged")["isCorrectable"] == Json(false));
    CHECK(review("unsupported")["reasonText"] == Json("File holds no audio that can be played"));
}

TEST_CASE("episodes stand under their seasons, and one without a season stays among those around it")
{
    const auto one = [](const char *id, Json season) { return Json::object({{"publicId", id}, {"season", std::move(season)}}); };
    const Json::Array seasons = episodesBySeason({one("trailer", {}), one("a", 2), one("bonus", {}), one("b", 2), one("c", 1), one("d", 2)});
    REQUIRE(seasons.size() == 4);
    CHECK(seasons[0]["label"] == Json(""));
    CHECK(seasons[1]["label"] == Json("Season 2"));
    CHECK(seasons[1]["episodes"].size() == 3);
    CHECK(seasons[1]["episodes"].at(1)["publicId"] == Json("bonus"));
    CHECK(seasons[2]["label"] == Json("Season 1"));
    // A season can come twice, so its first episode names it.
    CHECK(seasons[3]["key"] == Json("d"));
    CHECK(episodesBySeason({}).empty());
}

TEST_CASE("only web addresses in the notes are links, and all else stays text")
{
    const auto parts = [](const char *notes) {
        std::string told;
        const Json all = noteParts(notes);
        for (const Json &part : all.items()) told += part["address"].isNull() ? part["text"].string() : '[' + part["address"].string() + ']';
        return told;
    };
    CHECK(parts("See https://baander.app/pier.") == "See [https://baander.app/pier].");
    CHECK(parts("(HTTP://baander.app/a?b=1&c=2), and more") == "([HTTP://baander.app/a?b=1&c=2]), and more");
    CHECK(parts("https://baander.app/a\nhttps://baander.app/b") == "[https://baander.app/a]\n[https://baander.app/b]");
    CHECK(parts("<a href=\"https://baander.app/x\">here</a>") == "<a href=\"[https://baander.app/x]\">here</a>");
    CHECK(parts("ends\u00a0https://baander.app/\u00a0here") == "ends\u00a0[https://baander.app/]\u00a0here");
    for (const char *plain : {"", "https://", "http://:80", "javascript:alert(1)", "ftp://baander.app/x", "mailto:anna@baander.app", "baander.app"}) CHECK(parts(plain) == plain);

    Json show = json(R"({"episodeCount": 1, "description": "At https://baander.app"})");
    describePodcastShow(show);
    CHECK(show["notes"].at(1) == json(R"({"text": "https://baander.app", "address": "https://baander.app"})"));
    // A list has no description.
    CHECK(described()["notes"].isNull());
}

TEST_CASE("the form of a show sends what differs")
{
    const Json show = json(R"({"title": "Harbour Talk", "author": "Coast Radio", "description": null})");
    CHECK(podcastShowForm(show, Json::object())["ready"] == Json(false));
    CHECK(podcastShowChanges(show, json(R"({"title": " Harbour Talk ", "author": "", "description": "Every week."})")) == json(R"({"author": null, "description": "Every week."})"));
    CHECK(podcastShowForm(show, json(R"({"title": ""})"))["problems"]["title"] == Json("A title cannot be empty."));
    CHECK_FALSE(podcastShowChanges(show, json(R"({"title": ""})")));
}

TEST_CASE("the form of an episode does not begin with a date that only the file tells")
{
    const Json stored = json(R"({"title": "The Old Pier", "publishedOn": "2026-12-28", "dateSource": "tag", "season": null, "number": 7, "description": null})");
    const Json form = podcastEpisodeForm(stored, Json::object());
    CHECK(form["fields"]["date"] == Json("2026-12-28"));
    CHECK(form["fields"]["season"] == Json(""));
    CHECK(podcastEpisodeChanges(stored, json(R"({"date": "2026-12-27", "season": "2", "number": ""})")) == json(R"({"date": "2026-12-27", "season": 2, "number": null})"));

    const auto problem = [&stored](const char *entered, const char *field) { return podcastEpisodeForm(stored, json(entered))["problems"][field].string(); };
    CHECK(problem(R"({"date": ""})", "date") == "A date cannot be empty.");
    for (const char *date : {R"({"date": "2026-12"})", R"({"date": "28.12.2026"})", R"({"date": "2026-13-01"})", R"({"date": "2027-02-29"})"}) CHECK(problem(date, "date") == "Write the day as 2026-12-17.");
    for (const char *number : {R"({"number": "seven"})", R"({"number": "100000"})", R"({"number": "-1"})"}) CHECK(problem(number, "number") == "Write it in digits.");

    Json uncertain = stored;
    uncertain.set("dateSource", "file").set("publishedOn", Json());
    CHECK(podcastEpisodeForm(uncertain, Json::object())["fields"]["date"] == Json(""));
    CHECK(podcastEpisodeForm(uncertain, json(R"({"title": "The New Pier"})"))["ready"] == Json(true));
}
