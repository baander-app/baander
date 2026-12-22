#include "baander/client/media/audio_outputs.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

const AudioOutput kSpeakers{.name = "pipewire/pci-speakers", .label = "Speakers"};
const AudioOutput kHeadphones{.name = "pipewire/usb-headphones", .label = "Headphones"};

Json gain(int value)
{
    return Json::object({{"schemaVersion", 1}, {"masterGain", value}});
}

Json assignment(const char *device, const AudioOutput &output, const char *profile)
{
    return Json::object({{"devicePublicId", device}, {"outputKey", output.name}, {"profilePublicId", profile}});
}

/** This installation is the account's device `desk`, where the headphones have a profile. */
struct Fixture
{
    Fixture()
    {
        api->setServer(*Url::parse("https://music.baander.app"));
        api->setKey(std::make_shared<test::FakeKey>());
        api->setTokens({.accessToken = "access", .refreshToken = "refresh", .expiresAt = clock.loop.wallNow() + 24h, .scope = {}});
        settings.setSaved(gain(-1), 1);
        outputs->setApiClient(api.get());
        outputs->setDeviceId("this-installation");
        outputs->setAvailable({kSpeakers, kHeadphones});
        scope.connect(outputs->selectedChanged, [this] { ++changes; });
        scope.connect(outputs->lost, [this](const std::string &label) { heard += "lost " + label + ". "; });
        scope.connect(outputs->returned, [this](const std::string &label) { heard += "returned " + label + ". "; });
    }

    /** Answers the three requests of a refresh. */
    void answerAll()
    {
        const auto answer = [this](const char *path, const Json &data) {
            clock.settle();
            CHECK(http.last().target() == std::string("https://music.baander.app") + path);
            http.last().answer(200, Json::object({{"data", data}}));
            clock.settle();
        };
        answer("/api/devices", Json::array({Json::object({{"publicId", "tv"}, {"deviceId", "another"}}),
                                            Json::object({{"publicId", "desk"}, {"deviceId", "this-installation"}})}));
        answer("/api/user/eq-output-assignments/",
               Json::object({{"assignments", Json::array({assignment("tv", kSpeakers, "profile-tv"),
                                                          assignment("desk", kHeadphones, "profile-desk"),
                                                          assignment("desk", kSpeakers, "profile-deleted")})}}));
        answer("/api/user/eq-profiles/",
               Json::object({{"profiles", Json::array({Json::object({{"publicId", "profile-tv"}, {"payload", gain(5)}}),
                                                       Json::object({{"publicId", "profile-desk"}, {"payload", gain(profileGain)}})})}}));
    }

    void useHeadphones()
    {
        outputs->select(kHeadphones.name);
        answerAll();
    }

    int profileGain = 2;
    test::ManualLoop clock;
    test::FakeHttp http;
    std::unique_ptr<ApiClient> api = std::make_unique<ApiClient>(clock.loop, http);
    AudioSettings settings;
    std::unique_ptr<AudioOutputs> outputs = std::make_unique<AudioOutputs>(settings);
    int changes = 0;
    std::string heard;
    Scope scope;
};

} // namespace

TEST_CASE("the system default is chosen at first, and nothing is asked for it")
{
    Fixture f;
    f.outputs->refresh();
    f.clock.settle();
    CHECK(f.http.count() == 0);
    CHECK(f.outputs->output().empty());
    CHECK(f.outputs->isConnected());
    CHECK(f.outputs->state() == Json::object());
}

TEST_CASE("a chosen output plays with the profile assigned to it on this device")
{
    Fixture f;
    f.useHeadphones();
    CHECK(f.outputs->output() == kHeadphones.name);
    CHECK(f.settings.profileId() == "profile-desk");
    CHECK(f.settings.audible() == gain(2));

    f.outputs->select(kSpeakers.name);
    CHECK(f.settings.profileId().empty());
    f.outputs->select("pipewire/unknown");
    CHECK(f.outputs->selected() == kSpeakers);
    f.outputs->select("");
    CHECK(f.outputs->selected() == AudioOutput());
    CHECK(f.changes == 3);
}

TEST_CASE("the default plays while the chosen output is missing")
{
    Fixture f;
    f.useHeadphones();
    f.outputs->setAvailable({kSpeakers});
    CHECK(f.outputs->output().empty());
    CHECK_FALSE(f.outputs->isConnected());
    CHECK(f.outputs->selected() == kHeadphones);
    CHECK(f.settings.audible() == gain(-1));
    f.outputs->setAvailable({});
    f.outputs->setAvailable({kSpeakers, kHeadphones});
    CHECK(f.outputs->output() == kHeadphones.name);
    CHECK(f.settings.audible() == gain(2));
    CHECK(f.heard == "lost Headphones. returned Headphones. ");
    CHECK(f.changes == 3);
}

TEST_CASE("a profile chosen by hand stays until the output changes")
{
    Fixture f;
    f.useHeadphones();
    f.settings.useProfile("profile-tv", gain(5));
    f.outputs->refresh();
    f.answerAll();
    CHECK(f.settings.profileId() == "profile-tv");

    // A change of the assigned profile elsewhere arrives with the next refresh.
    f.settings.useProfile("profile-desk", gain(2));
    f.profileGain = 6;
    f.outputs->refresh();
    f.answerAll();
    CHECK(f.settings.audible() == gain(6));
}

TEST_CASE("the choice comes back for the next start")
{
    Fixture f;
    f.useHeadphones();
    const Json state = f.outputs->state();
    CHECK(state == Json::object({{"name", kHeadphones.name}, {"label", "Headphones"}}));
    f.outputs->restore(Json::object());
    CHECK(f.outputs->output().empty());
    CHECK(f.settings.profileId().empty());

    f.outputs->restore(state);
    CHECK(f.outputs->selected() == kHeadphones);
    CHECK_FALSE(f.outputs->isKnown());
    CHECK_FALSE(f.outputs->isConnected());
    f.outputs->setAvailable({kSpeakers, kHeadphones});
    CHECK(f.outputs->isKnown());
    CHECK(f.outputs->output() == kHeadphones.name);
    CHECK(f.settings.audible() == gain(2));
    // It never played there before, so nothing returned.
    CHECK(f.heard.empty());
}

TEST_CASE("a failed answer keeps the assignments, and another account forgets them")
{
    Fixture f;
    f.useHeadphones();
    f.outputs->refresh();
    f.clock.settle();
    f.http.last().answer(503);
    f.clock.settle();
    f.outputs->setAvailable({});
    f.outputs->setAvailable({kHeadphones});
    CHECK(f.settings.audible() == gain(2));

    f.outputs->refresh();
    f.clock.settle();
    f.outputs->setApiClient(nullptr);
    f.http.last().answer(200);
    f.clock.settle();
    const std::size_t asked = f.http.count();
    f.outputs->select(kHeadphones.name);
    f.clock.settle();
    CHECK(f.http.count() == asked);
    CHECK(f.settings.profileId().empty());
}

TEST_CASE("a listener may delete the outputs")
{
    Fixture f;
    f.scope.connect(f.outputs->selectedChanged, [&f] { f.outputs.reset(); });
    SUBCASE("while one is chosen") { f.outputs->select(kHeadphones.name); }
    SUBCASE("while one is restored") { f.outputs->restore(Json::object({{"name", "x"}, {"label", "X"}})); }
    CHECK(f.outputs == nullptr);
}
