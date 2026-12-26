#include "baander/client/auth/server_address.h"

#include "support/fake_storage.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("a server address is normalized to its origin")
{
    const auto normalized = [](std::string_view text) { return serverAddress(text).value_or(Url()).text(); };
    CHECK(normalized(" HTTPS://Music.baander.app/ ") == "https://music.baander.app");
    CHECK(normalized("https://music.baander.app:443") == "https://music.baander.app");
    CHECK(normalized("https://music.baander.app:8443/") == "https://music.baander.app:8443");
    CHECK(normalized("http://192.168.1.10:8000") == "http://192.168.1.10:8000");
    CHECK(normalized("http://[FE80::1]:8080") == "http://[fe80::1]:8080");
    CHECK(normalized("http://living_room.baander.app") == "http://living_room.baander.app");
    CHECK(normalized("https://xn--msik-0ra.baander.app.") == "https://xn--msik-0ra.baander.app.");
}

TEST_CASE("a text that is no server address says what is wrong")
{
    const auto refusal = [](std::string_view text) {
        const auto address = serverAddress(text);
        return address ? "accepted as " + address->text() : address.error();
    };
    CHECK(refusal(" ") == "Enter the server address.");
    for (const std::string_view text : {"music.baander.app", "music.baander.app:8443", "ftp://music.baander.app", "/path"}) {
        CAPTURE(text);
        CHECK(refusal(text) == "The server address must use http or https.");
    }
    for (const std::string_view text : {"https:", "https://", "https:///x", "https:music.baander.app", "https:/music.baander.app"}) {
        CAPTURE(text);
        CHECK(refusal(text) == "The server address needs a host name.");
    }
    for (const std::string_view text : {"https://a b.baander.app", "https://a%20b.baander.app", "https://m\xc3\xbcsik.baander.app",
                                        "https://music..baander.app", "https://.baander.app", "https://-a.baander.app", "https://a!b",
                                        "https://music.baander.app:99999", "https://music.baander.app:abc", "https://[::1", "https://::1",
                                        "https://[zz]", "https://music.baander.app\\x"}) {
        CAPTURE(text);
        CHECK(refusal(text) == "Enter a valid server address.");
    }
    for (const std::string_view text : {"https://user@music.baander.app", "https://user:pw@music.baander.app", "https://music.baander.app?",
                                        "https://music.baander.app/?x=1", "https://music.baander.app/path#x"}) {
        CAPTURE(text);
        CHECK(refusal(text) == "The server address cannot carry a query, fragment or credentials.");
    }
    for (const std::string_view text : {"https://music.baander.app/path", "https://music.baander.app//", "https://music.baander.app/."}) {
        CAPTURE(text);
        CHECK(refusal(text) == "The server address cannot carry a path.");
    }
}

TEST_CASE("a host is local by its address or its mDNS name")
{
    for (const char *host : {"127.0.0.1", "127.8.9.10", "10.0.0.7", "172.16.0.1", "172.31.255.1", "192.168.1.10", "nas.local", "[::1]",
                             "[0:0:0:0:0:0:0:1]", "[fc00::1]", "[fd12:3456::7]", "[fdff:1:2:3:4:5:6:7]", "[::ffff:192.168.1.10]", "[::ffff:c0a8:10a]"}) {
        CAPTURE(host);
        CHECK(isLocalHost(host));
    }
    for (const char *host : {"", "music.baander.app", "local", ".local", "local.baander.app", "localhost", "126.0.0.1", "11.0.0.1", "172.15.0.1",
                             "172.32.0.1", "192.169.0.1", "169.254.10.1", "100.64.0.1", "203.0.113.5", "10.0.0", "10.0.0.256", "010.0.0.1",
                             "10.0.0.7.baander.app", "[::]", "[::2]", "[1::1]", "[fe80::1]", "[2001:db8::1]", "[::ffff:203.0.113.5]", "[::192.168.1.10]",
                             "[fd12:3456]", "[fd12::1::2]", "[fd12::zz]", "[fd12:1:2:3:4:5:6:7:8]", "[]", "[", "fd12:3456::7"}) {
        CAPTURE(host);
        CHECK_FALSE(isLocalHost(host));
    }
}

TEST_CASE("the server of this device is stored as its origin")
{
    test::FakeStorage storage;
    StoredServerAddress stored(storage);
    CHECK(stored.load().value().text().empty());
    CHECK(stored.save(" https://Music.baander.app/ ").value().text() == "https://music.baander.app");
    CHECK(stored.load().value().text() == "https://music.baander.app");

    CHECK_FALSE(stored.save("music"));
    storage.writeFailure = "The disk is full.";
    CHECK(stored.save("https://films.baander.app").error() == "The server address could not be saved: The disk is full.");
    CHECK(stored.load().value().text() == "https://music.baander.app");

    storage.writeFailure.clear();
    CHECK(stored.save(" ").value().text().empty());
    CHECK(storage.entries.empty());
    storage.entries["server.json"] = "[";
    CHECK(stored.load().value().text().empty());
    storage.readFailure = "The disk is gone.";
    CHECK(stored.load().error() == "The disk is gone.");
}
