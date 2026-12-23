#include "baander/client/library/playlists.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <optional>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

/** Each letter takes two bytes. */
std::string letters(int count)
{
    std::string text;
    for (int i = 0; i < count; ++i) text += "\u00E5";
    return text;
}

struct Fixture : test::LiveDataFixture
{
    Playlists::Report told()
    {
        outcome.reset();
        return [this](std::expected<Json, Failure> what) { outcome = std::move(what); };
    }
    void create(NewPlaylist wanted) { playlists.create(std::move(wanted), told()); }
    void update(const char *values) { playlists.update("p", json(values), told()); }
    std::string refusal() const { return outcome && !*outcome ? outcome->error().message : "none"; }
    std::string said(const char *name = "message") const { return outcome && *outcome ? (**outcome)[name].string() : "nothing"; }
    std::string asked() { return http.last().request.method + ' ' + http.last().target().substr(std::string_view("https://music.baander.app").size()); }
    Json sent() { return http.last().json(); }

    Playlists playlists{clock.loop, api};
    std::optional<std::expected<Json, Failure>> outcome;
    Scope scope;
};

/** Shows a playlist with three songs. */
struct ShownFixture : Fixture
{
    ShownFixture()
    {
        goLive();
        resource.setShown(true);
        playlists.follow(resource, scope);
        resource.open({.path = "/api/playlists/p", .families = {"playlists"},
                       .describeValue = [](Json &playlist) { describePlaylistPage(playlist, "me"); }});
        http.last().answer(200, playlist);
    }

    std::string order() const
    {
        std::string text;
        for (const Json &song : resource.state().value["songs"].items()) text += song["publicId"].string() + song["numberText"].string();
        return text;
    }

    const Json playlist = json(R"({"data": {"publicId": "p", "revision": "r1", "ownerPublicId": "me", "songs": [
        {"publicId": "a", "position": 0}, {"publicId": "b", "position": 1}, {"publicId": "c", "position": 2}]}})");
    Resource resource{clock.loop, api, live};
};

} // namespace

TEST_CASE("what a list says of a playlist")
{
    Json playlist = json(R"({"publicId": "p", "description": "For the evening", "songCount": 1, "ownerPublicId": "me"})");
    describePlaylist(playlist, "me");
    CHECK(playlist["songsText"] == Json("1 song"));
    CHECK(playlist["detailText"] == Json("For the evening · 1 song"));
    CHECK(playlist["isOwned"] == Json(true));
    CHECK(playlist["isShared"] == Json(false));

    Json empty = json(R"({"description": null})");
    describePlaylist(empty, "");
    CHECK(empty["detailText"] == Json("0 songs"));
    CHECK(empty["isOwned"] == Json(false));
    CHECK(empty["isShared"] == Json(false));
}

TEST_CASE("which playlists take a song from whom")
{
    const auto takes = [](const char *text, const char *viewer) {
        Json playlist = json(text);
        describePlaylist(playlist, viewer);
        return playlist["takesSongs"].boolean();
    };
    CHECK(takes(R"({"ownerPublicId": "me"})", "me"));
    CHECK(!takes(R"({"ownerPublicId": "me", "isSmart": true})", "me"));
    CHECK(!takes(R"({"ownerPublicId": "you"})", "me"));
    CHECK(takes(R"({"ownerPublicId": "you", "collaboratorPublicIds": ["me"], "isCollaborative": true})", "me"));
    CHECK(!takes(R"({"ownerPublicId": "you", "collaboratorPublicIds": ["me"], "isCollaborative": false})", "me"));
    CHECK(takes(R"({"ownerPublicId": "you"})", ""));
    CHECK(!takes(R"({"isSmart": true})", ""));
}

TEST_CASE("the page of a playlist")
{
    Json playlist = json(R"({"publicId": "p", "description": "Loud", "ownerPublicId": "you", "collaboratorPublicIds": ["me"], "isCollaborative": true,
        "songs": [{"publicId": "a", "position": 4, "artistName": "ABBA", "albumName": "Arrival", "length": 200, "available": false}, {"publicId": "b", "length": 31}]})");
    describePlaylistPage(playlist, "me");
    CHECK(playlist["detailText"] == Json("Loud · 2 songs · 3:51"));
    CHECK(playlist["songs"].at(0)["numberText"] == Json("5"));
    CHECK(playlist["songs"].at(0)["creditText"] == Json("ABBA · Arrival"));
    CHECK(playlist["songs"].at(0)["lengthText"] == Json("3:20"));
    CHECK(playlist["songs"].at(1)["numberText"] == Json("2"));
    CHECK(playlist["songs"].at(1)["creditText"] == Json("Unknown artist"));
    CHECK(playlist["playable"] == Json(true));
    CHECK(playlist["isOwned"] == Json(false));
    CHECK(playlist["isCollaborator"] == Json(true));
    CHECK(playlist["mayEditSongs"] == Json(true));
    CHECK(playlist["mayLeave"] == Json(true));

    Json smart = json(R"({"ownerPublicId": "me", "isSmart": true, "songs": [{"publicId": "a", "available": false}]})");
    describePlaylistPage(smart, "me");
    CHECK(smart["detailText"] == Json("1 song · Smart"));
    CHECK(smart["playable"] == Json(false));
    CHECK(smart["isOwned"] == Json(true));
    CHECK(smart["mayEditSongs"] == Json(false));
    CHECK(smart["mayLeave"] == Json(false));

    Json empty = json("{}");
    describePlaylistPage(empty, "");
    CHECK(empty["detailText"] == Json("0 songs"));
    CHECK(empty["songs"] == Json::array());
}

TEST_CASE_FIXTURE(Fixture, "a new playlist belongs to its maker alone")
{
    create({.name = "  Road trip ", .description = " "});
    CHECK(asked() == "POST /api/playlists/");
    CHECK(sent() == json(R"({"name": "Road trip", "description": null, "isPublic": false, "isCollaborative": false, "isSmart": false, "smartRules": []})"));
    http.last().answer(201, json(R"({"publicId": "p", "name": "Road trip"})"));
    CHECK(said() == "Playlist created.");
    CHECK((**outcome)["playlist"]["publicId"] == Json("p"));
    CHECK(said("notice").empty());
}

TEST_CASE_FIXTURE(Fixture, "a smart playlist sends its rules")
{
    create({.name = "Old", .isSmart = true, .rules = {json(R"({"field": "year", "operator": "less_than", "value": "1980"})"),
                                                      json(R"({"field": "genre", "operator": "is_empty", "value": "left behind"})"), json("{}")}});
    CHECK(sent()["isSmart"] == Json(true));
    CHECK(sent()["smartRules"] == json(R"([{"field": "year", "operator": "less_than", "value": "1980"},
                                           {"field": "genre", "operator": "is_empty", "value": ""},
                                           {"field": "genre", "operator": "equals", "value": ""}])"));
    http.last().answer(201, json(R"({"publicId": "p"})"));
    CHECK(said() == "Smart playlist created.");
}

TEST_CASE_FIXTURE(Fixture, "what the server would refuse is not sent")
{
    create({.name = " \t"});
    CHECK(refusal() == "Playlist name is required.");
    create({.name = letters(256)});
    CHECK(refusal() == "Playlist name must be 255 characters or fewer.");
    create({.name = "a", .description = letters(2001)});
    CHECK(refusal() == "Description must be 2000 characters or fewer.");
    create({.name = "a", .isSmart = true, .rules = Json::Array(51, Json::object())});
    CHECK(refusal() == "A smart playlist holds at most 50 rules.");
    create({.name = "a", .isSmart = true, .rules = {Json::object({{"value", letters(256)}})}});
    CHECK(refusal() == "A smart rule value must be 255 characters or fewer.");
    update(R"({"name": " "})");
    CHECK(refusal() == "Playlist name cannot be empty.");
    update((R"({"description": ")" + letters(2001) + "\"}").c_str());
    CHECK(refusal() == "Description must be 2000 characters or fewer.");
    playlists.addSongs("p", {}, told());
    CHECK(refusal() == "There are no songs to add.");
    playlists.addCollaborator("p", " ", told());
    CHECK(refusal() == "Enter a collaborator public id.");
    CHECK(http.count() == 0);

    create({.name = letters(255), .description = letters(2000), .isSmart = true, .rules = Json::Array(50, Json::object({{"value", letters(255)}}))});
    CHECK(http.count() == 1);
}

TEST_CASE_FIXTURE(Fixture, "a new playlist gets its first songs")
{
    create({.name = "a", .songs = {"s1", "s2"}});
    http.last().answer(201, json(R"({"publicId": "p"})"));
    CHECK(!outcome);
    CHECK(asked() == "POST /api/playlists/p/songs");
    CHECK(sent() == json(R"({"songId": "s1"})"));
    http.last().answer(201);
    SUBCASE("all of them")
    {
        http.last().answer(201);
        CHECK(said() == "Playlist created.");
        CHECK(said("notice").empty());
    }
    SUBCASE("or says that it did not")
    {
        http.last().answer(500);
        CHECK(said("notice") == "Playlist created, but the song could not be added.");
        CHECK((**outcome)["playlist"]["publicId"] == Json("p"));
    }
    SUBCASE("or why it did not")
    {
        http.last().answer(409, json(R"({"error": {"message": "The playlist is full."}})"));
        CHECK(said("notice") == "The playlist is full.");
    }
}

TEST_CASE_FIXTURE(Fixture, "a new playlist without an id cannot take songs")
{
    create({.name = "a", .songs = {"s"}});
    http.last().answer(201, json("{}"));
    CHECK(refusal() == "The created playlist has no public id.");
}

TEST_CASE_FIXTURE(Fixture, "songs are added in order until one is refused")
{
    playlists.addSongs("p/1", {"s1", "s2", "s3"}, told());
    CHECK(asked() == "POST /api/playlists/p%2F1/songs");
    http.last().answer(201);
    CHECK(sent()["songId"] == Json("s2"));
    SUBCASE("refused")
    {
        http.last().answer(500);
        CHECK(refusal() == "Failed to add song to playlist.");
        CHECK(http.count() == 2);
    }
    SUBCASE("added")
    {
        http.last().answer(201);
        http.last().answer(201);
        CHECK(said() == "3 songs added.");
        playlists.addSongs("p", {"s1"}, told());
        http.last().answer(201);
        CHECK(said() == "Song added.");
    }
}

TEST_CASE_FIXTURE(Fixture, "only what is changed is sent")
{
    update(R"({"publicId": "p", "name": " New ", "isPublic": false})");
    CHECK(asked() == "PATCH /api/playlists/p");
    CHECK(sent() == json(R"({"name": "New", "isPublic": false})"));
    http.last().answer(200, json(R"({"data": {}})"));
    CHECK(said() == "Playlist updated.");
    update(R"({"description": "", "isCollaborative": true})");
    CHECK(sent() == json(R"({"description": null, "isCollaborative": true})"));
    http.last().answer(500);
    CHECK(refusal() == "The playlist could not be updated.");
}

TEST_CASE_FIXTURE(Fixture, "deleting, leaving and sharing a playlist")
{
    const auto expect = [this](const char *request, const char *done, const char *failed) {
        CHECK(asked() == request);
        SUBCASE("done") { http.last().answer(204); CHECK(said() == done); }
        SUBCASE("failed") { http.last().answer(500); CHECK(refusal() == failed); }
    };
    SUBCASE("delete")
    {
        playlists.remove("p", told());
        expect("DELETE /api/playlists/p", "Playlist deleted.", "Failed to delete playlist.");
    }
    SUBCASE("leave")
    {
        playlists.leave("p", "me", told());
        expect("DELETE /api/playlists/p/collaborators/me", "You left the playlist.", "You could not leave the playlist.");
    }
    SUBCASE("remove a song")
    {
        playlists.removeSong("p", "s", told());
        expect("DELETE /api/playlists/p/songs/s", "Song removed.", "The song could not be removed.");
    }
    SUBCASE("add a collaborator")
    {
        playlists.addCollaborator("p", " you ", told());
        expect("PUT /api/playlists/p/collaborators/you", "Playlist updated.", "The collaborator could not be added.");
    }
    SUBCASE("remove a collaborator")
    {
        playlists.removeCollaborator("p", "you", told());
        expect("DELETE /api/playlists/p/collaborators/you", "Playlist updated.", "The collaborator could not be removed.");
    }
}

TEST_CASE_FIXTURE(ShownFixture, "a new order is shown once the server has it, without a read")
{
    playlists.reorder("p", {"c", "a", "b"}, "r1", told());
    CHECK(asked() == "POST /api/playlists/p/reorder");
    CHECK(sent() == json(R"({"expectedRevision": "r1", "songIds": ["c", "a", "b"]})"));
    CHECK(order() == "a1b2c3");
    http.last().answer(200, json(R"({"data": {"revision": "r2"}})"));
    CHECK(said() == "Songs reordered.");
    CHECK(order() == "c1a2b3");
    CHECK(resource.state().value["revision"] == Json("r2"));
    CHECK(asked() == "POST /api/playlists/p/reorder");
}

TEST_CASE_FIXTURE(ShownFixture, "an order for a playlist that has changed is not saved, and the playlist is read again")
{
    playlists.reorder("p", {"c", "a", "b"}, "r1", told());
    http.last().answer(409, json(R"({"error": {"message": "The playlist changed; refresh it before reordering"}})"));
    CHECK(refusal() == "The playlist changed and was read again. Move the song once more.");
    CHECK(order() == "a1b2c3");
    CHECK(asked() == "GET /api/playlists/p");

    playlists.reorder("p", {"c", "a", "b"}, "r1", told());
    http.last().answer(500);
    CHECK(refusal() == "The songs could not be reordered.");
    CHECK(order() == "a1b2c3");
}

TEST_CASE("the rules a smart playlist can have")
{
    const Json rules = playlistRules();
    CHECK(rules["fields"].at(0) == json(R"({"value": "genre", "label": "Genre"})"));
    CHECK(rules["operators"].size() == 7);
    CHECK(rules["operators"].at(6)["needsValue"] == Json(false));
    CHECK(rules["most"] == Json(50));
    CHECK(rules["longest"] == Json(255));
}
