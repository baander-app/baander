#include "app/personal_client_fixture.h"

#include "baander/client/app/household_client.h"

#include <string>
#include <utility>

using namespace baander::client;
using namespace baander::client::test;
using namespace std::chrono_literals;

namespace {

struct Fixture : PersonalClientFixture
{
    Fixture() : PersonalClientFixture("") {}

    void receive(std::string datagram)
    {
        const Connection call = names->call("servers.receive", {.parameters = Json::object({{"sender", "192.168.1.10"}}), .body = std::move(datagram)},
                                            [](const NamedOutcome &outcome) { CHECK(outcome); });
        clock.settle();
    }

    std::shared_ptr<Heard> check(std::string_view address) { return call("server.check", Json::object({{"address", address}})); }
};

constexpr const char *kAnswer = R"({"name":"Living room","url":"http://192.168.1.10:8080","version":"1.0","api_version":"2.0.0","timestamp":"now"})";

Json alive()
{
    return *Json::parse(R"({"status":"alive","draining":false,"checks":[{"component":"process","status":"healthy"}]})");
}

} // namespace

TEST_CASE("the servers of the network are listed while they answer")
{
    Fixture f;
    const auto nearby = f.watch("servers.nearby");
    CHECK(nearby->value()["servers"].items().empty());
    f.receive("BAANDER_DISCOVER");
    CHECK(nearby->outcomes.size() == 1);
    f.receive(kAnswer);
    CHECK(nearby->value() == Json::object({{"servers", Json::array({Json::object({
        {"name", "Living room"}, {"url", "http://192.168.1.10:8080"}, {"version", "1.0"}, {"address", "192.168.1.10"}, {"encrypted", false}})})}}));
    f.clock.advance(5s);
    CHECK(nearby->value()["servers"].items().empty());
}

TEST_CASE("an address is checked without anything of an account")
{
    Fixture f;
    f.receive(kAnswer);
    const auto check = f.check(" http://192.168.1.10:8080/ ");
    auto &asked = f.asked("/live");
    CHECK(f.http.count() == 1);
    CHECK(asked.target() == "http://192.168.1.10:8080/live");
    CHECK(asked.request.method == "GET");
    CHECK(asked.header("DPoP").empty());
    CHECK(asked.header("Authorization").empty());
    CHECK(asked.request.body.empty());
    CHECK_FALSE(asked.request.followRedirects);
    asked.answer(200, alive());
    CHECK(check->value() == Json::object({
        {"address", "http://192.168.1.10:8080"}, {"name", "Living room"}, {"localNetwork", true}, {"encrypted", false}}));
    CHECK(f.http.count() == 1);
    CHECK(f.call("session")->value()["server"] == Json(""));
}

TEST_CASE("the check tells an address of the local network from a public one")
{
    Fixture f;
    const auto checked = [&f](std::string_view address) {
        const auto check = f.check(address);
        f.asked("/live").answer(200, alive());
        CHECK(check->value()["name"] == Json(""));
        return std::pair(check->value()["localNetwork"].boolean(), check->value()["encrypted"].boolean());
    };
    CHECK(checked("https://music.baander.app") == std::pair(false, true));
    CHECK(checked("http://203.0.113.5") == std::pair(false, false));
    CHECK(checked("https://nas.local") == std::pair(true, true));
    CHECK(checked("http://127.0.0.1:8080") == std::pair(true, false));
    CHECK(checked("http://localhost:8080") == std::pair(true, false));
}

TEST_CASE("an address without a Bånder server fails before a sign-in")
{
    Fixture f;
    CHECK(f.check("music")->failure() == "server_address: The server address must use http or https.");
    CHECK(f.http.count() == 0);

    const auto check = f.check("http://music.baander.app");
    auto &asked = f.asked("/live");
    SUBCASE("another web server")
    {
        SUBCASE("that has no such page") { asked.answer(404); }
        SUBCASE("that answers everything with a page") { asked.answer(200, "<html>Router</html>"); }
        SUBCASE("that answers with other JSON") { asked.answer(200, Json::object({{"status", "ok"}})); }
        CHECK(check->failure() == "no_baander_server: There is no Bånder server at this address.");
    }
    SUBCASE("nobody")
    {
        asked.fail(HttpError::Unreachable, "This device does not trust the certificate.");
        CHECK(check->failure() == "server_unreachable: The server cannot be reached: This device does not trust the certificate.");
    }
    SUBCASE("a proxy whose server is away")
    {
        asked.answer(502);
        CHECK(check->failure() == ": The server answered with status 502.");
    }
    SUBCASE("a redirect, which a sign-in would not follow")
    {
        asked.answer(301, {}, {{"Location", "https://music.baander.app/live"}});
        CHECK(check->failure() == "server_moved: The server is at another address: https://music.baander.app");
    }
}

TEST_CASE("a caller that has gone ends the check")
{
    Fixture f;
    const auto check = f.check("https://music.baander.app");
    auto &asked = f.asked("/live");
    check->connection.disconnect();
    CHECK(asked.cancelled);
}

TEST_CASE("a shared device searches and checks before anybody uses it")
{
    Fixture f;
    f.close();
    f.names.emplace();
    f.client = std::make_unique<HouseholdClient>(f.services(), nullptr, *f.names);
    f.receive(kAnswer);
    CHECK(f.call("servers.nearby")->value()["servers"].items().size() == 1);
    const auto check = f.check("http://192.168.1.10:8080");
    f.asked("/live").answer(200, alive());
    CHECK(check->value()["name"] == Json("Living room"));
}
