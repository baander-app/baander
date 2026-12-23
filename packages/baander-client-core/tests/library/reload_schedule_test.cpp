#include "baander/client/library/reload_schedule.h"

#include "library/live_data_fixture.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        schedule.follow({"playlists"});
        schedule.setShown(true);
        listener.connect(schedule.newerHeldChanged, [this] { newer.push_back(schedule.isNewerHeld()); });
    }

    /** Goes live and lets the read that follows from it end. */
    void becomeCurrent()
    {
        goLive();
        pass(100ms);
        REQUIRE(reads == 1);
        schedule.ended(true);
        pass(10s);
        reads = 0;
    }

    int reads = 0;
    std::vector<bool> newer;
    ReloadSchedule schedule{clock.loop, live, [this] {
        ++reads;
        schedule.started();
    }};
    Scope listener;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "the changes of one operation are one read")
{
    becomeCurrent();
    change("playlists");
    pass(60ms);
    change("playlists");
    pass(39ms);
    CHECK(reads == 0);
    pass(1ms);
    CHECK(reads == 1);
    schedule.ended(true);
    pass(60s);
    CHECK(reads == 1);

    change("notifications");
    pass(60s);
    CHECK(reads == 1);
}

TEST_CASE_FIXTURE(Fixture, "data that no screen shows is read at a longer distance until one does")
{
    becomeCurrent();
    change("playlists");
    pass(100ms);
    REQUIRE(reads == 1);
    schedule.setDistance(30s);
    schedule.ended(true);
    change("playlists");
    pass(29s);
    CHECK(reads == 1);
    SUBCASE("when the time has come") { pass(1s); }
    SUBCASE("when a screen shows it")
    {
        schedule.setDistance(500ms);
        pass(100ms);
    }
    CHECK(reads == 2);
}

TEST_CASE_FIXTURE(Fixture, "reads in a burst keep a distance and a change during a read leads to another")
{
    becomeCurrent();
    change("playlists");
    pass(100ms);
    REQUIRE(reads == 1);
    change("playlists");
    pass(200ms);
    CHECK(reads == 1);
    schedule.ended(true);
    pass(299ms);
    CHECK(reads == 1);
    pass(1ms);
    CHECK(reads == 2);
}

TEST_CASE_FIXTURE(Fixture, "a screen that is not shown reads once when it is")
{
    becomeCurrent();
    schedule.setShown(false);
    change("playlists");
    pass(5s);
    change("playlists");
    pass(5s);
    CHECK(reads == 0);
    schedule.setShown(true);
    pass(100ms);
    CHECK(reads == 1);
    schedule.ended(true);
    pass(60s);
    CHECK(reads == 1);
}

TEST_CASE_FIXTURE(Fixture, "nothing is read before the server has confirmed the session")
{
    schedule.expire();
    clock.advance(1min);
    CHECK(reads == 0);
    goLive();
    pass(100ms);
    CHECK(reads == 1);
}

TEST_CASE_FIXTURE(Fixture, "a held screen says that there is newer data and reads it afterwards")
{
    becomeCurrent();
    schedule.setHeld(true);
    CHECK_FALSE(schedule.isNewerHeld());
    change("playlists");
    pass(5s);
    CHECK(reads == 0);
    CHECK(newer == std::vector{true});
    schedule.setHeld(false);
    pass(100ms);
    CHECK(reads == 1);
    CHECK(newer == std::vector{true, false});

    schedule.dropped();
    pass(500ms);
    CHECK(reads == 2);
}

TEST_CASE_FIXTURE(Fixture, "a failed read is repeated with a growing delay")
{
    becomeCurrent();
    change("playlists");
    pass(100ms);
    REQUIRE(reads == 1);
    int expected = 1;
    for (const seconds delay : {1s, 2s, 4s, 8s, 16s, 30s, 30s}) {
        schedule.ended(false);
        pass(delay - 1ms);
        CHECK(reads == expected);
        pass(1ms);
        CHECK(reads == ++expected);
    }
    schedule.ended(false, 90s);
    pass(89s);
    CHECK(reads == expected);
    pass(1s);
    CHECK(reads == ++expected);
    schedule.ended(true);

    change("playlists");
    pass(500ms);
    REQUIRE(reads == ++expected);
    schedule.ended(false);
    pass(1s);
    CHECK(reads == ++expected);
}

TEST_CASE_FIXTURE(Fixture, "data without announcements is read at its interval while it is shown")
{
    becomeCurrent();
    schedule.sampleEvery(10s);
    pass(10s + 99ms);
    CHECK(reads == 0);
    pass(1ms);
    CHECK(reads == 1);
    pass(1min);
    CHECK(reads == 1);
    schedule.ended(true);
    pass(10s + 100ms);
    CHECK(reads == 2);
    schedule.ended(true);

    schedule.setShown(false);
    pass(1min);
    CHECK(reads == 2);
    schedule.setShown(true);
    pass(100ms);
    CHECK(reads == 3);
    schedule.ended(true);

    // The account may not follow this data, so the server would refuse the read.
    schedule.follow({"admin-alerts"});
    pass(1min);
    CHECK(reads == 3);
}

TEST_CASE_FIXTURE(Fixture, "data without a family is read again without a live session too")
{
    schedule.follow({});
    schedule.sampleEvery(5s);
    clock.advance(4999ms);
    CHECK(reads == 0);
    clock.advance(1ms + 100ms);
    CHECK(reads == 1);
    schedule.ended(true);
    clock.advance(5s + 100ms);
    CHECK(reads == 2);
    schedule.ended(false);
    clock.advance(1s);
    CHECK(reads == 3);
    schedule.ended(true);

    schedule.setShown(false);
    clock.advance(1min);
    CHECK(reads == 3);
    schedule.setShown(true);
    clock.advance(100ms);
    CHECK(reads == 4);
}
