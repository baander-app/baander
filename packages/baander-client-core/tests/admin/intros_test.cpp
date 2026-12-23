#include "baander/client/admin/intros.h"

#include "support/print.h"

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

Json described(const char *text)
{
    Json intro = json(text);
    describeIntro(intro);
    return intro;
}

} // namespace

TEST_CASE("an intro says where it is and who found it")
{
    const auto status = [](const char *intro) { return described(intro)["statusText"].string(); };
    CHECK(status(R"({"startSeconds": 10, "endSeconds": 40.5, "source": "chapter"})") == "10–40.5 seconds · Chapter");
    CHECK(status(R"({"startSeconds": 0, "endSeconds": 5, "source": "fingerprint"})") == "0–5 seconds · Audio match");
    CHECK(status(R"({"startSeconds": 1, "endSeconds": 5, "source": "manual"})") == "1–5 seconds · Manual correction");
    CHECK(status(R"({"startSeconds": null, "endSeconds": null})") == "No verified intro yet");
    CHECK(status(R"({"noIntro": true, "startSeconds": 1, "endSeconds": 5})") == "No intro — manual decision");

    const Json intro = described(R"({"episodeId": "e1", "placementId": "p1", "episodeNumber": 1, "episodeTitle": "Pilot"})");
    CHECK(intro["key"] == Json("e1:p1"));
    CHECK(intro["title"] == Json("Episode 1: Pilot"));
    CHECK(described(R"({"episodeNumber": null})")["title"] == Json("Episode ?: "));

    Json settings = json(R"({"enabled": true, "seasons": [{"seasonId": "s1", "seriesTitle": "The Show", "seasonNumber": 2}]})");
    describeIntroSettings(settings);
    CHECK(settings["seasons"].at(0)["label"] == Json("The Show · Season 2"));
}

TEST_CASE("a corrected intro ends after it starts")
{
    const auto correction = [](const char *start, const char *end) { return introCorrection(Json::object({{"startSeconds", start}, {"endSeconds", end}})); };
    CHECK(correction("2", " 8.5 ") == json(R"({"noIntro": false, "startSeconds": 2, "endSeconds": 8.5})"));
    CHECK(correction("00", "8") == json(R"({"noIntro": false, "startSeconds": 0, "endSeconds": 8})"));
    CHECK(introCorrection(json(R"({"noIntro": true, "startSeconds": "x", "endSeconds": ""})")) == json(R"({"noIntro": true})"));
    CHECK(introCorrection(json(R"({"startSeconds": 1, "endSeconds": 2})")).has_value());
    for (const auto &[start, end] : {std::pair("15", ""), std::pair("", "15"), std::pair("15", "15"), std::pair("-1", "15"), std::pair("1", "x")}) {
        CHECK(correction(start, end).error().message == "Enter an end after the start, or mark this edition as having no intro.");
    }
}
