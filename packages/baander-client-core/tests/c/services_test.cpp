#include "c/client.h"

#include "c/fake_app.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <stdexcept>

using namespace baander::client;
using baander::client::test::bytes;
using baander::client::test::FakeApp;

namespace {

/** The last client is ended with its app, so that the sanitizer sees what a test leaves. */
struct Fixture
{
    Fixture() { app.create(); }
    ~Fixture()
    {
        if (app.releases == 0) baander_client_destroy(app.client);
        CHECK(app.releases == 1);
        CHECK(app.openRequests.empty());
        CHECK(app.openSockets.empty());
        CHECK(app.openKeys.empty());
    }

    /** An operation that sends one request and reports what came of it. */
    void addFetch(HttpRequest request = {})
    {
        request.url = *Url::parse("https://baander.app/a");
        app.client->registry().addOperation("fetch", [this, request](const NamedCall &, Registry::Report report) {
            auto call = std::make_shared<std::unique_ptr<HttpCall>>();
            auto status = std::make_shared<int>(0);
            *call = app.client->http().start(request, {
                .head = [status](const HttpHead &head) { *status = head.status; },
                .done = [status, report](HttpResult result) {
                    report(NamedReply{
                        .value = Json::object({{"status", *status}, {"error", static_cast<int>(result.error)}, {"detail", result.detail}}),
                        .body = result.body,
                        .bodyType = {},
                    });
                },
            });
            return Connection([call] { call->reset(); });
        });
    }

    /** A state that is a connection, and reports what it hears. */
    void addTalk(std::size_t maximum = 0)
    {
        app.client->registry().addState("talk", [this, maximum](const NamedCall &, Registry::Report report) {
            const auto say = [report](std::string word) { report(NamedReply{.value = std::move(word)}); };
            talk = app.client->webSocket().open(
                {.url = *Url::parse("wss://baander.app/api/ws"), .origin = "https://baander.app", .maximumMessage = maximum},
                {
                    .opened = [say] { say("opened"); },
                    .received = [say](std::string_view text) { say("received " + std::string(text)); },
                    .ended = [say](const WebSocketEnd &end) { say((end.failed ? "failed " : "closed ") + end.reason); },
                });
            return Connection([this] { talk.reset(); });
        });
    }

    std::vector<std::string> words(std::int64_t id) const
    {
        std::vector<std::string> said;
        for (const auto &event : app.eventsOf(id)) said.push_back(event.value.string());
        return said;
    }

    FakeApp app;
    std::unique_ptr<WebSocketConnection> talk;
};

} // namespace

TEST_CASE("a client needs the whole table")
{
    FakeApp app;
    CHECK(baander_client_create(nullptr) == nullptr);
    SUBCASE("of this size") { app.platform.size -= sizeof(void *); }
    SUBCASE("with its events") { app.platform.event = nullptr; }
    SUBCASE("with a way to sign") { app.platform.key_sign = nullptr; }
    SUBCASE("with a key store") { app.platform.key_store_count = 0; }
    CHECK(app.create() == nullptr);
    CHECK(app.releases == 0);
    CHECK(baander_client_interface() == BAANDER_CLIENT_INTERFACE);
}

TEST_CASE_FIXTURE(Fixture, "the functions of a client only take a note")
{
    app.client->registry().addAction("add", [](const NamedCall &call) -> NamedOutcome {
        return NamedReply{.value = call.parameters["a"].integer() + call.parameters["b"].integer(), .body = call.body, .bodyType = call.bodyType};
    });
    const auto id = app.call("add", Json::object({{"a", 1}, {"b", 2}}));
    const auto with = baander_client_call_with_body(app.client, bytes("add"), {}, bytes("PNG"), bytes("image/png"));
    CHECK(app.events.empty());
    CHECK(app.wake <= app.now);
    app.run();
    REQUIRE(app.events.size() == 2);
    CHECK(app.events[0].id == id);
    CHECK_FALSE(app.events[0].failed);
    CHECK(app.events[0].value == Json(3));
    CHECK(app.events[1].id == with);
    CHECK(app.events[1].body == "PNG");
    CHECK(app.events[1].bodyType == "image/png");
}

TEST_CASE_FIXTURE(Fixture, "a call that makes no sense fails with its id")
{
    app.client->registry().addAction("add", [](const NamedCall &) -> NamedOutcome { return NamedReply{}; });
    const auto malformed = baander_client_call(app.client, bytes("add"), bytes("{\"a\":"));
    const auto list = baander_client_call(app.client, bytes("add"), bytes("[1]"));
    const auto unknown = app.watch("nothing");
    app.run();
    REQUIRE(app.events.size() == 3);
    CHECK(app.events[0].id == malformed);
    CHECK(app.events[0].failed);
    CHECK(app.events[0].value == Json::object({{"code", "invalid_parameters"}, {"message", "The parameters of add are not a JSON object."}}));
    CHECK(app.events[1].id == list);
    CHECK(app.events[2].id == unknown);
    CHECK(app.events[2].value["code"].string() == "unknown_name");
}

TEST_CASE_FIXTURE(Fixture, "a call from inside a callback is carried out in the next run")
{
    int calls = 0;
    app.client->registry().addAction("add", [&calls](const NamedCall &) -> NamedOutcome { return ++calls, NamedReply{}; });
    int duringEvent = 0;
    app.onEvent = [&](const FakeApp::Event &) {
        if (app.events.size() == 1) app.call("add"), duringEvent = calls;
    };
    app.call("add");
    app.run();
    CHECK(duringEvent == 1);
    CHECK(calls == 2);
    CHECK(app.events.size() == 2);
}

TEST_CASE_FIXTURE(Fixture, "no event follows the end of a call or a watch")
{
    Signal<> changed;
    app.client->registry().addState("volume", app.client->loop(), [] { return Json(1); }, changed);
    addFetch();
    const auto volume = app.watch("volume");
    const auto fetch = app.call("fetch");
    const auto unstarted = app.call("volume");
    baander_client_cancel(app.client, unstarted);
    app.run();
    CHECK(app.eventsOf(unstarted).empty());

    const auto request = app.lastRequest;
    baander_client_cancel(app.client, volume);
    baander_client_cancel(app.client, fetch);
    baander_client_cancel(app.client, 12345);
    app.run();
    CHECK(app.cancelled == std::vector{request});
    changed();
    app.run();
    CHECK(app.events.size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "a fault of the core is an event")
{
    app.client->registry().addAction("break", [](const NamedCall &) -> NamedOutcome { throw std::runtime_error("no luck"); });
    app.client->registry().addAction("add", [](const NamedCall &) -> NamedOutcome { return NamedReply{}; });
    addFetch();
    const auto id = app.call("break");
    app.call("add");
    app.run();
    REQUIRE(app.events.size() == 2);
    CHECK(app.events[0].id == id);
    CHECK(app.events[0].value["code"].string() == "internal_error");
    CHECK(app.events[0].value["message"].string() == "The client core failed: no luck");

    app.onEvent = [](const FakeApp::Event &event) {
        if (event.id != 0) throw std::runtime_error("later");
    };
    app.call("fetch");
    app.run();
    app.answer(app.lastRequest, 200, "");
    app.run();
    CHECK(app.events.back().id == 0);
    CHECK(app.events.back().failed);
}

TEST_CASE_FIXTURE(Fixture, "a request passes through the app")
{
    addFetch({.method = "POST", .url = {}, .headers = {{"Accept", "text/plain"}}, .body = "hello",
              .followRedirects = true, .inactivityTimeout = seconds(5), .maximumBody = 6});
    const auto id = app.call("fetch");
    app.run();
    const auto request = app.lastRequest;
    CHECK(app.requests[request].method == "POST");
    CHECK(app.requests[request].url == "https://baander.app/a");
    CHECK(app.requests[request].headers["Accept"] == "text/plain");
    CHECK(app.requests[request].body == "hello");
    CHECK(app.requests[request].followRedirects);
    CHECK(app.requests[request].timeout == 5000);

    SUBCASE("and its answer comes in parts")
    {
        CHECK(baander_client_http_head(app.client, request, 201, nullptr, 0) == BAANDER_DONE);
        CHECK(baander_client_http_body(app.client, request, bytes("abc")) == BAANDER_DONE);
        app.run();
        CHECK(baander_client_http_body(app.client, request, bytes("def")) == BAANDER_DONE);
        app.openRequests.erase(request);
        CHECK(baander_client_http_done(app.client, request, BAANDER_HTTP_COMPLETE, {}) == BAANDER_DONE);
        CHECK(app.eventsOf(id).empty());
        app.run();
        REQUIRE(app.eventsOf(id).size() == 1);
        CHECK(app.eventsOf(id)[0].value["status"].integer() == 201);
        CHECK(app.eventsOf(id)[0].body == "abcdef");
        CHECK(baander_client_http_done(app.client, request, BAANDER_HTTP_COMPLETE, {}) == BAANDER_MISSING);
    }
    SUBCASE("and its failure")
    {
        app.openRequests.erase(request);
        baander_client_http_done(app.client, request, BAANDER_HTTP_TIMED_OUT, bytes("slow"));
        app.run();
        CHECK(app.eventsOf(id)[0].value["error"].integer() == static_cast<int>(HttpError::TimedOut));
        CHECK(app.eventsOf(id)[0].value["detail"].string() == "slow");
    }
    SUBCASE("which is cancelled when the answer is too large")
    {
        CHECK(baander_client_http_body(app.client, request, bytes("abcdef")) == BAANDER_DONE);
        CHECK(baander_client_http_body(app.client, request, bytes("g")) == BAANDER_MISSING);
        CHECK(baander_client_http_done(app.client, request, BAANDER_HTTP_COMPLETE, {}) == BAANDER_MISSING);
        CHECK(app.cancelled.empty());
        app.run();
        CHECK(app.cancelled == std::vector{request});
        REQUIRE(app.eventsOf(id).size() == 1);
        CHECK(app.eventsOf(id)[0].value["error"].integer() == static_cast<int>(HttpError::TooLarge));
    }
    SUBCASE("which is cancelled although its end is on the way")
    {
        app.answer(request, 200, "");
        baander_client_cancel(app.client, id);
        app.run();
        CHECK(app.eventsOf(id).empty());
        CHECK(app.cancelled.empty());
    }
    CHECK(baander_client_http_head(app.client, 777, 200, nullptr, 0) == BAANDER_MISSING);
}

TEST_CASE_FIXTURE(Fixture, "the app may answer inside the start of a request")
{
    addFetch();
    app.onRequest = [this](std::int64_t id, const FakeApp::Request &) { app.answer(id, 200, "now"); };
    const auto id = app.call("fetch");
    app.run();
    REQUIRE(app.eventsOf(id).size() == 1);
    CHECK(app.eventsOf(id)[0].body == "now");
}

TEST_CASE_FIXTURE(Fixture, "a connection passes through the app")
{
    addTalk(8);
    const auto id = app.watch("talk");
    app.run();
    const auto socket = app.lastSocket;
    CHECK(app.socketUrl == "wss://baander.app/api/ws");
    CHECK(app.socketOrigin == "https://baander.app");
    CHECK_FALSE(talk->send("early"));
    CHECK(baander_client_socket_received(app.client, socket, bytes("early")) == BAANDER_MISSING);

    CHECK(baander_client_socket_opened(app.client, socket) == BAANDER_DONE);
    CHECK(baander_client_socket_received(app.client, socket, bytes("hello")) == BAANDER_DONE);
    app.run();
    CHECK(talk->send("hi"));
    app.takesMessages = false;
    CHECK_FALSE(talk->send("full"));
    CHECK(app.sent == std::vector<std::string>{"hi", "full"});

    SUBCASE("until the server closes it")
    {
        app.openSockets.erase(socket);
        CHECK(baander_client_socket_ended(app.client, socket, 0, bytes("bye")) == BAANDER_DONE);
        CHECK(baander_client_socket_ended(app.client, socket, 1, {}) == BAANDER_MISSING);
        CHECK_FALSE(talk->send("late"));
        app.run();
        CHECK(words(id) == std::vector<std::string>{"opened", "received hello", "closed bye"});
    }
    SUBCASE("until a message is too large")
    {
        CHECK(baander_client_socket_received(app.client, socket, bytes("123456789")) == BAANDER_MISSING);
        CHECK(app.openSockets.empty());
        app.run();
        CHECK(words(id).back() == "failed A message is larger than expected.");
    }
    SUBCASE("until nobody listens")
    {
        baander_client_socket_received(app.client, socket, bytes("late"));
        baander_client_cancel(app.client, id);
        app.run();
        CHECK(app.openSockets.empty());
        CHECK(words(id).size() == 2);
    }
}

TEST_CASE_FIXTURE(Fixture, "entries are the app's")
{
    app.run();
    Storage &storage = app.client->storage();
    CHECK(storage.read("a").value() == std::nullopt);
    CHECK(storage.write("logouts/a", std::string_view("x\0y", 3)).has_value());
    CHECK(storage.write("logouts/b", "z").has_value());
    CHECK(storage.write("session", "s").has_value());
    CHECK(storage.read("logouts/a").value() == std::string("x\0y", 3));
    CHECK(storage.list("logouts/") == std::vector<std::string>{"logouts/a", "logouts/b"});
    CHECK(storage.remove("logouts/a").has_value());
    CHECK(storage.remove("logouts/a").has_value());
    app.storageFailure = "The disk is full.";
    CHECK(storage.read("session").error() == "The disk is full.");
    CHECK(storage.write("session", "s").error() == "The disk is full.");
    CHECK(storage.remove("session").error() == "The disk is full.");
}

TEST_CASE_FIXTURE(Fixture, "keys are the app's")
{
    app.run();
    KeyStore &store = *app.client->keyStores().at(0);
    CHECK(store.name() == "keychain");
    CHECK(store.probe().usable);
    CHECK(store.probe().summary == "Keychain");
    CHECK(store.load("a").error() == "There is no key a.");
    {
        const auto key = store.create("a").value();
        CHECK(key->algorithm() == "ES256");
        CHECK(key->publicJwk()["crv"].string() == "P-256");
        CHECK(key->sign("input").value() == "signature");
        CHECK(app.openKeys.size() == 1);
        app.openKeys.clear();
        CHECK(key->sign("input").error() == "The key is not open.");
    }
    REQUIRE(store.load("a").has_value());
    CHECK(app.openKeys.empty());
    CHECK(store.remove("a").has_value());
    CHECK(store.remove("a").has_value());
    CHECK_FALSE(store.load("a").has_value());
}

TEST_CASE("the end of a client")
{
    Fixture fixture;
    FakeApp &app = fixture.app;
    fixture.addFetch();
    fixture.addTalk();
    const auto fetch = app.call("fetch");
    app.watch("talk");
    app.run();
    std::shared_ptr<DpopKey> key = app.client->keyStores().at(0)->create("a").value();
    app.client->registry().addAction("hold", [key](const NamedCall &) -> NamedOutcome { return NamedReply{}; });
    key.reset();
    REQUIRE(app.openRequests.size() == 1);
    REQUIRE(app.openSockets.size() == 1);
    REQUIRE(app.openKeys.size() == 1);

    SUBCASE("closes what is open and releases the app")
    {
        app.call("hold");
        const auto events = app.events.size();
        baander_client_destroy(app.client);
        CHECK(app.events.size() == events);
        CHECK(app.wake == BAANDER_NEVER);
    }
    SUBCASE("inside a callback releases the app when the run is over")
    {
        int callsAtEnd = 0;
        app.onEvent = [&](const FakeApp::Event &event) {
            if (event.id != fetch) return;
            baander_client_destroy(app.client);
            CHECK(app.openSockets.empty());
            CHECK(app.openKeys.empty());
            CHECK(app.releases == 0);
            callsAtEnd = app.calls;
        };
        app.answer(app.lastRequest, 200, "");
        app.call("hold");
        baander_client_run(app.client);
        CHECK(app.calls == callsAtEnd);
    }
    SUBCASE("inside a callback of a run that a callback has started")
    {
        app.onEvent = [&](const FakeApp::Event &event) {
            if (event.id == fetch) {
                app.call("hold");
                baander_client_run(app.client);
                CHECK(app.releases == 0);
            } else {
                baander_client_destroy(app.client);
            }
        };
        app.answer(app.lastRequest, 200, "");
        baander_client_run(app.client);
    }
    SUBCASE("lets the app talk to it while it cancels")
    {
        app.onCancel = [&](std::int64_t request) {
            CHECK(baander_client_http_done(app.client, request, BAANDER_HTTP_INTERRUPTED, {}) == BAANDER_MISSING);
            CHECK(app.call("hold") == 0);
        };
        baander_client_destroy(app.client);
    }
    CHECK(app.releases == 1);
    CHECK(app.openRequests.empty());
    CHECK(app.openSockets.empty());
    CHECK(app.openKeys.empty());
}
