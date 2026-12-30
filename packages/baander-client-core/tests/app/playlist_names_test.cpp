#include "baander/client/app/playlist_names.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <string>
#include <utility>
#include <vector>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        addPlaylistNames(names, clock.loop, api, live);
        goLive();
        clock.settle();
    }

    void call(std::string_view name, const char *parameters)
    {
        outcomes.clear();
        connection = names.call(name, {.parameters = json(parameters)}, [this](NamedOutcome outcome) { outcomes.push_back(std::move(outcome)); });
    }
    std::string asked() { return http.last().request.method + ' ' + http.last().target().substr(std::string_view("https://music.baander.app").size()); }

    Registry names;
    std::vector<NamedOutcome> outcomes;
    Connection connection;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "who looks is for the client, and every playlist is there at once")
{
    call("library.playlists", R"({"viewer": "me", "all": true, "limit": 1})");
    CHECK(asked() == "GET /api/playlists/?limit=1&offset=0");
    http.last().answer(200, json(R"({"data": [{"publicId": "a", "ownerPublicId": "me"}], "meta": {"total": 2}})"));
    CHECK(outcomes.empty());
    CHECK(asked() == "GET /api/playlists/?limit=1&offset=1");
    http.last().answer(200, json(R"({"data": [{"publicId": "b", "ownerPublicId": "you"}], "meta": {"total": 2}})"));
    CHECK(outcomes.at(0)->value["rows"].at(0)["isOwned"] == Json(true));
    CHECK(outcomes.at(0)->value["rows"].at(1)["isShared"] == Json(true));

    call("library.playlist", R"({"publicId": "a", "viewer": "me"})");
    CHECK(asked() == "GET /api/playlists/a");
    http.last().answer(200, json(R"({"data": {"publicId": "a", "ownerPublicId": "me"}})"));
    CHECK(outcomes.at(0)->value["value"]["mayEditSongs"] == Json(true));
}

TEST_CASE_FIXTURE(Fixture, "the rules to choose from are there without a request")
{
    const auto before = http.count();
    call("playlists.rules", "{}");
    clock.settle();
    const Json &state = outcomes.at(0)->value;
    CHECK(state["loading"] == Json(false));
    CHECK(state["value"]["most"] == Json(50));
    CHECK(state["value"]["fields"].at(0) == json(R"({"value": "genre", "label": "Genre"})"));
    CHECK(state["value"]["operators"].at(5) == json(R"({"value": "is_empty", "label": "Is empty", "needsValue": false})"));
    CHECK(http.count() == before);
}

TEST_CASE_FIXTURE(Fixture, "a change is made when its name is called")
{
    // Nothing answers, and a second change with the same path would wait for the first.
    const auto expect = [this](const char *name, const char *parameters, const char *request, const char *body) {
        CAPTURE(name);
        call(name, parameters);
        CHECK(asked() == request);
        CHECK(http.last().json() == json(body));
        connection = {};
        CHECK(http.last().isOpen());
    };
    expect("playlists.create", R"({"name": "a", "songIds": ["s"]})", "POST /api/playlists/",
           R"({"name": "a", "description": null, "isPublic": false, "isCollaborative": false, "isSmart": false, "smartRules": []})");
    expect("playlists.update", R"({"publicId": "p", "name": "a"})", "PATCH /api/playlists/p", R"({"name": "a"})");
    expect("playlists.addSongs", R"({"publicId": "q", "songIds": ["s"]})", "GET /api/playlists/q", "null");
    expect("playlists.reorder", R"({"publicId": "p", "songIds": ["s"], "expectedRevision": "r"})", "POST /api/playlists/p/reorder",
           R"({"expectedRevision": "r", "songIds": ["s"]})");
    expect("playlists.delete", R"({"publicId": "r"})", "DELETE /api/playlists/r", "null");
    expect("playlists.moveSongs", R"({"publicId": "q", "order": ["a", "b", "c"], "songIds": ["c"], "gap": 0, "expectedRevision": "r"})",
           "POST /api/playlists/q/reorder", R"({"expectedRevision": "r", "songIds": ["c", "a", "b"]})");
    expect("playlists.removeSongs", R"({"publicId": "p", "songIds": ["s"]})", "DELETE /api/playlists/p/songs/s", "null");
    expect("playlists.restoreSongs", R"({"publicId": "p", "songIds": ["s"], "order": ["s"]})", "POST /api/playlists/p/songs", R"({"songId": "s"})");
    expect("playlists.addCollaborator", R"({"publicId": "p", "userPublicId": "you"})", "PUT /api/playlists/p/collaborators/you", "{}");
    expect("playlists.removeCollaborator", R"({"publicId": "q", "userPublicId": "you"})", "DELETE /api/playlists/q/collaborators/you", "null");
    expect("playlists.leave", R"({"publicId": "p", "viewer": "me"})", "DELETE /api/playlists/p/collaborators/me", "null");
}

TEST_CASE_FIXTURE(Fixture, "a change of nothing in particular is refused")
{
    call("playlists.delete", R"({"publicId": ""})");
    CHECK(outcomes.at(0).error().code == "missing_parameter");
    CHECK(http.count() == 1);
}
