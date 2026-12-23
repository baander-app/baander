#include "baander/client/library/named_routes.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        routes.read("songs", {.path = "/api/albums/{albumId}/songs", .parts = Parts::Page, .size = 50, .families = {"playlists"}});
        routes.read("song", {.path = "/api/songs/{songId}"});
        routes.write("rename", "PATCH", "/api/playlists/{playlistId}");
        routes.write("remove", "DELETE", "/api/playlists/{playlistId}");
        routes.upload("cover", "/api/albums/{albumId}/cover", "cover");
        document = routes.document("layout", "/api/user/layout-preferences/", {"notifications"});
        goLive();
        clock.settle();
    }

    Registry::Report receive()
    {
        return [this](NamedOutcome outcome) { outcomes.push_back(std::move(outcome)); };
    }
    void call(std::string_view name, Json parameters = Json::object())
    {
        connection = names.call(name, {.parameters = std::move(parameters)}, receive());
    }
    std::string asked() { return http.last().request.method + ' ' + http.last().target().substr(std::string_view("https://music.baander.app").size()); }

    Registry names;
    NamedRoutes routes{names, clock.loop, api, live};
    std::shared_ptr<VersionedDocument> document;
    std::vector<NamedOutcome> outcomes;
    Connection connection;
};

Json ids(const char *json) { return *Json::parse(json); }

} // namespace

TEST_CASE_FIXTURE(Fixture, "a watched list is read, grows and is read again")
{
    auto commands = std::make_shared<Signal<WatchCommand>>();
    connection = names.watch("songs", {.parameters = ids(R"({"albumId": "a/b", "limit": 1, "page": 2, "sort": "title"})"), .commands = commands}, receive());
    REQUIRE(outcomes.size() == 1);
    CHECK(outcomes[0]->value["loading"] == Json(true));
    CHECK(asked() == "GET /api/albums/a%2Fb/songs?limit=1&page=2&sort=title");
    http.last().answer(200, ids(R"({"data": [{"publicId": "b"}], "meta": {"last_page": 3, "total": 3}})"));
    REQUIRE(outcomes.size() == 2);
    CHECK(outcomes[1]->value["rows"].at(0)["publicId"] == Json("b"));
    CHECK(outcomes[1]->value["pages"] == Json(3));

    (*commands)(WatchCommand::More);
    CHECK(asked() == "GET /api/albums/a%2Fb/songs?limit=1&page=3&sort=title");
    http.last().answer(200, ids(R"({"data": [{"publicId": "c"}], "meta": {"last_page": 3, "total": 3}})"));
    CHECK(outcomes.back()->value["rows"].size() == 2);
    CHECK(outcomes.back()->value["complete"] == Json(true));

    const auto count = http.count();
    (*commands)(WatchCommand::Hide);
    change("playlists");
    pass(3s);
    CHECK(http.count() == count);
    (*commands)(WatchCommand::Hold);
    (*commands)(WatchCommand::Show);
    pass(1s);
    CHECK(outcomes.back()->value["newerHeld"] == Json(true));
    CHECK(http.count() == count);
    (*commands)(WatchCommand::Release);
    pass(1s);
    CHECK(http.count() == count + 1);

    (*commands)(WatchCommand::Retry);
    CHECK(outcomes.back()->value["loading"] == Json(true));
    http.last().answer(404, ids(R"({"error": {"message": "This album is gone."}})"));
    CHECK(outcomes.back()->value["failure"]["message"] == Json("This album is gone."));
    connection.disconnect();
    (*commands)(WatchCommand::Refresh);
    CHECK(http.count() == count + 2);
}

TEST_CASE_FIXTURE(Fixture, "a call reads once")
{
    call("song", ids(R"({"songId": "s"})"));
    CHECK(outcomes.empty());
    CHECK(asked() == "GET /api/songs/s");
    SUBCASE("and gives the answer")
    {
        http.last().answer(200, ids(R"({"data": {"title": "Gold"}})"));
        REQUIRE(outcomes.size() == 1);
        CHECK(outcomes[0]->value["value"]["title"] == Json("Gold"));
    }
    SUBCASE("or its failure")
    {
        http.last().fail(HttpError::Unreachable);
        REQUIRE(outcomes.size() == 1);
        CHECK(outcomes[0].error().code == "server_unreachable");
    }
    SUBCASE("or nothing when nobody waits for it")
    {
        connection.disconnect();
        CHECK(http.last().cancelled);
    }
    const auto count = http.count();
    pass(1min);
    CHECK(http.count() == count);
}

TEST_CASE_FIXTURE(Fixture, "a change sends the parameters that are not in its path")
{
    call("rename", ids(R"({"playlistId": "p", "name": "Dansk pop"})"));
    CHECK(asked() == "PATCH /api/playlists/p");
    CHECK(http.last().json() == ids(R"({"name": "Dansk pop"})"));
    http.last().answer(200, ids(R"({"data": {"publicId": "p"}})"));
    CHECK(outcomes.back()->value["publicId"] == Json("p"));

    call("remove", ids(R"({"playlistId": 7})"));
    CHECK(asked() == "DELETE /api/playlists/7");
    CHECK(http.last().request.body.empty());
    http.last().answer(409, ids(R"({"error": {"code": "conflict", "message": "Somebody else changed it."}})"));
    CHECK(outcomes.back().error().message == "Somebody else changed it.");
}

TEST_CASE_FIXTURE(Fixture, "a picture is sent as a form")
{
    connection = names.call("cover", {.parameters = ids(R"({"albumId": "a"})"), .body = "PNG", .bodyType = "image/png"}, receive());
    CHECK(asked() == "POST /api/albums/a/cover");
    const std::string type = std::string(http.last().header("Content-Type"));
    REQUIRE(type.starts_with("multipart/form-data; boundary="));
    const std::string boundary = type.substr(type.find('=') + 1);
    CHECK(http.last().request.body == "--" + boundary + "\r\nContent-Disposition: form-data; name=\"cover\"; filename=\"picture.png\"\r\n"
          "Content-Type: image/png\r\n\r\nPNG\r\n--" + boundary + "--\r\n");

    const auto count = http.count();
    connection = names.call("cover", {.parameters = ids(R"({"albumId": "a"})"), .body = "GIF", .bodyType = "image/gif"}, receive());
    CHECK(outcomes.back().error().code == "image_type_unsupported");
    connection = names.call("cover", {.parameters = ids(R"({"albumId": "a"})"), .body = std::string(10 * 1024 * 1024 + 1, 'x'), .bodyType = "image/png"}, receive());
    CHECK(outcomes.back().error().code == "image_too_large");
    CHECK(http.count() == count);
}

TEST_CASE_FIXTURE(Fixture, "preferences are one document for everybody who watches them")
{
    auto commands = std::make_shared<Signal<WatchCommand>>();
    connection = names.watch("layout", {.parameters = {}, .commands = commands}, receive());
    CHECK(asked() == "GET /api/user/layout-preferences/");
    CHECK(outcomes.back()->value["loading"] == Json(true));
    http.last().answer(200, ids(R"({"data": {"payload": {"mode": "compact"}, "version": 3}})"));
    CHECK(outcomes.back()->value["payload"]["mode"] == Json("compact"));

    std::vector<NamedOutcome> answers;
    const auto answer = [&](NamedOutcome outcome) { answers.push_back(std::move(outcome)); };
    const auto count = http.count();
    const Connection once = names.call("layout", {}, answer);
    REQUIRE(answers.size() == 1);
    CHECK(answers[0]->value["version"] == Json(3));
    CHECK(http.count() == count);

    const Connection save = names.call("layout.save", {.parameters = ids(R"({"payload": {"mode": "expanded"}})")}, answer);
    CHECK(answers.size() == 2);
    CHECK(asked() == "PUT /api/user/layout-preferences/");
    CHECK(outcomes.back()->value["payload"]["mode"] == Json("expanded"));
    http.last().answer(409, ids(R"({"error": {"message": "It changed.", "details": {"currentVersion": 5}}})"));
    CHECK(outcomes.back()->value["conflict"] == Json(5));
    const Connection keep = names.call("layout.keep", {}, answer);
    CHECK(http.last().json()["version"] == Json(5));
    http.last().answer(200, ids(R"({"data": {"payload": {"mode": "expanded"}, "version": 6}})"));
    CHECK(outcomes.back()->value["conflict"].isNull());

    const Connection empty = names.call("layout.save", {}, answer);
    CHECK(answers.back().error().code == "missing_parameter");

    const auto before = http.count();
    (*commands)(WatchCommand::Hide);
    change("notifications");
    pass(2s);
    CHECK(http.count() == before);
    (*commands)(WatchCommand::Show);
    pass(1s);
    CHECK(http.count() == before + 1);
}

TEST_CASE_FIXTURE(Fixture, "a parameter that the path needs is asked for")
{
    const auto count = http.count();
    for (const char *name : {"rename", "song"}) {
        call(name, ids(R"({"name": "Dansk pop", "songId": ""})"));
        REQUIRE_FALSE(outcomes.back());
        CHECK(outcomes.back().error().code == "missing_parameter");
    }
    CHECK(outcomes.front().error().message == "The parameter playlistId is missing.");
    CHECK(http.count() == count);
}
