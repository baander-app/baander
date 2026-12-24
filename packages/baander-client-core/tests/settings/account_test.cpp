#include "baander/client/settings/account.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

} // namespace

TEST_CASE("a change of the account is confirmed with the password, and a code where one is used")
{
    Account account;
    account.hasPassword = true;
    Json parameters = json(R"({"totpCode": "123456"})");
    CHECK(confirmationProblem(account, parameters, "")->message == "Enter your current password.");
    parameters = json(R"({"currentPassword": " secret ", "totpCode": "123456"})");
    CHECK_FALSE(confirmationProblem(account, parameters, ""));
    CHECK(parameters == json(R"({"currentPassword": " secret "})"));

    account.totpEnabled = true;
    CHECK(confirmationProblem(account, parameters, "")->message == "Enter the authentication code from your authenticator app.");
    parameters.set("totpCode", " 123456 ");
    CHECK_FALSE(confirmationProblem(account, parameters, ""));
    CHECK(parameters["totpCode"] == Json("123456"));

    account.hasPassword = false;
    CHECK(confirmationProblem(account, parameters, "Use the web app.")->message == "Use the web app.");
}

TEST_CASE("a new address and a new password are checked before they are confirmed")
{
    Account account;
    account.hasPassword = true;
    for (const char *email : {"", "anna", "@baander.app"}) {
        Json parameters = Json::object({{"email", email}, {"currentPassword", "secret"}});
        CHECK(newEmailProblem(account, parameters)->message == "Enter a valid email address.");
    }
    Json address = json(R"({"email": " anna@baander.app ", "currentPassword": "secret"})");
    CHECK_FALSE(newEmailProblem(account, address));
    CHECK(address["email"] == Json("anna@baander.app"));

    Json password = json(R"({"newPassword": "1234567", "repeatedPassword": "1234567", "currentPassword": "secret"})");
    CHECK(newPasswordProblem(account, password)->message == "Password must be at least 8 characters.");
    password.set("newPassword", "12345678");
    CHECK(newPasswordProblem(account, password)->message == "The new passwords do not match.");
    password.set("repeatedPassword", "12345678");
    CHECK_FALSE(newPasswordProblem(account, password));
    CHECK(password == json(R"({"newPassword": "12345678", "currentPassword": "secret"})"));
}

TEST_CASE("the first code of an authenticator app is six digits, with or without the gap that apps show")
{
    for (const char *code : {"", "12345", "1234567", "12345a"}) {
        Json parameters = Json::object({{"code", code}});
        CHECK(firstCodeProblem(parameters)->message == "Enter the six digits your authenticator app shows.");
    }
    Json parameters = json(R"({"code": " 012 345 "})");
    CHECK_FALSE(firstCodeProblem(parameters));
    CHECK(parameters == json(R"({"code": "012345"})"));
}

TEST_CASE("an authenticator app gets its secret as a QR code and as a key to type")
{
    Json setup = json(R"({"secret": "JBSWY3DPEHPK3PXPQ", "provisioningUri": "otpauth://totp/B:a%40baander.app?secret=JBSWY3DPEHPK3PXPQ"})");
    describeAuthenticatorSetup(setup);
    CHECK(setup["key"] == Json("JBSW Y3DP EHPK 3PXP Q"));
    const std::size_t rows = setup["qr"].size();
    REQUIRE(rows > 29);
    CHECK(setup["qr"].at(0).size() == rows);
    CHECK(setup["qr"].at(3).at(4) == Json(false));
    CHECK(setup["qr"].at(4).at(4) == Json(true));

    setup.set("provisioningUri", std::string(5000, 'a'));
    describeAuthenticatorSetup(setup);
    CHECK(setup["qr"].size() == 0);
    CHECK(setup["key"] == Json("JBSW Y3DP EHPK 3PXP Q"));
}
