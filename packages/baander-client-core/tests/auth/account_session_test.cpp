#include "baander/client/auth/account_session.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/fake_storage.h"
#include "support/manual_host.h"
#include "support/print.h"
#include "support/stored_entries.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

const Json kAnna = Json::object({
    {"publicId", "user_anna"},
    {"name", "Anna"},
    {"email", "anna@baander.app"},
    {"roles", Json::array({"ROLE_USER"})},
    {"emailVerifiedAt", "2026-01-02T03:04:05Z"},
});

Json with(Json object, std::string name, Json value)
{
    return object.set(std::move(name), std::move(value));
}

Json data(Json value)
{
    return Json::object({{"data", std::move(value)}});
}

Json signedIn(const Json &user, const std::string &name = "anna")
{
    return data(Json::object({{"user", user}, {"accessToken", "access-" + name}, {"refreshToken", "refresh-" + name}, {"expiresIn", 900}}));
}

Json refusal(std::string code, std::string message = {}, std::string reason = {})
{
    return Json::object({{"error", Json::object({
        {"code", std::move(code)}, {"message", std::move(message)}, {"details", Json::object({{"reason", std::move(reason)}})},
    })}});
}

struct Fixture
{
    struct Finished
    {
        AccountOperation operation;
        bool ok;
        std::string message;

        friend bool operator==(const Finished &, const Finished &) = default;
    };

    explicit Fixture(test::FakeStorage stored = {}) : storage(std::move(stored)) { open(); }

    /** Starts the app, or starts it again. */
    void open()
    {
        connections.clear();
        account = std::make_unique<AccountSession>(clock.loop, http, logoutHttp, storage, keys, log);
        connections.push_back(account->finished.connect([this](AccountOperation operation, bool ok, const std::string &message) {
            finished.push_back({operation, ok, message});
            loadingWhenFinished = account->isLoading();
        }));
        connections.push_back(account->abandoned.connect([this](AccountOperation operation) { abandoned.push_back(operation); }));
        connections.push_back(account->sessionExpired.connect([this] { ++expired; }));
        account->start(server);
    }

    test::FakeHttp::Exchange &asked(std::string_view path)
    {
        clock.settle();
        REQUIRE(http.last().request.url.path() == path);
        REQUIRE(http.last().isOpen());
        return http.last();
    }

    void login(const Json &user = kAnna, const std::string &name = "anna")
    {
        account->login(name + "@baander.app", "secret123");
        asked("/api/auth/login").answer(200, signedIn(user, name));
        REQUIRE(account->isAuthenticated());
        REQUIRE(finished.back().ok);
    }

    /** The code and message of the failure that is shown. */
    std::string shown() const
    {
        return account->failure() ? account->failure()->code + ": " + account->failure()->message : "";
    }

    std::optional<StoredSession> stored() { return SessionStore(storage).load({}).value_or(std::nullopt); }
    bool isIdle() const { return !account->isLoading() && !account->isInitializing(); }

    Url server = *Url::parse("https://music.baander.app");
    test::ManualLoop clock;
    test::FakeHttp http;
    test::FakeHttp logoutHttp;
    test::FakeStorage storage;
    test::FakeLog log;
    test::FakeKeyStore files{"file"};
    KeyStorage keys{{&files}};
    std::unique_ptr<AccountSession> account;
    std::vector<Finished> finished;
    std::vector<AccountOperation> abandoned;
    bool loadingWhenFinished = true;
    int expired = 0;
    std::vector<Connection> connections;
};

using Finished = Fixture::Finished;
using enum AccountOperation;

} // namespace

TEST_CASE("a login signs in and is stored")
{
    Fixture f;
    std::vector<std::string> signals;
    f.connections.push_back(f.account->profileChanged.connect([&] {
        signals.push_back(f.account->isAuthenticated() ? "profile" : "profile before the sign-in");
    }));
    f.connections.push_back(f.account->authenticatedChanged.connect([&] { signals.push_back(f.account->account().id); }));

    f.account->login("anna@baander.app", "secret123", {}, "robot");
    CHECK(f.account->isLoading());
    auto &request = f.asked("/api/auth/login");
    CHECK(request.request.method == "POST");
    CHECK(request.json() == Json::object({{"email", "anna@baander.app"}, {"password", "secret123"}, {"username", "robot"}}));
    CHECK_FALSE(request.header("DPoP").empty());
    CHECK(request.header("Authorization").empty());
    CHECK(request.header("X-Requested-With") == "XMLHttpRequest");
    request.answer(200, signedIn(kAnna), {{"DPoP-Nonce", "next-nonce"}});

    CHECK(signals == std::vector<std::string>{"profile before the sign-in", "user_anna"});
    CHECK(f.finished == std::vector{Finished{Login, true, {}}});
    CHECK_FALSE(f.loadingWhenFinished);
    CHECK(f.isIdle());
    const Account &account = f.account->account();
    CHECK(account.name == "Anna");
    CHECK(account.email == "anna@baander.app");
    CHECK_FALSE(account.awaitsVerification);
    CHECK_FALSE(account.isAdmin());
    CHECK(f.account->profile() == kAnna);

    REQUIRE(f.files.keys.size() == 1);
    REQUIRE(f.stored());
    CHECK(f.stored()->key == KeyRef{f.files.keys.begin()->first, "file"});
    CHECK(f.stored()->tokens == f.account->api().tokens());
    CHECK(f.stored()->tokens.refreshToken == "refresh-anna");
    CHECK(f.stored()->nonce == "next-nonce");
    CHECK(f.stored()->server == "https://music.baander.app");
    CHECK(f.stored()->profile == kAnna);
}

TEST_CASE("an account that has yet to verify its address waits for that, whatever else it may do")
{
    Fixture f;
    f.login(with(with(kAnna, "emailVerifiedAt", nullptr), "roles", Json::array({"ROLE_SUPER_ADMIN"})));
    CHECK(f.account->account().awaitsVerification);
    CHECK(f.account->account().isAdmin());
    Json silent = kAnna;
    silent.remove("emailVerifiedAt");
    f.login(silent, "ben");
    CHECK_FALSE(f.account->account().awaitsVerification);
}

TEST_CASE("the second factor stays required after a wrong code")
{
    Fixture f;
    f.account->login("anna@baander.app", "secret123");
    f.asked("/api/auth/login").answer(401, refusal("AUTH_TOTP_REQUIRED", "Enter your code."));
    CHECK(f.account->secondFactorRequired());
    CHECK(f.shown() == "AUTH_TOTP_REQUIRED: Enter your code.");

    f.account->login("anna@baander.app", "secret123", "000000");
    CHECK(f.shown().empty());
    CHECK(f.http.last().json()["totpCode"] == Json("000000"));
    f.asked("/api/auth/login").answer(401, refusal("AUTH_INVALID_CREDENTIALS", "Wrong email or password."));
    CHECK(f.account->secondFactorRequired());
    CHECK(f.shown() == "AUTH_INVALID_CREDENTIALS: That code was not accepted. Wait for the next code and try again.");
    CHECK(f.files.keys.empty());
    CHECK(f.isIdle());

    f.account->login("anna@baander.app", "secret123", "123456");
    f.asked("/api/auth/login").answer(200, signedIn(kAnna));
    CHECK_FALSE(f.account->secondFactorRequired());
    CHECK(f.account->isAuthenticated());
    CHECK(f.shown().empty());
}

TEST_CASE("a refused login says why, removes its key and can be repeated")
{
    Fixture f;
    f.account->login("anna@baander.app", "secret123", "123456");
    const Json first = f.http.last().json();
    SUBCASE("wrong password")
    {
        f.asked("/api/auth/login").answer(401, refusal("AUTH_INVALID_CREDENTIALS", "Wrong email or password."));
        CHECK(f.shown() == "AUTH_INVALID_CREDENTIALS: Wrong email or password.");
    }
    SUBCASE("too many attempts")
    {
        f.asked("/api/auth/login").answer(429, refusal("RATE_LIMITED", "Slow down."), {{"Retry-After", "30"}});
        CHECK(f.shown() == "RATE_LIMITED: Too many sign-in attempts. Wait a minute and try again.");
        CHECK(f.account->failure()->retryAfter == 30s);
    }
    SUBCASE("no connection")
    {
        f.asked("/api/auth/login").fail(HttpError::Unreachable, "Connection refused");
        CHECK(f.shown() == "server_unreachable: The server cannot be reached: Connection refused");
    }
    CHECK(f.finished == std::vector{Finished{Login, false, f.account->failure()->message}});
    CHECK_FALSE(f.account->isAuthenticated());
    CHECK(f.files.keys.empty());
    CHECK_FALSE(f.stored());

    f.account->retry();
    CHECK(f.shown().empty());
    CHECK(f.http.last().json() == first);
    f.asked("/api/auth/login").answer(200, signedIn(kAnna));
    CHECK(f.account->isAuthenticated());
}

TEST_CASE("an accepted login without an account or tokens is a failure")
{
    Fixture f;
    f.account->login("anna@baander.app", "secret123");
    SUBCASE("no account")
    {
        f.asked("/api/auth/login").answer(200, signedIn(Json()));
        CHECK(f.shown() == ": The sign-in answer did not include the signed-in user.");
    }
    SUBCASE("no tokens")
    {
        f.asked("/api/auth/login").answer(200, data(Json::object({{"user", kAnna}})));
        CHECK(f.shown() == ": The token response has no accessToken.");
    }
    CHECK_FALSE(f.account->isAuthenticated());
    CHECK(f.files.keys.empty());
    CHECK(f.isIdle());
}

TEST_CASE("a login without a key is not sent")
{
    Fixture f;
    f.files.createFailure = "The disk is full.";
    f.account->login("anna@baander.app", "secret123");
    CHECK(f.http.count() == 0);
    CHECK(f.finished == std::vector{Finished{Login, false, "The disk is full."}});
    CHECK(f.isIdle());
}

TEST_CASE("the app hears when new keys go to another store")
{
    Fixture f;
    test::FakeKeyStore tpm("tpm2");
    KeyStorage both({&tpm, &f.files});
    AccountSession account(f.clock.loop, f.http, f.logoutHttp, f.storage, both, f.log);
    account.start(f.server);
    int changes = 0;
    const Connection connection = account.keyStorageChanged.connect([&] { ++changes; });
    account.login("anna@baander.app", "secret123");
    CHECK(changes == 0);
    account.logout();
    tpm.createFailure = "The TPM is locked.";
    account.login("anna@baander.app", "secret123");
    CHECK(changes == 1);
    CHECK(both.status().store == "file");
}

TEST_CASE("the answer of a login that is no longer wanted changes nothing")
{
    Fixture f;
    f.account->login("anna@baander.app", "secret123");
    auto &first = f.asked("/api/auth/login");
    f.account->login("ben@baander.app", "secret123");
    CHECK(f.http.count() == 1);
    CHECK(f.abandoned.empty());
    f.account->logout();
    CHECK(f.abandoned == std::vector{Login});
    CHECK(f.isIdle());
    CHECK(f.files.keys.empty());

    f.account->login("ben@baander.app", "secret123");
    first.answer(200, signedIn(kAnna));
    CHECK_FALSE(f.account->isAuthenticated());
    CHECK(f.account->isLoading());
    f.asked("/api/auth/login").answer(200, signedIn(with(kAnna, "publicId", "user_ben"), "ben"));
    CHECK(f.account->account().id == "user_ben");
    CHECK(f.files.keys.size() == 1);
}

TEST_CASE("the key of a login that is under way goes with the app")
{
    Fixture f;
    f.account->login("anna@baander.app", "secret123");
    CHECK(f.files.keys.size() == 1);
    f.connections.clear();
    f.account.reset();
    CHECK(f.files.keys.empty());
}

TEST_CASE("the session goes on until another sign-in succeeds")
{
    Fixture f;
    f.login();
    const std::string annasKey = f.stored()->key.id;
    int changes = 0;
    f.connections.push_back(f.account->authenticatedChanged.connect([&] { ++changes; }));

    f.account->login("ben@baander.app", "wrong-one");
    f.account->api().send({.path = "/api/songs"}, [](const ApiAnswer &) {});
    CHECK(f.http.last().header("Authorization") == "DPoP access-anna");
    f.http.at(1).answer(401, refusal("AUTH_INVALID_CREDENTIALS", "Wrong email or password."));
    CHECK(f.account->isAuthenticated());
    CHECK(f.account->account().id == "user_anna");
    CHECK(f.account->api().tokens().accessToken == "access-anna");
    CHECK(f.account->api().key() == f.files.keys.at(annasKey));
    CHECK(f.stored()->key.id == annasKey);
    CHECK(f.files.keys.size() == 1);
    CHECK(changes == 0);

    f.account->login("ben@baander.app", "secret123");
    f.asked("/api/auth/login").answer(200, signedIn(with(kAnna, "publicId", "user_ben"), "ben"));
    CHECK(changes == 1);
    CHECK(f.account->account().id == "user_ben");
    CHECK(f.stored()->tokens.accessToken == "access-ben");
    REQUIRE(f.logoutHttp.count() == 1);
    CHECK(f.logoutHttp.last().target() == "https://music.baander.app/api/auth/logout");
    CHECK(f.logoutHttp.last().header("Authorization") == "DPoP access-anna");
    f.logoutHttp.last().answer(200, data(Json::object({{"message", "Token revoked."}})));
    CHECK_FALSE(f.files.keys.contains(annasKey));
}

TEST_CASE("a stored session opens and reads its profile again")
{
    Fixture f;
    f.login();
    f.http.last().handlers = {};
    f.open();
    CHECK(f.account->isAuthenticated());
    CHECK(f.account->isInitializing());
    CHECK_FALSE(f.account->isLoading());
    CHECK(f.account->account().name == "Anna");
    auto &request = f.asked("/api/auth/me");
    CHECK(request.header("Authorization") == "DPoP access-anna");

    SUBCASE("which it stores")
    {
        request.answer(200, data(with(kAnna, "name", "Anna Berg")));
        CHECK(f.account->account().name == "Anna Berg");
        CHECK(f.stored()->profile["name"] == Json("Anna Berg"));
    }
    SUBCASE("or keeps the stored one when the server is away")
    {
        request.answer(503);
        CHECK(f.account->isAuthenticated());
        CHECK(f.shown() == ": The server answered with status 503.");
        f.account->retry();
        CHECK(f.account->isLoading());
        f.asked("/api/auth/me").answer(200, data(with(kAnna, "name", "Anna Berg")));
        CHECK(f.account->account().name == "Anna Berg");
        CHECK(f.shown().empty());
        CHECK(f.finished.back() == Finished{RefreshProfile, true, {}});
    }
    SUBCASE("or keeps it when something else at the server's address asks for a password")
    {
        request.answer(401);
        f.asked("/api/auth/refresh").answer(401);
        CHECK(f.account->isAuthenticated());
        CHECK(f.shown() == ": The server answered with status 401.");
        CHECK(f.expired == 0);
        CHECK(f.files.keys.size() == 1);
        CHECK(f.stored());
    }
    SUBCASE("or ends when the server has ended it")
    {
        SUBCASE("and refuses to renew it")
        {
            request.answer(401, refusal("AUTH_INVALID_TOKEN", "Invalid token."));
            f.asked("/api/auth/refresh").answer(401, refusal("401", "Invalid token."));
        }
        SUBCASE("although it renewed it")
        {
            request.answer(401, refusal("AUTH_INVALID_TOKEN", "Invalid token."));
            f.asked("/api/auth/refresh").answer(200, data(Json::object({{"accessToken", "new"}, {"refreshToken", "newer"}, {"expiresIn", 900}})));
            f.asked("/api/auth/me").answer(401, refusal("AUTH_INVALID_TOKEN", "Invalid token."));
        }
        CHECK_FALSE(f.account->isAuthenticated());
        CHECK(f.shown() == "session_expired: Your session has expired. Sign in again.");
        CHECK(f.expired == 1);
        CHECK(f.files.keys.empty());
        CHECK_FALSE(f.stored());
    }
    CHECK(f.isIdle());
}

TEST_CASE("a session an earlier client stored opens")
{
    Fixture f(test::storedByEarlierClient());
    const auto stored = f.stored();
    REQUIRE(stored);
    REQUIRE(f.files.create(stored->key.id));
    f.open();
    CHECK(f.account->isAuthenticated());
    CHECK(f.asked("/api/auth/me").header("Authorization") == "DPoP " + stored->tokens.accessToken);
}

TEST_CASE("a stored session that cannot be opened stays stored and says why")
{
    Fixture f;
    f.login();
    SUBCASE("no key")
    {
        f.files.keys.clear();
        f.open();
        CHECK(f.shown().starts_with(": There is no key "));
        CHECK(f.stored());
    }
    SUBCASE("no file")
    {
        f.storage.readFailure = "Permission denied";
        f.open();
        CHECK(f.shown() == ": Permission denied");
    }
    CHECK_FALSE(f.account->isAuthenticated());
    CHECK(f.isIdle());
}

TEST_CASE("renewed tokens are stored")
{
    Fixture f;
    f.login();
    int changes = 0;
    f.connections.push_back(f.account->sessionChanged.connect([&] { ++changes; }));
    f.clock.advance(15min);
    f.account->refreshProfileSilently([](bool) {});
    f.asked("/api/auth/refresh").answer(200, data(Json::object({{"accessToken", "new"}, {"refreshToken", "newer"}, {"expiresIn", 900}})));
    CHECK(f.stored()->tokens.refreshToken == "newer");
    CHECK(changes == 1);
    CHECK(f.asked("/api/auth/me").header("Authorization") == "DPoP new");
}

TEST_CASE("a session that ends while its profile is read leaves room for the next login")
{
    Fixture f;
    f.login();
    f.account->refreshProfile();
    f.asked("/api/auth/me").answer(401, refusal("AUTH_INVALID_TOKEN", "Invalid token."));
    f.asked("/api/auth/refresh").answer(401, refusal("401", "Invalid token."));
    CHECK(f.finished.back() == Finished{RefreshProfile, false, "Your session has expired. Sign in again."});
    CHECK(f.isIdle());
    CHECK(f.expired == 1);
    f.login();
}

TEST_CASE("a silent read of the profile tells only its caller")
{
    Fixture f;
    std::vector<bool> read;
    const auto done = [&](bool ok) { read.push_back(ok); };
    f.account->refreshProfileSilently(done);
    CHECK(read.empty());
    f.clock.settle();
    CHECK(read == std::vector{false});

    f.login();
    const std::size_t count = f.finished.size();
    f.account->refreshProfileSilently(done);
    CHECK_FALSE(f.account->isLoading());
    f.asked("/api/auth/me").answer(200, data(with(kAnna, "name", "Anna Berg")));
    CHECK(f.account->account().name == "Anna Berg");
    f.account->refreshProfileSilently(done);
    f.asked("/api/auth/me").answer(500, refusal("INTERNAL", "Broken."));
    f.account->refreshProfileSilently(done);
    auto &late = f.asked("/api/auth/me");
    f.account->logout();
    late.answer(200, data(kAnna));
    CHECK(read == std::vector{false, true, false, false});
    CHECK(f.shown().empty());
    CHECK(f.account->account() == Account());
    CHECK(f.finished.size() == count + 1);
}

TEST_CASE("a logout ends the session here and tells the server afterwards")
{
    Fixture f;
    f.login();
    std::string sender;
    f.connections.push_back(f.account->signingOut.connect([&] { sender = f.account->api().tokens().accessToken; }));
    f.account->logout();
    CHECK(sender == "access-anna");
    CHECK_FALSE(f.account->isAuthenticated());
    CHECK(f.account->profile().isNull());
    CHECK(f.account->api().tokens().empty());
    CHECK_FALSE(f.stored());
    CHECK(f.finished.back() == Finished{Logout, true, {}});

    REQUIRE(f.logoutHttp.count() == 1);
    f.logoutHttp.last().fail(HttpError::Unreachable);
    CHECK(f.storage.list("logouts/").size() == 1);
    CHECK(f.files.keys.size() == 1);
    f.open();
    CHECK_FALSE(f.account->isAuthenticated());
    REQUIRE(f.logoutHttp.count() == 2);
    f.logoutHttp.last().answer(200, data(Json::object({{"message", "Token revoked."}})));
    CHECK(f.storage.list("logouts/").empty());
    CHECK(f.files.keys.empty());
}

TEST_CASE("a new account is told what comes next")
{
    Fixture f;
    f.account->registerUser("Anna", "anna@baander.app", "secret123");
    auto &request = f.asked("/api/auth/register");
    CHECK(request.header("DPoP").empty());
    CHECK(request.json() == Json::object({{"name", "Anna"}, {"email", "anna@baander.app"}, {"password", "secret123"}}));
    SUBCASE("by the server")
    {
        request.answer(202, data(Json::object({{"message", "Check your email."}})));
        CHECK(f.account->notice() == "Check your email.");
    }
    SUBCASE("or by the client")
    {
        request.answer(202);
        CHECK(f.account->notice() == "Registration received. Check your email for the next step.");
    }
    CHECK(f.finished == std::vector{Finished{Register, true, f.account->notice()}});
    CHECK(f.account->registration() == Registration{.open = true, .checked = true});
}

TEST_CASE("a server that takes no accounts says so before or after the form")
{
    Fixture f;
    CHECK(f.account->registration() == Registration{.open = true, .checked = false});
    SUBCASE("before")
    {
        f.account->checkRegistrationOpen();
        f.asked("/api/auth/registration").answer(200, data(Json::object({{"open", false}})));
    }
    SUBCASE("after")
    {
        f.account->registerUser("Anna", "anna@baander.app", "secret123");
        f.asked("/api/auth/register").answer(403, refusal("FORBIDDEN", "Closed.", "registration_closed"));
        CHECK(f.shown() == "FORBIDDEN: Closed.");
    }
    SUBCASE("and only the newest answer counts")
    {
        f.account->checkRegistrationOpen();
        auto &first = f.http.last();
        f.account->checkRegistrationOpen();
        f.http.last().answer(200, data(Json::object({{"open", false}})));
        first.answer(200, data(Json::object({{"open", true}})));
    }
    CHECK(f.account->registration() == Registration{.open = false, .checked = true});

    f.account->checkRegistrationOpen();
    f.asked("/api/auth/registration").answer(500);
    CHECK(f.account->registration() == Registration{.open = true, .checked = true});
}

TEST_CASE("a password reset is requested and carried out")
{
    Fixture f;
    f.account->requestPasswordReset("anna@baander.app");
    f.asked("/api/auth/password/reset-request").answer(202);
    CHECK(f.account->notice().starts_with("If that address belongs to an account, a reset link is on its way."));

    f.login();
    f.account->resetPassword("token-1", "new-secret");
    auto &request = f.asked("/api/auth/password/reset");
    CHECK(request.json() == Json::object({{"token", "token-1"}, {"password", "new-secret"}}));
    SUBCASE("which ends the session here too")
    {
        request.answer(200);
        CHECK_FALSE(f.account->isAuthenticated());
        CHECK(f.files.keys.empty());
        CHECK(f.logoutHttp.count() == 0);
        CHECK(f.account->notice() == "Your password has been reset. Log in with your new password.");
    }
    SUBCASE("or refused for a used link")
    {
        request.answer(400, refusal("BAD_REQUEST", "Invalid token."));
        CHECK(f.shown() == "BAD_REQUEST: This password reset link is invalid or has expired.");
        CHECK(f.account->isAuthenticated());
    }
    SUBCASE("or refused for a weak password")
    {
        request.answer(400, refusal("BAD_REQUEST", "Choose another password."));
        CHECK(f.shown() == "BAD_REQUEST: Choose another password.");
    }
    CHECK(f.isIdle());
}

TEST_CASE("what cannot be sent is refused here")
{
    Fixture f;
    const auto refused = [&](AccountOperation operation, const std::string &code) {
        CHECK(f.http.count() == 0);
        CHECK(f.isIdle());
        REQUIRE(f.account->failure());
        CHECK(f.account->failure()->code == code);
        CHECK(f.finished.back() == Finished{operation, false, f.account->failure()->message});
    };
    f.account->resetPassword(" ", "secret123");
    refused(ResetPassword, "invalid_link");
    f.account->resetPassword("token-1", "\xc3\xa5\xc3\xa5\xc3\xa5\xc3\xa5\xc3\xa5\xc3\xa5\xc3\xa5");
    refused(ResetPassword, "password_length");
    f.account->guestSetupPassword("token-1", "anna@baander.app", std::string(256, 'a'));
    refused(GuestSetupPassword, "password_length");
    f.account->guestSetupPassword(" ", "anna@baander.app", "secret123");
    refused(GuestSetupPassword, "invalid");
    f.account->guestSetupInspect("\n");
    refused(GuestSetupInspect, "invalid");
    CHECK(f.account->guestSetup().status == GuestSetup::Status::Refused);
    CHECK(f.account->guestSetup().refusal == "invalid");
    f.account->verifyEmail("token-1");
    refused(VerifyEmail, "signInRequired");
    f.account->resendVerificationEmail();
    refused(ResendVerificationEmail, "signInRequired");
    f.account->refreshProfile();
    refused(RefreshProfile, "signInRequired");
    f.account->resetPassword("token-1", "\xc3\xa5\xc3\xa5\xc3\xa5\xc3\xa5\xc3\xa5\xc3\xa5\xc3\xa5\xc3\xa5");
    CHECK(f.http.count() == 1);
}

TEST_CASE("a link verifies the email address of the signed-in account")
{
    Fixture f;
    f.login(with(kAnna, "emailVerifiedAt", nullptr));
    f.account->verifyEmail("token-1");
    auto &request = f.asked("/api/auth/email/verify");
    CHECK(request.header("Authorization") == "DPoP access-anna");
    SUBCASE("a first address")
    {
        request.answer(200, data(Json::object({{"emailChanged", false}})));
        CHECK(f.account->notice() == "Your email address is verified.");
        CHECK_FALSE(f.account->emailChanged());
        CHECK(f.finished.back() == Finished{VerifyEmail, true, f.account->notice()});
        f.asked("/api/auth/me").answer(200, data(kAnna));
        CHECK_FALSE(f.account->account().awaitsVerification);
    }
    SUBCASE("a new address")
    {
        request.answer(200, data(Json::object({{"emailChanged", true}})));
        CHECK(f.account->emailChanged());
        CHECK(f.account->notice() == "Your account now uses this email address, and your other sessions were signed out.");
    }
    SUBCASE("a link of another account")
    {
        request.answer(403, refusal("FORBIDDEN", "No.", "verification_link_other_account"));
        CHECK(f.shown() == "FORBIDDEN: This verification link was sent for another account. Sign out and continue to verify it.");
        CHECK(f.account->failure()->reason == "verification_link_other_account");
    }
    SUBCASE("a refusal without a reason")
    {
        request.answer(403, refusal("FORBIDDEN", "No."));
        CHECK(f.account->failure()->reason == "verification_link_other_account");
    }
    SUBCASE("an old link")
    {
        request.answer(422, refusal("INVALID", "No."));
        CHECK(f.shown() == "INVALID: This verification link is invalid or has expired.");
        f.account->retry();
        CHECK(f.asked("/api/auth/email/verify").json()["token"] == Json("token-1"));
    }
}

TEST_CASE("a new verification link is asked for without a body")
{
    Fixture f;
    f.login(with(kAnna, "emailVerifiedAt", nullptr));
    f.account->resendVerificationEmail();
    CHECK(f.http.last().request.method == "POST");
    CHECK(f.http.last().request.body.empty());
    f.asked("/api/auth/me/email/verification").answer(202, data(Json::object({{"message", "On its way."}})));
    CHECK(f.finished.back() == Finished{ResendVerificationEmail, true, "On its way."});
}

TEST_CASE("a guest's setup link is checked")
{
    Fixture f;
    using enum GuestSetup::Status;
    f.account->guestSetupInspect(" token-1 ");
    CHECK(f.account->guestSetup().status == Checking);
    CHECK_FALSE(f.account->isLoading());
    auto &request = f.asked("/api/auth/guest-setup/inspect");
    CHECK(request.json() == Json::object({{"token", "token-1"}}));
    CHECK(request.header("DPoP").empty());
    SUBCASE("one that can be used")
    {
        request.answer(200, data(Json::object({{"name", "Ben"}, {"expiresAt", "2026-12-31T00:00:00Z"}})));
        CHECK(f.account->guestSetup() == GuestSetup{.status = Ready, .name = "Ben", .refusal = {}, .expiresAt = "2026-12-31T00:00:00Z"});
        CHECK(f.finished.back() == Finished{GuestSetupInspect, true, "Ben"});
    }
    SUBCASE("one that was used")
    {
        request.answer(410, refusal("", "", "used"));
        CHECK(f.account->guestSetup().status == Refused);
        CHECK(f.account->guestSetup().refusal == "used");
        CHECK(f.account->failure()->message.starts_with("This setup link has already been used."));
    }
    SUBCASE("one the server does not know, in its own words")
    {
        request.answer(422, refusal("INVALID", "Unknown link."));
        CHECK(f.account->guestSetup().refusal == "invalid");
        CHECK(f.shown() == "INVALID: Unknown link.");
    }
    SUBCASE("one that could not be checked")
    {
        request.answer(500);
        CHECK(f.account->guestSetup().status == Unreadable);
        CHECK(f.shown() == ": The setup link could not be checked. Check your connection and try again.");
        f.account->retry();
        CHECK(f.asked("/api/auth/guest-setup/inspect").json()["token"] == Json("token-1"));
    }
    SUBCASE("and a newer one replaces it")
    {
        f.account->guestSetupInspect("token-2");
        f.asked("/api/auth/guest-setup/inspect").answer(200, data(Json::object({{"name", "Carl"}})));
        request.answer(410, refusal("", "", "used"));
        CHECK(f.account->guestSetup().name == "Carl");
        CHECK(f.shown().empty());
    }
}

TEST_CASE("a guest sets a password and is signed in")
{
    Fixture f;
    f.account->guestSetupInspect("token-1");
    f.asked("/api/auth/guest-setup/inspect").answer(200, data(Json::object({{"name", "Ben"}})));
    f.account->guestSetupPassword(" token-1", "ben@baander.app", "secret123");
    auto &request = f.asked("/api/auth/guest-setup/password");
    CHECK(request.json() == Json::object({{"token", "token-1"}, {"email", "ben@baander.app"}, {"password", "secret123"}}));
    CHECK_FALSE(request.header("DPoP").empty());
    SUBCASE("")
    {
        request.answer(200, signedIn(with(kAnna, "guest", true), "ben"));
        CHECK(f.account->account().guest);
        CHECK(f.stored()->tokens.accessToken == "access-ben");
        CHECK(f.finished.back() == Finished{GuestSetupPassword, true, "Your guest account is set up."});

        f.account->guestSetupPassword("token-2", "carl@baander.app", "secret123");
        CHECK(f.shown() == "signedIn: You are signed in. Sign out to set up this guest account.");
    }
    SUBCASE("unless the link has ended meanwhile")
    {
        request.answer(410, refusal("", "", "expired"));
        CHECK(f.account->guestSetup().status == GuestSetup::Status::Refused);
        CHECK(f.account->guestSetup().name == "Ben");
        CHECK(f.shown() == ": This setup link has expired. Ask the person who sent it for a new link.");
        CHECK(f.files.keys.empty());
    }
}

TEST_CASE("another server gets nothing of the session, which returns with its address")
{
    Fixture f;
    f.login();
    f.account->checkRegistrationOpen();
    auto &late = f.asked("/api/auth/registration");
    std::vector<std::string> signals;
    f.connections.push_back(f.account->serverChanged.connect([&] {
        signals.push_back(f.account->api().server().origin() + (f.account->isAuthenticated() ? " signed in" : " signed out"));
    }));

    f.account->setServer(std::unexpected("Enter a valid server address."));
    CHECK(f.shown() == "server_address: Enter a valid server address.");
    CHECK(f.finished.back() == Finished{SetServer, false, "Enter a valid server address."});
    f.account->setServer(f.server);
    CHECK(signals.empty());
    CHECK(f.account->isAuthenticated());
    CHECK(f.account->notice() == "Server address saved.");

    f.account->setServer(*Url::parse("https://other.baander.app"));
    CHECK(signals == std::vector<std::string>{"https://other.baander.app signed out"});
    CHECK(f.account->api().tokens().empty());
    CHECK(f.account->api().nonce().empty());
    CHECK(f.logoutHttp.count() == 0);
    CHECK(f.stored()->tokens.accessToken == "access-anna");
    late.answer(200, data(Json::object({{"open", false}})));
    CHECK(f.account->registration() == Registration());

    SUBCASE("unless someone signs in there")
    {
        f.login(with(kAnna, "publicId", "user_ben"), "ben");
        CHECK(f.stored()->server == "https://other.baander.app");
        REQUIRE(f.logoutHttp.count() == 1);
        CHECK(f.logoutHttp.last().target() == "https://music.baander.app/api/auth/logout");
        CHECK(f.logoutHttp.last().header("Authorization") == "DPoP access-anna");
    }
    SUBCASE("")
    {
        f.account->setServer(Url());
        CHECK(f.account->notice() == "Server address cleared.");
        f.account->setServer(f.server);
        CHECK(f.account->isAuthenticated());
        CHECK(f.account->isInitializing());
        CHECK(f.asked("/api/auth/me").header("Authorization") == "DPoP access-anna");
        CHECK(f.finished.back() == Finished{SetServer, true, "Server address saved."});
    }
}

TEST_CASE("a move to another server ends what the first one was asked")
{
    Fixture f;
    f.account->login("anna@baander.app", "secret123");
    f.http.last().answer(401, refusal("AUTH_TOTP_REQUIRED"));
    f.account->guestSetupInspect("token-1");
    auto &inspected = f.http.last();
    f.account->login("anna@baander.app", "secret123");
    auto &login = f.http.last();
    f.account->setServer(*Url::parse("https://other.baander.app"));
    CHECK(f.abandoned == std::vector{Login, GuestSetupInspect});
    CHECK(f.isIdle());
    CHECK(f.files.keys.empty());
    CHECK_FALSE(f.account->secondFactorRequired());
    login.answer(200, signedIn(kAnna));
    inspected.answer(200, data(Json::object({{"name", "Ben"}})));
    CHECK_FALSE(f.account->isAuthenticated());
    CHECK(f.account->guestSetup() == GuestSetup());
}

TEST_CASE("a device is looked up by its code and approved")
{
    Fixture f;
    using enum DeviceAuthorization::State;
    f.account->verifyDeviceCode("bcdf-ghjk");
    CHECK(f.account->deviceAuthorization().error == "Sign in to connect a device.");
    f.login();
    f.account->verifyDeviceCode("bcdf");
    CHECK(f.account->deviceAuthorization().error == "Enter the 8-character code shown on your device.");
    CHECK(f.finished.back() == Finished{VerifyDeviceCode, false, "Enter the 8-character code shown on your device."});

    f.account->verifyDeviceCode(" bcdf-ghjk9");
    CHECK(f.account->deviceAuthorization().state == LookingUp);
    CHECK_FALSE(f.account->isLoading());
    CHECK(f.http.last().target() == "https://music.baander.app/api/oauth/device/verify?user_code=BCDFGHJK");
    f.asked("/api/oauth/device/verify").answer(200, data(Json::object({
        {"userCode", "BCDF-GHJK"}, {"clientId", "tv"}, {"clientName", "TV"}, {"scopes", Json::array({"profile"})}, {"expiresAt", "soon"}, {"readsAllLibraries", true},
    })));
    CHECK(f.account->deviceAuthorization().state == Confirm);
    CHECK(f.account->deviceAuthorization().request
          == DeviceAuthorization::Request{.userCode = "BCDF-GHJK", .clientId = "tv", .clientName = "TV", .scopes = {"profile"}, .expiresAt = "soon", .readsAllLibraries = true});

    SUBCASE("approved")
    {
        f.account->decideDeviceAuthorization("BCDF-GHJK", AuthorizationDecision::Approve);
        auto &request = f.asked("/api/oauth/device/approve");
        CHECK(request.json() == Json::object({{"userCode", "BCDFGHJK"}, {"decision", "approve"}}));
        CHECK(f.account->deviceAuthorization().deciding);
        const auto sent = f.http.count();
        f.account->decideDeviceAuthorization("BCDF-GHJK", AuthorizationDecision::Deny);
        CHECK(f.http.count() == sent);
        request.answer(200, data(Json::object({{"decision", "approved"}, {"message", "Connected."}})));
        CHECK(f.account->deviceAuthorization().state == Approved);
        CHECK_FALSE(f.account->deviceAuthorization().deciding);
        CHECK(f.account->notice() == "Connected.");
        CHECK(f.finished.back() == Finished{DecideDeviceAuthorization, true, "Connected."});
        f.account->resetDeviceAuthorization();
        CHECK(f.account->deviceAuthorization() == DeviceAuthorization());
    }
    SUBCASE("denied")
    {
        f.account->decideDeviceAuthorization("BCDF-GHJK", AuthorizationDecision::Deny);
        CHECK(f.http.last().json()["decision"] == Json("deny"));
        f.asked("/api/oauth/device/approve").answer(200, data(Json::object({{"decision", "denied"}})));
        CHECK(f.account->deviceAuthorization().state == Denied);
    }
    SUBCASE("too late")
    {
        f.account->decideDeviceAuthorization("BCDF-GHJK", AuthorizationDecision::Approve);
        f.asked("/api/oauth/device/approve").answer(400, refusal("BAD_REQUEST", "The code has expired.", "expired"));
        CHECK(f.account->deviceAuthorization().state == Idle);
        CHECK(f.account->deviceAuthorization().error == "The code has expired.");
        CHECK(f.account->deviceAuthorization().errorReason == "expired");
        CHECK_FALSE(f.account->deviceAuthorization().deciding);
    }
}

TEST_CASE("a device code that is unknown can be typed again")
{
    Fixture f;
    f.login();
    f.account->verifyDeviceCode("BCDF-GHJK");
    auto &first = f.asked("/api/oauth/device/verify");
    SUBCASE("without the server's words")
    {
        first.answer(400);
        CHECK(f.account->deviceAuthorization().error == "This code is unknown or has expired.");
    }
    SUBCASE("before the first answer, which is late then")
    {
        f.account->verifyDeviceCode("AAAA-AAAA");
        f.asked("/api/oauth/device/verify").answer(400, refusal("BAD_REQUEST", "Unknown.", "unknown"));
        first.answer(200, data(Json::object({{"userCode", "BCDF-GHJK"}})));
        CHECK(f.account->deviceAuthorization().error == "Unknown.");
        CHECK(f.account->deviceAuthorization().errorReason == "unknown");
    }
    CHECK(f.account->deviceAuthorization().state == DeviceAuthorization::State::Idle);
}

namespace {

const Json kPlayer = Json::object({
    {"client_id", "player"},
    {"client_name", "Player"},
    {"client_type", "public"},
    {"scopes", Json::array({"profile", "library"})},
    {"redirect_uri", "https://player.baander.app/callback"},
});

} // namespace

TEST_CASE("another app gets access when the person agrees")
{
    Fixture f;
    using enum ClientAuthorization::State;
    std::vector<std::string> opened;
    f.connections.push_back(f.account->authorizationRedirectRequested.connect([&](const std::string &address) { opened.push_back(address); }));
    f.account->lookupAuthorization("player", "urn:request:1");
    CHECK(f.account->clientAuthorization().state == Failed);
    CHECK(f.account->clientAuthorization().error == "Sign in to allow access.");
    f.login();
    f.account->lookupAuthorization("player", "");
    CHECK(f.account->clientAuthorization().state == Rejected);
    CHECK(f.account->clientAuthorization().errorCode == "invalid_request");

    f.account->lookupAuthorization("player", "urn:request:1");
    CHECK(f.account->clientAuthorization().state == Loading);
    CHECK(f.http.last().target() == "https://music.baander.app/api/oauth/authorize?client_id=player&request_uri=urn%3Arequest%3A1");
    f.asked("/api/oauth/authorize").answer(200, kPlayer);
    CHECK(f.account->clientAuthorization().state == Consent);
    CHECK(f.account->clientAuthorization().request
          == ClientAuthorization::Request{.clientId = "player", .clientName = "Player", .clientType = "public",
                                          .scopes = {"profile", "library"}, .redirectUri = "https://player.baander.app/callback"});

    f.account->decideAuthorization("player", "urn:request:1", AuthorizationDecision::Approve);
    CHECK(f.http.last().json() == Json::object({{"client_id", "player"}, {"request_uri", "urn:request:1"}, {"decision", "approve"}}));
    CHECK(f.account->clientAuthorization().deciding);
    const auto sent = f.http.count();
    f.account->decideAuthorization("player", "urn:request:1", AuthorizationDecision::Deny);
    CHECK(f.http.count() == sent);
    f.asked("/api/oauth/authorize").answer(200, Json::object({{"redirect_uri", "https://player.baander.app/callback?code=1"}}));
    CHECK(f.account->clientAuthorization().state == Leaving);
    CHECK_FALSE(f.account->clientAuthorization().deciding);
    CHECK(f.account->clientAuthorization().redirectUri == "https://player.baander.app/callback?code=1");
    CHECK(opened == std::vector<std::string>{"https://player.baander.app/callback?code=1"});
    CHECK(f.finished.back() == Finished{DecideAuthorization, true, {}});
}

TEST_CASE("a person is sent to no address but the app's")
{
    Fixture f;
    f.login();
    int opened = 0;
    f.connections.push_back(f.account->authorizationRedirectRequested.connect([&](const std::string &) { ++opened; }));
    const auto sentTo = [&](const std::string &registered, const std::string &address, int status = 200) {
        CAPTURE(address);
        f.account->lookupAuthorization("player", "urn:request:1");
        if (!registered.empty()) {
            f.asked("/api/oauth/authorize").answer(200, with(kPlayer, "redirect_uri", registered));
            f.account->decideAuthorization("player", "urn:request:1", AuthorizationDecision::Deny);
        }
        f.asked("/api/oauth/authorize").answer(status, Json::object({{"redirect_uri", address}}));
        const ClientAuthorization &client = f.account->clientAuthorization();
        CHECK(f.finished.back().ok == (client.state == ClientAuthorization::State::Leaving));
        if (client.state != ClientAuthorization::State::Leaving) CHECK(client.state == ClientAuthorization::State::UnsafeRedirect);
        return client.redirectUri;
    };
    const std::string registered = "https://player.baander.app/callback";
    for (const std::string address : {"https://player.baander.app/other", "https://other.baander.app/callback", "https://player.baander.app:8443/callback",
                                      "http://player.baander.app/callback", "javascript:alert(1)", "/callback", ""}) {
        CHECK(sentTo(registered, address).empty());
    }
    // Before the request is known, a refused one names the app's address.
    for (const std::string address : {"JavaScript:alert(1)", "data:text/html,x", "file:///etc/passwd", "vbscript:x", "blob:x", "about:blank", "/callback"}) {
        CHECK(sentTo({}, address, 400).empty());
    }
    CHECK(opened == 0);
    CHECK(sentTo(registered, registered + "?error=access_denied", 400) == registered + "?error=access_denied");
    CHECK(sentTo("app.player:/callback", "app.player:/callback?code=1") == "app.player:/callback?code=1");
    CHECK(sentTo({}, "app.player:/callback?error=invalid_scope", 400) == "app.player:/callback?error=invalid_scope");
    CHECK(opened == 3);
}

TEST_CASE("a request of another app that cannot be read says why")
{
    Fixture f;
    using enum ClientAuthorization::State;
    f.login();
    f.account->lookupAuthorization("player", "urn:request:1");
    auto &request = f.asked("/api/oauth/authorize");
    const auto shown = [&](ClientAuthorization::State state, const std::string &code, const std::string &error) {
        CHECK(f.account->clientAuthorization().state == state);
        CHECK(f.account->clientAuthorization().errorCode == code);
        CHECK(f.account->clientAuthorization().error == error);
        CHECK(f.finished.back() == Finished{LookupAuthorization, false, error});
    };
    SUBCASE("refused")
    {
        request.answer(400, Json::object({{"error", "invalid_request_uri"}, {"error_description", "Expired."}}));
        shown(Rejected, "invalid_request_uri", "Expired.");
    }
    SUBCASE("refused without words")
    {
        request.answer(400);
        shown(Rejected, "", "This sign-in request is not valid, so you can't continue. Go back to the app and try again.");
    }
    SUBCASE("a broken server")
    {
        request.answer(500, refusal("INTERNAL", "Broken."));
        shown(Failed, "INTERNAL", "Broken.");
    }
    SUBCASE("an incomplete answer")
    {
        request.answer(200, with(kPlayer, "client_name", nullptr));
        shown(Failed, "", "The authorization endpoint returned an unexpected answer.");
        CHECK_FALSE(f.account->clientAuthorization().request);
    }
    SUBCASE("after a logout nobody waits for the answer")
    {
        f.account->verifyDeviceCode("BCDF-GHJK");
        f.account->logout();
        CHECK(f.account->clientAuthorization() == ClientAuthorization());
        CHECK(f.account->deviceAuthorization() == DeviceAuthorization());
        request.answer(200, kPlayer);
        CHECK(f.account->clientAuthorization() == ClientAuthorization());
    }
}

TEST_CASE("looking up a device does not end the loading of another operation")
{
    Fixture f;
    f.login();
    f.account->refreshProfile();
    auto &profile = f.asked("/api/auth/me");
    f.account->verifyDeviceCode("BCDF-GHJK");
    f.asked("/api/oauth/device/verify").answer(400, refusal("BAD_REQUEST", "Unknown."));
    CHECK(f.account->isLoading());
    profile.answer(200, data(with(kAnna, "name", "Anna Berg")));
    CHECK(f.account->account().name == "Anna Berg");
    CHECK(f.isIdle());
}

TEST_CASE("an approval ends early for a newer one, a sign-in and a logout")
{
    Fixture f;
    f.login();
    f.account->verifyDeviceCode("ABCD-EFGH");
    f.account->verifyDeviceCode("ABCD-EFGJ");
    CHECK(f.abandoned == std::vector{VerifyDeviceCode});
    f.account->lookupAuthorization("app", "urn:request");
    f.login(kAnna, "ben");
    CHECK(f.abandoned == std::vector{VerifyDeviceCode, VerifyDeviceCode, LookupAuthorization});
    f.account->verifyDeviceCode("ABCD-EFGH");
    f.asked("/api/oauth/device/verify").answer(200, data(Json::object({{"userCode", "ABCDEFGH"}})));
    f.account->logout();
    CHECK(f.abandoned.size() == 3);
}
