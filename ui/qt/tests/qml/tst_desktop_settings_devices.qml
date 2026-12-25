import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopSettingsDevices"
    when: windowShown
    width: 1440
    height: 900

    Component {
        id: fakeApiComponent
        QtObject {
            id: api
            property var calls: []
            property var routes: ({})
            property int nextId: 1
            function record(method, path, body, query) {
                const entry = {
                    method: method,
                    path: path,
                    body: body ? JSON.parse(JSON.stringify(body)) : null,
                    query: query ? JSON.parse(JSON.stringify(query)) : null
                }
                const list = api.calls.slice()
                list.push(entry)
                api.calls = list
            }
            function dispatch(method, path, body, query, callback) {
                api.record(method, path, body, query)
                const handler = api.routes[method + " " + path]
                let response
                if (typeof handler === "function") response = handler(body || {}, query || {})
                else if (handler !== undefined) response = handler
                else response = { ok: false, status: 404, data: null, error: "Unexpected request " + method + " " + path, errorCode: "not_found", errorReason: "", retryAfterSeconds: 0, networkError: 0 }
                response = JSON.parse(JSON.stringify(response))
                const id = api.nextId++
                if (callback && typeof callback === "function") callback(response)
                api.responseReady(id, response)
                return id
            }
            function get(path, callback) { return api.dispatch("GET", path, {}, {}, callback) }
            function getWithQuery(path, query, callback) { return api.dispatch("GET", path, {}, query || {}, callback) }
            function post(path, body, callback) { return api.dispatch("POST", path, body || {}, {}, callback) }
            function postWithQuery(path, body, query, callback) { return api.dispatch("POST", path, body || {}, query || {}, callback) }
            function put(path, body, callback) { return api.dispatch("PUT", path, body || {}, {}, callback) }
            function putWithQuery(path, body, query, callback) { return api.dispatch("PUT", path, body || {}, query || {}, callback) }
            function patch(path, body, callback) { return api.dispatch("PATCH", path, body || {}, {}, callback) }
            function patchWithQuery(path, body, query, callback) { return api.dispatch("PATCH", path, body || {}, query || {}, callback) }
            function remove(path, body, callback) { return api.dispatch("DELETE", path, body || {}, {}, callback) }
            function del(path, body, callback) { return api.dispatch("DELETE", path, body || {}, {}, callback) }
            function request(method, path, body, query, callback) { return api.dispatch(String(method).toUpperCase(), path, body || {}, query || {}, callback) }
            signal responseReady(int id, var response)
        }
    }

    Component {
        id: fakeAuthComponent
        QtObject {
            property bool authenticated: true
            property string publicId: "member-1"
            property string name: "Member"
            property string email: "member@baander.app"
            property bool guest: false
            property bool hasPassword: true
            property string emailVerifiedAt: "2026-10-01T09:00:00+00:00"
            property string pendingEmail: ""
            property bool totpEnabled: false
            signal profileChanged()
            function refreshProfile() { profileChanged() }
            function logout() {}
        }
    }

    Component {
        id: fakeControllerComponent
        QtObject {
            property QtObject musicEngine: QtObject {
                function refreshPreferences() {}
            }
        }
    }

    Component { id: clientComponent; ScriptedClient {} }

    Component {
        id: pageComponent
        SettingsPage { anchors.fill: parent }
    }

    function ok(data, status) {
        return { ok: true, status: status || 200, data: data, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: 0 }
    }

    function fail(status, error) {
        return { ok: false, status: status, data: null, error: error, errorCode: "error", errorReason: "", retryAfterSeconds: 0, networkError: 0 }
    }

    function createPage(routes) {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem)
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem)
        api.routes = routes
        const client = createTemporaryObject(clientComponent, testCase, { server: api })
        tryCompare(client, "current", true)
        const page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem, {
            client: client, auth: auth, controller: controller
        })
        const fixture = { page: page, api: api, client: client, auth: auth, controller: controller }
        settle(fixture)
        return fixture
    }

    /** Waits until the page asks its server nothing more. */
    function settle(f) {
        let asked = -1
        let since = 0
        tryVerify(() => {
            if (asked !== f.api.calls.length) since = Date.now()
            asked = f.api.calls.length
            return Date.now() - since >= 50
        })
    }

    function callsFor(api, method, path) {
        const result = []
        for (let i = 0; i < api.calls.length; ++i) {
            const call = api.calls[i]
            if (call.method === method && call.path === path) result.push(call)
        }
        return result
    }

    function baseRoutes(extra) {
        const routes = {
            "GET /api/user/settings": ok({ data: [] }),
            "GET /api/user/theme-mood/": ok({ mood: "dark" }),
            "GET /api/user/accent-color/": ok({ data: { color: "violet" } }),
            "GET /api/user/audio-preferences/": ok({ payload: {}, version: 0 }, 204),
            "GET /api/user/player-preferences/": ok({ payload: {}, version: 0 }, 204),
            "GET /api/user/layout-preferences/": ok({ payload: {}, version: 0 }, 204),
            "GET /api/user/sidebar-config/music": fail(404, "Not found")
        }
        for (const key in (extra || {})) routes[key] = extra[key]
        return routes
    }

    function test_registered_devices_rename_and_forget() {
        let devices = [
            { publicId: "dev-1", deviceId: "token-1", name: "Living Room", lastUsedAt: "2026-12-18T10:00:00+00:00" },
            { publicId: "dev-2", deviceId: "token-2", name: "Kitchen", lastUsedAt: null }
        ]
        const routes = baseRoutes({
            "GET /api/devices": function() { return ok({ data: devices }) },
            "PUT /api/devices/dev-1": function(body) {
                devices = devices.map(d => d.publicId === "dev-1" ? Object.assign({}, d, { name: body.name }) : d)
                return ok({ data: { message: "Device renamed." } })
            },
            "DELETE /api/devices/dev-2": function() {
                devices = devices.filter(d => d.publicId !== "dev-2")
                return ok({ data: { message: "Device forgotten." } })
            },
            "GET /api/user/signed-in-devices": ok({ data: [] }),
            "GET /api/user/app-keys": ok({ data: [] }),
            "GET /api/oauth/clients/": ok({ data: [] })
        })
        const f = createPage(routes)
        const section = f.page.devicesSection
        compare(section.devices.length, 2)
        compare(section.devicesRepeater.count, 2)
        verify(section.emptyDevicesLabel.visible === false)

        // Rename through the dialog.
        section.requestRename(section.devices[0])
        settle(f)
        verify(section.renameDialog.visible)
        section.renameField.text = "Cinema"
        section.renameSaveButton.activate()
        settle(f)
        const renames = callsFor(f.api, "PUT", "/api/devices/dev-1")
        compare(renames.length, 1)
        compare(renames[0].body.name, "Cinema")
        compare(section.devices[0].name, "Cinema")
        verify(!section.renameDialog.visible)

        // Forget through the confirmation dialog.
        section.requestForget(section.devices[1])
        settle(f)
        verify(section.forgetDialog.visible)
        section.forgetConfirmButton.activate()
        settle(f)
        compare(callsFor(f.api, "DELETE", "/api/devices/dev-2").length, 1)
        compare(section.devices.length, 1)
        verify(!section.forgetDialog.visible)
    }

    function deviceRoutes(server) {
        return baseRoutes({
            "GET /api/devices": () => ok({ data: server.devices }),
            "PUT /api/devices/dev-1": body => {
                server.devices = server.devices.map(d => d.publicId === "dev-1" ? Object.assign({}, d, { name: body.name }) : d)
                return ok({ data: { message: "Device renamed." } })
            },
            "GET /api/user/signed-in-devices": ok({ data: [] }),
            "GET /api/oauth/clients/": ok({ data: [] })
        })
    }

    function test_a_rename_that_meets_another_name_asks_which_to_keep() {
        const server = { devices: [{ publicId: "dev-1", name: "Living Room", lastUsedAt: null }] }
        const f = createPage(deviceRoutes(server))
        const section = f.page.devicesSection
        const rename = name => {
            server.devices = server.devices.map(d => Object.assign({}, d, { name: name }))
            f.client.change(["devices"])
            tryVerify(() => section.devices[0].name === name)
        }

        // An untouched form follows the server.
        section.requestRename(section.devices[0])
        rename("Den")
        compare(section.renameField.text, "Den")
        verify(!section.renameConflict.visible)

        section.renameField.text = "Cinema"
        server.devices = [{ publicId: "dev-1", name: "Lounge", lastUsedAt: null }]
        f.client.change(["devices"])
        tryVerify(() => section.renameConflict.visible)
        compare(section.renameField.text, "Cinema")
        verify(!section.renameSaveButton.enabled)
        // The dialog grows with the question, however short the section behind it is.
        const scroll = section.renameDialog.contentItem
        tryVerify(() => scroll.contentHeight > 0 && scroll.contentHeight - scroll.height < 1)
        section.renameUseServerButton.activate()
        compare(section.renameField.text, "Lounge")
        verify(!section.renameConflict.visible)

        section.renameField.text = "Cinema"
        server.devices = [{ publicId: "dev-1", name: "Attic", lastUsedAt: null }]
        f.client.change(["devices"])
        tryVerify(() => section.renameConflict.visible)
        section.renameKeepButton.activate()
        verify(!section.renameConflict.visible)
        compare(section.renameField.text, "Cinema")
        section.renameSaveButton.activate()
        tryCompare(section.renameDialog, "visible", false)
        compare(server.devices[0].name, "Cinema")
    }

    function test_a_rename_of_a_removed_device_keeps_the_typed_name() {
        const server = { devices: [{ publicId: "dev-1", name: "Living Room", lastUsedAt: null }] }
        const f = createPage(deviceRoutes(server))
        const section = f.page.devicesSection
        section.requestRename(section.devices[0])
        section.renameField.text = "Cinema"
        server.devices = []
        f.client.change(["devices"])
        tryVerify(() => section.renameGoneNote.visible)
        compare(section.renameField.text, "Cinema")
        verify(!section.renameSaveButton.enabled)
        verify(!section.renameConflict.visible)
    }

    function test_a_companion_code_shows_once_and_unpairing_asks_first() {
        let companions = [
            { id: "c-1", name: "Basement", device_id: "d-1", created_at: "2026-12-01T09:00:00+00:00", last_seen_at: null },
            { id: "c-2", name: "Attic", device_id: "d-2", created_at: "2026-12-01T09:00:00+00:00", last_seen_at: "2026-12-20T09:00:00+00:00" }
        ]
        let refuse = true
        const f = createPage(baseRoutes({
            "GET /api/devices": ok({ data: [] }),
            "GET /api/user/signed-in-devices": ok({ data: [] }),
            "GET /api/oauth/clients/": ok({ data: [] }),
            "GET /api/companions": () => ok({ data: companions }),
            "POST /api/companions/pairing-codes": ok({ data: { code: "482913", expiresAt: "2026-12-22T12:00:00+00:00" } }),
            "DELETE /api/companions/c-1": () => {
                if (refuse) return fail(503, "Not now.")
                companions = companions.filter(entry => entry.id !== "c-1")
                return ok(null, 204)
            }
        }))
        const section = f.page.companionsSection
        compare(section.rows.count, 2)
        compare(findChild(section, "settingsCompanionState-c-1").text, "Not connected yet")
        compare(findChild(section, "settingsCompanionState-c-2").text, "Connected recently")

        verify(!section.codeLabel.visible)
        section.createCodeButton.activate()
        tryCompare(section.codeLabel, "visible", true)
        compare(section.codeLabel.text, "482913")
        section.closeCodeButton.activate()
        verify(!section.codeLabel.visible)
        compare(section.pairingCode, "")
        compare(callsFor(f.api, "POST", "/api/companions/pairing-codes").length, 1)

        findChild(section, "settingsUnpairCompanion-c-1").activate()
        tryCompare(section.unpairDialog, "opened", true)
        verify(section.unpairDialog.message.indexOf("Basement") >= 0)
        section.unpairDialog.reject()
        compare(callsFor(f.api, "DELETE", "/api/companions/c-1").length, 0)

        findChild(section, "settingsUnpairCompanion-c-1").activate()
        tryCompare(section.unpairDialog, "opened", true)
        section.unpairDialog.confirmButton.activate()
        tryCompare(section.errorLabel, "visible", true)
        compare(section.rows.count, 2)

        refuse = false
        findChild(section, "settingsUnpairCompanion-c-1").activate()
        tryCompare(section.unpairDialog, "opened", true)
        section.unpairDialog.confirmButton.activate()
        tryCompare(section.rows, "count", 1)
        verify(!section.errorLabel.visible)
    }

    function test_signed_in_devices_revoke() {
        let signedIn = [
            { chainId: "chain-1", clientName: "Bånder Web", deviceName: "Firefox on Linux", lastUsedAt: "2026-12-19T09:00:00+00:00" },
            { chainId: "chain-2", clientName: "Android TV", deviceName: "Living Room TV", lastUsedAt: null }
        ]
        const routes = baseRoutes({
            "GET /api/devices": ok({ data: [] }),
            "GET /api/user/signed-in-devices": function() { return ok({ data: signedIn }) },
            "DELETE /api/user/signed-in-devices/chain-1": function() {
                signedIn = signedIn.filter(d => d.chainId !== "chain-1")
                return ok({ data: { message: "Signed-in device revoked." } })
            },
            "GET /api/oauth/clients/": ok({ data: [] })
        })
        const f = createPage(routes)
        const section = f.page.devicesSection
        compare(section.signedInDevices.length, 2)
        compare(section.signedInRepeater.count, 2)

        section.requestRevoke(section.signedInDevices[0])
        settle(f)
        verify(section.revokeDialog.visible)
        section.revokeConfirmButton.activate()
        settle(f)
        compare(callsFor(f.api, "DELETE", "/api/user/signed-in-devices/chain-1").length, 1)
        compare(section.signedInDevices.length, 1)
        compare(section.signedInDevices[0].chainId, "chain-2")
        verify(!section.revokeDialog.visible)
    }

    function test_connections_create_and_revoke_personal_access_clients() {
        let clients = [
            { publicId: "client-1", name: "Phone CLI", redirect: "[]", personalAccessClient: true, confidential: false, createdAt: "2026-12-01T09:00:00+00:00" }
        ]
        const routes = baseRoutes({
            "GET /api/devices": ok({ data: [] }),
            "GET /api/user/signed-in-devices": ok({ data: [] }),
            "GET /api/oauth/clients/": function() { return ok({ data: clients }) },
            "POST /api/oauth/clients/": function(body) {
                const client = {
                    publicId: "client-" + (clients.length + 1),
                    name: body.name,
                    redirect: "[]",
                    personalAccessClient: true,
                    confidential: false,
                    createdAt: "2026-12-19T10:00:00+00:00"
                }
                clients = clients.concat([client])
                return ok({ data: client }, 201)
            },
            "DELETE /api/oauth/clients/client-1": function() {
                clients = clients.filter(c => c.publicId !== "client-1")
                return ok({ data: { message: "Client revoked." } })
            }
        })
        const f = createPage(routes)
        const section = f.page.connectionsSection
        compare(section.clients.length, 1)
        compare(section.clientsRepeater.count, 1)

        section.nameField.text = "New CLI"
        section.createButton.activate()
        settle(f)
        const posts = callsFor(f.api, "POST", "/api/oauth/clients/")
        compare(posts.length, 1)
        compare(posts[0].body.name, "New CLI")
        compare(section.clients.length, 2)
        compare(section.nameField.text, "")
        verify(section.createdNotice.length > 0)

        section.requestRevoke(section.clients[0])
        settle(f)
        verify(section.revokeDialog.visible)
        section.revokeConfirmButton.activate()
        settle(f)
        compare(callsFor(f.api, "DELETE", "/api/oauth/clients/client-1").length, 1)
        compare(section.clients.length, 1)
        verify(!section.revokeDialog.visible)
    }

    function test_lists_of_devices_and_connections_follow_the_server() {
        const server = {
            signedIn: [{ publicId: "s-1", deviceName: "Laptop", clientName: "Web", lastUsedAt: null }],
            clients: [{ publicId: "c-1", name: "Script", createdAt: null }]
        }
        let refuse = false
        const f = createPage(baseRoutes({
            "GET /api/devices": ok({ data: [] }),
            "GET /api/user/signed-in-devices": () => refuse ? fail(503, "Not now.") : ok({ data: server.signedIn }),
            "GET /api/oauth/clients/": () => ok({ data: server.clients })
        }))
        const devices = f.page.devicesSection
        const connections = f.page.connectionsSection
        compare(devices.signedInDevices.length, 1)
        compare(connections.clients.length, 1)

        server.signedIn = []
        f.client.change(["devices"])
        tryVerify(() => devices.signedInDevices.length === 0)

        connections.nameField.text = "Half typed"
        server.clients = [{ publicId: "c-1", name: "Script", createdAt: null }, { publicId: "c-2", name: "Phone", createdAt: null }]
        f.client.change(["account"])
        tryVerify(() => connections.clients.length === 2)
        compare(connections.nameField.text, "Half typed")

        // A failed live read keeps the list and shows no error.
        refuse = true
        server.signedIn = [{ publicId: "s-2", deviceName: "Phone", clientName: "Web", lastUsedAt: null }]
        const reads = () => callsFor(f.api, "GET", "/api/user/signed-in-devices").length
        const before = reads()
        f.client.change(["devices"])
        tryVerify(() => reads() > before)
        settle(f)
        compare(devices.signedInDevices.length, 0)
        compare(devices.signedInError, "")
    }

    function test_device_and_connection_load_errors_retry() {
        let failDevices = true
        let failClients = true
        const routes = baseRoutes({
            "GET /api/devices": function() { return failDevices ? fail(500, "Devices unavailable") : ok({ data: [] }) },
            "GET /api/user/signed-in-devices": function() { return failDevices ? fail(503, "Signed-in devices unavailable") : ok({ data: [] }) },
            "GET /api/oauth/clients/": function() { return failClients ? fail(500, "Connections unavailable") : ok({ data: [] }) }
        })
        const f = createPage(routes)
        const page = f.page
        compare(page.devicesSection.devicesError.length > 0, true)
        compare(page.devicesSection.signedInError.length > 0, true)
        compare(page.connectionsSection.errorMessage.length > 0, true)
        failDevices = false
        failClients = false
        page.devicesSection.devicesRetryButton.activate()
        page.devicesSection.signedInRetryButton.activate()
        page.connectionsSection.retryButton.activate()
        settle(f)
        compare(page.devicesSection.devicesError, "")
        compare(page.devicesSection.signedInError, "")
        compare(page.connectionsSection.errorMessage, "")
    }
}
