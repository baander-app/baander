#include "baander/client/auth/device_flow.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/fake_storage.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace std::chrono_literals;
using State = DeviceFlow::State;

namespace {

struct Fixture
{
    Fixture()
    {
        api.setServer(*Url::parse("https://music.baander.app"));
        members.setServer(api.server());
        flow.emplace(clock.loop, api, keys, members, DeviceFlow::Client{.id = "tv", .scopes = "profile live", .deviceName = "Hall"});
        connections.push_back(flow->memberSignedIn.connect([this](const std::string &id) { signedIn.push_back(id); }));
        connections.push_back(flow->failed.connect([this](const std::string &message) { failures.push_back(message); }));
        connections.push_back(flow->subjectMismatch.connect([this](const std::string &id, const std::string &subject, const std::string &name) {
            mismatches.push_back(id + " " + subject + " " + name);
        }));
    }

    /** Answers the request for a code. */
    void giveCode(std::string userCode = "BCDF-GHJK", int lifetime = 900, int interval = 5)
    {
        REQUIRE(http.last().request.url.path() == "/api/oauth/device/authorize");
        http.last().answer(200, Json::object({
            {"device_code", "device-" + userCode},
            {"user_code", userCode},
            {"verification_uri", "https://music.baander.app/device"},
            {"verification_uri_complete", "https://music.baander.app/device?user_code=" + userCode},
            {"expires_in", lifetime},
            {"interval", interval},
        }));
    }

    void start()
    {
        flow->startNewMemberSignIn();
        giveCode();
    }

    /** Lets the next poll go out and answers it. */
    void answerPoll(const Json &answer, int status = 400)
    {
        clock.advance(flow->interval());
        REQUIRE(isPoll());
        http.last().answer(status, answer);
    }

    void approve(std::string subject = "user_anna", std::string name = "Anna")
    {
        answerPoll(kTokens, 200);
        REQUIRE(http.last().request.url.path() == "/api/auth/me");
        http.last().answer(200, Json::object({{"data", Json::object({{"publicId", subject}, {"name", name}})}}));
    }

    Member addMember()
    {
        REQUIRE(files.create("old-key"));
        Member member{.id = "member-1", .subject = "user_anna", .displayName = "Anna", .avatar = {}, .key = {"old-key", "file"}, .needsApproval = true};
        REQUIRE(members.add(member));
        REQUIRE(members.saveTokens(member.id, {.accessToken = "old-access", .refreshToken = "old-refresh", .expiresAt = {}, .scope = {}}));
        return member;
    }

    bool isPoll() { return http.last().isOpen() && http.last().request.url.path() == "/api/oauth/token"; }

    static inline const Json kPending = Json::object({{"error", "authorization_pending"}});
    static inline const Json kTokens = Json::object(
        {{"access_token", "access"}, {"refresh_token", "refresh"}, {"expires_in", 3600}, {"token_type", "DPoP"}, {"scope", "profile live"}});

    test::ManualLoop clock;
    test::FakeHttp http;
    test::FakeStorage storage;
    test::FakeLog log;
    test::FakeKeyStore files{"file"};
    KeyStorage keys{{&files}};
    MemberStore members{storage, log};
    ApiClient api{clock.loop, http};
    std::optional<DeviceFlow> flow;
    std::vector<std::string> signedIn;
    std::vector<std::string> failures;
    std::vector<std::string> mismatches;
    std::vector<Connection> connections;
};

} // namespace

TEST_CASE("a device shows a code and stores the member who approves it")
{
    Fixture f;
    f.flow->setDeviceName("Living room");
    f.flow->startNewMemberSignIn();
    CHECK(f.flow->state() == State::RequestingCode);
    const auto &asked = f.http.last();
    CHECK(asked.json() == Json::object({{"client_id", "tv"}, {"scope", "profile live"}, {"device_name", "Living room"}}));
    CHECK_FALSE(asked.header("DPoP").empty());
    CHECK(asked.header("Authorization").empty());

    f.giveCode();
    CHECK(f.flow->state() == State::WaitingForApproval);
    REQUIRE(f.flow->code());
    CHECK(f.flow->code()->userCode == "BCDF-GHJK");
    CHECK(f.flow->code()->verificationUri == "https://music.baander.app/device");
    CHECK(f.flow->code()->qr == qrCode("https://music.baander.app/device?user_code=BCDF-GHJK"));
    CHECK(f.flow->interval() == 5s);

    f.clock.advance(4999ms);
    CHECK_FALSE(f.isPoll());
    f.answerPoll(Fixture::kPending);
    CHECK(f.http.last().json() == Json::object({{"grant_type", "urn:ietf:params:oauth:grant-type:device_code"},
                                                {"client_id", "tv"}, {"device_code", "device-BCDF-GHJK"}}));
    f.approve();

    CHECK(f.flow->state() == State::Completed);
    CHECK_FALSE(f.flow->code());
    REQUIRE(f.members.members().size() == 1);
    const Member member = f.members.members().front();
    CHECK(member.subject == "user_anna");
    CHECK(member.displayName == "Anna");
    CHECK(member.key == KeyRef{member.id, "file"});
    CHECK(f.files.keys.contains(member.id));
    CHECK(f.members.loadTokens(member.id)->refreshToken == "refresh");
    CHECK(f.signedIn == std::vector{member.id});
    CHECK(f.api.tokens().empty());
    CHECK(f.api.key() == nullptr);
    const std::size_t count = f.http.count();
    f.clock.advance(1h);
    CHECK(f.http.count() == count);
}

TEST_CASE("a new member is announced once their tokens are stored")
{
    Fixture f;
    std::vector<bool> hadTokens;
    f.connections.push_back(f.members.changed.connect([&] {
        for (const Member &member : f.members.members()) hadTokens.push_back(f.members.loadTokens(member.id).value_or(Tokens()).refreshToken == "refresh");
    }));
    f.start();
    f.approve();
    CHECK(hadTokens == std::vector{false, true});
}

TEST_CASE("a server that wants slower polls gets them five seconds further apart")
{
    Fixture f;
    f.start();
    f.answerPoll(Json::object({{"error", "slow_down"}}));
    CHECK(f.flow->interval() == 10s);
    f.answerPoll(Json::object({{"error", "slow_down"}}));
    CHECK(f.flow->interval() == 15s);
    f.clock.advance(14s);
    CHECK_FALSE(f.isPoll());
    f.clock.advance(1s);
    CHECK(f.isPoll());
}

TEST_CASE("a code that ends is replaced")
{
    Fixture f;
    f.flow->startNewMemberSignIn();
    SUBCASE("by the clock")
    {
        f.giveCode("AAAA-AAAA", 3);
        f.clock.advance(3s);
    }
    SUBCASE("while a poll is on its way, whose answer is late")
    {
        f.giveCode("AAAA-AAAA", 6);
        f.clock.advance(5s);
        auto &poll = f.http.last();
        REQUIRE(f.isPoll());
        f.clock.advance(1s);
        poll.answer(200, Fixture::kTokens);
        CHECK(f.api.tokens().empty());
    }
    SUBCASE("by the server")
    {
        f.giveCode("AAAA-AAAA");
        f.answerPoll(Json::object({{"error", "expired_token"}}));
    }
    CHECK(f.flow->state() == State::RequestingCode);
    CHECK_FALSE(f.flow->code());
    f.giveCode("BBBB-BBBB");
    CHECK(f.flow->code()->userCode == "BBBB-BBBB");
    CHECK(f.flow->notice().empty());
    f.approve();
    CHECK(f.flow->state() == State::Completed);
    CHECK(f.files.keys.size() == 1);
}

TEST_CASE("a denied code is replaced, and a notice says so")
{
    Fixture f;
    f.start();
    f.answerPoll(Json::object({{"error", "access_denied"}}));
    f.giveCode("BBBB-BBBB");
    CHECK(f.flow->state() == State::WaitingForApproval);
    CHECK(f.flow->notice() == "The sign-in request was denied. Showing a new code.");
    f.flow->cancel();
    CHECK(f.flow->notice().empty());
}

TEST_CASE("the approval of another account than the expected one is refused and revoked")
{
    Fixture f;
    const Member anna = f.addMember();
    f.flow->startReapproval(anna.id);
    f.giveCode();
    f.approve("user_ben", "Ben");
    CHECK(f.flow->state() == State::SubjectMismatch);
    CHECK(f.flow->mismatchDisplayName() == "Ben");
    CHECK(f.mismatches == std::vector<std::string>{"member-1 user_ben Ben"});
    CHECK(f.http.last().request.url.path() == "/api/oauth/revoke");
    CHECK(f.http.last().json() == Json::object({{"token", "refresh"}}));
    CHECK(f.http.last().header("Authorization") == "DPoP access");
    CHECK(f.api.tokens().empty());
    CHECK(f.members.members() == std::vector{anna});
    CHECK(f.members.loadTokens(anna.id)->refreshToken == "old-refresh");
    CHECK(f.files.keys.contains("old-key"));

    f.flow->retryNow();
    CHECK(f.flow->state() == State::RequestingCode);
    CHECK(f.flow->mismatchDisplayName().empty());
    f.giveCode();
    f.approve();
    CHECK(f.signedIn == std::vector{anna.id});
}

TEST_CASE("a member who approves again keeps their entry")
{
    Fixture f;
    const Member anna = f.addMember();
    SUBCASE("and their key")
    {
        f.flow->startReapproval(anna.id);
        f.giveCode();
        f.approve("user_anna", "Anna Berg");
        CHECK(f.members.find(anna.id)->key == anna.key);
    }
    SUBCASE("with the key of a new sign-in")
    {
        f.start();
        f.approve("user_anna", "Anna Berg");
        CHECK(f.members.find(anna.id)->key != anna.key);
        CHECK_FALSE(f.files.keys.contains("old-key"));
    }
    REQUIRE(f.members.members().size() == 1);
    const Member member = *f.members.find(anna.id);
    CHECK(member.displayName == "Anna Berg");
    CHECK_FALSE(member.needsApproval);
    CHECK(f.files.keys.size() == 1);
    CHECK(f.files.keys.contains(member.key.id));
    CHECK(f.members.loadTokens(anna.id)->refreshToken == "refresh");
    CHECK(f.signedIn == std::vector{anna.id});
}

TEST_CASE("the key of a sign-in that does not succeed is removed")
{
    Fixture f;
    f.start();
    CHECK(f.files.keys.size() == 1);
    SUBCASE("when it is cancelled")
    {
        f.flow->cancel();
        CHECK(f.flow->state() == State::Idle);
        CHECK_FALSE(f.flow->code());
        f.clock.advance(1h);
        CHECK_FALSE(f.isPoll());
    }
    SUBCASE("when the app ends") { f.flow.reset(); }
    SUBCASE("when the server refuses it")
    {
        f.answerPoll(Json::object({{"error", "invalid_grant"}, {"error_description", "No such code."}}));
        CHECK(f.flow->state() == State::Failed);
        CHECK(f.flow->error() == "No such code.");
        CHECK(f.failures == std::vector<std::string>{"No such code."});
    }
    SUBCASE("when the member cannot be stored")
    {
        f.storage.writeFailure = "The disk is full.";
        f.approve();
        CHECK(f.failures == std::vector<std::string>{"The disk is full."});
        CHECK(f.members.members().empty());
    }
    CHECK(f.files.keys.empty());
    CHECK(f.signedIn.empty());
}

TEST_CASE("an answer that cannot be used fails the sign-in")
{
    Fixture f;
    SUBCASE("a code without an interval")
    {
        f.flow->startNewMemberSignIn();
        f.giveCode("BCDF-GHJK", 900, 0);
        CHECK(f.flow->error() == "The server's sign-in response is incomplete.");
    }
    SUBCASE("an account without an id")
    {
        f.start();
        f.approve("");
        CHECK(f.flow->error() == "The approved account has no public id.");
    }
    SUBCASE("a key that does not sign, which waiting does not mend")
    {
        f.start();
        f.files.keys.begin()->second->failure = "The TPM is locked.";
        f.clock.advance(5s);
        CHECK(f.flow->error() == "The key of this sign-in cannot be used: The TPM is locked.");
    }
    SUBCASE("a member who is not there")
    {
        f.flow->startReapproval("nobody");
        CHECK(f.flow->error() == "The member entry does not exist.");
    }
    SUBCASE("no server")
    {
        f.api.setServer({});
        f.flow->startNewMemberSignIn();
        CHECK(f.flow->error() == "No server address is configured.");
    }
    CHECK(f.flow->state() == State::Failed);
    CHECK(f.failures.size() == 1);
}

TEST_CASE("a server that cannot be reached is asked for the same thing every five seconds")
{
    Fixture f;
    const auto unreachable = [&f] {
        const std::string path = f.http.last().request.url.path();
        const std::size_t count = f.http.count();
        f.http.last().fail(HttpError::Unreachable, "Connection refused");
        CHECK(f.flow->state() == State::ServerUnreachable);
        CHECK(f.flow->error() == "The server cannot be reached: Connection refused");
        f.clock.advance(4999ms);
        CHECK(f.http.count() == count);
        f.clock.advance(1ms);
        REQUIRE(f.http.count() == count + 1);
        CHECK(f.http.last().request.url.path() == path);
        CHECK(f.flow->error().empty());
    };
    f.flow->startNewMemberSignIn();
    unreachable();
    f.giveCode();
    f.clock.advance(5s);
    unreachable();
    f.http.last().answer(503);
    CHECK(f.flow->error() == "The server cannot be reached: The server answered with status 503.");
    f.flow->retryNow();
    REQUIRE(f.isPoll());
    f.http.last().answer(200, Fixture::kTokens);
    unreachable();
    f.http.last().answer(200, Json::object({{"data", Json::object({{"publicId", "user_anna"}})}}));
    CHECK(f.flow->state() == State::Completed);
    CHECK(f.members.members().front().displayName == "user_anna");
}

TEST_CASE("an approval outlives its code")
{
    Fixture f;
    f.flow->startNewMemberSignIn();
    f.giveCode("BCDF-GHJK", 6);
    f.clock.advance(5s);
    f.http.last().answer(200, Fixture::kTokens);
    f.clock.advance(1min);
    f.flow->setActive(false);
    f.flow->setActive(true);
    CHECK(f.http.last().request.url.path() == "/api/auth/me");
    f.http.last().answer(200, Json::object({{"data", Json::object({{"publicId", "user_anna"}})}}));
    CHECK(f.flow->state() == State::Completed);
}

TEST_CASE("a hidden device does not ask")
{
    Fixture f;
    f.start();
    SUBCASE("and asks when it is shown and a poll is due")
    {
        f.clock.advance(2s);
        f.flow->setActive(false);
        f.clock.advance(1min);
        CHECK(f.http.count() == 1);
        f.flow->setActive(true);
        f.clock.settle();
        CHECK(f.isPoll());
    }
    SUBCASE("and waits for the rest of the interval when it is shown sooner")
    {
        f.clock.advance(2s);
        f.flow->setActive(false);
        f.clock.advance(1s);
        f.flow->setActive(true);
        f.clock.advance(1999ms);
        CHECK(f.http.count() == 1);
        f.clock.advance(1ms);
        CHECK(f.isPoll());
    }
    SUBCASE("and keeps the answer that is on its way")
    {
        f.clock.advance(5s);
        f.flow->setActive(false);
        f.flow->setActive(true);
        f.clock.settle();
        CHECK(f.http.count() == 2);
        CHECK(f.isPoll());
    }
    SUBCASE("not even after an answer that was on its way")
    {
        f.clock.advance(5s);
        f.flow->setActive(false);
        f.http.last().answer(400, Fixture::kPending);
        f.clock.advance(1min);
        CHECK(f.http.count() == 2);
        f.flow->setActive(true);
        f.clock.settle();
        CHECK(f.isPoll());
    }
    SUBCASE("and shows a new code when the old one has ended")
    {
        f.flow->setActive(false);
        f.clock.advance(901s);
        f.flow->setActive(true);
        CHECK(f.flow->state() == State::RequestingCode);
    }
    SUBCASE("and tries an unreachable server again when it is shown")
    {
        f.clock.advance(5s);
        f.flow->setActive(false);
        f.http.last().fail(HttpError::TimedOut);
        f.clock.advance(1min);
        CHECK(f.http.count() == 2);
        CHECK(f.flow->state() == State::ServerUnreachable);
        f.flow->setActive(true);
        CHECK(f.isPoll());
    }
}
