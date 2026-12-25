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

    property bool following: true
    property bool sqlMode: false

    /** What the messages are limited to; `since` and `until` count for the range "custom". */
    property var filter: root.readFilter("")
    property string filterError: ""
    /** The filter of the messages that are shown. */
    property var shownFilter: root.filter

    readonly property alias records: logs.records
    readonly property bool limited: root.collection.limited === true
    readonly property alias sourcesData: sourcesRead.value
    readonly property alias sourcesLoading: sourcesRead.loading
    /** What is known of the collection that the shown messages came from. */
    readonly property var collection: entriesRead.state && entriesRead.state.value ? entriesRead.state.value : ({})
    readonly property var snapshot: root.collection.snapshot || null
    readonly property alias entriesLoading: entriesRead.loading
    readonly property alias loadingOlder: entriesRead.loadingMore
    readonly property string entriesError: entriesRead.errorMessage || entriesRead.moreError
    readonly property alias tailError: entriesRead.refreshError

    property string selectedRecordId: ""
    /** The message of the list, until all of it is read. */
    property var listedRecord: null
    /** The message that is read in full. */
    property string readRecordId: ""
    readonly property bool detailed: root.readRecordId === root.selectedRecordId
    readonly property var selectedRecord: root.detailed && !detailRead.loading && detailRead.value
        ? detailRead.value : root.listedRecord
    readonly property bool detailLoading: detailDelay.running || detailRead.loading
    readonly property string detailError: root.detailed ? detailRead.errorMessage : ""

    readonly property alias sqlLoading: sqlPanel.loading
    readonly property alias sqlError: sqlPanel.errorText
    readonly property alias sqlResult: sqlPanel.result
    readonly property alias sqlTableRows: sqlPanel.rows

    readonly property var ranges: [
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
    readonly property var channels: {
        const known = root.sourcesData ? root.sourcesData.channels : []
        return Array.from(new Set(known.concat(root.filter.channels))).sort((a, b) => a.localeCompare(b))
    }

    OpsFormat { id: fmt }
    AdminLogModel { id: logs }
    ClientActions { id: actions; client: root.client }

    ClientRead {
        id: sourcesRead
        client: root.client
        name: "adminLogs.sources"
        active: root.allowed
        held: !root.following || root.sqlMode
    }

    ClientRead {
        id: entriesRead
        client: root.client
        name: "adminLogs.entries"
        parameters: root.shownFilter
        active: root.allowed
        held: !root.following || root.sqlMode
        onStateChanged: root.showChange(entriesRead.state.change)
    }

    ClientRead {
        id: detailRead
        client: root.client
        name: root.readRecordId.length > 0 ? "adminLogs.entry" : ""
        parameters: ({ id: root.readRecordId })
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

    Component.onCompleted: root.showFilter(root.readFilter(root.router ? root.router.queryString || "" : ""))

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
        const range = root.ranges.some(option => option.value === first("range")) ? first("range") : "all"
        return {
            range: range === "all" && (first("since").length > 0 || first("until").length > 0) ? "custom" : range,
            sources: values.source || [],
            levels: (values.level || []).slice(0, 1),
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
        if (filter.range !== "all") add("range", filter.range)
        filter.sources.forEach(source => add("source", source))
        filter.levels.forEach(level => add("level", level))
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
        levelField.value = filter.levels[0] || ""
        rangeField.value = filter.range
        root.applyFilters()
    }

    /** Takes over what the controls hold, and the `changes` of one that was just used. */
    function applyFilters(changes) {
        typing.stop()
        const custom = rangeField.value === "custom"
        const next = Object.assign({}, root.filter, {
            range: rangeField.value,
            levels: levelField.value.length > 0 ? [levelField.value] : [],
            search: searchField.text.trim(),
            correlationId: correlationField.text.trim(),
            since: custom ? sinceField.text.trim() : "",
            until: custom ? untilField.text.trim() : ""
        }, changes || {})
        actions.call("adminLogs.checkFilter", next, answer => root.filterError = answer.error)
        if (root.filterError.length > 0) return
        root.filter = next
        root.showRoute(root.routeOf(next))
        if (!root.sqlMode) root.reloadHistory()
    }

    function clearFilters() { root.showFilter(root.readFilter("")) }

    function reloadHistory() {
        root.closeInspector()
        root.shownFilter = root.filter
        entriesRead.retry()
    }

    function loadOlder() {
        root.following = false
        entriesRead.more()
    }

    function loadTail() { entriesRead.refresh() }

    function showChange(change) {
        const atTop = messages.list.atYBeginning
        logs.apply(change)
        if (atTop) messages.list.positionViewAtBeginning()
    }

    function toggleFollowing() { root.following = !root.following }

    function toggleSqlMode() {
        root.sqlMode = !root.sqlMode
        root.following = !root.sqlMode
        if (!root.sqlMode && JSON.stringify(root.shownFilter) !== JSON.stringify(root.filter)) root.reloadHistory()
    }

    function selectRecord(record) {
        root.selectedRecordId = record.id
        root.listedRecord = record
        detailDelay.restart()
    }

    function closeInspector() {
        detailDelay.stop()
        if (root.selectedRecord !== null && inspector.activeFocus) messages.list.forceActiveFocus()
        root.selectedRecordId = ""
        root.listedRecord = null
        root.readRecordId = ""
    }

    // A held arrow key passes many messages; only the one it stops at is read in full.
    Timer { id: detailDelay; interval: 150; onTriggered: root.readRecordId = root.selectedRecordId }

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
            accessibleName: "Level"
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
            accessibleName: "Time range"
            width: 130
            value: "all"
            options: root.ranges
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
                complete: root.collection.complete !== false
                groups: [{ title: "", reasons: root.collection.reasons || [] }]
            }

            AdminLogSqlPanel {
                id: sqlPanel
                Layout.fillWidth: true
                Layout.fillHeight: true
                visible: root.sqlMode
                client: root.client
                filterOf: () => {
                    root.applyFilters()
                    return root.filterError.length > 0 ? null : root.filter
                }
            }

            OpsNotice {
                objectName: "logsEntriesError"
                Layout.fillWidth: true
                visible: !root.sqlMode && text.length > 0
                text: root.entriesError.length > 0 ? "Message history unavailable: " + root.entriesError : ""
                kind: "error"
                actionText: "Retry"
                // What did load stays, and the older messages are asked for again.
                onActionActivated: entriesRead.moreError.length > 0 ? root.loadOlder() : root.reloadHistory()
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
                    onClicked: {
                        root.following = false
                        root.reloadHistory()
                    }
                }
                DesktopButton {
                    objectName: "logsLoadOlder"
                    text: root.loadingOlder ? "Loading older messages..." : "Load older messages"
                    size: "sm"
                    variant: "ghost"
                    enabled: !entriesRead.complete && !root.loadingOlder && !root.limited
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
                onRetryRequested: detailRead.retry()
            }
        }
    }
}
