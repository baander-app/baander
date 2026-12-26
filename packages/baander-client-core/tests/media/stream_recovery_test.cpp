#include "baander/client/media/stream_recovery.h"

#include "support/manual_host.h"

#include <doctest/doctest.h>

#include <memory>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;
using Cause = StreamRecovery::Cause;

namespace {

struct Fixture
{
    explicit Fixture(milliseconds patience = StreamRecovery::kPatience)
        : recovery(std::make_unique<StreamRecovery>(clock.loop, [this](std::function<void(bool)> done) { probes.push_back(std::move(done)); }, patience))
    {
        scope.connect(recovery->workingChanged, [this] { ++changes; });
        scope.connect(recovery->loadRequested, [this](double position) { loads.push_back(position); });
        scope.connect(recovery->sourceFailed, [this](double position) { failures.push_back(position); });
        scope.connect(recovery->gaveUp, [this] { gaveUp = true; });
    }

    void answer(bool answers) { probes.back()(answers); }

    /** Refuses each probe until the recovery gives up, and returns the time that took. */
    milliseconds refuseAll()
    {
        const MonotonicTime start = clock.loop.now();
        while (!gaveUp) {
            const std::size_t before = probes.size();
            answer(false);
            while (probes.size() == before && !gaveUp) clock.advance(10ms);
        }
        return clock.loop.now() - start;
    }

    test::ManualLoop clock;
    std::vector<std::function<void(bool)>> probes;
    std::unique_ptr<StreamRecovery> recovery;
    int changes = 0;
    std::vector<double> loads;
    std::vector<double> failures;
    bool gaveUp = false;
    Scope scope;
};

} // namespace

TEST_CASE("a source that fails while the server answers ends the recovery")
{
    Fixture f;
    f.recovery->interrupted(Cause::Failure, 60);
    CHECK(f.recovery->isWorking());
    CHECK(f.probes.size() == 1);
    f.answer(true);
    CHECK(f.failures == std::vector{60.0});
    CHECK_FALSE(f.recovery->isActive());
    CHECK(f.changes == 2);
    CHECK(f.loads.empty());
}

TEST_CASE("after an outage the source is tried again, and only then its failure counts")
{
    Fixture f;
    f.recovery->interrupted(Cause::Failure, 60);
    f.answer(false);
    f.clock.advance(1s);
    REQUIRE(f.probes.size() == 2);
    f.answer(true);
    CHECK(f.loads == std::vector{60.0});
    // The held position stays, wherever the new load failed.
    f.recovery->interrupted(Cause::Failure, 0);
    f.answer(true);
    CHECK(f.failures == std::vector{60.0});
}

TEST_CASE("a stall loads again at once, and later ones after a pause")
{
    Fixture f;
    f.recovery->interrupted(Cause::Stall, 60);
    f.answer(true);
    CHECK(f.loads.size() == 1);
    f.recovery->interrupted(Cause::Stall, 60);
    f.answer(true);
    CHECK(f.loads.size() == 1);
    f.clock.advance(1s);
    CHECK(f.loads.size() == 2);
}

TEST_CASE("progress holds off the limit of a load")
{
    Fixture f;
    f.recovery->interrupted(Cause::Stall, 60);
    f.answer(true);
    for (int part = 0; part < 5; ++part) {
        f.clock.advance(9s);
        f.recovery->progressed();
    }
    CHECK(f.probes.size() == 1);
    f.clock.advance(10s);
    CHECK(f.probes.size() == 2);
}

TEST_CASE("a probe without an answer counts as an outage, and its late answer is ignored")
{
    Fixture f;
    f.recovery->interrupted(Cause::Failure, 60);
    f.clock.advance(5s);
    f.answer(true);
    CHECK(f.failures.empty());
    CHECK(f.loads.empty());
    f.clock.advance(1s);
    CHECK(f.probes.size() == 2);
}

TEST_CASE("the pauses double up to fifteen seconds, and the recovery gives up after two minutes")
{
    Fixture f;
    f.recovery->interrupted(Cause::Failure, 60);
    const milliseconds duration = f.refuseAll();
    CHECK(duration >= 120s);
    CHECK(duration < 121s);
    // With pauses of half to all of 1, 2, 4, 8 and then 15 s.
    CHECK(f.probes.size() >= 11);
    CHECK(f.probes.size() <= 19);
    CHECK(f.recovery->isActive());
    CHECK_FALSE(f.recovery->isWorking());
    CHECK(f.changes == 2);
    CHECK(f.loads.empty());
}

TEST_CASE("an app can wait longer than two minutes")
{
    Fixture f(10min);
    f.recovery->interrupted(Cause::Failure, 60);
    const milliseconds duration = f.refuseAll();
    CHECK(duration >= 10min);
    CHECK(duration < 10min + 1s);
}

TEST_CASE("another connection ends a pause at once, and what failed before it counts as an outage")
{
    Fixture f(10min);
    SUBCASE("during a pause")
    {
        f.recovery->interrupted(Cause::Failure, 60);
        for (int refused = 0; refused < 6; ++refused) {
            f.answer(false);
            f.clock.advance(15s);
        }
        f.answer(false);
        const std::size_t before = f.probes.size();
        f.recovery->networkChanged();
        CHECK(f.probes.size() == before + 1);
        // The pauses begin anew too.
        f.answer(false);
        f.clock.advance(1s);
        CHECK(f.probes.size() == before + 2);
    }
    SUBCASE("during a question that the old connection swallowed")
    {
        f.recovery->interrupted(Cause::Failure, 60);
        f.recovery->networkChanged();
        CHECK(f.probes.size() == 2);
    }
    SUBCASE("before the source failed")
    {
        f.recovery->networkChanged();
        CHECK_FALSE(f.recovery->isActive());
        f.recovery->interrupted(Cause::Failure, 60);
    }
    f.answer(true);
    CHECK(f.loads == std::vector{60.0});
    CHECK(f.failures.empty());
    // The next failure happened on the new connection.
    f.recovery->interrupted(Cause::Failure, 60);
    f.answer(true);
    CHECK(f.failures == std::vector{60.0});
}

TEST_CASE("another connection starts nothing that was paused or given up")
{
    Fixture f;
    f.recovery->interrupted(Cause::Failure, 60);
    SUBCASE("paused") { f.recovery->pause(); }
    SUBCASE("given up") { f.refuseAll(); }
    const std::size_t before = f.probes.size();
    f.recovery->networkChanged();
    f.clock.advance(1min);
    CHECK(f.probes.size() == before);
    CHECK(f.loads.empty());
}

TEST_CASE("a recovery that gave up starts again at the held position")
{
    Fixture f;
    f.recovery->interrupted(Cause::Failure, 60);
    f.refuseAll();
    CHECK(f.recovery->pause());
    CHECK(f.recovery->moveTo(75));
    CHECK(f.loads.empty());
    f.gaveUp = false;
    CHECK(f.recovery->resume());
    CHECK(f.loads == std::vector{75.0});
    f.recovery->interrupted(Cause::Failure, 0);
    CHECK(f.refuseAll() >= 120s);
}

TEST_CASE("the time the computer slept does not count against the two minutes")
{
    Fixture f;
    f.recovery->interrupted(Cause::Failure, 60);

    SUBCASE("asleep during a pause")
    {
        f.answer(false);
        f.clock.jump(8h);
        CHECK(f.probes.size() == 2);
    }
    SUBCASE("asleep during a probe")
    {
        f.clock.jump(8h);
        f.clock.advance(1s);
        CHECK(f.probes.size() == 2);
    }
    SUBCASE("asleep during a load")
    {
        f.answer(false);
        f.clock.advance(1s);
        f.answer(true);
        CHECK(f.loads.size() == 1);
        f.clock.jump(8h);
        CHECK(f.probes.size() == 3);
    }
    SUBCASE("progress after the sleep")
    {
        f.answer(false);
        f.clock.advance(1s);
        f.answer(true);
        // The app hears of the transfer before the loop runs its timers.
        f.clock.host.wakeAt(std::nullopt);
        f.clock.jump(8h);
        f.recovery->progressed();
        f.clock.advance(10s);
        CHECK(f.probes.size() == 3);
    }

    CHECK_FALSE(f.gaveUp);
    CHECK(f.refuseAll() > 90s);
}

TEST_CASE("the member pauses, seeks and stops while the track recovers")
{
    Fixture f;
    CHECK_FALSE(f.recovery->pause());
    CHECK_FALSE(f.recovery->resume());
    CHECK_FALSE(f.recovery->moveTo(1));

    f.recovery->interrupted(Cause::Failure, 60);
    CHECK(f.recovery->pause());
    CHECK_FALSE(f.recovery->isWorking());
    f.answer(true);
    CHECK(f.failures.empty());
    f.recovery->interrupted(Cause::Failure, 10);
    CHECK(f.recovery->position() == 60);

    f.recovery->resume();
    f.recovery->moveTo(80);
    CHECK(f.loads == std::vector{60.0, 80.0});

    f.recovery->cancel();
    f.clock.advance(10min);
    CHECK(f.probes.size() == 1);
    CHECK_FALSE(f.recovery->isActive());
}

TEST_CASE("a probe may answer inside its call")
{
    test::ManualLoop clock;
    int probes = 0;
    StreamRecovery recovery(clock.loop, [&probes](const std::function<void(bool)> &done) { done(++probes > 1); });
    int loads = 0;
    const Connection connection = recovery.loadRequested.connect([&loads](double) { ++loads; });
    recovery.interrupted(Cause::Failure, 60);
    CHECK(loads == 0);
    clock.advance(1s);
    CHECK(loads == 1);
}

TEST_CASE("a listener may delete the recovery or end it")
{
    Fixture f;
    SUBCASE("deletes it")
    {
        f.scope.connect(f.recovery->workingChanged, [&f] { f.recovery.reset(); });
        f.recovery->interrupted(Cause::Failure, 60);
        CHECK(f.recovery == nullptr);
    }
    SUBCASE("ends it")
    {
        f.scope.connect(f.recovery->workingChanged, [&f] { f.recovery->cancel(); });
        f.recovery->interrupted(Cause::Failure, 60);
        CHECK_FALSE(f.recovery->isActive());
    }
    CHECK(f.probes.empty());
}
