#include "baander/client/playback/song_lookup.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <optional>
#include <string>
#include <vector>

using namespace baander::client;

namespace {

struct Fixture
{
    Fixture()
    {
        for (ApiClient *client : {&api, &other}) {
            client->setServer(*Url::parse("https://music.baander.app"));
            client->setKey(std::make_shared<test::FakeKey>());
            client->setTokens({.accessToken = "access", .refreshToken = {}, .expiresAt = std::nullopt, .scope = {}});
        }
        songs->setApiClient(&api);
    }

    void resolve(const std::vector<std::string> &ids)
    {
        answer.reset();
        songs->resolve(ids, [this](bool ok) { answer = ok; });
    }

    /** Answers the last request with these songs. */
    void give(const std::vector<std::string> &ids, int status = 200)
    {
        Json data = Json::array();
        for (const std::string &id : ids) data.append(Json::object({{"publicId", id}, {"title", "Title " + id}}));
        http.last().answer(status, Json::object({{"data", std::move(data)}}));
    }

    std::string titleOf(const std::string &id) const { return songs->tracks({id}).front()["title"].string(); }

    test::ManualLoop clock;
    test::FakeHttp http;
    ApiClient api{clock.loop, http};
    ApiClient other{clock.loop, http};
    std::unique_ptr<SongLookup> songs = std::make_unique<SongLookup>(clock.loop);
    std::optional<bool> answer;
};

Json song(const char *id)
{
    return Json::object({{"publicId", id}, {"title", "Own"}, {"artworkUrl", "/own"}});
}

std::vector<std::string> numbered(int from, int to)
{
    std::vector<std::string> ids;
    for (int i = from; i < to; ++i) ids.push_back("song-" + std::to_string(i));
    return ids;
}

} // namespace

TEST_CASE("a song is read into the form of the queue")
{
    Fixture f;
    f.resolve({"a", "b"});
    REQUIRE(f.http.count() == 1);
    CHECK(f.http.last().target() == "https://music.baander.app/api/songs/?limit=100&publicIds=a,b");
    CHECK_FALSE(f.answer);
    const Json first = Json::object({{"publicId", "a"}, {"title", "Sne"}, {"artistName", "Bo"}, {"albumName", "Nordlys"},
                                     {"albumId", "album"}, {"albumLanguage", "da"}, {"length", 201.44}, {"available", false}, {"year", 2024}});
    const Json second = Json::object({{"publicId", "b"}, {"albumName", "Nordlys"}});
    f.http.last().answer(200, Json::object({{"data", Json::array({first, second})}}));
    CHECK(f.answer == true);

    const Json::Array tracks = f.songs->tracks({"b", "a"});
    CHECK(tracks[1] == Json::object({
        {"kind", "song"}, {"publicId", "a"}, {"title", "Sne"}, {"artistName", "Bo"}, {"albumName", "Nordlys"}, {"subtitle", "Bo"},
        {"albumId", "album"}, {"albumPublicId", "album"}, {"albumLanguage", "da"}, {"length", 201.44}, {"duration", 201.44},
        {"lengthText", "3:21"}, {"available", false}, {"year", 2024}, {"artworkUrl", "/api/albums/album/cover?preset=small"}}));
    CHECK(tracks[0]["subtitle"].string() == "Nordlys");
    CHECK(tracks[0]["available"].boolean());
}

TEST_CASE("only unknown songs are read, each once, and no more than a hundred at a time")
{
    Fixture f;
    f.songs->remember({song("own")});
    std::vector<std::string> ids = numbered(0, 130);
    ids.insert(ids.begin(), {"own", "", "song-0"});
    f.resolve(ids);
    CHECK(f.http.last().target() == "https://music.baander.app/api/songs/?limit=100&publicIds=" + join(numbered(0, 100), ","));
    f.give(numbered(0, 100));
    CHECK_FALSE(f.answer);
    REQUIRE(f.http.count() == 2);
    CHECK(f.http.last().target() == "https://music.baander.app/api/songs/?limit=100&publicIds=" + join(numbered(100, 130), ","));
    f.give(numbered(100, 130));
    CHECK(f.answer == true);
    CHECK(f.titleOf("song-129") == "Title song-129");
    // It keeps the track of this device's own queue, with what the server does not send.
    CHECK(f.songs->tracks({"own"}).front() == song("own"));
}

TEST_CASE("known songs are answered in the next turn without a request")
{
    Fixture f;
    f.songs->remember({song("own")});
    f.resolve({"own"});
    CHECK_FALSE(f.answer);
    f.clock.settle();
    CHECK(f.answer == true);
    CHECK(f.http.count() == 0);
}

TEST_CASE("a song that the library no longer has is there as unavailable")
{
    Fixture f;
    f.resolve({"a", "gone"});
    f.give({"a"});
    CHECK(f.answer == true);
    CHECK(f.songs->tracks({"gone"}).front()
          == Json::object({{"kind", "song"}, {"publicId", "gone"}, {"title", "Unavailable track"}, {"available", false}}));
    f.resolve({"gone"});
    CHECK(f.http.count() == 1);
}

TEST_CASE("a page that fails ends the lookup and keeps the pages before it")
{
    Fixture f;
    f.resolve(numbered(0, 150));
    f.give(numbered(0, 100));
    REQUIRE(f.http.count() == 2);
    f.http.last().fail(HttpError::Unreachable);
    CHECK(f.answer == false);
    CHECK(f.songs->isKnown("song-99"));
    CHECK_FALSE(f.songs->isKnown("song-100"));
    const Json unknown = f.songs->tracks({"song-100"}).front();
    CHECK(unknown == Json::object({{"kind", "song"}, {"publicId", "song-100"}, {"title", "Unknown track"}, {"unresolved", true}, {"available", true}}));

    // A queue that shows the stand-in is no knowledge of the song, so the next lookup asks again.
    f.songs->remember({unknown});
    f.resolve({"song-100"});
    REQUIRE(f.http.count() == 3);
    f.give({"song-100"});
    CHECK(f.titleOf("song-100") == "Title song-100");
}

TEST_CASE("another account knows none of the songs, and an answer for the earlier one is dropped")
{
    Fixture f;
    f.songs->remember({song("own")});
    f.resolve({"a"});
    f.songs->setApiClient(&f.api);
    CHECK(f.songs->isKnown("own"));
    f.songs->setApiClient(&f.other);
    CHECK_FALSE(f.songs->isKnown("own"));
    f.give({"a"});
    CHECK(f.answer == false);
    CHECK_FALSE(f.songs->isKnown("a"));

    f.songs->setApiClient(nullptr);
    f.resolve({"a"});
    CHECK_FALSE(f.answer);
    f.clock.settle();
    CHECK(f.answer == false);
    CHECK(f.http.count() == 1);
}

TEST_CASE("a lookup that is gone answers nobody")
{
    Fixture f;
    f.resolve({"a"});
    f.songs->resolve({}, [&f](bool ok) { f.answer = ok; });
    f.songs.reset();
    f.clock.settle();
    f.give({"a"});
    CHECK_FALSE(f.answer);
}
