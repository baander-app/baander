#include "baander/client/playback/disc_menu.h"

#include "support/fake_files.h"
#include "support/live_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

const std::string kPath = "/api/disc-menus/menu1";
const std::string kPlayer = "?requestId=player1";
constexpr const char *kLost = "The disc menu stopped responding. Close it and open it again.";
constexpr const char *kClosed = "The disc menu was closed by the server. Open it again to continue.";
constexpr const char *kNotReached = "That choice did not reach the disc menu. Try again.";

Json film(int sequence, const char *mode, bool ready, Json stillSeconds = {})
{
    return Json::object({{"sequence", sequence}, {"mode", mode}, {"aspect", "16:9"}, {"width", 720}, {"height", 576},
                         {"ready", ready}, {"stillSeconds", std::move(stillSeconds)}});
}

Json button(int number, int left)
{
    return Json::object({{"number", number}, {"x1", left}, {"y1", 100}, {"x2", left + 199}, {"y2", 199}});
}

/** Two buttons, of which the first is chosen. */
Json overlay(int revision, bool popup = false, Json actionUrl = {}, int presentation = 1)
{
    return Json::object({{"revision", revision}, {"presentation", presentation}, {"button", 1}, {"buttons", Json::array({button(1, 100), button(2, 400)})},
                         {"width", 720}, {"height", 576}, {"popup", popup}, {"actionUrl", std::move(actionUrl)}});
}

Json title(int sequence, double startSeconds = 0)
{
    return Json::object({{"videoPublicId", "episode2"}, {"number", 2}, {"sequence", sequence}, {"chapter", 3}, {"startSeconds", startSeconds},
                         {"audioStream", 1}, {"audioLanguage", "en"}, {"subtitleStream", Json()}, {"subtitleLanguage", Json()}});
}

struct Parts
{
    Json overlay;
    Json films = Json::array();
    Json title;
    Json error;
    std::string id = "menu1";
};

Json state(const char *status, int revision, Parts parts = {})
{
    return Json::object({{"id", parts.id}, {"status", status}, {"revision", revision}, {"presentations", parts.films},
                         {"overlay", parts.overlay}, {"title", parts.title}, {"error", parts.error}});
}

struct Fixture : test::LiveFixture
{
    using Exchange = test::FakeHttp::Exchange;

    Fixture()
    {
        menu->setApiClient(&api);
        listener.connect(menu->changed, [this](const DiscMenuChange &change) { changes.push_back(change); });
    }

    /** The requests so far, such as `GET /api/disc-menus/menu1?requestId=player1`. */
    std::vector<Exchange *> asked(const std::string &request)
    {
        std::vector<Exchange *> found;
        for (std::size_t i = 0; i < http.count(); ++i) {
            Exchange &exchange = http.at(i);
            if (exchange.request.method + ' ' + exchange.target().substr(std::string_view("https://music.baander.app").size()) == request) {
                found.push_back(&exchange);
            }
        }
        return found;
    }

    /** The one that waits for its answer. */
    Exchange &waiting(const std::string &request)
    {
        const auto all = asked(request);
        INFO(request);
        REQUIRE_FALSE(all.empty());
        REQUIRE(all.back()->isOpen());
        return *all.back();
    }

    void answer(const std::string &request, int status, const Json &data = {})
    {
        waiting(request).answer(status, data.isNull() ? Json() : Json::object({{"data", data}}));
        clock.settle();
    }

    std::size_t reads() { return asked("GET " + kPath + kPlayer).size(); }
    void answerRead(int status, const Json &data = {}) { answer("GET " + kPath + kPlayer, status, data); }

    std::vector<Json> inputs()
    {
        std::vector<Json> bodies;
        for (const Exchange *input : asked("POST " + kPath + "/input" + kPlayer)) bodies.push_back(input->json());
        return bodies;
    }
    void answerInput(int status, const Json &data = {}) { answer("POST " + kPath + "/input" + kPlayer, status, data); }

    /** Sends a film or a picture, which the client's sink writes into its file. */
    void deliver(const std::string &file, const std::string &bytes)
    {
        Exchange &exchange = waiting("GET " + kPath + file + kPlayer);
        const std::string ending = file.starts_with("/presentations") ? ".mp4" : ".png";
        const auto target = std::ranges::find_if(files.open, [&ending](const std::string &name) { return name.ends_with(ending); });
        REQUIRE(target != files.open.end());
        exchange.head(200);
        CHECK(exchange.place == HttpBody::Sink);
        files.contents[*target] = bytes;
        exchange.done({});
        clock.settle();
    }

    void open(const Json &first)
    {
        menu->open("disc1", "player1");
        answer("POST /api/disc-menus", 201, first);
    }

    void connect()
    {
        menu->setLiveSocket(&socket);
        socket.start();
        giveTicket().open();
        clock.settle();
    }

    void push(const Json &data)
    {
        webSocket.last().receive(Json::object({{"type", "disc_menu.state"}, {"data", data}}));
        clock.settle();
    }

    /** Opens the menu beside a socket that tells of its revisions. */
    void openPushed(const Json &first)
    {
        connect();
        open(first);
        push(first);
        changes.clear();
    }

    std::string stored(const std::string &file) const
    {
        const auto found = files.contents.find(file);
        return found == files.contents.end() ? "(no file)" : found->second;
    }

    test::FakeFiles files;
    LiveSocket socket{clock.loop, api, webSocket};
    std::unique_ptr<DiscMenu> menu = std::make_unique<DiscMenu>(clock.loop, files, "/menus");
    std::vector<DiscMenuChange> changes;
    Scope listener;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "A menu is opened for a player, watched, and each picture of its buttons becomes a file")
{
    CHECK(menu->state() == DiscMenuState::Idle);
    CHECK_FALSE(menu->isShown());
    connect();
    menu->open("disc1", "player1");
    CHECK(menu->state() == DiscMenuState::Opening);
    CHECK(menu->isShown());
    CHECK(waiting("POST /api/disc-menus").json() == Json::object({{"videoPublicId", "disc1"}, {"requestId", "player1"}}));
    answer("POST /api/disc-menus", 201, state("preparing", 1));
    CHECK(menu->state() == DiscMenuState::Preparing);
    CHECK_FALSE(menu->takesInput());
    CHECK(webSocket.last().sent.back() == Json::object({{"type", "disc_menu.watch"}, {"sessionId", "menu1"}, {"requestId", "player1"}}));

    push(state("menu", 2, {.overlay = overlay(1)}));
    CHECK(menu->state() == DiscMenuState::Menu);
    CHECK(menu->takesInput());
    CHECK_FALSE(menu->highlight());
    deliver("/overlays/1", "png-one");
    REQUIRE(menu->highlight());
    const std::string first = menu->highlight()->image;
    CHECK(stored(first) == "png-one");
    CHECK(first.starts_with("/menus/"));

    push(state("menu", 3, {.overlay = overlay(2)}));
    // The choice stays in sight while the next picture is on its way.
    CHECK(menu->highlight()->image == first);
    {
        // A player that shows the file still has it when it hears of the change.
        Scope player;
        player.connect(menu->changed, [&](const DiscMenuChange &) { CHECK(stored(first) == "png-one"); });
        deliver("/overlays/2", "png-two");
    }
    CHECK(menu->highlight()->overlay.revision == 2);
    CHECK(stored(menu->highlight()->image) == "png-two");
    CHECK(stored(first) == "(no file)");

    // On another film the buttons lie elsewhere.
    push(state("menu", 4, {.overlay = overlay(3, false, {}, 2)}));
    CHECK_FALSE(menu->highlight());

    // One that arrives late changes nothing.
    changes.clear();
    push(state("content", 2, {.title = title(1)}));
    push(state("content", 9, {.title = title(1), .id = "another"}));
    CHECK(menu->session()->revision == 4);
    CHECK(menu->state() == DiscMenuState::Menu);
    CHECK(changes.empty());
}

TEST_CASE_FIXTURE(Fixture, "Keys go to the disc one after the other, and only while it shows a menu")
{
    openPushed(state("menu", 1, {.overlay = overlay(1)}));
    CHECK(menu->key("right"));
    CHECK(menu->key("enter"));
    CHECK_FALSE(menu->key("back"));
    REQUIRE(inputs().size() == 1);
    CHECK(inputs().at(0) == Json::object({{"kind", "key"}, {"key", "right"}}));
    answerInput(202, state("menu", 1));
    REQUIRE(inputs().size() == 2);
    CHECK(inputs().at(1)["key"].string() == "enter");

    // What was meant for a menu that has gone is not sent.
    CHECK(menu->key("down"));
    push(state("content", 2, {.title = title(1)}));
    answerInput(202, state("content", 2, {.title = title(1)}));
    CHECK(inputs().size() == 2);
    CHECK_FALSE(menu->isShown());
    CHECK_FALSE(menu->takesInput());
    CHECK_FALSE(menu->key("left"));

    // The pop-up menu of a Blu-ray over its title.
    push(state("content", 3, {.overlay = overlay(4, true), .title = title(1)}));
    CHECK(menu->isShown());
    CHECK(menu->isTitlePlaying());
    CHECK(menu->key("down"));
    CHECK(inputs().size() == 3);
}

TEST_CASE_FIXTURE(Fixture, "Pointer moves that wait are merged, and presses are not")
{
    openPushed(state("menu", 1, {.overlay = overlay(1)}));
    CHECK_FALSE(menu->pointTo(150, 150));
    CHECK_FALSE(menu->pointTo(10, 10));
    CHECK_FALSE(menu->activate(1920, 10));
    CHECK(menu->pointTo(450, 150));
    CHECK_FALSE(menu->pointTo(451, 150));
    CHECK(menu->pointTo(150, 150));
    CHECK(menu->pointTo(452, 150));
    CHECK(menu->activate(452, 150));
    CHECK(menu->activate(453, 150));
    for (std::size_t sent = 1; sent < 4; ++sent) {
        REQUIRE(inputs().size() == sent);
        answerInput(202);
    }
    REQUIRE(inputs().size() == 4);
    CHECK(inputs().at(0) == Json::object({{"kind", "pointer"}, {"x", 450}, {"y", 150}}));
    CHECK(inputs().at(1) == Json::object({{"kind", "pointer"}, {"x", 452}, {"y", 150}}));
    CHECK(inputs().at(2) == Json::object({{"kind", "activate"}, {"x", 452}, {"y", 150}}));
    CHECK(inputs().at(3) == Json::object({{"kind", "activate"}, {"x", 453}, {"y", 150}}));
}

TEST_CASE_FIXTURE(Fixture, "A pressed button shows so until the next picture takes its place")
{
    openPushed(state("menu", 1, {.overlay = overlay(1, false, "/api/disc-menus/menu1/overlays/1/action")}));
    deliver("/overlays/1", "png-one");
    CHECK(menu->highlight()->pressedImage.empty());
    menu->activate(150, 150);
    CHECK_FALSE(menu->isPressed());
    deliver("/overlays/1/action", "png-pressed");
    CHECK(stored(menu->highlight()->pressedImage) == "png-pressed");
    menu->key("left");
    CHECK_FALSE(menu->isPressed());
    menu->key("enter");
    CHECK(menu->isPressed());

    push(state("menu", 2, {.overlay = overlay(2)}));
    CHECK(menu->isPressed());
    deliver("/overlays/2", "png-two");
    CHECK_FALSE(menu->isPressed());
    CHECK(files.contents.size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "The disc starts a title as often as it says so")
{
    openPushed(state("menu", 1, {.overlay = overlay(1)}));
    push(state("content", 2, {.title = title(1, 912.5)}));
    REQUIRE(changes.size() == 1);
    CHECK(changes.back().titleStarted);
    const VideoRequest request = menu->titleRequest();
    CHECK(request.videoId == "episode2");
    CHECK(request.requestId == "player1");
    CHECK(request.discTitle);
    CHECK(request.startPosition == 912.5);
    REQUIRE(request.discTracks);
    CHECK(request.discTracks->audioStream == 1);
    CHECK(request.discTracks->audioLanguage == "en");
    CHECK_FALSE(request.discTracks->subtitleStream);

    push(state("content", 3, {.title = title(1, 912.5)}));
    CHECK_FALSE(changes.back().titleStarted);

    push(state("menu", 4, {.overlay = overlay(2)}));
    CHECK(changes.back().menuReturned);
    CHECK_FALSE(changes.back().titleStarted);
    push(state("content", 5, {.title = title(2, 120)}));
    CHECK(changes.back().titleStarted);
    CHECK(menu->titleRequest().startPosition == 120);
}

TEST_CASE_FIXTURE(Fixture, "The disc hears once that its title has ended, also when that did not arrive at first")
{
    openPushed(state("content", 1, {.title = title(1)}));
    menu->titleEnded();
    menu->titleEnded();
    REQUIRE(inputs().size() == 1);
    CHECK(inputs().at(0) == Json::object({{"kind", "ended"}, {"title", 2}}));

    answerInput(503);
    CHECK(menu->notice().empty());
    // The next read finds the title where it was.
    clock.advance(5s);
    answerRead(200, state("content", 1, {.title = title(1)}));
    REQUIRE(inputs().size() == 2);
    CHECK(inputs().at(1) == inputs().at(0));
    answerInput(202);
    clock.advance(5s);
    answerRead(200, state("content", 1, {.title = title(1)}));
    CHECK(inputs().size() == 2);

    // The next start of the title has an end of its own, which the disc refuses for good.
    push(state("content", 2, {.title = title(2)}));
    menu->titleEnded();
    REQUIRE(inputs().size() == 3);
    answerInput(409);
    clock.advance(5s);
    answerRead(200, state("content", 2, {.title = title(2)}));
    CHECK(inputs().size() == 3);
}

TEST_CASE_FIXTURE(Fixture, "A call of the menu shows until the disc answers it")
{
    openPushed(state("menu", 1, {.overlay = overlay(1)}));
    CHECK_FALSE(menu->returnToMenu(1));
    CHECK_FALSE(menu->togglePopup(1));
    push(state("content", 2, {.title = title(1)}));
    CHECK(menu->togglePopup(3.14159));
    CHECK(inputs().at(0) == Json::object({{"kind", "popup"}, {"title", 2}, {"seconds", 3.142}}));
    CHECK_FALSE(menu->isShown());
    answerInput(202);

    CHECK(menu->returnToMenu(90'000));
    CHECK(menu->isShown());
    CHECK(inputs().at(1) == Json::object({{"kind", "menu"}, {"menu", "root"}, {"title", 2}, {"seconds", 86'400}}));
    answerInput(202);
    push(state("content", 3, {.title = title(1)}));
    CHECK(menu->isShown());
    // The disc forbids the call here, and starts the title again.
    push(state("content", 4, {.title = title(2)}));
    CHECK_FALSE(menu->isShown());

    CHECK(menu->returnToMenu(-1));
    CHECK(inputs().at(2)["seconds"].number() == 0);
    answerInput(409);
    CHECK_FALSE(menu->isShown());
    CHECK(menu->notice() == kNotReached);
    CHECK(changes.back().notice);
    CHECK(menu->togglePopup(1));
    answerInput(202);
    CHECK(menu->notice().empty());
}

TEST_CASE_FIXTURE(Fixture, "The menu's films play in their order, each when the one before has ended")
{
    openPushed(state("menu", 1, {.films = Json::array({film(1, "once", false), film(2, "still", false, 2.5), film(3, "loop", true)})}));
    CHECK_FALSE(menu->film());
    push(state("menu", 2, {.films = Json::array({film(1, "once", true), film(2, "still", false, 2.5), film(3, "loop", true)})}));
    // What arrives while a film is on its way does not ask for it again.
    push(state("menu", 3, {.overlay = overlay(1), .films = Json::array({film(1, "once", true), film(2, "still", false, 2.5), film(3, "loop", true)})}));
    CHECK(asked("GET " + kPath + "/presentations/1" + kPlayer).size() == 1);
    deliver("/presentations/1", "mp4-one");
    REQUIRE(menu->film());
    CHECK(menu->film()->presentation.sequence == 1);
    CHECK(menu->film()->presentation.aspect == "16:9");
    CHECK(changes.back().film);
    const std::string first = menu->film()->file;
    CHECK(stored(first) == "mp4-one");

    // The next one is not ready, so the last picture of this one stays, and none is passed over.
    menu->presentationEnded(7);
    menu->presentationEnded(1);
    CHECK(menu->film()->file == first);
    CHECK(asked("GET " + kPath + "/presentations/3" + kPlayer).empty());

    push(state("menu", 4, {.films = Json::array({film(1, "once", true), film(2, "still", true, 2.5), film(3, "loop", true)})}));
    CHECK(menu->film()->file == first);
    deliver("/presentations/2", "mp4-two");
    CHECK(menu->film()->presentation.mode == "still");
    CHECK(menu->film()->presentation.stillSeconds == 2.5);
    CHECK(stored(first) == "(no file)");

    menu->presentationEnded(2);
    deliver("/presentations/3", "mp4-three");
    menu->presentationEnded(3);
    CHECK(menu->film()->presentation.sequence == 3);

    // The disc went elsewhere, and its list began anew.
    push(state("menu", 5, {.films = Json::array({film(4, "loop", false)})}));
    CHECK_FALSE(menu->film());
    push(state("menu", 6, {.films = Json::array({film(4, "loop", true)})}));
    deliver("/presentations/4", "mp4-four");
    CHECK(menu->film()->presentation.sequence == 4);
    push(state("content", 7, {.title = title(1)}));
    CHECK_FALSE(menu->film());
    CHECK(files.contents.empty());
}

TEST_CASE_FIXTURE(Fixture, "The viewer skips to the last film that is ready")
{
    openPushed(state("menu", 1, {.films = Json::array({film(1, "once", true), film(2, "once", false), film(3, "still", true), film(4, "loop", false)})}));
    CHECK(menu->canSkip());
    deliver("/presentations/1", "mp4-one");
    CHECK(menu->skipToMenu());
    CHECK_FALSE(menu->canSkip());
    // The end of the one that is still on the screen no longer counts.
    menu->presentationEnded(1);
    deliver("/presentations/3", "mp4-three");
    CHECK(menu->film()->presentation.sequence == 3);
    // A still without a time waits for the viewer.
    push(state("menu", 2, {.films = Json::array({film(3, "still", true), film(4, "loop", true)})}));
    menu->presentationEnded(3);
    CHECK(menu->film()->presentation.sequence == 3);
    CHECK(menu->canSkip());

    menu->close();
    CHECK_FALSE(menu->canSkip());
    CHECK_FALSE(menu->skipToMenu());
}

TEST_CASE_FIXTURE(Fixture, "The menu is read more often while nothing else tells of changes")
{
    open(state("preparing", 1));
    CHECK(reads() == 0);
    clock.advance(250ms);
    CHECK(reads() == 1);
    clock.advance(1s);
    CHECK(reads() == 1);
    answerRead(200, state("content", 2, {.title = title(1)}));
    clock.advance(1'999ms);
    CHECK(reads() == 1);
    clock.advance(1ms);
    CHECK(reads() == 2);
    answerRead(200, state("content", 2, {.title = title(1)}));

    connect();
    push(state("content", 2, {.title = title(1)}));
    // Pushes do not hold up the reads, which keep the session alive.
    for (int revision = 3; revision < 8; ++revision) {
        clock.advance(999ms);
        push(state("content", revision, {.title = title(1)}));
    }
    CHECK(reads() == 2);
    clock.advance(5ms);
    CHECK(reads() == 3);
    answerRead(200, state("content", 7, {.title = title(1)}));

    // The server stops pushing, or the connection does.
    webSocket.last().receive(Json::object({{"type", "disc_menu.watch_refused"}, {"sessionId", "another"}}));
    CHECK(reads() == 3);
    webSocket.last().receive(Json::object({{"type", "disc_menu.watch_refused"}, {"sessionId", "menu1"}}));
    CHECK(reads() == 4);
    answerRead(200, state("content", 7, {.title = title(1)}));
    push(state("menu", 8));
    webSocket.last().fail("The connection broke.");
    CHECK(reads() == 5);
    answerRead(200, state("menu", 8));
    clock.advance(250ms);
    CHECK(reads() == 6);
}

TEST_CASE_FIXTURE(Fixture, "A menu that does not answer for 45 seconds is lost")
{
    open(state("menu", 1));
    // Neither refusals nor reads without an answer hold it up.
    const bool lost = clock.advanceUntil([this] {
        const auto all = asked("GET " + kPath + kPlayer);
        if (all.empty() || !all.back()->isOpen()) return menu->state() == DiscMenuState::Failed;
        CHECK(all.back()->request.inactivityTimeout == 10s);
        all.back()->answer(502);
        return false;
    }, 44'900ms);
    CHECK_FALSE(lost);
    CHECK(menu->state() == DiscMenuState::Menu);
    clock.advance(400ms);
    answerRead(502);
    CHECK(menu->state() == DiscMenuState::Failed);
    CHECK(menu->errorMessage() == kLost);
    CHECK(menu->isShown());
    CHECK(asked("DELETE " + kPath + kPlayer).size() == 1);
    const std::size_t before = http.count();
    clock.advance(1min);
    CHECK(http.count() == before);
}

TEST_CASE_FIXTURE(Fixture, "A menu that the server has closed is not closed there again")
{
    SUBCASE("a read finds it gone")
    {
        open(state("menu", 1));
        clock.advance(250ms);
        answerRead(404);
        CHECK(menu->state() == DiscMenuState::Failed);
        CHECK_FALSE(menu->lostDuringTitle());
    }
    SUBCASE("an input finds it gone")
    {
        openPushed(state("menu", 1, {.overlay = overlay(1)}));
        menu->key("enter");
        answerInput(410);
        CHECK(menu->state() == DiscMenuState::Failed);
    }
    SUBCASE("the server says so")
    {
        openPushed(state("menu", 1));
        push(state("closed", 2));
        CHECK(menu->state() == DiscMenuState::Closed);
        CHECK_FALSE(menu->lostDuringTitle());
    }
    SUBCASE("after it has started a title, which plays on")
    {
        openPushed(state("menu", 1));
        push(state("closed", 2, {.title = title(1, 30)}));
        CHECK(menu->state() == DiscMenuState::Closed);
        CHECK(changes.back().titleStarted);
        CHECK(menu->titleRequest().startPosition == 30);
        CHECK(menu->lostDuringTitle());
    }
    CHECK(menu->errorMessage() == kClosed);
    CHECK(menu->isShown());
    CHECK(asked("DELETE " + kPath + kPlayer).empty());
}

TEST_CASE_FIXTURE(Fixture, "The end of the menu while its title plays is told apart from a failure of the menu")
{
    openPushed(state("content", 1, {.title = title(1)}));
    push(state("failed", 2, {.title = title(1), .error = "A disc menu video could not be prepared."}));
    CHECK(menu->state() == DiscMenuState::Failed);
    CHECK(menu->errorMessage() == "A disc menu video could not be prepared.");
    CHECK(menu->lostDuringTitle());
    CHECK(asked("DELETE " + kPath + kPlayer).size() == 1);
    CHECK(webSocket.last().sent.back() == Json::object({{"type", "disc_menu.unwatch"}, {"sessionId", "menu1"}}));

    open(state("menu", 1));
    CHECK_FALSE(menu->lostDuringTitle());
    menu->failPresentation();
    CHECK(menu->errorMessage() == "The disc menu video could not be played. Close it and open it again.");
    CHECK_FALSE(menu->lostDuringTitle());

    // The viewer had called the menu, and waits for it.
    open(state("content", 1, {.title = title(1)}));
    menu->returnToMenu(1);
    push(state("failed", 2));
    CHECK(menu->errorMessage() == "The disc menu stopped working. Close it and open it again.");
    CHECK_FALSE(menu->lostDuringTitle());

    menu->close();
    menu->failPresentation();
    CHECK(menu->state() == DiscMenuState::Closed);
    CHECK_FALSE(menu->isShown());
}

TEST_CASE_FIXTURE(Fixture, "Closing ends the session at the server and leaves no files")
{
    openPushed(state("menu", 1, {.overlay = overlay(1), .films = Json::array({film(1, "loop", true)})}));
    deliver("/overlays/1", "png-one");
    REQUIRE(files.contents.size() == 2);

    menu->close();
    CHECK(menu->state() == DiscMenuState::Closed);
    CHECK_FALSE(menu->isShown());
    CHECK_FALSE(menu->highlight());
    CHECK(changes.back() == DiscMenuChange{.state = true, .highlight = true});
    CHECK(files.contents.empty());
    CHECK(asked("DELETE " + kPath + kPlayer).size() == 1);
    CHECK(webSocket.last().sent.back()["type"].string() == "disc_menu.unwatch");
    CHECK_FALSE(asked("GET " + kPath + "/presentations/1" + kPlayer).back()->isOpen());

    changes.clear();
    menu->close();
    push(state("menu", 2, {.overlay = overlay(2)}));
    clock.advance(1min);
    CHECK(changes.empty());
    CHECK(asked("DELETE " + kPath + kPlayer).size() == 1);
    CHECK(reads() == 0);

    open(state("menu", 1, {.overlay = overlay(1)}));
    deliver("/overlays/1", "png-one");
    menu.reset();
    CHECK(files.contents.empty());
    CHECK(asked("DELETE " + kPath + kPlayer).size() == 2);
}

TEST_CASE_FIXTURE(Fixture, "A session is closed for the player that it was opened for")
{
    open(state("menu", 1));
    menu->open("disc2", "player2");
    CHECK(asked("DELETE " + kPath + "?requestId=player1").size() == 1);

    // The answer comes after the viewer has gone.
    auto &opening = waiting("POST /api/disc-menus");
    SUBCASE("closed") { menu->close(); }
    SUBCASE("opened for another disc") { menu->open("disc3", "player3"); }
    SUBCASE("destroyed") { menu.reset(); }
    opening.answer(201, Json::object({{"data", state("preparing", 1, {.id = "menu2"})}}));
    CHECK(asked("DELETE /api/disc-menus/menu2?requestId=player2").size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "A menu that cannot be opened says why")
{
    struct Refusal
    {
        int status;
        Json body;
        std::string message;
    };
    const std::string noMenu = "This video does not come from a disc backup with a menu.";
    const std::vector<Refusal> refusals{
        {404, {}, "This disc backup could not be found. Return to the movie and try again."},
        {409, Json::object({{"error", Json::object({{"message", noMenu}})}}), noMenu},
        {409, {}, "The disc menu is not available for this source."},
        {503, {}, "The server has no room to open a disc menu right now. Try again in a few minutes."},
        {500, {}, "The disc menu could not be opened. Try again."},
        {201, Json::object({{"data", Json::object({{"id", "menu1"}, {"status", "dancing"}, {"revision", 1}})}}),
         "The disc menu could not be opened. Try again."},
    };
    for (const Refusal &refusal : refusals) {
        menu->open("disc1");
        waiting("POST /api/disc-menus").answer(refusal.status, refusal.body);
        CHECK(menu->state() == DiscMenuState::Failed);
        CHECK(menu->errorMessage() == refusal.message);
        CHECK(menu->isShown());
        CHECK_FALSE(menu->takesInput());
    }
    const auto openings = asked("POST /api/disc-menus");
    CHECK_FALSE(openings.at(0)->json()["requestId"].string().empty());
    CHECK(openings.at(0)->json()["requestId"].string() != openings.at(1)->json()["requestId"].string());

    menu->open("");
    CHECK(menu->errorMessage() == "No disc title was requested.");
    menu->setApiClient(nullptr);
    menu->open("disc1");
    CHECK(menu->state() == DiscMenuState::Failed);
    CHECK(http.count() == refusals.size());
}

TEST_CASE_FIXTURE(Fixture, "A file that cannot be had ends the menu")
{
    const std::string film1 = "GET " + kPath + "/presentations/1" + kPlayer;
    const Json first = state("menu", 1, {.films = Json::array({film(1, "loop", true)})});
    SUBCASE("refused")
    {
        openPushed(first);
        answer(film1, 404);
    }
    SUBCASE("empty")
    {
        openPushed(first);
        deliver("/presentations/1", "");
    }
    SUBCASE("no room for it")
    {
        files.readOnly = true;
        openPushed(first);
        CHECK(asked(film1).empty());
    }
    CHECK(menu->state() == DiscMenuState::Failed);
    CHECK(menu->errorMessage() == "The disc menu video could not be loaded. Close it and open it again.");
    CHECK(files.contents.empty());
    CHECK(asked("DELETE " + kPath + kPlayer).size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "Another member's client closes the menu without a word to the one before")
{
    openPushed(state("menu", 1));
    ApiClient other{clock.loop, http};
    menu->setApiClient(&other);
    CHECK(menu->state() == DiscMenuState::Closed);
    CHECK(asked("DELETE " + kPath + kPlayer).empty());
    changes.clear();
    menu->setApiClient(&api);
    CHECK(changes.empty());
}

TEST_CASE_FIXTURE(Fixture, "A listener may destroy the menu")
{
    openPushed(state("menu", 1, {.overlay = overlay(1)}));
    deliver("/overlays/1", "png-one");
    listener.connect(menu->changed, [this](const DiscMenuChange &) { menu.reset(); });
    push(state("content", 2, {.title = title(1)}));
    CHECK_FALSE(menu);
    CHECK(files.contents.empty());
}
