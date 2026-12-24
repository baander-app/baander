#include "baander/client/media/subtitle_assets.h"

#include "media/api_fixture.h"

#include <doctest/doctest.h>

#include <memory>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

const std::string kKey = "x0123456789abcdef0123456789abcdef";

Json grant(const std::string &format, const std::string &sourceRevision = "src-1")
{
    return Json::object({{"url", "/api/videos/video-1/subtitle-assets/file?sig=abc&exp=4102444800"}, {"revision", "rev-1"},
                         {"sourceRevision", sourceRevision}, {"format", format}, {"mimeType", format == "font" ? "font/ttf" : "text/plain"}});
}

struct Fixture : test::ApiFixture
{
    void load(SubtitleAssetRequest request)
    {
        answers.clear();
        loader->load(std::move(request), [this](const auto &assets) { answers.push_back(assets); }, [this] { ++slow; });
    }

    /** Signs the file and answers that a worker is still preparing it. */
    void pending()
    {
        http.last().answer(200, grant("vtt"));
        http.last().answer(503, test::refusal("Subtitle preparation is in progress.", Json::object({{"reason", "subtitle_preparation_pending"}})));
    }

    void bytes(int status, std::string body = {})
    {
        http.last().head(status);
        http.last().done({.error = HttpError::None, .detail = {}, .body = std::move(body)});
    }

    std::string code() const { return answers.size() == 1 && !answers[0] ? answers[0].error().code : "no failure"; }

    std::unique_ptr<SubtitleAssetLoader> loader = std::make_unique<SubtitleAssetLoader>(clock.loop, api);
    std::vector<std::expected<SubtitleAssets, Failure>> answers;
    int slow = 0;
};

} // namespace

TEST_CASE("a subtitle is signed for the member and read without credentials")
{
    Fixture f;
    f.load({.videoId = "video-1", .key = kKey, .party = "party-1"});
    CHECK(f.target(0) == "/api/videos/video-1/subtitle-assets/" + kKey + "/sign?party=party-1");
    CHECK(f.http.at(0).request.method == "POST");
    CHECK(f.http.at(0).header("Authorization") == "DPoP access");
    f.http.at(0).answer(200, grant("vtt"));
    REQUIRE(f.http.count() == 2);
    CHECK(f.target(1) == "/api/videos/video-1/subtitle-assets/file?sig=abc&exp=4102444800");
    CHECK(f.http.at(1).header("Authorization").empty());
    CHECK(f.http.at(1).header("DPoP").empty());
    f.bytes(200, "WEBVTT\n");
    REQUIRE(f.answers.size() == 1);
    REQUIRE(f.answers[0]);
    CHECK(f.answers[0]->bytes == "WEBVTT\n");
    CHECK(f.answers[0]->format == "vtt");
    CHECK(f.answers[0]->revision == "rev-1");
    CHECK(f.answers[0]->sourceRevision == "src-1");
    CHECK(f.answers[0]->fonts.empty());
}

TEST_CASE("an ass subtitle comes with its fonts, one after the other")
{
    Fixture f;
    f.load({.videoId = "video-1", .key = kKey, .party = {}, .revision = {}, .fontKeys = {"f2", "f5"}});
    f.http.last().answer(200, grant("ass"));
    f.bytes(200, "[Script Info]");
    REQUIRE(f.http.count() == 3);
    CHECK(f.target(2) == "/api/videos/video-1/subtitle-assets/f2/sign");
    f.http.last().answer(200, grant("font"));
    f.bytes(200, "TWO");
    CHECK(f.target(4) == "/api/videos/video-1/subtitle-assets/f5/sign");
    f.http.last().answer(200, grant("font"));
    CHECK(f.answers.empty());
    f.bytes(200, "FIVE");
    REQUIRE(f.answers.size() == 1);
    CHECK(f.answers[0]->fonts == std::vector<SubtitleFont>{{.key = "f2", .bytes = "TWO", .mimeType = "font/ttf"}, {.key = "f5", .bytes = "FIVE", .mimeType = "font/ttf"}});
}

TEST_CASE("a vtt subtitle reads no fonts")
{
    Fixture f;
    f.load({.videoId = "video-1", .key = kKey, .party = {}, .revision = {}, .fontKeys = {"f2"}});
    f.http.last().answer(200, grant("vtt"));
    f.bytes(200, "WEBVTT\n");
    CHECK(f.http.count() == 2);
    CHECK(f.answers.size() == 1);
}

TEST_CASE("a file that a worker prepares is asked for until it is there, less often after a while")
{
    Fixture f;
    f.load({.videoId = "video-1", .key = kKey});
    for (int second = 1; second <= 30; ++second) {
        f.pending();
        CHECK(f.slow == (second < 3 ? 0 : 1));
        f.clock.advance(1s);
    }
    REQUIRE(f.http.count() == 61);
    for (std::size_t wait = 1; wait <= 120; ++wait) {
        f.pending();
        f.clock.advance(4s);
        CHECK(f.http.count() == 60 + wait * 2);
        f.clock.advance(1s);
    }
    CHECK(f.answers.empty());
    CHECK(f.slow == 1);

    f.http.last().answer(200, grant("vtt"));
    f.bytes(200, "WEBVTT");
    REQUIRE(f.answers.size() == 1);
    REQUIRE(f.answers[0]);
    CHECK(f.answers[0]->bytes == "WEBVTT");
}

TEST_CASE("the time a worker takes leaves the attempts for other failures")
{
    Fixture f;
    f.loader->setRetryPolicy(2, 1s);
    f.load({.videoId = "video-1", .key = kKey});
    for (int second = 0; second < 2; ++second) {
        f.pending();
        f.clock.advance(1s);
    }
    f.http.last().answer(200, grant("vtt"));
    f.bytes(503, "{}");
    CHECK(f.answers.empty());
    f.clock.advance(1s);
    f.http.last().answer(200, grant("vtt"));
    f.bytes(503, "{}");
    CHECK(f.code() == "subtitle_timeout");
}

TEST_CASE("a file that the server cannot give is signed and read again until the attempts are used up")
{
    Fixture f;
    f.loader->setRetryPolicy(3, 5s);
    f.load({.videoId = "video-1", .key = kKey});
    for (std::size_t attempt = 1; attempt <= 3; ++attempt) {
        REQUIRE(f.http.count() == attempt * 2 - 1);
        f.http.last().answer(200, grant("vtt"));
        f.bytes(503, "{}");
        if (attempt == 3) break;
        CHECK(f.answers.empty());
        f.clock.advance(4s);
        CHECK(f.http.count() == attempt * 2);
        f.clock.advance(1s);
    }
    CHECK(f.code() == "subtitle_timeout");
    CHECK(f.answers[0].error().message == "Subtitle preparation timed out. Select the track to retry.");
    f.clock.advance(1min);
    CHECK(f.http.count() == 6);
}

TEST_CASE("each file has its own attempts")
{
    Fixture f;
    f.loader->setRetryPolicy(2, 1s);
    f.load({.videoId = "video-1", .key = kKey, .party = {}, .revision = {}, .fontKeys = {"f2"}});
    f.http.last().answer(200, grant("ass"));
    f.bytes(503);
    f.clock.advance(1s);
    f.http.last().answer(200, grant("ass"));
    f.bytes(200, "[Script Info]");
    f.http.last().answer(200, grant("font"));
    f.bytes(503);
    CHECK(f.answers.empty());
    f.clock.advance(1s);
    f.http.last().answer(200, grant("font"));
    f.bytes(200, "TWO");
    REQUIRE(f.answers.size() == 1);
    CHECK(f.answers[0].has_value());
}

TEST_CASE("another revision than the listed one is a changed subtitle")
{
    Fixture f;
    const SubtitleAssetRequest listed{.videoId = "video-1", .key = kKey, .party = {}, .revision = "rev-1"};
    f.load({.videoId = "video-1", .key = kKey, .party = {}, .revision = "rev-old"});
    f.http.last().answer(200, grant("vtt"));
    CHECK(f.code() == kSubtitleChanged);
    CHECK(f.answers[0].error().message == "The selected subtitle source changed. Select the track again.");
    CHECK(f.http.count() == 1);

    f.load(listed);
    f.http.last().answer(404, test::refusal("Subtitle asset is unavailable."));
    CHECK(f.code() == kSubtitleChanged);

    for (const int status : {403, 404, 409, 410}) {
        f.load(listed);
        f.http.last().answer(200, grant("vtt"));
        f.bytes(status);
        CHECK(f.code() == kSubtitleChanged);
    }
}

TEST_CASE("a font of another source, or a key that names none, is a changed subtitle")
{
    Fixture f;
    f.load({.videoId = "video-1", .key = kKey, .party = {}, .revision = {}, .fontKeys = {"f2"}});
    f.http.last().answer(200, grant("ass"));
    f.bytes(200, "[Script Info]");
    f.http.last().answer(200, grant("font", "src-2"));
    CHECK(f.code() == kSubtitleChanged);

    f.load({.videoId = "video-1", .key = kKey, .party = {}, .revision = {}, .fontKeys = {"../f2"}});
    f.http.last().answer(200, grant("ass"));
    const std::size_t count = f.http.count();
    f.bytes(200, "[Script Info]");
    CHECK(f.code() == kSubtitleChanged);
    CHECK(f.http.count() == count);
}

TEST_CASE("a subtitle that is gone, refused or unreadable has its own sentence")
{
    Fixture f;
    f.load({.videoId = "video-1", .key = kKey});
    f.http.last().answer(404, test::refusal("Subtitle asset is unavailable."));
    CHECK(f.code() == "subtitle_unavailable");
    CHECK(f.answers[0].error().message == "The selected subtitle is unavailable. Select another track.");

    f.load({.videoId = "video-1", .key = kKey});
    f.http.last().answer(200, grant("vtt"));
    f.bytes(500, "fail");
    CHECK(f.code() == "subtitle_failed");
    CHECK(f.answers[0].error().message == "Subtitle preparation failed. Select the track to retry.");
    CHECK(f.answers[0].error().status == 500);

    for (const Json &answer : {grant("unknown"), grant("font"), grant("vtt").set("url", " "), grant("vtt").set("revision", nullptr), Json()}) {
        f.load({.videoId = "video-1", .key = kKey});
        f.http.last().answer(200, answer);
        CHECK(f.code() == "subtitle_failed");
    }
}

TEST_CASE("a cancelled load is silent, and a new one ends the one before")
{
    Fixture f;
    f.load({.videoId = "video-1", .key = kKey});
    f.http.last().answer(200, grant("vtt"));
    f.bytes(503);
    f.loader->cancel();
    f.clock.advance(1min);
    CHECK(f.http.count() == 2);
    CHECK(f.answers.empty());

    f.load({.videoId = "video-1", .key = kKey});
    f.load({.videoId = "video-2", .key = kKey});
    f.http.at(2).answer(404, test::refusal("Subtitle asset is unavailable."));
    CHECK(f.answers.empty());
    f.http.at(3).answer(200, grant("vtt"));
    f.bytes(200, "WEBVTT\n");
    CHECK(f.answers.size() == 1);

    f.load({.videoId = "video-1", .key = kKey});
    f.loader.reset();
    f.http.last().answer(200, grant("vtt"));
    CHECK(f.answers.empty());
}
