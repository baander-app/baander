#include "core/bridge/openssl_pin_hasher.h"

#include <openssl/core_names.h>
#include <openssl/evp.h>
#include <openssl/kdf.h>
#include <openssl/params.h>

#include <array>
#include <memory>

namespace baander::core {

std::expected<std::string, std::string> OpenSslPinHasher::argon2id(std::string_view pin, std::string_view salt,
                                                                   const client::Argon2Cost &cost, std::size_t bytes)
{
    const std::unique_ptr<EVP_KDF, decltype(&EVP_KDF_free)> kdf(EVP_KDF_fetch(nullptr, "ARGON2ID", nullptr), &EVP_KDF_free);
    if (!kdf) return std::unexpected("OpenSSL does not provide Argon2id.");
    const std::unique_ptr<EVP_KDF_CTX, decltype(&EVP_KDF_CTX_free)> context(EVP_KDF_CTX_new(kdf.get()), &EVP_KDF_CTX_free);
    if (!context) return std::unexpected("Could not open the Argon2id context.");

    // The parameters take pointers to values that may change, and a derivation changes none.
    std::string password(pin);
    std::string saltBytes(salt);
    client::Argon2Cost given = cost;
    std::uint32_t threads = 1;
    const std::array params{
        OSSL_PARAM_construct_octet_string(OSSL_KDF_PARAM_PASSWORD, password.data(), password.size()),
        OSSL_PARAM_construct_octet_string(OSSL_KDF_PARAM_SALT, saltBytes.data(), saltBytes.size()),
        OSSL_PARAM_construct_uint32(OSSL_KDF_PARAM_ARGON2_MEMCOST, &given.memoryKiB),
        OSSL_PARAM_construct_uint32(OSSL_KDF_PARAM_ITER, &given.iterations),
        OSSL_PARAM_construct_uint32(OSSL_KDF_PARAM_ARGON2_LANES, &given.lanes),
        OSSL_PARAM_construct_uint32(OSSL_KDF_PARAM_THREADS, &threads),
        OSSL_PARAM_construct_end(),
    };
    std::string hash(bytes, '\0');
    if (EVP_KDF_derive(context.get(), reinterpret_cast<unsigned char *>(hash.data()), hash.size(), params.data()) <= 0) {
        return std::unexpected("Could not derive the Argon2id hash.");
    }
    return hash;
}

} // namespace baander::core
