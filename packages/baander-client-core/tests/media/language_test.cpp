#include "baander/client/media/language.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("the codes of one language compare equal")
{
    for (const char *code : {"da", "dan", "DA", " dan ", "da-DK"}) CHECK(languageOf(code) == "da");
    for (const char *code : {"de", "deu", "ger"}) CHECK(languageOf(code) == "de");
    for (const char *code : {"pt", "por", "pt-BR"}) CHECK(languageOf(code) == "pt");
    CHECK(languageOf("zh-Hans-CN") == "zh");
    CHECK(languageOf("yue") == "yue");
}

TEST_CASE("withdrawn codes and Norwegian Bokmål's three names stay readable")
{
    CHECK(languageOf("iw") == languageOf("heb"));
    CHECK(languageOf("in") == languageOf("ind"));
    CHECK(languageOf("fil") == languageOf("tgl"));
    for (const char *code : {"no", "nor", "nb", "nob"}) CHECK(languageOf(code) == "nb");
    CHECK(languageOf("nn") == languageOf("nno"));
    CHECK(languageOf("nn") != languageOf("nb"));
}

TEST_CASE("a code of no language gives nothing")
{
    for (const char *code : {"", " ", "xx", "und", "mul", "zxx", "english", "d"}) CHECK(languageOf(code).empty());
}
