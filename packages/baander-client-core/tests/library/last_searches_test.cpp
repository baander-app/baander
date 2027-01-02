#include "baander/client/library/last_searches.h"

#include "app/signed_in_member.h"
#include "support/fake_storage.h"
#include "support/live_fixture.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

struct Fixture : test::LiveFixture
{
    test::SignedInMember member{api};
    test::FakeStorage storage;
    test::FakeLog log;
    LastSearches searches{storage, log, member};
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "the last ten searches are kept, each once and the last one first")
{
    for (int number = 1; number <= 11; ++number) searches.remember("harbour " + std::to_string(number));
    searches.remember("harbour 5");
    searches.remember("");
    REQUIRE(searches.words().size() == 10);
    CHECK(searches.words().at(0) == "harbour 5");
    CHECK(searches.words().at(1) == "harbour 11");
    CHECK(searches.words().at(9) == "harbour 2");

    LastSearches again(storage, log, member);
    CHECK(again.words() == searches.words());
}

TEST_CASE_FIXTURE(Fixture, "each account has its own, and can forget them")
{
    searches.remember("harbour library");
    member.become("user_ove");
    CHECK(searches.words().empty());
    searches.remember("lighthouse");
    searches.forget();
    CHECK(searches.words().empty());
    member.become("user_anna");
    CHECK(searches.words() == std::vector<std::string>{"harbour library"});
}

TEST_CASE_FIXTURE(Fixture, "the same words once more tell nothing")
{
    int told = 0;
    const Connection watch = searches.changed.connect([&told] { ++told; });
    searches.forget();
    searches.remember("harbour library");
    searches.remember("harbour library");
    CHECK(told == 1);
}
