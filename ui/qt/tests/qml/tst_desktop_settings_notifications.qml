import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopSettingsNotifications"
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

    Component { id: clientComponent; ScriptedClient {} }

    /** The client core over the routes of the test. */
    function createClient(api) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api })
        tryCompare(client, "current", true)
        return client
    }

    Component {
        id: centerComponent
        DesktopNotificationCenter {}
    }

    Component {
        id: fakeControllerComponent
        QtObject {
            property QtObject playbackQueue: QtObject {
                property var queue: []
                property int currentIndex: 0
                property var currentTrack: ({})
                property string currentTitle: ""
                property string currentSubtitle: ""
                property string sourceTitle: ""
                property bool playing: false
                property bool hasQueue: false
                function playAt(index) {}
                function previous() {}
                function next() {}
                function togglePlaying() {}
            }
            property QtObject musicEngine: QtObject {
                property var currentTrack: ({})
                property int currentIndex: 0
                property real position: 0
                property real duration: 0
                property bool paused: true
                property real volume: 0.8
                property string state: "idle"
                property string outputMode: ""
                function togglePause() {}
                function previous() {}
                function next() {}
                function seek(seconds) {}
                function setVolume(level) {}
                function refreshPreferences() {}
            }
            property QtObject videoEngine: QtObject {
                property string title: ""
                property string state: "idle"
                property bool paused: true
                property real position: 0
                property real duration: 0
                property real volume: 0.8
                function togglePause() {}
                function seek(seconds) {}
                function setVolume(level) {}
            }
            property QtObject lyricsModel: QtObject {
                property string songId: ""
                property string state: "ready"
                property string errorMessage: ""
                property var lines: []
                property string plainLyrics: ""
                property bool instrumental: false
                property int currentLine: -1
                property int position: 0
                function load(id) {}
                function setPosition(value) {}
                function lineIndexForPosition(value) { return -1 }
                function reload() {}
            }
            property bool playerOpen: false
        }
    }


    Component {
        id: shellComponent
        DesktopShell { anchors.fill: parent }
    }

    function ok(data, status) {
        return { ok: true, status: status || 200, data: data, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: 0 }
    }

    function fail(status, error) {
        return { ok: false, status: status, data: null, error: error, errorCode: "error", errorReason: "", retryAfterSeconds: 0, networkError: 0 }
    }

    function notification(id, title, isRead) {
        return {
            publicId: id,
            category: "security",
            eventType: "security.new_login",
            title: title,
            body: "Details for " + title,
            parameters: null,
            party: null,
            podcast: null,
            isRead: isRead,
            createdAt: "2026-12-19T08:00:00+00:00"
        }
    }

    function callsFor(api, method, path) {
        const result = []
        for (let i = 0; i < api.calls.length; ++i) {
            const call = api.calls[i]
            if (call.method === method && call.path === path) result.push(call)
        }
        return result
    }

    function test_notification_center_unread_list_mark_read_all_and_delete() {
        let items = [
            notification("n1", "New sign-in", false),
            notification("n2", "Library scan finished", false),
            notification("n3", "Already read", true)
        ]
        let unread = 2
        const routes = {
            "GET /api/notifications/unread-count": function() { return ok({ count: unread }) },
            "GET /api/notifications/": function(body, query) {
                if (query && query.cursor) {
                    return ok({ data: [notification("n4", "More notifications", false)], nextCursor: null })
                }
                return ok({ data: items, nextCursor: null })
            },
            "PATCH /api/notifications/n1/read": function() {
                items = items.map(item => item.publicId === "n1" ? Object.assign({}, item, { isRead: true }) : item)
                unread = Math.max(0, unread - 1)
                return ok({ data: { publicId: "n1", isRead: true } })
            },
            "PATCH /api/notifications/read-all": function() {
                items = items.map(item => Object.assign({}, item, { isRead: true }))
                unread = 0
                return ok({ marked: true })
            },
            "DELETE /api/notifications/n2": function() {
                items = items.filter(item => item.publicId !== "n2")
                unread = Math.max(0, unread - 1)
                return ok(null, 204)
            }
        }
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        api.routes = routes
        const center = createTemporaryObject(centerComponent, testCase.Window.window.contentItem, { client: createClient(api) })
        tryCompare(center, "unreadCount", 2)
        compare(callsFor(api, "GET", "/api/notifications/unread-count").length, 1)

        center.openPanel()
        compare(center.panelOpen, true)
        tryVerify(() => center.notifications.length === 3)
        compare(callsFor(api, "GET", "/api/notifications/").length, 1)
        compare(center.unreadCount, 2)

        center.markRead("n1")
        tryCompare(center, "unreadCount", 1)
        const patches = callsFor(api, "PATCH", "/api/notifications/n1/read")
        compare(patches.length, 1)
        tryVerify(() => center.notifications[0].isRead === true)

        center.deleteNotification("n2")
        tryVerify(() => center.notifications.length === 2)
        compare(callsFor(api, "DELETE", "/api/notifications/n2").length, 1)
        tryCompare(center, "unreadCount", 0)

        unread = 1
        items = [notification("n1", "New sign-in", false), notification("n3", "Already read", true)]
        const numbers = callsFor(api, "GET", "/api/notifications/unread-count").length
        center.markAllRead()
        tryVerify(() => callsFor(api, "GET", "/api/notifications/unread-count").length > numbers)
        compare(callsFor(api, "PATCH", "/api/notifications/read-all").length, 1)
        wait(50)
        compare(center.unreadCount, 0)
        for (let i = 0; i < center.notifications.length; ++i) compare(center.notifications[i].isRead, true)
    }

    function test_notification_center_loads_more_and_reports_errors() {
        let pages = 0
        const routes = {
            "GET /api/notifications/unread-count": ok({ data: { count: 3 } }),
            "GET /api/notifications/": function(body, query) {
                if (query && query.cursor) {
                    return ok({ data: [
                        notification("n2", "Second page", false),
                        notification("n1", "First item", false)
                    ], nextCursor: null })
                }
                pages += 1
                return ok({ data: [notification("n1", "First item", false)], nextCursor: "cursor-1" })
            }
        }
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        api.routes = routes
        const center = createTemporaryObject(centerComponent, testCase.Window.window.contentItem, { client: createClient(api) })
        tryCompare(center, "unreadCount", 3) // supports both data.count and count roots

        center.openPanel()
        tryVerify(() => center.notifications.length === 1)
        verify(!center.read.complete)
        center.read.more()
        tryVerify(() => center.notifications.length === 2)
        verify(center.read.complete)
        const listCalls = callsFor(api, "GET", "/api/notifications/")
        compare(listCalls.length, 2)
        compare(listCalls[1].query.cursor, "cursor-1")

        api.routes = {
            "GET /api/notifications/unread-count": ok({ count: 0 }),
            "GET /api/notifications/": fail(500, "Notifications unavailable")
        }
        // A list that is there stays.
        center.panelOpen = false
        center.openPanel()
        tryCompare(center.read, "outdated", true)
        compare(center.notifications.length, 2)

        const other = createTemporaryObject(centerComponent, testCase.Window.window.contentItem, { client: createClient(api) })
        center.destroy()
        const before = callsFor(api, "GET", "/api/notifications/").length
        other.openPanel()
        tryVerify(() => other.errorMessage.length > 0)
        compare(other.errorMessage, "Notifications unavailable")
        other.refresh()
        tryVerify(() => callsFor(api, "GET", "/api/notifications/").length === before + 2)
    }

    SignalSpy { id: arrivals; signalName: "arrived" }

    function test_what_comes_is_told_of_once_asked() {
        let items = [notification("n1", "New sign-in", false)]
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        api.routes = {
            "GET /api/notifications/unread-count": () => ok({ count: items.length }),
            "GET /api/notifications/": () => ok({ data: items, nextCursor: null })
        }
        const client = createClient(api)
        const center = createTemporaryObject(centerComponent, testCase.Window.window.contentItem, { client: client })
        arrivals.target = center
        arrivals.clear()
        tryCompare(center, "unreadCount", 1)
        compare(callsFor(api, "GET", "/api/notifications/").length, 0)

        center.watchesArrivals = true
        tryVerify(() => callsFor(api, "GET", "/api/notifications/").length === 1)
        // Nobody sees the list while the window is hidden.
        center.visible = false
        items = [Object.assign(notification("n2", "Library scan finished", false), { createdAt: "2026-12-19T09:00:00+00:00" })].concat(items)
        client.change(["notifications"])
        tryCompare(arrivals, "count", 1)
        compare(arrivals.signalArguments[0][0], "Library scan finished")
        compare(arrivals.signalArguments[0][1], "Details for Library scan finished")
    }

    function test_shell_sidebar_bell_opens_notifications_panel_and_marks_all_read() {
        const items = [notification("n1", "New sign-in", false), notification("n2", "Party invite", false)]
        const routes = {
            "GET /api/user/theme-mood/": ok({ mood: "dark" }),
            "GET /api/user/accent-color/": ok({ data: { color: "violet" } }),
            "GET /api/user/player-preferences/": ok({ payload: {}, version: 0 }, 204),
            "GET /api/user/layout-preferences/": ok({ payload: {}, version: 0 }, 204),
            "GET /api/user/sidebar-config/music": fail(404, "Not found"),
            "GET /api/notifications/unread-count": ok({ count: 2 }),
            "GET /api/notifications/": ok({ data: items, nextCursor: null }),
            "PATCH /api/notifications/read-all": ok({ marked: true })
        }
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem)
        api.routes = routes
        const client = createTemporaryObject(clientComponent, testCase, { server: api })
        const shell = createTemporaryObject(shellComponent, testCase.Window.window.contentItem, {
            client: client, controller: controller, auth: ({ authenticated: true })
        })
        verify(shell !== null)
        tryCompare(shell.sidebar, "unreadCount", 2)
        verify(shell.sidebar.unreadBadge.visible)
        verify(shell.sidebar.notificationsButton !== null)
        verify(shell.notificationsPanel !== null)
        verify(!shell.notificationsPanel.visible)

        shell.sidebar.notificationsButton.forceActiveFocus()
        shell.sidebar.notificationsButton.activate()
        wait(0)
        compare(shell.notificationCenter.panelOpen, true)
        verify(shell.notificationsPanel.visible)
        tryCompare(shell.notificationsPanel.notificationsRepeater, "count", 2)
        compare(callsFor(api, "GET", "/api/notifications/").length, 1)

        verify(shell.notificationsPanel.markAllButton.visible)
        shell.notificationsPanel.markAllButton.activate()
        tryVerify(() => callsFor(api, "PATCH", "/api/notifications/read-all").length === 1)
        compare(callsFor(api, "PATCH", "/api/notifications/read-all").length, 1)

        shell.notificationsPanel.closeButton.activate()
        wait(0)
        compare(shell.notificationCenter.panelOpen, false)
        verify(!shell.notificationsPanel.visible)
        verify(shell.sidebar.notificationsButton.activeFocus)

        shell.sidebar.notificationsButton.activate()
        tryVerify(() => shell.notificationsPanel.activeFocus)
        keyClick(Qt.Key_Escape)
        verify(!shell.notificationCenter.panelOpen)
        verify(shell.sidebar.notificationsButton.activeFocus)
    }

    Component {
        id: panelComponent
        DesktopNotificationsPanel {}
    }

    function test_each_notification_names_its_page_data() {
        return [
            { tag: "party", eventType: "party.invited", openKind: "party", openId: "party 1", path: "/party/party%201" },
            { tag: "party without id", eventType: "party.invited", path: "/party/invitations" },
            { tag: "one new episode", eventType: "podcast.new_episodes", openKind: "podcastEpisode", openId: "the pier", path: "/podcasts/episodes/the%20pier" },
            { tag: "several new episodes", eventType: "podcast.new_episodes", openKind: "podcastShow", openId: "talk", path: "/podcasts/shows/talk" },
            { tag: "security", eventType: "security.new_login", path: "/admin/security?tab=users", administered: true },
            { tag: "jobs", eventType: "background_jobs.failed", path: "/admin?tab=jobs", administered: true },
            { tag: "library", eventType: "library.scan_finished", path: "/admin/library", administered: true },
            { tag: "user", eventType: "user.registered", path: "/admin", administered: true },
            { tag: "operations", eventType: "admin_operations.backup", path: "/admin", administered: true },
            { tag: "other", eventType: "something.else", path: "" }
        ]
    }

    function test_each_notification_names_its_page(data) {
        const panel = createTemporaryObject(panelComponent, testCase.Window.window.contentItem, { isAdmin: true })
        const notification = { eventType: data.eventType, openKind: data.openKind || "", openId: data.openId || "" }
        compare(panel.subjectPath(notification), data.path)
        panel.isAdmin = false
        compare(panel.subjectPath(notification), data.administered ? "" : data.path)
    }

    ScreenReader { id: reader }

    function test_the_list_is_one_tab_stop_and_keeps_the_focus_near_what_changed() {
        let items = Array.from({ length: 30 }, (_, index) => notification("n" + index, "Message " + index, false))
        const routes = {
            "GET /api/notifications/unread-count": () => ok({ count: items.filter(item => !item.isRead).length }),
            "GET /api/notifications/": () => ok({ data: items, nextCursor: null }),
            "PATCH /api/notifications/n3/read": () => {
                items = items.map(item => item.publicId === "n3" ? Object.assign({}, item, { isRead: true }) : item)
                return ok({ data: { publicId: "n3", isRead: true } })
            },
            "PATCH /api/notifications/read-all": () => {
                items = items.map(item => Object.assign({}, item, { isRead: true }))
                return ok({ marked: true })
            }
        }
        for (let index = 0; index < 30; ++index) routes["DELETE /api/notifications/n" + index] = () => {
            items = items.filter(item => item.publicId !== "n" + index)
            return ok(null, 204)
        }
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        api.routes = routes
        const center = createTemporaryObject(centerComponent, testCase.Window.window.contentItem, { client: createClient(api) })
        const panel = createTemporaryObject(panelComponent, testCase.Window.window.contentItem, { center: center, isAdmin: true })
        center.openPanel()
        tryCompare(panel.notificationsRepeater, "count", 30)
        tryVerify(() => panel.activeFocus)
        waitForRendering(panel)
        const focused = () => reader.read(testCase.Window.window.activeFocusItem).name

        const stops = []
        for (let presses = 0; presses < 10; ++presses) {
            keyClick(Qt.Key_Tab)
            if (stops.indexOf(focused()) >= 0) break
            stops.push(focused())
        }
        compare(stops, ["Close notifications", "Choose notifications", "Mark all read", "Open: Message 0"])

        findChild(panel, "desktopNotificationOpen-n0").forceActiveFocus()
        for (let presses = 0; presses < 3; ++presses) keyClick(Qt.Key_Down)
        keyClick(Qt.Key_Right)
        compare(focused(), "Mark read: Message 3")
        keyClick(Qt.Key_Return)
        // Not to Delete, which moves to the place of the button.
        tryVerify(() => focused() === "Open: Message 3")
        keyClick(Qt.Key_Right)
        compare(focused(), "Delete: Message 3")
        keyClick(Qt.Key_Return)
        tryVerify(() => focused().endsWith(": Message 4"))

        panel.markAllButton.forceActiveFocus()
        keyClick(Qt.Key_Return)
        tryVerify(() => !panel.markAllButton.visible)
        tryVerify(() => focused() === "Close notifications")

        items = [items[0]]
        center.refresh()
        tryCompare(panel.notificationsRepeater, "count", 1)
        findChild(panel, "desktopNotificationDelete-n0").forceActiveFocus()
        keyClick(Qt.Key_Return)
        tryVerify(() => panel.emptyLabel.visible)
        tryVerify(() => focused() === "Choose notifications")
    }

    function test_shell_layout_preferences_load_apply_and_save() {
        let layout = { mode: "compact", activeTab: "lyrics" }
        let version = 3
        const routes = {
            "GET /api/user/theme-mood/": ok({ mood: "dark" }),
            "GET /api/user/accent-color/": ok({ data: { color: "violet" } }),
            "GET /api/user/player-preferences/": ok({ payload: {}, version: 0 }, 204),
            "GET /api/user/layout-preferences/": function() { return ok({ data: { payload: layout, version: version } }) },
            "PUT /api/user/layout-preferences/": function(body) {
                layout = body.payload
                version = body.version + 1
                return ok({ data: { payload: layout, version: version } })
            },
            "GET /api/user/sidebar-config/music": fail(404, "Not found"),
            "GET /api/notifications/unread-count": ok({ count: 0 })
        }
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem)
        api.routes = routes
        const client = createTemporaryObject(clientComponent, testCase, { server: api })
        const shell = createTemporaryObject(shellComponent, testCase.Window.window.contentItem, {
            client: client, controller: controller, auth: ({ authenticated: true })
        })
        wait(0)
        tryCompare(shell, "contextPanelOpen", false)
        compare(shell.activeContextTab, "lyrics")
        compare(shell.preferencesSync.layoutVersion, 3)

        shell.showContextTab("queue")
        tryCompare(shell.preferencesSync, "layoutVersion", 4)
        const puts = callsFor(api, "PUT", "/api/user/layout-preferences/")
        compare(puts.length, 1)
        compare(puts[0].body.version, 3)
        compare(puts[0].body.payload.mode, "expanded")
        compare(puts[0].body.payload.activeTab, "queue")
    }
}
