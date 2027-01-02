// SPDX-License-Identifier: Apache-2.0
#include "registry/transport.hpp"
#include <boost/asio.hpp>
#include <atomic>
#include <fstream>
#include <iostream>
#include <list>
#include <optional>
#include <thread>

namespace {
namespace asio = boost::asio;
using namespace std::chrono_literals;

// A scripted set of requests against one pool. All times are milliseconds after the start. Each
// request selects its own name, which shows the upstream their order, and prints one JSON line
// when it ends.
struct Script {
    asio::io_context &context;
    registry::DatabasePool &pool;
    const std::chrono::steady_clock::time_point start = std::chrono::steady_clock::now();
    std::list<asio::cancellation_signal> cancellations{};

    asio::awaitable<void> at(const registry::Json &milliseconds) {
        asio::steady_timer timer(context, start + milliseconds.get<unsigned>() * 1ms);
        co_await timer.async_wait(asio::use_awaitable);
    }
    asio::awaitable<void> send(std::string name, asio::awaitable<void> departed,
                               std::optional<std::chrono::steady_clock::time_point> deadline = {}) {
        const auto began = std::chrono::steady_clock::now();
        registry::Json line{{"name", name}, {"status", 200}, {"error", nullptr}};
        try {
            const registry::DatabaseRequest request{
                "/db/query?level=linearizable&associative",
                registry::Json::array({"SELECT '" + name + "'"})};
            co_await pool.request(request, deadline, std::move(departed));
        } catch (const registry::Failure &failure) {
            line["status"] = failure.status;
            line["error"] = failure.what();
        }
        line["ms"] = (std::chrono::steady_clock::now() - began) / 1ms;
        std::cout << line.dump() << '\n';
    }
    asio::awaitable<void> client(registry::Json step) {
        co_await at(step.at("at"));
        std::optional<std::chrono::steady_clock::time_point> deadline;
        if (step.contains("deadline"))
            deadline = start + step["deadline"].get<unsigned>() * 1ms;
        co_await send(step.at("name"),
                      step.contains("departs") ? at(step["departs"]) : asio::awaitable<void>(),
                      deadline);
        // Nothing runs between the end of the first request and the start of this one.
        if (step.contains("then"))
            co_await send(step["then"], {});
    }
    asio::awaitable<void> cancel(asio::cancellation_signal &signal, registry::Json time) {
        co_await at(time);
        signal.emit(asio::cancellation_type::terminal);
    }
    asio::awaitable<void> end(registry::Json step) {
        co_await at(step.at("at"));
        if (step.value("drain", false))
            pool.drain();
        else if (step.contains("refuse"))
            pool.refuse_waiting("Refused by the script.");
        else
            pool.stop();
    }
    void run(const registry::Json &config) {
        const auto report = [](std::exception_ptr error) {
            if (error)
                std::cout << "{\"error\":\"fixture-error\"}\n";
        };
        for (const auto &step : config.at("requests")) {
            auto &signal = cancellations.emplace_back();
            asio::co_spawn(context, client(step),
                           asio::bind_cancellation_slot(signal.slot(), report));
            if (step.contains("cancelled"))
                asio::co_spawn(context, cancel(signal, step["cancelled"]), report);
        }
        if (config.contains("end"))
            asio::co_spawn(context, end(config["end"]), report);
        context.run();
    }
};
} // namespace

int main(int argc, char **argv) {
    if (argc != 3)
        return 2;
    try {
        std::ifstream input(argv[1]);
        const auto config = registry::Json::parse(input);
        boost::asio::io_context context(1);
        registry::DatabaseConfig database;
        database.endpoints = {{config.at("url"), "127.0.0.1"}};
        for (const auto &url : config.value("additionalUrls", registry::Json::array()))
            database.endpoints.push_back({url, "127.0.0.1"});
        database.ca_file = config.at("ca");
        database.client_certificate = config.at("certificate");
        database.client_key = config.at("key");
        database.username = "registry";
        database.password_file = config.at("passwordFile");
        database.deadline = std::chrono::milliseconds(config.value("deadlineMs", 500));
        database.connections = config.value("connections", 1u);
        database.waiting_requests = config.value("waitingRequests", 0u);
        registry::DatabasePool pool(context, database);
        if (config.contains("requests")) {
            Script{context, pool}.run(config);
            return 0;
        }
        const auto count = std::stoi(argv[2]);
        if (count == 0 || count < -64 || count > 64)
            return 2;
        const auto rotation = config.value("rotateOnError", false);
        const auto launch = [&] {
            boost::asio::co_spawn(
                context,
                [&pool, &context, count, rotation]() -> boost::asio::awaitable<void> {
                    for (int attempt = 0; attempt < (count < 0 ? -count : 1); ++attempt) {
                        try {
                            registry::DatabaseRequest request{
                                "/db/query?level=linearizable&associative",
                                registry::Json::array({"SELECT 1"})};
                            registry::Registration registration;
                            if (rotation) {
                                registration = registry::validate_registration(
                                    {{"publicId", "rotation-fixture"},
                                     {"url", "https://rotation.baander.app"},
                                     {"name", "Rotation fixture"},
                                     {"version", "1.0.0"},
                                     {"apiKey", std::string(64, 'a')}});
                                request = attempt == 0
                                              ? registry::register_request(registration, 2000)
                                              : registry::lookup_request(registration.public_id);
                            }
                            const auto response = co_await pool.request(std::move(request));
                            if (rotation) {
                                [[maybe_unused]] const auto decoded =
                                    attempt == 0 ? registry::register_result(
                                                       registration, response.status, response.body)
                                                 : registry::lookup_result(response.status,
                                                                           response.body, 3000);
                            } else {
                                registry::validate_database_result(response.status, response.body,
                                                                   1);
                            }
                            std::cout << response.status << '\n';
                        } catch (const registry::Failure &failure) {
                            std::cout << failure.status << '\n';
                        }
                        if (count < 0) {
                            boost::asio::steady_timer delay(context,
                                                            std::chrono::milliseconds(300));
                            co_await delay.async_wait(boost::asio::use_awaitable);
                        }
                    }
                    co_return;
                },
                [](std::exception_ptr error) {
                    if (error)
                        std::cout << "fixture-error\n";
                });
        };
        if (count > 1) {
            // Producers submit concurrently, then join before the sole pool runner.
            std::atomic<bool> failed{false};
            {
                std::vector<std::jthread> producers;
                for (int i = 0; i < count; ++i)
                    producers.emplace_back([&] {
                        try {
                            boost::asio::post(context, launch);
                        } catch (const std::exception &) {
                            failed.store(true, std::memory_order_relaxed);
                        }
                    });
            }
            if (failed.load(std::memory_order_relaxed))
                return 2;
            context.run();
        } else {
            for (int i = 0; i < (count < 0 ? 1 : count); ++i)
                launch();
            context.run();
        }
        return 0;
    } catch (const std::exception &) {
        std::cerr << "Invalid transport fixture configuration.\n";
        return 2;
    }
}
