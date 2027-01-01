#include "baander/client/app/podcast_names.h"

#include "names_fixture.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

constexpr const char *kEpisode = R"({"publicId": "pier", "title": "The Old Pier", "show": {"publicId": "talk", "title": "Harbour Talk"}, "publishedOn": "2026-12-28",
    "year": 2026, "season": 2, "number": 7, "durationMs": 3480000, "listening": {"position": null, "finishedAt": null}})";
constexpr const char *kShow = R"({"publicId": "talk", "title": "Harbour Talk", "author": "Coast Radio", "episodeCount": 2, "description": "At https://baander.app",
    "choice": {"oldestFirst": false, "speed": null}})";

std::string list(const char *row)
{
    return std::string("[") + row + "]";
}

struct Fixture : test::NamesFixture
{
    Fixture() : NamesFixture(addPodcastNames) {}
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "shows and episodes come with their words and follow the server")
{
    const auto next = watch("podcasts.continueListening", R"({"dates": {"day": "d. MMMM y"}})");
    Json upNext = *Json::parse(kEpisode);
    answer("GET /api/user/continue-listening/episodes?limit=50&page=1", '[' + upNext.set("isNext", true).dump() + ']');
    CHECK(next->row(0)["progressText"] == Json("Up next, 58 min"));
    CHECK(next->row(0)["dateText"] == Json("28. December 2026"));
    const auto newest = watch("podcasts.episodes", R"({"limit": 20, "q": ""})");
    answer("GET /api/podcasts/episodes?limit=20&page=1", list(kEpisode));
    CHECK(newest->row(0)["showLineText"] == Json("Harbour Talk · 28 Dec 2026"));
    const auto shows = watch("podcasts.shows", R"({"sort": "latest_desc", "limit": 24})");
    answer("GET /api/podcasts/shows?limit=24&page=1&sort=latest_desc", list(kShow));
    CHECK(shows->row(0)["episodesText"] == Json("2 episodes"));
    const auto show = watch("podcasts.show", R"({"showId": "talk"})");
    answer("GET /api/podcasts/shows/talk", kShow);
    CHECK(show->value()["value"]["choice"]["oldestFirst"] == Json(false));
    CHECK(show->value()["value"]["notes"].size() == 2);
    const auto episodes = watch("podcasts.episodesBySeason", R"({"showId": "talk", "q": "pier"})");
    answer("GET /api/podcasts/shows/talk/episodes?limit=50&page=1&q=pier", list(kEpisode));
    CHECK(episodes->row(0)["label"] == Json("Season 2"));
    CHECK(episodes->row(0)["episodes"].at(0)["lineText"] == Json("28 Dec 2026 · Episode 7"));
    const auto episode = watch("podcasts.episode", R"({"episodeId": "pier"})");
    answer("GET /api/podcasts/episodes/pier", kEpisode);
    CHECK(episode->value()["value"]["fullName"] == Json("The Old Pier, Harbour Talk"));

    // The list of the shows holds nothing of the member, so that listening does not read it again.
    SUBCASE("a position")
    {
        change("activity");
        pass(1s);
        CHECK(asking().size() == 5);
    }
    SUBCASE("a scan")
    {
        change("catalog");
        pass(1s);
        CHECK(asking().size() == 6);
    }
}

TEST_CASE_FIXTURE(Fixture, "a show or an episode that is gone says so")
{
    const auto show = watch("podcasts.show", R"({"showId": "talk"})");
    answer("GET /api/podcasts/shows/talk", R"({"message": "Not found"})", 404);
    CHECK(show->value()["failure"]["message"] == Json("This show is no longer in your libraries."));
    const auto episode = watch("podcasts.episode", R"({"episodeId": "pier"})");
    answer("GET /api/podcasts/episodes/pier", R"({"message": "Not found"})", 404);
    CHECK(episode->value()["failure"]["message"] == Json("This episode is no longer in your libraries."));
}

TEST_CASE_FIXTURE(Fixture, "a subscription has the lists read again")
{
    const auto subscriptions = watch("podcasts.subscriptions", R"({"administrator": false})");
    const std::string own = "GET /api/podcasts/subscriptions";
    answer(own, R"({"maySubscribe": true, "libraries": [{"publicId": "pod", "name": "Podcasts"}], "subscriptions": []})");
    CHECK(subscriptions->value()["value"]["canSubscribe"] == Json(true));
    const auto shows = watch("podcasts.shows");
    const std::string list = "GET /api/podcasts/shows?limit=50&page=1";
    answer(list, "[]");

    call("podcasts.subscribe", R"({"address": " ", "library": "pod"})");
    CHECK(answers.back().error().message == "Enter the address of a podcast. It begins with https://.");
    CHECK(asking().empty());
    call("podcasts.subscribe", R"({"address": " https://podcasts.baander.app/harbour.xml ", "library": "pod"})");
    CHECK(asked("POST /api/podcasts/subscriptions").json() == *Json::parse(R"({"address": "https://podcasts.baander.app/harbour.xml", "library": "pod"})"));
    SUBCASE("that the server takes")
    {
        answer("POST /api/podcasts/subscriptions", R"({"show": "talk"})", 201);
        REQUIRE(answers.back());
        CHECK(answers.back()->value["show"] == Json("talk"));
        answer(list, std::string("[") + kShow + "]");
        CHECK(shows->value()["rows"].size() == 1);
        CHECK(asking() == std::vector<std::string>{own});
    }
    SUBCASE("or refuses in a sentence of its own")
    {
        answer("POST /api/podcasts/subscriptions", R"({"message": "There is no podcast at this address.", "code": 422, "details": {"reason": "no_podcast"}})", 422);
        CHECK(answers.back().error().message == "There is no podcast at this address.");
        CHECK(answers.back().error().reason == "no_podcast");
        CHECK(asking().empty());
    }
}

TEST_CASE_FIXTURE(Fixture, "a list from another app is brought, followed and ended")
{
    const std::string own = "GET /api/podcasts/subscriptions", bring = "POST /api/podcasts/subscriptions/list?library=pod";
    const auto left = [](int waiting, const char *refused) {
        return R"({"maySubscribe": true, "libraries": [{"publicId": "pod", "name": "Podcasts"}], "subscriptions": [], "list": {"waiting": )" + std::to_string(waiting)
            + R"(, "refused": )" + refused + "}}";
    };
    const auto subscriptions = watch("podcasts.subscriptions");
    answer(own, left(0, "[]"));
    const auto list = [&] { return subscriptions->value()["value"]["list"]; };
    CHECK(list()["waitingText"] == Json(""));

    call("podcasts.bringList", R"({"library": "pod"})", "<opml/>");
    CHECK(asked(bring).request.body == "<opml/>");
    answer(bring, R"({"found": 5, "known": 1, "added": 3})", 202);
    REQUIRE(answers.back());
    CHECK(answers.back()->value == *Json::parse(R"({"message": "Bånder adds 3 podcasts, which takes about a minute. You need not wait here."})"));
    pass(1s);
    answer(own, left(3, "[]"));
    CHECK(list()["waitingText"] == Json("3 podcasts of your list are still to come."));
    // The server announces each of them.
    change("catalog");
    pass(1s);
    answer(own, left(2, R"([{"name": "Night Tales", "address": null, "message": "This is no address."}])"));
    CHECK(list()["waitingText"] == Json("2 podcasts of your list are still to come."));
    CHECK(list()["refusedText"] == Json("1 podcast of your list could not be added."));

    call("podcasts.endList", R"({"part": "waiting"})");
    CHECK(asked("DELETE /api/podcasts/subscriptions/list/waiting").request.body.empty());
    answer("DELETE /api/podcasts/subscriptions/list/waiting", "null", 204);
    REQUIRE(answers.back());
    answer(own, left(0, R"([{"name": "Night Tales", "address": null, "message": "This is no address."}])"));
    CHECK(list()["waitingText"] == Json(""));
    call("podcasts.endList", R"({"part": "waiting"})");
    asked("DELETE /api/podcasts/subscriptions/list/waiting").answer(500, Json::object());
    CHECK(answers.back().error().message == "The rest of the list could not be stopped. Try again.");
    call("podcasts.endList", R"({"part": "refused"})");
    asked("DELETE /api/podcasts/subscriptions/list/refused").answer(500, Json::object());
    CHECK(answers.back().error().message == "The note could not be removed. Try again.");
    call("podcasts.endList", "{}");
    CHECK(answers.back().error().code == "missing_parameter");
}

TEST_CASE_FIXTURE(Fixture, "a list that the server does not take says why")
{
    const std::string bring = "POST /api/podcasts/subscriptions/list?library=pod";
    const auto refusal = [&](std::string file) {
        call("podcasts.bringList", R"({"library": "pod"})", std::move(file));
        return answers.empty() ? Failure{} : answers.back().error();
    };
    CHECK(refusal("").message == "This file is empty or cannot be read.");
    CHECK(refusal(std::string(4 * 1024 * 1024 + 1, 'x')).message == "This file is too large for a list of podcasts.");
    CHECK(asking().empty());
    refusal(std::string(4 * 1024 * 1024, 'x'));
    answer(bring, R"({"message": "This is no list of podcasts. Look for an export as OPML in the other app.", "code": 422, "details": {"reason": "no_list"}})", 422);
    CHECK(answers.back().error().message == "This is no list of podcasts. Look for an export as OPML in the other app.");
    CHECK(answers.back().error().reason == "no_list");
}

TEST_CASE_FIXTURE(Fixture, "a member saves their own subscriptions")
{
    const std::string read = "GET /api/podcasts/subscriptions/list";
    call("podcasts.exportList", "{}");
    test::FakeHttp::Exchange &exchange = asked(read);
    exchange.head(200, {{"Content-Type", "text/x-opml; charset=UTF-8"}});
    exchange.done({.error = HttpError::None, .detail = {}, .body = "<opml version=\"2.0\"/>"});
    clock.settle();
    REQUIRE(answers.back());
    CHECK(answers.back()->body == "<opml version=\"2.0\"/>");
    CHECK(answers.back()->bodyType == "text/x-opml; charset=UTF-8");
    call("podcasts.exportList", "{}");
    asked(read).fail(HttpError::Unreachable);
    clock.settle();
    CHECK(answers.back().error() == failure("server_unreachable", "Your subscriptions could not be saved. Try again."));
}

TEST_CASE_FIXTURE(Fixture, "a subscription is ended after a question")
{
    const auto show = watch("podcasts.show", R"({"showId": "talk", "administrator": true, "utcOffset": 60, "dates": {"day": "d. MMMM y"}})");
    Json followed = *Json::parse(kShow);
    followed.set("feed", *Json::parse(R"({"isOwn": false, "unansweredSince": "2020-12-24T10:00:00+00:00"})"));
    answer("GET /api/podcasts/shows/talk", followed.dump());
    CHECK(show->value()["value"]["mayEnd"] == Json(true));
    CHECK(show->value()["value"]["unansweredText"] == Json("Not reached since 24. December 2020"));
    call("podcasts.endQuestion", R"({"show": {"title": "Harbour Talk", "libraryPublicId": "pod"}, "libraries": [{"publicId": "pod", "name": "Podcasts"}]})");
    CHECK(answers.back()->value["question"] == Json("End the subscription to Harbour Talk?"));
    const auto shows = watch("podcasts.shows");
    const std::string list = "GET /api/podcasts/shows?limit=50&page=1";
    answer(list, std::string("[") + kShow + "]");
    call("podcasts.endSubscription", R"({"showId": "talk"})");
    CHECK(asked("DELETE /api/podcasts/shows/talk/subscription").request.body.empty());
    answer("DELETE /api/podcasts/shows/talk/subscription", "null", 204);
    REQUIRE(answers.back());
    answer(list, "[]");
    CHECK(shows->value()["rows"].empty());
}

TEST_CASE_FIXTURE(Fixture, "a finished mark is saved and what shows the episode is read again")
{
    const auto started = watch("podcasts.continueListening");
    answer("GET /api/user/continue-listening/episodes?limit=50&page=1", list(kEpisode));
    call("podcasts.setFinished", R"({"episodeId": "pier", "finished": true})");
    CHECK(asked("PUT /api/podcasts/episodes/pier/finished").json() == *Json::parse(R"({"finished": true})"));
    answer("PUT /api/podcasts/episodes/pier/finished", R"({"position": null, "finishedAt": "2026-12-29T12:00:00Z"})");
    REQUIRE(answers.back());
    answer("GET /api/user/continue-listening/episodes?limit=50&page=1", "[]");
    CHECK(started->value()["rows"].empty());

    call("podcasts.setFinished", R"({"episodeId": "pier", "finished": true})");
    asked("PUT /api/podcasts/episodes/pier/finished").answer(500, Json::object());
    CHECK(answers.back().error().message == "Could not mark the episode as finished. Try again.");
}

TEST_CASE_FIXTURE(Fixture, "a member turns a show around and gives it a speed, which the player hears of")
{
    std::vector<std::string> followed;
    names.addAction("spoken.followShow", [&followed](const NamedCall &call) {
        followed.push_back(call.parameters["show"].string());
        return NamedReply{};
    });
    const auto episodes = watch("podcasts.episodesBySeason", R"({"showId": "talk"})");
    const std::string read = "GET /api/podcasts/shows/talk/episodes?limit=50&page=1";
    answer(read, list(kEpisode));
    call("podcasts.setOrder", R"({"showId": "talk", "oldestFirst": true})");
    CHECK(asked("PUT /api/podcasts/shows/talk/order").json() == *Json::parse(R"({"oldestFirst": true})"));
    answer("PUT /api/podcasts/shows/talk/order", R"({"oldestFirst": true, "speed": null})");
    REQUIRE(answers.back());
    answer(read, list(kEpisode));
    CHECK(followed.empty());

    call("podcasts.setSpeed", R"({"showId": "talk", "speed": 1.5})");
    CHECK(asked("PUT /api/podcasts/shows/talk/speed").json() == *Json::parse(R"({"speed": 1.5})"));
    answer("PUT /api/podcasts/shows/talk/speed", R"({"oldestFirst": true, "speed": 1.5})");
    CHECK(followed == std::vector<std::string>{"talk"});
    // None gives the show the member's default speed again.
    call("podcasts.setSpeed", R"({"showId": "talk", "speed": null})");
    CHECK(asked("PUT /api/podcasts/shows/talk/speed").json() == *Json::parse(R"({"speed": null})"));
    asked("PUT /api/podcasts/shows/talk/speed").answer(500, Json::object());
    CHECK(answers.back().error().message == "Could not change the speed of the show. Try again.");
    CHECK(followed.size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "a member turns messages about new episodes on and off")
{
    const std::string read = "GET /api/podcasts/shows/talk", save = "PUT /api/podcasts/shows/talk/messages";
    const auto with = [](const char *notify) {
        return std::string(R"({"publicId": "talk", "title": "Harbour Talk", "choice": {"oldestFirst": false, "speed": null, "notify": )") + notify + "}}";
    };
    const auto show = watch("podcasts.show", R"({"showId": "talk"})");
    const auto notify = [&] { return show->value()["value"]["choice"]["notify"]; };
    answer(read, with("false"));
    CHECK(notify() == Json(false));

    SUBCASE("and the last of two quick changes stays")
    {
        call("podcasts.setMessages", R"({"showId": "talk", "notify": true})");
        call("podcasts.setMessages", R"({"showId": "talk", "notify": false})");
        CHECK(asking() == std::vector<std::string>{save});
        CHECK(asked(save).json() == *Json::parse(R"({"notify": true})"));
        answer(save, R"({"oldestFirst": false, "speed": null, "notify": true})");
        CHECK(asked(save).json() == *Json::parse(R"({"notify": false})"));
        CHECK(asking() == std::vector<std::string>{save});
        answer(save, R"({"oldestFirst": false, "speed": null, "notify": false})");
        REQUIRE(answers.back());
        CHECK(answers.back()->value["notify"] == Json(false));
        answer(read, with("false"));
        CHECK(notify() == Json(false));
    }
    SUBCASE("on another device too")
    {
        change("activity");
        pass(1s);
        answer(read, with("true"));
        CHECK(notify() == Json(true));
    }
    SUBCASE("unless the server cannot save it")
    {
        call("podcasts.setMessages", R"({"showId": "talk", "notify": true})");
        asked(save).answer(500, Json::object());
        CHECK(answers.back().error().message == "Could not change the notifications of the show. Try again.");
        CHECK(notify() == Json(false));
        CHECK(asking().empty());
    }
    SUBCASE("for a show that is still there")
    {
        call("podcasts.setMessages", R"({"showId": "talk", "notify": true})");
        answer(save, R"({"message": "Not found"})", 404);
        answer(read, R"({"message": "Not found"})", 404);
        CHECK(show->value()["failure"]["message"] == Json("This show is no longer in your libraries."));
    }
    SUBCASE("with a show and a choice")
    {
        call("podcasts.setMessages", R"({"showId": "talk"})");
        CHECK(answers.back().error().code == "missing_parameter");
    }
}

TEST_CASE_FIXTURE(Fixture, "an administrator corrects shows and episodes")
{
    const auto review = watch("podcasts.review");
    const std::string reviews = "GET /api/admin/podcasts/review?limit=50&page=1";
    answer(reviews, R"([{"episode": )" + std::string(kEpisode) + R"(, "reason": "uncertain_date"}])");
    CHECK(review->row(0)["isCorrectable"] == Json(true));

    call("podcasts.correctEpisode", R"({"episodeId": "pier", "episode": {"title": "The Old Pier", "dateSource": "file"}, "fields": {"date": "2026-12-28"}})");
    CHECK(asked("PATCH /api/admin/podcasts/episodes/pier").json() == *Json::parse(R"({"date": "2026-12-28"})"));
    answer("PATCH /api/admin/podcasts/episodes/pier", kEpisode);
    REQUIRE(answers.back());
    answer(reviews, "[]");
    call("podcasts.correctShow", R"({"showId": "talk", "show": {"title": "Harbour Talk"}, "fields": {"author": "Coast Radio"}})");
    CHECK(asked("PATCH /api/admin/podcasts/shows/talk").json() == *Json::parse(R"({"author": "Coast Radio"})"));
    answer("PATCH /api/admin/podcasts/shows/talk", R"({"message": "The title is too long."})", 422);
    CHECK(answers.back().error().message == "The title is too long.");
    call("podcasts.correctShow", R"({"showId": "talk", "show": {"title": "Harbour Talk"}, "fields": {"title": ""}})");
    CHECK(answers.back().error().message == "A title cannot be empty.");
    call("podcasts.setCover", R"({"showId": "talk"})", "picture", "image/png");
    answer("POST /api/admin/podcasts/shows/talk/cover", kShow);
    REQUIRE(answers.back());
    pass(1s);
    CHECK(asking() == std::vector<std::string>{reviews});
}

TEST_CASE_FIXTURE(Fixture, "a search finds shows and episodes, and says when there are more")
{
    const auto found = watch("search.podcasts", R"({"q": " pier ", "shows": 3, "dates": {"day": "d. MMMM y"}})");
    answer("GET /api/podcasts/shows?limit=3&q=pier", "[]");
    CHECK(found->value()["loading"] == Json(true));
    asked("GET /api/podcasts/episodes?limit=50&q=pier").answer(200, *Json::parse(R"({"data": )" + list(kEpisode) + R"(, "meta": {"current_page": 1, "last_page": 25, "per_page": 50, "total": 1234}})"));
    clock.settle();
    CHECK(found->value()["value"]["episodes"].at(0)["dateText"] == Json("28. December 2026"));
    CHECK(found->value()["value"]["message"] == Json("These are the newest 1 of 1,234 episodes. Add a word to find fewer."));

    const auto few = watch("search.podcasts", R"({"q": "ferry"})");
    answer("GET /api/podcasts/shows?limit=12&q=ferry", list(kShow));
    answer("GET /api/podcasts/episodes?limit=50&q=ferry", "[]");
    CHECK(few->value()["value"]["message"] == Json(""));
    CHECK(few->value()["total"] == Json(1));
}
