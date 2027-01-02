// SPDX-License-Identifier: Apache-2.0
#pragma once

#include "registry/core.hpp"
#include <boost/asio/awaitable.hpp>
#include <boost/asio/io_context.hpp>
#include <boost/asio/ssl/context.hpp>
#include <chrono>
#include <memory>
#include <optional>
#include <string>
#include <vector>

namespace registry {
struct EndpointConfig {
    std::string url;
    // Optional operator-controlled static address; TLS still verifies URL hostname.
    std::string connect_address;
};
struct DatabaseConfig {
    std::vector<EndpointConfig> endpoints;
    std::string ca_file;
    std::string client_certificate;
    std::string client_key;
    std::string username;
    std::string password_file;
    std::size_t connections = 8;
    // How many requests may wait while every connection is taken; 0 refuses them at once.
    std::size_t waiting_requests = 0;
    std::chrono::milliseconds deadline{2000};
};
struct DatabaseResponse {
    unsigned status;
    Json body;
};
Json parse_json_body(const std::string &body, std::size_t maximum_bytes, unsigned maximum_depth);
// The listener and the database client negotiate TLS 1.2 or 1.3 only. TLS 1.2 is limited to
// ECDHE key exchange with AEAD ciphers, so neither side accepts static-RSA key exchange, which
// has no forward secrecy, or CBC; every TLS 1.3 suite OpenSSL enables by default is AEAD.
// Both offer the hybrid group X25519MLKEM768 first, in a tuple of its own, then the classical
// groups OpenSSL offers by default. Throws when the library lacks the cipher list or the
// hybrid group.
void restrict_tls(boost::asio::ssl::context &tls);
// Confined to one io_context event-loop thread; construction/destruction and all calls
// must be serialized. The slots and the queue of waiting requests have no lock for that reason:
// a coroutine on that thread changes them without suspending in between. The pool must outlive
// every request coroutine. A future multi-thread runner must add a strand or synchronized state
// rather than running these slots concurrently.
class DatabasePool {
  public:
    DatabasePool(boost::asio::io_context &context, DatabaseConfig config);
    ~DatabasePool();
    DatabasePool(const DatabasePool &) = delete;
    DatabasePool &operator=(const DatabasePool &) = delete;
    // Sends the request over a free connection. While every connection is taken it waits in line
    // for at most half of the time it has, so the database keeps the other half to answer in.
    // `departed` runs only during that wait and withdraws the request when it completes. A
    // request refused during the wait was never sent.
    boost::asio::awaitable<DatabaseResponse>
    request(DatabaseRequest request,
            std::optional<std::chrono::steady_clock::time_point> request_deadline = std::nullopt,
            boost::asio::awaitable<void> departed = {});
    // Answers every waiting request with 503 and this reason, which has to be a string literal.
    void refuse_waiting(const char *reason);
    // Refuses the waiting requests and every later one; those already sent go on.
    void drain();
    // drain(), and closes every connection.
    void stop();

  private:
    struct Impl;
    std::unique_ptr<Impl> impl_;
};
} // namespace registry
