import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopSettingsSidebar"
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

    Component {
        id: fakeRouterComponent
        QtObject {
            id: router
            property string path: "/music"
            property string route: "/music"
            property string query: ""
            property string mediaMode: "music"
            function navigate(target) { path = target; route = target }
            function replace(target) { path = target; route = target }
            function switchMedia(media) { mediaMode = media; path = "/" + media; route = path }
            function searchPath(text, media) { return "/search?q=" + encodeURIComponent(text) + "&scope=" + media }
        }
    }

    Component {
        id: sidebarComponent
        DesktopSidebar {
            width: 224
            height: 700
        }
    }

    function ok(data, status) {
        return { ok: true, status: status || 200, data: data, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: 0 }
    }

    function fail(status, error) {
        return { ok: false, status: status, data: null, error: error, errorCode: "error", errorReason: "", retryAfterSeconds: 0, networkError: 0 }
    }

    function setting(key, value, choice) {
        return {
            key: key, choice: choice === undefined ? null : choice, value: value,
            resetValue: value, source: choice === null || choice === undefined ? "default" : "user",
            editable: true, definition: { key: key, label: key, description: "Preference", options: [] }
        }
    }

    function baseRoutes(extra) {
        const routes = {
            "GET /api/user/settings": ok({ data: [
                setting("video.auto_skip_intro", false, null),
                setting("video.autoplay_next_episode", true, null),
                setting("video.subtitle_language", "source", null),
                setting("video.subtitle_forced_only", false, null),
                setting("party.count_in_history", true, null),
                setting("language", "en", null)
            ] }),
            "GET /api/user/theme-mood/": ok({ mood: "dark" }),
            "GET /api/user/accent-color/": ok({ data: { color: "violet" } }),
            "GET /api/user/audio-preferences/": ok({ payload: {}, version: 0 }, 204),
            "GET /api/user/player-preferences/": ok({ payload: {}, version: 0 }, 204),
            "GET /api/devices": ok({ data: [] }),
            "GET /api/user/signed-in-devices": ok({ data: [] }),
            "GET /api/oauth/clients/": ok({ data: [] }),
            "GET /api/user/sidebar-config/music": fail(404, "Not found")
        }
        for (const key in (extra || {})) routes[key] = extra[key]
        return routes
    }

    function callsFor(api, method, path) {
        const result = []
        for (let i = 0; i < api.calls.length; ++i) {
            const call = api.calls[i]
            if (call.method === method && call.path === path) result.push(call)
        }
        return result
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

    function createSidebar(routes) {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem)
        api.routes = routes
        const client = createTemporaryObject(clientComponent, testCase, { server: api })
        tryCompare(client, "current", true)
        const sidebar = createTemporaryObject(sidebarComponent, testCase.Window.window.contentItem, {
            client: client, router: router
        })
        const fixture = { sidebar: sidebar, api: api, client: client, router: router }
        settle(fixture)
        return fixture
    }

    function test_sidebar_editor_loads_edit_reorders_saves_and_resets() {
        let sections = [
            { id: "music-quick-jump", label: "Quick Jump", type: "navigation", items: [
                { id: "music-home", type: "page_link", label: "Home", icon: "home", config: { route: "/music" } },
                { id: "music-browse", type: "page_link", label: "Browse", icon: "browse", config: { route: "/music/browse" } }
            ] }
        ]
        let savedSections = null
        const routes = baseRoutes({
            "GET /api/user/sidebar-config/music": function() { return ok({ data: { mediaType: "music", sections: sections } }) },
            "PUT /api/user/sidebar-config/music": function(body) {
                savedSections = body.sections
                sections = body.sections
                return ok({ data: { mediaType: "music", sections: sections } })
            }
        })
        const f = createPage(routes)
        const editor = f.page.sidebarSection
        compare(editor.currentMedia, "music")
        compare(editor.loading, false)
        compare(editor.sections.length, 1)
        compare(editor.sections[0].label, "Quick Jump")
        compare(callsFor(f.api, "GET", "/api/user/sidebar-config/music").length, 1)

        // Add an item, reorder it, and save.
        verify(editor.addItem("music-quick-jump", {
            type: "page_link", label: "Mixes", icon: "playlists", route: "/music/playlists"
        }))
        compare(editor.sections[0].items.length, 3)
        compare(editor.dirty, true)
        verify(editor.saveButton.enabled)
        editor.moveItem("music-quick-jump", 2, -1)
        compare(editor.sections[0].items[1].label, "Mixes")
        editor.saveButton.activate()
        settle(f)
        const puts = callsFor(f.api, "PUT", "/api/user/sidebar-config/music")
        compare(puts.length, 1)
        compare(puts[0].body.sections[0].items.length, 3)
        compare(puts[0].body.sections[0].items[1].label, "Mixes")
        compare(editor.dirty, false)
        verify(editor.statusLabel.text.indexOf("saved") >= 0 || editor.statusLabel.text.indexOf("Sidebar saved") >= 0)

        // Remove an item in the editor state.
        editor.removeItem("music-quick-jump", 0)
        compare(editor.sections[0].items.length, 2)
        compare(editor.dirty, true)
    }

    function test_sidebar_editor_form_add_item_and_media_switch_and_reset() {
        let sections = [
            { id: "music-library", label: "Library", type: "navigation", items: [
                { id: "music-albums", type: "page_link", label: "Albums", icon: "albums", config: { route: "/music/albums" } }
            ] }
        ]
        let moviesSections = [
            { id: "movies-library", label: "Movies", type: "navigation", items: [] }
        ]
        const routes = baseRoutes({
            "GET /api/user/sidebar-config/music": function() { return ok({ data: { mediaType: "music", sections: sections } }) },
            "GET /api/user/sidebar-config/movies": function() { return ok({ data: { mediaType: "movies", sections: moviesSections } }) },
            "DELETE /api/user/sidebar-config/music": function() { return ok(null, 204) }
        })
        const f = createPage(routes)
        const editor = f.page.sidebarSection
        editor.newLabelField.text = "Radio"
        editor.newIconCombo.selectIndex(0)
        editor.newTypeCombo.selectIndex(0)
        editor.newRouteField.text = "/music/radio"
        editor.addItemButton.activate()
        settle(f)
        compare(editor.sections[0].items.length, 2)
        compare(editor.sections[0].items[1].label, "Radio")
        compare(editor.sections[0].items[1].config.route, "/music/radio")

        editor.switchMedia("movies")
        tryCompare(editor, "loading", false)
        compare(editor.currentMedia, "movies")
        compare(callsFor(f.api, "GET", "/api/user/sidebar-config/movies").length, 1)
        compare(editor.sections[0].label, "Movies")
        compare(editor.sections[0].items.length, 0)

        editor.switchMedia("music")
        tryCompare(editor, "loading", false)
        compare(editor.currentMedia, "music")
        compare(editor.sections[0].items.length, 1)
        compare(callsFor(f.api, "GET", "/api/user/sidebar-config/music").length, 2)

        editor.resetToDefaults()
        settle(f)
        compare(callsFor(f.api, "DELETE", "/api/user/sidebar-config/music").length, 1)
        compare(editor.sections.map(section => section.label), ["Quick Jump", "Library", "Collections", "Discover", "Yours"])
        compare(editor.dirty, false)
    }

    function test_sidebar_editor_follows_the_server_until_it_is_edited() {
        const section = label => [{ id: "main", label: label, items: [
            { id: "home", type: "page_link", label: "Home", icon: "home", config: { route: "/music" } },
            { id: "albums", type: "page_link", label: "Albums", icon: "disc", config: { route: "/music/albums" } }
        ] }]
        let sections = section("Main")
        let duringRead = null
        const f = createPage(baseRoutes({
            "GET /api/user/sidebar-config/music": () => {
                const answer = ok({ data: { mediaType: "music", sections: sections } })
                if (duringRead) duringRead()
                return answer
            },
            "PUT /api/user/sidebar-config/music": body => {
                sections = body.sections
                return ok({ data: { mediaType: "music", sections: sections } })
            }
        }))
        const editor = f.page.sidebarSection
        const reads = () => callsFor(f.api, "GET", "/api/user/sidebar-config/music").length

        sections = section("Library")
        f.client.change(["preferences"])
        tryVerify(() => editor.sections[0].label === "Library")
        verify(!editor.dirty)
        verify(!editor.loading)

        // An answer from before an edit that was saved meanwhile is dropped.
        duringRead = () => {
            duringRead = null
            editor.removeItem("main", 1)
            editor.save()
        }
        f.client.change(["preferences"])
        tryVerify(() => editor.sections[0].items.length === 1)
        wait(300)
        compare(editor.sections[0].items.length, 1)
        editor.reload()
        tryCompare(editor, "loading", false)
        editor.addItem("main", { label: "Albums", route: "/music/albums" })
        editor.save()
        tryCompare(editor, "dirty", false)
        settle(f)

        editor.moveItem("main", 0, 1)
        const before = reads()
        sections = section("Again")
        f.client.change(["preferences"])
        tryCompare(editor.read, "newerHeld", true)
        wait(300)
        compare(reads(), before)
        compare(editor.sections[0].items[0].label, "Albums")
        compare(editor.sections[0].label, "Library")
    }

    function test_sidebar_editor_falls_back_to_web_defaults_on_404_and_403() {
        const routes = baseRoutes({
            "GET /api/user/sidebar-config/music": fail(404, "Not found"),
            "GET /api/user/sidebar-config/movies": fail(403, "Forbidden")
        })
        const f = createPage(routes)
        const editor = f.page.sidebarSection
        compare(editor.unavailable, true)
        compare(editor.errorMessage, "Sidebar access unavailable")
        compare(editor.sections.map(section => section.label), ["Quick Jump", "Library", "Collections", "Discover", "Yours"])
        verify(editor.saveButton.enabled === false)
        editor.switchMedia("movies")
        tryCompare(editor, "loading", false)
        compare(editor.unavailable, true)
        compare(editor.sections.length, 5)
        compare(editor.sections[0].label, "Quick Jump")
    }

    function test_a_guest_customizes_the_stored_sidebar() {
        const f = createPage(baseRoutes({ "GET /api/user/sidebar-config/music": ok({ data: { mediaType: "music", sections: [] } }) }))
        f.auth.guest = true
        const editor = f.page.sidebarSection
        compare(editor.sections[4].items.map(item => item.label), ["Party rooms", "Downloads"])
        const icons = editor.newIconCombo.options
        for (const section of editor.sections) {
            for (const item of section.items) verify(icons.includes(item.icon), "The editor cannot offer " + item.icon)
        }
    }

    function test_desktop_sidebar_loads_and_applies_saved_config_per_media_mode() {
        let musicSchema = {
            mediaType: "music",
            sections: [
                { id: "custom-music", label: "Custom", type: "navigation", items: [
                    { id: "mix", type: "page_link", label: "Mixes", icon: "playlists", config: { route: "/music/playlists" } }
                ] }
            ]
        }
        let podcastsSchema = {
            mediaType: "podcasts",
            sections: []
        }
        const routes = baseRoutes({
            "GET /api/user/sidebar-config/music": function() { return ok({ data: musicSchema }) },
            "GET /api/user/sidebar-config/movies": fail(404, "Not found"),
            "GET /api/user/sidebar-config/tv": fail(403, "Forbidden"),
            "GET /api/user/sidebar-config/podcasts": function() { return ok({ data: podcastsSchema }) }
        })
        const f = createSidebar(routes)
        const sidebar = f.sidebar
        compare(callsFor(f.api, "GET", "/api/user/sidebar-config/music").length, 1)
        compare(sidebar.sections.length, 1)
        compare(sidebar.sections[0].label, "Custom")
        compare(sidebar.sections[0].items[0].label, "Mixes")
        compare(sidebar.sectionsRepeater.count, 1)
        compare(sidebar.activeNavRoute, "")

        // Navigating to the saved route resolves the active nav item.
        f.router.navigate("/music/playlists")
        settle(f)
        compare(sidebar.activeNavRoute, "/music/playlists")

        // A 404 falls back to the default web movies schema.
        f.router.switchMedia("movies")
        settle(f)
        compare(callsFor(f.api, "GET", "/api/user/sidebar-config/movies").length, 1)
        compare(sidebar.configUnavailable, true)
        compare(sidebar.configError, "Sidebar access unavailable")
        compare(sidebar.sections.length, 5)
        compare(sidebar.sections[0].label, "Quick Jump")
        compare(sidebar.sections[1].items[0].label, "All Movies")

        // A 403 also falls back to defaults.
        f.router.switchMedia("tv")
        settle(f)
        compare(sidebar.configUnavailable, true)
        compare(sidebar.sections[0].items[0].label, "Home")
        compare(sidebar.activeNavRoute, "/tv")

        // An empty server schema keeps the web defaults too.
        f.router.switchMedia("podcasts")
        settle(f)
        compare(sidebar.configError, "")
        compare(sidebar.sections.map(section => section.label), ["Quick Jump", "Library", "Yours"])
        compare(sidebar.sections[0].items[0].label, "Home")

        // Switching back reuses the loaded custom music schema without another request.
        f.router.switchMedia("music")
        settle(f)
        compare(callsFor(f.api, "GET", "/api/user/sidebar-config/music").length, 1)
        compare(sidebar.sections[0].label, "Custom")
    }
}
