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
// must be serialized. The pool must outlive every request coroutine. A future multi-thread
// runner must add a strand or synchronized state rather than running these slots concurrently.
class DatabasePool {
  public:
    DatabasePool(boost::asio::io_context &context, DatabaseConfig config);
    ~DatabasePool();
    DatabasePool(const DatabasePool &) = delete;
    DatabasePool &operator=(const DatabasePool &) = delete;
    boost::asio::awaitable<DatabaseResponse>
    request(DatabaseRequest request,
            std::optional<std::chrono::steady_clock::time_point> request_deadline = std::nullopt);
    void stop();

  private:
    struct Impl;
    std::unique_ptr<Impl> impl_;
};
} // namespace registry
