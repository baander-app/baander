#include "baander/client/admin/oauth_clients.h"

#include "baander/client/base/encoding.h"
#include "support/print.h"

#include <string>
#include <utility>
#include <vector>

using namespace baander::client;

namespace {

Json form(const char *type, std::string addresses = "https://player.baander.app/callback")
{
    return Json::object({{"name", " Player "}, {"type", type}, {"redirectUris", std::move(addresses)}});
}

/** The sentence of the refusal, or an empty one for a set of these keys that the server accepts. */
std::string refusal(Json::Array keys)
{
    const auto accepted = clientKeys(Json::object({{"jwks", Json::object({{"keys", std::move(keys)}}).dump()}}));
    if (!accepted) CHECK(accepted.error().reason == "invalid_keys");
    return accepted ? std::string() : accepted.error().message;
}

std::string addressRefusal(const std::string &address)
{
    const auto keys = clientKeys(Json::object({{"jwksUri", address}}));
    if (!keys) CHECK(keys.error().reason == "invalid_keys");
    else CHECK(*keys == Json::object({{"jwksUri", address}}));
    return keys ? std::string() : keys.error().message;
}

Json ecKey(const char *id) { return Json::object({{"kty", "EC"}, {"crv", "P-256"}, {"kid", id}, {"x", "f83O"}, {"y", "x_FE"}}); }

Json rsaKey(std::size_t modulus, const std::string &exponent = std::string("\x01\x00\x01", 3))
{
    return Json::object({{"kty", "RSA"}, {"n", base64UrlEncode(std::string(modulus, '\xFF'))}, {"e", base64UrlEncode(exponent)}});
}

} // namespace

TEST_CASE("an app is registered with what belongs to its type")
{
    Json entered = form("device");
    entered.set("authMethod", "private_key_jwt").set("jwks", "none");
    CHECK(clientRegistration(entered) == Json::object({{"name", "Player"}, {"type", "device"}}));

    entered = form("public", "https://player.baander.app/callback\r\n\n  http://127.0.0.1/callback \nhttp://LOCALHOST:8080/cb\n"
                             "http://[::1]:9/\napp.baander.player:/callback\nhttps://player.baander.app:8443/cb?from=app");
    const Json addresses = Json::array({"https://player.baander.app/callback", "http://127.0.0.1/callback", "http://LOCALHOST:8080/cb",
                                        "http://[::1]:9/", "app.baander.player:/callback", "https://player.baander.app:8443/cb?from=app"});
    entered.set("authMethod", "private_key_jwt");
    CHECK(clientRegistration(entered) == Json::object({{"name", "Player"}, {"type", "public"}, {"redirectUris", addresses}}));

    entered = form("confidential");
    entered.set("authMethod", "client_secret_post").set("jwksUri", "");
    CHECK_FALSE(clientRegistration(entered)->contains("authMethod"));

    entered.set("authMethod", "private_key_jwt").set("jwksUri", " https://player.baander.app/jwks.json ");
    CHECK((*clientRegistration(entered))["authMethod"] == Json("private_key_jwt"));
    CHECK((*clientRegistration(entered))["jwksUri"] == Json("https://player.baander.app/jwks.json"));

    entered.set("jwks", R"({"keys": []})");
    CHECK(clientRegistration(entered).error().message == "The key set must be a JSON object with a \"keys\" list.");
    CHECK(clientRegistration(entered).error().reason == "invalid_registration");
    entered.set("name", " ");
    CHECK(clientRegistration(entered).error().message == "Enter a client name.");
}

TEST_CASE("a redirect address that the server refuses is refused with its reason")
{
    const std::string far = "https://player.baander.app/" + std::string(12, 'a') + "ø" + std::string(2000, 'b');
    const std::vector<std::pair<std::string, std::string>> refused{
        {" \n ", "Add at least one redirect URI."},
        {"a:/\na:/\na:/\na:/\na:/\na:/\na:/\na:/\na:/\na:/\na:/", "Use at most 10 redirect URIs."},
        {"/callback", "Not an absolute URI: /callback"},
        {"https:/player.baander.app", "Not an absolute URI: https:/player.baander.app"},
        {"https:///callback", "Not an absolute URI: https:///callback"},
        {"https://player.baander.app:99999/", "Not an absolute URI: https://player.baander.app:99999/"},
        {"https://player.baander.app/callback#x", "Remove the fragment: https://player.baander.app/callback#x"},
        {"http://127.0.0.1/callback#", "Remove the fragment: http://127.0.0.1/callback#"},
        {"https://user:pass@player.baander.app/", "Remove the credentials: https://user:pass@player.baander.app/"},
        {"http://u@127.0.0.1/", "Remove the credentials: http://u@127.0.0.1/"},
        {"app.baander.tv://u@callback", "Remove the credentials: app.baander.tv://u@callback"},
        {"http://player.baander.app/", "Use https, or http only on a loopback host: http://player.baander.app/"},
        {"http://localhost.baander.app/", "Use https, or http only on a loopback host: http://localhost.baander.app/"},
        {"javascript:alert(1)", "Use https, or a private-use scheme in reverse domain form such as app.baander.tv: javascript:alert(1)"},
        {"myapp:/callback", "Use https, or a private-use scheme in reverse domain form such as app.baander.tv: myapp:/callback"},
        {"https://player.baander.app/call back", "The redirect URI \"https://player.baander.app/call back\" is not valid."},
        {"http://evil.baander.app\\@127.0.0.1/",
         "The redirect URI \"http://evil.baander.app\\@127.0.0.1/\" must be absolute, without a backslash, credentials or a fragment."},
        {far, "Use at most 2000 characters: https://player.baander.app/aaaaaaaaaaaa…"},
        {"https://player.baander.app/\nhttp://10.0.0.5/", "Use https, or http only on a loopback host: http://10.0.0.5/"},
    };
    for (const auto &[address, message] : refused) {
        CAPTURE(address);
        const auto registration = clientRegistration(form("public", address));
        REQUIRE_FALSE(registration.has_value());
        CHECK(registration.error().message == message);
        CHECK(registration.error().reason == "invalid_registration");
    }
}

TEST_CASE("a key set that the server accepts is sent as it is")
{
    const Json edKey = Json::object({{"kty", "OKP"}, {"crv", "Ed25519"}, {"x", "11qY"}});
    CHECK(refusal({ecKey("one")}).empty());
    CHECK(refusal({edKey}).empty());
    CHECK(refusal({rsaKey(512)}).empty());
    CHECK(refusal({rsaKey(256, std::string("\x00\x01\x00\x01", 4))}).empty());
    CHECK(refusal({ecKey("one"), ecKey("two")}).empty());
    const auto keys = clientKeys(Json::object({{"jwks", " {\"keys\": [{\"kty\": \"EC\"}], \"note\": 1} "}}));
    CHECK(keys == Json::object({{"jwks", Json::object({{"keys", Json::array({Json::object({{"kty", "EC"}})})}, {"note", 1}})}}));
}

TEST_CASE("a key set that the server refuses is refused with its reason")
{
    for (const char *text : {"", "keys", "[]", "{}", R"({"keys": []})", R"({"keys": {"kty": "EC"}})"}) {
        CAPTURE(text);
        CHECK(clientKeys(Json::object({{"jwks", text}})).error().message == "The key set must be a JSON object with a \"keys\" list.");
    }
    CHECK(refusal(Json::Array(11, ecKey("one"))) == "A JWK Set may hold at most 10 keys.");
    CHECK(refusal({rsaKey(64 * 1024)}) == "A JWK Set may be at most 65536 bytes.");
    CHECK(refusal({Json::object({{"kid", "one"}})}) == "Every key in a JWK Set needs a \"kty\" member.");
    CHECK(refusal({Json::object({{"kty", "oct"}, {"k", "c2VjcmV0"}})}) == "A client key must be asymmetric; \"oct\" keys are not accepted.");
    for (const char *member : {"d", "p", "q", "dp", "dq", "qi", "oth", "k"}) {
        CAPTURE(member);
        Json key = ecKey("one");
        key.set(member, "AQAB");
        CHECK(refusal({key}) == "A client key must be public; the JWK Set holds private key material.");
    }
    CHECK(refusal({Json::object({{"kty", "OKP"}, {"crv", "X25519"}})}) == "An OKP client key must name the Ed25519 curve.");
    CHECK(refusal({Json::object({{"kty", "OKP"}})}) == "An OKP client key must name the Ed25519 curve.");
    CHECK(refusal({rsaKey(513)}) == "An RSA client key may have a modulus of at most 4096 bits.");
    CHECK(refusal({rsaKey(256, "\x03")}) == "An RSA client key must use the public exponent 65537.");
    const std::string ownId = "Each key in a JWK Set of several keys needs its own \"kid\".";
    CHECK(refusal({ecKey("one"), ecKey("one")}) == ownId);
    CHECK(refusal({ecKey("one"), Json::object({{"kty", "EC"}})}) == ownId);
    CHECK(refusal({Json::object({{"kty", "AKP"}})}) == "A client key must be of type EC, OKP or RSA; \"AKP\" keys are not accepted.");
}

TEST_CASE("an address of keys that the server refuses is refused")
{
    CHECK(addressRefusal("https://keys.baander.app/jwks.json").empty());
    CHECK(addressRefusal("HTTPS://keys.baander.app:443/jwks.json").empty());
    CHECK(addressRefusal("") == "Enter the URL where the client publishes its keys.");
    CHECK(addressRefusal("http://keys.baander.app/jwks.json") == "Use an https URL on the default port: http://keys.baander.app/jwks.json");
    CHECK(addressRefusal("https://keys.baander.app:8443/jwks.json") == "Use an https URL on the default port: https://keys.baander.app:8443/jwks.json");
    CHECK(addressRefusal("https:///jwks.json") == "Not an absolute URL: https:///jwks.json");
    CHECK(addressRefusal("https://user:pass@keys.baander.app/") == "Remove the credentials: https://user:pass@keys.baander.app/");
    for (const std::string address : {"https://10.0.0.5/jwks.json", "https://[2001:db8::1]/jwks.json", "https://localhost/jwks",
                                      "https://keys.baander.app./jwks.json", "https://keys.baander.app/jwks.json#keys",
                                      "https://keys.baander.app/jwks.json#", "https://keys.baander.app\\.evil.baander.app/jwks.json",
                                      "https://keys.baander.app/jw ks.json", "https://keys_baander.app/jwks.json", "https://-keys.baander.app/"}) {
        CAPTURE(address);
        CHECK(addressRefusal(address) == "The jwks_uri \"" + address + "\" must be an https URI on port 443 naming a dotted DNS host, without credentials or fragment.");
    }
}

TEST_CASE("a row says what an app is and what can be done with it")
{
    const auto described = [](const char *type, const char *method, bool revoked) {
        Json client = Json::object({{"type", type}, {"authMethod", method}, {"revoked", revoked}});
        describeOAuthClient(client);
        return client;
    };
    const Json secret = described("confidential", "client_secret_post", false);
    CHECK(secret["typeLabel"] == Json("Confidential"));
    CHECK(secret["authMethodLabel"] == Json("Client secret"));
    CHECK(secret["canRotateSecret"] == Json(true));
    CHECK(secret["canReplaceKeys"] == Json(false));
    CHECK(secret["canRevoke"] == Json(true));
    const Json keys = described("confidential", "private_key_jwt", false);
    CHECK(keys["authMethodLabel"] == Json("Signing keys"));
    CHECK(keys["canReplaceKeys"] == Json(true));
    CHECK(described("confidential", "private_key_jwt", true)["canReplaceKeys"] == Json(false));
    const Json own = described("first_party", "none", false);
    CHECK(own["typeLabel"] == Json("First party"));
    CHECK(own["canRevoke"] == Json(false));
    CHECK(described("device", "none", true)["canRevoke"] == Json(false));
    CHECK(described("personal", "none", false)["typeLabel"] == Json("personal"));
}
