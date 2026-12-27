#include "app/personal_client_fixture.h"

#include "baander/client/app/household_client.h"

#include <string>
#include <utility>

using namespace baander::client;
using namespace baander::client::test;
using namespace std::chrono_literals;

namespace {

Json alive()
{
    return *Json::parse(R"({"status":"alive","draining":false,"checks":[{"component":"process","status":"healthy"}]})");
}

struct Fixture : PersonalClientFixture
{
    Fixture() : PersonalClientFixture("") {}

    void receive(std::string datagram)
    {
        const Connection call = names->call("servers.receive", {.parameters = Json::object({{"sender", "192.168.1.10"}}), .body = std::move(datagram)},
                                            [](const NamedOutcome &outcome) { CHECK(outcome); });
        clock.settle();
    }

    std::shared_ptr<Heard> check(std::string_view address, Json resolved = {})
    {
        return call("server.check", Json::object({{"address", address}, {"resolved", std::move(resolved)}}));
    }

    /** What the check of an address with a server says. */
    Json checked(std::string_view address, Json resolved = {})
    {
        const auto check = this->check(address, std::move(resolved));
        asked("/live").answer(200, alive());
        return check->value();
    }
};

constexpr const char *kAnswer = R"({"name":"Living room","url":"http://192.168.1.10:8080","version":"1.0","api_version":"2.0.0","timestamp":"now"})";
constexpr const char *kOnlyHere =
    "This address works only in your home network. For use on the way, enter the server's public address or use a VPN.";
constexpr const char *kLeadsHere =
    "This address leads to your home network now. It works on the way only if it also leads to your server from outside.";
constexpr const char *kNotEncrypted =
    "The connection to this address is not encrypted, so others can read your password on its way. Use an address that begins with https if the server has one.";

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
        {"address", "http://192.168.1.10:8080"}, {"name", "Living room"}, {"localNetwork", true}, {"encrypted", false}, {"notice", kOnlyHere}, {"noticeAbout", "network"}}));
    CHECK(f.http.count() == 1);
    CHECK(f.call("session")->value()["server"] == Json(""));
}

TEST_CASE("the check says what a person should know of the address before they sign in")
{
    Fixture f;
    const auto says = [&f](std::string_view address, bool localNetwork, bool encrypted, std::string_view notice, std::string_view about) {
        CAPTURE(address);
        const Json checked = f.checked(address);
        CHECK(checked["name"] == Json(""));
        CHECK(checked["localNetwork"] == Json(localNetwork));
        CHECK(checked["encrypted"] == Json(encrypted));
        CHECK(checked["notice"] == Json(notice));
        CHECK(checked["noticeAbout"] == Json(about));
    };
    says("https://music.baander.app", false, true, "", "");
    says("http://203.0.113.5", false, false, kNotEncrypted, "encryption");
    says("https://nas.local", true, true, kOnlyHere, "network");
    says("http://127.0.0.1:8080", true, false, kOnlyHere, "network");
    says("http://localhost:8080", true, false, kOnlyHere, "network");
}

TEST_CASE("a public name is local when it leads to an address of the local network")
{
    Fixture f;
    const auto isLocal = [&f](std::string_view address, Json::Array resolved) {
        const Json checked = f.checked(address, Json(std::move(resolved)));
        CHECK(checked["notice"] == Json(checked["localNetwork"].boolean() ? kLeadsHere : ""));
        return checked["localNetwork"].boolean();
    };
    CHECK(isLocal("https://music.baander.app", {"192.168.1.10"}));
    CHECK(isLocal("https://music.baander.app", {"2001:db8::1", "fd12:3456::7"}));
    CHECK_FALSE(isLocal("https://music.baander.app", {"203.0.113.5", "2001:db8::1"}));
    CHECK_FALSE(isLocal("https://music.baander.app", {}));
}

TEST_CASE("a name that leads to the local network keeps the warning that nothing encrypts the connection")
{
    Fixture f;
    const Json checked = f.checked("http://music.baander.app", Json(Json::Array{"192.168.1.10"}));
    CHECK(checked["localNetwork"] == Json(true));
    CHECK(checked["notice"] == Json(kNotEncrypted));
    CHECK(checked["noticeAbout"] == Json("encryption"));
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
