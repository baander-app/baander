#include "baander/client/app/library_names.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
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
        addLibraryNames(names, clock.loop, api);
    }

    void call(std::string_view name, Json parameters)
    {
        connection = names.call(name, {.parameters = std::move(parameters)}, [this](NamedOutcome outcome) { outcomes.push_back(std::move(outcome)); });
    }

    test::ManualLoop clock;
    test::FakeHttp http;
    ApiClient api{clock.loop, http};
    Registry names;
    std::vector<NamedOutcome> outcomes;
    Connection connection;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a page of albums")
{
    call("library.albums", Json::object({{"page", 2}, {"genre", "Dansk pop"}}));
    CHECK(http.last().target() == "https://music.baander.app/api/albums/?genre=Dansk%20pop&page=2");

    SUBCASE("is what the server answers")
    {
        const Json page = Json::object({{"data", Json::array({Json::object({{"title", "Gold"}})})}});
        http.last().answer(200, page);
        REQUIRE(outcomes.size() == 1);
        CHECK(outcomes[0]->value == page);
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
}

TEST_CASE_FIXTURE(Fixture, "a picture of the server is read with the session")
{
    call("library.image", Json::object({{"address", "/api/images/a/file"}}));
    CHECK(http.last().target() == "https://music.baander.app/api/images/a/file");
    CHECK(http.last().header("Authorization") == "DPoP access");
    http.last().head(200, {{"Content-Type", "image/jpeg"}});
    http.last().done({.error = HttpError::None, .detail = {}, .body = "JPEG"});
    REQUIRE(outcomes.size() == 1);
    CHECK(outcomes[0]->body == "JPEG");
    CHECK(outcomes[0]->bodyType == "image/jpeg");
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
