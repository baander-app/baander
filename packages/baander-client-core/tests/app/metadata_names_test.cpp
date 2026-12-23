#include "baander/client/app/metadata_names.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"admin-metadata", "libraries"};
        addMetadataNames(names, clock.loop, api, live);
        goLive();
        clock.settle();
        first = http.count();
    }

    Registry::Report receive()
    {
        return [this](NamedOutcome outcome) { outcomes.push_back(std::move(outcome)); };
    }
    void call(std::string_view name, const char *parameters = "{}", std::string body = {}, std::string bodyType = {})
    {
        connection = names.call(name, {.parameters = json(parameters), .body = std::move(body), .bodyType = std::move(bodyType)}, receive());
        clock.settle();
    }
    void watch(std::string_view name, const char *parameters = "{}")
    {
        watched = names.watch(name, {.parameters = json(parameters)}, [this](NamedOutcome outcome) { states.push_back(std::move(outcome->value)); });
        clock.settle();
    }
    std::string asked()
    {
        if (http.count() == first) return {};
        return http.last().request.method + ' ' + http.last().target().substr(std::string_view("https://music.baander.app").size());
    }
    void answer(int status, const char *body = "null") { http.last().answer(status, json(body)); }
    std::string refusal() const { return outcomes.back() ? "" : outcomes.back().error().message; }
    const Json &value() const { return outcomes.back()->value; }

    Registry names;
    std::vector<NamedOutcome> outcomes;
    std::vector<Json> states;
    Connection connection;
    Connection watched;
    std::size_t first = 0;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a form shows an edit within the call that makes it")
{
    watch("metadata.draft");
    CHECK(states.back()["kind"] == Json(""));
    call("metadata.receive", R"({"kind": "song", "publicId": "s1", "item": {"title": "Carey", "track": 4, "lockedFields": []}})");
    CHECK(states.back()["title"] == Json("Carey"));
    connection = names.call("metadata.edit", {.parameters = json(R"({"field": "title", "value": "Carey!"})")}, receive());
    CHECK(states.back()["title"] == Json("Carey!"));

    std::vector<Json> news;
    const Connection heard = names.watch("metadata.news", {}, [&news](NamedOutcome outcome) { news.push_back(outcome->value); });
    call("metadata.save");
    CHECK(asked() == "PATCH /api/songs/s1");
    CHECK(news.empty());
    answer(200, R"({"data": {"title": "Carey!"}})");
    REQUIRE(news.size() == 1);
    CHECK(news[0] == json(R"({"kind": "song", "item": {"publicId": "s1", "title": "Carey!"}, "message": "Song updated", "tone": "success"})"));

    call("metadata.lock", R"({"field": "title", "locked": true})");
    CHECK(http.last().json() == json(R"({"lockedFields": ["title"]})"));
    call("metadata.leave");
    CHECK(states.back()["kind"] == Json(""));

    call("metadata.forms");
    CHECK(value()["song"]["label"] == Json("Song"));
}

TEST_CASE_FIXTURE(Fixture, "a cover answers with the new picture of its item")
{
    call("albums.setCover", R"({"publicId": "a/1"})", "bytes", "image/png");
    CHECK(asked() == "POST /api/albums/a%2F1/cover");
    CHECK(http.last().request.body.contains("name=\"cover\""));
    answer(200, R"({"url": "/api/images/i1/file"})");
    CHECK(value() == json(R"({"publicId": "a/1", "coverImage": {"url": "/api/images/i1/file"}})"));

    call("artists.setCover", R"({"publicId": "b1"})", "bytes", "image/gif");
    CHECK(refusal() == "Only JPEG, PNG and WebP images are supported.");
    call("artists.setCover", R"({"publicId": "b1"})", std::string(10 * 1024 * 1024 + 1, 'x'), "image/png");
    CHECK(refusal() == "The image must be 10 MB or smaller.");
    CHECK(http.count() == first + 1);

    call("artists.removeCover", R"({"publicId": "b1"})");
    CHECK(asked() == "DELETE /api/artists/b1/cover");
    CHECK(http.last().request.body.empty());
    answer(204);
    CHECK(value() == json(R"({"publicId": "b1", "coverImage": null})"));
}

TEST_CASE_FIXTURE(Fixture, "a movie is asked for its changes only")
{
    call("movies.update", R"({"movieId": "m1", "movie": {"title": "Dune", "year": 1984, "tagline": "x"}, "edited": {"title": "Dune", "year": "", "tagline": "x"}})");
    CHECK(asked() == "PATCH /api/movies/m1");
    CHECK(http.last().json() == json(R"({"clearFields": ["year"]})"));
    answer(200, R"({"data": {"publicId": "m1", "title": "Dune", "year": null}})");
    CHECK(value()["title"] == Json("Dune"));

    const auto count = http.count();
    call("movies.update", R"({"movieId": "m1", "movie": {"title": "Dune"}, "edited": {"title": "Dune"}})");
    CHECK(value().isNull());
    call("movies.update", R"({"movieId": "m1", "movie": {"title": "Dune"}, "edited": {"title": ""}})");
    CHECK(refusal() == "Title cannot be empty.");
    CHECK(http.count() == count);

    call("movies.update", R"({"movieId": "m1", "movie": {}, "edited": {"title": "Dune"}})");
    answer(200, "{}");
    CHECK(refusal() == "The server returned no updated movie.");
}

TEST_CASE_FIXTURE(Fixture, "a movie's artwork answers with the movie that has it")
{
    call("movies.setArtwork", R"({"movieId": "m1", "kind": "backdrop", "movie": {"title": "Dune"}})", "bytes", "image/webp");
    CHECK(asked() == "POST /api/movies/m1/artwork/backdrop");
    CHECK(http.last().request.body.contains("name=\"image\""));
    answer(200, R"({"url": "/api/images/i2/file"})");
    CHECK(value() == json(R"({"title": "Dune", "backdropUrl": "/api/images/i2/file", "lockedFields": ["backdropUrl"]})"));

    call("movies.setArtwork", R"({"movieId": "m1", "kind": "poster"})", "bytes", "image/webp");
    answer(200, "{}");
    CHECK(refusal() == "The server returned no image URL.");

    call("movies.removeArtwork", R"({"movieId": "m1", "kind": "poster", "movie": {"posterUrl": "x"}})");
    CHECK(asked() == "DELETE /api/movies/m1/artwork/poster");
    CHECK(http.last().request.body.empty());
    answer(204);
    CHECK(value() == json(R"({"posterUrl": null, "lockedFields": ["posterUrl"]})"));
}

TEST_CASE_FIXTURE(Fixture, "duplicates follow the metadata and are merged")
{
    watch("duplicates.library", R"({"libraryId": "l1"})");
    CHECK(asked() == "GET /api/admin/albums/duplicates?libraryId=l1");
    answer(200, R"({"data": [{"albumIds": ["a", "b"], "confidence": 0.9, "albums": []}]})");
    CHECK(states.back()["rows"].at(0)["confidenceText"] == Json("High (90%)"));
    change("admin-metadata");
    pass(2s);
    CHECK(http.count() > first + 1);

    watch("duplicates.album", R"({"publicId": "a"})");
    CHECK(asked() == "GET /api/albums/a/duplicates");

    call("albums.mergeChoice", R"({"albums": [{"publicId": "a", "title": "One"}, {"publicId": "b", "title": "Two"}], "keptId": "a"})");
    CHECK(value()["mergedId"] == Json("b"));
    call("albums.merge", R"({"targetPublicId": "a", "sourcePublicId": "b"})");
    CHECK(asked() == "POST /api/albums/merge");
    CHECK(http.last().json() == json(R"({"targetPublicId": "a", "sourcePublicId": "b"})"));
}

TEST_CASE_FIXTURE(Fixture, "a match with MusicBrainz reports its steps and its result")
{
    watch("musicMatch");
    call("musicMatch.open", R"({"itemType": "song", "publicId": "s1", "title": "Carey", "artist": "Joni"})");
    CHECK(asked() == "GET /api/admin/metadata/match/song/s1/candidates");
    CHECK(states.back()["searching"] == Json(true));
    call("musicMatch.apply");
    CHECK_FALSE(outcomes.back());

    call("musicMatch.pick", R"({"candidate": "rec-1"})");
    CHECK(states.back()["comparing"] == Json(true));
    answer(200, R"({"data": {"type": "song", "candidateId": "rec-1", "fields": [{"key": "year", "field": "year", "current": 1970, "proposed": 1971, "changes": true}]}})");
    call("musicMatch.tick", R"({"key": "year", "on": true})");
    CHECK(states.back()["ticks"]["year"] == Json(true));
    call("musicMatch.rows");
    CHECK(value().size() == 3);

    call("musicMatch.apply");
    CHECK(http.last().json()["fields"] == json(R"([{"key": "year", "current": 1970}])"));
    answer(200, R"({"data": {"fields": ["year"]}})");
    CHECK(value()["message"] == Json("Matched with MusicBrainz: Year."));
    call("musicMatch.close");
    CHECK(states.back()["itemType"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "a video is searched, matched, ordered and its files are assigned")
{
    call("videoMatches.search", R"({"kind": "series", "publicId": "s1", "title": " "})");
    CHECK(refusal() == "Enter a title to search.");
    CHECK(asked().empty());
    call("videoMatches.search", R"({"kind": "series", "publicId": "s1", "title": " Dark "})");
    CHECK(asked() == "GET /api/admin/video-matches/series/s1/candidates?q=Dark&view=search");
    answer(200, R"({"data": {"providers": []}})");
    CHECK(value()["providers"].empty());

    call("videoMatches.apply", R"({"kind": "series", "publicId": "s1", "provider": "tvdb", "candidateId": "7"})");
    CHECK(asked() == "POST /api/admin/video-matches/series/s1/apply");
    CHECK(http.last().json() == json(R"({"provider": "tvdb", "candidateId": "7"})"));

    call("videoMatches.orderings", R"({"kind": "series", "publicId": "s1"})");
    CHECK(asked() == "GET /api/admin/video-matches/series/s1/candidates?collection=orderings&limit=50&page=1&view=choices");
    call("videoMatches.setOrdering", R"({"publicId": "s1", "ordering": ""})");
    CHECK(refusal() == "Choose an available ordering.");
    call("videoMatches.setOrdering", R"({"publicId": "s1", "ordering": "dvd"})");
    CHECK(asked() == "PUT /api/admin/video-matches/series/s1/ordering");
    CHECK(http.last().json() == json(R"({"ordering": "dvd"})"));

    call("videoMatches.assignFile", R"({"fileId": "f1", "ownerKind": "movie", "assignment": "clip"})");
    CHECK(asked() == "PUT /api/admin/video-matches/files/f1/assignment");
    CHECK(http.last().json() == json(R"({"extraKind": "clip"})"));
    const auto count = http.count();
    call("videoMatches.assignFile", R"({"fileId": "f1", "ownerKind": "movie"})");
    CHECK(refusal() == "Choose an assignment.");
    CHECK(http.count() == count);
}

TEST_CASE_FIXTURE(Fixture, "video reviews and the choices of a title are lists that stay current")
{
    watch("videoMatches.reviews", R"({"kind": "file", "library": null})");
    CHECK(asked() == "GET /api/admin/video-matches/reviews?kind=file&limit=50");
    answer(200, R"({"data": {"items": [{"kind": "file", "publicId": "f1", "reason": "duplicate_file"}], "nextCursor": "c2", "hasNextPage": true,
                             "pausedProviders": [{"provider": "tvdb"}]}})");
    CHECK(states.back()["rows"].at(0)["reasonLabel"] == Json("Duplicate file"));
    CHECK(states.back()["value"]["pausedProviders"].size() == 1);
    CHECK(states.back()["complete"] == Json(false));

    watch("videoMatches.files", R"({"kind": "series", "publicId": "s1", "page": 2})");
    CHECK(asked() == "GET /api/admin/video-matches/series/s1/candidates?collection=files&limit=50&page=2&view=choices");
    watch("videoMatches.episodes", R"({"kind": "series", "publicId": "s1"})");
    CHECK(asked() == "GET /api/admin/video-matches/series/s1/candidates?collection=episodes&limit=50&page=1&view=choices");
    answer(200, R"({"data": {"episodes": {"items": [{"title": "Pilot", "seasonNumber": 1, "episodeNumber": 1}]}}})");
    CHECK(states.back()["value"]["episodes"]["items"].at(0)["label"] == Json("S1 E1 · Pilot"));

    call("videoMatches.words");
    CHECK(value()["reasons"].at(1) == json(R"({"value": "low_score", "label": "Best score too low"})"));
}
