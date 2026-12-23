#include "baander/client/admin/users.h"

#include "support/print.h"

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

Json described(Json row, void (*describe)(Json &))
{
    describe(row);
    return row;
}

} // namespace

TEST_CASE("a new account needs an address, a name and a password")
{
    const char *refusal = "Email, name and a password of at least 8 characters are required.";
    CHECK(newUser(json(R"({"email": " a@baander.app ", "name": " Astrid ", "password": " 1234567"})"))
          == json(R"({"email": "a@baander.app", "name": "Astrid", "password": " 1234567", "roles": ["ROLE_USER"]})"));
    CHECK((*newUser(json(R"({"email": "a@baander.app", "name": "A", "password": "12345678", "roles": ["ROLE_ADMIN"]})")))["roles"]
          == json(R"(["ROLE_ADMIN"])"));
    CHECK(newUser(json(R"({"email": " ", "name": "Astrid", "password": "12345678"})")).error().message == refusal);
    CHECK(newUser(json(R"({"email": "a@baander.app", "name": "", "password": "12345678"})")).error().message == refusal);
    // Seven characters in eleven bytes.
    CHECK(newUser(json(R"({"email": "a@baander.app", "name": "A", "password": "123æøå7"})")).error().message == refusal);

    CHECK(newGuest(json(R"({"name": " Friend ", "expiry": "week", "libraries": ["l1"]})"))
          == json(R"({"name": "Friend", "expiry": "week", "libraries": ["l1"]})"));
    CHECK(newGuest(json(R"({"name": " "})")).error().message == "Enter the guest's name.");
}

TEST_CASE("only an account without an address may stay without one")
{
    CHECK(changedUser(json(R"({"user": {"email": null}, "name": " Friend ", "email": " "})")) == json(R"({"name": "Friend"})"));
    CHECK(changedUser(json(R"({"user": {"email": "a@baander.app"}, "name": "A", "email": " b@baander.app "})")) == json(R"({"name": "A", "email": "b@baander.app"})"));
    CHECK(changedUser(json(R"({"user": {"email": "a@baander.app"}, "name": "A", "email": ""})")).error().message == "Email is required for this user.");
    CHECK(changedUser(json(R"({"user": {"email": null}, "name": " ", "email": ""})")).error().message == "Name is required.");
}

TEST_CASE("a super admin is an administrator too")
{
    CHECK(assignedRoles(json("{}")) == json(R"({"roles": ["ROLE_USER"]})"));
    CHECK(assignedRoles(json(R"({"admin": true})")) == json(R"({"roles": ["ROLE_USER", "ROLE_ADMIN"]})"));
    CHECK(assignedRoles(json(R"({"superAdmin": true})")) == json(R"({"roles": ["ROLE_USER", "ROLE_ADMIN", "ROLE_SUPER_ADMIN"]})"));
}

TEST_CASE("a new password is long enough and entered twice")
{
    CHECK(newPassword(json(R"({"password": "12345678", "confirmation": "12345678"})")) == json(R"({"password": "12345678"})"));
    CHECK(newPassword(json(R"({"password": "short", "confirmation": "short"})")).error().message == "Password must be at least 8 characters.");
    CHECK(newPassword(json(R"({"password": "12345678", "confirmation": "12345679"})")).error().message == "Passwords do not match.");
}

TEST_CASE("the text of a setting becomes a value of its type")
{
    const auto value = [](const char *type, Json entered) {
        Json form = json(R"({"key": "limit", "label": "Limit", "options": [{"value": 5}, {"value": "de"}]})");
        return settingValue(form.set("type", type).set("value", std::move(entered)));
    };
    CHECK(value("integer", " 007 ") == json(R"({"value": 7})"));
    CHECK(value("integer", "-3") == json(R"({"value": -3})"));
    CHECK(value("integer", "7.0") == json(R"({"value": 7})"));
    CHECK(value("integer", 7) == json(R"({"value": 7})"));
    for (const char *text : {"", " ", "seven", "7.5", "7 8", "99999999999999999999"}) {
        CAPTURE(text);
        CHECK(value("integer", text).error().message == "Enter a whole number for Limit.");
    }
    CHECK(value("enum", "5") == json(R"({"value": 5})"));
    CHECK(value("enum", "de") == json(R"({"value": "de"})"));
    CHECK(value("string", "5") == json(R"({"value": "5"})"));
    CHECK(value("boolean", true) == json(R"({"value": true})"));
}

TEST_CASE("a setting changes only when another option is picked")
{
    const char *options = R"("options": [{"value": "en"}, {"value": "de"}])";
    const Json chosen = json((std::string(R"({"storedValue": "en", "storedValueValid": true, "value": "en", )") + options + "}").c_str());
    const Json defaulted = json((std::string(R"({"storedValue": null, "storedValueValid": true, "value": "en", )") + options + "}").c_str());
    const Json outdated = json((std::string(R"({"storedValue": "xx", "storedValueValid": false, "value": "en", )") + options + "}").c_str());
    CHECK(described(chosen, describeUserSetting)["choice"] == Json("en"));
    CHECK(described(defaulted, describeUserSetting)["choice"].isNull());
    CHECK(described(outdated, describeUserSetting)["choice"].isNull());

    const auto saved = [](const Json &setting, const Json &picked) {
        const auto choice = settingChoice(setting, picked);
        REQUIRE(choice);
        return choice->value;
    };
    CHECK_FALSE(settingChoice(chosen, "en"));
    CHECK(saved(chosen, "de") == Json("de"));
    CHECK(saved(chosen, Json()).isNull());
    CHECK_FALSE(settingChoice(chosen, "fr"));
    CHECK_FALSE(settingChoice(defaulted, Json()));
    // The user keeps it when the default of the server changes.
    CHECK(saved(defaulted, "en") == Json("en"));
    CHECK(saved(outdated, Json()).isNull());
    CHECK_FALSE(settingChoice(Json(), Json()));
}

TEST_CASE("a row names a person and the roles")
{
    const Json admin = described(json(R"({"email": "a@baander.app", "name": "A", "roles": ["ROLE_USER", "ROLE_SUPER_ADMIN"]})"), describeUser);
    CHECK(admin["label"] == Json("a@baander.app"));
    CHECK(admin["roleLabels"] == json(R"(["USER", "SUPER_ADMIN"])"));
    CHECK(admin["admin"] == Json(false));
    CHECK(admin["superAdmin"] == Json(true));
    CHECK(described(json(R"({"email": null, "name": "Friend"})"), describeUser)["label"] == Json("Friend"));
}
