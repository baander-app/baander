#include "baander/client/app/household_client.h"

#include "app/client_fixture.h"
#include "support/fake_pin_hasher.h"

using namespace baander::client;
using namespace baander::client::test;
using namespace std::chrono_literals;

namespace {

struct Fixture : ClientFixture
{
    explicit Fixture(std::string_view address = "https://music.baander.app") : ClientFixture(address) { open(); }

    void open()
    {
        close();
        names.emplace();
        ClientServices given = services();
        given.device.name = "Living room";
        client = std::make_unique<HouseholdClient>(given, hasPins ? &hasher : nullptr, *names);
    }

    void giveCode(const std::string &userCode = "BCDF-GHJK")
    {
        asked("/api/oauth/device/authorize").answer(200, Json::object({
            {"device_code", "device-" + userCode},
            {"user_code", userCode},
            {"verification_uri", "https://music.baander.app/device"},
            {"verification_uri_complete", "https://music.baander.app/device?user_code=" + userCode},
            {"expires_in", 900},
            {"interval", 5},
        }));
        clock.settle();
    }

    /** Somebody approves the code on their phone. Their tokens carry their name. */
    void approve(const std::string &name)
    {
        clock.advance(5s);
        asked("/api/oauth/token").answer(200, Json::object({
            {"access_token", "access-" + name}, {"refresh_token", "refresh-" + name}, {"expires_in", 2'592'000}, {"token_type", "DPoP"}, {"scope", "live"},
        }));
        asked("/api/auth/me").answer(200, Json::object({{"data", Json::object({{"publicId", "user_" + name}, {"name", name}})}}));
        clock.settle();
    }

    /** The id of the new member. */
    std::string pair(const std::string &name)
    {
        const auto pairing = watch("members.pair");
        giveCode();
        approve(name);
        CHECK(pairing->value()["state"] == Json("completed"));
        return pairing->value()["member"].string();
    }

    std::shared_ptr<Heard> named(std::string_view name, const std::string &member) { return call(name, Json::object({{"member", member}})); }
    std::shared_ptr<Heard> unlock(const std::string &member, const std::string &pin)
    {
        auto heard = call("members.unlock", Json::object({{"member", member}, {"pin", pin}}));
        clock.settle();
        return heard;
    }
    void choose(const std::string &member)
    {
        const auto chosen = named("members.choose", member);
        clock.settle();
        chosen->value();
    }

    Json member(const std::string &id)
    {
        const Json all = call("members")->value()["members"];
        for (const Json &member : all.items()) {
            if (member["id"].string() == id) return member;
        }
        FAIL("There is no member " << id);
        return {};
    }
    std::string activeMember()
    {
        const Json all = call("members")->value()["members"];
        for (const Json &member : all.items()) {
            if (member["active"].boolean()) return member["id"].string();
        }
        return {};
    }

    /** The server announces to the member's connection what they may follow. */
    void openLive()
    {
        const Json ticket = Json::object({{"ticket", std::string(64, 'a')}, {"expiresAt", "2026-12-22T21:45:00+00:00"}});
        asked("/api/ws/tickets").answer(201, Json::object({{"data", ticket}}));
        clock.settle();
        webSocket.last().open();
        webSocket.last().receive(Json::object({
            {"type", "live.ready"}, {"version", 1}, {"families", Json::array({"catalog"})}, {"authorizationFingerprint", "bbbbbbbbbbbbbbbb"},
            {"health", Json::object({{"state", "current"}, {"oldestPendingAgeMs", 0}})}, {"subscriptionId", std::string(32, 'a')},
            {"authorizationGeneration", "1"},
        }));
        clock.settle();
    }

    FakePinHasher hasher;
    bool hasPins = true;
};

Json albums(const char *title)
{
    return Json::object({{"data", Json::array({Json::object({{"publicId", "album_1"}, {"title", title}})})}});
}

} // namespace

TEST_CASE("two members sign in by code, and each reads their own data in their turn")
{
    Fixture f;
    CHECK(f.call("members")->value() == Json::object({{"server", "https://music.baander.app"}, {"pins", true}, {"members", Json::array()}}));
    CHECK(f.call("library.albums")->failure() == "no_active_member: Choose who uses the device first.");
    CHECK(f.watch("live")->failure().starts_with("no_active_member: "));
    CHECK(f.call("playlists.create", Json::object({{"name", "Mix"}}))->failure().starts_with("no_active_member: "));

    const auto members = f.watch("members");
    const std::string anna = f.pair("anna");
    const std::string ben = f.pair("ben");
    CHECK(members->value()["members"].size() == 2);
    CHECK(f.member(anna) == Json::object({
        {"id", anna}, {"account", "user_anna"}, {"name", "anna"}, {"avatar", ""}, {"active", false}, {"hasPin", false},
        {"lockedForSeconds", 0}, {"asks", "nothing"},
    }));
    CHECK(f.activeMember().empty());

    f.choose(anna);
    CHECK(f.member(anna)["active"] == Json(true));
    const auto first = f.watch("library.albums");
    CHECK(f.asked("/api/albums/").header("Authorization") == "DPoP access-anna");
    f.asked("/api/albums/").answer(200, albums("Hers"));
    f.clock.settle();
    CHECK(first->value()["rows"].items().at(0)["title"] == Json("Hers"));

    // One answer is still on its way when the next one takes over.
    first->commands->operator()(WatchCommand::Refresh);
    const auto operation = f.call("playlists.create", Json::object({{"name", "Mix"}}));
    auto &late = f.asked("/api/albums/");
    first->outcomes.clear();
    f.choose(ben);
    CHECK(f.activeMember() == ben);
    CHECK(first->failure() == "member_changed: The member who asked no longer uses the device.");
    CHECK(operation->failure().starts_with("member_changed: "));
    late.answer(200, albums("Late"));
    f.clock.advance(1min);
    CHECK(first->outcomes.size() == 1);

    const auto second = f.watch("library.albums");
    CHECK(f.asked("/api/albums/").header("Authorization") == "DPoP access-ben");
    f.asked("/api/albums/").answer(200, albums("His"));
    f.clock.settle();
    CHECK(second->value()["rows"].items().at(0)["title"] == Json("His"));

    SUBCASE("until they leave")
    {
        second->outcomes.clear();
        f.call("members.leave")->outcomes.clear();
        f.clock.settle();
        CHECK(second->failure().starts_with("member_changed: "));
        CHECK(f.activeMember().empty());
        CHECK(f.call("library.albums")->failure().starts_with("no_active_member: "));
    }
    SUBCASE("and are there again after a restart, where nobody uses the device yet")
    {
        f.open();
        CHECK(f.call("members")->value()["members"].size() == 2);
        CHECK(f.activeMember().empty());
        f.choose(anna);
        const auto again = f.watch("library.albums");
        CHECK(f.asked("/api/albums/").header("Authorization") == "DPoP access-anna");
    }
}

TEST_CASE("a shared device has no names for signing one person in")
{
    Fixture f;
    f.choose(f.pair("anna"));
    for (const char *name : {"session", "session.login", "session.logout", "session.register", "members.none"}) {
        CAPTURE(name);
        CHECK(f.call(name)->failure().starts_with("unknown_name: "));
    }
    CHECK(f.watch("members.choose")->failure().starts_with("unknown_name: "));
    CHECK(f.watch("playlists.create")->failure().starts_with("unknown_name: "));
}

TEST_CASE("a sign-in shows its code while it is watched, and replaces one that expires")
{
    Fixture f;
    CHECK(f.call("members.pair")->value()["state"] == Json("idle"));
    CHECK(f.http.count() == 0);

    auto pairing = f.watch("members.pair");
    CHECK(pairing->value()["state"] == Json("requesting"));
    CHECK(f.asked("/api/oauth/device/authorize").json()["device_name"] == Json("Living room"));
    f.giveCode("FIRST");
    const Json &code = pairing->value()["code"];
    CHECK(pairing->value()["state"] == Json("waiting"));
    CHECK(code["userCode"] == Json("FIRST"));
    CHECK(code["address"] == Json("https://music.baander.app/device"));
    CHECK(code["addressWithCode"] == Json("https://music.baander.app/device?user_code=FIRST"));
    // Rows of modules: a square with a light border and the dark corner of a finder pattern.
    CHECK(code["qr"].size() > 21);
    CHECK(code["qr"].items().front().size() == code["qr"].size());
    CHECK(code["qr"].items().at(0).items().at(0) == Json(false));
    CHECK(code["qr"].items().at(4).items().at(4) == Json(true));

    const auto codesAsked = [&f] {
        int count = 0;
        for (std::size_t i = 0; i < f.http.count(); ++i) count += f.http.at(i).request.url.path() == "/api/oauth/device/authorize";
        return count;
    };
    const auto deny = [&f] { f.asked("/api/oauth/token").answer(400, Json::object({{"error", "authorization_pending"}})); };
    const auto wait = [&](seconds time) {
        for (seconds passed{0}; passed < time; passed += 5s) {
            f.clock.advance(5s);
            if (f.http.last().isOpen() && f.http.last().request.url.path() == "/api/oauth/token") deny();
        }
    };

    SUBCASE("while the screen is shown")
    {
        wait(900s);
        REQUIRE(codesAsked() == 2);
        f.giveCode("SECOND");
        CHECK(pairing->value()["code"]["userCode"] == Json("SECOND"));
    }
    SUBCASE("but not while it is hidden")
    {
        (*pairing->commands)(WatchCommand::Hide);
        const std::size_t before = f.http.count();
        f.clock.advance(1h);
        CHECK(f.http.count() == before);
        (*pairing->commands)(WatchCommand::Show);
        f.clock.settle();
        CHECK(codesAsked() == 2);
    }
    SUBCASE("and not after the last watch")
    {
        const auto second = f.watch("members.pair");
        CHECK(second->value()["code"]["userCode"] == Json("FIRST"));
        CHECK(codesAsked() == 1);
        pairing->connection.disconnect();
        f.clock.advance(5s);
        deny();
        second->connection.disconnect();
        const std::size_t before = f.http.count();
        f.clock.advance(1h);
        CHECK(f.http.count() == before);
        CHECK(f.call("members.pair")->value()["code"].isNull());

        pairing = f.watch("members.pair");
        CHECK(pairing->value()["state"] == Json("requesting"));
        CHECK(codesAsked() == 2);
    }
    SUBCASE("and begins with the next member while the watch of the one before has not ended yet")
    {
        f.approve("anna");
        CHECK(pairing->value()["state"] == Json("completed"));
        const auto next = f.watch("members.pair");
        CHECK(next->value()["state"] == Json("requesting"));
        CHECK(next->value()["member"] == Json(""));
        f.clock.settle();
        pairing->connection.disconnect();
        f.giveCode("SECOND");
        CHECK(next->value()["code"]["userCode"] == Json("SECOND"));
    }
    SUBCASE("and asks a server that could not be reached again when the person wants it")
    {
        f.clock.advance(5s);
        f.asked("/api/oauth/token").fail(HttpError::Unreachable);
        f.clock.settle();
        CHECK(pairing->value()["state"] == Json("unreachable"));
        CHECK_FALSE(pairing->value()["error"].string().empty());
        const std::size_t before = f.http.count();
        (*pairing->commands)(WatchCommand::Retry);
        CHECK(f.http.count() == before + 1);
    }
}

TEST_CASE("a member has a PIN, which guards their turn")
{
    Fixture f;
    const std::string anna = f.pair("anna");
    const std::string ben = f.pair("ben");
    const auto setPin = [&f](const char *current, const char *pin) { return f.call("members.setPin", Json::object({{"current", current}, {"pin", pin}})); };
    CHECK(setPin("", "2468")->failure().starts_with("no_active_member: "));
    f.choose(anna);
    CHECK(setPin("", "12")->failure() == "pin_invalid: A PIN is 4 to 12 digits.");
    setPin("", "1357")->value();
    CHECK(setPin("1111", "2468")->failure() == "pin_wrong: The current PIN is incorrect. 4 attempts left.");
    setPin("1357", "2468")->value();
    CHECK(f.member(anna)["hasPin"] == Json(true));
    CHECK(f.member(anna)["asks"] == Json("pin"));

    f.choose(ben);
    CHECK(f.named("members.choose", anna)->failure() == "pin_needed: Enter this member's PIN.");
    CHECK(f.unlock(ben, "2468")->failure().starts_with("no_pin: "));
    CHECK(f.unlock("somebody", "2468")->failure().starts_with("member_not_found: "));

    const auto members = f.watch("members");
    const auto reports = [&] { f.clock.settle(); return members->outcomes.size(); };
    CHECK(f.unlock(anna, "1111")->failure() == "pin_wrong: That PIN is incorrect. 4 attempts left.");
    for (int i = 0; i < 3; ++i) CHECK(f.unlock(anna, "1111")->failure().starts_with("pin_wrong: "));
    const auto before = reports();
    const auto locked = f.unlock(anna, "1111");
    CHECK(locked->failure() == "pin_locked: Locked for 60 seconds.");
    CHECK(locked->outcomes[0].error().retryAfter == 60s);
    CHECK(f.activeMember() == ben);
    // A screen with the members hears of the lock and of its end.
    CHECK(reports() == before + 1);
    CHECK(members->value()["members"].items().at(0)["lockedForSeconds"] == Json(60));

    SUBCASE("for a minute")
    {
        f.clock.advance(59s);
        CHECK(f.unlock(anna, "2468")->failure() == "pin_locked: Locked for 1 seconds.");
        f.clock.advance(1s);
        CHECK(members->value()["members"].items().at(0)["lockedForSeconds"] == Json(0));
        f.unlock(anna, "2468")->value();
        CHECK(f.activeMember() == anna);
    }
    SUBCASE("also after a restart")
    {
        f.clock.advance(20s);
        f.open();
        CHECK(f.member(anna)["lockedForSeconds"] == Json(40));
        CHECK(f.unlock(anna, "2468")->failure() == "pin_locked: Locked for 40 seconds.");
        const auto shown = f.watch("members");
        f.clock.advance(40s);
        CHECK(shown->value()["members"].items().at(0)["lockedForSeconds"] == Json(0));
        f.unlock(anna, "2468")->value();
        CHECK(f.activeMember() == anna);
    }
    SUBCASE("until they approve the device again to forget it")
    {
        CHECK(f.watch("members.pair", Json::object({{"member", ben}, {"forgetPin", true}}))->failure().starts_with("no_pin: "));
        const auto pairing = f.watch("members.pair", Json::object({{"member", anna}, {"forgetPin", true}}));
        CHECK(f.asked("/api/oauth/device/authorize").json()["device_name"] == Json("Living room"));
        f.giveCode();
        SUBCASE("which only they can")
        {
            f.approve("ben");
            CHECK(pairing->value()["state"] == Json("otherAccount"));
            CHECK(pairing->value()["otherAccount"] == Json("ben"));
            CHECK(f.member(anna)["hasPin"] == Json(true));
            (*pairing->commands)(WatchCommand::Retry);
            f.giveCode();
        }
        f.approve("anna");
        CHECK(pairing->value()["state"] == Json("completed"));
        CHECK(pairing->value()["member"] == Json(anna));
        CHECK(f.member(anna)["hasPin"] == Json(false));
        f.choose(anna);
    }
    SUBCASE("which a platform without a hasher cannot check")
    {
        f.hasPins = false;
        f.open();
        CHECK(f.call("members")->value()["pins"] == Json(false));
        f.clock.advance(1min);
        CHECK(f.named("members.choose", anna)->failure().starts_with("pin_needed: "));
        CHECK(f.unlock(anna, "2468")->failure() == "pin_failed: This device cannot check a PIN.");
        f.choose(ben);
        CHECK(setPin("", "2468")->failure() == "no_pins: This device cannot keep a PIN.");
        CHECK(f.member(ben)["hasPin"] == Json(false));
    }
}

TEST_CASE("signing the member out who uses the device leads back to the choice")
{
    Fixture f;
    const std::string anna = f.pair("anna");
    const std::string ben = f.pair("ben");
    f.choose(anna);
    const auto albums = f.watch("library.albums");
    albums->outcomes.clear();
    const auto out = f.named("members.signOut", anna);
    f.clock.settle();
    CHECK(albums->failure().starts_with("member_changed: "));
    CHECK(f.activeMember().empty());
    CHECK(out->outcomes.empty());
    auto &revoke = f.asked("/api/oauth/revoke");
    CHECK(revoke.json()["token"] == Json("refresh-anna"));

    SUBCASE("with the others still signed in")
    {
        revoke.answer(200);
        out->value();
        CHECK(f.call("members")->value()["members"].size() == 1);
        f.choose(ben);
        const auto next = f.watch("library.albums");
        CHECK(f.asked("/api/albums/").header("Authorization") == "DPoP access-ben");
    }
    SUBCASE("and keeps the member whom the server could not sign out")
    {
        revoke.fail(HttpError::Unreachable);
        CHECK(out->failure().starts_with("server_unreachable: "));
        CHECK(f.call("members")->value()["members"].size() == 2);
        f.choose(anna);
    }
    CHECK(f.named("members.signOut", "somebody")->outcomes.empty());
}

TEST_CASE("a member whose sign-in the server has ended approves the device again")
{
    Fixture f;
    const std::string anna = f.pair("anna");
    f.pair("ben");
    f.choose(anna);
    const auto albums = f.watch("library.albums");
    albums->outcomes.clear();
    f.asked("/api/albums/").answer(401);
    f.asked("/api/oauth/token").answer(400, Json::object({{"error", "invalid_grant"}}));
    f.clock.settle();
    CHECK(albums->failure().starts_with("member_changed: "));
    CHECK(f.activeMember().empty());
    CHECK(f.member(anna)["asks"] == Json("approval"));
    const auto chosen = f.named("members.choose", anna);
    CHECK(chosen->failure().starts_with("approval_needed: "));

    const auto anyone = f.watch("members.pair");
    anyone->outcomes.clear();
    const auto pairing = f.watch("members.pair", Json::object({{"member", anna}}));
    CHECK(anyone->failure() == "abandoned: Something newer has taken the place of this.");
    f.giveCode();
    f.approve("anna");
    CHECK(pairing->value()["member"] == Json(anna));
    CHECK(f.member(anna)["asks"] == Json("nothing"));
    f.choose(anna);
}

TEST_CASE("a member whose key cannot be read says why, and is there again with it")
{
    Fixture f;
    const std::string anna = f.pair("anna");
    const auto keys = std::exchange(f.files.keys, {});
    f.open();
    CHECK(f.named("members.choose", anna)->failure().starts_with("key_failed: There is no key "));
    CHECK(f.activeMember().empty());
    f.files.keys = keys;
    f.choose(anna);
    CHECK(f.activeMember() == anna);
}

TEST_CASE("the members belong to the server of the device")
{
    Fixture f("");
    const auto members = f.watch("members");
    const auto pairing = f.watch("members.pair");
    f.clock.settle();
    CHECK(pairing->value()["state"] == Json("failed"));
    CHECK(pairing->value()["error"] == Json("No server address is configured."));
    CHECK(f.call("server.set", Json::object({{"address", "music"}}))->failure() == "server_address: The server address must use http or https.");
    CHECK(f.call("server.set", Json::object({{"address", "https://music.baander.app"}}))->value()["message"] == Json("Server address saved."));
    // The screen that waits for the server has its code then.
    f.giveCode();
    f.approve("anna");
    const std::string anna = pairing->value()["member"].string();
    pairing->connection.disconnect();
    f.choose(anna);
    const auto albums = f.watch("library.albums");
    albums->outcomes.clear();

    f.call("server.set", Json::object({{"address", "https://films.baander.app"}}))->value();
    f.clock.settle();
    CHECK(albums->failure().starts_with("member_changed: "));
    CHECK(members->value()["server"] == Json("https://films.baander.app"));
    CHECK(members->value()["members"].size() == 0);
    CHECK(f.call("library.albums")->failure().starts_with("no_active_member: "));
    CHECK(f.named("members.choose", anna)->failure().starts_with("member_not_found: "));

    f.call("server.set", Json::object({{"address", ""}}))->value();
    CHECK(f.named("members.choose", anna)->failure() == "no_server: No server address is configured.");
    f.call("server.set", Json::object({{"address", "https://music.baander.app"}}))->value();
    f.choose(anna);
    const auto back = f.watch("library.albums");
    CHECK(f.asked("/api/albums/").target().starts_with("https://music.baander.app/"));
}

TEST_CASE("changes on the server reach the member who uses the device, on a connection of their own")
{
    Fixture f;
    const std::string anna = f.pair("anna");
    const std::string ben = f.pair("ben");
    CHECK(f.webSocket.count() == 0);
    f.choose(anna);
    const auto live = f.watch("live");
    CHECK(f.asked("/api/ws/tickets").header("Authorization") == "DPoP access-anna");
    f.openLive();
    CHECK(live->value()["status"] == Json("current"));
    auto &first = f.webSocket.last();

    f.choose(ben);
    CHECK(first.gone);
    CHECK_FALSE(live->outcomes.back());
    CHECK(f.asked("/api/ws/tickets").header("Authorization") == "DPoP access-ben");
    f.openLive();
    CHECK(f.call("live")->value()["status"] == Json("current"));

    f.call("live.pause")->value();
    CHECK(f.webSocket.last().gone);
    CHECK(f.call("live")->value()["status"] == Json("off"));
    // Who takes over while the app is suspended waits with it.
    f.choose(anna);
    CHECK(f.call("live")->value()["status"] == Json("off"));
    f.call("live.resume")->value();
    CHECK(f.asked("/api/ws/tickets").header("Authorization") == "DPoP access-anna");
}
