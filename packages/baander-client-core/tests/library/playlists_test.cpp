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

TEST_CASE("a playlist is shown with four covers, or with the first, or with none")
{
    const auto shown = [](int covers) {
        Json playlist = json(R"({"publicId": "p", "songs": []})");
        Json images = Json::array();
        for (int i = 0; i < covers; ++i) images.append(Json::object({{"url", "/" + std::to_string(i)}, {"blurhash", nullptr}}));
        playlist.set("coverImages", images);
        Json page = playlist;
        describePlaylist(playlist, "me");
        describePlaylistPage(page, "me");
        CHECK(page["artworkUrls"] == playlist["artworkUrls"]);
        return playlist["artworkUrls"];
    };
    CHECK(shown(4) == json(R"(["/0", "/1", "/2", "/3"])"));
    CHECK(shown(3) == json(R"(["/0"])"));
    CHECK(shown(1) == json(R"(["/0"])"));
    CHECK(shown(0) == json("[]"));

    Json older = json(R"({"publicId": "p"})");
    describePlaylist(older, "me");
    CHECK(older["artworkUrls"] == json("[]"));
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
    CHECK(playlist["detailText"] == Json("Loud · 2 songs · 4 min"));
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
    http.last().answer(201, json(R"({"publicId": "p", "name": "Road trip"})"));
    CHECK(!outcome);
    CHECK(asked() == "POST /api/playlists/p/songs");
    CHECK(sent() == json(R"({"songId": "s1"})"));
    http.last().answer(201);
    SUBCASE("all of them")
    {
        http.last().answer(201);
        CHECK(said() == "2 songs added to Road trip.");
        CHECK(said("notice").empty());
    }
    SUBCASE("or says that it did not")
    {
        http.last().answer(500);
        CHECK(said("notice") == "1 of 2 songs was added. Failed to add song to playlist.");
        CHECK((**outcome)["playlist"]["publicId"] == Json("p"));
    }
    SUBCASE("or why it did not")
    {
        http.last().answer(409, json(R"({"error": {"message": "The playlist is full."}})"));
        CHECK(said("notice") == "1 of 2 songs was added. The playlist is full.");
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
    CHECK(asked() == "GET /api/playlists/p%2F1");
    http.last().answer(200, json(R"({"data": {"name": "Road trip", "songs": []}})"));
    CHECK(asked() == "POST /api/playlists/p%2F1/songs");
    SUBCASE("at the first")
    {
        http.last().answer(500);
        CHECK(refusal() == "Failed to add song to playlist.");
        CHECK(http.count() == 2);
    }
    SUBCASE("at a later one")
    {
        http.last().answer(201);
        CHECK(sent()["songId"] == Json("s2"));
        http.last().answer(409, json(R"({"error": {"message": "The playlist is full."}})"));
        CHECK(refusal() == "1 of 3 songs was added to Road trip. The playlist is full.");
    }
    SUBCASE("or all of them")
    {
        for (int i = 0; i < 3; ++i) http.last().answer(201);
        CHECK(said() == "3 songs added to Road trip.");
        CHECK((**outcome)["added"] == json(R"(["s1", "s2", "s3"])"));
    }
}

TEST_CASE_FIXTURE(Fixture, "songs that a playlist has already are left out")
{
    const auto add = [this](std::vector<std::string> songs) {
        playlists.addSongs("p", songs, told());
        http.last().answer(200, json(R"({"data": {"name": "Road trip", "songs": [{"publicId": "a"}, {"publicId": "b"}]}})"));
    };
    add({"a", "c", "b", "c"});
    CHECK(sent()["songId"] == Json("c"));
    http.last().answer(201);
    CHECK(said() == "1 song added to Road trip. 2 were already in it.");
    add({"a", "d", "e"});
    http.last().answer(201);
    http.last().answer(201);
    CHECK(said() == "2 songs added to Road trip. 1 was already in it.");
    add({"c"});
    http.last().answer(201);
    CHECK(said() == "Added to Road trip.");

    const std::size_t before = http.count();
    add({"a"});
    CHECK(said() == "The song is already in Road trip.");
    add({"a", "b"});
    CHECK(said() == "All 2 songs are already in Road trip.");
    CHECK(http.count() == before + 2);

    playlists.addSongs("p", {"a"}, told());
    http.last().answer(404, json(R"({"error": {"message": "Playlist not found."}})"));
    CHECK(refusal() == "Playlist not found.");
}

TEST_CASE_FIXTURE(ShownFixture, "removed songs come back to their places")
{
    playlists.removeSongs("p", {"a", "c"}, told());
    CHECK(asked() == "DELETE /api/playlists/p/songs/a");
    http.last().answer(204);
    CHECK_FALSE(outcome);
    http.last().answer(204);
    CHECK(said() == "2 songs removed.");
    CHECK((**outcome)["refusal"].isNull());
    CHECK(asked() == "GET /api/playlists/p");
    http.last().answer(200, json(R"({"data": {"publicId": "p", "revision": "r2", "songs": [{"publicId": "b"}, {"publicId": "d"}]}})"));

    playlists.restoreSongs("p", {"a", "c"}, {"a", "b", "c"}, told());
    CHECK(sent()["songId"] == Json("a"));
    http.last().answer(201);
    http.last().answer(201);
    CHECK(asked() == "GET /api/playlists/p");
    http.last().answer(200, json(R"({"data": {"publicId": "p", "revision": "r4", "songs": [
        {"publicId": "b"}, {"publicId": "d"}, {"publicId": "a"}, {"publicId": "c"}]}})"));
    CHECK(sent() == json(R"({"expectedRevision": "r4", "songIds": ["a", "b", "c", "d"]})"));
    SUBCASE("in the order from before, and one that was added meanwhile behind them")
    {
        http.last().answer(200, json(R"({"data": {"revision": "r5"}})"));
        CHECK(said() == "2 songs are back in the playlist.");
    }
    SUBCASE("or at the end when the playlist changes at the same time")
    {
        http.last().answer(409);
        CHECK(refusal() == "The songs are back, but at the end of the playlist.");
    }
}

TEST_CASE_FIXTURE(Fixture, "songs that are put back only in part stand in their places as well")
{
    playlists.restoreSongs("p", {"a", "b", "c"}, {"a", "b", "c", "d"}, told());
    http.last().answer(201);
    http.last().answer(201);
    http.last().answer(422, json(R"({"error": {"message": "The playlist is full."}})"));
    CHECK(asked() == "GET /api/playlists/p");
    http.last().answer(200, json(R"({"data": {"publicId": "p", "revision": "r4", "songs": [{"publicId": "d"}, {"publicId": "a"}, {"publicId": "b"}]}})"));
    CHECK(sent() == json(R"({"expectedRevision": "r4", "songIds": ["a", "b", "d"]})"));
    http.last().answer(200, json(R"({"data": {"revision": "r5"}})"));
    CHECK(refusal() == "2 of 3 songs were put back. The playlist is full.");

    playlists.restoreSongs("p", {"a"}, {"a", "d"}, told());
    http.last().answer(422, json(R"({"error": {"message": "The playlist is full."}})"));
    CHECK(refusal() == "The playlist is full.");
}

TEST_CASE_FIXTURE(Fixture, "a removal that stops says how far it came")
{
    playlists.removeSongs("p", {"a", "b", "c"}, told());
    http.last().answer(204);
    http.last().answer(204);
    http.last().answer(500);
    CHECK(said() == "2 of 3 songs were removed. The song could not be removed.");
    CHECK((**outcome)["removed"] == json(R"(["a", "b"])"));
    CHECK((**outcome)["refusal"].isObject());
    playlists.removeSongs("p", {"a", "b"}, told());
    http.last().answer(500);
    CHECK(refusal() == "The song could not be removed.");
    playlists.removeSongs("p", {"a"}, told());
    http.last().answer(204);
    CHECK(said() == "Song removed.");
    playlists.removeSongs("p", {}, told());
    CHECK(refusal() == "There are no songs to remove.");
}

TEST_CASE("songs move together in front of another")
{
    using Songs = std::vector<std::string>;
    const Songs order{"a", "b", "c", "d", "e"};
    CHECK(movedTogether(order, {"d", "b"}, 0) == Songs{"b", "d", "a", "c", "e"});
    CHECK(movedTogether(order, {"a", "b"}, 5) == Songs{"c", "d", "e", "a", "b"});
    CHECK(movedTogether(order, {"a", "e"}, 3) == Songs{"b", "c", "a", "e", "d"});
    CHECK(movedTogether(order, {"c"}, 2) == order);
    CHECK(movedTogether(order, {"c"}, 3) == order);
    CHECK(movedTogether(order, {"b", "c"}, 2) == order);
    CHECK(movedTogether(order, {"x"}, 9) == order);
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
        playlists.removeSongs("p", {"s"}, told());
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
