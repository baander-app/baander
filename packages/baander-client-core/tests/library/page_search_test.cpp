#include "baander/client/library/page_search.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("the words go to the server without white space around them, and no longer than it takes them")
{
    CHECK(searchedWords("  harbour quay\n") == "harbour quay");
    CHECK(searchedWords("   ").empty());
    std::string island;
    for (int i = 0; i < 300; ++i) island += "ø";
    CHECK(searchedWords(island) == island.substr(0, 400));
}

TEST_CASE("the number of found pages stands with that of their issues, or with how many of them are shown")
{
    CHECK(foundPagesText(1, 1) == "1 page");
    CHECK(foundPagesText(9, 9) == "9 pages");
    CHECK(foundPagesText(1, 1, 1) == "1 page in 1 issue");
    CHECK(foundPagesText(8, 8, 3) == "8 pages in 3 issues");
    CHECK(foundPagesText(312, 50, 7) == "The best 50 of 312 pages. Add a word to find fewer.");
}

TEST_CASE("a search has as many terms as the server reads in it")
{
    CHECK(searchTerms("") == 0);
    CHECK(searchTerms(" , - ") == 0);
    CHECK(searchTerms("harbour") == 1);
    CHECK(searchTerms("the lamp, of the harbour") == 5);
    CHECK(searchTerms("\"the lamp\" harbour „den gamle bro“") == 3);
    CHECK(searchTerms("the \"lamp") == 2);
    CHECK(searchTerms("\"\" lamp") == 1);
    CHECK(searchTerms("Ove’s blåbær—suppe, 1949") == 5);
    CHECK(searchTerms("雪国、川端") == 2);
}
