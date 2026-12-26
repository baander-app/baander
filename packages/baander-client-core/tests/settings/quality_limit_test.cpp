#include "baander/client/settings/quality_limit.h"

#include "support/fake_storage.h"
#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

constexpr const char *kEntry = "quality-limit.json";

struct Fixture
{
    test::FakeStorage storage;
    test::FakeLog log;
};

Json chosen(bool on, int video, int music)
{
    return Json::object({{"on", on}, {"video", video}, {"music", music}});
}

} // namespace

TEST_CASE("a device begins with 720 lines and 160 kilobits, on a metered connection only")
{
    Fixture f;
    QualityLimit limit(f.storage, f.log);
    int changes = 0;
    const Connection watching = limit.changed.connect([&changes] { ++changes; });
    CHECK_FALSE(limit.video());
    CHECK_FALSE(limit.music());
    limit.setMetered(true);
    CHECK(limit.video() == 720);
    CHECK(limit.music() == 160);
    limit.setMetered(true);
    CHECK(changes == 1);
    limit.setMetered(false);
    CHECK_FALSE(limit.video());
    CHECK(changes == 2);
    CHECK(f.storage.writes == 0);
}

TEST_CASE("the choice is kept on the device, one value at a time")
{
    Fixture f;
    {
        QualityLimit limit(f.storage, f.log);
        limit.setMetered(true);
        CHECK(limit.choose(Json::object({{"video", 480}})));
        CHECK(limit.video() == 480);
        CHECK(limit.music() == 160);
        CHECK(limit.choose(Json::object({{"music", 256}, {"on", false}})));
        CHECK_FALSE(limit.video());
    }
    CHECK(*Json::parse(f.storage.entries.at(kEntry)) == chosen(false, 480, 256));
    QualityLimit later(f.storage, f.log);
    CHECK(later.chosen() == QualityLimit::Choice{.on = false, .video = 480, .music = 256});
}

TEST_CASE("a value that is no choice changes nothing")
{
    Fixture f;
    QualityLimit limit(f.storage, f.log);
    CHECK_FALSE(limit.choose(Json::object({{"video", 700}, {"on", false}})));
    CHECK_FALSE(limit.choose(Json::object({{"music", 320}})));
    CHECK(limit.chosen() == QualityLimit::Choice());
    CHECK(f.storage.entries.empty());

    // Neither does one that the storage has.
    f.storage.entries[kEntry] = R"({"on": false, "video": 1, "music": 96})";
    CHECK(QualityLimit(f.storage, f.log).chosen() == QualityLimit::Choice());
    f.storage.entries[kEntry] = "{";
    CHECK(QualityLimit(f.storage, f.log).chosen() == QualityLimit::Choice());
}

TEST_CASE("a choice that cannot be stored holds until the app ends, and the log says so")
{
    Fixture f;
    QualityLimit limit(f.storage, f.log);
    f.storage.writeFailure = "disk full";
    CHECK(limit.choose(Json::object({{"music", 96}})));
    CHECK(limit.chosen().music == 96);
    CHECK(f.log.lines == std::vector<std::string>{"The quality limit could not be saved: disk full"});
}

TEST_CASE("a screen reads the choice and what there is to choose")
{
    Fixture f;
    const Json value = toJson(QualityLimit(f.storage, f.log));
    CHECK(value["on"] == Json(true));
    CHECK(value["video"] == Json(720));
    CHECK(value["music"] == Json(160));
    CHECK(value["videoChoices"].at(2) == Json::object({{"value", 720}, {"label", "720p"}}));
    CHECK(value["musicChoices"].at(3) == Json::object({{"value", 160}, {"label", "160 kbps"}}));
}
