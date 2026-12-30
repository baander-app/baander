#include "app/personal_client_fixture.h"

#include "baander/client/media/equalizer_chain.h"
#include "baander/client/media/music_preferences.h"
#include "baander/client/settings/sidebar.h"

#include <cmath>
#include <complex>
#include <numbers>

using namespace baander::client;
using namespace baander::client::test;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : PersonalClientFixture
{
    Fixture() { signIn(account(true)); }

    static Json account(bool hasPassword, const char *id = "user_anna")
    {
        return user().set("publicId", id).set("hasPassword", hasPassword).set("totpEnabled", false);
    }

    /** Every request to the server but those for live updates. */
    std::vector<std::string> requests()
    {
        clock.settle();
        std::vector<std::string> all;
        for (std::size_t i = 0; i < http.count(); ++i) {
            const HttpRequest &request = http.at(i).request;
            if (request.url.path() != "/api/ws/tickets") all.push_back(request.method + ' ' + std::string(request.url.path()));
        }
        return all;
    }
    /** What a call sends, or nothing. */
    std::string sentBy(std::string_view name, Json parameters)
    {
        const auto before = requests().size();
        last = call(name, std::move(parameters));
        const auto all = requests();
        return all.size() == before ? std::string() : all.back();
    }
    const Json &answered(int status, const Json &body)
    {
        latest().answer(status, body);
        return last->value();
    }
    FakeHttp::Exchange &latest()
    {
        for (std::size_t i = http.count(); i-- > 0;) {
            if (http.at(i).request.url.path() != "/api/ws/tickets") return http.at(i);
        }
        return http.last();
    }

    std::shared_ptr<Heard> last;
};

/** The gain of a filter's transfer function in decibels. */
double gainAt(const Biquad &filter, double frequency, double sampleRate)
{
    const std::complex<double> delay = std::polar(1.0, -2 * std::numbers::pi * frequency / sampleRate);
    return 20 * std::log10(std::abs((filter.b0 + filter.b1 * delay + filter.b2 * delay * delay) / (1.0 + filter.a1 * delay + filter.a2 * delay * delay)));
}

Json preferences(const Json &payload, int version) { return Json::object({{"data", Json::object({{"payload", payload}, {"version", version}})}}); }
Json newerVersion(int version)
{
    return Json::object({{"error", Json::object({{"message", "It changed."}, {"details", Json::object({{"currentVersion", version}})}})}});
}

} // namespace

TEST_CASE_FIXTURE(Fixture, "the speed of books and shows without one of their own is a setting")
{
    const auto speed = watch("settings.listeningSpeed");
    CHECK(speed->value()["value"].isNull());
    asked("/api/user/settings").answer(200, json(R"({"data": [{"key": "video.auto_skip_intro", "value": true}, {"key": "spoken_audio.speed_percent", "value": 125}]})"));
    CHECK(speed->value()["value"] == json(R"({"speed": 1.25})"));

    const auto once = call("settings.listeningSpeed");
    asked("/api/user/settings").answer(200, json(R"({"data": []})"));
    CHECK(once->value()["value"] == json(R"({"speed": 1})"));
}

TEST_CASE_FIXTURE(Fixture, "a setting that was changed on two devices waits for the person's choice")
{
    const auto player = watch("settings.player");
    CHECK(call("settings.player.change", json(R"({"muted": true})"))->failure() == "not_loaded: These settings are not loaded yet. Try again.");
    asked("/api/user/player-preferences/").answer(200, preferences(json(R"({"volume": 0.5, "replayGainMode": "album"})"), 3));
    CHECK(player->value()["payload"]["volume"] == Json(0.5));
    CHECK(player->value()["payload"]["crossfadeDuration"] == Json(5));
    CHECK(player->value()["payload"]["replayGainMode"] == Json("album"));
    CHECK(player->value()["empty"] == Json(false));

    call("settings.player.change", json(R"({"crossfadeEnabled": true})"))->value();
    auto &save = asked("/api/user/player-preferences/");
    CHECK(save.json()["version"] == Json(3));
    CHECK(save.json()["payload"]["crossfadeEnabled"] == Json(true));
    CHECK(save.json()["payload"]["volume"] == Json(0.5));
    CHECK(save.json()["payload"]["replayGainPreAmp"] == Json(0));
    save.answer(409, newerVersion(7));
    CHECK(player->value()["conflict"] == Json(7));

    SUBCASE("which may be this device's")
    {
        call("settings.player.keep")->value();
        auto &again = asked("/api/user/player-preferences/");
        CHECK(again.json()["version"] == Json(7));
        CHECK(again.json()["payload"]["crossfadeEnabled"] == Json(true));
        again.answer(200, preferences(again.json()["payload"], 8));
        CHECK(player->value()["conflict"].isNull());
        CHECK(player->value()["version"] == Json(8));
    }
    SUBCASE("or the other one's")
    {
        call("settings.player.adopt")->value();
        asked("/api/user/player-preferences/").answer(200, preferences(json(R"({"volume": 0.2})"), 7));
        CHECK(player->value()["payload"]["volume"] == Json(0.2));
        CHECK(player->value()["payload"]["crossfadeEnabled"] == Json(false));
    }
}

TEST_CASE_FIXTURE(Fixture, "another account sees none of the settings before it")
{
    const auto shown = watch("settings.audio");
    asked("/api/user/audio-preferences/").answer(200, preferences(json(R"({"schemaVersion": 1, "masterGain": 4})"), 3));
    const auto hidden = watch("settings.layout");
    asked("/api/user/layout-preferences/").answer(200, preferences(json(R"({"mode": "expanded"})"), 2));
    (*hidden->commands)(WatchCommand::Hide);
    CHECK(shown->value()["payload"]["masterGain"] == Json(4));

    SUBCASE("which signs in")
    {
        const auto login = this->login();
        asked("/api/auth/login").answer(200, signedIn(account(true, "user_ben")));
        const auto before = requests().size();
        CHECK(shown->value()["loaded"] == Json(false));
        CHECK(shown->value()["version"] == Json(0));
        CHECK(shown->value()["payload"]["masterGain"] == Json(0));
        CHECK(hidden->value()["payload"].isNull());
        asked("/api/user/audio-preferences/").answer(200, preferences(json(R"({"schemaVersion": 1, "masterGain": -2})"), 1));
        CHECK(shown->value()["payload"]["masterGain"] == Json(-2));
        // Nobody sees the other one, so it is not read.
        CHECK(requests().size() == before);
        CHECK(requests().back() == "GET /api/user/audio-preferences/");
    }
    SUBCASE("or signs out")
    {
        call("session.logout");
        CHECK(shown->value()["loaded"] == Json(false));
        CHECK(shown->value()["loading"] == Json(false));
        CHECK(shown->value()["payload"]["masterGain"] == Json(0));
    }
}

TEST_CASE_FIXTURE(Fixture, "keyed settings are saved and reset one by one")
{
    CHECK(sentBy("settings.save", json(R"({"key": "video.autoplay_next_episode", "value": false})")) == "PUT /api/user/settings/video.autoplay_next_episode");
    CHECK(latest().json() == json(R"({"value": false})"));
    CHECK(answered(200, json(R"({"data": {"key": "video.autoplay_next_episode", "value": false, "choice": false}})"))["choice"] == Json(false));
    CHECK(sentBy("settings.save", json(R"({"key": "video.subtitle_language", "value": " "})")).empty());
    CHECK(last->outcomes.back().error().message == "Use a language tag such as en or en-GB.");
    CHECK(sentBy("settings.save", Json::object({{"key", "video.subtitle_language"}, {"value", std::string(64, 'a')}})).empty());
    CHECK(sentBy("settings.save", json(R"({"key": "video.subtitle_language", "value": " en-GB "})")) == "PUT /api/user/settings/video.subtitle_language");
    CHECK(latest().json() == json(R"({"value": "en-GB"})"));
    CHECK(sentBy("settings.reset", json(R"({"key": "language"})")) == "DELETE /api/user/settings/language");
    CHECK(latest().request.body.empty());
    latest().answer(500);
    CHECK(last->failure() == ": Unable to reset this setting.");
}

TEST_CASE_FIXTURE(Fixture, "a change of the account is checked, confirmed and read again")
{
    CHECK(sentBy("account.rename", json(R"({"name": "  "})")).empty());
    CHECK(last->failure() == "name_missing: Enter your name.");
    CHECK(sentBy("account.rename", json(R"({"name": " Anna B "})")) == "PUT /api/auth/me");
    CHECK(latest().json() == json(R"({"name": "Anna B"})"));
    CHECK(answered(200, json(R"({"data": {"name": "Anna B"}})")) == json(R"({"message": "Profile updated."})"));
    CHECK(requests().back() == "GET /api/auth/me");
    latest().answer(200, Json::object({{"data", account(true)}}));

    CHECK(sentBy("account.changePassword", json(R"({"newPassword": "12345678", "repeatedPassword": "1234567x", "currentPassword": "secret"})")).empty());
    CHECK(sentBy("account.changePassword", json(R"({"newPassword": "12345678", "repeatedPassword": "12345678", "currentPassword": "secret"})"))
          == "PUT /api/auth/me/password");
    CHECK(latest().json() == json(R"({"newPassword": "12345678", "currentPassword": "secret"})"));
    CHECK(answered(200, json(R"({"data": {"message": "Password changed."}})")) == json(R"({"message": "Password changed."})"));
    CHECK(requests().back() == "GET /api/auth/me");
    latest().answer(200, Json::object({{"data", account(true)}}));

    CHECK(sentBy("account.changeEmail", json(R"({"email": "ben@baander.app", "currentPassword": "secret"})")) == "PUT /api/auth/me/email");
    CHECK(answered(202, Json()) == json(R"({"message": "Check the new address for a link to confirm the change."})"));
}

TEST_CASE_FIXTURE(Fixture, "two-factor sign-in goes on with the first code of the app, and off with the password and a code")
{
    CHECK(sentBy("account.startTotpSetup", json(R"({"currentPassword": "secret"})")) == "POST /api/auth/totp/setup");
    CHECK(latest().json() == json(R"({"currentPassword": "secret"})"));
    const Json setup = answered(200, json(R"({"data": {"secret": "JBSWY3DP", "provisioningUri": "otpauth://totp/B:a?secret=JBSWY3DP"}})"));
    CHECK(setup["key"] == Json("JBSW Y3DP"));
    CHECK(setup["qr"].size() > 0);

    CHECK(sentBy("account.enableTotp", json(R"({"code": "12"})")).empty());
    CHECK(last->failure().starts_with("code_incomplete: "));
    CHECK(sentBy("account.enableTotp", json(R"({"code": "123 456"})")) == "POST /api/auth/totp/enable");
    CHECK(latest().json() == json(R"({"code": "123456"})"));
    CHECK(answered(200, json(R"({"data": {"message": "On."}})")) == json(R"({"message": "On."})"));
    CHECK(requests().back() == "GET /api/auth/me");
    latest().answer(200, Json::object({{"data", account(true).set("totpEnabled", true)}}));

    CHECK(sentBy("account.disableTotp", json(R"({"currentPassword": "secret"})")).empty());
    CHECK(last->failure().starts_with("second_factor_missing: "));
    CHECK(sentBy("account.disableTotp", json(R"({"currentPassword": "secret", "totpCode": "654321"})")) == "POST /api/auth/totp/disable");
    CHECK(latest().json() == json(R"({"currentPassword": "secret", "totpCode": "654321"})"));
    CHECK(answered(200, json(R"({"data": {}})")) == json(R"({"message": "Two-factor sign-in is off."})"));
    CHECK(requests().back() == "GET /api/auth/me");
}

TEST_CASE_FIXTURE(Fixture, "a new app key comes with all that a music app asks for")
{
    CHECK(sentBy("account.createAppKey", json(R"({"name": " ", "currentPassword": "secret"})")).empty());
    CHECK(last->failure() == "name_missing: Enter the name of the app or device.");
    CHECK(sentBy("account.createAppKey", json(R"({"name": "Phone"})")).empty());
    CHECK(last->failure() == "password_missing: Enter your current password.");

    CHECK(sentBy("account.createAppKey", json(R"({"name": " Phone ", "currentPassword": "secret"})")) == "POST /api/user/app-keys");
    CHECK(latest().json() == json(R"({"name": "Phone", "currentPassword": "secret"})"));
    const Json &made = answered(201, json(R"({"data": {"publicId": "k1", "name": "Phone", "key": "x7k2m-9qwer", "createdAt": "2026-12-25T09:00:00Z"}})"));
    CHECK(made["key"] == Json("x7k2m-9qwer"));
    CHECK(made["server"] == Json("https://music.baander.app"));
    CHECK(made["user"] == Json("anna@baander.app"));

    CHECK(sentBy("account.revokeAppKey", json(R"({"publicId": "k1"})")) == "DELETE /api/user/app-keys/k1");
}

TEST_CASE_FIXTURE(Fixture, "a password is in no state, no file and no line of the log once the call has ended")
{
    const auto session = watch("session");
    sentBy("account.changePassword", json(R"({"newPassword": "correct horse", "repeatedPassword": "correct horse", "currentPassword": "battery staple"})"));
    answered(200, json(R"({"data": {"message": "Password changed."}})"));
    asked("/api/auth/me").answer(200, Json::object({{"data", account(true)}}));
    clock.settle();
    sentBy("devices.createPairingCode", Json::object());
    CHECK(answered(200, json(R"({"data": {"code": "ABCD-EFGH", "expiresAt": "2026-12-23T12:00:00Z"}})"))["code"] == Json("ABCD-EFGH"));
    clock.settle();
    sentBy("account.startTotpSetup", json(R"({"currentPassword": "battery staple"})"));
    answered(200, json(R"({"data": {"secret": "JBSWY3DPEHPK3PXP", "provisioningUri": "otpauth://totp/B:a?secret=JBSWY3DPEHPK3PXP"}})"));
    clock.settle();
    const auto appKeys = watch("account.appKeys");
    asked("/api/user/app-keys").answer(200, json(R"({"data": []})"));
    sentBy("account.createAppKey", json(R"({"name": "Phone", "currentPassword": "battery staple"})"));
    answered(201, json(R"({"data": {"publicId": "k1", "name": "Phone", "key": "x7k2m-9qwer", "createdAt": "2026-12-25T09:00:00Z"}})"));
    clock.settle();

    std::string kept = session->value().dump() + appKeys->value().dump();
    for (const auto &[name, bytes] : storage.entries) kept += bytes;
    for (const std::string &line : log.lines) kept += line;
    for (const char *secret : {"correct horse", "battery staple", "ABCD-EFGH", "JBSWY3DP", "JBSW Y3DP", "x7k2m-9qwer"}) CHECK(kept.find(secret) == std::string::npos);
}

TEST_CASE("the last passkey of an account without a password stays")
{
    Fixture f;
    f.signIn(Fixture::account(false));
    const auto passkeys = f.watch("account.passkeys");
    f.asked("/api/auth/passkey").answer(200, json(R"({"data": [{"publicId": "p1", "name": "Laptop"}, {"publicId": "p2", "name": "Phone"}]})"));
    CHECK(passkeys->value()["value"]["onlyWayIn"] == Json(false));
    f.call("session");
    (*passkeys->commands)(WatchCommand::Refresh);
    f.asked("/api/auth/passkey").answer(200, json(R"({"data": [{"publicId": "p1", "name": "Laptop"}]})"));
    CHECK(passkeys->value()["value"]["onlyWayIn"] == Json(true));

    CHECK(f.sentBy("account.deletePasskey", json(R"({"publicId": "p1", "currentPassword": "secret"})")).empty());
    CHECK(f.last->failure().starts_with("passkey_confirmation_unavailable: "));

    // A password is another way in, and the list says so without being read again.
    const auto refresh = f.call("session.refresh");
    f.asked("/api/auth/me").answer(200, Json::object({{"data", Fixture::account(true)}}));
    CHECK(passkeys->value()["value"]["onlyWayIn"] == Json(false));
    CHECK(f.sentBy("account.deletePasskey", json(R"({"publicId": "p1", "currentPassword": "secret"})")) == "DELETE /api/auth/passkey/p1");
    CHECK(f.latest().json() == json(R"({"currentPassword": "secret"})"));
}

TEST_CASE_FIXTURE(Fixture, "this device is known by its public ID once the list has it")
{
    CHECK(sentBy("devices.register", json(R"({"deviceId": "installation-1", "name": "Bånder on Linux"})")) == "POST /api/devices");
    latest().answer(200, json(R"({"data": {"message": "Device registered."}})"));
    CHECK(requests().back() == "GET /api/devices");
    SUBCASE("")
    {
        const Json &value = answered(200, json(R"({"data": [{"publicId": "d1", "deviceId": "other"}, {"publicId": "d2", "deviceId": "installation-1"}]})"));
        CHECK(value["device"]["publicId"] == Json("d2"));
        CHECK(value["devices"].size() == 2);
    }
    SUBCASE("and not without it")
    {
        latest().answer(200, json(R"({"data": []})"));
        CHECK(last->failure() == ": This computer could not be added to your devices.");
    }
}

TEST_CASE_FIXTURE(Fixture, "a sidebar has sections whatever the server says")
{
    const auto sidebar = watch("sidebar.sections", json(R"({"mediaType": "movies"})"));
    CHECK(sidebar->value()["value"]["sections"] == defaultSidebar("movies"));
    asked("/api/user/sidebar-config/movies").answer(403, json(R"({"error": {"message": "Forbidden", "code": "FORBIDDEN"}})"));
    CHECK(sidebar->value()["value"]["sections"] == defaultSidebar("movies"));
    CHECK(sidebar->value()["failure"]["message"] == Json("Sidebar access unavailable"));
    (*sidebar->commands)(WatchCommand::Retry);
    asked("/api/user/sidebar-config/movies").answer(200, json(R"({"data": {"sections": [{"id": "mine", "items": []}]}})"));
    CHECK(sidebar->value()["value"]["sections"].at(0)["id"] == Json("mine"));

    CHECK(sentBy("sidebar.reset", json(R"({"mediaType": "movies"})")) == "DELETE /api/user/sidebar-config/movies");
    CHECK(answered(204, Json())["sections"] == defaultSidebar("movies"));
    sentBy("sidebar.save", json(R"({"mediaType": "movies", "sections": []})"));
    latest().answer(404, json(R"({"error": {"message": "Not found"}})"));
    CHECK(last->outcomes.back().error().message == "Sidebar access unavailable");
}

TEST_CASE_FIXTURE(Fixture, "the curve of the editor is what the filters do to the sound")
{
    AudioPreferences settings;
    settings.equalizerMode = EqualizerMode::Parametric;
    settings.preampDb = -2;
    settings.filters = {{.frequency = 1000, .gain = 6, .q = 1.4}, {.shape = FilterShape::HighShelf, .frequency = 4000, .gain = -3, .q = 0.7}};
    const Json curve = call("equalizer.curve", Json::object({{"settings", settings.toPayload()}, {"frequencies", Json::array({100, 1000, 12'000})}, {"sampleRate", 48'000}}))->value();
    REQUIRE(curve.size() == 3);

    // The filters of the chain that plays the music.
    double played = 0;
    for (const SoundStage &stage : soundStages(settings, std::nullopt, 48'000, 100)) {
        if (const auto *gain = std::get_if<Gain>(&stage)) played += 20 * std::log10(gain->factor);
        if (const auto *filter = std::get_if<Biquad>(&stage)) played += gainAt(*filter, 1000, 48'000);
    }
    CHECK(curve.at(1).number() == doctest::Approx(played).epsilon(1e-9));
    CHECK(curve.at(1).number() == doctest::Approx(3.9).epsilon(0.05));
}

TEST_CASE_FIXTURE(Fixture, "the equalizer saves what the server takes")
{
    const auto audio = watch("settings.audio");
    asked("/api/user/audio-preferences/").answer(204);
    CHECK(audio->value()["empty"] == Json(true));
    CHECK(audio->value()["payload"] == AudioPreferences().toPayload());

    const Json changed = call("equalizer.change", Json::object({{"settings", audio->value()["payload"]}, {"change", json(R"({"masterGain": 20})")}}))->value();
    CHECK(changed["changed"] == Json(true));
    CHECK(changed["settings"]["masterGain"] == Json(12));
    CHECK(sentBy("equalizer.save", Json::object({{"settings", Json(changed["settings"]).set("masterGain", 20)}})).empty());
    CHECK(last->failure() == "settings_invalid: Master gain must be between -12 and 12 dB.");
    CHECK(sentBy("equalizer.save", Json::object({{"settings", changed["settings"]}})) == "PUT /api/user/audio-preferences/");
    latest().answer(409, newerVersion(4));
    CHECK(audio->value()["conflict"] == Json(4));
    // What was edited since is saved over the other device's version.
    const Json later = Json(changed["settings"]).set("masterGain", -1);
    sentBy("equalizer.save", Json::object({{"settings", later}, {"overwrite", true}}));
    CHECK(latest().json() == Json::object({{"payload", later}, {"version", 4}}));
}

TEST_CASE_FIXTURE(Fixture, "profiles are created, saved and applied to this device only")
{
    const Json settings = AudioPreferences().toPayload();
    CHECK(sentBy("equalizer.createProfile", Json::object({{"name", " "}, {"settings", settings}})).empty());
    CHECK(sentBy("equalizer.createProfile", Json::object({{"name", " Car "}, {"icon", "boat"}, {"settings", settings}})) == "POST /api/user/eq-profiles/");
    CHECK(latest().json() == Json::object({{"name", "Car"}, {"icon", "custom"}, {"payload", settings}}));

    CHECK(sentBy("equalizer.saveProfile", Json::object({{"publicId", "p1"}, {"baselineRevision", 2}, {"settings", settings}})) == "PUT /api/user/eq-profiles/p1");
    CHECK(latest().json() == Json::object({{"payload", settings}, {"baselineRevision", 2}}));
    CHECK(answered(200, json(R"({"data": {"publicId": "p1", "name": "Car", "version": 4, "superseded": true}})"))["message"]
          == Json("Saved as revision 4; another change had updated this profile."));

    const auto audio = watch("settings.audio");
    asked("/api/user/audio-preferences/").answer(200, preferences(json(R"({"schemaVersion": 1, "masterGain": 4, "stereoWidth": 1.5})"), 3));
    const auto activate = [&](const char *payload) {
        CHECK(sentBy("equalizer.activateProfile", Json::object({{"profile", Json::object({{"publicId", "p1"}, {"name", "Car"}, {"payload", json(payload)}})}}))
              == "POST /api/user/eq-profiles/p1/activate");
        CHECK(latest().json() == Json::object());
        return answered(200, json(R"({"data": {"activeProfileId": "p1"}})"));
    };
    const Json older = activate(R"({"masterGain": 1})");
    CHECK(older["settings"]["masterGain"] == Json(1));
    CHECK(older["settings"]["stereoWidth"] == Json(1.5));
    CHECK(older["message"] == Json("Activated \"Car\" and applied it to local playback. Account preferences were not changed."));
    const Json unknown = activate(R"({"schemaVersion": 9})");
    CHECK(unknown["settings"].isNull());
    CHECK(unknown["message"] == Json("This profile contains settings this version cannot apply. You can still export it."));
}

TEST_CASE_FIXTURE(Fixture, "a profile file becomes a profile, and a profile a file")
{
    const Json unreadable = Json::object({{"text", "Preamp: -3 dB\nReverb: ON"}, {"name", "Desk"}});
    CHECK(sentBy("equalizer.importProfile", unreadable).empty());
    CHECK(last->failure().starts_with("profile_invalid: Line 2: "));
    CHECK(sentBy("equalizer.importProfile", json(R"({"text": "Preamp: -3 dB", "name": "Desk"})")) == "POST /api/user/eq-profiles/");
    CHECK(latest().json()["name"] == Json("Desk"));
    CHECK(latest().json()["payload"]["preampDb"] == Json(-3));

    const Json exported = call("equalizer.exportProfile", json(R"({"profile": {"name": "Desk / evening", "icon": "tv", "payload": {"masterGain": 3}}, "format": "baander"})"))->value();
    CHECK(exported["fileName"] == Json("Desk _ evening.json"));
    sentBy("equalizer.importProfile", Json::object({{"text", exported["text"]}, {"name", ""}}));
    CHECK(latest().json() == json(R"({"name": "Desk / evening", "icon": "tv", "archivedLegacyPayload": {"masterGain": 3}})"));
    CHECK(call("equalizer.exportProfile", json(R"({"profile": {"name": "Desk", "payload": []}, "format": "apo"})"))->failure().starts_with("profile_invalid: Text export "));
}

TEST_CASE_FIXTURE(Fixture, "an output gets a profile when both are named")
{
    Json output = json(R"({"devicePublicId": "", "outputKey": " ", "label": "", "profilePublicId": ""})");
    const auto refusal = [&] {
        CHECK(sentBy("equalizer.checkOutput", output).empty());
        const std::string checked = last->outcomes.back().error().message;
        CHECK(sentBy("equalizer.assignOutput", output).empty());
        CHECK(last->outcomes.back().error().message == checked);
        return checked;
    };
    CHECK(refusal() == "Choose a registered device before assigning an output.");
    output.set("devicePublicId", "d1");
    CHECK(refusal() == "Output key must contain 1–255 characters.");
    output.set("outputKey", " pipewire/usb ");
    CHECK(refusal() == "Output name must contain 1–255 characters.");
    output.set("label", "Headphones");
    CHECK(refusal() == "Choose a profile before assigning an output.");
    output.set("profilePublicId", "p1");
    CHECK(sentBy("equalizer.checkOutput", output).empty());
    CHECK(last->outcomes.back().has_value());
    CHECK(sentBy("equalizer.assignOutput", output) == "POST /api/user/eq-output-assignments/");
    CHECK(latest().json()["outputKey"] == Json("pipewire/usb"));
    output.remove("devicePublicId");
    CHECK(sentBy("equalizer.changeOutput", output.set("publicId", "a1")) == "PUT /api/user/eq-output-assignments/a1");
}
