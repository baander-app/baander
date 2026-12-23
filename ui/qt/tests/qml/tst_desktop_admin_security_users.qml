import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopAdminSecurityUsers"
    when: windowShown
    width: 1200
    height: 800

    Component {
        id: fakeAuthComponent
        QtObject {
            property bool isAdmin: true
            property bool isSuperAdmin: true
            property var roles: ["ROLE_ADMIN", "ROLE_SUPER_ADMIN"]
            function hasRole(role) { return roles.indexOf(role) >= 0 }
        }
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var handler: null
            property var calls: []

            function perform(method, path, body, query, callback) {
                const next = calls.slice();
                next.push({ method: method, path: path, body: body || {}, query: query || {} });
                calls = next;
                let response = handler ? handler(method, path, body || {}, query || {}) : null;
                if (!response) response = { ok: false, status: 404, data: null, error: "Unhandled",
                    errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: false };
                if (typeof callback === "function") callback(response);
                return calls.length;
            }

            function get(path, callback) { return perform("GET", path, {}, {}, callback); }
            function getWithQuery(path, query, callback) { return perform("GET", path, {}, query, callback); }
            function post(path, body, callback) { return perform("POST", path, body, {}, callback); }
            function postWithQuery(path, body, query, callback) { return perform("POST", path, body, query, callback); }
            function put(path, body, callback) { return perform("PUT", path, body, {}, callback); }
            function putWithQuery(path, body, query, callback) { return perform("PUT", path, body, query, callback); }
            function patch(path, body, callback) { return perform("PATCH", path, body, {}, callback); }
            function patchWithQuery(path, body, query, callback) { return perform("PATCH", path, body, query, callback); }
            function remove(path, body, callback) { return perform("DELETE", path, body, {}, callback); }
            function del(path, body, callback) { return perform("DELETE", path, body, {}, callback); }
            function removeWithQuery(path, body, query, callback) { return perform("DELETE", path, body, query, callback); }
            function request(method, path, body, query, callback) { return perform(String(method).toUpperCase(), path, body, query, callback); }
        }
    }

    Component {
        id: pageComponent
        AdminSecurityPage {}
    }

    Component {
        id: clientComponent
        ScriptedClient {}
    }

    function createClient(api) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api });
        tryCompare(client, "current", true);
        return client;
    }

    /** Waits for the answer to the operation of a dialog, and for the dialog when it opens again. */
    function finish(tab, state) {
        tryCompare(tab, state + "Busy", false);
        wait(0);
    }

    function ok(data) {
        return { ok: true, status: 200, data: data, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: false };
    }

    function fail(status, message, reason) {
        return { ok: false, status: status, data: null, error: message || "Request failed",
            errorCode: "", errorReason: reason || "", retryAfterSeconds: 0, networkError: false };
    }

    function lastCall(api, method, path) {
        for (let i = api.calls.length - 1; i >= 0; --i) {
            if (api.calls[i].method === method && api.calls[i].path === path) return api.calls[i];
        }
        return null;
    }

    function countCalls(api, method, path) {
        let count = 0;
        for (let i = 0; i < api.calls.length; ++i) {
            if (api.calls[i].method === method && (path === undefined || api.calls[i].path === path)) count += 1;
        }
        return count;
    }

    function baseUsers() {
        return [
            { publicId: "user-1", email: "admin@baander.app", name: "Admin",
              roles: ["ROLE_USER", "ROLE_ADMIN", "ROLE_SUPER_ADMIN"], disabled: false, guest: false,
              guestExpiresAt: null, createdAt: "2026-12-01T10:00:00Z", updatedAt: "2026-12-01T10:00:00Z" },
            { publicId: "user-2", email: null, name: "Friend",
              roles: ["ROLE_USER"], disabled: false, guest: true,
              guestExpiresAt: "2026-12-31T00:00:00Z", createdAt: "2026-12-02T10:00:00Z", updatedAt: "2026-12-02T10:00:00Z" },
            { publicId: "user-3", email: "member@baander.app", name: "Member",
              roles: ["ROLE_USER"], disabled: true, guest: false,
              guestExpiresAt: null, createdAt: "2026-12-03T10:00:00Z", updatedAt: "2026-12-03T10:00:00Z" }
        ];
    }

    function baseSettings() {
        return [
            { key: "language", label: "Language", type: "enum",
              options: [{ value: "en", label: "English" }, { value: "de", label: "German" }],
              userEditable: true, storedValue: "en", storedValueValid: true, value: "en", resetValue: "en", source: "user" },
            { key: "party.may_host", label: "May host parties", type: "boolean", options: [],
              userEditable: false, storedValue: null, storedValueValid: true, value: false, resetValue: false, source: "default" },
            { key: "player.max_bitrate", label: "Max bitrate", type: "integer", options: [],
              userEditable: true, storedValue: null, storedValueValid: true, value: 320, resetValue: 320, source: "default" },
            { key: "profile.note", label: "Note", type: "string", options: [],
              userEditable: false, storedValue: null, storedValueValid: true, value: "hi", resetValue: "", source: "server_default" }
        ];
    }

    function baseState() {
        return {
            users: baseUsers(),
            settings: baseSettings(),
            libraries: [
                { publicId: "lib1", name: "Music", slug: "music", type: "music", granted: true },
                { publicId: "lib2", name: "Movies", slug: "movies", type: "movie", granted: false }
            ],
            canCreateUsers: true,
            total: 3,
            failUsers: false,
            failCreate: false,
            failDelete: false
        };
    }

    function usersHandler(state) {
        return function(method, path, body, query) {
            if (method === "GET" && path === "/api/admin/users") {
                if (state.failUsers) return fail(500, "Users unavailable");
                return ok({ data: state.users, meta: { total: state.total, limit: 50, offset: 0 } });
            }
            if (method === "GET" && path === "/api/admin/settings") {
                return ok({ data: [{ key: "admin.can_create_users", value: state.canCreateUsers },
                    { key: "admin.can_view_users", value: true }] });
            }
            if (method === "GET" && path === "/api/libraries") {
                return ok({ data: state.libraries.map(function(lib) {
                    return { publicId: lib.publicId, name: lib.name, slug: lib.slug, type: lib.type, sortOrder: 1 };
                }) });
            }
            if (method === "POST" && path === "/api/admin/users") {
                if (state.failCreate) return fail(422, "Email already taken");
                const created = { publicId: "user-new", email: body.email, name: body.name,
                    roles: body.roles || ["ROLE_USER"], disabled: false, guest: false, guestExpiresAt: null,
                    createdAt: "2026-12-19T10:00:00Z", updatedAt: "2026-12-19T10:00:00Z" };
                state.users = state.users.concat([created]);
                state.total += 1;
                return ok({ data: created });
            }
            if (method === "POST" && path === "/api/admin/users/guests") {
                const guest = { publicId: "guest-new", email: null, name: body.name, roles: ["ROLE_USER"],
                    disabled: false, guest: true, guestExpiresAt: "2027-01-01T00:00:00Z",
                    createdAt: "2026-12-19T10:00:00Z", updatedAt: "2026-12-19T10:00:00Z" };
                state.users = state.users.concat([guest]);
                return ok({ data: { user: guest, setupUrl: "https://baander.app/guest-setup#token=new",
                    setupLinkExpiresAt: "2026-12-20T10:00:00Z" } });
            }
            if (method === "POST" && path === "/api/admin/users/user-2/setup-link") {
                return ok({ data: { user: state.users[1], setupUrl: "https://baander.app/guest-setup#token=fresh",
                    setupLinkExpiresAt: "2026-12-20T12:00:00Z" } });
            }
            if (method === "POST" && path === "/api/admin/users/user-2/extend") {
                state.users[1].guestExpiresAt = "2027-01-31T00:00:00Z";
                return ok({ data: state.users[1] });
            }
            if (method === "PATCH" || method === "DELETE" || path.indexOf("/api/admin/users/") === 0) {
                const parts = path.split("/");
                const publicId = parts[4];
                let user = null;
                for (let i = 0; i < state.users.length; ++i) if (state.users[i].publicId === publicId) user = state.users[i];
                if (!user) return fail(404, "User not found");
                if (method === "PATCH" && parts.length === 5) {
                    if (body.name !== undefined) user.name = body.name;
                    if (body.email !== undefined) user.email = body.email;
                    return ok({ data: user });
                }
                if (method === "DELETE" && parts.length === 5) {
                    if (state.failDelete) return fail(409, "User is the only enabled super admin");
                    state.users = state.users.filter(function(entry) { return entry.publicId !== publicId; });
                    return ok({ data: null });
                }
                if (method === "POST" && parts[5] === "roles") {
                    user.roles = body.roles;
                    return ok({ data: user });
                }
                if (method === "POST" && parts[5] === "reset-password") return ok({ data: { message: "Password reset" } });
                if (method === "POST" && parts[5] === "reset-totp") return ok({ data: user });
                if (method === "POST" && parts[5] === "verify-email") {
                    user.emailVerifiedAt = "2026-12-19T10:00:00Z";
                    return ok({ data: user });
                }
                if (method === "POST" && parts[5] === "disable") { user.disabled = true; return ok({ data: user }); }
                if (method === "POST" && parts[5] === "enable") { user.disabled = false; return ok({ data: user }); }
                if (method === "POST" && parts[5] === "extend") {
                    user.guestExpiresAt = body.expiry === "never" ? null : "2027-02-01T00:00:00Z";
                    return ok({ data: user });
                }
                if (method === "POST" && parts[5] === "setup-link") {
                    return ok({ data: { user: user, setupUrl: "https://baander.app/guest-setup#token=fresh",
                        setupLinkExpiresAt: "2026-12-20T12:00:00Z" } });
                }
                if (parts[5] === "libraries") {
                    if (method === "GET") {
                        return ok({ data: state.libraries.map(function(lib) {
                            return { libraryId: lib.publicId, name: lib.name, slug: lib.slug, type: lib.type, granted: lib.granted };
                        }) });
                    }
                    if (method === "PUT" || method === "DELETE") {
                        const libraryId = parts[6];
                        let row = null;
                        for (let i = 0; i < state.libraries.length; ++i) {
                            if (state.libraries[i].publicId === libraryId) {
                                state.libraries[i].granted = method === "PUT";
                                row = state.libraries[i];
                            }
                        }
                        if (!row) return fail(404, "Library not found");
                        return ok({ data: { libraryId: row.publicId, name: row.name, slug: row.slug,
                            type: row.type, granted: row.granted } });
                    }
                }
                if (parts[5] === "settings") {
                    if (method === "GET") return ok({ data: state.settings });
                    const key = parts[6];
                    let setting = null;
                    for (let i = 0; i < state.settings.length; ++i) if (state.settings[i].key === key) setting = state.settings[i];
                    if (!setting) return fail(404, "Setting not found");
                    if (method === "PUT") {
                        setting.storedValue = body.value;
                        setting.storedValueValid = true;
                        setting.value = body.value;
                        setting.source = "user";
                    } else if (method === "DELETE") {
                        setting.storedValue = null;
                        setting.value = setting.resetValue;
                        setting.source = "default";
                    }
                    return ok({ data: setting });
                }
            }
            return fail(404, "Unhandled " + method + " " + path);
        };
    }

    function createPage(api, auth) {
        const page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem, { client: createClient(api), auth: auth });
        wait(0);
        return page;
    }

    function waitTab(page) {
        const tab = page.contentLoader.item;
        verify(tab !== null);
        return tab;
    }

    function test_security_page_gate_users_list_filters_pagination_and_errors() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const nonAdmin = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        nonAdmin.isAdmin = false;
        nonAdmin.isSuperAdmin = false;
        nonAdmin.roles = [];
        const deniedPage = createPage(api, nonAdmin);
        compare(deniedPage.routeName, "admin.security");
        compare(deniedPage.title, "Security");
        verify(deniedPage.accessDeniedState.visible);
        compare(api.calls.length, 0);

        const state = baseState();
        state.total = 60;
        api.handler = usersHandler(state);
        const page = createPage(api, createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem));
        const tab = waitTab(page);
        tryCompare(tab, "loading", false);
        compare(tab.users.length, 3);
        compare(tab.total, 60);
        compare(tab.users[0].roleLabels, ["USER", "ADMIN", "SUPER_ADMIN"]);
        verify(tab.nextButton.enabled);
        verify(!tab.previousButton.enabled);
        tab.setRoleFilter("ROLE_ADMIN");
        tryVerify(() => lastCall(api, "GET", "/api/admin/users").query.role === "ROLE_ADMIN");
        tryCompare(tab, "loading", false);
        tab.setStatusFilter("disabled");
        tryVerify(() => lastCall(api, "GET", "/api/admin/users").query.disabled === true);
        tryCompare(tab, "loading", false);
        tab.nextPage();
        tryVerify(() => lastCall(api, "GET", "/api/admin/users").query.offset === 50);
        tryCompare(tab, "loading", false);
        tab.previousPage();
        tryVerify(() => lastCall(api, "GET", "/api/admin/users").query.offset === 0);
        tryCompare(tab, "loading", false);

        // List error and retry.
        state.failUsers = true;
        tab.reloadUsers();
        tryCompare(tab, "errorText", "Users unavailable");
        state.failUsers = false;
        tab.reloadUsers();
        tryCompare(tab, "errorText", "");

        // 403 gives the server's list-denied message.
        const deniedApi = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        deniedApi.handler = function(method, path) {
            if (method === "GET" && path === "/api/admin/users") return fail(403, "Forbidden");
            if (method === "GET" && path === "/api/admin/settings") return ok({ data: [] });
            return fail(404, "Unhandled");
        };
        const deniedListPage = createPage(deniedApi, createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem));
        const deniedTab = waitTab(deniedListPage);
        tryCompare(deniedTab, "loading", false);
        verify(deniedTab.listDenied);
    }

    function test_create_edit_roles_library_access_password_totp_verify_toggle_delete() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const state = baseState();
        api.handler = usersHandler(state);
        const page = createPage(api, createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem));
        const tab = waitTab(page);
        tryCompare(tab, "loading", false);

        // Create user with role, then error state on failure.
        tab.openCreate();
        wait(0);
        tab.createEmail = "new@baander.app";
        tab.createName = "New User";
        tab.createPassword = "password1";
        tab.createRole = "ROLE_ADMIN";
        tab.createDialog.confirmButton.activate();
        finish(tab, "create");
        const createCall = lastCall(api, "POST", "/api/admin/users");
        compare(createCall.body.email, "new@baander.app");
        compare(createCall.body.name, "New User");
        compare(createCall.body.roles[0], "ROLE_ADMIN");
        verify(tab.createDialog.opened === false);
        compare(tab.actionNotice, "User created.");

        state.failCreate = true;
        tab.openCreate();
        wait(0);
        tab.createEmail = "bad@baander.app";
        tab.createName = "Bad";
        tab.createPassword = "password1";
        tab.createDialog.confirmButton.activate();
        finish(tab, "create");
        compare(tab.createError, "Email already taken");
        verify(tab.createDialog.opened);
        state.failCreate = false;
        tab.createDialog.close();
        wait(0);

        // Edit name, email and language setting together.
        tryCompare(tab, "loading", false);
        const adminUser = tab.users[0];
        tab.openEdit(adminUser);
        wait(0);
        tryCompare(tab, "editSettingsLoading", false);
        verify(tab.editLanguageSetting !== null);
        compare(tab.editLanguageSetting.key, "language");
        tab.editName = "New Admin";
        tab.editEmail = "new-admin@baander.app";
        tab.editLanguageSelection = "de";
        tab.editDialog.confirmButton.activate();
        finish(tab, "edit");
        const languageCall = lastCall(api, "PUT", "/api/admin/users/user-1/settings/language");
        verify(languageCall !== null);
        compare(languageCall.body.value, "de");
        const patchCall = lastCall(api, "PATCH", "/api/admin/users/user-1");
        verify(patchCall !== null);
        compare(patchCall.body.name, "New Admin");
        compare(patchCall.body.email, "new-admin@baander.app");
        verify(tab.editDialog.opened === false);

        // Roles.
        tab.openAssignRoles(tab.users[0]);
        wait(0);
        tab.rolesAdmin = true;
        tab.rolesSuperAdmin = true;
        tab.rolesDialog.confirmButton.activate();
        finish(tab, "roles");
        const rolesCall = lastCall(api, "POST", "/api/admin/users/user-1/roles");
        compare(rolesCall.body.roles.length, 3);
        compare(rolesCall.body.roles[2], "ROLE_SUPER_ADMIN");
        verify(tab.rolesDialog.opened === false);

        // Library access assign/remove.
        tab.openLibraries(tab.users[0]);
        wait(0);
        tryCompare(tab, "librariesLoading", false);
        compare(tab.libraryAccessRows.length, 2);
        tab.toggleLibraryAccess("lib1", false);
        tab.toggleLibraryAccess("lib2", true);
        tab.librariesDialog.confirmButton.activate();
        tryCompare(tab, "librariesSaving", false);
        wait(0);
        verify(lastCall(api, "DELETE", "/api/admin/users/user-1/libraries/lib1") !== null);
        const grantCall = lastCall(api, "PUT", "/api/admin/users/user-1/libraries/lib2");
        verify(grantCall !== null);
        verify(tab.librariesDialog.opened === false);
        compare(tab.actionNotice, "Library access saved.");

        // Reset password validation and success.
        tab.openResetPassword(tab.users[0]);
        wait(0);
        tab.resetPasswordValue = "short";
        tab.resetPasswordConfirm = "short";
        tab.resetPasswordDialog.confirmButton.activate();
        finish(tab, "resetPassword");
        verify(tab.resetPasswordError.indexOf("at least 8") >= 0);
        verify(tab.resetPasswordDialog.opened);
        tab.resetPasswordValue = "newpass123";
        tab.resetPasswordConfirm = "different";
        tab.resetPasswordDialog.confirmButton.activate();
        finish(tab, "resetPassword");
        verify(tab.resetPasswordError.indexOf("do not match") >= 0);
        tab.resetPasswordConfirm = "newpass123";
        tab.resetPasswordDialog.confirmButton.activate();
        finish(tab, "resetPassword");
        const passwordCall = lastCall(api, "POST", "/api/admin/users/user-1/reset-password");
        verify(passwordCall !== null);
        compare(passwordCall.body.password, "newpass123");
        compare(tab.actionNotice, "Password reset");
        verify(tab.resetPasswordDialog.opened === false);

        // Reset TOTP confirm.
        tab.openResetTotp(tab.users[0]);
        wait(0);
        verify(tab.resetTotpDialog.opened);
        tab.resetTotpDialog.confirmButton.activate();
        finish(tab, "resetTotp");
        verify(lastCall(api, "POST", "/api/admin/users/user-1/reset-totp") !== null);
        compare(tab.actionNotice, "TOTP is off.");

        // Verify email.
        tab.verifyUserEmail(tab.users[0]);
        tryCompare(tab, "actionNotice", "Email marked verified.");
        verify(lastCall(api, "POST", "/api/admin/users/user-1/verify-email") !== null);
        compare(tab.actionNotice, "Email marked verified.");

        // Enable and disable with confirmation.
        tryCompare(tab, "loading", false);
        let member = null;
        for (let i = 0; i < tab.users.length; ++i) if (tab.users[i].publicId === "user-3") member = tab.users[i];
        verify(member !== null);
        tab.openToggle(member);
        wait(0);
        compare(tab.toggleDialog.title, "Enable User");
        tab.toggleDialog.confirmButton.activate();
        finish(tab, "toggle");
        verify(lastCall(api, "POST", "/api/admin/users/user-3/enable") !== null);
        compare(tab.actionNotice, "User enabled.");

        tryCompare(tab, "loading", false);
        tab.openToggle(tab.users[0]);
        wait(0);
        compare(tab.toggleDialog.title, "Disable User");
        tab.toggleDialog.confirmButton.activate();
        finish(tab, "toggle");
        verify(lastCall(api, "POST", "/api/admin/users/user-1/disable") !== null);

        // Delete with refusal then confirmation.
        tryCompare(tab, "loading", false);
        member = null;
        for (let j = 0; j < tab.users.length; ++j) if (tab.users[j].publicId === "user-3") member = tab.users[j];
        verify(member !== null);
        state.failDelete = true;
        tab.openDelete(member);
        wait(0);
        tab.deleteDialog.confirmButton.activate();
        finish(tab, "delete");
        compare(tab.deleteError, "User is the only enabled super admin");
        verify(tab.deleteDialog.opened);
        state.failDelete = false;
        tab.deleteDialog.confirmButton.activate();
        finish(tab, "delete");
        verify(lastCall(api, "DELETE", "/api/admin/users/user-3") !== null);
        compare(tab.actionNotice, "User deleted.");
        verify(tab.deleteDialog.opened === false);
    }

    function test_guest_create_extend_setup_link_settings_and_hosting() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const state = baseState();
        api.handler = usersHandler(state);
        const page = createPage(api, createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem));
        const tab = waitTab(page);
        tryCompare(tab, "loading", false);
        verify(tab.createGuestButton.visible);

        // Create guest, show one-time setup link and discard it on Done.
        tab.openCreateGuest();
        wait(0);
        tryCompare(tab, "guestLibrariesLoading", false);
        compare(tab.guestLibraries.length, 2);
        tab.guestName = "New Friend";
        tab.guestExpiry = "week";
        tab.toggleGuestLibrary("lib1", true);
        tab.toggleGuestLibrary("lib2", true);
        tab.createGuestDialog.confirmButton.activate();
        finish(tab, "guest");
        const guestCall = lastCall(api, "POST", "/api/admin/users/guests");
        compare(guestCall.body.name, "New Friend");
        compare(guestCall.body.expiry, "week");
        compare(guestCall.body.libraries.length, 2);
        verify(tab.guestSetupLink !== null);
        compare(tab.guestSetupLink.setupUrl, "https://baander.app/guest-setup#token=new");
        tryVerify(function() { return tab.createGuestDialog.opened; });
        tab.createGuestDialog.confirmButton.activate();
        finish(tab, "guest");
        verify(tab.guestSetupLink === null);
        verify(tab.createGuestDialog.opened === false);

        // Extend existing guest.
        tryCompare(tab, "loading", false);
        let guest = null;
        for (let i = 0; i < tab.users.length; ++i) if (tab.users[i].guest === true) guest = tab.users[i];
        verify(guest !== null);
        tab.openExtend(guest);
        wait(0);
        tab.extendExpiry = "month";
        tab.extendDialog.confirmButton.activate();
        finish(tab, "extend");
        const extendCall = lastCall(api, "POST", "/api/admin/users/" + guest.publicId + "/extend");
        compare(extendCall.body.expiry, "month");
        compare(tab.actionNotice, "Guest account extended.");

        // Issue a new setup link with confirmation, then discard it.
        tab.openSetupLink(guest);
        wait(0);
        verify(tab.setupLinkDialog.opened);
        tab.setupLinkDialog.confirmButton.activate();
        finish(tab, "setupLink");
        const linkCall = lastCall(api, "POST", "/api/admin/users/" + guest.publicId + "/setup-link");
        verify(linkCall !== null);
        tryVerify(function() { return tab.setupLinkDialog.opened; });
        compare(tab.setupLinkResult.setupUrl, "https://baander.app/guest-setup#token=fresh");
        tab.setupLinkDialog.confirmButton.activate();
        finish(tab, "setupLink");
        verify(tab.setupLinkResult === null);
        verify(tab.setupLinkDialog.opened === false);

        // Per-user settings list, edit and reset.
        const adminUser = tab.users[0];
        tab.openSettings(adminUser);
        wait(0);
        tryCompare(tab, "settingsLoading", false);
        compare(tab.userSettings.length, 4);
        const booleanSetting = tab.userSettings[1];
        tab.setSettingValue(booleanSetting, true);
        tryCompare(tab, "settingsBusyKey", "");
        const booleanCall = lastCall(api, "PUT", "/api/admin/users/user-1/settings/party.may_host");
        compare(booleanCall.body.value, true);
        compare(tab.userSettings[1].value, true);
        verify(tab.settingsNotice.indexOf("May host parties saved") >= 0);

        const integerSetting = tab.userSettings[2];
        tab.setDraftText("player.max_bitrate", "not-a-number");
        tab.submitDraftSetting(integerSetting);
        verify(tab.settingsError.indexOf("whole number") >= 0);
        tab.setDraftText("player.max_bitrate", "512");
        tab.submitDraftSetting(integerSetting);
        tryCompare(tab, "settingsBusyKey", "");
        const integerCall = lastCall(api, "PUT", "/api/admin/users/user-1/settings/player.max_bitrate");
        compare(integerCall.body.value, 512);
        compare(tab.userSettings[2].value, 512);

        const enumSetting = tab.userSettings[0];
        tab.resetSetting(enumSetting);
        tryCompare(tab, "settingsBusyKey", "");
        verify(lastCall(api, "DELETE", "/api/admin/users/user-1/settings/language") !== null);
        compare(tab.userSettings[0].storedValue, null);
        compare(tab.userSettings[0].value, "en");

        // Hosting permission quick toggle reads and sets party.may_host.
        const before = Number(countCalls(api, "PUT", "/api/admin/users/user-1/settings/party.may_host"));
        tab.toggleHosting(adminUser);
        tryCompare(tab, "actionNotice", "Admin may no longer host parties.");
        const hostingCall = lastCall(api, "PUT", "/api/admin/users/user-1/settings/party.may_host");
        verify(hostingCall !== null);
        compare(hostingCall.body.value, false);
        compare(Number(countCalls(api, "PUT", "/api/admin/users/user-1/settings/party.may_host")), before + 1);
        compare(tab.actionNotice, "Admin may no longer host parties.");
    }

    function test_non_super_admin_gating_and_create_user_permission() {
        const state = baseState();
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        api.handler = usersHandler(state);
        const adminAuth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        adminAuth.isSuperAdmin = false;
        adminAuth.roles = ["ROLE_ADMIN"];
        const page = createPage(api, adminAuth);
        const tab = waitTab(page);
        tryCompare(tab, "loading", false);
        verify(tab.createUserButton.visible);
        verify(tab.createGuestButton.visible === false);
        verify(!tab.isSuperAdmin);

        // Only the read-only View action is shown for ordinary admins.
        const editButton = findChild(tab, "userEditButton-user-1");
        verify(editButton !== null);
        compare(editButton.text, "View");
        const deleteButton = findChild(tab, "userDeleteButton-user-1");
        if (deleteButton !== null) verify(deleteButton.visible === false);

        // Create user sends ROLE_USER only even if a role was set.
        tab.openCreate();
        wait(0);
        tab.createEmail = "plain@baander.app";
        tab.createName = "Plain";
        tab.createPassword = "password1";
        tab.createRole = "ROLE_SUPER_ADMIN";
        tab.createDialog.confirmButton.activate();
        finish(tab, "create");
        const createCall = lastCall(api, "POST", "/api/admin/users");
        compare(createCall.body.roles.length, 1);
        compare(createCall.body.roles[0], "ROLE_USER");

        // Without admin.can_create_users the Create User button is hidden.
        state.canCreateUsers = false;
        const secondApi = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        secondApi.handler = usersHandler(state);
        const secondPage = createPage(secondApi, adminAuth);
        const secondTab = waitTab(secondPage);
        tryCompare(secondTab, "loading", false);
        tryCompare(secondTab, "canCreateUsers", false);
        verify(secondTab.createUserButton.visible === false);
    }
}
