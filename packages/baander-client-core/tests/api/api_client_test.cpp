#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/encoding.h"
#include "baander/client/base/sha256.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture
{
    Fixture()
    {
        api->setServer(*Url::parse("https://music.baander.app"));
        api->setKey(key);
        api->setTokens(tokens("access", 1h));
    }

    Tokens tokens(std::string access, seconds lifetime) const
    {
        return {.accessToken = std::move(access), .refreshToken = "refresh", .expiresAt = clock.loop.wallNow() + lifetime, .scope = {}};
    }

    ApiClient::Callback collect()
    {
        return [this](const ApiAnswer &answer) { answers.push_back(answer); };
    }

    ApiClient::RequestId get(std::string path)
    {
        ApiRequest request;
        request.path = std::move(path);
        return api->send(std::move(request), collect());
    }

    Failure failure(std::size_t index) const { return failureOf(answers.at(index), clock.loop.wallNow()); }

    test::ManualLoop clock;
    test::FakeHttp http;
    std::shared_ptr<test::FakeKey> key = std::make_shared<test::FakeKey>();
    std::unique_ptr<ApiClient> api = std::make_unique<ApiClient>(clock.loop, http);
    std::vector<ApiAnswer> answers;
};

Json claims(const test::FakeHttp::Exchange &exchange)
{
    const std::string proof = exchange.header("DPoP");
    const auto parts = split(proof, '.');
    return parts.size() == 3 ? Json::parse(*base64UrlDecode(parts[1])).value_or(Json()) : Json();
}

Json renewed(const char *access = "access-2")
{
    return Json::object({{"access_token", access}, {"refresh_token", "refresh-2"}, {"expires_in", 900}});
}

const Json kNonceDemand = Json::object({{"error", "use_dpop_nonce"}});

struct NamedSink final : HttpSink
{
};

} // namespace

TEST_CASE("a member's request carries the token and a proof bound to it")
{
    Fixture f;
    f.api->setNonce("nonce-1");
    f.get("/api/albums?page=2");
    REQUIRE(f.http.count() == 1);
    const auto &sent = f.http.last();
    CHECK(sent.target() == "https://music.baander.app/api/albums?page=2");
    CHECK(sent.header("Authorization") == "DPoP access");
    CHECK(sent.header("Accept") == "application/json");
    CHECK(claims(sent)["htu"].string() == "https://music.baander.app/api/albums");
    CHECK(claims(sent)["htm"].string() == "GET");
    CHECK(claims(sent)["nonce"].string() == "nonce-1");
    CHECK(claims(sent)["ath"].string() == base64UrlEncode(sha256("access")));
    CHECK_FALSE(sent.request.followRedirects);

    f.http.last().answer(200, Json::object({{"answer", 42}}));
    REQUIRE(f.answers.size() == 1);
    CHECK(f.answers[0].ok());
    CHECK(f.answers[0].json()["answer"].integer() == 42);
}

TEST_CASE("a request's own header replaces the client's")
{
    Fixture f;
    ApiRequest request = jsonRequest("POST", "/api/reports", Json::object({{"a", 1}}));
    request.headers = {{"accept", "image/*"}, {"X-Requested-With", "XMLHttpRequest"}};
    f.api->send(request, f.collect());
    CHECK(f.http.last().header("Accept") == "image/*");
    CHECK(f.http.last().header("Content-Type") == "application/json");
    CHECK(f.http.last().request.body == R"({"a":1})");
    CHECK(f.http.last().header("X-Requested-With") == "XMLHttpRequest");
}

TEST_CASE("a demand for a nonce is answered once")
{
    Fixture f;
    f.get("/api/a");
    f.http.last().answer(400, kNonceDemand, {{"dpop-nonce", "nonce-1"}});
    REQUIRE(f.http.count() == 2);
    CHECK(claims(f.http.at(1))["nonce"].string() == "nonce-1");
    CHECK(claims(f.http.at(0))["jti"] != claims(f.http.at(1))["jti"]);
    CHECK(f.answers.empty());

    f.http.last().answer(400, kNonceDemand, {{"DPoP-Nonce", "nonce-2"}});
    CHECK(f.http.count() == 2);
    REQUIRE(f.answers.size() == 1);
    CHECK(f.answers[0].status == 400);
    CHECK(f.api->nonce() == "nonce-2");
}

TEST_CASE("three requests with an expired token cause one refresh")
{
    Fixture f;
    f.api->setOAuthClient("tv");
    f.api->setTokens(f.tokens("access", 20s));
    std::vector<std::string> order;
    const Connection changed = f.api->tokensChanged.connect([&] { order.push_back("changed " + std::to_string(f.http.count())); });
    for (const char *path : {"/api/a", "/api/b", "/api/c"}) f.get(path);

    REQUIRE(f.http.count() == 1);
    CHECK(f.http.at(0).target() == "https://music.baander.app/api/oauth/token");
    CHECK(f.http.at(0).json() == Json::object({{"grant_type", "refresh_token"}, {"refresh_token", "refresh"}, {"client_id", "tv"}}));
    CHECK(f.http.at(0).header("Authorization").empty());
    CHECK_FALSE(claims(f.http.at(0)).contains("ath"));

    f.http.at(0).answer(200, renewed(), {{"DPoP-Nonce", "nonce-1"}});
    CHECK(order == std::vector<std::string>{"changed 1"});
    REQUIRE(f.http.count() == 4);
    CHECK(f.http.at(1).target() == "https://music.baander.app/api/a");
    CHECK(f.http.at(3).target() == "https://music.baander.app/api/c");
    CHECK(f.http.at(3).header("Authorization") == "DPoP access-2");
    CHECK(claims(f.http.at(3))["nonce"].string() == "nonce-1");
    CHECK(f.api->tokens() == Tokens{"access-2", "refresh-2", f.clock.loop.wallNow() + 15min, ""});
}

TEST_CASE("a token that lasts longer than the leeway is used")
{
    Fixture f;
    f.api->setTokens(f.tokens("access", 31s));
    f.get("/api/a");
    CHECK(f.http.last().target() == "https://music.baander.app/api/a");
}

TEST_CASE("a refused refresh fails every waiting request and is reported once")
{
    Fixture f;
    f.api->setTokens(f.tokens("access", 0s));
    std::vector<std::string> rejections;
    const Connection rejected = f.api->refreshRejected.connect(
        [&](const std::string &code, const std::string &description) { rejections.push_back(code + ": " + description); });
    for (const char *path : {"/api/a", "/api/b", "/api/c"}) f.get(path);
    f.http.last().answer(400, Json::object({{"error", "invalid_grant"}, {"error_description", "The sign-in was withdrawn."}}));
    CHECK(rejections == std::vector<std::string>{"invalid_grant: The sign-in was withdrawn."});
    REQUIRE(f.answers.size() == 3);
    CHECK(f.failure(2).message == "The sign-in was withdrawn.");
    CHECK(f.http.count() == 1);
}

TEST_CASE("the first-party refresh has its own route and its own refusals")
{
    Fixture f;
    f.api->setTokenShape(TokenShape::FirstParty);
    f.api->setTokens(f.tokens("access", 0s));
    std::vector<std::string> rejections;
    const Connection rejected = f.api->refreshRejected.connect(
        [&](const std::string &code, const std::string &description) { rejections.push_back(code + ": " + description); });
    f.get("/api/a");
    CHECK(f.http.last().target() == "https://music.baander.app/api/auth/refresh");
    CHECK(f.http.last().json() == Json::object({{"refreshToken", "refresh"}}));

    SUBCASE("a 401 withdraws the sign-in")
    {
        f.http.last().answer(401, Json::object({{"error", Json::object({{"message", "Signed out elsewhere."}})}}));
        CHECK(rejections == std::vector<std::string>{"refresh_rejected: Signed out elsewhere."});
        CHECK(f.failure(0).message == "Signed out elsewhere.");
    }
    SUBCASE("a refusal that is not a Bånder server's does not")
    {
        const auto refuse = [&f](int status, std::string body) {
            f.http.last().head(status);
            f.http.last().done({.error = HttpError::None, .detail = {}, .body = std::move(body)});
        };
        SUBCASE("of a router that asks for a password") { refuse(401, "<title>401 Unauthorized</title>"); }
        SUBCASE("of a proxy without a word") { refuse(401, ""); }
        SUBCASE("of another program") { refuse(401, R"({"error": "Unauthorized"})"); }
        SUBCASE("of one that does not know the request") { refuse(400, R"({"error": "Bad Request"})"); }
        CHECK(rejections.empty());
        CHECK(f.failure(0).status >= 400);
        CHECK(f.api->tokens().refreshToken == "refresh");
        f.get("/api/b");
        CHECK(f.http.last().target() == "https://music.baander.app/api/auth/refresh");
    }
    SUBCASE("a server in trouble does not")
    {
        f.http.last().answer(503);
        CHECK(rejections.empty());
        CHECK(f.failure(0).status == 503);
    }
    SUBCASE("neither does one that does not answer, and the next request asks again")
    {
        CHECK(f.http.last().request.inactivityTimeout == 10s);
        CHECK(f.http.last().request.maximumBody == kMaximumBody);
        f.get("/api/b");
        f.http.last().fail(HttpError::TimedOut);
        CHECK(rejections.empty());
        CHECK(f.failure(0).code == "server_timeout");
        CHECK(f.answers.size() == 2);
        f.get("/api/c");
        CHECK(f.http.last().target() == "https://music.baander.app/api/auth/refresh");
    }
    SUBCASE("neither does a lost connection")
    {
        f.http.last().fail(HttpError::Unreachable, "Connection refused");
        CHECK(rejections.empty());
        CHECK(f.failure(0).code == "server_unreachable");
    }
    SUBCASE("tokens in the wrong shape are no tokens")
    {
        f.http.last().answer(200, renewed());
        CHECK(rejections.empty());
        CHECK_FALSE(f.answers.at(0).ok());
        CHECK(f.failure(0).code == "answer_invalid");
        CHECK(f.api->tokens().accessToken == "access");
    }
    SUBCASE("a new token answers the request")
    {
        f.http.last().answer(200, Json::object({{"data", Json::object({{"accessToken", "access-2"}, {"expiresIn", 60}})}}));
        CHECK(f.http.last().header("Authorization") == "DPoP access-2");
        CHECK(f.api->tokens().refreshToken == "refresh");
    }
}

TEST_CASE("a refused token is refreshed once")
{
    Fixture f;
    f.get("/api/a");
    f.http.last().answer(401);
    CHECK(f.http.last().target() == "https://music.baander.app/api/oauth/token");
    f.http.last().answer(200, renewed());
    REQUIRE(f.http.count() == 3);
    CHECK(f.http.last().header("Authorization") == "DPoP access-2");
    f.http.last().answer(401);
    CHECK(f.http.count() == 3);
    REQUIRE(f.answers.size() == 1);
    CHECK(f.answers[0].status == 401);
}

TEST_CASE("a token refused after another request renewed it needs no refresh")
{
    Fixture f;
    f.get("/api/a");
    f.get("/api/b");
    f.http.at(0).answer(401);
    f.http.at(2).answer(200, renewed());
    CHECK(f.http.at(3).target() == "https://music.baander.app/api/a");
    f.http.at(1).answer(401);
    REQUIRE(f.http.count() == 5);
    CHECK(f.http.at(4).target() == "https://music.baander.app/api/b");
    CHECK(f.http.at(4).header("Authorization") == "DPoP access-2");
}

TEST_CASE("a refused token without a refresh token is the answer")
{
    Fixture f;
    f.api->setTokens({.accessToken = "access", .refreshToken = {}, .expiresAt = {}, .scope = {}});
    f.get("/api/a");
    f.http.last().answer(401);
    CHECK(f.http.count() == 1);
    CHECK(f.answers.at(0).status == 401);
}

TEST_CASE("another account ends a refresh that is on its way")
{
    Fixture f;
    f.api->setTokens(f.tokens("access", 0s));
    int changes = 0;
    int rejections = 0;
    const Connection changed = f.api->tokensChanged.connect([&] { ++changes; });
    const Connection rejected = f.api->refreshRejected.connect([&](const auto &, const auto &) { ++rejections; });
    f.get("/api/a");
    f.api->setKey(std::make_shared<test::FakeKey>());
    f.api->setTokens(f.tokens("next", 1h));
    CHECK(f.answers.empty());
    f.clock.settle();
    REQUIRE(f.answers.size() == 1);
    CHECK(f.failure(0).code == "account_changed");

    SUBCASE("which succeeds late") { f.http.at(0).answer(200, renewed()); }
    SUBCASE("which is refused late") { f.http.at(0).answer(400, Json::object({{"error", "invalid_grant"}})); }
    CHECK(changes == 0);
    CHECK(rejections == 0);
    CHECK(f.api->tokens().accessToken == "next");
    CHECK(f.answers.size() == 1);
    f.get("/api/b");
    CHECK(f.http.last().header("Authorization") == "DPoP next");
}

TEST_CASE("a refused request is not repeated for the next account")
{
    Fixture f;
    f.get("/api/a");
    f.api->setKey(std::make_shared<test::FakeKey>());
    f.api->setTokens(f.tokens("next", 1h));
    f.http.last().answer(401);
    f.clock.settle();
    CHECK(f.http.count() == 1);
    REQUIRE(f.answers.size() == 1);
    CHECK(f.failure(0).code == "account_changed");
}

TEST_CASE("a request that cannot be sent is answered after the call")
{
    Fixture f;
    std::string code;
    SUBCASE("signed out")
    {
        f.api->setTokens({});
        code = "signed_out";
    }
    SUBCASE("no key")
    {
        f.api->setKey(nullptr);
        code = "key_failed";
    }
    SUBCASE("a key that does not sign")
    {
        f.key->failure = "the TPM is locked";
        code = "key_failed";
    }
    SUBCASE("no server")
    {
        f.api->setServer({});
        code = "no_server";
    }
    f.get("/api/a");
    CHECK(f.answers.empty());
    f.clock.settle();
    REQUIRE(f.answers.size() == 1);
    CHECK(f.failure(0).code == code);
    CHECK(f.answers[0].status == 0);
    CHECK(f.http.count() == 0);
}

TEST_CASE("another server gets no credentials")
{
    Fixture f;
    f.api->setTokens(f.tokens("access", 0s));
    for (const char *address : {"https://radio.baander.app/logo.png", "http://music.baander.app/logo.png",
                                "https://music.baander.app:8443/logo.png", "//radio.baander.app/logo.png"}) {
        f.get(address);
        CAPTURE(address);
        CHECK(f.http.last().header("Authorization").empty());
        CHECK(f.http.last().header("DPoP").empty());
        CHECK(f.http.last().request.followRedirects);
    }
    CHECK(f.http.count() == 4);

    f.http.last().answer(401, {}, {{"DPoP-Nonce", "foreign"}});
    CHECK(f.http.count() == 4);
    CHECK(f.answers.at(0).status == 401);
    CHECK(f.api->nonce().empty());
}

TEST_CASE("an address on the member's server gets them")
{
    Fixture f;
    f.get("https://Music.baander.app:443/api/a");
    CHECK(f.http.last().header("Authorization") == "DPoP access");
}

TEST_CASE("a redirect of a request with credentials or a body is a failure")
{
    Fixture f;
    const HttpHeaders elsewhere{{"Location", "https://other.baander.app/api/a?signature=secret"}};
    SUBCASE("a read") { f.get("/api/a"); }
    SUBCASE("a sign-in")
    {
        ApiRequest request = jsonRequest("POST", "/api/auth/login", Json::object({{"password", "secret"}}));
        request.credentials = Credentials::Key;
        f.api->send(request, f.collect());
    }
    SUBCASE("a report without credentials")
    {
        ApiRequest request = jsonRequest("POST", "/api/report", Json::object({{"token", "secret"}}));
        request.credentials = Credentials::None;
        f.api->send(request, f.collect());
    }
    SUBCASE("a refresh")
    {
        f.api->setTokens(f.tokens("access", 0s));
        f.get("/api/a");
    }
    CHECK_FALSE(f.http.last().request.followRedirects);
    f.http.last().answer(307, {}, elsewhere);
    CHECK(f.http.count() == 1);
    REQUIRE(f.answers.size() == 1);
    CHECK(f.failure(0).code == "server_moved");
    CHECK(f.failure(0).message == "The server is at another address: https://other.baander.app");
}

TEST_CASE("a redirect on the same server names the path without its query")
{
    Fixture f;
    f.get("/api/a");
    f.http.last().answer(302, {}, {{"Location", "/login?token=secret"}});
    CHECK(f.failure(0).message == "The server is at another address: https://music.baander.app/login");
}

TEST_CASE("an answer that breaks off is not ok")
{
    Fixture f;
    f.get("/api/a");
    f.http.last().head(200);
    f.http.last().fail(HttpError::Interrupted);
    REQUIRE(f.answers.size() == 1);
    CHECK_FALSE(f.answers[0].ok());
    CHECK(f.answers[0].status == 200);
}

TEST_CASE("a sink gets the body of a successful answer only")
{
    Fixture f;
    ApiRequest request;
    request.path = "/api/stream/track";
    request.sink = std::make_shared<NamedSink>();
    const HttpSink *sink = request.sink.get();
    f.api->send(request, f.collect());
    CHECK(f.http.last().request.sink.get() == sink);
    CHECK_FALSE(f.http.last().place);

    f.http.last().head(400, {{"DPoP-Nonce", "nonce-1"}});
    CHECK(f.http.last().place == HttpBody::Memory);
    f.http.last().done({.error = HttpError::None, .detail = {}, .body = kNonceDemand.dump()});
    REQUIRE(f.http.count() == 2);
    CHECK(f.http.last().request.sink.get() == sink);

    f.http.last().head(401);
    CHECK(f.http.last().place == HttpBody::Memory);
    f.http.last().done({});
    f.http.last().answer(200, renewed());
    REQUIRE(f.http.count() == 4);

    f.http.last().head(200);
    CHECK(f.http.last().place == HttpBody::Sink);
    f.http.last().done({});
    REQUIRE(f.answers.size() == 1);
    CHECK(f.answers[0].ok());
    CHECK(f.answers[0].body.empty());
}

TEST_CASE("a cancelled request is not answered")
{
    Fixture f;
    const auto id = f.get("/api/a");
    f.api->cancel(id);
    CHECK(f.http.last().cancelled);
    f.http.last().answer(200);
    CHECK(f.answers.empty());
    f.api->cancel(id);

    SUBCASE("nor one that waited for a refresh")
    {
        f.api->setTokens(f.tokens("access", 0s));
        const auto waiting = f.get("/api/b");
        f.get("/api/c");
        f.api->cancel(waiting);
        f.http.last().answer(200, renewed());
        CHECK(f.http.count() == 3);
        CHECK(f.http.last().target() == "https://music.baander.app/api/c");
    }
    SUBCASE("nor one that was refused")
    {
        f.api->setTokens({});
        f.api->cancel(f.get("/api/b"));
        f.clock.settle();
        CHECK(f.answers.empty());
    }
}

TEST_CASE("requests that can wait")
{
    struct SlowKey final : DpopKey
    {
        std::string algorithm() const override { return "ES256"; }
        Json publicJwk() const override { return Json::object(); }
        std::expected<std::string, std::string> sign(std::string_view) override
        {
            ++signatures;
            signing();
            return "signature";
        }

        int signatures = 0;
        std::function<void()> signing = [] {};
    };
    Fixture f;
    const auto slow = std::make_shared<SlowKey>();
    slow->signing = [&] { f.clock.host.pass(30ms); };
    f.api->setKey(slow);

    std::vector<ApiClient::RequestId> covers;
    const auto askForCovers = [&](int count) {
        for (int i = 0; i < count; ++i) {
            ApiRequest cover;
            cover.path = "/api/covers/" + std::to_string(i);
            cover.canWait = true;
            covers.push_back(f.api->send(std::move(cover), f.collect()));
        }
    };

    SUBCASE("hold up what a person does for one signature at most")
    {
        // The app hears of the button inside a signature, and tells the loop when that gives it a turn.
        std::optional<MonotonicTime> pressed;
        std::optional<MonotonicTime> carriedOut;
        slow->signing = [&] {
            if (slow->signatures == 20) pressed = f.clock.loop.now();
            f.clock.host.pass(30ms);
        };
        askForCovers(50);
        std::size_t given = 0;
        do {
            while (given < f.http.count()) f.http.at(given++).answer(200, Json::object());
            if (pressed && !carriedOut) f.clock.loop.post([&] { carriedOut = carriedOut.value_or(f.clock.loop.now()); });
            f.clock.loop.run(5ms);
        } while (f.clock.host.wake() && *f.clock.host.wake() <= f.clock.loop.now());
        REQUIRE(carriedOut);
        CHECK((*carriedOut - *pressed).count() <= 30);
        CHECK(slow->signatures == 50);
        CHECK(f.http.count() == 50);
    }
    SUBCASE("are not signed when they are cancelled before their turn")
    {
        askForCovers(50);
        for (std::size_t i = 0; i < 47; ++i) f.api->cancel(covers[i]);
        f.clock.settle();
        CHECK(slow->signatures == 3);
        REQUIRE(f.http.count() == 3);
        CHECK(f.http.at(0).target() == "https://music.baander.app/api/covers/47");
    }
    SUBCASE("leave the way free for the others while a slow server owes many of them")
    {
        askForCovers(50);
        f.clock.settle();
        CHECK(f.http.count() == 4);
        f.get("/api/page");
        REQUIRE(f.http.count() == 5);
        CHECK(f.http.at(4).target() == "https://music.baander.app/api/page");
        // Each that ends makes room for one more, whatever became of it.
        const auto next = [&] {
            f.clock.settle();
            return f.http.last().target();
        };
        f.http.at(0).answer(200, Json::object());
        CHECK(next() == "https://music.baander.app/api/covers/4");
        f.http.at(1).answer(404, Json::object());
        CHECK(next() == "https://music.baander.app/api/covers/5");
        f.http.at(2).fail(HttpError::Unreachable, "Connection refused");
        CHECK(next() == "https://music.baander.app/api/covers/6");
        f.api->cancel(covers[3]);
        CHECK(next() == "https://music.baander.app/api/covers/7");
        f.http.at(4).answer(200, Json::object());
        f.clock.settle();
        CHECK(f.http.count() == 9);
    }
    SUBCASE("take their share of a client with more connections")
    {
        f.http.room = 20;
        askForCovers(50);
        f.clock.settle();
        CHECK(f.http.count() == 13);
    }
    SUBCASE("line up again for a second try")
    {
        askForCovers(6);
        f.clock.settle();
        f.http.at(0).answer(400, *Json::parse(R"({"error": "use_dpop_nonce"})"), {{"DPoP-Nonce", "fresh"}});
        for (std::size_t i = 1; i < 3; ++i) {
            f.clock.settle();
            f.http.at(i).answer(200, Json::object());
        }
        f.clock.settle();
        REQUIRE(f.http.count() == 7);
        CHECK(f.http.at(4).target() == "https://music.baander.app/api/covers/4");
        CHECK(f.http.at(5).target() == "https://music.baander.app/api/covers/5");
        CHECK(f.http.at(6).target() == "https://music.baander.app/api/covers/0");
    }
    SUBCASE("hold nothing up when their account has gone")
    {
        askForCovers(8);
        f.clock.settle();
        f.api->setKey(std::make_shared<SlowKey>());
        askForCovers(1);
        f.http.at(0).answer(200, Json::object());
        f.clock.settle();
        CHECK(f.answers.size() == 5);
        REQUIRE(f.http.count() == 5);
        CHECK(f.http.at(4).target() == "https://music.baander.app/api/covers/0");
    }
    SUBCASE("let the others by, which keep their order")
    {
        f.get("/api/a");
        askForCovers(1);
        f.get("/api/b");
        f.get("/api/c");
        CHECK(f.http.count() == 3);
        f.clock.settle();
        REQUIRE(f.http.count() == 4);
        const auto path = [&](std::size_t index) { return f.http.at(index).request.url.path(); };
        CHECK(path(0) == "/api/a");
        CHECK(path(1) == "/api/b");
        CHECK(path(2) == "/api/c");
        CHECK(path(3) == "/api/covers/0");
    }
    SUBCASE("wait again after a refresh of the token, instead of being signed together")
    {
        f.api->setTokens(f.tokens("access", 20s));
        askForCovers(50);
        f.clock.settle();
        REQUIRE(f.http.count() == 1);
        f.http.last().answer(200, renewed());
        CHECK(slow->signatures == 1);
        f.clock.loop.run(5ms);
        CHECK(slow->signatures == 2);
        f.clock.settle();
        CHECK(slow->signatures == 5);
        CHECK(f.http.last().header("Authorization") == "DPoP access-2");
    }
}

TEST_CASE("a request that belongs to a connection is cancelled when that goes")
{
    Fixture f;
    Connection connection = f.api->cancelAtEnd(f.get("/api/a"));
    CHECK_FALSE(f.http.last().cancelled);
    connection = f.api->cancelAtEnd(f.get("/api/b"));
    CHECK(f.http.at(0).cancelled);
    CHECK_FALSE(f.http.at(1).cancelled);
    f.api.reset();
    connection = {};
    CHECK(f.answers.empty());
}

TEST_CASE("destroying the client ends its requests")
{
    Fixture f;
    f.get("/api/a");
    f.api->setTokens({});
    f.get("/api/b");
    f.api.reset();
    CHECK(f.http.last().cancelled);
    f.http.last().answer(200);
    f.clock.settle();
    CHECK(f.answers.empty());
}

TEST_CASE("a callback may destroy the client")
{
    Fixture f;
    f.api->setTokens(f.tokens("access", 0s));
    int answers = 0;
    ApiRequest request;
    request.path = "/api/a";
    for (int i = 0; i < 2; ++i) {
        f.api->send(request, [&](const ApiAnswer &) {
            ++answers;
            f.api.reset();
        });
    }
    SUBCASE("when the refresh fails")
    {
        f.http.last().answer(500);
        CHECK(answers == 1);
    }
    SUBCASE("when the tokens change")
    {
        const Connection changed = f.api->tokensChanged.connect([&] { f.api.reset(); });
        f.http.last().answer(200, renewed());
        CHECK(answers == 0);
        CHECK(f.http.count() == 1);
    }
    SUBCASE("when the answer comes")
    {
        f.http.last().answer(200, renewed());
        f.http.at(1).answer(200);
        CHECK(answers == 1);
        CHECK(f.http.at(2).cancelled);
    }
}

TEST_CASE("only a server that takes requests is live")
{
    Fixture f;
    f.api->setTokens({});
    f.api->setKey(nullptr);
    std::vector<bool> live;
    const auto ask = [&]() -> test::FakeHttp::Exchange & {
        f.api->checkLive([&](bool answer) { live.push_back(answer); });
        return f.http.last();
    };
    auto &first = ask();
    CHECK(first.target() == "https://music.baander.app/live");
    CHECK(first.header("DPoP").empty());
    CHECK(first.request.inactivityTimeout == 5s);
    first.answer(200, Json::object({{"status", "ok"}}));
    ask().answer(200, Json::object({{"draining", true}}));
    ask().answer(503);
    ask().fail(HttpError::TimedOut);
    CHECK(live == std::vector<bool>{true, false, false, false});
}
