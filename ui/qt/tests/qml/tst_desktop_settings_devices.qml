import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Screens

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
            property var roles: ["ROLE_USER"]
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
        const page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem, {
            api: api, auth: auth, controller: controller
        })
        wait(0)
        return { page: page, api: api, auth: auth, controller: controller }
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
            "GET /api/oauth/clients/": ok({ data: [] })
        })
        const f = createPage(routes)
        const section = f.page.devicesSection
        compare(section.devices.length, 2)
        compare(section.devicesRepeater.count, 2)
        verify(section.emptyDevicesLabel.visible === false)

        // Rename through the dialog.
        section.requestRename(section.devices[0])
        wait(0)
        verify(section.renameDialog.visible)
        section.renameField.text = "Cinema"
        section.renameSaveButton.activate()
        wait(0)
        const renames = callsFor(f.api, "PUT", "/api/devices/dev-1")
        compare(renames.length, 1)
        compare(renames[0].body.name, "Cinema")
        compare(section.devices[0].name, "Cinema")
        verify(!section.renameDialog.visible)

        // Forget through the confirmation dialog.
        section.requestForget(section.devices[1])
        wait(0)
        verify(section.forgetDialog.visible)
        section.forgetConfirmButton.activate()
        wait(0)
        compare(callsFor(f.api, "DELETE", "/api/devices/dev-2").length, 1)
        compare(section.devices.length, 1)
        verify(!section.forgetDialog.visible)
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
        wait(0)
        verify(section.revokeDialog.visible)
        section.revokeConfirmButton.activate()
        wait(0)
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
        wait(0)
        const posts = callsFor(f.api, "POST", "/api/oauth/clients/")
        compare(posts.length, 1)
        compare(posts[0].body.name, "New CLI")
        compare(section.clients.length, 2)
        compare(section.nameField.text, "")
        verify(section.createdNotice.length > 0)

        section.requestRevoke(section.clients[0])
        wait(0)
        verify(section.revokeDialog.visible)
        section.revokeConfirmButton.activate()
        wait(0)
        compare(callsFor(f.api, "DELETE", "/api/oauth/clients/client-1").length, 1)
        compare(section.clients.length, 1)
        verify(!section.revokeDialog.visible)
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
        wait(0)
        compare(page.devicesSection.devicesError, "")
        compare(page.devicesSection.signedInError, "")
        compare(page.connectionsSection.errorMessage, "")
    }
}
