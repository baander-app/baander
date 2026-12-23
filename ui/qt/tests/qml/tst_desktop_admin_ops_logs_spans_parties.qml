import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopAdminOpsLogsSpansParties"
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

            function byPath(path) {
                return requests.filter(function(request) { return request.path === path })
            }
        }
    }

    Component {
        id: superAuthComponent
        QtObject {
            property bool isAdmin: true
            property bool isSuperAdmin: true
            property var roles: ["ROLE_ADMIN", "ROLE_SUPER_ADMIN"]
        }
    }

    Component {
        id: adminAuthComponent
        QtObject {
            property bool isAdmin: true
            property bool isSuperAdmin: false
            property var roles: ["ROLE_ADMIN"]
        }
    }

    Component { id: logsComponent; AdminLogsPage {} }
    Component { id: spansComponent; AdminSpansPage {} }
    Component { id: partiesComponent; AdminPartiesPage {} }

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

    function logsResponder(state) {
        const record = {
            id: "log-1", sourceId: "src-1", timestamp: "2026-12-19T10:00:00.000Z", level: "error",
            channel: "app", message: "Something failed", context: { request: "req-1" }, extra: { attempt: 2 },
            raw: "2026-12-19T10:00:00.000Z ERROR Something failed", correlationId: "corr-1",
            node: "node1", service: "web", stream: "stderr", truncated: false, format: "text"
        }
        const record2 = Object.assign({}, record, { id: "log-2", timestamp: "2026-12-19T09:59:00.000Z", level: "info", message: "Request completed" })
        const older = Object.assign({}, record, { id: "log-3", timestamp: "2026-12-19T09:58:00.000Z", level: "warning", message: "Older message" })
        const snapshot = { id: "snap-1", createdAt: "2026-12-19T10:00:00Z", expiresAt: "2026-12-19T10:10:00Z", filters: "", nodeSnapshots: {} }
        return function(method, path, body, query) {
            if (method === "GET" && path === "/api/admin/logs/sources")
                return testCase.ok({ data: {
                    items: [
                        { id: "src-1", node: "node1", name: "/var/log/app.log", service: "web", kind: "file", format: "text", size: 100, status: "following", available: true, lastCollectedAt: "2026-12-19T10:00:00Z", retainedFrom: null, issues: [] },
                        { id: "src-2", node: "node1", name: "container-api", service: "api", kind: "container", format: "text", size: 0, status: "gap", available: false, lastCollectedAt: null, retainedFrom: null, issues: ["No recent logs"] }
                    ],
                    nodes: [{ id: "node1", status: "healthy" }],
                    channels: ["app", "security"],
                    coverage: { complete: true, reasons: [] }
                } })
            if (method === "GET" && path === "/api/admin/logs/entries") {
                if (state.failEntries) return testCase.fail(503, "Log store unavailable")
                if (query.cursor === "cursor-2")
                    return testCase.ok({ data: { items: [older], nextCursor: null, snapshot: snapshot, coverage: { complete: true, reasons: [] } } })
                return testCase.ok({ data: { items: [record, record2], nextCursor: "cursor-2", snapshot: snapshot, coverage: { complete: true, reasons: [] } } })
            }
            if (method === "GET" && path === "/api/admin/logs/entries/log-1")
                return testCase.ok({ data: record })
            if (method === "POST" && path === "/api/admin/logs/query") {
                if (state.failSql) return testCase.fail(400, "SQL is not allowed")
                return testCase.ok({ data: {
                    columns: body.sql.indexOf("bad") >= 0 ? [] : ["level", "records"],
                    rows: body.sql.indexOf("bad") >= 0 ? [] : [["error", 2], [null, 1]],
                    truncated: false,
                    snapshot: { id: "snap-2", createdAt: "2026-12-19T10:05:00Z", expiresAt: "2026-12-19T10:15:00Z", filters: "", nodeSnapshots: {} },
                    coverage: { complete: false, reasons: ["Source inventory incomplete"] }
                } })
            }
            return testCase.ok({ data: null })
        }
    }

    function test_logs_super_gate_sources_entries_filters_inspector_paging_and_sql() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        const state = { failEntries: false, failSql: false }
        api.responder = logsResponder(state)

        const adminAuth = createTemporaryObject(adminAuthComponent, testCase.Window.window.contentItem)
        const denied = createTemporaryObject(logsComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: adminAuth })
        wait(0)
        compare(denied.routeName, "admin.logs")
        verify(!denied.allowed)
        compare(api.requests.length, 0)
        denied.destroy()

        const auth = createTemporaryObject(superAuthComponent, testCase.Window.window.contentItem)
        const page = createTemporaryObject(logsComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: auth })
        tryVerify(function() { return page.allowed && !page.sourcesLoading && page.sourcesData !== null
            && !page.entriesLoading && page.records.length === 2 })
        compare(page.sourcesData.count, 2)
        compare(page.records[0].id, "log-1")
        compare(page.snapshot.id, "snap-1")
        compare(page.following, true)
        const firstQuery = api.calls("GET", "/api/admin/logs/entries")[0].query
        compare(firstQuery.limit, 200)
        compare(firstQuery.order, "desc")

        // Source toggle changes the query; level and channel filters add their own parameters.
        tryVerify(function() { return findChild(page, "logSource-src-1") !== null })
        const sourceRow = findChild(page, "logSource-src-1")
        verify(sourceRow !== null)
        sourceRow.activate()
        tryVerify(function() { return api.calls("GET", "/api/admin/logs/entries").length === 2 })
        compare(api.calls("GET", "/api/admin/logs/entries")[1].query.sources, "src-1")

        const level = findChild(page, "logsLevel")
        level.selectIndex(5)
        tryVerify(function() { return api.calls("GET", "/api/admin/logs/entries").length === 3 })
        compare(api.calls("GET", "/api/admin/logs/entries")[2].query.levels, "error")

        findChild(page, "logsChannels").pick("app", true)
        tryVerify(function() { return api.calls("GET", "/api/admin/logs/entries").length === 4 })
        compare(api.calls("GET", "/api/admin/logs/entries")[3].query["channels[]"][0], "app")

        findChild(page, "logsSearch").text = "failed"
        findChild(page, "logsCorrelation").text = "corr-1"
        findChild(page, "logsApply").activate()
        tryVerify(function() { return api.calls("GET", "/api/admin/logs/entries").length === 5 })
        let query = api.calls("GET", "/api/admin/logs/entries")[4].query
        compare(query.search, "failed")
        compare(query.correlationId, "corr-1")

        // Custom range validates and resolves ISO timestamps.
        const range = findChild(page, "logsTimeRange")
        range.selectIndex(1)
        findChild(page, "logsSince").text = "2026-12-19T09:00:00Z"
        findChild(page, "logsUntil").text = "not-a-date"
        findChild(page, "logsApply").activate()
        wait(0)
        verify(page.filterError.length > 0)
        verify(findChild(page, "logsFilterError").visible)
        compare(api.calls("GET", "/api/admin/logs/entries").length, 5)

        findChild(page, "logsUntil").text = "2026-12-19T10:00:00Z"
        findChild(page, "logsApply").activate()
        tryVerify(function() { return api.calls("GET", "/api/admin/logs/entries").length === 6 })
        query = api.calls("GET", "/api/admin/logs/entries")[5].query
        compare(query.since, "2026-12-19T09:00:00.000Z")
        compare(query.until, "2026-12-19T10:00:00.000Z")

        // Reset restores the unfiltered list.
        findChild(page, "logsClear").activate()
        tryVerify(function() { return api.calls("GET", "/api/admin/logs/entries").length === 7 })
        query = api.calls("GET", "/api/admin/logs/entries")[6].query
        compare(query.sources, undefined)
        compare(query.levels, undefined)

        // Inspector loads detail from the entries/{id} endpoint.
        tryVerify(function() { return page.records.length === 2 })
        page.selectRecord(page.records[0])
        tryVerify(function() { return !page.detailLoading && page.selectedRecord !== null })
        compare(api.calls("GET", "/api/admin/logs/entries/log-1").length, 1)
        verify(findChild(page, "logsInspectorCard").visible)
        verify(findChild(page, "logsInspectorMessage").text.indexOf("Something failed") >= 0)
        findChild(page, "logsInspectorClose").activate()
        wait(0)
        verify(!findChild(page, "logsInspectorCard").visible)

        // Load older appends the next cursor page.
        findChild(page, "logsLoadOlder").activate()
        tryVerify(function() { return api.calls("GET", "/api/admin/logs/entries").length === 8 })
        compare(api.calls("GET", "/api/admin/logs/entries")[7].query.cursor, "cursor-2")
        tryVerify(function() { return page.records.length === 3 })
        verify(page.records.some(function(record) { return record.id === "log-3" }))

        // Live follow pauses, resumes and surfaces tail failures while keeping retained rows.
        const follow = findChild(page, "logsFollow")
        compare(follow.text, "Resume")
        follow.activate()
        tryVerify(function() { return page.following === true })
        compare(follow.text, "Pause")
        tryVerify(function() { return api.calls("GET", "/api/admin/logs/entries").length === 9 })
        state.failEntries = true
        page.loadTail()
        tryVerify(function() { return page.tailError.indexOf("Log store unavailable") >= 0 })
        verify(findChild(page, "logsTailError").visible)
        compare(page.records.length, 3)
        state.failEntries = false
        follow.activate()
        wait(0)
        compare(page.following, false)

        // SQL panel posts the query, partial flag and resolved filter.
        findChild(page, "logsSqlToggle").activate()
        wait(0)
        compare(page.sqlMode, true)
        compare(page.following, false)
        const sqlInput = findChild(page, "logsSqlInput")
        sqlInput.text = "SELECT level, count(*) AS records FROM logs GROUP BY level"
        findChild(page, "logsSqlAllowPartial").toggle()
        wait(0)
        findChild(page, "logsSqlRun").activate()
        tryVerify(function() { return !page.sqlLoading && page.sqlResult !== null })
        const sqlCall = api.calls("POST", "/api/admin/logs/query")[0]
        compare(sqlCall.body.sql, "SELECT level, count(*) AS records FROM logs GROUP BY level")
        compare(sqlCall.body.allowPartial, true)
        verify(sqlCall.body.filter !== undefined)
        compare(page.sqlTableRows.length, 2)
        compare(page.sqlTableRows[1][0], "NULL")
        verify(findChild(page, "logsSqlResults").visible)

        state.failSql = true
        sqlInput.text = "SELECT bad FROM logs"
        findChild(page, "logsSqlRun").activate()
        tryVerify(function() { return page.sqlError.indexOf("SQL is not allowed") >= 0 })
        verify(findChild(page, "logsSqlError").visible)

        findChild(page, "logsSqlToggle").activate()
        wait(0)
        compare(page.sqlMode, false)
    }

    function spansResponder(state) {
        const base = [
            { trace_id: "t1", span_id: "s1", parent_span_id: null, operation_name: "GET /api/a", service: "web", kind: "2",
                start_time_us: 1000000, duration_us: 5000, attributes: { "http.response.status_code": 200 }, status_code: "ok",
                status_message: "", file_path: "/src/a.php", line_number: 10 },
            { trace_id: "t1", span_id: "s2", parent_span_id: "s1", operation_name: "SELECT", service: "db", kind: "3",
                start_time_us: 1200000, duration_us: 1000, attributes: { "http.response.status_code": 500 }, status_code: "error",
                status_message: "boom", file_path: null, line_number: null },
            { trace_id: "t2", span_id: "s3", parent_span_id: null, operation_name: "job work", service: "worker", kind: "0",
                start_time_us: 2000000, duration_us: 9000, attributes: {}, status_code: "ok", status_message: "", file_path: null, line_number: null }
        ]
        return function(method, path, body, query) {
            if (method === "GET" && path === "/api/debug/spans") {
                if (state.fail) return testCase.fail(500, "Debug unavailable")
                return testCase.ok(state.spans === null ? base : state.spans)
            }
            if (method === "DELETE" && path === "/api/debug/spans") {
                if (state.failDelete) return testCase.fail(403, "Forbidden")
                state.spans = []
                return testCase.ok({ status: "cleared" })
            }
            return testCase.ok({ data: null })
        }
    }

    function test_spans_filters_trace_inspector_refresh_and_delete() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        const state = { fail: false, failDelete: false, spans: null }
        api.responder = spansResponder(state)
        const auth = createTemporaryObject(superAuthComponent, testCase.Window.window.contentItem)
        const page = createTemporaryObject(spansComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: auth })
        compare(page.routeName, "admin.spans")
        tryVerify(function() { return !page.loading && page.spans.length === 3 && page.loadError.length === 0 })
        compare(api.calls("GET", "/api/debug/spans")[0].query.limit, 500)
        compare(page.filteredSpans.length, 3)
        compare(page.timelineRows.length, 3)
        verify(findChild(page, "spansSummary").text.indexOf("3 of 3 retained spans") === 0)

        // Invalid duration filters visibly block results.
        findChild(page, "spansMinDuration").text = "abc"
        wait(0)
        verify(findChild(page, "spansMinDuration").errorText.length > 0)
        compare(page.filteredSpans.length, 0)
        findChild(page, "spansResetFilters").activate()
        wait(0)
        compare(page.filteredSpans.length, 3)

        // Search, status and service filters.
        findChild(page, "spansSearch").text = "SELECT"
        wait(0)
        compare(page.filteredSpans.length, 1)
        compare(page.filteredSpans[0].span_id, "s2")
        findChild(page, "spansResetFilters").activate()
        wait(0)
        const status = findChild(page, "spansStatus")
        status.selectIndex(1)
        wait(0)
        compare(page.filteredSpans.length, 1)
        compare(page.filteredSpans[0].span_id, "s2")
        findChild(page, "spansResetFilters").activate()
        wait(0)
        const service = findChild(page, "spansService")
        service.selectIndex(2)
        wait(0)
        compare(page.filteredSpans.length, 1)
        compare(page.filteredSpans[0].span_id, "s1")
        findChild(page, "spansResetFilters").activate()
        wait(0)

        // Open trace, inspect a span, then return to the results list.
        page.openTrace(page.spans[0])
        tryVerify(function() { return page.focusedSpan !== null })
        compare(page.timelineRows.length, 2)
        compare(findChild(page, "spanTraceTitle").text, "web: GET /api/a  t1")
        page.toggleSelected(page.spans[1])
        wait(0)
        verify(page.selectedSpan !== null)
        verify(findChild(page, "spansInspectorCard").visible)
        compare(page.selectedSpan.operation_name, "SELECT")
        findChild(page, "spansInspectorClose").activate()
        wait(0)
        verify(page.selectedSpan === null)
        page.backToResults()
        wait(0)
        compare(page.focusedKey, "")
        compare(page.timelineRows.length, 3)

        // Live toggle.
        const live = findChild(page, "spansLiveToggle")
        compare(live.text, "Live")
        live.activate()
        wait(0)
        compare(page.live, true)
        compare(live.text, "Pause")
        live.activate()
        wait(0)
        compare(page.live, false)

        // Eviction notice when a retained span disappears from the snapshot.
        page.openTrace(page.spans[0])
        wait(0)
        // Replace the snapshot with only the second trace's span.
        state.spans = [{ trace_id: "t2", span_id: "s3", parent_span_id: null, operation_name: "job work", service: "worker",
            kind: "0", start_time_us: 2000000, duration_us: 9000, attributes: {}, status_code: "ok",
            status_message: "", file_path: null, line_number: null }]
        findChild(page, "spansRefresh").activate()
        tryVerify(function() { return page.spans.length === 1 && page.focusedKey === "" && page.evicted })
        verify(findChild(page, "spansEvictedNotice").visible)

        // Refresh failure keeps retained spans and shows a warning.
        state.fail = true
        findChild(page, "spansRefresh").activate()
        tryVerify(function() { return page.refreshError.indexOf("Debug unavailable") >= 0 })
        verify(findChild(page, "spansRefreshError").visible)
        compare(page.spans.length, 1)
        state.fail = false
        findChild(page, "spansRefreshError").actionButton.activate()
        tryVerify(function() { return page.refreshError.length === 0 })

        // Delete spans is confirmed and cleared.
        findChild(page, "spansDelete").activate()
        const dialog = findChild(page, "spansDeleteDialog")
        tryVerify(function() { return dialog.opened })
        dialog.confirmButton.activate()
        tryVerify(function() { return page.actionKind === "success" && page.spans.length === 0 })
        compare(api.calls("DELETE", "/api/debug/spans").length, 1)
        verify(findChild(page, "spansActionNotice").visible)
    }

    function partiesResponder(state) {
        const party = {
            publicId: "party-1", kind: "watch_party", hostUserId: "user-host", hostName: "Host User",
            currentItem: { publicId: "item-1", mediaKind: "video", mediaId: "video-1", title: "Example Movie", subtitle: null },
            playbackState: "playing",
            members: [
                { userId: "user-1", name: "Alice", role: "host", state: "following", joinedAt: "2026-12-19T10:00:00Z" },
                { userId: "user-2", name: "Bob", role: "member", state: "stepped_out", joinedAt: "2026-12-19T10:01:00Z" }
            ],
            maxMembers: 8, startedAt: "2026-12-19T10:00:00Z", endedAt: null, endedByAdministrator: false,
            runningSeconds: 600, transcodeSlotsInUse: 2, roomId: "room-1", roomName: "Living room"
        }
        const room = { publicId: "room-1", name: "Living room", ownerUserId: "user-1", ownerName: "Alice",
            runningPartyId: "party-1", createdAt: "2026-12-19T09:00:00Z", updatedAt: "2026-12-19T09:00:00Z" }
        return function(method, path, body, query) {
            if (method === "GET" && path === "/api/admin/parties") {
                if (state.failLoad) return testCase.fail(500, "Parties unavailable")
                return testCase.ok({ data: [party] })
            }
            if (method === "GET" && path === "/api/admin/party-rooms") {
                if (state.failLoad) return testCase.fail(500, "Rooms unavailable")
                return testCase.ok({ data: [room] })
            }
            if (method === "DELETE" && (path === "/api/admin/parties/party-1"
                    || path === "/api/admin/parties/party-1/members/user-1"
                    || path === "/api/admin/party-rooms/room-1")) {
                if (state.failDelete) return testCase.fail(403, "Forbidden")
                return { ok: true, status: 204, data: null, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: false }
            }
            return testCase.ok({ data: null })
        }
    }

    function test_parties_super_gate_end_party_remove_member_and_delete_room() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem)
        const state = { failLoad: false, failDelete: false }
        api.responder = partiesResponder(state)

        const adminAuth = createTemporaryObject(adminAuthComponent, testCase.Window.window.contentItem)
        const denied = createTemporaryObject(partiesComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: adminAuth })
        wait(0)
        compare(denied.routeName, "admin.parties")
        verify(!denied.allowed)
        compare(api.requests.length, 0)
        denied.destroy()

        const auth = createTemporaryObject(superAuthComponent, testCase.Window.window.contentItem)
        const page = createTemporaryObject(partiesComponent, testCase.Window.window.contentItem, { client: clientOf(api), auth: auth })
        tryVerify(function() { return !page.partiesLoading && page.parties.length === 1
            && !page.roomsLoading && page.rooms.length === 1 })
        compare(api.calls("GET", "/api/admin/parties").length, 1)
        compare(api.calls("GET", "/api/admin/party-rooms").length, 1)
        verify(findChild(page, "partyCard-party-1") !== null)
        verify(findChild(page, "partyRoomRow-room-1") !== null)

        const dialog = findChild(page, "partiesConfirmDialog")

        tryVerify(function() { return findChild(page, "partyEndButton-party-1") !== null })
        // End party.
        findChild(page, "partyEndButton-party-1").activate()
        tryVerify(function() { return dialog.opened })
        compare(dialog.title, "End party?")
        dialog.confirmButton.activate()
        tryVerify(function() { return page.actionKind === "success" && page.actionMessage === "Party ended."
            && !page.partiesLoading && !page.roomsLoading })
        compare(api.calls("DELETE", "/api/admin/parties/party-1").length, 1)

        // Remove member.
        tryVerify(function() { return findChild(page, "partyRemoveMember-user-1") !== null })
        findChild(page, "partyRemoveMember-user-1").activate()
        tryVerify(function() { return dialog.opened })
        verify(dialog.message.indexOf("Alice") >= 0)
        dialog.confirmButton.activate()
        tryVerify(function() { return page.actionMessage.indexOf("Member removed") >= 0
            && !page.partiesLoading && !page.roomsLoading })
        compare(api.calls("DELETE", "/api/admin/parties/party-1/members/user-1").length, 1)

        // Delete room.
        findChild(page, "partyRoomDelete-room-1").activate()
        tryVerify(function() { return dialog.opened })
        compare(dialog.title, "Delete party room?")
        dialog.confirmButton.activate()
        tryVerify(function() { return page.actionMessage.indexOf("Party room deleted") >= 0
            && !page.partiesLoading && !page.roomsLoading })
        compare(api.calls("DELETE", "/api/admin/party-rooms/room-1").length, 1)

        // Refusal is shown and lists refresh.
        state.failDelete = true
        findChild(page, "partyEndButton-party-1").activate()
        tryVerify(function() { return dialog.opened })
        dialog.confirmButton.activate()
        tryVerify(function() { return page.actionKind === "error" && page.actionMessage.indexOf("Forbidden") >= 0
            && !page.partiesLoading && !page.roomsLoading })
        verify(findChild(page, "partiesActionNotice").messageText.text.indexOf("Forbidden") >= 0)

        // Load failures have retry actions.
        state.failLoad = true
        state.failDelete = false
        findChild(page, "partiesRefresh").activate()
        tryVerify(function() { return page.partiesError.indexOf("Parties unavailable") >= 0
            && page.roomsError.indexOf("Rooms unavailable") >= 0 })
        verify(findChild(page, "partiesLoadError").visible)
        verify(findChild(page, "partyRoomsLoadError").visible)
        state.failLoad = false
        findChild(page, "partiesLoadError").actionButton.activate()
        findChild(page, "partyRoomsLoadError").actionButton.activate()
        tryVerify(function() { return page.partiesError.length === 0 && page.roomsError.length === 0
            && page.parties.length === 1 && page.rooms.length === 1 })
    }
}
