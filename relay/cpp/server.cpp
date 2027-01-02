// SPDX-License-Identifier: Apache-2.0
#include "registry/http_headers.hpp"
#include "registry/http_limits.hpp"
#include "registry/transport.hpp"
#include <algorithm>
#include <array>
#include <boost/asio.hpp>
#include <boost/asio/ssl.hpp>
#include <boost/beast.hpp>
#include <boost/beast/ssl.hpp>
#include <csignal>
#include <fstream>
#include <iostream>
#include <memory>
#include <set>
#include <sstream>
#include <string_view>
#include <utility>

namespace registry {
namespace asio = boost::asio;
namespace beast = boost::beast;
namespace http = beast::http;
namespace ssl = asio::ssl;
using tcp = asio::ip::tcp;

// One line per state change on stderr, which the container runtime collects. Requests are
// never logged, so the log neither grows with traffic nor carries request data.
void log_state(std::string_view line) { std::cerr << line << '\n'; }

// Half of the sessions may hold a database connection or wait for one. The other half stays free
// for requests that need neither, such as /health: a slow database must not fill every session,
// because the listener then closes new connections unanswered.
DatabaseConfig with_queue(DatabaseConfig database, std::size_t sessions) {
    database.waiting_requests = std::max(sessions / 2, database.connections) - database.connections;
    return database;
}

struct Server {
    struct Session;
    asio::io_context &context;
    ssl::context tls{ssl::context::tls_server};
    tcp::acceptor acceptor;
    std::size_t maximum_sessions;
    DatabasePool database;
    std::set<std::shared_ptr<Session>> sessions;
    Json schema_snapshot;
    std::string enrollment_key;
    bool initialized = false;
    bool schema_bootstrapped = false;
    // Bumped on every incompatible answer, so a probe that started earlier cannot
    // restore readiness after it.
    std::uint64_t readiness_generation = 0;
    asio::steady_timer retry_timer;
    asio::cancellation_signal readiness_cancellation;
    asio::steady_timer shutdown_timer;
    const std::chrono::milliseconds shutdown_grace;
    bool stopping = false;
    double tokens;
    const double rate;
    const double burst;
    std::chrono::steady_clock::time_point last_token = std::chrono::steady_clock::now();
    const std::chrono::milliseconds deadline;

    Server(asio::io_context &context, const Json &config, DatabaseConfig database_config)
        : context(context), acceptor(context),
          maximum_sessions(config.value("maximumSessions", 64u)),
          database(context, with_queue(std::move(database_config), maximum_sessions)),
          retry_timer(context), shutdown_timer(context),
          shutdown_grace(config.value("shutdownGraceMs", 5000)),
          tokens(config.value("burst", 200.0)), rate(config.value("requestsPerSecond", 200.0)),
          burst(config.value("burst", 200.0)), deadline(config.value("deadlineMs", 2000)) {
        if (maximum_sessions < 1 || maximum_sessions > 256 || rate < 1 || rate > 10000 ||
            burst < 1 || burst > 10000 || deadline.count() < 50 || deadline.count() > 10000 ||
            shutdown_grace.count() < 50 || shutdown_grace.count() > 10000)
            throw std::invalid_argument("Invalid bounded API configuration.");
        std::ifstream enrollment_file(config.at("enrollmentKeyFile").get<std::string>(),
                                      std::ios::binary);
        enrollment_key.resize(4097);
        enrollment_file.read(enrollment_key.data(),
                             static_cast<std::streamsize>(enrollment_key.size()));
        enrollment_key.resize(static_cast<std::size_t>(enrollment_file.gcount()));
        // `openssl rand -hex 32` ends the file with a newline. The floor is measured without
        // it, and it stays key material: the issuer signs with every byte of the file.
        std::string_view measured(enrollment_key);
        if (measured.ends_with('\n'))
            measured.remove_suffix(1);
        if (!enrollment_file.is_open() || enrollment_file.bad() || enrollment_key.size() > 4096 ||
            !holds_256_bits(measured))
            throw std::invalid_argument("Invalid enrollment key file.");
        restrict_tls(tls);
        tls.use_certificate_chain_file(config.at("certificate"));
        tls.use_private_key_file(config.at("key"), ssl::context::pem);
        if (SSL_CTX_check_private_key(tls.native_handle()) != 1)
            throw std::invalid_argument("API certificate does not match key.");
        const auto port = config.value("port", 9502u);
        if (port < 1 || port > 65535)
            throw std::invalid_argument("Invalid API port.");
        tcp::endpoint endpoint(asio::ip::make_address(config.value("address", "127.0.0.1")),
                               static_cast<unsigned short>(port));
        acceptor.open(endpoint.protocol());
        acceptor.set_option(tcp::acceptor::reuse_address(true));
        acceptor.bind(endpoint);
        acceptor.listen(128);
    }
    bool admit() {
        const auto now = std::chrono::steady_clock::now();
        tokens = std::min(burst,
                          tokens + std::chrono::duration<double>(now - last_token).count() * rate);
        last_token = now;
        if (tokens < 1)
            return false;
        tokens -= 1;
        return true;
    }
    static std::int64_t now_ms() {
        return std::chrono::duration_cast<std::chrono::milliseconds>(
                   std::chrono::system_clock::now().time_since_epoch())
            .count();
    }
    asio::awaitable<Json> route(const http::request<http::string_body> &request,
                                std::chrono::steady_clock::time_point database_deadline,
                                asio::awaitable<void> departed) {
        const std::string target(request.target());
        if (request.method() == http::verb::get && target == "/health")
            co_return Json{{"data", {{"alive", true}}}};
        if (!admit())
            throw Failure(429, "Request rate exceeded.");
        if (request.method() == http::verb::get && target == "/ready") {
            if (!schema_bootstrapped)
                throw Failure(503, "Registry schema is not ready.");
            co_await probe_readiness(database_deadline, std::move(departed));
            co_return Json{{"data", {{"ready", true}}}};
        }
        if (!initialized)
            throw Failure(503, "Registry schema is not ready.");
        if (request.method() == http::verb::post && target == "/api/servers/register") {
            const auto registration =
                validate_registration(parse_json_body(request.body(), request_body_limit, 8));
            const auto timestamp = now_ms();
            std::string enrollment;
            unsigned enrollment_headers = 0;
            for (const auto &header : request) {
                if (beast::iequals(header.name_string(), header_name(BaanderHeader::Enrollment))) {
                    enrollment = std::string(header.value());
                    ++enrollment_headers;
                }
            }

            const bool allowed =
                enrollment_headers == 1 &&
                validate_enrollment(registration, enrollment, enrollment_key, timestamp);
            auto result =
                co_await database.request(register_request(registration, timestamp, allowed),
                                          database_deadline, std::move(departed));
            co_return register_result(registration, result.status, result.body);
        }
        const std::string prefix = "/api/servers/";
        if (request.method() == http::verb::get && target.starts_with(prefix)) {
            auto result = co_await database.request(lookup_request(target.substr(prefix.size())),
                                                    database_deadline, std::move(departed));
            co_return lookup_result(result.status, result.body, now_ms());
        }
        throw Failure(404, "Route not found.");
    }
    // False once stop() has begun; stop() cancels a pending wait.
    asio::awaitable<bool> retry_after_one_second() {
        if (stopping)
            co_return false;
        retry_timer.expires_after(std::chrono::seconds(1));
        boost::system::error_code error;
        co_await retry_timer.async_wait(asio::redirect_error(asio::use_awaitable, error));
        co_return !error && !stopping;
    }
    // Writes the schema at startup, retrying each second. Afterwards it only reads: while
    // readiness is lost it probes once a second, so recovery needs no client.
    asio::awaitable<void> maintain_readiness() {
        while (!schema_bootstrapped) {
            try {
                auto result = co_await database.request(schema_request());
                validate_schema_result(result.status, result.body);
                schema_snapshot = result.body["results"][3];
                initialized = true;
                schema_bootstrapped = true;
            } catch (const std::exception &) {
            }
            if (!schema_bootstrapped && !co_await retry_after_one_second())
                co_return;
        }
        while (co_await retry_after_one_second()) {
            if (initialized)
                continue;
            try {
                co_await probe_readiness(std::nullopt);
            } catch (const std::exception &) {
            }
        }
    }
    // Only an incompatible answer from rqlite closes the gate; a capacity, budget, deadline
    // or transport failure answers this probe with 503 and leaves the gate as it was.
    asio::awaitable<void>
    probe_readiness(std::optional<std::chrono::steady_clock::time_point> database_deadline,
                    asio::awaitable<void> departed = {}) {
        const auto generation = readiness_generation;
        try {
            const auto result = co_await database.request(readiness_request(), database_deadline,
                                                          std::move(departed));
            validate_readiness_result(schema_snapshot, result.status, result.body);
        } catch (const SchemaIncompatible &incompatible) {
            if (initialized)
                log_state(std::string("Readiness lost: ") + incompatible.what());
            // They passed the gate before it closed and must not reach this schema either.
            database.refuse_waiting("Registry schema is not ready.");
            initialized = false;
            ++readiness_generation;
            throw;
        }
        if (generation != readiness_generation)
            throw Failure(503, "Registry schema is not ready.");
        if (!initialized)
            log_state("Readiness restored.");
        initialized = true;
    }
    asio::awaitable<void> listen();
    void stop();
};
struct Server::Session : std::enable_shared_from_this<Session> {
    Server &server;
    beast::ssl_stream<beast::tcp_stream> stream;
    asio::steady_timer deadline_timer;
    std::chrono::steady_clock::time_point deadline_time;
    asio::cancellation_signal cancellation;
    bool active_request = false;
    Session(Server &server, tcp::socket socket)
        : server(server), stream(std::move(socket), server.tls), deadline_timer(server.context) {}
    void close() {
        boost::system::error_code ignored;
        beast::get_lowest_layer(stream).socket().cancel(ignored);
        beast::get_lowest_layer(stream).socket().close(ignored);
    }
    void arm_deadline() {
        deadline_time = std::chrono::steady_clock::now() + server.deadline;
        deadline_timer.expires_at(deadline_time);
        deadline_timer.async_wait(
            [weak = weak_from_this()](const boost::system::error_code &error) {
                if (!error) {
                    if (auto session = weak.lock()) {
                        session->close();
                        session->cancellation.emit(asio::cancellation_type::terminal);
                    }
                }
            });
    }
    // Completes when the client closes its connection. A client that sends more than its one
    // request is not watched any longer, so reading never goes past what the request limits allow.
    asio::awaitable<void> departed() {
        std::array<char, 1> byte;
        boost::system::error_code error;
        co_await stream.async_read_some(asio::buffer(byte),
                                        asio::redirect_error(asio::use_awaitable, error));
        if (error)
            co_return;
        asio::steady_timer never(server.context, (asio::steady_timer::time_point::max)());
        co_await never.async_wait(asio::use_awaitable);
    }
    asio::awaitable<void> run() {
        try {
            beast::get_lowest_layer(stream).expires_at(deadline_time);
            co_await stream.async_handshake(ssl::stream_base::server, asio::use_awaitable);
            auto buffer = bounded_read_buffer();
            http::request_parser<http::string_body> parser;
            parser.header_limit(request_header_limit);
            parser.body_limit(request_body_limit);
            boost::system::error_code error;
            co_await http::async_read(stream, buffer, parser,
                                      asio::redirect_error(asio::use_awaitable, error));
            unsigned status = 200;
            Json body;
            if (error) {
                status = error == http::error::body_limit ? 413 : 400;
                body = {{"error", "Invalid or oversized HTTP request."}};
            } else {
                try {
                    if (server.stopping)
                        throw Failure(503, "Registry is shutting down.");
                    active_request = true;
                    // Preserve a small bounded write budget for a known database failure.
                    // Slow TLS/headers retain the full-session transport cutoff.
                    const auto reserve =
                        std::min(std::chrono::milliseconds(100), server.deadline / 4);
                    body = co_await server.route(parser.release(), deadline_time - reserve,
                                                 departed());
                } catch (const Failure &failure) {
                    status = failure.status;
                    body = {{"error", failure.what()}};
                } catch (const std::exception &) {
                    status = 503;
                    body = {{"error", "Authoritative registry unavailable."}};
                }
            }
            http::response<http::string_body> response{static_cast<http::status>(status), 11};
            response.set(http::field::content_type, "application/json");
            response.set(http::field::cache_control, "no-store");
            if (status == 503 || status == 429)
                response.set(http::field::retry_after, "1");
            response.keep_alive(false);
            response.body() = body.dump();
            response.prepare_payload();
            // The session timer also bounds the complete
            // handshake/read/database/write lifecycle.
            beast::get_lowest_layer(stream).expires_at(deadline_time);
            co_await http::async_write(stream, response, asio::use_awaitable);
        } catch (const std::exception &) {
            // Transport disconnect/deadline errors never include credentials or
            // request bodies in logs.
        }
        deadline_timer.cancel();
        close();
        server.sessions.erase(shared_from_this());
        if (server.stopping && server.sessions.empty()) {
            server.shutdown_timer.cancel();
            server.database.stop();
        }
    }
};
asio::awaitable<void> Server::listen() {
    while (!stopping) {
        boost::system::error_code error;
        auto socket =
            co_await acceptor.async_accept(asio::redirect_error(asio::use_awaitable, error));
        if (error) {
            if (stopping)
                break;
            continue;
        }
        if (stopping) {
            socket.close(error);
            break;
        }
        if (sessions.size() >= maximum_sessions) {
            socket.close(error);
            continue; // No unbounded rejection tasks or queues.
        }
        auto session = std::make_shared<Session>(*this, std::move(socket));
        sessions.insert(session);
        session->arm_deadline();
        asio::co_spawn(context, session->run(),
                       asio::bind_cancellation_slot(session->cancellation.slot(),
                                                    [session](std::exception_ptr) {}));
    }
}
void Server::stop() {
    if (stopping)
        return;
    stopping = true;
    log_state("Registry API stopping.");
    readiness_cancellation.emit(asio::cancellation_type::terminal);
    // Nothing of a waiting request has reached the database, so its client gets a certain answer
    // now; only the requests already sent need the grace period.
    database.drain();
    boost::system::error_code ignored;
    acceptor.close(ignored);
    for (const auto &session : sessions) {
        if (!session->active_request) {
            session->close();
            session->cancellation.emit(asio::cancellation_type::terminal);
        }
    }
    if (sessions.empty()) {
        database.stop();
        return;
    }
    shutdown_timer.expires_after(shutdown_grace);
    shutdown_timer.async_wait([this](const boost::system::error_code &error) {
        if (!error) {
            database.stop();
            for (const auto &session : sessions) {
                session->close();
                session->cancellation.emit(asio::cancellation_type::terminal);
            }
        }
    });
}
} // namespace registry
int main(int argc, char **argv) {
    if (argc != 3 || std::string(argv[1]) != "--config") {
        std::cerr << "Usage: baander-registry --config PATH\n";
        return 2;
    }
    try {
        std::ifstream file(argv[2], std::ios::binary);
        std::string input(65537, '\0');
        file.read(input.data(), input.size());
        input.resize(static_cast<std::size_t>(file.gcount()));
        if (!file.is_open())
            throw std::invalid_argument("Missing configuration.");
        const auto config = registry::parse_json_body(input, 65536, 8);
        const auto &database = config.at("database");
        registry::DatabaseConfig db;
        for (const auto &endpoint : database.at("endpoints"))
            db.endpoints.push_back({endpoint.at("url"), endpoint.value("connectAddress", "")});
        db.ca_file = database.at("ca");
        db.client_certificate = database.at("certificate");
        db.client_key = database.at("key");
        db.username = database.at("username");
        db.password_file = database.at("passwordFile");
        db.connections = database.value("connections", 8u);
        db.deadline = std::chrono::milliseconds(database.value("deadlineMs", 2000));
        boost::asio::io_context context(1);
        registry::Server server(context, config.at("api"), std::move(db));
        std::ostringstream listening;
        listening << "Registry API listening on " << server.acceptor.local_endpoint() << '.';
        registry::log_state(listening.str());
        boost::asio::signal_set signals(context, SIGINT, SIGTERM);
        signals.async_wait([&server](const boost::system::error_code &error, int) {
            if (!error)
                server.stop();
        });
        boost::asio::co_spawn(context, server.maintain_readiness(),
                              boost::asio::bind_cancellation_slot(
                                  server.readiness_cancellation.slot(), [](std::exception_ptr) {}));
        boost::asio::co_spawn(context, server.listen(), [](std::exception_ptr) {});
        context.run(); // Drain cancellation before pool/session destruction.
    } catch (const std::exception &) {
        std::cerr << "Registry startup configuration or TLS initialization failed.\n";
        return 2;
    }
}
