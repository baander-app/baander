#include "baander/client/auth/dpop_proof.h"
#include "baander/client/base/encoding.h"
#include "baander/client/base/text.h"
#include "support/fake_keys.h"
#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;
using baander::client::test::FakeKey;

namespace {

DpopClaims claimsFor(std::string_view method, std::string_view url)
{
    return {.method = method, .url = *Url::parse(url), .accessToken = {}, .nonce = {}, .id = "proof-1",
            .issuedAt = *parseIsoTime("2026-12-22T12:00:00.999Z")};
}

Json part(std::string_view proof, std::size_t index)
{
    return *Json::parse(*base64UrlDecode(split(proof, '.').at(index)));
}

} // namespace

TEST_CASE("a proof names the request, the key and the token")
{
    FakeKey key;
    DpopClaims claims = claimsFor("get", "https://user:pw@baander.app/api/user/player-preferences/?page=2#section");
    claims.accessToken = "access-token-123";
    const std::string proof = dpopProof(key, claims).value();

    CHECK(part(proof, 0) == Json::object({{"typ", "dpop+jwt"}, {"alg", "ES256"}, {"jwk", key.publicJwk()}}));
    CHECK(part(proof, 1) == Json::object({
              {"jti", "proof-1"},
              {"htm", "GET"},
              {"htu", "https://baander.app/api/user/player-preferences/"},
              {"iat", 1'797'940'800},
              {"ath", "mM63-bjbemsf_U6XcvDT45REiKNDxFWiyIm1HBIU6Zc"},
          }));
    CHECK(proof == key.signedInput + '.' + base64UrlEncode("signature"));
}

TEST_CASE("a proof carries the server's nonce once there is one")
{
    FakeKey key;
    DpopClaims claims = claimsFor("POST", "https://baander.app/api/oauth/token");
    CHECK_FALSE(part(dpopProof(key, claims).value(), 1).contains("nonce"));
    claims.nonce = "server-nonce";
    const Json payload = part(dpopProof(key, claims).value(), 1);
    CHECK(payload["nonce"].string() == "server-nonce");
    CHECK_FALSE(payload.contains("ath"));
}

TEST_CASE("the address of a proof has a path")
{
    FakeKey key;
    CHECK(part(dpopProof(key, claimsFor("POST", "https://baander.app?x=1#y")).value(), 1)["htu"].string() == "https://baander.app/");
}

TEST_CASE("a key that does not sign gives its reason")
{
    FakeKey key;
    key.failure = "The key is locked.";
    CHECK(dpopProof(key, claimsFor("GET", "https://baander.app/")).error() == "The key is locked.");
}
