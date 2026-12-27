#include "baander/client/playback/encoded_session.h"

#include "baander/client/base/uuid.h"

#include "media/api_fixture.h"

#include <doctest/doctest.h>

#include <chrono>
#include <optional>
#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::ApiFixture
{
    Fixture()
    {
        Tokens tokens = api.tokens();
        tokens.expiresAt = clock.loop.wallNow() + 24h;
        api.setTokens(tokens);
        session.emplace(clock.loop, EncodedSession::Events{
            .ready = [this](const SignedStream &stream) { events.push_back("ready " + stream.renditionSet); },
            .preparing = [this](const std::string &stage) { events.push_back("preparing " + stage); },
            .expired = [this](const Failure &, bool proven) { events.push_back(proven ? "expired proven" : "expired"); },
            .failed = [this](const Failure &failure, bool outage) { events.push_back((outage ? "lost " : "failed ") + failure.message); reason = failure.reason; },
            .released = [this] { events.push_back("released"); },
        });
        session->setApiClient(&api);
    }

    void open(double position = 0, bool paused = false)
    {
        StreamSignRequest request{.videoId = "video-1", .requestId = "request-1"};
        request.position = position;
        request.paused = paused;
        session->open(request);
    }

    void start(double position = 0)
    {
        open(position);
        // The server answers to the end of an earlier session first.
        if (released()) http.last().answer(200);
        answerReady("set-1");
        events.clear();
    }

    void answerReady(const std::string &set)
    {
        http.last().answer(200, Json::object({
            {"url", "https://cdn.baander.app/master.m3u8?set=" + set}, {"sessionId", "session-1"}, {"jobIds", Json::Array{"job-1"}},
            {"ready", true}, {"status", "running"}, {"renditionSet", set}}));
    }

    void answerPreparing(const char *stage = nullptr)
    {
        Json answer = Json::object({{"url", nullptr}, {"sessionId", "session-1"}, {"jobIds", Json::Array{"job-1"}},
                                    {"ready", false}, {"status", "running"}});
        if (stage != nullptr) answer.set("preparationStage", stage);
        http.last().answer(200, answer);
    }

    void answerEnded(const char *why)
    {
        http.last().answer(410, Json::object({{"error", "The playback sessions have ended."}, {"reason", why}}));
    }

    /** Whether the last request says that the viewer did this at this position. */
    bool sent(const char *action, double position) const
    {
        const Json body = http.last().json();
        return target(http.count() - 1) == "/api/transcode/sessions/session-1/position"
            && body["action"].string() == action && body["position"].number() == position;
    }

    bool released() const { return http.last().request.method == "DELETE" && target(http.count() - 1) == "/api/transcode/sessions/session-1"; }
    bool signedAgain() const { return target(http.count() - 1) == "/api/stream/sign" && http.last().json()["refresh"].boolean(); }

    std::vector<std::string> events;
    std::string reason;
    std::optional<EncodedSession> session;
};

using Events = std::vector<std::string>;

} // namespace

TEST_CASE("a session is asked for again until its stream is ready")
{
    Fixture f;
    f.open(90);
    CHECK(f.http.last().json()["position"].number() == 90);
    f.answerPreparing("producing");
    CHECK(f.session->isRunning());

    f.clock.advance(499ms);
    CHECK(f.http.count() == 1);
    f.clock.advance(1ms);
    REQUIRE(f.http.count() == 2);
    CHECK(f.http.last().json() == *Json::parse(R"({"path": "/api/transcode/video-1/master.m3u8", "requestId": "request-1",
        "refresh": true, "jobIds": ["job-1"]})"));
    f.answerReady("set-1");
    CHECK(f.events == Events{"preparing producing", "ready set-1"});
}

TEST_CASE("a server that was too busy is asked for a first session again")
{
    Fixture f;
    f.open(90);
    f.http.last().answer(503, test::refusal("Busy.", Json::object({{"preparationStage", "awaiting_video_slot"}})));
    CHECK_FALSE(f.session->isRunning());
    f.clock.advance(EncodedSession::kPollInterval);
    CHECK_FALSE(f.http.last().json().contains("refresh"));
    CHECK(f.http.last().json()["position"].number() == 90);

    f.http.last().fail(HttpError::Unreachable);
    f.session->moveTo(120, true);
    f.clock.advance(EncodedSession::kPollInterval);
    CHECK(f.http.last().json()["position"].number() == 120);
    CHECK(f.http.last().json()["status"].string() == "paused");
    f.answerReady("set-1");
    CHECK(f.events == Events{"preparing awaiting_video_slot", "preparing ", "ready set-1"});
}

TEST_CASE("the time a worker takes for the drawn subtitle does not count against the start")
{
    Fixture f;
    const auto preparing = [&f] {
        f.http.last().answer(503, test::refusal("Subtitle preparation is in progress.", Json::object({
            {"reason", "subtitle_preparation_pending"}, {"preparationStage", "preparing_subtitles"}})));
    };
    f.open();
    preparing();
    f.clock.advance(EncodedSession::kPollInterval);
    CHECK(f.http.count() == 1);
    for (int wait = 0; wait < 300; ++wait) {
        f.clock.advance(EncodedSession::kSubtitlePollInterval);
        preparing();
    }
    CHECK(f.http.count() == 301);

    f.clock.advance(EncodedSession::kSubtitlePollInterval);
    f.answerPreparing("producing");
    f.clock.jump(EncodedSession::kReadyTimeout);
    f.answerPreparing("producing");
    CHECK(f.events.back() == "failed The server could not start this video in time.");
}

TEST_CASE("a stream that is not ready in time ends the session")
{
    Fixture f;
    f.open();
    f.answerPreparing();
    f.clock.jump(EncodedSession::kReadyTimeout);
    f.answerPreparing();
    CHECK(f.events == Events{"preparing ", "failed The server could not start this video in time."});
    CHECK(f.released());
    f.clock.advance(1h);
    CHECK(f.http.count() == 3);
}

TEST_CASE("a session that is given up while the server has gone says that")
{
    Fixture f;
    f.open();
    f.answerPreparing();
    f.clock.jump(EncodedSession::kReadyTimeout);
    f.http.last().fail(HttpError::Unreachable);
    CHECK(f.events == Events{"preparing ", "lost The server could not start this video in time."});

    f.start();
    f.session->moveTo(500, false);
    f.http.last().answer(502);
    CHECK(f.events == Events{"lost The playback position could not be changed."});
}

TEST_CASE("a refusal ends the start with the server's words and reason")
{
    Fixture f;
    f.open();
    f.http.last().answer(409, test::refusal("No stream is free.", Json::object({{"reason", "party_no_stream_free"}})));
    CHECK(f.events == Events{"failed No stream is free."});
    CHECK(f.reason == "party_no_stream_free");
    CHECK_FALSE(f.session->isOpen());
    CHECK(f.http.count() == 1);
}

TEST_CASE("a first request for a session that has ended is a refusal")
{
    Fixture f;
    f.open();
    f.answerEnded("expired");
    CHECK(f.events == Events{"failed The playback sessions have ended."});
}

TEST_CASE("a session without jobs, or cancelled while it prepares, has failed")
{
    Fixture f;
    f.open();
    f.http.last().answer(200, Json::object({{"ready", false}, {"status", "running"}}));
    f.open();
    f.http.last().answer(200, Json::object({{"ready", false}, {"status", "cancelled"}, {"sessionId", "session-1"}, {"jobIds", Json::Array{"job-1"}}}));
    CHECK(f.events == Events{"failed The encoded stream could not be prepared.", "failed Playback was cancelled."});
    CHECK(f.released());
}

TEST_CASE("a move asks the session for the position and then for its new stream")
{
    Fixture f;
    f.start();
    f.session->moveTo(1200, false);
    REQUIRE(f.sent("seek", 1200));
    CHECK(isUuid(f.http.last().json()["requestId"].string()));
    f.http.last().answer(200);
    REQUIRE(f.signedAgain());
    f.answerPreparing();
    f.clock.advance(EncodedSession::kPollInterval);
    f.answerReady("set-2");
    CHECK(f.events == Events{"preparing ", "ready set-2"});
}

TEST_CASE("a move while another one is on its way follows it")
{
    Fixture f;
    f.start();
    f.session->moveTo(900, false);
    f.session->moveTo(1200, false);
    f.session->moveTo(1500, false);
    const std::size_t sent = f.http.count();
    f.http.last().answer(200);
    CHECK(f.sent("seek", 1500));
    CHECK(f.http.count() == sent + 1);
    f.http.last().answer(200);
    f.answerReady("set-3");
    CHECK(f.events == Events{"ready set-3"});
}

TEST_CASE("a move before there is a session waits for it")
{
    Fixture f;
    f.open();
    f.session->moveTo(500, false);
    CHECK(f.http.count() == 1);
    f.answerReady("set-1");
    CHECK(f.events.empty());
    REQUIRE(f.sent("seek", 500));
    f.http.last().answer(200);
    f.answerReady("set-2");
    CHECK(f.events == Events{"ready set-2"});
}

TEST_CASE("a move while the stream is prepared ends the wait for the old position")
{
    Fixture f;
    f.open();
    f.answerPreparing();
    f.clock.advance(EncodedSession::kPollInterval);
    f.session->moveTo(500, false);
    REQUIRE(f.sent("seek", 500));
    f.http.at(1).answer(200, Json::object({{"url", "https://cdn.baander.app/old.m3u8"}, {"ready", true}}));
    CHECK(f.events == Events{"preparing "});
}

TEST_CASE("a move that the server refuses fails, and one of a session that is gone does not")
{
    Fixture f;
    f.start();
    f.session->moveTo(500, false);
    f.http.last().answer(500);
    CHECK(f.events == Events{"failed The playback position could not be changed."});
    CHECK(f.released());

    f.start();
    f.session->moveTo(500, false);
    f.http.last().answer(404, test::refusal("Session not found."));
    CHECK(f.events == Events{"expired"});
}

TEST_CASE("a pause is told to a session that is running")
{
    Fixture f;
    f.open(20);
    f.session->setPaused(true, 20);
    CHECK(f.http.count() == 1);
    f.answerReady("set-1");
    f.session->setPaused(true, 25);
    CHECK(f.sent("pause", 25));
    CHECK_FALSE(f.http.last().json().contains("requestId"));
    f.session->setPaused(false, 25);
    CHECK(f.sent("resume", 25));
}

TEST_CASE("a stream that plays keeps its session alive until it is released")
{
    Fixture f;
    f.start();
    f.clock.advance(EncodedSession::kHeartbeatInterval);
    REQUIRE(f.signedAgain());
    f.http.last().answer(200, Json::object({{"sessionId", "session-2"}, {"jobIds", Json::Array{"job-2"}}, {"ready", true}}));
    f.clock.advance(EncodedSession::kHeartbeatInterval);
    CHECK(f.http.last().json()["jobIds"] == Json(Json::Array{"job-2"}));
    f.http.last().fail(HttpError::Unreachable);
    CHECK(f.events.empty());

    f.session->release();
    CHECK(f.target(f.http.count() - 1) == "/api/transcode/sessions/session-2");
    const std::size_t sent = f.http.count();
    f.clock.advance(1h);
    CHECK(f.http.count() == sent);
}

TEST_CASE("a released session is over once the server has answered to it")
{
    Fixture f;
    f.start();
    CHECK_FALSE(f.session->isReleasing());
    f.session->release();
    REQUIRE(f.released());
    const std::size_t first = f.http.count() - 1;
    CHECK(f.session->isReleasing());

    SUBCASE("and so is each of several")
    {
        f.session->open({.videoId = "video-1", .requestId = "request-2"});
        f.answerReady("set-2");
        f.events.clear();
        f.session->release();
        f.http.at(first).answer(200);
        CHECK(f.session->isReleasing());
        CHECK(f.events.empty());
    }
    SUBCASE("also when the server cannot be reached") {}
    f.http.last().fail(HttpError::Unreachable);
    CHECK_FALSE(f.session->isReleasing());
    CHECK(f.events == Events{"released"});

    f.session->release();
    CHECK_FALSE(f.session->isReleasing());
}

TEST_CASE("a session that is released before the server has named it ends once it is named")
{
    Fixture f;
    f.open();
    f.session->release();
    CHECK(f.http.count() == 1);
    CHECK(f.session->isReleasing());
    SUBCASE("and the server has opened it")
    {
        f.answerPreparing();
        REQUIRE(f.released());
        CHECK(f.session->isReleasing());
        CHECK(f.events.empty());
        f.http.last().answer(200);
        CHECK(f.http.count() == 2);
    }
    SUBCASE("and the server has refused it")
    {
        f.http.last().answer(503, test::refusal("Busy."));
        CHECK(f.http.count() == 1);
    }
    CHECK_FALSE(f.session->isReleasing());
    CHECK_FALSE(f.session->isRunning());
    CHECK(f.events == Events{"released"});
}

TEST_CASE("the late answer of a released session leaves the next one of the same request alone")
{
    // The server ends all sessions of a request with any of them.
    Fixture f;
    f.open();
    f.open(30);
    REQUIRE(f.http.count() == 2);
    f.answerReady("set-2");
    f.http.at(0).answer(200, Json::object({{"sessionId", "session-0"}, {"jobIds", Json::Array{"job-0"}}, {"ready", false}, {"status", "running"}}));
    CHECK(f.http.count() == 2);
    CHECK_FALSE(f.session->isReleasing());
    CHECK(f.events == Events{"ready set-2", "released"});
    CHECK(f.session->isRunning());
}

TEST_CASE("a session that the server has begun already goes on where the viewer is")
{
    Fixture f;
    StreamSignRequest request{.videoId = "video-1", .requestId = "request-1", .position = 600};
    SUBCASE("and plays") {}
    SUBCASE("and is paused") { request.paused = true; }
    SUBCASE("and is paused meanwhile") {}
    request.jobIds = {"job-1"};
    f.session->open(request, "session-1");
    CHECK(f.session->isRunning());
    REQUIRE(f.http.count() == 1);
    CHECK(f.sent("seek", 600));
    if (!request.paused) {
        // The server has the wrong position until it has moved.
        f.session->setPaused(true, 600);
        f.session->setPaused(false, 600);
        CHECK(f.http.count() == 1);
    }
    f.http.last().answer(200, Json::object());
    REQUIRE(f.http.count() == 2);
    CHECK(f.signedAgain());
    CHECK(f.http.last().json()["jobIds"] == Json(Json::Array{"job-1"}));
    f.answerPreparing("producing");
    CHECK(f.http.count() == (request.paused ? 3 : 2));
    if (request.paused) CHECK(f.sent("pause", 600));
    f.clock.advance(EncodedSession::kPollInterval);
    f.answerReady("set-1");
    CHECK(f.events == Events{"preparing producing", "ready set-1"});
}

TEST_CASE("a session that the server names again is not ended")
{
    Fixture f;
    f.start();
    StreamSignRequest request{.videoId = "video-1", .requestId = "request-1", .jobIds = {"job-1"}};
    SUBCASE("while another one is")
    {
        f.session->open(request, "session-2");
        CHECK(f.http.at(1).request.method == "DELETE");
        CHECK(f.target(2) == "/api/transcode/sessions/session-2/position");
    }
    SUBCASE("in place of itself")
    {
        f.session->open(request, "session-1");
        REQUIRE(f.http.count() == 2);
        CHECK(f.sent("seek", 0));
        CHECK_FALSE(f.session->isReleasing());
    }
}

TEST_CASE("what follows the end of a request's sessions waits for the server's answer to it")
{
    Fixture f;
    int follows = 0;
    const auto next = [&follows] { ++follows; };
    f.session->afterEnd("request-1", next);
    CHECK(follows == 1);
    f.start();
    f.session->release();
    f.session->afterEnd("request-2", next);
    CHECK(follows == 2);
    f.session->afterEnd("request-1", next);
    CHECK(follows == 2);
    SUBCASE("which the server gives") { f.http.last().answer(200, Json::object()); }
    SUBCASE("which it cannot give") { f.http.last().fail(HttpError::Unreachable); }
    CHECK(follows == 3);
}

TEST_CASE("a session that takes the place of one of the same request opens once that one has ended")
{
    Fixture f;
    f.start();
    f.open(600);
    REQUIRE(f.http.count() == 2);
    CHECK(f.released());
    f.session->moveTo(900, true);
    CHECK(f.http.count() == 2);

    SUBCASE("which takes the last wish of the viewer")
    {
        f.http.last().answer(200, Json::object());
        REQUIRE(f.http.count() == 3);
        CHECK(f.target(2) == "/api/stream/sign");
        CHECK(f.http.last().json()["position"].number() == 900);
        CHECK_FALSE(f.http.last().json()["refresh"].boolean());
        f.answerReady("set-2");
        CHECK(f.http.count() == 3);
        CHECK(f.events == Events{"released", "ready set-2"});
    }
    SUBCASE("unless nobody wants it any more")
    {
        f.session->release();
        f.http.last().answer(200, Json::object());
        CHECK(f.http.count() == 2);
        CHECK(f.events == Events{"released"});
    }
}

TEST_CASE("a session that the server has begun for an answer that came too late ends")
{
    Fixture f;
    f.session->abandon("session-1", "request-1");
    CHECK(f.released());
    CHECK(f.session->isReleasing());
    f.http.last().answer(200, Json::object());
    CHECK(f.events == Events{"released"});

    // With the present one, whose request it was too.
    f.open();
    f.session->abandon("session-2", "request-1");
    CHECK(f.http.count() == 2);
}

TEST_CASE("a client that is replaced has nothing left to answer")
{
    Fixture f;
    SUBCASE("while a session is opened") { f.open(); }
    SUBCASE("while a session is released")
    {
        f.start();
        f.session->release();
    }
    f.session->release();
    REQUIRE(f.session->isReleasing());
    const std::size_t asked = f.http.count();
    ApiClient other(f.clock.loop, f.http);
    f.session->setApiClient(&other);
    CHECK_FALSE(f.session->isReleasing());
    CHECK(f.events == Events{"released"});
    f.answerPreparing();
    CHECK(f.http.count() == asked);
    CHECK_FALSE(f.session->isReleasing());
}

TEST_CASE("a session that the server has ended says why")
{
    Fixture f;
    const auto heartbeat = [&f](const char *reason) {
        f.clock.advance(EncodedSession::kHeartbeatInterval);
        f.answerEnded(reason);
    };
    f.start();
    heartbeat("expired");
    CHECK(f.events == Events{"expired"});
    CHECK_FALSE(f.session->isOpen());

    f.start();
    f.clock.advance(EncodedSession::kHeartbeatInterval);
    f.answerReady("set-1");
    heartbeat("expired");
    CHECK(f.events == Events{"expired proven"});

    f.start();
    heartbeat("cancelled");
    CHECK(f.events == Events{"failed The playback sessions have ended."});
    CHECK(f.reason == "cancelled");
    f.start();
    heartbeat("failed");
    CHECK(f.events == Events{"failed The playback sessions have ended."});
    CHECK(f.reason == "failed");
}

TEST_CASE("a session that expired while its stream was prepared says so")
{
    Fixture f;
    f.open(40);
    f.answerPreparing();
    f.clock.jump(EncodedSession::kPollInterval);
    f.answerEnded("expired");
    CHECK(f.events == Events{"preparing ", "expired"});
}

TEST_CASE("another client starts without the session of the one before")
{
    Fixture f;
    f.start();
    ApiClient other(f.clock.loop, f.http);
    f.session->setApiClient(&other);
    CHECK_FALSE(f.session->isOpen());
    CHECK(f.http.count() == 1);
    f.session->setApiClient(nullptr);
    f.open();
    CHECK(f.http.count() == 1);
}

TEST_CASE("an event may open another session or delete this one")
{
    Fixture f;
    f.session.emplace(f.clock.loop, EncodedSession::Events{
        .ready = [&f](const SignedStream &) { f.session.reset(); },
        .preparing = {},
        .expired = {},
        .failed = [&f](const Failure &, bool) { f.open(10); },
    });
    f.session->setApiClient(&f.api);
    f.open();
    f.http.last().answer(400);
    CHECK(f.http.last().json()["position"].number() == 10);
    f.answerReady("set-1");
    CHECK_FALSE(f.session.has_value());
    CHECK(f.released());
}
