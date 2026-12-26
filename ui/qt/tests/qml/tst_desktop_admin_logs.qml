import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** The log workspace: several channels and sources in one list, the filter in the route, and the inspector. */
TestCase {
    id: testCase
    name: "DesktopAdminLogs"
    when: windowShown
    width: 1280
    height: 900

    readonly property string path: "/api/admin/logs/entries"

    Component { id: serverComponent; FakeServer {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: logs; AdminLogsPage {} }

    function entry(id, second, values) {
        return Object.assign({ id: id, sourceId: "s", timestamp: new Date(Date.UTC(2026, 11, 22, 10, 0, second)).toISOString(),
            level: "info", channel: "app", message: "Message " + id, context: {}, extra: {}, raw: "raw " + id, correlationId: null,
            node: "node1", service: "web", stream: "stdout", truncated: false, format: "text" }, values)
    }

    function page(items, values) {
        return Object.assign({ items: items, nextCursor: null, snapshot: { id: "s", createdAt: "2026-12-22T10:00:00Z" },
            coverage: { complete: true, reasons: [] } }, values)
    }

    function source(id, values) {
        return Object.assign({ id: id, node: "node1", name: "/var/log/" + id + ".log", service: null, kind: "file", format: "text",
            size: 10, status: "following", available: true, issues: [] }, values)
    }

    function open(route, routes) {
        const server = createTemporaryObject(serverComponent, testCase)
        server.routes = Object.assign({
            "/api/admin/logs/sources": { items: [], nodes: [], channels: ["app", "security"], coverage: { complete: true, reasons: [] } },
            "/api/admin/logs/entries": page([])
        }, routes)
        const router = createTemporaryObject(routerComponent, testCase, { route: route, entries: [route] })
        const client = createTemporaryObject(clientComponent, testCase, { server: server })
        tryCompare(client, "current", true)
        const item = createTemporaryObject(logs, testCase.Window.window.contentItem,
                                           { client: client, auth: server.superAdmin, router: router, width: 1280, height: 900 })
        tryCompare(item, "entriesLoading", false)
        return { server: server, client: client, page: item, router: router }
    }

    function test_a_narrow_list_keeps_room_for_the_message_data() {
        return [
            { tag: "wide", width: 1280, heads: ["Time", "Level", "Source", "Message"] },
            { tag: "beside the panel", width: 700, heads: ["Time", "Level", "Message"] },
            { tag: "narrow", width: 520, heads: ["Time", "Message"] }
        ]
    }

    function test_a_narrow_list_keeps_room_for_the_message(row) {
        const { page } = open("/admin/logs", { "/api/admin/logs/entries": testCase.page([entry("a", 1, { level: "error" })]) })
        page.anchors.fill = undefined
        page.width = row.width
        const list = findChild(page, "logsMessagesList")
        tryCompare(list, "count", 1)
        const texts = item => item.visible === false ? [] : [item].filter(each => each.text).concat(...Array.from(item.children).map(texts))
        const heads = () => texts(list.parent).map(item => item.text).filter(text => ["Time", "Level", "Source", "Message"].indexOf(text) >= 0)
        tryVerify(() => heads().join() === row.heads.join())
        const message = texts(list).find(item => item.text === "Message a")
        verify(message !== undefined && !message.truncated, "the message can be read")
    }

    function answer(server, value) {
        const routes = Object.assign({}, server.routes)
        routes[testCase.path] = value
        server.routes = routes
    }

    /** Waits until the page shows the answer to its read number `count`. */
    function settle(server, item, count) {
        tryVerify(() => server.reads(testCase.path) === count && !item.entriesLoading)
    }

    function ids(item) { return item.records.map(record => record.id) }

    function test_two_channels_merge_in_time_order() {
        const { server, client, page } = open("/admin/logs", { "/api/admin/logs/entries": testCase.page([entry("a3", 30), entry("a1", 10)]) })
        compare(ids(page), ["a3", "a1"])
        const menu = findChild(page, "logsChannels")
        menu.pick("app", true)
        menu.pick("security", true)
        compare(menu.text, "2 selected")
        settle(server, page, 2)
        compare(server.last("GET", testCase.path).query["channels[]"], ["app", "security"])
        answer(server, testCase.page([entry("b4", 40, { channel: "security" }), entry("b2", 20, { channel: "security" }),
                                      entry("a3", 30), entry("b0", 10, { channel: "security" })]))
        client.change(["admin-runtime"])
        tryVerify(() => page.records.length === 5)
        compare(ids(page), ["b4", "a3", "b2", "b0", "a1"])
        compare(findChild(page, "logsMessagesList").count, 5)
        menu.pick("app", false)
        settle(server, page, 4)
        compare(server.last("GET", testCase.path).query["channels[]"], ["security"])
    }

    function test_new_messages_keep_the_place_of_a_scrolled_list() {
        const { server, client, page } = open("/admin/logs", {
            "/api/admin/logs/entries": testCase.page(Array.from({ length: 100 }, (_, index) => entry("m" + index, 100 - index)))
        })
        const list = findChild(page, "logsMessagesList")
        list.positionViewAtIndex(50, ListView.Beginning)
        const top = () => list.itemAt(10, list.contentY + 5).recordId
        const before = top()
        verify(before !== "m0")
        answer(server, testCase.page([entry("n1", 201), entry("n0", 200)]))
        client.change(["admin-runtime"])
        tryVerify(() => page.records.length === 102)
        compare(top(), before)
        list.positionViewAtBeginning()
        answer(server, testCase.page([entry("n2", 202)]))
        client.change(["admin-runtime"])
        tryVerify(() => page.records.length === 103)
        compare(top(), "n2")
    }

    function test_the_filter_is_in_the_route() {
        const { server, page, router } = open("/admin/logs?range=1h&channel=app&channel=my%20log&level=error&search=disk")
        const query = server.last("GET", testCase.path).query
        compare(query["channels[]"], ["app", "my log"])
        compare(query.levels, "error")
        compare(query.search, "disk")
        compare(Date.parse(query.until) - Date.parse(query.since), 3600000)
        compare(findChild(page, "logsSearch").text, "disk")
        compare(findChild(page, "logsTimeRange").value, "1h")
        findChild(page, "logsChannels").pick("my log", false)
        compare(router.route, "/admin/logs?range=1h&level=error&channel=app&search=disk")
        router.replace("/admin/logs?source=s1&source=s2")
        tryVerify(() => server.last("GET", testCase.path).query.sources !== undefined)
        compare(server.last("GET", testCase.path).query.sources, "s1,s2")
        compare(findChild(page, "logsSearch").text, "")
    }

    function test_typing_searches_once_it_pauses() {
        const { server, page } = open("/admin/logs")
        const field = findChild(page, "logsSearch")
        server.requests = []
        for (const text of ["d", "di", "disk"]) field.text = text
        compare(server.reads(testCase.path), 0)
        tryVerify(() => server.reads(testCase.path) === 1)
        compare(server.last("GET", testCase.path).query.search, "disk")
    }

    function test_a_match_is_marked() {
        const { page } = open("/admin/logs?search=DISK", {
            "/api/admin/logs/entries": testCase.page([entry("a", 1, { message: "The disk\nis full" })])
        })
        const list = findChild(page, "logsMessagesList")
        tryVerify(() => list.itemAtIndex(0) !== null)
        compare(findChild(list.itemAtIndex(0), "logRowMatch").text, "disk")
        compare(list.itemAtIndex(0).message, "The disk is full")
    }

    function test_the_keyboard_moves_the_selection() {
        const items = Array.from({ length: 60 }, (_, index) => entry("m" + index, 59 - index))
        const { server, page } = open("/admin/logs", {
            "/api/admin/logs/entries": testCase.page(items), "/api/admin/logs/entries/m2": items[2], "/api/admin/logs/entries/m59": items[59]
        })
        const list = findChild(page, "logsMessagesList")
        list.forceActiveFocus()
        for (let step = 0; step < 3; ++step) keyClick(Qt.Key_Down)
        compare(page.selectedRecordId, "m2")
        tryVerify(() => server.reads(testCase.path + "/m2") === 1)
        compare(server.reads(testCase.path + "/m0"), 0)
        keyClick(Qt.Key_End)
        compare(page.selectedRecordId, "m59")
        tryVerify(() => list.itemAtIndex(59) !== null)
        keyClick(Qt.Key_Up)
        keyClick(Qt.Key_Home)
        compare(page.selectedRecordId, "m0")
        verify(findChild(page, "logsInspectorCard").visible)
        keyClick(Qt.Key_Escape)
        verify(!findChild(page, "logsInspectorCard").visible)
        verify(list.activeFocus)
    }

    TextEdit { id: paste }

    function test_the_raw_record_is_copied() {
        const record = entry("a", 1, { raw: "\u001b[31mred\u001b[0m raw" })
        const { page } = open("/admin/logs", {
            "/api/admin/logs/entries": testCase.page([record]), "/api/admin/logs/entries/a": record
        })
        page.selectRecord(page.records[0])
        findChild(page, "logsInspectorCopy").activate()
        compare(findChild(page, "logsInspectorStatus").text, "Copied raw record")
        paste.text = ""
        paste.paste()
        compare(paste.text, "red raw")
    }

    function test_sources_are_grouped_and_named() {
        const { server, page } = open("/admin/logs", {
            "/api/admin/logs/sources": {
                items: [
                    source("app-file", { service: "web", name: "/logs/0123456789abcdef/app.log" }),
                    source("container1", { kind: "container", stream: "stderr", container: "abcdef0123456789", issues: ["No recent logs"] }),
                    source("old", { available: false, retainedFrom: "2026-12-01T00:00:00Z" })
                ],
                nodes: [{ id: "node2", status: "unreachable" }], channels: [], coverage: { complete: false, reasons: ["One host is missing."] }
            }
        })
        tryVerify(() => findChild(page, "logSource-app-file") !== null)
        const file = findChild(page, "logSource-app-file")
        compare(file.title, "app.log · Folder 01234567")
        compare(file.subtitle, "Log file · Collecting logs")
        compare(findChild(page, "logSource-container1").title, "Standard error abcdef01")
        verify(findChild(page, "logSource-old") === null)
        const more = findChild(page, "logsUnavailableSources")
        compare(more.text, "Unavailable sources (1)")
        more.activate()
        compare(findChild(page, "logSource-old").subtitle, "Log file · Unavailable · retained logs")
        compare(findChild(page, "logsSourceCoverage").summary, "Incomplete · 3 issues")
        file.activate()
        findChild(page, "logSource-container1").activate()
        settle(server, page, 2)
        compare(server.last("GET", testCase.path).query.sources, "app-file,container1")
        file.activate()
        settle(server, page, 3)
        compare(server.last("GET", testCase.path).query.sources, "container1")
    }

    function test_a_skipped_interval_is_told() {
        const batch = (name, start) => Array.from({ length: 200 }, (_, index) => entry(name + index, start - index))
        const { server, client, page } = open("/admin/logs", { "/api/admin/logs/entries": testCase.page(batch("a", 200)) })
        const coverage = findChild(page, "logsCoverage")
        verify(!coverage.visible)
        answer(server, testCase.page(batch("b", 900)))
        client.change(["admin-runtime"])
        tryVerify(() => page.records.length === 400)
        verify(coverage.visible)
        compare(coverage.summary, "Incomplete · 1 issue")
        findChild(page, "logsReloadHistory").activate()
        tryVerify(() => page.records.length === 200)
        verify(!coverage.visible)
    }

    function test_a_paused_view_reads_nothing() {
        const { server, client, page } = open("/admin/logs")
        findChild(page, "logsFollow").activate()
        server.requests = []
        client.change(["admin-runtime"])
        wait(250)
        compare(server.requests.length, 0)
        findChild(page, "logsFollow").activate()
        tryVerify(() => server.reads(testCase.path) > 0)
        tryVerify(() => server.reads("/api/admin/logs/sources") === 1)
    }

    function test_a_range_moves_on_with_the_clock() {
        const old = entry("old", 0, { timestamp: new Date(Date.now() - 299900).toISOString() })
        const { server, client, page } = open("/admin/logs?range=5m", { "/api/admin/logs/entries": testCase.page([old]) })
        compare(page.records.length, 1)
        wait(200)
        answer(server, testCase.page([entry("new", 0, { timestamp: new Date().toISOString() })]))
        client.change(["admin-runtime"])
        tryVerify(() => page.records.length === 1 && page.records[0].id === "new")
    }
}
