#include "baander/client/media/audio_settings.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>

using namespace baander::client;

namespace {

Json gain(int value)
{
    return Json::object({{"schemaVersion", 1}, {"masterGain", value}});
}

struct Fixture
{
    AudioSettings settings;
    std::string heard;
    Scope scope;

    Fixture()
    {
        scope.connect(settings.savedChanged, [this] { heard += 's'; });
        scope.connect(settings.profileChanged, [this] { heard += 'p'; });
        scope.connect(settings.draftChanged, [this] { heard += 'd'; });
        scope.connect(settings.audibleChanged, [this] { heard += 'a'; });
    }

    std::string take() { return std::exchange(heard, {}); }
};

} // namespace

TEST_CASE("a layer of audio settings covers the ones below")
{
    Fixture f;
    CHECK(f.settings.audible() == Json::object());
    f.settings.setSaved(gain(-1), 4);
    CHECK(f.settings.audible() == gain(-1));
    CHECK(f.take() == "sa");
    f.settings.useProfile("desk", gain(2));
    CHECK(f.settings.audible() == gain(2));
    CHECK(f.take() == "pa");
    f.settings.setDraft(gain(5), 4, "desk");
    CHECK(f.settings.audible() == gain(5));
    CHECK(f.settings.draftVersion() == 4);
    CHECK(f.settings.draftProfileId() == "desk");
    CHECK(f.take() == "da");

    // The lower layers change without being heard.
    f.settings.setSaved(gain(9), 5);
    f.settings.useSaved();
    CHECK(f.settings.audible() == gain(5));
    CHECK(f.take() == "sp");
    f.settings.discardDraft();
    CHECK(f.settings.audible() == gain(9));
    CHECK(f.take() == "da");
}

TEST_CASE("a change that changes nothing is not told")
{
    Fixture f;
    f.settings.setSaved(gain(1), 4);
    f.settings.useProfile("desk", gain(2));
    f.settings.setDraft(gain(3), 4);
    f.take();
    f.settings.setSaved(gain(1), 4);
    f.settings.useProfile("desk", gain(2));
    f.settings.setDraft(Json::object(), 9);
    CHECK(f.settings.draftVersion() == 4);
    CHECK(f.take().empty());

    f.settings.useProfile("", gain(8));
    f.settings.useSaved();
    CHECK(f.settings.profileId().empty());
    CHECK(f.take() == "p");
}

TEST_CASE("the saved settings complete a profile that holds only some")
{
    AudioSettings settings;
    settings.setSaved(Json::object({{"schemaVersion", 1}, {"masterGain", 1}, {"preset", "FLAT"}}), 1);
    settings.useProfile("desk", Json::object({{"masterGain", 2}}));
    CHECK(settings.audible() == Json::object({{"schemaVersion", 1}, {"masterGain", 2}, {"preset", "FLAT"}}));
    settings.useProfile("desk", gain(2));
    CHECK(settings.audible() == gain(2));
}

TEST_CASE("another account starts without any settings")
{
    Fixture f;
    f.settings.setSaved(gain(1), 4);
    f.settings.useProfile("desk", gain(2));
    f.settings.setDraft(gain(3), 4, "desk");
    f.take();
    f.settings.reset();
    CHECK(f.take() == "dpsa");
    CHECK(f.settings.audible() == Json::object());
    CHECK(f.settings.savedVersion() == 0);
    CHECK(f.settings.draftVersion() == 0);
    CHECK(f.settings.draftProfileId().empty());
    f.settings.reset();
    CHECK(f.take().empty());
}

TEST_CASE("a listener may delete the settings")
{
    auto settings = std::make_unique<AudioSettings>();
    Scope scope;
    scope.connect(settings->savedChanged, [&settings] { settings.reset(); });
    settings->setSaved(gain(1), 1);
    CHECK(settings == nullptr);
}
