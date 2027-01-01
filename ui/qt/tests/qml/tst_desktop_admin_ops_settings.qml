import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopAdminOpsSettings"
    when: windowShown
    width: 1280
    height: 900

    Component {
        id: fakeApiComponent
        QtObject {
            property var requests: []
            property var responder: null

            function request(method, path, body, query, callback) {
                const verb = String(method).toUpperCase()
                const list = requests.slice()
                list.push({ method: verb, path: String(path), body: body || ({}), query: query || ({}) })
                requests = list
                let response = null
                if (responder) response = responder(verb, String(path), body || ({}), query || ({}))
                if (!response) response = testCase.ok({ data: null })
                Qt.callLater(function() {
                    if (typeof callback === "function") callback(response)
                })
                return list.length
            }

            function calls(method, path) {
                return requests.filter(function(request) {
                    return request.method === String(method).toUpperCase() && request.path === path
                })
            }
        }
    }

    Component {
        id: superAuthComponent
        QtObject {
            property bool isAdmin: true
            property bool isSuperAdmin: true
        }
    }

    Component {
        id: adminAuthComponent
        QtObject {
            property bool isAdmin: true
            property bool isSuperAdmin: false
        }
    }

    Component { id: settingsComponent; AdminSettingsPage {} }

    Component { id: clientComponent; ScriptedClient {} }

    /** A client of the server `api` that hears of changes, so a page reads its data once. */
    function clientOf(api) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api })
        tryCompare(client, "current", true)
        return client
    }

    function ok(data) {
        return { ok: true, status: 200, data: data, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: false }
    }

    function fail(status, message) {
        return { ok: false, status: status, data: null, error: message, errorCode: "error", errorReason: "", retryAfterSeconds: 0, networkError: false }
    }

    function definitions() {
        return [
            { key: "site.name", type: "string", scope: "system", label: "Site name", description: "Public site name.", group: "General",
                default: "Bänder", options: [], min: null, max: null, editRole: "ROLE_SUPER_ADMIN", userVisible: false, enforced: true, fallbackKey: null },
            { key: "feature.enabled", type: "boolean", scope: "system", label: "Feature enabled", description: "Enable the feature.", group: "General",
                default: false, options: [], min: null, max: null, editRole: "ROLE_SUPER_ADMIN", userVisible: false, enforced: true, fallbackKey: null },
            { key: "theme.mode", type: "enum", scope: "system", label: "Theme mode", description: "Default theme.", group: "General",
                default: "auto", options: [{ value: "auto", label: "Auto" }, { value: "dark", label: "Dark" }], min: null, max: null,
                editRole: "ROLE_SUPER_ADMIN", userVisible: false, enforced: true, fallbackKey: null },
            { key: "library.scanInterval", type: "integer", scope: "system", label: "Scan interval", description: "Minutes between scans.", group: "Library",
                default: 30, options: [], min: 5, max: 1440, editRole: "ROLE_SUPER_ADMIN", userVisible: false, enforced: false, fallbackKey: null },
            { key: "user.language", type: "string", scope: "user", label: "User language", description: "User setting.", group: "User",
                default: "en", options: [], min: null, max: null, editRole: "ROLE_USER", userVisible: false, enforced: true, fallbackKey: null }
        ]
    }

    function settings(overrides) {
        const base = [
            { key: "site.name", value: "Bänder", storedValue: "Bänder", isExplicit: false, storedValueValid: true },
            { key: "feature.enabled", value: false, storedValue: null, isExplicit: false, storedValueValid: true },
            { key: "theme.mode", value: "auto", storedValue: null, isExplicit: false, storedValueValid: true },
            { key: "library.scanInterval", value: 60, storedValue: 60, isExplicit: true, storedValueValid: true }
        ]
        if (!overrides) return base
        return base.map(function(item) {
            return overrides[item.key] ? Object.assign({}, item, overrides[item.key]) : item
        })
    }

    function settingsResponder(state) {
        return function(method, path, body, query) {
            if (method === "GET" && path === "/api/admin/settings/definitions") return testCase.ok({ data: testCase.definitions() })
            if (method === "GET" && path === "/api/admin/settings") return testCase.ok({ data: state.settings })
            if (method === "PATCH" && path === "/api/admin/settings") {
                if (state.failPatch) return testCase.fail(422, "Invalid setting value")
                const patch = body.settings || ({})
                const keys = Object.keys(patch)
                for (let i = 0; i < keys.length; ++i) {
                    const key = keys[i]
                    if (key === "library.scanInterval" && (typeof patch[key] !== "number" || patch[key] < 5 || patch[key] > 1440))
                        return testCase.fail(422, "Scan interval must be between 5 and 1440")
                    state.settings = state.settings.map(function(item) {
                        return item.key === key
                            ? Object.assign({}, item, { value: patch[key], storedValue: patch[key], isExplicit: true, storedValueValid: true })
                            : item
                    })
                }
                return testCase.ok({ data: state.settings })
            }
            if (method === "DELETE" && path.indexOf("/api/admin/settings/") === 0) {
                const key = decodeURIComponent(path.slice("/api/admin/settings/".length))
                const definition = testCase.definitions().filter(function(item) { return item.key === key })[0]
                if (!definition) return testCase.fail(404, "Setting not found")
                const reset = { key: key, value: definition.default, storedValue: null, isExplicit: false, storedValueValid: true }
                state.settings = state.settings.map(function(item) { return item.key === key ? reset : item })
                return testCase.ok({ data: reset })
            }
            if (method === "GET" && path === "/api/debug/config-check")
                return testCase.ok({ data: { results: [
                    { component: "env.app", status: "healthy", responseTimeMs: 2, details: { severity: "ok", message: "Environment loaded" } },
                    { component: "env.secret", status: "unhealthy", responseTimeMs: 2, details: { severity: "error", message: "Missing secret", suggestion: "Set APP_SECRET" } },
                    { component: "database", status: "not_available", responseTimeMs: 4, details: { severity: "warning", message: "Slow connection" } }
                ], summary: { errors: 1, warnings: 1, passed: 1 } } })
            return testCase.ok({ data: null })
        }
    }

    function test_general_settings_admin_read_only_and_super_admin_editing() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        const state = { settings: settings(null), failPatch: false }
        api.responder = settingsResponder(state)

        const adminAuth = createTemporaryObject(adminAuthComponent, testCase.Window.window.contentItem)
        const adminPage = createTemporaryObject(settingsComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: adminAuth })
        tryVerify(function() { return adminPage.tabLoader.item !== null && adminPage.tabLoader.item.objectName === "adminSettingsGeneralTab" })
        const adminTab = adminPage.tabLoader.item
        tryVerify(function() { return !adminTab.loading && adminTab.groups.length === 2 })
        compare(adminPage.tabModel.length, 1)
        verify(findChild(adminTab, "settingsGeneralSuperNote").visible)
        compare(findChild(adminTab, "settingInput-site.name").enabled, false)
        compare(findChild(adminTab, "settingSwitch-feature.enabled").enabled, false)
        compare(findChild(adminTab, "settingReset-library.scanInterval").visible, false)
        // User-scoped definitions are filtered out.
        verify(adminTab.groups.every(function(group) { return group.definitions.every(function(d) { return d.scope === "system" }) }))
        verify(adminTab.groups[0].title === "General" && adminTab.groups[1].title === "Library")

        const superAuth = createTemporaryObject(superAuthComponent, testCase.Window.window.contentItem)
        const page = createTemporaryObject(settingsComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: superAuth })
        compare(page.routeName, "admin.settings")
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminSettingsGeneralTab" })
        const tab = page.tabLoader.item
        tryVerify(function() { return !tab.loading && tab.groups.length === 2 })
        verify(!findChild(tab, "settingsGeneralSuperNote").visible)
        compare(api.calls("GET", "/api/admin/settings/definitions").length, 2)
        compare(api.calls("GET", "/api/admin/settings").length, 2)

        // Boolean toggle saves.
        findChild(tab, "settingSwitch-feature.enabled").toggle()
        tryVerify(function() { return api.calls("PATCH", "/api/admin/settings").length === 1 })
        compare(api.calls("PATCH", "/api/admin/settings")[0].body.settings["feature.enabled"], true)
        tryVerify(function() { return findChild(tab, "settingStatus-feature.enabled").visible })

        // Integer validation and clamped server refusal are visible.
        const intervalInput = findChild(tab, "settingInput-library.scanInterval")
        intervalInput.text = "abc"
        findChild(tab, "settingSave-library.scanInterval").activate()
        wait(0)
        compare(findChild(tab, "settingError-library.scanInterval").text, "Enter a whole number.")
        verify(findChild(tab, "settingError-library.scanInterval").visible)
        compare(api.calls("PATCH", "/api/admin/settings").length, 1)

        intervalInput.text = "1"
        findChild(tab, "settingSave-library.scanInterval").activate()
        wait(0)
        verify(findChild(tab, "settingError-library.scanInterval").text.indexOf("at least 5") >= 0)
        compare(api.calls("PATCH", "/api/admin/settings").length, 1)

        intervalInput.text = "120"
        findChild(tab, "settingSave-library.scanInterval").activate()
        tryVerify(function() { return api.calls("PATCH", "/api/admin/settings").length === 2 })
        compare(api.calls("PATCH", "/api/admin/settings")[1].body.settings["library.scanInterval"], 120)
        tryVerify(function() { return findChild(tab, "settingStatus-library.scanInterval").visible })

        // Server refusal message is visible.
        state.failPatch = true
        findChild(tab, "settingInput-site.name").text = "New name"
        findChild(tab, "settingSave-site.name").activate()
        tryVerify(function() { return findChild(tab, "settingError-site.name").visible })
        verify(findChild(tab, "settingError-site.name").text.indexOf("Invalid setting value") >= 0)
        state.failPatch = false

        // Reset deletes the explicit value.
        findChild(tab, "settingReset-library.scanInterval").activate()
        tryVerify(function() { return api.calls("DELETE", "/api/admin/settings/library.scanInterval").length === 1 })
        tryVerify(function() { return findChild(tab, "settingReset-library.scanInterval").enabled === false
            && intervalInput.text === "30" })
        compare(intervalInput.text, "30")

        // Enum selection saves the option value.
        const enumCombo = findChild(tab, "settingEnum-theme.mode")
        enumCombo.selectIndex(1)
        tryVerify(function() { return api.calls("PATCH", "/api/admin/settings").length === 4 })
        compare(api.calls("PATCH", "/api/admin/settings")[3].body.settings["theme.mode"], "dark")
        tryVerify(function() { return findChild(tab, "settingStatus-theme.mode").visible })

        // Config-health tab is super-admin only and renders grouped checks.
        compare(page.tabModel.length, 2)
        page.tabs.select("config-health")
        tryVerify(function() { return page.tabLoader.item !== null && page.tabLoader.item.objectName === "adminSettingsConfigHealthTab" })
        const config = page.tabLoader.item
        tryVerify(function() { return !config.loading && config.results.length === 3 })
        compare(api.calls("GET", "/api/debug/config-check").length, 1)
        compare(config.categories.length, 2)
        compare(config.categories[0].title, "Environment Variables")
        compare(config.categories[1].title, "Framework Config")
        compare(config.categories[0].results[1].outcome, "FAIL")
        compare(config.categories[1].results[0].outcome, "WARN")
        waitForRendering(config)
        const result = findChild(config, "configHealthResult")
        const content = result.children[0]
        fuzzyCompare(result.height - content.y - content.height, content.y, 0.01)

        findChild(config, "configHealthRerun").activate()
        tryVerify(function() { return api.calls("GET", "/api/debug/config-check").length === 2 && !config.loading })

        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/debug/config-check") return testCase.fail(500, "Check failed")
            return settingsResponder(state)(method, path, body, query)
        }
        findChild(config, "configHealthRerun").activate()
        tryVerify(function() { return config.loadError.indexOf("Check failed") >= 0 })
        verify(findChild(config, "configHealthError").visible)
    }
}
