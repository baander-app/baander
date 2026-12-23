#include "baander/client/library/music_tracks.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <expected>
#include <memory>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

using namespace baander::client;
using What = MusicChoice::What;

namespace {

Json json(const char *text) { return *Json::parse(text); }

/** Songs s0, s1 and so on. */
Json songs(int first, int count, int unavailable = -1)
{
    Json list = Json::array();
    for (int i = first; i < first + count; ++i) {
        list.append(Json::object({{"publicId", "s" + std::to_string(i)}, {"title", std::to_string(i)}, {"albumId", "a"}, {"available", i != unavailable}}));
    }
    return list;
}

struct Fixture
{
    struct Told
    {
        std::vector<std::expected<Json, Failure>> outcomes;
        Connection connection;

        const Json &value() const { REQUIRE(outcomes.size() == 1); REQUIRE(outcomes[0]); return *outcomes[0]; }
        std::string code() const { REQUIRE(outcomes.size() == 1); REQUIRE_FALSE(outcomes[0]); return outcomes[0].error().code; }
        std::string message() const { REQUIRE(outcomes.size() == 1); REQUIRE_FALSE(outcomes[0]); return outcomes[0].error().message; }
        /** The ids of the tracks. */
        std::vector<std::string> ids() const
        {
            std::vector<std::string> all;
            for (const Json &track : value()["tracks"].items()) all.push_back(track["publicId"].string());
            return all;
        }
    };

    Fixture()
    {
        api.setServer(*Url::parse("https://music.baander.app"));
        api.setKey(std::make_shared<test::FakeKey>());
        api.setTokens({.accessToken = "access", .refreshToken = {}, .expiresAt = {}, .scope = {}});
    }

    std::shared_ptr<Told> collect(MusicChoice choice)
    {
        auto told = std::make_shared<Told>();
        told->connection = tracks.collect(std::move(choice), [told = told.get()](std::expected<Json, Failure> outcome) {
            told->outcomes.push_back(std::move(outcome));
        });
        return told;
    }
    std::string asked() { return http.last().target().substr(std::string_view("https://music.baander.app").size()); }
    void part(int first, int count, const char *next, int unavailable = -1)
    {
        http.last().answer(200, Json::object({{"data", songs(first, count, unavailable)},
            {"meta", Json::object({{"next_cursor", next == nullptr ? Json() : Json(next)}, {"has_next_page", next != nullptr}})}}));
    }

    test::ManualLoop clock;
    test::FakeHttp http;
    ApiClient api{clock.loop, http};
    MusicTracks tracks{clock.loop, api};
};

MusicChoice artist(std::string songId = {})
{
    return {.what = What::Artist, .item = json(R"({"publicId": "p", "name": "ABBA", "coverImage": {"url": "/p"}})"), .songId = std::move(songId)};
}

MusicChoice album() { return {.what = What::Album, .item = json(R"({"publicId": "a", "title": "Arrival"})")}; }

} // namespace

TEST_CASE_FIXTURE(Fixture, "every part of an artist's songs is read, and the chosen song is where the queue begins")
{
    const auto told = collect(artist("s120"));
    CHECK(asked() == "/api/songs/?artistId=p&limit=100");
    part(0, 100, "one", 7);
    CHECK(asked() == "/api/songs/?artistId=p&cursor=one&limit=100");
    part(100, 100, "two");
    CHECK(told->outcomes.empty());
    CHECK(asked() == "/api/songs/?artistId=p&cursor=two&limit=100");
    part(200, 50, nullptr);
    const std::vector<std::string> ids = told->ids();
    // One of the 250 songs cannot be played.
    REQUIRE(ids.size() == 249);
    CHECK(ids[7] == "s8");
    CHECK(told->value()["index"] == Json(119));
    CHECK(ids[119] == "s120");
    CHECK(told->value()["name"] == Json("ABBA"));
    CHECK(told->value()["sourceId"] == Json("p"));
    CHECK(told->value()["notice"] == Json(""));
    CHECK(told->value()["tracks"].at(0)["artistName"] == Json("ABBA"));
    CHECK(told->value()["tracks"].at(0)["artworkUrl"] == Json("/p"));
    CHECK(http.count() == 3);
}

TEST_CASE_FIXTURE(Fixture, "a queue takes ten thousand songs and says that there were more")
{
    const auto told = collect(artist());
    for (int i = 0; i < 100; ++i) part(i * 100, 100, ("c" + std::to_string(i)).c_str());
    CHECK(http.count() == 100);
    CHECK(told->ids().size() == MusicTracks::kLongestQueue);
    CHECK(told->value()["notice"] == Json("A queue holds at most 10,000 songs, so the artist's later songs were left out."));
}

TEST_CASE_FIXTURE(Fixture, "a server that repeats its cursor ends the list")
{
    const auto told = collect(artist());
    part(0, 1, "same");
    part(1, 1, "same");
    CHECK(told->ids().size() == 2);
}

TEST_CASE_FIXTURE(Fixture, "an album is read when its songs are not there")
{
    auto told = collect(album());
    CHECK(asked() == "/api/albums/a");
    SUBCASE("and gives its songs the names they lack")
    {
        http.last().answer(200, Json::object({{"data", Json::object({{"songs", songs(0, 2)}})}}));
        CHECK(told->ids() == std::vector<std::string>{"s0", "s1"});
        CHECK(told->value()["index"] == Json(0));
        CHECK(told->value()["tracks"].at(1)["albumName"] == Json("Arrival"));
    }
    SUBCASE("and may be empty")
    {
        http.last().answer(200, json(R"({"data": {"songs": []}})"));
        CHECK(told->message() == "This album has no songs.");
    }
    SUBCASE("or have no song that can be played")
    {
        http.last().answer(200, Json::object({{"data", Json::object({{"songs", songs(0, 1, 0)}})}}));
        CHECK(told->message() == "There are no playable songs here.");
    }
    SUBCASE("and a failure is told in the server's words, or in ours")
    {
        http.last().answer(404, json(R"({"error": {"message": "This album is gone."}})"));
        CHECK(told->message() == "This album is gone.");
        told = collect(album());
        http.last().answer(500);
        CHECK(told->message() == "Failed to load album.");
        told = collect(artist());
        http.last().answer(500);
        CHECK(told->message() == "The artist's songs could not be loaded.");
    }
    SUBCASE("unless nobody waits for it any more")
    {
        told->connection.disconnect();
        CHECK(http.last().cancelled);
    }
}

TEST_CASE_FIXTURE(Fixture, "songs that are there need no server")
{
    MusicChoice list{.songs = songs(0, 4, 1).items(), .name = "Favorite songs", .sourceId = "favorites"};
    list.index = 2;
    const auto told = collect(list);
    CHECK(told->ids() == std::vector<std::string>{"s0", "s2", "s3"});
    CHECK(told->value()["index"] == Json(1));
    CHECK(told->value()["name"] == Json("Favorite songs"));
    CHECK(told->value()["sourceId"] == Json("favorites"));

    list.index = 1;
    CHECK(collect(list)->message() == "This song is unavailable.");
    list.index = 9;
    CHECK(collect(list)->code() == "song_unavailable");
    CHECK(collect({})->message() == "There are no playable songs here.");

    MusicChoice one{.what = What::Song, .item = json(R"({"publicId": "s", "title": "SOS", "albumId": "a"})")};
    CHECK(collect(one)->value()["name"] == Json("SOS"));
    CHECK(collect(one)->value()["sourceId"] == Json("a"));
    CHECK(collect(one)->value()["tracks"].at(0)["artworkUrl"] == Json("/api/albums/a/cover?preset=small"));
    one.item.set("available", false);
    CHECK(collect(one)->message() == "This song is unavailable.");

    MusicChoice full = album();
    full.item.set("songs", songs(0, 2));
    full.item.set("artists", json(R"([{"name": "ABBA"}])"));
    full.item.set("coverImage", json(R"({"url": "/cover"})"));
    full.index = 1;
    CHECK(collect(full)->value()["index"] == Json(1));
    CHECK(collect(full)->value()["tracks"].at(0)["artistName"] == Json("ABBA"));
    CHECK(collect(full)->value()["tracks"].at(0)["artworkUrl"] == Json("/cover"));
    CHECK(http.count() == 0);
}

TEST_CASE_FIXTURE(Fixture, "shuffled songs are all there in another order")
{
    const Json fifty = songs(0, 50, 3);
    MusicChoice list{.songs = fifty.items(), .shuffled = true};
    std::vector<std::string> ids = collect(list)->ids();
    std::vector<std::string> sorted;
    for (const Json &song : fifty.items()) {
        if (song["available"].boolean()) sorted.push_back(song["publicId"].string());
    }
    CHECK(ids != sorted);
    std::ranges::sort(ids);
    std::ranges::sort(sorted);
    CHECK(ids == sorted);
    list.index = 12;
    CHECK(collect(list)->ids().front() == "s12");
    CHECK(collect(list)->value()["index"] == Json(0));
}

TEST_CASE_FIXTURE(Fixture, "a play is overtaken by the next one, and what joins the queue is not")
{
    const auto first = collect(album());
    auto &read = http.last();
    MusicChoice queued = album();
    queued.queued = true;
    const auto joining = collect(queued);
    auto &joined = http.last();
    CHECK(first->outcomes.empty());

    const auto second = collect({.songs = songs(5, 1).items()});
    CHECK(first->code() == "overtaken");
    CHECK(read.cancelled);
    CHECK(second->ids() == std::vector<std::string>{"s5"});
    joined.answer(200, Json::object({{"data", Json::object({{"songs", songs(0, 2)}})}}));
    CHECK(joining->ids().size() == 2);
    CHECK(first->outcomes.size() == 1);
}
