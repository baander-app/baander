#include "baander/client/base/encoding.h"
#include "baander/client/base/sha256.h"
#include "baander/client/base/text.h"
#include "baander/client/base/time.h"
#include "baander/client/base/uuid.h"

#include <doctest/doctest.h>

#include <initializer_list>
#include <utility>

using namespace baander::client;

TEST_CASE("base64url")
{
    CHECK(base64UrlEncode("") == "");
    CHECK(base64UrlEncode("f") == "Zg");
    CHECK(base64UrlEncode("fo") == "Zm8");
    CHECK(base64UrlEncode("foobar") == "Zm9vYmFy");
    CHECK(base64UrlEncode("\xFB\xFF") == "-_8");
    CHECK(base64Encode("fo") == "Zm8=");
    CHECK(base64Decode("Zm8=") == "fo");
    CHECK(base64Decode("+/8=") == "\xFB\xFF");
    CHECK(base64Decode("") == "");
    for (const char *text : {"Zm8", "Zm8==", "Z===", "Zm8=Zm8=", "-_8="}) {
        CAPTURE(text);
        CHECK_FALSE(base64Decode(text));
    }
    CHECK(base64UrlDecode("-_8") == "\xFB\xFF");
    CHECK(base64UrlDecode("") == "");
    for (const char *text : {"Zg==", "Z", "Zm+v", "Zm 8", "Zmæ"}) {
        CAPTURE(text);
        CHECK_FALSE(base64UrlDecode(text));
    }
}

TEST_CASE("sha-256 gives the published digests")
{
    CHECK(hexEncode(sha256("")) == "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855");
    CHECK(hexEncode(sha256("abc")) == "ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad");
    CHECK(hexEncode(sha256("abcdbcdecdefdefgefghfghighijhijkijkljklmklmnlmnomnopnopq"))
          == "248d6a61d20638b8e5c026930c3e6039a33ce45964ff2167f6ecedd419db06c1");
    Sha256 hash;
    for (int i = 0; i < 1000; ++i) hash.add(std::string(1000, 'a'));
    CHECK(hexEncode(hash.finish()) == "cdc76e5c9914fb9281a1c7e284d73e67f1809a48a497200e046d39ccc7112cd0");
}

TEST_CASE("sha-256 does not depend on how the data is split")
{
    const std::string data(200, 'x');
    for (std::size_t cut = 0; cut <= data.size(); ++cut) {
        Sha256 hash;
        hash.add(std::string_view(data).substr(0, cut));
        hash.add(std::string_view(data).substr(cut));
        CHECK(hash.finish() == sha256(data));
    }
}

TEST_CASE("uuid")
{
    CHECK(uuidFromRandom(std::string(16, '\0')) == "00000000-0000-4000-8000-000000000000");
    CHECK(uuidFromRandom(std::string(16, '\xFF')) == "ffffffff-ffff-4fff-bfff-ffffffffffff");
    CHECK(isUuid("0D2F3C1A-8b7e-4c55-a0d4-3e9b7c6d5f41"));
    CHECK_FALSE(isUuid("0d2f3c1a-8b7e-4c55-a0d4-3e9b7c6d5f4"));
    CHECK_FALSE(isUuid("0d2f3c1a-8b7e-4c55-a0d43-e9b7c6d5f41"));
    CHECK_FALSE(isUuid("0d2f3c1a-8b7e-4c55-a0d4-3e9b7c6d5g41"));
}

TEST_CASE("uuid of a name")
{
    // As Python's uuid.uuid5() gives them. The names around 40 characters meet SHA-1's block size.
    constexpr const char *kDns = "6ba7b810-9dad-11d1-80b4-00c04fd430c8";
    CHECK(uuidFromName(kDns, "") == "4ebd0208-8328-5d69-8c44-ec50939c0967");
    CHECK(uuidFromName(kDns, "baander.app") == "451b7e7a-1fcd-53b3-ae3f-4f0fd930f04f");
    CHECK(uuidFromName("6BA7B810-9DAD-11D1-80B4-00C04FD430C8", "baander.app") == "451b7e7a-1fcd-53b3-ae3f-4f0fd930f04f");
    CHECK(uuidFromName(kDns, std::string(39, 'a')) == "5824f981-4282-59d4-9716-acb6d741350e");
    CHECK(uuidFromName(kDns, std::string(40, 'a')) == "39f39c20-db47-5131-8879-62f8f67f9014");
    CHECK(uuidFromName(kDns, std::string(48, 'a')) == "7280cc42-274a-5c4a-91fc-ae23f853eeb7");
}

TEST_CASE("text")
{
    CHECK(characterCount("Bånder") == 6);
    CHECK(trimmed(" \t a b \n") == "a b");
    CHECK(trimmed("  ") == "");
    CHECK(lowered("ÆBc-1") == "Æbc-1");
    CHECK(equalsIgnoringCase("DPoP-Nonce", "dpop-nonce"));
    CHECK_FALSE(equalsIgnoringCase("a", "ab"));
    CHECK(split("a,,b", ',') == std::vector<std::string_view>{"a", "", "b"});
    CHECK(split("", ',').size() == 1);
    CHECK(join({"a", "", "b"}, " · ") == "a ·  · b");
    CHECK(joinPresent({"", "a", "", "b"}, " · ") == "a · b");
    CHECK(capitalized("queued") == "Queued");
    CHECK(capitalized("").empty());
    CHECK(beginning("a€b", 4) == "a€");
    CHECK(beginning("a€b", 3) == "a");
    CHECK(beginning("a€b", 9) == "a€b");
    CHECK(validUtf8("\xE2\x82") == "\xEF\xBF\xBD\xEF\xBF\xBD");
    CHECK(validUtf8("\xED\xA0\x80").size() == 9);
    CHECK(validUtf8("€😀") == "€😀");
    CHECK(characterCount("a€😀") == 3);
    CHECK(wholeNumber("0042") == 42);
    for (const char *text : {"", "-0", "+1", "1.0", " 1", "9223372036854775808"}) CHECK_FALSE(wholeNumber(text));
}

TEST_CASE("the initial of a name")
{
    for (const auto &[name, initial] : std::initializer_list<std::pair<const char *, const char *>>{
             {"Lily Broberg", "L"}, {"signe", "S"}, {" østen", "Ø"}, {"łódź", "Ł"}, {"ÿ", "Ÿ"}, {"žižkov", "Ž"}, {"ủa", "Ủ"}, {"якорь", "Я"},
             {"ωmega", "Ω"}, {"1984", "1"}, {"李雷", "李"}, {"မြန်မာ", "မ"}, {"🎧 Anna", "🎧"}, {"A\u030Arhus", "A\u030A"}, {"a\u030A", "A\u030A"}, {"  ", ""}, {"", ""}}) {
        CAPTURE(name);
        CHECK(initialOf(name) == initial);
    }
    CHECK(initialOf("\xE2\x82") == "\uFFFD");
    for (const char32_t letter : {U'A', U'Z', U'Æ', U'Ø', U'Å', U'É', U'Ł', U'Š', U'Ž', U'Ÿ', U'Ș', U'Ω', U'Ά', U'Ж', U'Ё'}) CHECK_MESSAGE((isCapital(letter) && !isSmall(letter)), static_cast<int>(letter));
    for (const char32_t letter : {U'a', U'z', U'æ', U'ø', U'å', U'ß', U'é', U'ł', U'š', U'ž', U'ÿ', U'ș', U'ω', U'ά', U'ς', U'ж', U'ё'}) CHECK_MESSAGE((isSmall(letter) && !isCapital(letter)), static_cast<int>(letter));
    for (const char32_t sign : {U'1', U'@', U'[', U'`', U'-', U'×', U'÷', U'“', U'海', U'ا'}) CHECK_MESSAGE((!isSmall(sign) && !isCapital(sign)), static_cast<int>(sign));
    for (const char32_t sign : {U'0', U'9', U'²', U'½', U'Ⅳ', U'٣', U'３'}) CHECK_MESSAGE(isNumeral(sign), static_cast<int>(sign));
    CHECK_FALSE(isNumeral(U'x'));
}

TEST_CASE("a name is under its letter without the marks, as the server's lists have it")
{
    for (const auto &[name, letter] : std::initializer_list<std::pair<const char *, const char *>>{
             {"Arrival", "A"}, {"zebra", "Z"}, {"Århus", "A"}, {"æble", "A"}, {"Østen", "O"}, {"Œuvres", "O"}, {"Łódź", "L"}, {"Ðe", "D"}, {"ßa", "S"},
             {"Željko", "Z"}, {"ſ", "S"}, {"À", "A"}, {"ÿ", "Y"}, {"Ștefan", "S"}, {"Ứng", "U"}, {"Ở", "O"}, {" \tBånder", "B"}, {"A\u030Arhus", "A"},
             {"Þing", "#"}, {"×", "#"}, {"Якорь", "#"}, {"李雷", "#"}, {"1984", "#"}, {"@home", "#"}, {"[", "#"}, {"", "#"}}) {
        CAPTURE(name);
        CHECK(indexLetterOf(name) == letter);
    }
}

TEST_CASE("the date of an HTTP header")
{
    CHECK(parseHttpTime("Tue, 22 Dec 2026 21:45:00 GMT") == parseIsoTime("2026-12-22T21:45:00Z"));
    CHECK(parseHttpTime("Sun, 01 Feb 2026 00:00:09 GMT") == parseIsoTime("2026-02-01T00:00:09Z"));
    for (const char *text : {"", "Tue, 22 Dec 2026 21:45:00 CET", "Tue, 31 Feb 2026 21:45:00 GMT", "Tue, 22 anF 2026 21:45:00 GMT",
                             "Tue, 22 Dec 2026 24:45:00 GMT", "Tue, 2x Dec 2026 21:45:00 GMT"}) {
        CHECK_FALSE(parseHttpTime(text));
    }
}

TEST_CASE("iso times")
{
    CHECK(isoTime(WallTime(milliseconds(0))) == "1970-01-01T00:00:00.000Z");
    CHECK(isoTime(*parseIsoTime("2026-12-22T21:45:00.125Z")) == "2026-12-22T21:45:00.125Z");
    CHECK(isoTime(*parseIsoTime("2026-12-22T21:45:00.125987+01:00")) == "2026-12-22T20:45:00.125Z");
    CHECK(isoTime(*parseIsoTime("2026-03-01T00:30:00-0130")) == "2026-03-01T02:00:00.000Z");
    CHECK(isoTime(*parseIsoTime("2026-12-22")) == "2026-12-22T00:00:00.000Z");
    CHECK(isoTime(*parseIsoTime("2026-12-22 08:05")) == "2026-12-22T08:05:00.000Z");
    for (const char *text : {"", "soon", "2026-13-01", "2026-02-30", "2026-12-22T25:00:00Z", "2026-12-22T10:00:00Zx", "2026-12-22T10:00:00+1"}) {
        CAPTURE(text);
        CHECK_FALSE(parseIsoTime(text));
    }
}
