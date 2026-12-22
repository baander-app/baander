import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import "ops"
import "logs"

/**
 * The log workspace of a super admin: messages of any number of channels and sources in one list that follows the
 * server, an inspector for one message, and read-only SQL. The filter is in the query of the route.
 */
OpsPage {
    id: root
    routeName: "admin.logs"
    title: "Logs"
    subtitle: "Server logs, retained snapshots, live sampling and read-only SQL."
    iconName: "admin"
    requiresSuperAdmin: true

    /** The parts of the page exist; its first bindings run before that. */
    property bool completed: false
    property bool started: false
    property bool following: true
    property bool sqlMode: false

    /** What the messages are limited to; `since` and `until` count for the range "custom". */
    property var filter: root.readFilter("")
    property string filterError: ""
    /** The filter that the shown messages came from. */
    property string shownFilter: ""

    readonly property alias records: logs.records
    readonly property alias limited: logs.limited
    readonly property alias sourcesData: sourcesRead.value
    readonly property alias sourcesLoading: sourcesRead.loading
    property var snapshot: null
    property string nextCursor: ""
    /** The filter of the first page with its times resolved, as the cursor of the older pages needs it. */
    property var historyFilter: null
    property bool entriesLoading: false
    property bool loadingOlder: false
    property string entriesError: ""
    property string tailError: ""
    property var historyCoverage: []
    property var tailCoverage: null
    /** More messages came between two samples than one sample holds. */
    property bool tailSkipped: false
    /** Counts the reads of the list, so the answer to one that a later read replaced is dropped. */
    property int generation: 0

    property string selectedRecordId: ""
    property var selectedRecord: null
    property bool detailLoading: false
    property string detailError: ""

    readonly property alias sqlLoading: sqlPanel.loading
    readonly property alias sqlError: sqlPanel.errorText
    readonly property alias sqlResult: sqlPanel.result
    readonly property alias sqlTableRows: sqlPanel.rows

    readonly property int pageSize: 200
    readonly property var minutesOf: ({
        "5m": 5, "15m": 15, "30m": 30, "1h": 60, "3h": 180, "6h": 360, "12h": 720, "1w": 10080, "1mo": 0, "1y": 0
    })
    readonly property var channels: {
        const known = root.sourcesData ? root.sourcesData.channels || [] : []
        return Array.from(new Set(known.concat(root.filter.channels))).sort((a, b) => a.localeCompare(b))
    }
    readonly property var coverage: root.historyCoverage.concat(root.tailCoverage ? [root.tailCoverage] : [])
    readonly property var coverageReasons: root.coverage.reduce((all, report) => all.concat(report.reasons || []), [])
        .concat(root.tailSkipped
            ? ["Live sampling exceeded " + root.pageSize + " records; reload history to inspect the skipped interval."] : [])

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }
    AdminLogModel { id: logs }

    DesktopLiveRead {
        id: sourcesRead
        api: root.effectiveApi
        path: root.allowed ? "/api/admin/logs/sources" : ""
        families: ["admin-runtime"]
        sampleInterval: 5000
        held: !root.following || root.sqlMode
    }

    DesktopLiveReload {
        families: ["admin-runtime"]
        sampleInterval: 5000
        held: !root.following || root.sqlMode || root.entriesLoading || !root.started
        reload: done => root.loadTail(done)
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        function onRouteChanged() {
            // The page still hears of the route that leaves it.
            if (root.selfNavigating || root.router.path !== "/admin/logs") return
            const next = root.readFilter(root.router.queryString)
            if (JSON.stringify(next) !== JSON.stringify(root.filter)) root.showFilter(next)
        }
    }

    Component.onCompleted: {
        root.completed = true
        root.start()
    }
    onAllowedChanged: root.start()

    function start() {
        if (root.started || !root.completed || !root.allowed) return
        root.started = true
        sourcesRead.load()
        root.showFilter(root.readFilter(root.router ? root.router.queryString || "" : ""))
    }

    /** The filter of a route. A name that repeats, such as `channel`, holds one value each time. */
    function readFilter(queryString) {
        const values = {}
        for (const pair of queryString.split("&")) {
            const at = pair.indexOf("=")
            if (at < 1) continue
            const name = decodeURIComponent(pair.slice(0, at))
            const value = decodeURIComponent(pair.slice(at + 1).replace(/\+/g, " "))
            if (value.length > 0) values[name] = (values[name] || []).concat([value])
        }
        const first = name => values[name] ? values[name][0] : ""
        const custom = first("range") === "custom" || first("since").length > 0 || first("until").length > 0
        return {
            timeRange: root.minutesOf[first("range")] !== undefined ? first("range") : (custom ? "custom" : "all"),
            sources: values.source || [],
            level: first("level"),
            channels: values.channel || [],
            search: first("search"),
            correlationId: first("correlationId"),
            since: first("since"),
            until: first("until")
        }
    }

    function routeOf(filter) {
        const pairs = []
        const add = (name, value) => { if (value.length > 0) pairs.push(name + "=" + encodeURIComponent(value)) }
        if (filter.timeRange !== "all") add("range", filter.timeRange)
        filter.sources.forEach(source => add("source", source))
        add("level", filter.level)
        filter.channels.forEach(channel => add("channel", channel))
        for (const name of ["search", "correlationId", "since", "until"]) add(name, filter[name])
        return "/admin/logs" + (pairs.length > 0 ? "?" + pairs.join("&") : "")
    }

    /** Puts a filter into the controls and reads its messages. */
    function showFilter(filter) {
        root.filter = filter
        searchField.text = filter.search
        correlationField.text = filter.correlationId
        sinceField.text = filter.since
        untilField.text = filter.until
        levelField.value = filter.level
        rangeField.value = filter.timeRange
        root.applyFilters()
    }

    /** Takes over what the controls hold, and the `changes` of one that was just used. */
    function applyFilters(changes) {
        typing.stop()
        const custom = rangeField.value === "custom"
        const next = Object.assign({}, root.filter, {
            timeRange: rangeField.value,
            level: levelField.value,
            search: searchField.text.trim(),
            correlationId: correlationField.text.trim(),
            since: custom ? sinceField.text.trim() : "",
            until: custom ? untilField.text.trim() : ""
        }, changes || {})
        root.filterError = root.problemOf(next)
        if (root.filterError.length > 0) return
        root.filter = next
        root.showRoute(root.routeOf(next))
        if (!root.sqlMode) root.reloadHistory()
    }

    function clearFilters() { root.showFilter(root.readFilter("")) }

    function problemOf(filter) {
        const since = filter.since.length > 0 ? Date.parse(filter.since) : 0
        const until = filter.until.length > 0 ? Date.parse(filter.until) : Infinity
        if (isNaN(since)) return "Since must be a valid ISO date/time."
        if (isNaN(until)) return "Until must be a valid ISO date/time."
        return since > until ? "Since must be before or equal to Until." : ""
    }

    /** The filter as the server takes it: a range such as "1h" becomes the times that it has now. */
    function resolve(filter) {
        let since = filter.since.length > 0 ? new Date(filter.since).toISOString() : ""
        let until = filter.until.length > 0 ? new Date(filter.until).toISOString() : ""
        const minutes = root.minutesOf[filter.timeRange]
        if (minutes !== undefined) {
            const now = new Date()
            until = now.toISOString()
            since = (minutes > 0 ? new Date(now.getTime() - minutes * 60000)
                : root.monthsBefore(now, filter.timeRange === "1y" ? 12 : 1)).toISOString()
        }
        return {
            sources: filter.sources,
            levels: filter.level.length > 0 ? [filter.level] : [],
            channels: filter.channels,
            search: filter.search,
            correlationId: filter.correlationId,
            since: since,
            until: until
        }
    }

    /** The same day in an earlier month, or its last day where that month is shorter. */
    function monthsBefore(date, months) {
        const first = new Date(date.getTime())
        first.setUTCDate(1)
        first.setUTCMonth(first.getUTCMonth() - months)
        const days = new Date(Date.UTC(first.getUTCFullYear(), first.getUTCMonth() + 1, 0)).getUTCDate()
        first.setUTCDate(Math.min(date.getUTCDate(), days))
        return first
    }

    function entryQuery(filter, cursor) {
        const query = { limit: root.pageSize, order: "desc" }
        if (filter.sources.length > 0) query.sources = filter.sources.join(",")
        if (filter.levels.length > 0) query.levels = filter.levels.join(",")
        if (filter.channels.length > 0) query["channels[]"] = filter.channels
        for (const name of ["search", "correlationId", "since", "until"]) {
            if (filter[name].length > 0) query[name] = filter[name]
        }
        if (cursor.length > 0) query.cursor = cursor
        return query
    }

    function reloadHistory(pause) {
        if (pause === true) root.following = false
        const generation = ++root.generation
        root.closeInspector()
        logs.reset()
        root.historyFilter = root.resolve(root.filter)
        root.shownFilter = JSON.stringify(root.filter)
        root.historyCoverage = []
        root.tailCoverage = null
        root.tailSkipped = false
        root.nextCursor = ""
        root.entriesError = ""
        root.tailError = ""
        root.loadingOlder = false
        root.entriesLoading = true
        net.get("/api/admin/logs/entries", root.entryQuery(root.historyFilter, ""), function(response) {
            if (generation !== root.generation) return
            root.entriesLoading = false
            if (response && response.ok) root.takePage(fmt.payload(response))
            else root.entriesError = fmt.apiError(response)
        })
    }

    function loadOlder() {
        if (root.nextCursor.length === 0 || root.loadingOlder) return
        root.following = false
        const generation = root.generation
        root.loadingOlder = true
        root.entriesError = ""
        net.get("/api/admin/logs/entries", root.entryQuery(root.historyFilter, root.nextCursor), function(response) {
            if (generation !== root.generation) return
            root.loadingOlder = false
            if (response && response.ok) root.takePage(fmt.payload(response))
            else root.entriesError = fmt.apiError(response)
        })
    }

    /** One page of the history, whose cursor leads to the next older one. */
    function takePage(page) {
        logs.merge(page.items || [])
        root.snapshot = page.snapshot || null
        root.historyCoverage = root.historyCoverage.concat(page.coverage ? [page.coverage] : [])
        root.nextCursor = page.nextCursor ? String(page.nextCursor) : ""
    }

    function loadTail(done) {
        const generation = root.generation
        const filter = root.resolve(root.filter)
        net.get("/api/admin/logs/entries", root.entryQuery(filter, ""), function(response) {
            const wanted = generation === root.generation && root.following && !root.sqlMode
            const answered = !!response && response.ok
            if (wanted) {
                root.tailError = answered ? "" : fmt.apiError(response)
                if (answered) root.takeTail(fmt.payload(response), filter)
            }
            if (done) done(wanted && answered)
        })
    }

    function takeTail(page, filter) {
        const items = page.items || []
        const atTop = messages.list.atYBeginning
        const shown = logs.count
        const added = logs.merge(items)
        if (shown > 0 && items.length === root.pageSize && added === items.length) root.tailSkipped = true
        // A view of the last minutes moves on with them.
        if (root.minutesOf[root.filter.timeRange] !== undefined) logs.dropBefore(Date.parse(filter.since))
        if (atTop) messages.list.positionViewAtBeginning()
        root.snapshot = page.snapshot || null
        root.tailCoverage = page.coverage || null
    }

    function toggleFollowing() {
        root.following = !root.following
        if (root.following) root.loadTail()
    }

    function toggleSqlMode() {
        root.sqlMode = !root.sqlMode
        root.following = !root.sqlMode
        if (root.sqlMode) return
        if (root.shownFilter !== JSON.stringify(root.filter)) root.reloadHistory()
        else root.loadTail()
    }

    function selectRecord(record) {
        root.selectedRecordId = record.id
        root.selectedRecord = record
        root.detailError = ""
        root.detailLoading = true
        detailDelay.restart()
    }

    function loadDetail() {
        const id = root.selectedRecordId
        net.get("/api/admin/logs/entries/" + encodeURIComponent(id), {}, function(response) {
            if (id !== root.selectedRecordId) return
            root.detailLoading = false
            if (!response || !response.ok) root.detailError = fmt.apiError(response)
            else if (fmt.payload(response)) root.selectedRecord = fmt.payload(response)
        })
    }

    function closeInspector() {
        detailDelay.stop()
        if (root.selectedRecord !== null && inspector.activeFocus) messages.list.forceActiveFocus()
        root.selectedRecordId = ""
        root.selectedRecord = null
        root.detailLoading = false
        root.detailError = ""
    }

    // A held arrow key passes many messages; only the one it stops at is read in full.
    Timer { id: detailDelay; interval: 150; onTriggered: root.loadDetail() }

    Timer {
        id: typing
        interval: 300
        onTriggered: {
            if (searchField.text.trim() !== root.filter.search || correlationField.text.trim() !== root.filter.correlationId)
                root.applyFilters()
        }
    }

    Flow {
        id: toolbar
        x: 16
        y: 10
        width: parent.width - 32
        spacing: 8

        DesktopTextField {
            id: searchField
            objectName: "logsSearch"
            width: Math.min(230, parent.width)
            placeholderText: "Search messages"
            onTextChanged: typing.restart()
            onAccepted: root.applyFilters()
        }
        DesktopComboBox {
            id: levelField
            objectName: "logsLevel"
            width: 130
            options: [{ label: "All levels", value: "" }].concat(
                ["debug", "info", "notice", "warning", "error", "critical", "alert", "emergency"]
                    .map(level => ({ label: level, value: level })))
            onOptionSelected: root.applyFilters()
        }
        OpsCheckMenu {
            objectName: "logsChannels"
            allText: "All channels"
            values: root.channels
            chosen: root.filter.channels
            onPicked: chosen => root.applyFilters({ channels: chosen })
        }
        DesktopTextField {
            id: correlationField
            objectName: "logsCorrelation"
            width: 175
            placeholderText: "Correlation ID"
            onTextChanged: typing.restart()
            onAccepted: root.applyFilters()
        }
        DesktopComboBox {
            id: rangeField
            objectName: "logsTimeRange"
            width: 130
            value: "all"
            options: [
                { label: "All time", value: "all" },
                { label: "Custom", value: "custom" },
                { label: "5 minutes", value: "5m" },
                { label: "15 minutes", value: "15m" },
                { label: "30 minutes", value: "30m" },
                { label: "1 hour", value: "1h" },
                { label: "3 hours", value: "3h" },
                { label: "6 hours", value: "6h" },
                { label: "12 hours", value: "12h" },
                { label: "1 week", value: "1w" },
                { label: "1 month", value: "1mo" },
                { label: "1 year", value: "1y" }
            ]
            // A custom range counts once its times are applied.
            onOptionSelected: value => { if (value !== "custom") root.applyFilters() }
        }
        DesktopTextField {
            id: sinceField
            objectName: "logsSince"
            visible: rangeField.value === "custom"
            width: 190
            placeholderText: "Since (ISO)"
            onAccepted: root.applyFilters()
        }
        DesktopTextField {
            id: untilField
            objectName: "logsUntil"
            visible: rangeField.value === "custom"
            width: 190
            placeholderText: "Until (ISO)"
            onAccepted: root.applyFilters()
        }
        DesktopButton {
            objectName: "logsApply"
            text: "Apply"
            size: "sm"
            variant: "secondary"
            onClicked: root.applyFilters()
        }
        DesktopButton {
            objectName: "logsClear"
            text: "Clear"
            size: "sm"
            variant: "ghost"
            onClicked: root.clearFilters()
        }
        DesktopButton {
            objectName: "logsFollow"
            text: root.following ? "Pause" : "Resume"
            size: "sm"
            variant: root.following ? "secondary" : "outline"
            iconName: root.following ? "pause" : "play"
            enabled: !root.sqlMode
            onClicked: root.toggleFollowing()
        }
        DesktopButton {
            objectName: "logsSqlToggle"
            text: root.sqlMode ? "Messages" : "SQL query"
            size: "sm"
            variant: root.sqlMode ? "secondary" : "outline"
            onClicked: root.toggleSqlMode()
        }
    }

    Rectangle {
        id: divider
        y: toolbar.y + toolbar.height + 10
        width: parent.width
        height: 1
        color: DesktopTheme.color.border
    }

    RowLayout {
        anchors.top: divider.bottom
        anchors.bottom: parent.bottom
        width: parent.width
        spacing: 0

        Rectangle {
            Layout.fillHeight: true
            Layout.preferredWidth: Math.min(232, parent.width * 0.35)
            color: DesktopTheme.color.card

            AdminLogSources {
                anchors.fill: parent
                read: sourcesRead
                chosen: root.filter.sources
                onPicked: chosen => root.applyFilters({ sources: chosen })
            }
        }

        ColumnLayout {
            Layout.fillWidth: true
            Layout.fillHeight: true
            Layout.margins: 12
            spacing: 8

            OpsNotice {
                objectName: "logsFilterError"
                Layout.fillWidth: true
                text: root.filterError
                kind: "error"
            }

            DesktopText {
                objectName: "logsStatus"
                Layout.fillWidth: true
                text: (root.following && !root.sqlMode ? "Following" : "Paused") + " · " + root.records.length + " messages"
                    + (root.limited ? " · View limit reached; narrow your filters" : "")
                    + (root.snapshot ? " · Snapshot " + fmt.dateTime(root.snapshot.createdAt) : "")
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            AdminLogCoverage {
                objectName: "logsCoverage"
                Layout.fillWidth: true
                title: "Message collection issues"
                complete: !root.tailSkipped && root.coverage.every(report => report.complete !== false)
                groups: [{ title: "", reasons: root.coverageReasons }]
            }

            AdminLogSqlPanel {
                id: sqlPanel
                Layout.fillWidth: true
                Layout.fillHeight: true
                visible: root.sqlMode
                api: root.effectiveApi
                filterOf: () => {
                    root.applyFilters()
                    return root.filterError.length > 0 ? null : root.resolve(root.filter)
                }
            }

            OpsNotice {
                objectName: "logsEntriesError"
                Layout.fillWidth: true
                visible: !root.sqlMode && text.length > 0
                text: root.entriesError.length > 0 ? "Message history unavailable: " + root.entriesError : ""
                kind: "error"
                actionText: "Retry"
                // The pages that did load stay, and the cursor still leads to the next one.
                onActionActivated: root.nextCursor.length > 0 ? root.loadOlder() : root.reloadHistory()
            }

            OpsNotice {
                objectName: "logsTailError"
                Layout.fillWidth: true
                visible: root.following && !root.sqlMode && text.length > 0
                text: root.tailError.length > 0 ? "Live collection unavailable: " + root.tailError : ""
                kind: "warning"
                actionText: "Retry"
                onActionActivated: root.loadTail()
            }

            AdminLogMessages {
                id: messages
                Layout.fillWidth: true
                Layout.fillHeight: true
                Layout.minimumHeight: 100
                visible: !root.sqlMode
                logs: logs
                selectedId: root.selectedRecordId
                search: root.filter.search
                emptyText: root.entriesLoading ? "Loading messages..."
                    : (root.entriesError.length > 0 ? "" : "No messages match these filters.")
                onSelected: record => root.selectRecord(record)
                onCloseRequested: root.closeInspector()
            }

            Flow {
                Layout.fillWidth: true
                visible: !root.sqlMode
                spacing: 8
                DesktopButton {
                    objectName: "logsReloadHistory"
                    text: "Reload history"
                    size: "sm"
                    variant: "ghost"
                    iconName: "refresh"
                    onClicked: root.reloadHistory(true)
                }
                DesktopButton {
                    objectName: "logsLoadOlder"
                    text: root.loadingOlder ? "Loading older messages..." : "Load older messages"
                    size: "sm"
                    variant: "ghost"
                    enabled: root.nextCursor.length > 0 && !root.loadingOlder && !root.limited
                    onClicked: root.loadOlder()
                }
            }

            AdminLogInspector {
                id: inspector
                objectName: "logsInspectorCard"
                Layout.fillWidth: true
                Layout.preferredHeight: Math.min(viewHeight, root.height * 0.5)
                visible: root.selectedRecord !== null && !root.sqlMode
                record: root.selectedRecord
                loading: root.detailLoading
                errorText: root.detailError
                onCloseRequested: root.closeInspector()
                onRetryRequested: root.loadDetail()
            }
        }
    }
}
