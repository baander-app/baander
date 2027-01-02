#include "baander/client/library/time_in_sight.h"

#include "support/manual_host.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture
{
    test::ManualLoop clock;
    int stays = 0;
    TimeInSight look{clock.loop, [this] { ++stays; }};
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a look becomes a stay after twenty seconds, once")
{
    look.watch(40);
    clock.advance(19'999ms);
    CHECK(stays == 0);
    clock.advance(1ms);
    CHECK(stays == 1);
    clock.advance(1min);
    look.setShown(false);
    look.setShown(true);
    clock.advance(1min);
    CHECK(stays == 1);
}

TEST_CASE_FIXTURE(Fixture, "another place in sight begins anew, and the same one goes on")
{
    look.watch(40);
    clock.advance(15s);
    look.watch(40);
    clock.advance(4s);
    look.watch(41);
    clock.advance(19s);
    CHECK(stays == 0);
    look.watch(std::nullopt);
    clock.advance(1min);
    CHECK(stays == 0);
    look.watch(41);
    clock.advance(20s);
    CHECK(stays == 1);
}

TEST_CASE_FIXTURE(Fixture, "time out of sight does not count, and what was in sight before it does")
{
    look.watch(40);
    clock.advance(15s);
    look.setShown(false);
    clock.advance(1min);
    look.setShown(true);
    clock.advance(4999ms);
    CHECK(stays == 0);
    clock.advance(1ms);
    CHECK(stays == 1);

    look.setShown(false);
    look.watch(41);
    clock.advance(1min);
    CHECK(stays == 1);
    look.setShown(true);
    clock.advance(20s);
    CHECK(stays == 2);
}
