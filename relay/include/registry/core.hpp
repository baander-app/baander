// SPDX-License-Identifier: Apache-2.0
#pragma once
#include <cstdint>
#include <nlohmann/json.hpp>
#include <stdexcept>
#include <string>
#include <string_view>

namespace registry {
using Json = nlohmann::json;
struct Failure : std::runtime_error {
    unsigned status;
    Failure(unsigned status, const char *message) : std::runtime_error(message), status(status) {}
};
// rqlite answered, and its answer does not match the schema this API serves. Every other
// readiness failure (capacity, budget, deadline, transport, statement error) is a Failure.
struct SchemaIncompatible : Failure {
    explicit SchemaIncompatible(const char *message) : Failure(503, message) {}
};
struct DatabaseRequest {
    std::string target;
    Json statements;
};
// The raw credential is consumed during validation; it is never stored here.
struct Registration {
    std::string public_id;
    std::string url;
    std::string name;
    std::string version;
    std::string credential_digest;
};
Registration validate_registration(const Json &body);
void validate_public_id(const std::string &public_id);
DatabaseRequest schema_request();
void validate_schema_result(unsigned http_status, const Json &response);
// Read-only: the migration rows and the registry columns, compared with the snapshot that
// startup recorded from schema_request().
DatabaseRequest readiness_request();
void validate_readiness_result(const Json &schema_snapshot, unsigned http_status,
                               const Json &response);
// The floor for the enrollment key and the database password. Measures 256 bits by encoding,
// without decoding. Text made only of hexadecimal digits needs 64 of them. Any other text must
// be base64 or base64url, padded or not, that decodes to 32 or more bytes. Hexadecimal comes
// first because its digits are also base64 characters, and 44 of them would otherwise pass as
// 33 bytes.
bool holds_256_bits(std::string_view text);
bool validate_enrollment(const Registration &registration, const std::string &token,
                         const std::string &key, std::int64_t now_ms);
DatabaseRequest register_request(const Registration &registration, std::int64_t now_ms,
                                 bool enrollment_allowed = false);
Json register_result(const Registration &registration, unsigned http_status, const Json &response);
DatabaseRequest lookup_request(const std::string &public_id);
Json lookup_result(unsigned http_status, const Json &response, std::int64_t now_ms);
void validate_database_result(unsigned http_status, const Json &response,
                              std::size_t statement_count);
} // namespace registry
