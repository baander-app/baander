#include "baander/client/auth/dpop_proof.h"

#include "baander/client/base/encoding.h"
#include "baander/client/base/sha256.h"
#include "baander/client/base/text.h"

namespace baander::client {

namespace {

std::string address(const Url &url)
{
    const Url bare = url.withoutUserInfo().withoutQueryAndFragment();
    return (bare.path().empty() ? bare.withPath("/") : bare).text();
}

} // namespace

std::expected<std::string, std::string> dpopProof(DpopKey &key, const DpopClaims &claims)
{
    const Json header = Json::object({{"typ", "dpop+jwt"}, {"alg", key.algorithm()}, {"jwk", key.publicJwk()}});
    Json payload = Json::object({
        {"jti", claims.id},
        {"htm", uppered(claims.method)},
        {"htu", address(claims.url)},
        {"iat", std::chrono::floor<seconds>(claims.issuedAt).time_since_epoch().count()},
    });
    if (!claims.nonce.empty()) payload.set("nonce", claims.nonce);
    if (!claims.accessToken.empty()) payload.set("ath", base64UrlEncode(sha256(claims.accessToken)));

    const std::string input = base64UrlEncode(header.dump()) + '.' + base64UrlEncode(payload.dump());
    return key.sign(input).transform([&input](const std::string &signature) {
        return input + '.' + base64UrlEncode(signature);
    });
}

} // namespace baander::client
