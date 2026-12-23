#include "baander/client/library/metadata_draft.h"

#include "support/live_fixture.h"
#include "support/print.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : test::LiveFixture
{
    void open(const char *item = R"({"publicId": "a1", "title": "Blue", "type": "album", "year": 1971, "label": null, "lockedFields": []})")
    {
        draft.receive("album", "a1", json(item));
    }
    void receive(const char *item) { draft.receive("album", "a1", json(item)); }
    /** How many requests there were, and what the last one asked for. */
    std::string asked()
    {
        clock.settle();
        if (http.count() == 0) return "0";
        const std::string path = http.last().target().substr(std::string_view("https://music.baander.app").size());
        return std::to_string(http.count()) + ' ' + http.last().request.method + ' ' + path + ' ' + http.last().json().dump();
    }
    void answer(int status, const char *body) { http.last().answer(status, json(body)); }
    std::string told() const { return news.empty() ? "" : news.back()["tone"].string() + ": " + news.back()["message"].string(); }
    Json shown() const { return toJson(draft.state()); }

    MetadataDraft draft{clock.loop, api};
    std::vector<Json> news;
    Connection heard = draft.news.connect([this](const MetadataNews &told) { news.push_back(toJson(told)); });
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "only the edited fields are saved, 800 ms after the last change")
{
    open();
    CHECK(draft.edit("title", "Blu"));
    clock.advance(700ms);
    CHECK(draft.edit("title", "Blue Live"));
    CHECK(draft.edit("year", "1972"));
    clock.advance(799ms);
    CHECK(asked() == "0");
    clock.advance(1ms);
    CHECK(asked() == R"(1 PATCH /api/albums/a1 {"title":"Blue Live","year":1972})");
    CHECK(shown()["saving"] == Json(true));
    CHECK(shown()["title"] == Json("Blue Live"));

    answer(200, R"({"data": {"publicId": "a1", "title": "Blue Live", "year": 1972}})");
    CHECK(shown()["saving"] == Json(false));
    CHECK(told() == "success: Album updated");
    CHECK(news.back()["item"] == json(R"({"publicId": "a1", "title": "Blue Live", "year": 1972})"));
    clock.advance(5s);
    CHECK(asked().starts_with("1 "));
}

TEST_CASE_FIXTURE(Fixture, "an edit back to the stored value asks for nothing")
{
    open();
    draft.edit("title", "Blu");
    draft.edit("title", "Blue");
    draft.edit("label", "");
    clock.advance(1s);
    CHECK(asked() == "0");
}

TEST_CASE_FIXTURE(Fixture, "edits made during a save follow it")
{
    open();
    draft.edit("title", "One");
    clock.advance(800ms);
    draft.edit("title", "Two");
    clock.advance(800ms);
    CHECK(asked().starts_with("1 "));
    CHECK(shown()["title"] == Json("Two"));
    answer(200, R"({"data": {"title": "One"}})");
    CHECK(shown()["title"] == Json("Two"));
    clock.advance(800ms);
    CHECK(asked() == R"(2 PATCH /api/albums/a1 {"title":"Two"})");
}

TEST_CASE_FIXTURE(Fixture, "leaving saves what was not sent yet, once")
{
    open();
    SUBCASE("before the delay has passed")
    {
        draft.edit("title", "Hejira");
        draft.leave();
        CHECK(asked() == R"(1 PATCH /api/albums/a1 {"title":"Hejira"})");
    }
    SUBCASE("after a save that still runs")
    {
        draft.edit("title", "One");
        clock.advance(800ms);
        draft.edit("title", "Two");
        draft.leave();
        CHECK(asked().starts_with("1 "));
        answer(200, R"({"data": {"title": "One"}})");
        CHECK(asked() == R"(2 PATCH /api/albums/a1 {"title":"Two"})");
        CHECK(shown()["kind"] == Json(""));
    }
    SUBCASE("for another item, whose fields the answer does not touch")
    {
        draft.edit("title", "Hejira");
        draft.receive("artist", "b2", json(R"({"name": "Joni"})"));
        CHECK(asked() == R"(1 PATCH /api/albums/a1 {"title":"Hejira"})");
        answer(200, R"({"data": {"title": "Hejira"}})");
        CHECK(shown()["title"] == Json("Joni"));
        CHECK(news.back()["kind"] == Json("album"));
    }
    clock.advance(5s);
    const auto count = http.count();
    clock.advance(5s);
    CHECK(http.count() == count);
}

TEST_CASE_FIXTURE(Fixture, "an item without a form saves the last one and takes no edits")
{
    open();
    draft.edit("title", "Blue Live");
    draft.receive("movie", "m1", json(R"({"publicId": "m1", "title": "Heat"})"));
    CHECK(asked() == R"(1 PATCH /api/albums/a1 {"title":"Blue Live"})");
    CHECK(shown()["kind"] == Json(""));
    draft.setLocked("title", true);
    CHECK_FALSE(draft.edit("title", "Heat 2"));
    clock.advance(1s);
    CHECK(asked().starts_with("1 "));
}

TEST_CASE_FIXTURE(Fixture, "a field that changed on one side merges and one that changed on both is a conflict")
{
    open();
    draft.edit("title", "Mine");
    receive(R"({"title": "Blue", "year": 1973})");
    CHECK(shown()["conflicts"].empty());
    CHECK(shown()["fields"]["year"]["value"] == Json(1973));
    CHECK(shown()["title"] == Json("Mine"));

    receive(R"({"title": "Theirs", "year": 1973})");
    CHECK(shown()["conflicts"] == json(R"([{"name": "title", "label": "Title", "mine": "Mine", "theirs": "Theirs"}])"));
    clock.advance(5s);
    draft.save();
    CHECK(asked() == "0");

    SUBCASE("the person keeps the edits")
    {
        draft.keep();
        clock.advance(800ms);
        CHECK(asked() == R"(1 PATCH /api/albums/a1 {"title":"Mine"})");
    }
    SUBCASE("the person takes the server's values")
    {
        draft.adopt();
        clock.advance(5s);
        CHECK(asked() == "0");
        CHECK(shown()["title"] == Json("Theirs"));
    }
    SUBCASE("the person leaves")
    {
        draft.leave();
        CHECK(asked() == "0");
        CHECK(told() == "warning: Your unsaved edits were dropped, because the album changed on the server.");
    }
    SUBCASE("the server takes its change back")
    {
        receive(R"({"title": "Blue"})");
        CHECK(shown()["conflicts"].empty());
        clock.advance(800ms);
        CHECK(asked() == R"(1 PATCH /api/albums/a1 {"title":"Mine"})");
    }
}

TEST_CASE_FIXTURE(Fixture, "the same change on both sides and another order of the locks are no conflict")
{
    open(R"({"title": "Blue", "lockedFields": ["title", "type"]})");
    draft.edit("year", 1972);
    draft.setLocked("year", true);
    answer(500, "null");
    receive(R"({"year": 1972, "lockedFields": ["type", "title"]})");
    CHECK(shown()["conflicts"].empty());
    receive(R"({"lockedFields": ["type"]})");
    CHECK(shown()["conflicts"] == json(R"([{"name": "lockedFields", "label": "Protected Fields", "mine": "Title, Type, Year", "theirs": "Type"}])"));
}

TEST_CASE_FIXTURE(Fixture, "edits that the server would not take wait with their reason")
{
    open();
    draft.edit("title", "  ");
    draft.edit("year", "");
    draft.edit("label", "Reprise");
    CHECK(shown()["fields"]["title"]["problem"] == Json("Enter a title."));
    CHECK(shown()["fields"]["year"]["problem"] == Json("A saved number can be changed, not removed."));
    CHECK(shown()["fields"]["label"]["problem"] == Json(""));
    clock.advance(800ms);
    CHECK(asked() == R"(1 PATCH /api/albums/a1 {"label":"Reprise"})");
    answer(200, R"({"data": {"label": "Reprise"}})");
    draft.edit("year", "19x");
    CHECK(shown()["fields"]["year"]["problem"] == Json("Enter a whole number."));
    draft.edit("year", "0099999999999999999999");
    CHECK(shown()["fields"]["year"]["problem"] == Json("Enter a whole number."));
    draft.leave();
    CHECK(asked().starts_with("1 "));
}

TEST_CASE_FIXTURE(Fixture, "a refused save keeps the edits until the person tries again")
{
    open();
    draft.edit("title", "Mine");
    clock.advance(800ms);
    http.last().answer(429, json(R"({"error": {"message": "Too many changes."}})"), {{"Retry-After", "7"}});
    CHECK(shown()["saveError"] == Json("Too many changes. Try again in 7 seconds."));
    CHECK(told() == "error: Too many changes. Try again in 7 seconds.");
    CHECK(shown()["title"] == Json("Mine"));
    clock.advance(5s);
    CHECK(asked().starts_with("1 "));
    draft.save();
    CHECK(asked() == R"(2 PATCH /api/albums/a1 {"title":"Mine"})");
    CHECK(shown()["saveError"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "a lock is saved at once and its field takes no edits")
{
    open();
    draft.setLocked("title", true);
    CHECK(asked() == R"(1 PATCH /api/albums/a1 {"lockedFields":["title"]})");
    CHECK(shown()["fields"]["title"]["locked"] == Json(true));
    CHECK_FALSE(draft.edit("title", "Other"));
    answer(200, R"({"data": {"lockedFields": ["title"]}})");
    draft.setLocked("title", false);
    CHECK(asked() == R"(2 PATCH /api/albums/a1 {"lockedFields":[]})");
    CHECK(draft.edit("title", "Other"));
    CHECK_FALSE(draft.edit("mbid", "x"));
    CHECK_FALSE(draft.edit("tracks", "x"));
}

TEST_CASE_FIXTURE(Fixture, "a form lists what can be locked and what is")
{
    open(R"({"title": "Blue", "mbid": "m-1", "lockedFields": ["year", "coverArt"]})");
    CHECK(shown()["locks"] == json(R"([{"name": "title", "label": "Title"}, {"name": "type", "label": "Type"},
                                       {"name": "year", "label": "Year"}, {"name": "coverArt", "label": "coverArt"}])"));
    CHECK(shown()["fields"]["mbid"] == json(R"({"text": "m-1"})"));
    CHECK(shown()["fields"]["title"]["placeholder"] == Json("Album title"));
    CHECK(shown()["fields"]["annotation"]["placeholder"] == Json("Saved value not shown"));

    receive(R"({"lockedFields": ["title"]})");
    draft.edit("type", "ep");
    receive(R"({"type": "live"})");
    CHECK(shown()["conflicts"].at(0)["mine"] == Json("EP"));
    CHECK(shown()["conflicts"].at(0)["theirs"] == Json("Live"));
}

TEST_CASE_FIXTURE(Fixture, "a value that no answer returns stays as it was saved")
{
    open();
    draft.edit("annotation", "Remastered");
    clock.advance(800ms);
    answer(200, R"({"data": {"title": "Blue"}})");
    receive(R"({"title": "Blue"})");
    CHECK(shown()["fields"]["annotation"]["value"] == Json("Remastered"));
}

TEST_CASE_FIXTURE(Fixture, "the edits of one account are not saved for another")
{
    open();
    draft.edit("title", "Mine");
    api.setKey(std::make_shared<test::FakeKey>());
    SUBCASE("when the person leaves") { draft.leave(); }
    SUBCASE("when the delay passes") { clock.advance(1s); }
    SUBCASE("when the other account opens the same item")
    {
        open();
        CHECK(shown()["title"] == Json("Blue"));
    }
    clock.advance(1s);
    CHECK(asked() == "0");
    CHECK(news.empty());
}

TEST_CASE("a value reads like the form shows it")
{
    const MetadataForm &song = *metadataForm("song");
    CHECK(song.text("bitrate", Json(319'600)) == "320 kbps");
    CHECK(song.text("explicit", Json(true)) == "Yes");
    CHECK(song.text("year", Json(1971)) == "1971");
    CHECK(song.text("lyrics", {}).empty());
    CHECK(song.text("lockedFields", json(R"(["title", "isrc"])")) == "Title, isrc");
    CHECK(song.text("lockedFields", Json::array()) == "None");
    CHECK(metadataForm("artist")->text("type", Json("group")) == "Group");
    CHECK(metadataForm("movie") == nullptr);
    CHECK(metadataForms()["album"]["sections"].at(0)["fields"].at(1)["options"].size() == 8);
}
