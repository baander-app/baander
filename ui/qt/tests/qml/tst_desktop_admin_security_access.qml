import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopAdminSecurityAccess"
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
        id: fakeRouterComponent
        QtObject {
            property string route: "/admin/security"
            property var query: ({})
            property string lastReplacement: ""
            function applyPath(path) {
                const target = String(path);
                const next = {};
                const question = target.indexOf("?");
                if (question >= 0) {
                    const parts = target.slice(question + 1).split("&");
                    for (let i = 0; i < parts.length; ++i) {
                        if (parts[i].length === 0) continue;
                        const equals = parts[i].indexOf("=");
                        const key = equals >= 0 ? parts[i].slice(0, equals) : parts[i];
                        const value = equals >= 0 ? parts[i].slice(equals + 1) : "";
                        next[decodeURIComponent(key)] = decodeURIComponent(value);
                    }
                }
                query = next;
                route = target;
            }
            function replace(path) { lastReplacement = String(path); applyPath(path); }
            function navigate(path) { applyPath(path); }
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
        id: textComponent
        TextEdit {}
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

    function ok(data, status) {
        return { ok: true, status: status || 200, data: data, error: "", errorCode: "", errorReason: "",
            retryAfterSeconds: 0, networkError: false };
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

    function createPage(api, auth, router) {
        const properties = Object.assign({ client: createClient(api), auth: auth }, router !== undefined ? { router: router } : {});
        const page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem, properties);
        wait(0);
        return page;
    }

    function openTab(page, key) {
        page.selectTab(key);
        wait(0);
        const tab = page.contentLoader.item;
        verify(tab !== null);
        return tab;
    }

    function loginBlocksHandler(state) {
        return function(method, path, body, query) {
            if (method === "GET" && path === "/api/admin/login-blocks") {
                if (state.loadFail) return fail(500, "Blocks unavailable");
                const offset = query.offset !== undefined ? Number(query.offset) : 0;
                return ok({ data: state.blocks.slice(offset, offset + 25),
                    meta: { total: state.total, limit: 25, offset: offset } });
            }
            if (method === "DELETE" && path === "/api/admin/login-blocks") {
                if (state.clearFail) return fail(403, "Super admin required");
                state.blocks = [];
                state.total = 0;
                return ok({ data: null }, 204);
            }
            if (method === "DELETE" && path.indexOf("/api/admin/login-blocks/") === 0) {
                if (state.deleteFail) return fail(500, "Delete refused");
                const id = path.split("/").pop();
                state.blocks = state.blocks.filter(function(block) { return block.publicId !== id; });
                state.total = Math.max(0, state.total - 1);
                return ok({ data: null }, 204);
            }
            return fail(404, "Unhandled " + method + " " + path);
        };
    }

    function test_login_blocks_list_pagination_delete_clear_and_gating() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const state = {
            blocks: [
                { publicId: "block-1", ipAddress: "203.0.113.10", email: "bot@baander.app",
                  fieldValue: "spam Website", userAgent: "Bot/1.0", createdAt: "2026-12-18T10:00:00Z" },
                { publicId: "block-2", ipAddress: "203.0.113.11", email: "",
                  fieldValue: "honeypot", userAgent: "Bot/2.0", createdAt: "2026-12-18T11:00:00Z" }
            ],
            total: 30,
            loadFail: false,
            deleteFail: false,
            clearFail: false
        };
        api.handler = loginBlocksHandler(state);
        const page = createPage(api, auth);
        const tab = openTab(page, "login-blocks");
        tryCompare(tab, "loading", false);
        compare(tab.total, 30);
        compare(tab.blocks.length, 2);
        compare(tab.truncate("abcdefghijklmnopqrstuvwxyz0123456789", 10), "abcdefghij…");
        verify(tab.clearAllButton.visible);
        verify(tab.nextButton.enabled);
        verify(!tab.previousButton.enabled);
        tab.nextPage();
        tryVerify(() => lastCall(api, "GET", "/api/admin/login-blocks").query.offset === 25);
        tryCompare(tab, "loading", false);
        verify(tab.previousButton.enabled);
        tab.previousPage();
        tryVerify(() => lastCall(api, "GET", "/api/admin/login-blocks").query.offset === 0);
        tryCompare(tab, "loading", false);

        // Delete one with refusal then confirmation.
        state.deleteFail = true;
        tab.openDelete(tab.blocks[0]);
        wait(0);
        verify(tab.deleteDialog.opened);
        tab.deleteDialog.confirmButton.activate();
        finish(tab, "delete");
        compare(tab.deleteError, "Delete refused");
        verify(tab.deleteDialog.opened);
        state.deleteFail = false;
        tab.deleteDialog.confirmButton.activate();
        finish(tab, "delete");
        verify(lastCall(api, "DELETE", "/api/admin/login-blocks/block-1") !== null);
        compare(tab.noticeText, "Login block deleted.");
        verify(tab.deleteDialog.opened === false);

        // Clear all with confirmation and error visibility.
        tryCompare(tab, "loading", false);
        state.clearFail = true;
        tab.openClear();
        wait(0);
        verify(tab.clearDialog.opened);
        tab.clearDialog.confirmButton.activate();
        finish(tab, "clear");
        compare(tab.clearError, "Super admin required");
        verify(tab.clearDialog.opened);
        state.clearFail = false;
        tab.clearDialog.confirmButton.activate();
        finish(tab, "clear");
        verify(lastCall(api, "DELETE", "/api/admin/login-blocks") !== null);
        compare(tab.noticeText, "All login blocks deleted.");
        verify(tab.clearDialog.opened === false);

        // Error and retry.
        state.loadFail = true;
        state.total = 1;
        tab.reload();
        tryCompare(tab, "errorText", "Blocks unavailable");
        state.loadFail = false;
        tab.reload();
        tryCompare(tab, "errorText", "");

        // Ordinary admins cannot clear all; the server requires a super admin.
        const adminAuth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        adminAuth.isSuperAdmin = false;
        adminAuth.roles = ["ROLE_ADMIN"];
        const adminPage = createPage(api, adminAuth);
        const adminTab = openTab(adminPage, "login-blocks");
        tryCompare(adminTab, "loading", false);
        verify(adminTab.clearAllButton.visible === false);
    }

    function oauthHandler(state) {
        return function(method, path, body) {
            if (method === "GET" && path === "/api/admin/oauth/clients") {
                if (state.loadFail) return fail(500, "Clients unavailable");
                return ok({ data: state.clients });
            }
            if (method === "POST" && path === "/api/admin/oauth/clients") {
                if (state.createFail) return fail(422, "Name already used");
                const created = {
                    clientId: "client-new", name: body.name, type: body.type,
                    authMethod: body.authMethod ? body.authMethod : (body.type === "confidential" ? "client_secret_post" : "none"),
                    jwksUri: body.jwksUri ? body.jwksUri : null,
                    redirectUris: body.redirectUris ? body.redirectUris : [],
                    revoked: false, createdAt: "2026-12-19T10:00:00Z", updatedAt: "2026-12-19T10:00:00Z",
                    clientSecret: body.type === "confidential" && body.authMethod !== "private_key_jwt" ? "secret-xyz" : null
                };
                state.clients = state.clients.concat([created]);
                return ok({ data: created }, 201);
            }
            if (method === "POST" && path.indexOf("/api/admin/oauth/clients/") === 0) {
                const parts = path.split("/");
                const clientId = parts[5];
                const action = parts[6];
                let client = null;
                for (let i = 0; i < state.clients.length; ++i) {
                    if (state.clients[i].clientId === clientId) client = state.clients[i];
                }
                if (!client) return fail(404, "Client not found");
                if (action === "rotate-secret") {
                    if (state.rotateFail) return fail(409, "Not a secret client");
                    const credentials = Object.assign({}, client, { clientSecret: "rotated-secret" });
                    return ok({ data: credentials });
                }
                if (action === "keys") {
                    if (state.keysFail) return fail(422, "Invalid JWKS");
                    client.jwksUri = body.jwksUri ? body.jwksUri : null;
                    return ok({ data: client });
                }
                if (action === "revoke") {
                    if (state.revokeFail) return fail(500, "Revoke refused");
                    client.revoked = true;
                    return ok({ data: client });
                }
            }
            return fail(404, "Unhandled " + method + " " + path);
        };
    }

    function baseClients() {
        return [
            { clientId: "first-party", name: "Bånder Web", type: "first_party", authMethod: "none",
              jwksUri: null, redirectUris: ["https://baander.app/callback"], revoked: false,
              createdAt: "2026-12-01T10:00:00Z", updatedAt: "2026-12-01T10:00:00Z" },
            { clientId: "secret-1", name: "Server App", type: "confidential", authMethod: "client_secret_post",
              jwksUri: null, redirectUris: ["https://app.baander.app/cb"], revoked: false,
              createdAt: "2026-12-02T10:00:00Z", updatedAt: "2026-12-02T10:00:00Z" },
            { clientId: "keys-1", name: "Key App", type: "confidential", authMethod: "private_key_jwt",
              jwksUri: "https://app.baander.app/jwks.json", redirectUris: ["https://app.baander.app/cb"],
              revoked: false, createdAt: "2026-12-03T10:00:00Z", updatedAt: "2026-12-03T10:00:00Z" },
            { clientId: "revoked-1", name: "Old Device", type: "device", authMethod: "none",
              jwksUri: null, redirectUris: [], revoked: true,
              createdAt: "2026-12-04T10:00:00Z", updatedAt: "2026-12-04T10:00:00Z" }
        ];
    }

    function test_oauth_clients_create_rotate_replace_keys_revoke_and_validation() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const state = { clients: baseClients(), loadFail: false, createFail: false,
            rotateFail: false, keysFail: false, revokeFail: false };
        api.handler = oauthHandler(state);
        const page = createPage(api, auth);
        const tab = openTab(page, "oauth-clients");
        tryCompare(tab, "loading", false);
        compare(tab.clients.length, 4);
        verify(tab.createClientButton.visible);
        compare(tab.clients[0].typeLabel, "First party");
        compare(tab.clients[2].authMethodLabel, "Signing keys");

        // Create public client; invalid redirect is refused before the API call.
        tab.openCreate();
        wait(0);
        tab.createName = "My App";
        tab.createType = "public";
        tab.createRedirectText = "http://player.baander.app/cb";
        tab.createDialog.confirmButton.activate();
        finish(tab, "create");
        verify(tab.createError.indexOf("loopback") >= 0);
        compare(lastCall(api, "POST", "/api/admin/oauth/clients"), null);
        verify(tab.createDialog.opened);
        tab.createRedirectText = "https://app.baander.app/cb\napp.baander.tv:/callback";
        tab.createDialog.confirmButton.activate();
        finish(tab, "create");
        const publicCall = lastCall(api, "POST", "/api/admin/oauth/clients");
        verify(publicCall !== null);
        compare(publicCall.body.name, "My App");
        compare(publicCall.body.type, "public");
        compare(publicCall.body.redirectUris.length, 2);
        verify(tab.createDialog.opened === false);
        compare(tab.noticeText, "OAuth client created.");

        // Create confidential client with a secret; secret shows once and is discarded on Done.
        tab.openCreate();
        wait(0);
        tab.createName = "Server Two";
        tab.createType = "confidential";
        tab.createRedirectText = "https://app.baander.app/cb";
        tab.createAuthMethod = "client_secret_post";
        tab.createDialog.confirmButton.activate();
        finish(tab, "create");
        const secretCall = lastCall(api, "POST", "/api/admin/oauth/clients");
        compare(secretCall.body.type, "confidential");
        verify(tab.createResult !== null);
        compare(tab.createResult.clientSecret, "secret-xyz");
        tryVerify(function() { return tab.createDialog.opened; });
        tab.copyText(tab.createResult.clientSecret);
        tab.createDialog.confirmButton.activate();
        finish(tab, "create");
        verify(tab.createResult === null);
        // Only the clipboard has the secret now.
        compare(findChild(tab, "oauthClipboard").text, "");
        const target = createTemporaryObject(textComponent, testCase);
        target.paste();
        compare(target.text, "secret-xyz");
        verify(tab.createDialog.opened === false);

        // Create private_key_jwt client with inline JWKS validation.
        tab.openCreate();
        wait(0);
        tab.createName = "Key Client";
        tab.createType = "confidential";
        tab.createRedirectText = "https://app.baander.app/cb";
        tab.createAuthMethod = "private_key_jwt";
        tab.createKeyKind = "jwksUri";
        tab.createKeyValue = "http://keys.baander.app/jwks";
        tab.createDialog.confirmButton.activate();
        finish(tab, "create");
        verify(tab.createError.indexOf("https") >= 0);
        tab.createKeyKind = "jwks";
        tab.createKeyValue = "{\"keys\":[]}";
        tab.createDialog.confirmButton.activate();
        finish(tab, "create");
        verify(tab.createError.indexOf("keys") >= 0);
        tab.createKeyValue = "{\"keys\":[{\"kty\":\"EC\",\"kid\":\"k1\"}]}";
        tab.createDialog.confirmButton.activate();
        finish(tab, "create");
        const keyCall = lastCall(api, "POST", "/api/admin/oauth/clients");
        compare(keyCall.body.authMethod, "private_key_jwt");
        compare(keyCall.body.jwks.keys.length, 1);
        verify(keyCall.body.jwksUri === undefined);

        // Create failure stays visible in the reopened dialog.
        state.createFail = true;
        tab.openCreate();
        wait(0);
        tab.createName = "Taken";
        tab.createRedirectText = "https://app.baander.app/cb";
        tab.createDialog.confirmButton.activate();
        finish(tab, "create");
        compare(tab.createError, "Name already used");
        tryVerify(function() { return tab.createDialog.opened; });
        state.createFail = false;
        tab.createDialog.close();
        wait(0);

        // Rotate secret.
        tryCompare(tab, "loading", false);
        tab.openRotate(tab.clients[1]);
        wait(0);
        tab.rotateDialog.confirmButton.activate();
        finish(tab, "rotate");
        const rotateCall = lastCall(api, "POST", "/api/admin/oauth/clients/secret-1/rotate-secret");
        verify(rotateCall !== null);
        compare(tab.rotateSecret, "rotated-secret");
        tryVerify(function() { return tab.rotateDialog.opened; });
        tab.rotateDialog.confirmButton.activate();
        finish(tab, "rotate");
        compare(tab.rotateSecret, "");
        verify(tab.rotateDialog.opened === false);

        // Replace keys with URL, then refusal visible.
        tryCompare(tab, "loading", false);
        tab.openReplace(tab.clients[2]);
        wait(0);
        tab.replaceKind = "jwksUri";
        tab.replaceValue = "https://app.baander.app/new-jwks.json";
        tab.replaceKeysDialog.confirmButton.activate();
        finish(tab, "replace");
        const replaceCall = lastCall(api, "POST", "/api/admin/oauth/clients/keys-1/keys");
        compare(replaceCall.body.jwksUri, "https://app.baander.app/new-jwks.json");
        compare(tab.noticeText, "Client keys replaced.");
        verify(tab.replaceKeysDialog.opened === false);

        state.keysFail = true;
        tab.openReplace(tab.clients[2]);
        wait(0);
        tab.replaceKind = "jwks";
        tab.replaceValue = "{\"keys\":[{\"kty\":\"EC\"}]}";
        tab.replaceKeysDialog.confirmButton.activate();
        finish(tab, "replace");
        compare(tab.replaceError, "Invalid JWKS");
        tryVerify(function() { return tab.replaceKeysDialog.opened; });
        state.keysFail = false;
        tab.replaceKeysDialog.close();
        wait(0);

        // Revoke with confirmation and error visibility.
        tryCompare(tab, "loading", false);
        state.revokeFail = true;
        tab.openRevoke(tab.clients[1]);
        wait(0);
        tab.revokeDialog.confirmButton.activate();
        finish(tab, "revoke");
        compare(tab.revokeError, "Revoke refused");
        verify(tab.revokeDialog.opened);
        state.revokeFail = false;
        tab.revokeDialog.confirmButton.activate();
        finish(tab, "revoke");
        verify(lastCall(api, "POST", "/api/admin/oauth/clients/secret-1/revoke") !== null);
        compare(tab.noticeText, "Client revoked.");
        verify(tab.revokeDialog.opened === false);
    }

    function test_oauth_clients_read_only_admin_and_tab_query_sync() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const state = { clients: baseClients(), loadFail: false, createFail: false,
            rotateFail: false, keysFail: false, revokeFail: false };
        api.handler = oauthHandler(state);
        const adminAuth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        adminAuth.isSuperAdmin = false;
        adminAuth.roles = ["ROLE_ADMIN"];
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
        router.query = { tab: "oauth-clients" };
        const page = createPage(api, adminAuth, router);
        compare(page.currentTab, "oauth-clients");
        const tab = page.contentLoader.item;
        verify(tab !== null);
        tryCompare(tab, "loading", false);
        compare(tab.clients.length, 4);
        verify(tab.createClientButton.visible === false);
        const rotateButton = findChild(tab, "oauthRotateButton-secret-1");
        if (rotateButton !== null) verify(rotateButton.visible === false);
        const revokeButton = findChild(tab, "oauthRevokeButton-secret-1");
        if (revokeButton !== null) verify(revokeButton.visible === false);

        state.loadFail = true;
        tab.reload();
        tryCompare(tab, "errorText", "Clients unavailable");
        state.loadFail = false;
        tab.reload();
        tryCompare(tab, "errorText", "");

        page.selectTab("login-blocks");
        compare(router.lastReplacement, "/admin/security?tab=login-blocks");
        page.selectTab("matching");
        compare(page.currentTab, "login-blocks");
    }
}
