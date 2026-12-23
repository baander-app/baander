#include "baander/client/base/url.h"

#include <doctest/doctest.h>

#include <string>

using namespace baander::client;

namespace {

std::string resolved(std::string_view base, std::string_view reference)
{
    return Url::parse(base)->resolved(*Url::parse(reference)).text();
}

} // namespace

TEST_CASE("the parts of an address")
{
    const Url url = *Url::parse("HTTPS://User:pw@Baander.App:8443/api/x?q=a%20b#top");
    CHECK(url.scheme() == "https");
    CHECK(url.host() == "baander.app");
    CHECK(url.port() == 8443);
    CHECK(url.path() == "/api/x");
    CHECK(url.query() == "q=a%20b");
    CHECK(url.fragment() == "top");
    CHECK(url.origin() == "https://baander.app:8443");
    CHECK(url.withoutUserInfo().withoutQueryAndFragment().text() == "https://baander.app:8443/api/x");

    CHECK(Url::parse("https://baander.app:443/")->origin() == "https://baander.app");
    CHECK(Url::parse("http://[2001:db8::1]:8080/a")->origin() == "http://[2001:db8::1]:8080");
    CHECK(Url::parse("https://baander.app")->withScheme("wss").text() == "wss://baander.app");
    CHECK_FALSE(Url::parse("/api/x")->isAbsolute());
}

TEST_CASE("text that is no address is refused")
{
    for (const char *text : {"https://", "http://:80/", "https://baander.app:port/", "https://baander.app:70000", "http://[::1/a", "http://::1]/a", "http://[::1]x/a"}) {
        CAPTURE(text);
        CHECK_FALSE(Url::parse(text));
    }
}

TEST_CASE("what an address may not hold is encoded once")
{
    CHECK(Url::parse("https://baander.app/a b/æ?q=ø d&r=%20")->text() == "https://baander.app/a%20b/%C3%A6?q=%C3%B8%20d&r=%20");
    CHECK(Url::parse("/100%/x")->text() == "/100%25/x");
    CHECK(Url::parse("https://baander.app\\@media.baander.app/")->host() == "media.baander.app");
}

TEST_CASE("resolving a path against the server")
{
    CHECK(resolved("https://baander.app:8443", "/api/x?q=a%20b") == "https://baander.app:8443/api/x?q=a%20b");
    CHECK(resolved("https://baander.app/base/", "api/x") == "https://baander.app/base/api/x");
    CHECK(resolved("https://baander.app", "api/x") == "https://baander.app/api/x");
    CHECK(resolved("https://baander.app", "https://media.baander.app/a") == "https://media.baander.app/a");
}

TEST_CASE("the examples of rfc 3986")
{
    constexpr std::pair<std::string_view, std::string_view> kExamples[] = {
        {"g:h", "g:h"}, {"g", "http://a/b/c/g"}, {"./g", "http://a/b/c/g"}, {"g/", "http://a/b/c/g/"},
        {"/g", "http://a/g"}, {"//g", "http://g"}, {"?y", "http://a/b/c/d;p?y"}, {"g?y", "http://a/b/c/g?y"},
        {"#s", "http://a/b/c/d;p?q#s"}, {"g#s", "http://a/b/c/g#s"}, {"g?y#s", "http://a/b/c/g?y#s"},
        {";x", "http://a/b/c/;x"}, {"g;x", "http://a/b/c/g;x"}, {"", "http://a/b/c/d;p?q"},
        {".", "http://a/b/c/"}, {"./", "http://a/b/c/"}, {"..", "http://a/b/"}, {"../g", "http://a/b/g"},
        {"../..", "http://a/"}, {"../../g", "http://a/g"}, {"../../../g", "http://a/g"}, {"/./g", "http://a/g"},
        {"/../g", "http://a/g"}, {"g.", "http://a/b/c/g."}, {"..g", "http://a/b/c/..g"}, {"./../g", "http://a/b/g"},
        {"./g/.", "http://a/b/c/g/"}, {"g/./h", "http://a/b/c/g/h"}, {"g/../h", "http://a/b/c/h"},
        {"g;x=1/../y", "http://a/b/c/y"}, {"g?y/../x", "http://a/b/c/g?y/../x"},
    };
    for (const auto &[reference, expected] : kExamples) {
        CAPTURE(reference);
        CHECK(resolved("http://a/b/c/d;p?q", reference) == expected);
    }
}

TEST_CASE("queries and segments")
{
    CHECK(Query{{"q", "a b&c"}, {"page", "2"}}.text() == "q=a%20b%26c&page=2");
    CHECK(Query().addPresent("q", "").appendedTo("/api/albums/") == "/api/albums/");
    CHECK(Query{{"a", "1"}}.appendedTo("/api/x?b=2") == "/api/x?b=2&a=1");
    CHECK(percentEncoded("AC/DC ø") == "AC%2FDC%20%C3%B8");
    CHECK(percentDecoded("AC%2fDC%20%C3%B8 100%") == "AC/DC ø 100%");
}

TEST_CASE("only a whole address on the web is one")
{
    for (const std::string address : {"https://tv.baander.app/stream?sig=1", "http://192.0.2.7:8000/;", "HTTP://radio.baander.app"}) {
        CAPTURE(address);
        CHECK(isWebAddress(address));
    }
    for (const std::string address : {"", " ", "/api/stream", "/etc/hostname", "file:///etc/hostname", "av://lavfi:sine", "smb://host/share",
                                "\\\\host\\share", "C:\\file.mp3", "https:stream", "https://", "//tv.baander.app/stream"}) {
        CAPTURE(address);
        CHECK_FALSE(isWebAddress(address));
    }
}
