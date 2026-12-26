#include "baander/client/base/scope.h"
#include "baander/client/base/timer.h"
#include "support/manual_host.h"

#include <doctest/doctest.h>

#include <memory>
#include <string>

using namespace baander::client;
using namespace std::chrono_literals;
using baander::client::test::ManualLoop;

TEST_CASE("tasks")
{
    ManualLoop manual;
    std::string order;
    manual.loop.post([&] {
        order += 'a';
        manual.loop.post([&] { order += 'c'; });
    });
    manual.loop.post([&] { order += 'b'; });
    CHECK(order.empty());
    manual.loop.run();
    CHECK(order == "abc");
    CHECK_FALSE(manual.host.wake());
}

TEST_CASE("a task that posts itself leaves the app its turn")
{
    ManualLoop manual;
    int runs = 0;
    std::function<void()> again = [&] {
        ++runs;
        manual.loop.post(again);
    };
    manual.loop.post(again);
    manual.loop.run();
    CHECK(runs > 1);
    CHECK(manual.host.wake() == manual.loop.now());
}

TEST_CASE("a run leaves the app its turn after the time that the app has for it")
{
    ManualLoop manual;
    std::string order;
    const auto task = [&](char name, milliseconds duration) {
        return [&, name, duration] {
            order += name;
            manual.host.pass(duration);
        };
    };

    SUBCASE("with many short tasks")
    {
        for (const char name : {'a', 'b', 'c', 'd', 'e', 'f', 'g'}) manual.loop.post(task(name, 1ms));
        manual.loop.run(5ms);
        CHECK(order == "abcde");
        CHECK(manual.host.wake() == manual.loop.now());
        manual.loop.run(5ms);
        CHECK(order == "abcdefg");
        CHECK_FALSE(manual.host.wake());
    }
    SUBCASE("after one long task")
    {
        manual.loop.post(task('a', 100ms));
        manual.loop.post(task('b', 1ms));
        manual.loop.run(5ms);
        CHECK(order == "a");
        CHECK(manual.host.wake() == manual.loop.now());
    }
    SUBCASE("with a task that posts itself")
    {
        std::function<void()> again = [&] {
            order += 'a';
            manual.host.pass(2ms);
            manual.loop.post(again);
        };
        manual.loop.post(again);
        manual.loop.run(5ms);
        CHECK(order == "aaa");
        CHECK(manual.host.wake() == manual.loop.now());
    }
}

TEST_CASE("a loop that runs inside a task goes on with the tasks behind it")
{
    ManualLoop manual;
    std::string order;
    manual.loop.post([&] {
        order += '(';
        manual.loop.run();
        order += ')';
    });
    manual.loop.post([&] { order += 'x'; });
    manual.loop.run();
    CHECK(order == "(x)");
}

TEST_CASE("the app is asked to wake the loop for what waits behind a running task")
{
    ManualLoop manual;
    std::optional<MonotonicTime> wake;
    manual.loop.post([&] { wake = manual.host.wake(); });
    manual.loop.post([] {});
    manual.loop.run();
    CHECK(wake == manual.loop.now());
}

TEST_CASE("timers")
{
    ManualLoop manual;
    std::string order;
    Timer slow(manual.loop, [&] { order += 's'; });
    Timer fast(manual.loop, [&] { order += 'f'; });

    SUBCASE("run in the order they are due")
    {
        slow.start(milliseconds(20));
        fast.start(milliseconds(10));
        CHECK(manual.host.wake() == manual.loop.now() + milliseconds(10));
        manual.advance(milliseconds(9));
        CHECK(order.empty());
        CHECK(fast.remaining() == milliseconds(1));
        manual.advance(milliseconds(30));
        CHECK(order == "fs");
        CHECK_FALSE(slow.isActive());
    }
    SUBCASE("due together, in the order they were started")
    {
        slow.start(milliseconds(10));
        fast.start(milliseconds(10));
        manual.advance(milliseconds(10));
        CHECK(order == "sf");
    }
    SUBCASE("a repeating timer keeps its beat between others")
    {
        fast.repeat(milliseconds(10));
        slow.start(milliseconds(25));
        manual.advance(milliseconds(30));
        CHECK(order == "ffsf");
        fast.stop();
        manual.advance(milliseconds(100));
        CHECK(order == "ffsf");
    }
    SUBCASE("a repeating timer runs once for the time the computer slept")
    {
        fast.repeat(milliseconds(10));
        slow.start(milliseconds(15));
        manual.jump(std::chrono::hours(8));
        CHECK(order == "fs");
        manual.advance(milliseconds(9));
        CHECK(order == "fs");
        manual.advance(milliseconds(1));
        CHECK(order == "fsf");
    }
    SUBCASE("starting again replaces the time")
    {
        fast.start(milliseconds(10));
        manual.advance(milliseconds(5));
        fast.start(milliseconds(10));
        manual.advance(milliseconds(5));
        CHECK(order.empty());
        manual.advance(milliseconds(5));
        CHECK(order == "f");
    }
    SUBCASE("a timer that an earlier task stops does not run")
    {
        Timer stopper(manual.loop, [&] { slow.stop(); });
        stopper.start(milliseconds(10));
        slow.start(milliseconds(10));
        manual.advance(milliseconds(10));
        CHECK(order.empty());
    }
    SUBCASE("a waiting task runs before a timer that is due")
    {
        fast.start(milliseconds(0));
        manual.loop.post([&] { order += 't'; });
        manual.settle();
        CHECK(order == "tf");
    }
}

TEST_CASE("a timer may delete itself")
{
    ManualLoop manual;
    int runs = 0;
    std::unique_ptr<Timer> timer;
    timer = std::make_unique<Timer>(manual.loop, [&] {
        ++runs;
        timer.reset();
    });
    timer->repeat(milliseconds(10));
    manual.advance(milliseconds(50));
    CHECK(runs == 1);
}

TEST_CASE("signals")
{
    auto signal = std::make_unique<Signal<int>>();
    std::string order;

    SUBCASE("a listener hears what is sent while it is connected")
    {
        auto connection = signal->connect([&](int value) { order += std::to_string(value); });
        (*signal)(1);
        connection.disconnect();
        (*signal)(2);
        CHECK(order == "1");
    }
    SUBCASE("a listener that disconnects itself or the next one")
    {
        Connection self;
        Connection next;
        self = signal->connect([&](int) {
            order += 'a';
            self.disconnect();
            next.disconnect();
        });
        next = signal->connect([&](int) { order += 'b'; });
        const auto last = signal->connect([&](int) { order += 'c'; });
        (*signal)(1);
        (*signal)(2);
        CHECK(order == "acc");
    }
    SUBCASE("a listener that deletes the sender is the last one called")
    {
        const auto first = signal->connect([&](int) {
            order += 'a';
            signal.reset();
        });
        const auto second = signal->connect([&](int) { order += 'b'; });
        (*signal)(1);
        CHECK(order == "a");
    }
    SUBCASE("a listener that connects another one is not followed by it")
    {
        Connection inner;
        const auto outer = signal->connect([&](int) {
            order += 'a';
            inner = signal->connect([&](int) { order += 'b'; });
        });
        (*signal)(1);
        CHECK(order == "a");
    }
}

TEST_CASE("a scope ends the callbacks made through it")
{
    ManualLoop manual;
    Signal<int> signal;
    int heard = 0;
    auto scope = std::make_unique<Scope>();
    const auto callback = scope->callback([&](int value) { heard += value; });
    scope->connect(signal, [&](int value) { heard += value; });
    scope->post(manual.loop, [&] { heard += 100; });

    SUBCASE("while it lives they run")
    {
        auto answer = callback;
        answer(1);
        signal(10);
        manual.settle();
        CHECK(heard == 111);
    }
    SUBCASE("after its end they do nothing")
    {
        scope.reset();
        auto answer = callback;
        answer(1);
        signal(10);
        manual.settle();
        CHECK(heard == 0);
    }
    SUBCASE("after a restart only new ones run")
    {
        scope->restart();
        auto answer = callback;
        answer(1);
        signal(10);
        manual.settle();
        auto fresh = scope->callback([&] { heard = 5; });
        fresh();
        CHECK(heard == 5);
    }
}

TEST_CASE("a stopped loop runs nothing more")
{
    ManualLoop manual;
    std::string order;
    Timer held(manual.loop, [&] { order += 't'; });
    manual.loop.post([&] {
        order += 'a';
        manual.loop.stop();
        manual.loop.post([&] { order += 'c'; });
        held.start(1ms);
    });
    // Its task owns a timer, which stops itself when the task goes.
    auto owned = std::make_shared<Timer>(manual.loop, [&] { order += 'o'; });
    owned->start(5ms);
    manual.loop.post([&order, owned = std::move(owned)] { order += 'b'; });
    manual.advance(10ms);
    CHECK(order == "a");
    CHECK_FALSE(manual.loop.nextDue());
}

TEST_CASE("a random time stays below its limit")
{
    ManualLoop clock;
    CHECK(clock.loop.randomBelow(0ms) == 0ms);
    bool varies = false;
    for (int i = 0; i < 50; ++i) {
        const milliseconds time = clock.loop.randomBelow(100ms);
        CHECK(time >= 0ms);
        CHECK(time < 100ms);
        varies = varies || time != clock.loop.randomBelow(100ms);
    }
    CHECK(varies);
}
