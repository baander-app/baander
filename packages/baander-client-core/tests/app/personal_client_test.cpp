#include "baander/client/app/personal_client.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/fake_storage.h"
#include "support/fake_web_socket.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <optional>
#include <string>
#include <vector>

using namespace baander::client;

namespace {

Json user(const Json &verifiedAt = "2026-01-02T03:04:05Z")
{
    return Json::object({
        {"publicId", "user_anna"}, {"name", "Anna"}, {"email", "anna@baander.app"}, {"roles", Json::array({"ROLE_ADMIN"})},
        {"emailVerifiedAt", verifiedAt},
    });
}

Json signedIn(const Json &account = user())
{
    return Json::object({{"data", Json::object({
        {"user", account}, {"accessToken", "access"}, {"refreshToken", "refresh"}, {"expiresIn", 900},
    })}});
}

Json refusal(std::string code, std::string message)
{
    return Json::object({{"error", Json::object({{"code", std::move(code)}, {"message", std::move(message)}})}});
}

struct Fixture
{
    /** What one call or watch reported. */
    struct Heard
    {
        std::vector<NamedOutcome> outcomes;
        Connection connection;

        const Json &value() const
        {
            REQUIRE_FALSE(outcomes.empty());
            REQUIRE(outcomes.back());
            return outcomes.back()->value;
        }
        std::string failure() const
        {
            REQUIRE(outcomes.size() == 1);
            REQUIRE_FALSE(outcomes.back());
            return outcomes.back().error().code + ": " + outcomes.back().error().message;
        }
    };

    explicit Fixture(std::string_view address = "https://music.baander.app")
    {
        if (!address.empty()) REQUIRE(StoredServerAddress(storage).save(address));
        open();
    }

    void open()
    {
        names.reset();
        client.reset();
        names.emplace();
        client = std::make_unique<PersonalClient>(
            PersonalClient::Services{.loop = clock.loop, .http = http, .webSocket = webSocket, .storage = storage, .keyStores = {&files}, .log = log},
            *names);
    }
    ~Fixture() { names.reset(); }

    std::shared_ptr<Heard> call(std::string_view name, Json parameters = Json::object())
    {
        auto heard = std::make_shared<Heard>();
        heard->connection = names->call(name, {.parameters = std::move(parameters)},
                                        [to = heard.get()](NamedOutcome outcome) { to->outcomes.push_back(std::move(outcome)); });
        return heard;
    }
    std::shared_ptr<Heard> watch(std::string_view name)
    {
        auto heard = std::make_shared<Heard>();
        heard->connection = names->watch(name, {}, [to = heard.get()](NamedOutcome outcome) { to->outcomes.push_back(std::move(outcome)); });
        return heard;
    }

    test::FakeHttp::Exchange &asked(std::string_view path)
    {
        clock.settle();
        for (std::size_t i = http.count(); i-- > 0;) {
            if (http.at(i).isOpen() && http.at(i).request.url.path() == path) return http.at(i);
        }
        FAIL("No open request to " << path);
        return http.last();
    }

    std::shared_ptr<Heard> login() { return call("session.login", Json::object({{"email", "anna@baander.app"}, {"password", "secret123"}})); }
    void signIn(const Json &account = user())
    {
        const auto heard = login();
        asked("/api/auth/login").answer(200, signedIn(account));
        heard->value();
        clock.settle();
    }

    test::ManualLoop clock;
    test::FakeHttp http;
    test::FakeWebSocket webSocket;
    test::FakeStorage storage;
    test::FakeKeyStore files{"file"};
    test::FakeLog log;
    std::unique_ptr<PersonalClient> client;
    /** Goes before the client, as in the C interface. */
    std::optional<Registry> names;
};

} // namespace

TEST_CASE("a person names the server, signs in and signs out")
{
    Fixture f("");
    const auto session = f.watch("session");
    CHECK(session->value()["server"] == Json(""));
    CHECK(session->value()["signedIn"] == Json(false));
    CHECK(session->value()["account"].isNull());

    const auto refused = f.call("server.set", Json::object({{"address", "music"}}));
    CHECK(refused->failure() == "server_address: The server address must use http or https.");
    const auto named = f.call("server.set", Json::object({{"address", " https://Music.baander.app/ "}}));
    CHECK(named->value()["message"] == Json("Server address saved."));
    f.clock.settle();
    CHECK(session->value()["server"] == Json("https://music.baander.app"));

    const auto login = f.login();
    f.clock.settle();
    CHECK(session->value()["loading"] == Json(true));
    CHECK(login->outcomes.empty());
    f.asked("/api/auth/login").answer(200, signedIn());
    CHECK(login->value()["message"] == Json(""));
    f.clock.settle();
    CHECK(session->value()["signedIn"] == Json(true));
    CHECK(session->value()["account"]["name"] == Json("Anna"));
    CHECK(session->value()["account"]["admin"] == Json(true));

    SUBCASE("which another start restores")
    {
        f.open();
        CHECK(f.call("session")->value()["restoring"] == Json(true));
        CHECK(f.call("session")->value()["account"]["name"] == Json("Anna"));
        f.asked("/api/auth/me").answer(200, Json::object({{"data", user()}}));
        CHECK(f.call("session")->value()["restoring"] == Json(false));
    }
    SUBCASE("and out again")
    {
        f.call("session.logout")->value();
        f.clock.settle();
        CHECK(session->value()["signedIn"] == Json(false));
        CHECK(session->value()["account"].isNull());
    }
}

TEST_CASE("several signals of one step are one report of the session")
{
    Fixture f;
    const auto session = f.watch("session");
    const auto login = f.login();
    auto &request = f.asked("/api/auth/login");
    const auto before = session->outcomes.size();
    request.answer(200, signedIn());
    f.clock.settle();
    CHECK(session->outcomes.size() == before + 1);
}

TEST_CASE("a refused step gives its call the failure that the session shows")
{
    Fixture f;
    const auto login = f.login();
    f.asked("/api/auth/login").answer(401, refusal("AUTH_TOTP_REQUIRED", "Enter your code."));
    CHECK(login->failure() == "AUTH_TOTP_REQUIRED: Enter your code.");
    const Json session = f.call("session")->value();
    CHECK(session["secondFactorRequired"] == Json(true));
    CHECK(session["failure"]["code"] == Json("AUTH_TOTP_REQUIRED"));
    CHECK(session["failure"]["status"] == Json(401));

    f.call("session.dismiss")->value();
    CHECK(f.call("session")->value()["failure"].isNull());
}

TEST_CASE("each call is answered once, whatever comes in between")
{
    Fixture f;
    SUBCASE("a second step while one is loading")
    {
        const auto login = f.login();
        CHECK(f.call("session.requestPasswordReset", Json::object({{"email", "anna@baander.app"}}))->failure()
              == "busy: Wait until the step before this one has ended.");
        f.asked("/api/auth/login").answer(200, signedIn());
        CHECK(login->outcomes.size() == 1);
        login->value();
    }
    SUBCASE("a logout")
    {
        const auto login = f.login();
        f.clock.settle();
        f.call("session.logout")->value();
        CHECK(login->failure().starts_with("abandoned: "));
    }
    SUBCASE("another server")
    {
        const auto inspect = f.call("session.inspectGuestSetup", Json::object({{"token", "abc"}}));
        f.clock.settle();
        f.call("server.set", Json::object({{"address", "https://films.baander.app"}}))->value();
        CHECK(inspect->failure().starts_with("abandoned: "));
    }
    SUBCASE("a newer call of the same name")
    {
        const auto first = f.call("session.inspectGuestSetup", Json::object({{"token", "abc"}}));
        const auto second = f.call("session.inspectGuestSetup", Json::object({{"token", "def"}}));
        CHECK(first->failure().starts_with("abandoned: "));
        f.asked("/api/auth/guest-setup/inspect").answer(200, Json::object({{"data", Json::object({{"name", "Ben"}, {"expiresAt", "2027-01-01T00:00:00Z"}})}}));
        second->value();
        CHECK(f.call("session")->value()["guestSetup"]["name"] == Json("Ben"));
    }
    SUBCASE("a sign-in that takes the place of the account an approval was for")
    {
        f.signIn();
        const auto lookup = f.call("session.verifyDevice", Json::object({{"userCode", "ABCD-EFGH"}}));
        f.asked("/api/oauth/device/verify");
        f.signIn();
        CHECK(lookup->failure().starts_with("abandoned: "));
    }
    SUBCASE("a caller that has gone")
    {
        auto login = f.login();
        auto &request = f.asked("/api/auth/login");
        login->connection.disconnect();
        request.answer(200, signedIn());
        CHECK(login->outcomes.empty());
        CHECK(f.call("session")->value()["signedIn"] == Json(true));
    }
}

TEST_CASE("an approval that is not spelled out is none")
{
    Fixture f;
    f.signIn();
    f.call("session.decideDevice", Json::object({{"userCode", "ABCDEFGH"}}));
    CHECK(f.asked("/api/oauth/device/approve").json()["decision"] == Json("deny"));
    f.call("session.decideDevice", Json::object({{"userCode", "ABCDEFGH"}, {"approve", true}}));
    CHECK(f.asked("/api/oauth/device/approve").json()["decision"] == Json("approve"));
}

TEST_CASE("changes are followed while an account is signed in that may follow them")
{
    Fixture f;
    const auto status = [&f] { return f.call("live")->value()["status"].string(); };
    CHECK(status() == "off");

    SUBCASE("until it signs out")
    {
        f.signIn();
        CHECK(status() == "connecting");
        f.asked("/api/ws/tickets");
        f.call("session.logout");
        CHECK(status() == "off");
    }
    SUBCASE("once its address is verified")
    {
        f.signIn(user(nullptr));
        CHECK(status() == "off");
        const auto refresh = f.call("session.refresh");
        f.asked("/api/auth/me").answer(200, Json::object({{"data", user()}}));
        refresh->value();
        CHECK(status() == "connecting");
    }
    SUBCASE("but not while the app is suspended")
    {
        f.signIn();
        f.call("live.pause")->value();
        CHECK(status() == "off");
        f.signIn();
        CHECK(status() == "off");
        f.call("live.resume")->value();
        CHECK(status() == "connecting");
    }
}

TEST_CASE("a server address that cannot be read or stored is said")
{
    Fixture f;
    f.storage.writeFailure = "The disk is full.";
    CHECK(f.call("server.set", Json::object({{"address", "https://films.baander.app"}}))->failure()
          == "server_address: The server address could not be saved: The disk is full.");
    CHECK(f.call("session")->value()["server"] == Json("https://music.baander.app"));
    f.storage.readFailure = "The disk is gone.";
    f.open();
    REQUIRE_FALSE(f.log.lines.empty());
    CHECK(f.log.lines.front() == "The stored server address could not be read: The disk is gone.");
}
