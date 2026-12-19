import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components
import "ops"

/**
 * Super-admin log workspace: source inventory, filtered messages, live follow sampling,
 * record inspector and the read-only SQL query panel.
 */
OpsPage {
    id: root
    routeName: "admin.logs"
    title: "Logs"
    subtitle: "Server logs, retained snapshots, live sampling and read-only SQL."
    iconName: "admin"
    requiresSuperAdmin: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    property bool _started: false
    property bool following: true
    property bool sqlMode: false

    property var sourcesData: null
    property bool sourcesLoading: false
    property string sourcesError: ""
    property var selectedSources: []
    property string selectedLevel: ""
    property string selectedChannel: ""
    property string timeRange: "all"
    property string filterError: ""
    property var appliedFilter: ({ "sources": [], "levels": [], "channels": [], "search": "", "correlationId": "", "since": "", "until": "" })

    property var records: []
    property var snapshot: null
    property var coverage: null
    property string nextCursor: ""
    property bool entriesLoading: false
    property bool loadingOlder: false
    property string entriesError: ""
    property string tailError: ""
    property bool limited: false

    property string selectedRecordId: ""
    property var selectedRecord: null
    property bool detailLoading: false
    property string detailError: ""

    property string sqlText: "SELECT level, count(*) AS records FROM logs GROUP BY level ORDER BY records DESC"
    property bool allowPartial: false
    property bool sqlLoading: false
    property string sqlError: ""
    property var sqlResult: null
    property var sqlLastFilter: null

    readonly property var sourcesItems: root.sourcesData && Array.isArray(root.sourcesData.items) ? root.sourcesData.items : []
    readonly property var sourceCoverage: root.sourcesData ? root.sourcesData.coverage : null
    readonly property var channelChoices: {
        const seen = {}
        const list = []
        const channels = root.sourcesData && Array.isArray(root.sourcesData.channels) ? root.sourcesData.channels : []
        for (let i = 0; i < channels.length; ++i) {
            const value = String(channels[i])
            if (!seen[value]) { seen[value] = true; list.push(value) }
        }
        if (root.selectedChannel.length > 0 && !seen[root.selectedChannel]) list.push(root.selectedChannel)
        list.sort()
        const options = [{ label: "All channels", value: "" }]
        for (let i = 0; i < list.length; ++i) options.push({ label: list[i], value: list[i] })
        return options
    }
    readonly property var sqlTableRows: {
        if (!root.sqlResult || !Array.isArray(root.sqlResult.rows)) return []
        const rows = []
        for (let i = 0; i < root.sqlResult.rows.length; ++i) {
            const sourceRow = root.sqlResult.rows[i] || []
            const converted = []
            for (let j = 0; j < sourceRow.length; ++j) {
                const value = sourceRow[j]
                converted.push(value === null || value === undefined ? "NULL"
                    : (typeof value === "boolean" ? (value ? "true" : "false") : fmt.safeText(String(value))))
            }
            rows.push(converted)
        }
        return rows
    }
    readonly property string coverageText: {
        if (!root.coverage) return ""
        const reasons = Array.isArray(root.coverage.reasons) ? root.coverage.reasons : []
        if (root.coverage.complete !== false && reasons.length === 0) return ""
        return (root.coverage.complete === false ? "Incomplete coverage. " : "") + reasons.join(" · ")
    }

    function start() {
        if (root._started || !root.allowed) return
        root._started = true
        root.loadSources(true)
        root.applyFilters()
    }
    Component.onCompleted: root.start()
    onAllowedChanged: if (root.allowed) root.start()

    function sourceLabel(source) {
        if (!source) return ""
        const name = String(source.name || source.id || "source")
        if (source.kind === "container") return "Container " + name
        return name
    }

    function sourceSubtitle(source) {
        if (!source) return ""
        const parts = [String(source.kind || "source"), String(source.status || "unknown")]
        if (source.service) parts.push(String(source.service))
        if (source.available === false) parts.push("unavailable")
        if (Array.isArray(source.issues) && source.issues.length > 0) parts.push(source.issues.length + " issue(s)")
        return parts.join(" · ")
    }

    function toggleSource(id) {
        const key = String(id)
        const list = root.selectedSources.slice()
        const index = list.indexOf(key)
        if (index >= 0) list.splice(index, 1)
        else list.push(key)
        root.selectedSources = list
        if (!root.sqlMode) root.applyFilters()
        else root.filterError = ""
    }

    function clearSources() {
        root.selectedSources = []
        if (!root.sqlMode) root.applyFilters()
    }

    function loadSources(showLoading) {
        if (!root.allowed) return
        if (showLoading) root.sourcesLoading = true
        root.sourcesError = ""
        net.get("/api/admin/logs/sources", {}, function(response) {
            root.sourcesLoading = false
            if (!response || !response.ok) {
                root.sourcesError = fmt.apiError(response)
                return
            }
            root.sourcesData = fmt.payload(response)
        })
    }

    function _validIso(value) {
        if (value === null || value === undefined || String(value).trim().length === 0) return null
        const date = new Date(String(value))
        return isNaN(date.getTime()) ? null : date.toISOString()
    }

    function _relativeWindow(range, now) {
        if (range === "1mo" || range === "1y") {
            const since = new Date(now.getTime())
            const day = since.getUTCDate()
            since.setUTCDate(1)
            since.setUTCMonth(since.getUTCMonth() - (range === "1y" ? 12 : 1))
            const lastDay = new Date(Date.UTC(since.getUTCFullYear(), since.getUTCMonth() + 1, 0)).getUTCDate()
            since.setUTCDate(Math.min(day, lastDay))
            return { since: since.toISOString(), until: now.toISOString() }
        }
        const minutes = {
            "5m": 5, "15m": 15, "30m": 30, "1h": 60, "3h": 180,
            "6h": 360, "12h": 720, "1w": 10080
        }
        const duration = minutes[range]
        if (!duration) return { since: "", until: "" }
        return { since: new Date(now.getTime() - duration * 60000).toISOString(), until: now.toISOString() }
    }

    function buildCurrentFilter() {
        let since = ""
        let until = ""
        if (root.timeRange === "custom") {
            const sinceRaw = sinceField.text.trim()
            const untilRaw = untilField.text.trim()
            if (sinceRaw.length > 0) {
                since = root._validIso(sinceRaw)
                if (since === null) return { ok: false, error: "Since must be a valid ISO date/time." }
            }
            if (untilRaw.length > 0) {
                until = root._validIso(untilRaw)
                if (until === null) return { ok: false, error: "Until must be a valid ISO date/time." }
            }
            if (since.length > 0 && until.length > 0 && new Date(since).getTime() > new Date(until).getTime())
                return { ok: false, error: "Since must be before or equal to Until." }
        } else if (root.timeRange !== "all" && root.timeRange.length > 0) {
            const window = root._relativeWindow(root.timeRange, new Date())
            since = window.since
            until = window.until
        }
        const filter = {
            sources: root.selectedSources.slice(),
            levels: root.selectedLevel.length > 0 ? [root.selectedLevel] : [],
            channels: root.selectedChannel.length > 0 ? [root.selectedChannel] : [],
            search: searchField.text.trim(),
            correlationId: corrField.text.trim(),
            since: since || "",
            until: until || ""
        }
        return { ok: true, filter: filter, error: "" }
    }

    function entryQuery(filter, cursor) {
        const query = { limit: 200, order: "desc" }
        if (filter.sources.length > 0) query.sources = filter.sources.join(",")
        if (filter.levels.length > 0) query.levels = filter.levels.join(",")
        if (filter.channels.length > 0) {
            const channels = []
            for (let i = 0; i < filter.channels.length; ++i) channels.push(filter.channels[i])
            query["channels[]"] = channels
        }
        if (filter.search.length > 0) query.search = filter.search
        if (filter.correlationId.length > 0) query.correlationId = filter.correlationId
        if (filter.since.length > 0) query.since = filter.since
        if (filter.until.length > 0) query.until = filter.until
        if (cursor && cursor.length > 0) query.cursor = cursor
        return query
    }

    function _sortAndLimit(list) {
        list.sort(function(a, b) {
            const timeA = String(a && a.timestamp ? a.timestamp : "")
            const timeB = String(b && b.timestamp ? b.timestamp : "")
            if (timeA !== timeB) return timeB.localeCompare(timeA)
            return String(b && b.id ? b.id : "").localeCompare(String(a && a.id ? a.id : ""))
        })
        if (list.length > 5000) {
            root.limited = true
            return list.slice(0, 5000)
        }
        root.limited = false
        return list
    }

    function _merge(existing, incoming) {
        const map = {}
        const existingList = Array.isArray(existing) ? existing : []
        const incomingList = Array.isArray(incoming) ? incoming : []
        for (let i = 0; i < existingList.length; ++i) {
            if (existingList[i] && existingList[i].id) map[String(existingList[i].id)] = existingList[i]
        }
        for (let i = 0; i < incomingList.length; ++i) {
            if (incomingList[i] && incomingList[i].id) map[String(incomingList[i].id)] = incomingList[i]
        }
        const merged = []
        const keys = Object.keys(map)
        for (let i = 0; i < keys.length; ++i) merged.push(map[keys[i]])
        return root._sortAndLimit(merged)
    }

    function _recordsForSelection() {
        for (let i = 0; i < root.records.length; ++i) {
            if (root.records[i] && String(root.records[i].id) === root.selectedRecordId) return root.records[i]
        }
        return null
    }

    function applyFilters() {
        const checked = root.buildCurrentFilter()
        if (!checked.ok) {
            root.filterError = checked.error
            return
        }
        root.filterError = ""
        root.appliedFilter = checked.filter
        root.tailError = ""
        if (!root.sqlMode) root.reloadHistory()
    }

    function clearFilters() {
        searchField.text = ""
        corrField.text = ""
        sinceField.text = ""
        untilField.text = ""
        levelField.value = ""
        channelField.value = ""
        root.selectedSources = []
        root.selectedLevel = ""
        root.selectedChannel = ""
        root.timeRange = "all"
        rangeField.value = "all"
        root.filterError = ""
        root.applyFilters()
    }

    function reloadHistory(pause) {
        if (!root.allowed) return
        if (pause === true) root.following = false
        root.selectedRecordId = ""
        root.selectedRecord = null
        root.entriesLoading = true
        root.entriesError = ""
        root.tailError = ""
        const filter = root.appliedFilter
        net.get("/api/admin/logs/entries", root.entryQuery(filter, ""), function(response) {
            root.entriesLoading = false
            if (!response || !response.ok) {
                root.entriesError = fmt.apiError(response)
                return
            }
            const page = fmt.payload(response) || ({})
            const items = Array.isArray(page.items) ? page.items : []
            root.records = root._sortAndLimit(items.slice())
            root.snapshot = page.snapshot || null
            root.coverage = page.coverage || null
            root.nextCursor = page.nextCursor ? String(page.nextCursor) : ""
        })
    }

    function loadOlder() {
        if (root.nextCursor.length === 0 || root.loadingOlder) return
        root.following = false
        root.loadingOlder = true
        root.entriesError = ""
        const cursor = root.nextCursor
        net.get("/api/admin/logs/entries", root.entryQuery(root.appliedFilter, cursor), function(response) {
            root.loadingOlder = false
            if (!response || !response.ok) {
                root.entriesError = fmt.apiError(response)
                return
            }
            const page = fmt.payload(response) || ({})
            const items = Array.isArray(page.items) ? page.items : []
            root.records = root._merge(root.records, items)
            if (page.snapshot) root.snapshot = page.snapshot
            if (page.coverage) root.coverage = page.coverage
            root.nextCursor = page.nextCursor ? String(page.nextCursor) : ""
        })
    }

    function loadTail() {
        if (!root.allowed || !root.following || root.sqlMode || root.entriesLoading) return
        net.get("/api/admin/logs/entries", root.entryQuery(root.appliedFilter, ""), function(response) {
            if (!response || !response.ok) {
                root.tailError = fmt.apiError(response)
                return
            }
            root.tailError = ""
            const page = fmt.payload(response) || ({})
            const items = Array.isArray(page.items) ? page.items : []
            root.records = root._merge(root.records, items)
            if (page.snapshot) root.snapshot = page.snapshot
            if (page.coverage) root.coverage = page.coverage
            root.selectedRecord = root._recordsForSelection()
        })
    }

    function toggleFollowing() {
        root.following = !root.following
        if (root.following) {
            root.tailError = ""
            root.loadTail()
        }
    }

    function toggleSqlMode() {
        root.sqlMode = !root.sqlMode
        if (root.sqlMode) root.following = false
        else {
            root.following = true
            root.loadTail()
        }
    }

    function selectRecord(record) {
        if (!record) return
        root.selectedRecordId = String(record.id)
        root.selectedRecord = record
        root.detailError = ""
        root.detailLoading = true
        net.get("/api/admin/logs/entries/" + encodeURIComponent(String(record.id)), {}, function(response) {
            root.detailLoading = false
            if (!response || !response.ok) {
                root.detailError = fmt.apiError(response)
                return
            }
            const detail = fmt.payload(response)
            if (detail) root.selectedRecord = detail
        })
    }

    function closeInspector() {
        root.selectedRecordId = ""
        root.selectedRecord = null
        root.detailLoading = false
        root.detailError = ""
    }

    function runSql() {
        const sql = sqlInput.text.trim()
        if (sql.length === 0) {
            root.sqlError = "Enter a read-only SQL query."
            return
        }
        const checked = root.buildCurrentFilter()
        if (!checked.ok) {
            root.sqlError = checked.error
            return
        }
        root.appliedFilter = checked.filter
        root.sqlLoading = true
        root.sqlError = ""
        root.sqlLastFilter = checked.filter
        net.post("/api/admin/logs/query", {
            sql: sqlInput.text,
            allowPartial: root.allowPartial,
            filter: checked.filter
        }, {}, function(response) {
            root.sqlLoading = false
            if (!response || !response.ok) {
                root.sqlError = "Query failed: " + fmt.apiError(response)
                return
            }
            root.sqlResult = fmt.payload(response)
        })
    }

    Timer {
        id: followTimer
        interval: 5000
        repeat: true
        running: root.allowed && root.following && !root.sqlMode && !root.entriesLoading
        onTriggered: root.loadTail()
    }

    Item {
        anchors.fill: parent

        Column {
            anchors.fill: parent
            spacing: 0

            Item {
                id: toolbar
                width: parent.width
                height: 96

                Column {
                    x: 16
                    y: 10
                    width: parent.width - 32
                    spacing: 8

                    Row {
                        spacing: 8

                        DesktopTextField {
                            id: searchField
                            objectName: "logsSearch"
                            width: 230
                            placeholderText: "Search messages"
                            onAccepted: root.applyFilters()
                        }

                        DesktopComboBox {
                            id: levelField
                            objectName: "logsLevel"
                            width: 130
                            options: [
                                { label: "All levels", value: "" },
                                { label: "debug", value: "debug" },
                                { label: "info", value: "info" },
                                { label: "notice", value: "notice" },
                                { label: "warning", value: "warning" },
                                { label: "error", value: "error" },
                                { label: "critical", value: "critical" },
                                { label: "alert", value: "alert" },
                                { label: "emergency", value: "emergency" }
                            ]
                            value: ""
                            onOptionSelected: function(value) {
                                root.selectedLevel = value
                                if (!root.sqlMode) root.applyFilters()
                            }
                        }

                        DesktopComboBox {
                            id: channelField
                            objectName: "logsChannel"
                            width: 170
                            options: root.channelChoices
                            value: ""
                            onOptionSelected: function(value) {
                                root.selectedChannel = value
                                if (!root.sqlMode) root.applyFilters()
                            }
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
                    }

                    Row {
                        spacing: 8

                        DesktopTextField {
                            id: corrField
                            objectName: "logsCorrelation"
                            width: 175
                            placeholderText: "Correlation ID"
                            onAccepted: root.applyFilters()
                        }

                        DesktopComboBox {
                            id: rangeField
                            objectName: "logsTimeRange"
                            width: 160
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
                            value: "all"
                            onOptionSelected: function(value) {
                                root.timeRange = value
                                if (value !== "custom") {
                                    if (!root.sqlMode) root.applyFilters()
                                }
                            }
                        }

                        DesktopTextField {
                            id: sinceField
                            objectName: "logsSince"
                            width: 190
                            placeholderText: "Since (ISO)"
                        }

                        DesktopTextField {
                            id: untilField
                            objectName: "logsUntil"
                            width: 190
                            placeholderText: "Until (ISO)"
                        }

                        DesktopButton {
                            objectName: "logsFollow"
                            text: root.following ? "Pause" : "Resume"
                            size: "sm"
                            variant: root.following ? "secondary" : "outline"
                            iconName: root.following ? "pause" : "play"
                            onClicked: root.toggleFollowing()
                        }

                        DesktopButton {
                            objectName: "logsSqlToggle"
                            text: root.sqlMode ? "Messages" : "SQL query"
                            size: "sm"
                            variant: root.sqlMode ? "secondary" : "outline"
                            onClicked: root.toggleSqlMode()
                        }

                        DesktopButton {
                            objectName: "logsReload"
                            text: "Reload"
                            size: "sm"
                            variant: "ghost"
                            iconName: "refresh"
                            onClicked: root.reloadHistory(true)
                        }
                    }
                }
            }

            Rectangle {
                id: toolbarDivider
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
            }

            Row {
                width: parent.width
                height: parent.height - toolbar.height - toolbarDivider.height
                spacing: 0

                Item {
                    width: 232
                    height: parent.height

                    Rectangle {
                        anchors.right: parent.right
                        width: 1
                        height: parent.height
                        color: DesktopTheme.color.border
                    }

                    DesktopScrollArea {
                        anchors.fill: parent
                        anchors.rightMargin: 1

                        Column {
                            x: 12
                            y: 12
                            width: Math.max(0, parent.width - 24)
                            spacing: 6

                            Row {
                                width: parent.width
                                spacing: 6
                                DesktopText {
                                    width: parent.width - 80
                                    text: "Sources" + (root.sourcesData ? " · " + root.sourcesItems.length : "")
                                    typeRole: DesktopTheme.text.label
                                    color: DesktopTheme.color.mutedForeground
                                }
                                DesktopButton {
                                    objectName: "logsAllSources"
                                    text: "All"
                                    size: "sm"
                                    variant: "ghost"
                                    onClicked: root.clearSources()
                                }
                            }

                            Row {
                                visible: root.sourcesLoading
                                spacing: 6
                                DesktopSpinner { width: 14; height: 14 }
                                DesktopText { text: "Loading sources..."; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                            }

                            OpsNotice {
                                width: parent.width
                                visible: root.sourcesError.length > 0
                                text: root.sourcesError.length > 0 ? "Source discovery failed: " + root.sourcesError : ""
                                kind: "error"
                                actionText: "Retry"
                                onActionActivated: root.loadSources(true)
                            }

                            OpsNotice {
                                width: parent.width
                                visible: !!(root.sourceCoverage && (root.sourceCoverage.complete === false
                                    || (root.sourceCoverage.reasons && root.sourceCoverage.reasons.length > 0)))
                                text: root.sourceCoverage
                                    ? (root.sourceCoverage.complete === false ? "Incomplete source inventory. " : "")
                                        + (root.sourceCoverage.reasons || []).join(" · ")
                                    : ""
                                kind: "warning"
                            }

                            DesktopText {
                                visible: !root.sourcesLoading && root.sourcesError.length === 0
                                    && root.sourcesData !== null && root.sourcesItems.length === 0
                                text: "No admitted sources."
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }

                            Repeater {
                                model: root.sourcesItems
                                delegate: DesktopListRow {
                                    objectName: "logSource-" + String(modelData.id)
                                    width: parent.width
                                    title: root.sourceLabel(modelData)
                                    subtitle: root.sourceSubtitle(modelData)
                                    trailingText: root.selectedSources.indexOf(String(modelData.id)) >= 0 ? "✓" : ""
                                    selected: root.selectedSources.indexOf(String(modelData.id)) >= 0
                                    onClicked: root.toggleSource(modelData.id)
                                }
                            }
                        }
                    }
                }

                DesktopScrollArea {
                    width: parent.width - 232
                    height: parent.height

                    Column {
                        x: 16
                        y: 12
                        width: Math.max(0, parent.width - 32)
                        spacing: 8

                        OpsNotice {
                            objectName: "logsFilterError"
                            width: parent.width
                            text: root.filterError
                            kind: "error"
                        }

                        Row {
                            width: parent.width
                            spacing: 12
                            DesktopText {
                                text: root.following && !root.sqlMode ? "Following" : "Paused"
                                typeRole: DesktopTheme.text.caption
                                color: root.following && !root.sqlMode ? DesktopTheme.color.success : DesktopTheme.color.mutedForeground
                            }
                            DesktopText {
                                text: root.records.length + " messages" + (root.limited ? " · View limit reached; narrow your filters" : "")
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }
                            DesktopText {
                                visible: root.snapshot !== null && root.snapshot.createdAt !== undefined
                                text: root.snapshot && root.snapshot.createdAt ? "Snapshot " + fmt.dateTime(root.snapshot.createdAt) : ""
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }
                        }

                        OpsNotice {
                            objectName: "logsCoverage"
                            width: parent.width
                            text: root.coverageText
                            kind: "warning"
                        }

                        // Message mode
                        Column {
                            width: parent.width
                            visible: !root.sqlMode
                            spacing: 8

                            Row {
                                visible: root.entriesLoading
                                spacing: 8
                                DesktopSpinner { width: 14; height: 14 }
                                DesktopText { text: "Loading messages..."; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                            }

                            OpsNotice {
                                objectName: "logsEntriesError"
                                width: parent.width
                                visible: root.entriesError.length > 0
                                text: root.entriesError.length > 0 ? "Message history unavailable: " + root.entriesError : ""
                                kind: "error"
                                actionText: "Retry"
                                onActionActivated: root.reloadHistory()
                            }

                            OpsNotice {
                                objectName: "logsTailError"
                                width: parent.width
                                visible: root.tailError.length > 0
                                text: root.tailError.length > 0 ? "Live collection unavailable: " + root.tailError : ""
                                kind: "warning"
                                actionText: "Retry"
                                onActionActivated: root.loadTail()
                            }

                            Rectangle {
                                width: parent.width
                                height: 360
                                radius: DesktopTheme.radius.md
                                color: DesktopTheme.color.card
                                border.width: 1
                                border.color: DesktopTheme.color.border
                                clip: true

                                Item {
                                    anchors.fill: parent

                                    Row {
                                        id: logsHeader
                                        x: 10
                                        y: 6
                                        width: parent.width - 20
                                        height: 22
                                        DesktopText { width: 105; text: "Time"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                                        DesktopText { width: 80; text: "Level"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                                        DesktopText { width: 120; text: "Source"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                                        DesktopText { width: parent.width - 305; text: "Message"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                                    }

                                    Rectangle {
                                        id: logsHeaderLine
                                        x: 0
                                        y: 30
                                        width: parent.width
                                        height: 1
                                        color: DesktopTheme.color.border
                                    }

                                    ListView {
                                        id: logsList
                                        objectName: "logsMessagesList"
                                        anchors.left: parent.left
                                        anchors.right: parent.right
                                        anchors.top: logsHeaderLine.bottom
                                        anchors.bottom: parent.bottom
                                        clip: true
                                        spacing: 0
                                        model: root.records
                                        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                                        delegate: Rectangle {
                                            readonly property bool isSelected: String(modelData.id) === root.selectedRecordId
                                            width: logsList.width
                                            height: 30
                                            color: isSelected ? DesktopTheme.color.primary : "transparent"

                                            Rectangle {
                                                anchors.left: parent.left
                                                anchors.right: parent.right
                                                anchors.bottom: parent.bottom
                                                height: 1
                                                color: DesktopTheme.color.border
                                                opacity: 0.5
                                            }

                                            Row {
                                                anchors.fill: parent
                                                anchors.leftMargin: 10
                                                anchors.rightMargin: 10
                                                spacing: 0
                                                DesktopText {
                                                    width: 105
                                                    anchors.verticalCenter: parent.verticalCenter
                                                    text: modelData.timestamp ? String(modelData.timestamp).slice(11, 23) : "Unknown"
                                                    typeRole: DesktopTheme.text.caption
                                                    font.family: DesktopTheme.font.mono
                                                    color: isSelected ? DesktopTheme.color.primaryForeground : DesktopTheme.color.mutedForeground
                                                    elide: Text.ElideRight
                                                }
                                                DesktopText {
                                                    width: 80
                                                    anchors.verticalCenter: parent.verticalCenter
                                                    text: String(modelData.level || "")
                                                    typeRole: DesktopTheme.text.caption
                                                    font.family: DesktopTheme.font.mono
                                                    color: isSelected ? DesktopTheme.color.primaryForeground : DesktopTheme.color.foreground
                                                    elide: Text.ElideRight
                                                }
                                                DesktopText {
                                                    width: 120
                                                    anchors.verticalCenter: parent.verticalCenter
                                                    text: String(modelData.service || modelData.node || "")
                                                    typeRole: DesktopTheme.text.caption
                                                    font.family: DesktopTheme.font.mono
                                                    color: isSelected ? DesktopTheme.color.primaryForeground : DesktopTheme.color.mutedForeground
                                                    elide: Text.ElideRight
                                                }
                                                DesktopText {
                                                    width: parent.width - 305
                                                    anchors.verticalCenter: parent.verticalCenter
                                                    text: fmt.safeText(String(modelData.message || ""))
                                                    typeRole: DesktopTheme.text.caption
                                                    font.family: DesktopTheme.font.mono
                                                    color: isSelected ? DesktopTheme.color.primaryForeground : DesktopTheme.color.foreground
                                                    elide: Text.ElideRight
                                                }
                                            }

                                            MouseArea {
                                                anchors.fill: parent
                                                onClicked: root.selectRecord(modelData)
                                            }
                                        }
                                    }

                                    DesktopText {
                                        anchors.centerIn: parent
                                        visible: !root.entriesLoading && root.entriesError.length === 0 && root.records.length === 0
                                        text: "No messages match these filters."
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.mutedForeground
                                    }
                                }
                            }

                            Row {
                                spacing: 8
                                DesktopButton {
                                    objectName: "logsReloadHistory"
                                    text: "Reload history"
                                    size: "sm"
                                    variant: "ghost"
                                    onClicked: root.reloadHistory(true)
                                }
                                DesktopButton {
                                    objectName: "logsLoadOlder"
                                    text: root.loadingOlder ? "Loading older messages..." : "Load older messages"
                                    size: "sm"
                                    variant: "ghost"
                                    enabled: root.nextCursor.length > 0 && !root.loadingOlder
                                    onClicked: root.loadOlder()
                                }
                            }

                            DesktopCard {
                                objectName: "logsInspectorCard"
                                width: parent.width
                                visible: root.selectedRecord !== null
                                title: "Log message"

                                Column {
                                    width: parent.width
                                    spacing: 8

                                    Row {
                                        spacing: 8
                                        DesktopButton {
                                            objectName: "logsInspectorClose"
                                            text: "Close inspector"
                                            size: "sm"
                                            variant: "ghost"
                                            onClicked: root.closeInspector()
                                        }
                                        DesktopText {
                                            visible: root.detailLoading
                                            text: "Loading full record..."
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            anchors.verticalCenter: parent.verticalCenter
                                        }
                                    }

                                    OpsNotice {
                                        width: parent.width
                                        visible: root.detailError.length > 0
                                        text: root.detailError.length > 0 ? "Failed to load full record: " + root.detailError : ""
                                        kind: "error"
                                        actionText: "Retry"
                                        onActionActivated: if (root.selectedRecord) root.selectRecord(root.selectedRecord)
                                    }

                                    DesktopText {
                                        objectName: "logsInspectorMessage"
                                        width: parent.width
                                        text: root.selectedRecord ? fmt.safeText(String(root.selectedRecord.message || "")) : ""
                                        typeRole: DesktopTheme.text.bodySm
                                        font.family: DesktopTheme.font.mono
                                        color: DesktopTheme.color.foreground
                                        wrapMode: Text.WrapAnywhere
                                        elide: Text.ElideNone
                                    }

                                    OpsNotice {
                                        width: parent.width
                                        visible: !!(root.selectedRecord && root.selectedRecord.truncated)
                                        text: root.selectedRecord && root.selectedRecord.truncated
                                            ? "This record reached the retained size limit." : ""
                                        kind: "warning"
                                    }

                                    Grid {
                                        width: parent.width
                                        columns: 2
                                        columnSpacing: 16
                                        rowSpacing: 6
                                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Time"; value: root.selectedRecord ? String(root.selectedRecord.timestamp || "—") : ""; mono: true }
                                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Level"; value: root.selectedRecord ? String(root.selectedRecord.level || "") : "" }
                                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Node"; value: root.selectedRecord ? String(root.selectedRecord.node || "—") : ""; mono: true }
                                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Service"; value: root.selectedRecord ? String(root.selectedRecord.service || "—") : "" }
                                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Stream"; value: root.selectedRecord ? String(root.selectedRecord.stream || "—") : "" }
                                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Channel"; value: root.selectedRecord ? String(root.selectedRecord.channel || "—") : "" }
                                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Correlation ID"; value: root.selectedRecord ? String(root.selectedRecord.correlationId || "—") : ""; mono: true }
                                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Source ID"; value: root.selectedRecord ? String(root.selectedRecord.sourceId || "—") : ""; mono: true }
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: "Context"
                                        typeRole: DesktopTheme.text.label
                                        color: DesktopTheme.color.mutedForeground
                                    }
                                    DesktopText {
                                        width: parent.width
                                        text: root.selectedRecord ? fmt.safeText(fmt.json(root.selectedRecord.context)) : ""
                                        typeRole: DesktopTheme.text.caption
                                        font.family: DesktopTheme.font.mono
                                        color: DesktopTheme.color.mutedForeground
                                        wrapMode: Text.WrapAnywhere
                                        elide: Text.ElideNone
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: "Extra fields"
                                        typeRole: DesktopTheme.text.label
                                        color: DesktopTheme.color.mutedForeground
                                    }
                                    DesktopText {
                                        width: parent.width
                                        text: root.selectedRecord ? fmt.safeText(fmt.json(root.selectedRecord.extra)) : ""
                                        typeRole: DesktopTheme.text.caption
                                        font.family: DesktopTheme.font.mono
                                        color: DesktopTheme.color.mutedForeground
                                        wrapMode: Text.WrapAnywhere
                                        elide: Text.ElideNone
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: "Raw record"
                                        typeRole: DesktopTheme.text.label
                                        color: DesktopTheme.color.mutedForeground
                                    }
                                    DesktopText {
                                        width: parent.width
                                        text: root.selectedRecord ? fmt.safeText(String(root.selectedRecord.raw || "")) : ""
                                        typeRole: DesktopTheme.text.caption
                                        font.family: DesktopTheme.font.mono
                                        color: DesktopTheme.color.foreground
                                        wrapMode: Text.WrapAnywhere
                                        elide: Text.ElideNone
                                    }
                                }
                            }
                        }

                        // SQL mode
                        Column {
                            width: parent.width
                            visible: root.sqlMode
                            spacing: 8

                            DesktopTextArea {
                                id: sqlInput
                                objectName: "logsSqlInput"
                                width: parent.width
                                height: 150
                                label: "Read-only SQL · selected sources and filters"
                                text: root.sqlText
                            }

                            Row {
                                spacing: 8
                                DesktopCheckBox {
                                    objectName: "logsSqlAllowPartial"
                                    text: "Allow an incomplete snapshot"
                                    checked: false
                                    onToggled: function(checked) { root.allowPartial = checked }
                                }
                                DesktopButton {
                                    objectName: "logsSqlRun"
                                    text: root.sqlLoading ? "Running..." : "Run query"
                                    size: "sm"
                                    variant: "primary"
                                    enabled: sqlInput.text.trim().length > 0 && !root.sqlLoading
                                    onClicked: root.runSql()
                                }
                            }

                            Row {
                                visible: root.sqlLoading
                                spacing: 8
                                DesktopSpinner { width: 14; height: 14 }
                                DesktopText { text: "Querying a bounded log snapshot..."; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                            }

                            OpsNotice {
                                objectName: "logsSqlError"
                                width: parent.width
                                visible: root.sqlError.length > 0
                                text: root.sqlError
                                kind: "error"
                                actionText: "Retry"
                                onActionActivated: root.runSql()
                            }

                            Column {
                                width: parent.width
                                visible: root.sqlResult !== null && !root.sqlLoading
                                spacing: 6

                                DesktopText {
                                    width: parent.width
                                    text: root.sqlResult
                                        ? "Snapshot " + String(root.sqlResult.snapshot ? root.sqlResult.snapshot.id : "")
                                            + " · " + (root.sqlResult.snapshot ? fmt.dateTime(root.sqlResult.snapshot.createdAt) : "")
                                            + " · " + (root.sqlResult.coverage && root.sqlResult.coverage.complete === false ? "Incomplete snapshot" : "Complete coverage")
                                            + (root.sqlResult.truncated ? " · Result limit reached" : "")
                                        : ""
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    wrapMode: Text.WordWrap
                                    elide: Text.ElideNone
                                }

                                OpsNotice {
                                    width: parent.width
                                    visible: !!(root.sqlResult && root.sqlResult.coverage
                                        && (root.sqlResult.coverage.complete === false
                                            || (root.sqlResult.coverage.reasons && root.sqlResult.coverage.reasons.length > 0)))
                                    text: root.sqlResult && root.sqlResult.coverage
                                        ? (root.sqlResult.coverage.complete === false ? "Incomplete coverage. " : "")
                                            + (root.sqlResult.coverage.reasons || []).join(" · ")
                                        : ""
                                    kind: "warning"
                                }

                                DesktopTable {
                                    objectName: "logsSqlResults"
                                    width: parent.width
                                    height: Math.max(160, Math.min(360, root.sqlTableRows.length * 36 + 44))
                                    columns: root.sqlResult && Array.isArray(root.sqlResult.columns) ? root.sqlResult.columns : []
                                    rows: root.sqlTableRows
                                    emptyText: "No rows returned."
                                }
                            }
                        }

                        Item { width: 1; height: 16 }
                    }
                }
            }
        }
    }
}
