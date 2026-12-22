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
