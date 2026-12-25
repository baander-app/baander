import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

/** The waterfall of a trace: order, branches, zoom, keyboard and figures. */
TestCase {
    id: testCase
    name: "DesktopAdminSpans"
    when: windowShown
    width: 1280
    height: 900

    Component { id: serverComponent; FakeServer {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: spansPage; AdminSpansPage {} }

    function span(id, parent, start, duration, values) {
        return Object.assign({ trace_id: "trace0001", span_id: id, parent_span_id: parent, operation_name: "op " + id, service: "web", kind: "1",
            start_time_us: 1766397600000123 + start, duration_us: duration, attributes: {}, status_code: "ok", status_message: "",
            file_path: null, line_number: null }, values)
    }

    /** root > (a > (a1, a2), b > b1), and one whose parent is gone. */
    function trace() {
        return [
            span("b1", "b", 700, 100), span("root", null, 0, 1000), span("b", "root", 600, 300, { service: "db" }),
            span("a2", "a", 300, 100), span("a", "root", 100, 400), span("a1", "a", 200, 50, { attributes: { "http.response.status_code": 503 } }),
            span("lost", "gone", 900, 100)
        ]
    }

    function open(spans) {
        const server = createTemporaryObject(serverComponent, testCase)
        server.routes = { "/api/debug/spans": spans }
        const client = createTemporaryObject(clientComponent, testCase, { server: server })
        tryCompare(client, "current", true)
        const page = createTemporaryObject(spansPage, testCase.Window.window.contentItem,
                                           { client: client, auth: server.superAdmin, width: 1280, height: 900 })
        tryCompare(page, "loading", false)
        return { server: server, client: client, page: page, list: findChild(page, "spansTimelineList") }
    }

    function toggle(page, id) {
        tryVerify(() => findChild(page, "spanToggle-" + id) !== null)
        findChild(page, "spanToggle-" + id).activate()
    }

    function rows(page) { return page.timelineRows.map(row => row.span.span_id) }

    function test_children_follow_their_parent() {
        const { page } = open(trace())
        page.openTrace(page.spans[0])
        compare(rows(page), ["root", "a", "a1", "a2", "b", "b1", "lost"])
        compare(page.timelineRows.map(row => row.depth), [0, 1, 2, 2, 1, 2, 0])
        compare(page.timelineRows[1].offset, 0.1)
        compare(page.timelineRows[1].length, 0.4)
        verify(page.timelineRows[6].missingParent)
        compare(findChild(page, "spanFact-Depth").text, "3")
        compare(findChild(page, "spanFact-Spans").text, "7")
        compare(findChild(page, "spanFact-Services").text, "2")
        compare(findChild(page, "spanFact-Duration").text, "1.0 ms")
        compare(findChild(page, "spanFact-Start").text, "2025-12-22 10:00:00.000123 UTC")
    }

    function test_spans_that_name_each_other_are_shown_once() {
        const { page } = open([span("x", "y", 0, 10), span("y", "x", 5, 10)])
        page.openTrace(page.spans[0])
        compare(rows(page), ["x", "y"])
    }

    function test_a_collapsed_span_hides_its_descendants() {
        const { page } = open(trace())
        page.openTrace(page.spans[0])
        page.toggleSelected(page.spans.find(item => item.span_id === "a2"))
        toggle(page, "a")
        compare(rows(page), ["root", "a", "b", "b1", "lost"])
        compare(page.selectedKey, "")
        toggle(page, "root")
        compare(rows(page), ["root", "lost"])
        toggle(page, "root")
        compare(rows(page), ["root", "a", "b", "b1", "lost"])
        const all = findChild(page, "spansToggleAll")
        compare(all.text, "Collapse all spans")
        all.activate()
        compare(rows(page), ["root", "lost"])
        compare(all.text, "Expand all spans")
        all.activate()
        compare(page.timelineRows.length, 7)
    }

    function test_the_keyboard_walks_the_tree() {
        const { page, list } = open(trace())
        list.forceActiveFocus()
        keyClick(Qt.Key_Home)
        const first = page.timelineRows[0].span
        keyClick(Qt.Key_Return)
        compare(page.focusedSpan.span_id, first.span_id)
        keyClick(Qt.Key_Home)
        keyClick(Qt.Key_Right)
        keyClick(Qt.Key_Right)
        keyClick(Qt.Key_Space)
        compare(page.selectedSpan.span_id, "a1")
        keyClick(Qt.Key_Left)
        keyClick(Qt.Key_Left)
        compare(rows(page), ["root", "a", "b", "b1", "lost"])
        compare(page.selectedSpan, null)
        keyClick(Qt.Key_Right)
        compare(page.timelineRows.length, 7)
        keyClick(Qt.Key_Down)
        keyClick(Qt.Key_Return)
        compare(page.selectedSpan.span_id, "a1")
        keyClick(Qt.Key_Escape)
        compare(page.selectedSpan, null)
        keyClick(Qt.Key_End)
        keyClick(Qt.Key_Return)
        compare(page.selectedSpan.span_id, "lost")
    }

    ScreenReader { id: reader }

    function test_the_keys_go_on_from_the_span_that_a_reader_pressed() {
        const { page, list } = open(trace())
        page.openTrace(page.spans[0])
        tryVerify(() => findChild(page, "spanRow-a") !== null)
        verify(reader.act(findChild(page, "spanRow-a"), "Press"))
        verify(list.activeFocus)
        keyClick(Qt.Key_Down)
        keyClick(Qt.Key_Return)
        compare(page.selectedSpan.span_id, "a1")
    }

    function test_zoom_widens_the_axis() {
        const { page } = open(trace())
        page.openTrace(page.spans[0])
        const axis = findChild(page, "spanAxis")
        compare(axis.contentWidth, axis.width)
        findChild(page, "spansZoom").selectIndex(2)
        compare(axis.contentWidth, 4 * axis.width)
        page.backToResults()
        compare(axis.contentWidth, axis.width)
    }

    function test_live_reads_only_while_it_is_on() {
        const { server, client, page } = open(trace())
        client.change(["admin-runtime"])
        wait(700)
        compare(server.reads("/api/debug/spans"), 1)
        findChild(page, "spansLiveToggle").activate()
        tryVerify(() => server.reads("/api/debug/spans") === 2)
        server.routes = { "/api/debug/spans": trace().slice(1) }
        client.change(["admin-runtime"])
        tryVerify(() => page.spans.length === 6)
    }
}
