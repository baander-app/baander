#include "baander/client/live/server_announcements.h"

#include "baander/client/base/json.h"

#include "support/manual_host.h"

#include <doctest/doctest.h>

#include <string>
#include <string_view>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

Json announcement(std::string_view url = "https://music.baander.app", std::string_view name = "Home")
{
    return Json::object({{"name", name}, {"url", url}, {"version", "1.0"}, {"api_version", "2.0.0"}, {"timestamp", "2026-12-22T12:00:00Z"}});
}

struct Search
{
    void receive(const Json &answer, std::string sender = "192.168.1.10") { nearby.receive(answer.dump(), std::move(sender)); }

    std::vector<std::string> urls() const
    {
        std::vector<std::string> urls;
        for (const AnnouncedServer &server : nearby.servers()) urls.push_back(server.url);
        return urls;
    }

    test::ManualLoop clock;
    ServerAnnouncements nearby{clock.loop};
    int changes = 0;
    Connection listener = nearby.changed.connect([this] { ++changes; });
};

using Urls = std::vector<std::string>;

} // namespace

TEST_CASE("a server is listed once, as its latest answer has it")
{
    Search search;
    search.receive(announcement());
    search.receive(announcement("https://films.baander.app", "Films"));
    search.receive(announcement());
    CHECK(search.changes == 2);
    CHECK(search.nearby.servers().front() == AnnouncedServer{.name = "Home", .url = "https://music.baander.app", .version = "1.0", .sender = "192.168.1.10"});

    search.receive(announcement("https://music.baander.app/", "Attic"), "192.168.1.11");
    CHECK(search.changes == 3);
    CHECK(search.urls() == Urls{"https://music.baander.app", "https://films.baander.app"});
    CHECK(search.nearby.servers().front().name == "Attic");
    CHECK(search.nearby.servers().front().sender == "192.168.1.11");

    search.nearby.clear();
    CHECK(search.changes == 4);
    CHECK(search.urls().empty());
    search.nearby.clear();
    CHECK(search.changes == 4);
}

TEST_CASE("the origin of an announced address is offered")
{
    const auto offered = [](std::string_view announced) {
        Search search;
        search.receive(announcement(announced));
        const auto servers = search.nearby.servers();
        return servers.empty() ? std::string() : servers.front().url + (servers.front().isEncrypted() ? " encrypted" : "");
    };
    CHECK(offered("http://192.168.1.10:8080/music") == "http://192.168.1.10:8080");
    CHECK(offered("http://[fd12:3456::7]:8080/") == "http://[fd12:3456::7]:8080");
    CHECK(offered("HTTP://Media.Local:80/music") == "http://media.local");
    CHECK(offered("https://server.baander.app:8443/music?label=\"<server>\"") == "https://server.baander.app:8443 encrypted");
    CHECK(offered("https://user:secret@server.baander.app:443/#top") == "https://server.baander.app encrypted");
    CHECK(offered("https://203.0.113.5/") == "https://203.0.113.5 encrypted");
    for (const char *refused : {"/music", "//server.baander.app/music", "ftp://server.baander.app/music", "http://", "http://203.0.113.5/",
                                "http://media.baander.app/", "http://100.64.0.1/", "http://169.254.10.1/", "http://[2001:db8::1]/",
                                "http://local/", "http://localhost:8080", "https://a b.baander.app"}) {
        CAPTURE(refused);
        CHECK(offered(refused).empty());
    }
}

TEST_CASE("an answer that is malformed or too long is dropped")
{
    Search search;
    for (const std::string_view datagram : {"", "{", "null", "[]", "\"server\"", "{\"name\":\"\xff\"}"}) search.nearby.receive(datagram, "192.168.1.10");
    for (const std::string field : {"name", "url", "version", "api_version", "timestamp"}) {
        CAPTURE(field);
        Json answer = announcement();
        answer.remove(field);
        search.receive(answer);
        search.receive(announcement().set(field, 42));
        search.receive(announcement().set(field, announcement()[field].string() + std::string(256, 'x')));
        CHECK(search.urls().empty());
    }
    std::string longest;
    for (int i = 0; i < 256; ++i) longest += "å";
    search.receive(announcement("https://music.baander.app", longest));
    CHECK(search.urls() == Urls{"https://music.baander.app"});
    search.receive(announcement("https://films.baander.app", longest + "å"));
    CHECK(search.urls().size() == 1);
}

TEST_CASE("a server that stops answering leaves after five seconds")
{
    Search search;
    search.receive(announcement());
    search.clock.advance(2s);
    search.receive(announcement("https://films.baander.app"));
    search.clock.advance(2999ms);
    CHECK(search.urls().size() == 2);
    search.clock.advance(1ms);
    CHECK(search.urls() == Urls{"https://films.baander.app"});
    CHECK(search.changes == 3);

    for (int second = 0; second < 10; ++second) {
        search.receive(announcement("https://films.baander.app"));
        search.clock.advance(1s);
    }
    CHECK(search.urls() == Urls{"https://films.baander.app"});
    // The device slept.
    search.clock.jump(1min);
    CHECK(search.urls().empty());
    CHECK_FALSE(search.clock.host.wake());
}

TEST_CASE("the list has at most 64 servers, and a new one takes the place of the one that is silent for longest")
{
    Search search;
    const auto url = [](int number) { return "https://server-" + std::to_string(number) + ".baander.app"; };
    for (int number = 0; number < 64; ++number) {
        search.receive(announcement(url(number)));
        search.clock.advance(1ms);
    }
    search.receive(announcement(url(0)));
    search.receive(announcement(url(64)));
    const Urls urls = search.urls();
    CHECK(urls.size() == 64);
    CHECK(urls.front() == url(0));
    CHECK(urls[1] == url(2));
    CHECK(urls.back() == url(64));
}
