#include "baander/client/app/settings_names.h"

#include "baander/client/base/scope.h"
#include "baander/client/base/text.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/media/equalizer_chain.h"
#include "baander/client/playback/spoken_item.h"
#include "baander/client/settings/account.h"
#include "baander/client/settings/equalizer.h"
#include "baander/client/settings/equalizer_files.h"
#include "baander/client/settings/preferences.h"
#include "baander/client/settings/sidebar.h"

#include <algorithm>
#include <functional>
#include <initializer_list>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

using Refusal = std::optional<Failure>;

/** Sends `name` without the white space around it, and nothing without a name. */
std::function<Refusal(Json &)> named(const char *missing)
{
    return [missing](Json &parameters) -> Refusal {
        std::string name(trimmed(parameters["name"].string()));
        if (name.empty()) return failure("name_missing", missing);
        parameters.set("name", std::move(name));
        return std::nullopt;
    };
}

/** Another account begins with nothing. A document that is shown is read for it at once. */
void resetWithAccount(SignedInAccount &session, Registry &names, std::initializer_list<std::shared_ptr<VersionedDocument>> documents)
{
    names.keep(session.authenticatedChanged.connect([&session, documents = std::vector(documents)] {
        for (const auto &document : documents) {
            document->reset();
            if (session.isAuthenticated() && document->isShown()) document->load();
        }
    }));
}

Refusal checkedSetting(Json &parameters)
{
    if (parameters["key"].string() != "video.subtitle_language") return std::nullopt;
    std::string tag(trimmed(parameters["value"].string()));
    if (tag.empty() || characterCount(tag) > 63) return failure("language_invalid", "Use a language tag such as en or en-GB.");
    parameters.set("value", std::move(tag));
    return std::nullopt;
}

/** Gives the document of the audio settings, which the equalizer saves too. */
std::shared_ptr<VersionedDocument> addPreferenceNames(Registry &names, NamedRoutes &routes, SignedInAccount &session)
{
    const std::vector<std::string> families{"preferences"};
    routes.read("settings.list", {.path = "/api/user/settings", .families = families, .failure = "Unable to load your settings."});
    names.addState("settings.listeningSpeed", [&names](const NamedCall &call, const Registry::Report &report) {
        const auto tell = [report](const NamedOutcome &answer) {
            if (!answer) return report(std::unexpected(answer.error()));
            Json state = answer->value;
            // Until the settings are there, nobody knows it.
            if (!state["loading"].boolean()) state.set("value", Json::object({{"speed", defaultSpeechSpeed(state["rows"])}}));
            state.remove("rows");
            report(NamedReply{.value = std::move(state)});
        };
        const NamedCall read{.commands = call.commands};
        return read.commands ? names.watch("settings.list", read, tell) : names.call("settings.list", read, tell);
    });
    routes.write("settings.save", "PUT", "/api/user/settings/{key}", {.prepare = checkedSetting, .failure = "Unable to save this setting."});
    routes.write("settings.reset", "DELETE", "/api/user/settings/{key}", {.failure = "Unable to reset this setting."});
    routes.read("settings.themeMood", {.path = "/api/user/theme-mood/", .families = families, .failure = "Unable to load the theme mood."});
    routes.write("settings.saveThemeMood", "PUT", "/api/user/theme-mood/", {.failure = "Unable to save the theme mood."});
    routes.read("settings.accentColor", {.path = "/api/user/accent-color/", .families = families, .failure = "Unable to load the accent color."});
    routes.write("settings.saveAccentColor", "PUT", "/api/user/accent-color/", {.failure = "Unable to save the accent color."});

    const auto player = routes.document("settings.player", "/api/user/player-preferences/", families, {
        .complete = completePlayerSettings,
        .sentences = {.readFailure = "Unable to load player preferences.", .saveFailure = "Unable to save player preferences."},
    });
    const auto layout = routes.document("settings.layout", "/api/user/layout-preferences/", families, {});
    const auto audio = routes.document("settings.audio", "/api/user/audio-preferences/", families, {
        .complete = completeAudioSettings,
        .sentences = {.readFailure = "Unable to load audio preferences.", .saveFailure = "Unable to save audio preferences."},
    });
    resetWithAccount(session, names, {audio, player, layout});

    return audio;
}

/** What the server says for a person, and the account is read again because the operation changed it. */
std::function<void(Json &, const Json &)> accountChanged(SignedInAccount &session, const char *message)
{
    return [&session, message](Json &value, const Json &) {
        value = Json::object({{"message", value["message"].string(message)}});
        session.refreshProfile();
    };
}

void addAccountNames(NamedRoutes &routes, SignedInAccount &session)
{
    routes.write("account.rename", "PUT", "/api/auth/me", {
        .prepare = named("Enter your name."),
        .accepted = accountChanged(session, "Profile updated."),
        .failure = "Failed to update your name.",
    });
    routes.write("account.changeEmail", "PUT", "/api/auth/me/email", {
        .prepare = [&session](Json &parameters) { return newEmailProblem(session.account(), parameters); },
        .accepted = accountChanged(session, "Check the new address for a link to confirm the change."),
        .failure = "Failed to change email.",
    });
    routes.write("account.changePassword", "PUT", "/api/auth/me/password", {
        .prepare = [&session](Json &parameters) { return newPasswordProblem(session.account(), parameters); },
        .accepted = accountChanged(session, "Password changed."),
        .failure = "Failed to change password.",
    });
    routes.write("account.startTotpSetup", "POST", "/api/auth/totp/setup", {
        .prepare = [&session](Json &parameters) {
            return confirmationProblem(session.account(), parameters,
                                       "Passkey confirmation is not available in the desktop client. Use the web app to set up two-factor sign-in for this account.");
        },
        .accepted = [](Json &value, const Json &) { describeAuthenticatorSetup(value); },
        .failure = "Two-factor sign-in was not set up.",
    });
    routes.write("account.enableTotp", "POST", "/api/auth/totp/enable", {
        .prepare = firstCodeProblem,
        .accepted = accountChanged(session, "Two-factor sign-in is on."),
        .failure = "Two-factor sign-in was not set up.",
    });
    routes.write("account.disableTotp", "POST", "/api/auth/totp/disable", {
        .prepare = [&session](Json &parameters) {
            return confirmationProblem(session.account(), parameters,
                                       "Passkey confirmation is not available in the desktop client. Use the web app to turn off two-factor sign-in for this account.");
        },
        .accepted = accountChanged(session, "Two-factor sign-in is off."),
        .failure = "Two-factor sign-in was not turned off.",
    });

    routes.read("account.passkeys", {.path = "/api/auth/passkey", .families = {"account"}, .failure = "Unable to load your passkeys."}, {
        .complete = [&session](Json &state, const Json &) {
            state.set("value", Json::object({{"onlyWayIn", isOnlyWayIn(session.account(), state["rows"].size())}}));
        },
        .dependsOn = {&session.profileChanged},
    });
    routes.write("account.deletePasskey", "DELETE", "/api/auth/passkey/{publicId}", {
        .prepare = [&session](Json &parameters) {
            return confirmationProblem(session.account(), parameters,
                                       "This account has no password. Passkey confirmation is unavailable in the desktop client; use the web app in a browser.");
        },
        .failure = "Failed to delete passkey.",
    });

    routes.read("account.appKeys", {.path = "/api/user/app-keys", .families = {"account"}, .failure = "Unable to load your app keys."});
    routes.write("account.createAppKey", "POST", "/api/user/app-keys", {
        .prepare = [&session](Json &parameters) -> Refusal {
            if (auto missing = named("Enter the name of the app or device.")(parameters)) return missing;
            return confirmationProblem(session.account(), parameters,
                                       "This account has no password. Passkey confirmation is unavailable in the desktop client; use the web app in a browser.");
        },
        .accepted = [&session](Json &value, const Json &) {
            value.set("server", session.api().server().origin());
            value.set("user", session.account().email);
        },
        .failure = "The key was not made.",
    });
    routes.write("account.revokeAppKey", "DELETE", "/api/user/app-keys/{publicId}", {.failure = "The key was not revoked."});

    routes.read("account.connections", {.path = "/api/oauth/clients/", .families = {"account"}, .failure = "Unable to load your connections."});
    routes.write("account.createConnection", "POST", "/api/oauth/clients/", {
        .prepare = [](Json &parameters) -> Refusal {
            if (characterCount(trimmed(parameters["name"].string())) > 255) return failure("name_too_long", "Use at most 255 characters.");
            return named("Enter a name for the connection.")(parameters);
        },
        .failure = "Unable to create the connection.",
    });
    routes.write("account.revokeConnection", "DELETE", "/api/oauth/clients/{publicId}", {.failure = "Unable to revoke this connection."});
}

void addDeviceNames(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api)
{
    routes.read("devices.registered", {.path = "/api/devices", .families = {"devices"}, .failure = "Unable to load your devices."});
    routes.write("devices.rename", "PUT", "/api/devices/{publicId}", {
        .prepare = named("Enter a recognizable device name."),
        .failure = "Unable to rename this device.",
    });
    routes.write("devices.forget", "DELETE", "/api/devices/{publicId}", {.failure = "Unable to forget this device."});
    names.addOperation("devices.register", [&loop, &api](const NamedCall &call, Registry::Report report) {
        const auto asked = std::make_shared<ApiClient::RequestId>();
        const auto refuse = [&loop, report](const ApiAnswer &answer) {
            Failure failure = failureOf(answer, loop.wallNow());
            if (!failure.explained) failure.message = "This computer could not be added to your devices.";
            report(std::unexpected(std::move(failure)));
        };
        *asked = api.send(jsonRequest("POST", "/api/devices", call.parameters), [&api, report, refuse, asked, id = call.parameters["deviceId"]](const ApiAnswer &answer) {
            if (!answer.ok()) return refuse(answer);
            // The answer does not have the device's public ID, only the list has.
            ApiRequest list;
            list.path = "/api/devices";
            *asked = api.send(std::move(list), [report, refuse, id](const ApiAnswer &devices) {
                if (!devices.ok()) return refuse(devices);
                const Json &rows = devices.json()["data"];
                const auto added = std::ranges::find(rows.items(), id, [](const Json &row) { return row["deviceId"]; });
                if (added == rows.items().end()) return refuse(devices);
                report(NamedReply{.value = Json::object({{"device", *added}, {"devices", rows}})});
            });
        });
        return Connection([&api, asked] { api.cancel(*asked); });
    });

    routes.read("devices.signedIn", {.path = "/api/user/signed-in-devices", .families = {"devices"}, .failure = "Unable to load signed-in devices."});
    routes.write("devices.signOut", "DELETE", "/api/user/signed-in-devices/{chainId}", {.failure = "Unable to revoke this sign-in."});

    routes.read("devices.companions", {.path = "/api/companions", .failure = "Companions could not be loaded."});
    routes.write("devices.createPairingCode", "POST", "/api/companions/pairing-codes", {.failure = "A pairing code could not be created."});
    routes.write("devices.unpairCompanion", "DELETE", "/api/companions/{id}", {.failure = "The companion could not be unpaired."});
}

/** The account may not see or change its sidebars, which the server's sentence does not say. */
bool isSidebarRefused(int status)
{
    return status == 403 || status == 404;
}

void addSidebarNames(Registry &names, NamedRoutes &routes)
{
    constexpr const char *kRefused = "Sidebar access unavailable";
    const auto refused = [](Failure &failure) {
        if (isSidebarRefused(failure.status)) failure.message = kRefused;
    };
    routes.read("sidebar.sections", {.path = "/api/user/sidebar-config/{mediaType}", .families = {"preferences"}, .failure = "Unable to load sidebar configuration."}, {
        .complete = [](Json &state, const Json &parameters) {
            state.set("value", Json::object({{"sections", sidebarOf(state["value"], parameters["mediaType"].string())}}));
            if (isSidebarRefused(static_cast<int>(state["failure"]["status"].integer()))) state.member("failure").set("message", kRefused);
        },
    });
    routes.write("sidebar.save", "PUT", "/api/user/sidebar-config/{mediaType}", {
        .accepted = [](Json &value, const Json &parameters) {
            value = Json::object({{"sections", sidebarOf(value, parameters["mediaType"].string())}});
        },
        .failure = "Unable to save sidebar configuration.",
        .refused = refused,
    });
    routes.write("sidebar.reset", "DELETE", "/api/user/sidebar-config/{mediaType}", {
        .accepted = [](Json &value, const Json &parameters) {
            value = Json::object({{"sections", defaultSidebar(parameters["mediaType"].string())}});
        },
        .failure = "Unable to reset sidebar configuration.",
        .refused = refused,
    });
    names.addAction("sidebar.defaults", [](const NamedCall &call) {
        return NamedReply{.value = Json::object({{"sections", defaultSidebar(call.parameters["mediaType"].string())}})};
    });
    names.addAction("sidebar.shown", [](const NamedCall &call) {
        const Json &parameters = call.parameters;
        return NamedReply{.value = Json::object({{"sections", shownSidebar(parameters["sections"], parameters["guest"].boolean(), parameters["tvLibraries"])}})};
    });
    names.addAction("sidebar.place", [](const NamedCall &call) {
        return NamedReply{.value = Json::object({{"path", sidebarPlace(call.parameters["path"].string())}})};
    });
    names.addAction("sidebar.pinned", [](const NamedCall &call) {
        return NamedReply{.value = Json::object({{"links", pinnedLinks(call.parameters["admin"].boolean())}})};
    });
}

/** `settings` go to the server as a `payload`. */
Refusal profilePayload(Json &parameters)
{
    Json settings = parameters["settings"];
    if (auto problem = settingsProblem(settings)) return problem;
    parameters.remove("settings");
    parameters.set("payload", std::move(settings));
    return std::nullopt;
}

Refusal profileTitle(Json &parameters)
{
    auto name = equalizerProfileName(parameters["name"].string());
    if (!name) return std::move(name.error());
    parameters.set("name", std::move(*name)).set("icon", equalizerProfileIcon(parameters["icon"].string()));
    return std::nullopt;
}

Refusal importedProfile(Json &parameters)
{
    auto file = readProfileFile(parameters["text"].string(), parameters["name"].string());
    if (!file) return std::move(file.error());
    // The server checks only settings of the present schema and keeps older ones as they are.
    const char *settings = file->settings.contains("schemaVersion") ? "payload" : "archivedLegacyPayload";
    parameters = Json::object({{"name", std::move(file->name)}, {"icon", std::move(file->icon)}, {settings, std::move(file->settings)}});
    return std::nullopt;
}

Refusal outputAssignment(Json &parameters)
{
    for (const char *name : {"devicePublicId", "outputKey", "label", "profilePublicId"}) {
        if (parameters.contains(name)) parameters.set(name, trimmed(parameters[name].string()));
    }
    const bool isNew = !parameters.contains("publicId");
    if (isNew && parameters["devicePublicId"].string().empty()) return failure("device_missing", "Choose a registered device before assigning an output.");
    if (!isShortText(parameters["outputKey"].string())) return failure("output_key_invalid", "Output key must contain 1–255 characters.");
    if (!isShortText(parameters["label"].string())) return failure("output_name_invalid", "Output name must contain 1–255 characters.");
    if (parameters["profilePublicId"].string().empty()) return failure("profile_missing", "Choose a profile before assigning an output.");
    return std::nullopt;
}

/** A name that every common file system takes. */
std::string fileNameOf(const Json &profile, const char *ending)
{
    std::string name = profile["name"].string("Profile");
    std::ranges::replace_if(name, [](char c) { return std::string_view("\\/:*?\"<>|\r\n").contains(c); }, '_');
    return name + ending;
}

void addEqualizerNames(Registry &names, NamedRoutes &routes, const std::shared_ptr<VersionedDocument> &audio)
{
    names.addAction("equalizer.change", [](const NamedCall &call) {
        const AudioPreferences before = editableSettings(call.parameters["settings"]);
        const AudioPreferences after = changedSettings(before, call.parameters["change"]);
        return NamedReply{.value = Json::object({{"settings", after.toPayload()}, {"changed", after != before}})};
    });
    names.addAction("equalizer.save", [audio](const NamedCall &call) -> NamedOutcome {
        const Json &settings = call.parameters["settings"];
        if (auto problem = settingsProblem(settings)) return std::unexpected(std::move(*problem));
        audio->save(settings);
        if (call.parameters["overwrite"].boolean()) audio->keep();
        return NamedReply{};
    });
    names.addAction("equalizer.curve", [](const NamedCall &call) {
        const AudioPreferences settings = editableSettings(call.parameters["settings"]);
        Json gains = Json::array();
        for (const Json &frequency : call.parameters["frequencies"].items()) {
            gains.append(equalizerResponseDb(settings, frequency.number(), call.parameters["sampleRate"].number()));
        }
        return NamedReply{.value = std::move(gains)};
    });
    names.addAction("equalizer.exportProfile", [](const NamedCall &call) -> NamedOutcome {
        const Json &profile = call.parameters["profile"];
        const bool isApo = call.parameters["format"].string() == "apo";
        auto text = isApo ? apoProfileFile(profile) : baanderProfileFile(profile);
        if (!text) return std::unexpected(std::move(text.error()));
        return NamedReply{.value = Json::object({{"text", std::move(*text)}, {"fileName", fileNameOf(profile, isApo ? ".txt" : ".json")}})};
    });

    routes.read("equalizer.profiles", {.path = "/api/user/eq-profiles/", .rowsIn = "profiles", .failure = "The EQ profiles could not be loaded."});
    routes.write("equalizer.createProfile", "POST", "/api/user/eq-profiles/", {
        .prepare = [](Json &parameters) {
            auto refusal = profileTitle(parameters);
            return refusal ? refusal : profilePayload(parameters);
        },
        .failure = "The profile could not be created. Your form is kept for retry.",
    });
    routes.write("equalizer.importProfile", "POST", "/api/user/eq-profiles/", {.prepare = importedProfile, .failure = "The profile could not be imported."});
    routes.write("equalizer.saveProfile", "PUT", "/api/user/eq-profiles/{publicId}", {
        .prepare = profilePayload,
        .accepted = [](Json &value, const Json &) {
            const std::string revision = std::to_string(value["version"].integer());
            std::string message = value["superseded"].boolean()
                ? "Saved as revision " + revision + "; another change had updated this profile."
                : "Saved current settings to \"" + value["name"].string() + "\" (revision " + revision + ").";
            value = Json::object({{"profile", value}, {"message", std::move(message)}});
        },
        .failure = "The profile could not be saved. Your draft is kept for retry.",
    });
    routes.write("equalizer.editProfile", "PUT", "/api/user/eq-profiles/{publicId}", {.prepare = profileTitle, .failure = "The profile details could not be saved."});
    routes.write("equalizer.activateProfile", "POST", "/api/user/eq-profiles/{publicId}/activate", {
        .prepare = [](Json &parameters) -> Refusal {
            parameters = Json::object({{"publicId", parameters["profile"]["publicId"]}});
            return std::nullopt;
        },
        .accepted = [audio](Json &value, const Json &parameters) {
            const Json &profile = parameters["profile"];
            const auto settings = profileSettings(profile["payload"], AudioPreferences::fromPayload(audio->state().payload));
            value = Json::object({
                {"settings", settings ? settings->toPayload() : Json()},
                {"message", settings ? "Activated \"" + profile["name"].string() + "\" and applied it to local playback. Account preferences were not changed."
                                     : "This profile contains settings this version cannot apply. You can still export it."},
            });
        },
        .failure = "The profile could not be activated.",
    });
    routes.write("equalizer.deleteProfile", "DELETE", "/api/user/eq-profiles/{publicId}", {.failure = "The profile could not be deleted."});

    constexpr const char *kNotSaved = "The assignment could not be saved. Your selection is still available; try again.";
    routes.read("equalizer.outputs", {.path = "/api/user/eq-output-assignments/", .rowsIn = "assignments", .failure = "The output assignments could not be loaded."});
    names.addAction("equalizer.checkOutput", [](const NamedCall &call) -> NamedOutcome {
        Json parameters = call.parameters;
        if (auto problem = outputAssignment(parameters)) return std::unexpected(std::move(*problem));
        return NamedReply{};
    });
    routes.write("equalizer.assignOutput", "POST", "/api/user/eq-output-assignments/", {.prepare = outputAssignment, .failure = kNotSaved});
    routes.write("equalizer.changeOutput", "PUT", "/api/user/eq-output-assignments/{publicId}", {.prepare = outputAssignment, .failure = kNotSaved});
    routes.write("equalizer.removeOutput", "DELETE", "/api/user/eq-output-assignments/{publicId}", {.failure = "The output assignment could not be removed."});
}

} // namespace

void addSettingsNames(Registry &names, Loop &loop, SignedInAccount &session, LiveUpdates &live)
{
    NamedRoutes routes(names, loop, session.api(), live);
    const auto audio = addPreferenceNames(names, routes, session);
    addAccountNames(routes, session);
    addDeviceNames(names, routes, loop, session.api());
    addSidebarNames(names, routes);
    names.addAction("sidebar.addItem", [&loop](const NamedCall &call) -> NamedOutcome {
        const Json &parameters = call.parameters;
        auto sections = withSidebarItem(parameters["sections"], parameters["sectionId"].string(), parameters["item"], loop.uuid());
        if (!sections) return std::unexpected(std::move(sections.error()));
        return NamedReply{.value = Json::object({{"sections", std::move(*sections)}})};
    });
    addEqualizerNames(names, routes, audio);
}

} // namespace baander::client
