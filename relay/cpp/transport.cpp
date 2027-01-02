// SPDX-License-Identifier: Apache-2.0
#include "registry/transport.hpp"
#include "registry/http_limits.hpp"
#include <algorithm>
#include <array>
#include <boost/asio.hpp>
#include <boost/asio/experimental/awaitable_operators.hpp>
#include <boost/asio/ssl.hpp>
#include <boost/beast.hpp>
#include <boost/beast/ssl.hpp>
#include <boost/url.hpp>
#include <charconv>
#include <deque>
#include <fstream>
#include <limits>
#include <openssl/crypto.h>
#include <openssl/evp.h>
#include <openssl/ssl.h>
#include <optional>
#include <utility>

namespace registry {
namespace asio = boost::asio;
namespace beast = boost::beast;
namespace http = beast::http;
namespace ssl = asio::ssl;
using tcp = asio::ip::tcp;
using namespace asio::experimental::awaitable_operators;

Json parse_json_body(const std::string &body, std::size_t maximum_bytes, unsigned maximum_depth) {
    if (body.size() > maximum_bytes) {
        throw Failure(413, "JSON body is too large.");
    }
    // The JSON lexer treats raw NUL as EOF, which would hide trailing bytes.
    if (body.find('\0') != std::string::npos) {
        throw Failure(400, "Malformed JSON body.");
    }
    try {
        return Json::parse(body, [maximum_depth](int depth, Json::parse_event_t event, Json &) {
            if ((event == Json::parse_event_t::object_start ||
                 event == Json::parse_event_t::array_start) &&
                static_cast<unsigned>(depth) >= maximum_depth) {
                throw Failure(400, "JSON nesting limit exceeded.");
            }
            return true;
        });
    } catch (const Json::exception &) {
        throw Failure(400, "Malformed JSON body.");
    }
}
void restrict_tls(ssl::context &tls) {
    tls.set_options(ssl::context::default_workarounds | ssl::context::no_sslv2 |
                    ssl::context::no_sslv3 | ssl::context::no_tlsv1 | ssl::context::no_tlsv1_1);
    if (SSL_CTX_set_cipher_list(tls.native_handle(),
                                "ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:"
                                "ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:"
                                "ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305") != 1)
        throw std::invalid_argument("TLS cipher policy is unavailable.");
    // OpenSSL 3.5.9's default group list with one change: X25519MLKEM768 has no "?", so a
    // library without the hybrid group fails here instead of offering classical groups only.
    // "/" separates tuples that a server tries in order, so the listener picks the hybrid when
    // a client offers it without a key share; "*" marks the groups a client sends a share for.
    if (SSL_CTX_set1_groups_list(tls.native_handle(),
                                 "*X25519MLKEM768/?*X25519:?secp256r1/"
                                 "?X448:?secp384r1:?secp521r1/?ffdhe2048:?ffdhe3072") != 1)
        throw std::invalid_argument("TLS group policy is unavailable.");
}
namespace {
std::string authorization(const DatabaseConfig &config) {
    if (config.username.empty() || config.username.size() > 128 ||
        config.username.find(':') != std::string::npos ||
        config.username.find_first_of("\r\n") != std::string::npos ||
        config.password_file.empty()) {
        throw std::invalid_argument("Database authentication is required.");
    }
    std::ifstream file(config.password_file, std::ios::binary);
    std::array<char, 258> bytes{};
    file.read(bytes.data(), bytes.size());
    const auto size = file.gcount();
    if (!file.is_open() || size < 1 || size > 256 || !file.eof()) {
        OPENSSL_cleanse(bytes.data(), bytes.size());
        throw std::invalid_argument("Database password file must contain 1–256 bytes.");
    }
    std::string password(bytes.data(), static_cast<std::size_t>(size));
    OPENSSL_cleanse(bytes.data(), bytes.size());
    if (!password.empty() && password.back() == '\n')
        password.pop_back();
    if (!password.empty() && password.back() == '\r')
        password.pop_back();
    // Measured after the line ending is dropped, so the floor judges the bytes the client
    // sends. An empty password and one with an inner line break hold no 256 bits either.
    if (!holds_256_bits(password)) {
        OPENSSL_cleanse(password.data(), password.size());
        throw std::invalid_argument("Database password must hold 256 bits by its encoding.");
    }
    std::string input = config.username + ':' + password;
    OPENSSL_cleanse(password.data(), password.size());
    std::string encoded(4 * ((input.size() + 2) / 3), '\0');
    const int length = EVP_EncodeBlock(reinterpret_cast<unsigned char *>(encoded.data()),
                                       reinterpret_cast<const unsigned char *>(input.data()),
                                       static_cast<int>(input.size()));
    OPENSSL_cleanse(input.data(), input.size());
    if (length < 0 || static_cast<std::size_t>(length) != encoded.size()) {
        throw std::runtime_error("Database authentication encoding failed.");
    }
    return "Basic " + encoded;
}
struct Endpoint {
    std::string hostname;
    std::string port;
    std::string authority;
    std::string connect_address;
};
Endpoint endpoint(const EndpointConfig &config) {
    auto parsed = boost::urls::parse_uri(config.url);
    if (!parsed || parsed->scheme() != "https" ||
        parsed->host_type() != boost::urls::host_type::name || parsed->host().empty() ||
        parsed->has_userinfo() || parsed->has_fragment() || parsed->has_query() ||
        (parsed->encoded_path() != "" && parsed->encoded_path() != "/") ||
        parsed->encoded_host().find('%') != boost::urls::pct_string_view::npos) {
        throw std::invalid_argument("Database endpoint must be an HTTPS hostname origin.");
    }
    if (!config.connect_address.empty()) {
        boost::system::error_code error;
        asio::ip::make_address(config.connect_address, error);
        if (error)
            throw std::invalid_argument("Database static address must be an IP address.");
    }
    const auto port = parsed->has_port() ? std::string(parsed->port()) : "443";
    unsigned number = 0;
    const auto converted = std::from_chars(port.data(), port.data() + port.size(), number);
    if (converted.ec != std::errc{} || converted.ptr != port.data() + port.size() || number == 0 ||
        number > 65535) {
        throw std::invalid_argument("Database endpoint port is invalid.");
    }
    return {std::string(parsed->host()), port, std::string(parsed->authority().buffer()),
            config.connect_address};
}
} // namespace
struct DatabasePool::Impl {
    using Clock = std::chrono::steady_clock;
    struct Slot {
        explicit Slot(asio::io_context &context) : resolver(context) {}
        tcp::resolver resolver;
        std::unique_ptr<beast::ssl_stream<beast::tcp_stream>> stream;
        std::optional<std::size_t> endpoint_index;
        bool busy = false;
        void close() {
            resolver.cancel();
            if (stream) {
                boost::system::error_code ignored;
                beast::get_lowest_layer(*stream).socket().cancel(ignored);
                beast::get_lowest_layer(*stream).socket().close(ignored);
            }
            endpoint_index.reset();
        }
    };
    struct Release {
        Impl *pool;
        void operator()(Slot *slot) const { pool->release(*slot); }
    };
    using Lease = std::unique_ptr<Slot, Release>;
    // Lives in the frame of the coroutine that waits, so a cancelled request leaves the queue, and
    // gives back a connection it was handed but never used, when that frame unwinds.
    struct Waiter {
        Impl &pool;
        const Clock::time_point deadline;
        asio::steady_timer timer;
        Lease lease;
        Waiter(Impl &pool, Clock::time_point deadline)
            : pool(pool), deadline(deadline),
              timer(pool.context, deadline - (deadline - Clock::now()) / 2) {
            pool.waiting.push_back(this);
        }
        ~Waiter() { std::erase(pool.waiting, this); }
        Waiter(const Waiter &) = delete;
        Waiter &operator=(const Waiter &) = delete;
        // Also ends a wait that starts after this call, which cancel() would miss.
        void wake() { timer.expires_at((Clock::time_point::min)()); }
    };
    asio::io_context &context;
    DatabaseConfig config;
    ssl::context tls{ssl::context::tls_client};
    std::vector<Endpoint> endpoints;
    std::vector<std::unique_ptr<Slot>> slots;
    // Holds a request only while every slot is busy: release() passes a slot on and leaves it
    // busy, so a request that arrives later cannot take it first.
    std::deque<Waiter *> waiting;
    // A request that holds a connection but has not resumed yet is no longer in the queue. It sees
    // by this count that the waiting requests were refused in between.
    std::uint64_t refusals = 0;
    const char *refusal = "";
    // What the next exchange on any connection is expected to take.
    Clock::duration estimate{};
    Clock::time_point last_answer{};
    std::string auth;
    std::size_t next_endpoint = 0;
    bool stopping = false;

    Impl(asio::io_context &context, DatabaseConfig config)
        : context(context), config(std::move(config)) {
        if (this->config.connections < 1 || this->config.connections > 16 ||
            this->config.endpoints.empty() || this->config.endpoints.size() > 5 ||
            this->config.deadline.count() < 50 || this->config.deadline.count() > 10000 ||
            this->config.ca_file.empty() || this->config.client_certificate.empty() ||
            this->config.client_key.empty() || this->config.waiting_requests > 128) {
            throw std::invalid_argument("Invalid bounded database pool configuration.");
        }
        restrict_tls(tls);
        tls.set_verify_mode(ssl::verify_peer);
        tls.load_verify_file(this->config.ca_file);
        tls.use_certificate_chain_file(this->config.client_certificate);
        tls.use_private_key_file(this->config.client_key, ssl::context::pem);
        if (SSL_CTX_check_private_key(tls.native_handle()) != 1)
            throw std::invalid_argument("Database client certificate does not match key.");
        auth = authorization(this->config);
        for (const auto &value : this->config.endpoints)
            endpoints.push_back(endpoint(value));
        for (std::size_t i = 0; i < this->config.connections; ++i)
            slots.push_back(std::make_unique<Slot>(context));
    }
    ~Impl() { OPENSSL_cleanse(auth.data(), auth.size()); }

    Lease take() {
        const auto found =
            std::find_if(slots.begin(), slots.end(), [](const auto &slot) { return !slot->busy; });
        if (found == slots.end())
            return {};
        (*found)->busy = true;
        return Lease(found->get(), Release{this});
    }
    // An exchange that its deadline cut off after the estimated time says only that the next one
    // may take longer, so nothing that waited is sent until the database answers again. The
    // estimate stays when another connection got an answer in the second half of the exchange:
    // then only this connection hung. An answer in the first half is no such proof, because a
    // database that stops answering leaves exchanges behind that were sent just before its last
    // answer.
    void learn(Clock::time_point sent, bool answered, bool cut_off) {
        const auto now = Clock::now();
        const auto taken = now - sent;
        if (answered) {
            last_answer = now;
            estimate = taken;
        } else if (cut_off && taken >= estimate && last_answer < sent + taken / 2) {
            estimate = (Clock::duration::max)();
        }
    }
    // A request with less time left than the estimate is refused unsent, because a write cut off
    // by its deadline is uncertain.
    void release(Slot &slot) {
        while (!waiting.empty()) {
            auto &next = *waiting.front();
            waiting.pop_front();
            next.wake();
            if (next.deadline - Clock::now() >= estimate) {
                next.lease = Lease(&slot, Release{this});
                return;
            }
        }
        slot.busy = false;
    }
    asio::awaitable<Lease> wait(Clock::time_point deadline, asio::awaitable<void> departed) {
        if (waiting.size() >= config.waiting_requests)
            throw Failure(503, "Database request capacity exhausted.");
        Waiter waiter(*this, deadline);
        const auto refused_before = refusals;
        boost::system::error_code ignored;
        if (departed.valid()) {
            const auto ended = co_await (
                waiter.timer.async_wait(asio::redirect_error(asio::use_awaitable, ignored)) ||
                std::move(departed));
            if (ended.index() == 1)
                throw Failure(503, "Request was withdrawn while it waited for the database.");
        } else {
            co_await waiter.timer.async_wait(asio::redirect_error(asio::use_awaitable, ignored));
        }
        if (refusals != refused_before)
            throw Failure(503, refusal);
        if (!waiter.lease)
            throw Failure(503, "No database connection became free in time.");
        co_return std::move(waiter.lease);
    }

    asio::awaitable<DatabaseResponse> exchange(Slot &slot, const DatabaseRequest &request,
                                               std::chrono::steady_clock::time_point deadline) {
        try {
            if (!slot.endpoint_index) {
                const auto index = next_endpoint++ % endpoints.size();
                const auto &target = endpoints[index];
                slot.stream = std::make_unique<beast::ssl_stream<beast::tcp_stream>>(context, tls);
                slot.stream->set_verify_callback(ssl::host_name_verification(target.hostname));
                if (SSL_set_tlsext_host_name(slot.stream->native_handle(),
                                             target.hostname.c_str()) != 1) {
                    throw Failure(503, "Database TLS initialization failed.");
                }
                beast::get_lowest_layer(*slot.stream).expires_at(deadline);
                if (!target.connect_address.empty()) {
                    co_await beast::get_lowest_layer(*slot.stream)
                        .async_connect(
                            tcp::endpoint(asio::ip::make_address(target.connect_address),
                                          static_cast<unsigned short>(std::stoul(target.port))),
                            asio::use_awaitable);
                } else {
                    auto addresses = co_await slot.resolver.async_resolve(
                        target.hostname, target.port, asio::use_awaitable);
                    co_await beast::get_lowest_layer(*slot.stream)
                        .async_connect(addresses, asio::use_awaitable);
                }
                co_await slot.stream->async_handshake(ssl::stream_base::client,
                                                      asio::use_awaitable);
                slot.endpoint_index = index;
            }
            beast::get_lowest_layer(*slot.stream).expires_at(deadline);
            http::request<http::string_body> outgoing{http::verb::post, request.target, 11};
            outgoing.set(http::field::host, endpoints[*slot.endpoint_index].authority);
            outgoing.set(http::field::content_type, "application/json");
            outgoing.set(http::field::authorization, auth);
            outgoing.keep_alive(true);
            outgoing.body() = request.statements.dump();
            outgoing.prepare_payload();
            co_await http::async_write(*slot.stream, outgoing, asio::use_awaitable);
            auto buffer = bounded_read_buffer();
            http::response_parser<http::string_body> parser;
            parser.header_limit(response_header_limit);
            parser.body_limit(response_body_limit);
            co_await http::async_read(*slot.stream, buffer, parser, asio::use_awaitable);
            auto response = parser.release();
            auto body = parse_json_body(response.body(), response_body_limit, 8);
            // rqlite can return HTTP200 while the quorum/statement failed. Evict this
            // connection for the NEXT request; never replay the uncertain current write.
            validate_database_result(response.result_int(), body, request.statements.size());
            if (!response.keep_alive() || response.result_int() != 200)
                slot.close();
            co_return DatabaseResponse{response.result_int(), std::move(body)};
        } catch (const std::exception &) {
            slot.close();
            co_return DatabaseResponse{0, Json::object()};
        }
    }
};
DatabasePool::DatabasePool(asio::io_context &context, DatabaseConfig config)
    : impl_(std::make_unique<Impl>(context, std::move(config))) {}
DatabasePool::~DatabasePool() = default;
void DatabasePool::refuse_waiting(const char *reason) {
    ++impl_->refusals;
    impl_->refusal = reason;
    for (auto *waiter : std::exchange(impl_->waiting, {}))
        waiter->wake();
}
void DatabasePool::drain() {
    impl_->stopping = true;
    refuse_waiting("Registry is shutting down.");
}
void DatabasePool::stop() {
    drain();
    for (auto &slot : impl_->slots)
        slot->close();
}
asio::awaitable<DatabaseResponse>
DatabasePool::request(DatabaseRequest request,
                      std::optional<std::chrono::steady_clock::time_point> request_deadline,
                      asio::awaitable<void> departed) {
    if (impl_->stopping)
        throw Failure(503, "Registry is shutting down.");
    const auto now = std::chrono::steady_clock::now();
    const auto configured_deadline = now + impl_->config.deadline;
    const auto deadline =
        request_deadline ? std::min(configured_deadline, *request_deadline) : configured_deadline;
    if (deadline <= now)
        throw Failure(503, "Database request budget exhausted.");
    auto slot = impl_->take();
    if (!slot)
        slot = co_await impl_->wait(deadline, std::move(departed));
    asio::steady_timer timer(impl_->context, deadline);
    const auto sent = std::chrono::steady_clock::now();
    auto result = co_await (impl_->exchange(*slot, request, deadline) ||
                            timer.async_wait(asio::use_awaitable));
    const bool answered = result.index() == 0 && std::get<0>(result).status == 200;
    // The stream has the same deadline as the timer, and either may end the exchange first.
    const bool cut_off = !answered && std::chrono::steady_clock::now() >= deadline;
    impl_->learn(sent, answered, cut_off);
    if (!answered) {
        slot->close();
        throw Failure(503, cut_off ? "Database request deadline exceeded."
                                   : "Authoritative database result unavailable.");
    }
    co_return std::get<0>(std::move(result));
}
} // namespace registry
