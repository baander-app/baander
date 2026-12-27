#include "baander/client/app/library_names.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/fake_web_socket.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

struct Fixture
{
    Fixture()
    {
        api.setServer(*Url::parse("https://music.baander.app"));
        api.setKey(std::make_shared<test::FakeKey>());
        api.setTokens({.accessToken = "access", .refreshToken = {}, .expiresAt = {}, .scope = {}});
        addLibraryNames(names, clock.loop, api, live);
    }

    void call(std::string_view name, Json parameters)
    {
        connection = names.call(name, {.parameters = std::move(parameters)}, [this](NamedOutcome outcome) { outcomes.push_back(std::move(outcome)); });
    }

    test::ManualLoop clock;
    test::FakeHttp http;
    test::FakeWebSocket webSocket;
    ApiClient api{clock.loop, http};
    LiveSocket socket{clock.loop, api, webSocket};
    LiveUpdates live{clock.loop, api, socket};
    Registry names;
    std::vector<NamedOutcome> outcomes;
    Connection connection;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a picture of the server is read with the session")
{
    call("library.image", Json::object({{"address", "/api/images/a/file"}}));
    clock.settle();
    REQUIRE(http.count() == 1);
    CHECK(http.last().target() == "https://music.baander.app/api/images/a/file");
    CHECK(http.last().header("Authorization") == "DPoP access");
    http.last().head(200, {{"Content-Type", "image/jpeg"}});
    http.last().done({.error = HttpError::None, .detail = {}, .body = "JPEG"});
    REQUIRE(outcomes.size() == 1);
    CHECK(outcomes[0]->body == "JPEG");
    CHECK(outcomes[0]->bodyType == "image/jpeg");
}

TEST_CASE_FIXTURE(Fixture, "a picture is asked for in the size that it is shown in")
{
    call("library.image", Json::object({{"address", "/api/images/a/file"}, {"pixels", 420}}));
    clock.settle();
    CHECK(http.last().target() == "https://music.baander.app/api/images/a/file?preset=medium");
}

TEST_CASE_FIXTURE(Fixture, "a picture lets by what is asked for after it")
{
    call("library.image", Json::object({{"address", "/api/images/a/file"}}));
    const Connection picture = std::move(connection);
    call("library.albums", Json::object());
    clock.settle();
    REQUIRE(http.count() == 2);
    CHECK(http.at(0).request.url.path() == "/api/albums/");
    CHECK(http.at(1).request.url.path() == "/api/images/a/file");
}

TEST_CASE_FIXTURE(Fixture, "a picture elsewhere is not asked for")
{
    for (const char *address : {"https://baander.app/a.jpg", "//baander.app/a.jpg", "http://music.baander.app/a.jpg", "file:///etc/passwd", ""}) {
        CAPTURE(address);
        outcomes.clear();
        call("library.image", Json::object({{"address", address}}));
        REQUIRE(outcomes.size() == 1);
        CHECK(outcomes[0].error().code == "not_from_server");
    }
    CHECK(http.count() == 0);
}
