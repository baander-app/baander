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
