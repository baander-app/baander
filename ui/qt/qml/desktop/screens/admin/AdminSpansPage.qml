import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components
import "ops"

/** Super-admin trace span workspace: filters, timeline rows, trace waterfall and inspector. */
OpsPage {
    id: root
    routeName: "admin.spans"
    title: "Spans"
    subtitle: "Retained request traces, timelines and span inspection."
    iconName: "admin"
    requiresSuperAdmin: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    property bool _started: false
    property var spans: []
    property bool loading: false
    property string loadError: ""
    property bool refreshing: false
    property string refreshError: ""
    property bool live: false
    property bool deleting: false
    property string actionMessage: ""
    property string actionKind: "info"
    property bool deleteOpen: false

    property string searchText: ""
    property string serviceFilter: ""
    property string statusFilter: "all"
    property string minDurationText: ""
    property string maxDurationText: ""
    property string sortMode: "newest"

    property string focusedKey: ""
    property string selectedKey: ""
    property bool evicted: false

    readonly property var services: {
        const seen = {}
        const list = []
        for (let i = 0; i < root.spans.length; ++i) {
            const service = String(root.spans[i] && root.spans[i].service ? root.spans[i].service : "")
            if (service.length > 0 && !seen[service]) { seen[service] = true; list.push(service) }
        }
        if (root.serviceFilter.length > 0 && !seen[root.serviceFilter]) list.push(root.serviceFilter)
        list.sort()
        return list
    }
    readonly property var serviceOptions: {
        const options = [{ label: "All services", value: "" }]
        for (let i = 0; i < root.services.length; ++i) options.push({ label: root.services[i], value: root.services[i] })
        return options
    }
    readonly property var filterComputation: root._computeFiltered()
    readonly property var filteredSpans: root.filterComputation.rows
    readonly property string validationError: root.filterComputation.error
    readonly property var focusedSpan: root._findSpan(root.focusedKey)
    readonly property var selectedSpan: root._findSpan(root.selectedKey)
    readonly property var timelineRows: root.focusedSpan !== null
        ? root._traceRows(root.focusedSpan.trace_id)
        : root._overviewRows(root.filteredSpans)

    readonly property string spanSummary: root.focusedSpan !== null
        ? "Trace " + String(root.focusedSpan.trace_id)
        : (root.filteredSpans.length + " of " + root.spans.length + " retained spans")

    function start() {
        if (root._started || !root.allowed) return
        root._started = true
        root.refreshSpans(true)
    }
    Component.onCompleted: root.start()
    onAllowedChanged: if (root.allowed) root.start()

    onSpansChanged: {
        if (root.focusedKey.length > 0 && root._findSpan(root.focusedKey) === null) {
            root.focusedKey = ""
            root.selectedKey = ""
            root.evicted = true
        } else if (root.selectedKey.length > 0 && root._findSpan(root.selectedKey) === null) {
            root.selectedKey = ""
        }
    }

    function spanKey(span) {
        if (!span) return ""
        return String(span.trace_id || "") + ":" + String(span.span_id || "")
    }

    function _findSpan(key) {
        if (!key || key.length === 0) return null
        for (let i = 0; i < root.spans.length; ++i) {
            if (root.spanKey(root.spans[i]) === key) return root.spans[i]
        }
        return null
    }

    function spanHttpStatus(span) {
        if (!span || !span.attributes) return null
        const value = span.attributes["http.response.status_code"]
        return typeof value === "number" || typeof value === "string" ? String(value) : null
    }

    function isErrorSpan(span) {
        if (!span) return false
        const status = root.spanHttpStatus(span)
        return String(span.status_code || "").toLowerCase() === "error"
            || (status !== null && Number(status) >= 400)
    }

    function _parseDurationMs(text) {
        const trimmed = String(text || "").trim()
        if (trimmed.length === 0) return { value: null, error: "" }
        const ms = Number(trimmed)
        if (!isFinite(ms) || ms < 0) {
            return { value: null, error: "Enter a finite duration of zero or more milliseconds." }
        }
        return { value: ms * 1000, error: "" }
    }

    function _computeFiltered() {
        const errors = []
        const min = root._parseDurationMs(root.minDurationText)
        if (min.error.length > 0) errors.push("Minimum duration: " + min.error)
        const max = root._parseDurationMs(root.maxDurationText)
        if (max.error.length > 0) errors.push("Maximum duration: " + max.error)
        if (min.value !== null && max.value !== null && min.value > max.value)
            errors.push("Maximum duration must be at least the minimum duration.")
        if (errors.length > 0) return { rows: [], error: errors.join(" ") }
        const text = root.searchText.trim().toLowerCase()
        const output = []
        for (let i = 0; i < root.spans.length; ++i) {
            const span = root.spans[i]
            if (!span) continue
            if (root.serviceFilter.length > 0 && String(span.service || "") !== root.serviceFilter) continue
            if (root.statusFilter === "error" && !root.isErrorSpan(span)) continue
            if (root.statusFilter === "non-error" && root.isErrorSpan(span)) continue
            if (min.value !== null && Number(span.duration_us) < min.value) continue
            if (max.value !== null && Number(span.duration_us) > max.value) continue
            if (text.length > 0) {
                const haystack = [
                    String(span.operation_name || ""), String(span.service || ""),
                    String(span.trace_id || ""), String(span.span_id || ""),
                    String(span.parent_span_id || ""), fmt.json(span.attributes || {})
                ].join(" ").toLowerCase()
                if (haystack.indexOf(text) < 0) continue
            }
            output.push(span)
        }
        output.sort(function(a, b) {
            if (root.sortMode === "slowest" && Number(a.duration_us) !== Number(b.duration_us))
                return Number(b.duration_us) - Number(a.duration_us)
            const startDiff = Number(b.start_time_us) - Number(a.start_time_us)
            if (startDiff !== 0) return startDiff
            const traceDiff = String(a.trace_id || "").localeCompare(String(b.trace_id || ""))
            if (traceDiff !== 0) return traceDiff
            return String(a.span_id || "").localeCompare(String(b.span_id || ""))
        })
        return { rows: output, error: "" }
    }

    function _overviewRows(list) {
        const result = []
        if (!list || list.length === 0) return result
        let start = Number(list[0].start_time_us)
        let end = start + Number(list[0].duration_us || 0)
        for (let i = 1; i < list.length; ++i) {
            start = Math.min(start, Number(list[i].start_time_us))
            end = Math.max(end, Number(list[i].start_time_us) + Number(list[i].duration_us || 0))
        }
        const total = Math.max(0, end - start)
        for (let i = 0; i < list.length; ++i) {
            const span = list[i]
            const duration = Number(span.duration_us || 0)
            const offset = Number(span.start_time_us) - start
            result.push({
                key: root.spanKey(span),
                span: span,
                depth: 0,
                missingParent: false,
                offsetPercent: total === 0 ? 0 : offset / total * 100,
                widthPercent: total === 0 ? 0 : Math.max(duration / total * 100, 0.4),
                durationUs: duration
            })
        }
        return result
    }

    function _traceRows(traceId) {
        const members = []
        for (let i = 0; i < root.spans.length; ++i) {
            if (String(root.spans[i].trace_id || "") === String(traceId)) members.push(root.spans[i])
        }
        members.sort(function(a, b) {
            const startDiff = Number(a.start_time_us) - Number(b.start_time_us)
            if (startDiff !== 0) return startDiff
            return String(a.span_id || "").localeCompare(String(b.span_id || ""))
        })
        if (members.length === 0) return []
        const byId = {}
        for (let i = 0; i < members.length; ++i) byId[String(members[i].span_id)] = members[i]
        let start = Number(members[0].start_time_us)
        let end = start + Number(members[0].duration_us || 0)
        for (let i = 1; i < members.length; ++i) {
            start = Math.min(start, Number(members[i].start_time_us))
            end = Math.max(end, Number(members[i].start_time_us) + Number(members[i].duration_us || 0))
        }
        const total = Math.max(0, end - start)
        const rows = []
        for (let i = 0; i < members.length; ++i) {
            const span = members[i]
            let depth = 0
            let parent = span.parent_span_id
            let guard = 0
            while (parent && byId[String(parent)] && guard < 12) {
                depth += 1
                parent = byId[String(parent)].parent_span_id
                guard += 1
            }
            const duration = Number(span.duration_us || 0)
            const offset = Number(span.start_time_us) - start
            rows.push({
                key: root.spanKey(span),
                span: span,
                depth: depth,
                missingParent: span.parent_span_id !== null && span.parent_span_id !== undefined && !byId[String(span.parent_span_id)],
                offsetPercent: total === 0 ? 0 : offset / total * 100,
                widthPercent: total === 0 ? 0 : Math.max(duration / total * 100, 0.4),
                durationUs: duration
            })
        }
        return rows
    }

    function _durationText(us) {
        const value = Number(us)
        if (!isFinite(value)) return "—"
        if (value > 0 && value < 100) return (value / 1000).toFixed(3) + " ms"
        return (value / 1000).toFixed(1) + " ms"
    }

    function _spanTime(us) {
        const value = Number(us)
        if (!isFinite(value)) return String(us)
        const ms = Math.floor(value / 1000)
        const date = new Date(ms)
        if (isNaN(date.getTime())) return String(us) + " µs since epoch"
        return date.toISOString().slice(0, 19).replace("T", " ") + "." + String(Math.floor(value % 1000)).padStart(3, "0")
    }

    function _indent(depth) {
        let text = ""
        for (let i = 0; i < depth; ++i) text += "  "
        return text
    }

    function _attributeText(value) {
        if (typeof value === "string") return value
        return fmt.json(value)
    }

    function refreshSpans(reset) {
        if (!root.allowed) return
        if (reset === true) root.loading = true
        else root.refreshing = true
        root.loadError = ""
        root.refreshError = ""
        net.get("/api/debug/spans", { limit: 500 }, function(response) {
            root.loading = false
            root.refreshing = false
            if (!response || !response.ok) {
                const message = fmt.apiError(response)
                if (root.spans.length > 0 && root._started) root.refreshError = message
                else root.loadError = message
                return
            }
            const data = fmt.payload(response)
            root.evicted = false
            root.spans = Array.isArray(data) ? data : []
        })
    }

    function openTrace(span) {
        if (!span) return
        root.focusedKey = root.spanKey(span)
        root.selectedKey = ""
        root.evicted = false
    }

    function backToResults() {
        root.focusedKey = ""
        root.selectedKey = ""
    }

    function toggleSelected(span) {
        if (!span) return
        const key = root.spanKey(span)
        root.selectedKey = root.selectedKey === key ? "" : key
    }

    function resetFilters() {
        searchField.text = ""
        serviceField.value = ""
        statusField.value = "all"
        minField.text = ""
        maxField.text = ""
        sortField.value = "newest"
        root.searchText = ""
        root.serviceFilter = ""
        root.statusFilter = "all"
        root.minDurationText = ""
        root.maxDurationText = ""
        root.sortMode = "newest"
    }

    function deleteSpans() {
        root.deleting = true
        root.actionMessage = ""
        net.remove("/api/debug/spans", {}, function(response) {
            root.deleting = false
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to delete spans: " + fmt.apiError(response)
                return
            }
            root.spans = []
            root.focusedKey = ""
            root.selectedKey = ""
            root.evicted = false
            root.actionKind = "success"
            root.actionMessage = "Recorded spans deleted."
        })
    }

    Timer {
        interval: 5000
        repeat: true
        running: root.allowed && root.live && !root.loading
        onTriggered: root.refreshSpans(false)
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 16
            width: Math.max(0, parent.width - 48)
            spacing: 10

            Row {
                spacing: 8
                DesktopButton {
                    objectName: "spansLiveToggle"
                    text: root.live ? "Pause" : "Live"
                    size: "sm"
                    variant: root.live ? "secondary" : "outline"
                    onClicked: root.live = !root.live
                }
                DesktopButton {
                    objectName: "spansRefresh"
                    text: root.refreshing ? "Refreshing..." : "Refresh"
                    size: "sm"
                    variant: "ghost"
                    enabled: !root.refreshing
                    onClicked: root.refreshSpans(true)
                }
                DesktopButton {
                    objectName: "spansDelete"
                    text: root.deleting ? "Deleting..." : "Delete Spans"
                    size: "sm"
                    variant: "destructive"
                    enabled: !root.deleting
                    onClicked: root.deleteOpen = true
                }
                DesktopButton {
                    visible: root.focusedKey.length > 0
                    text: "Back to results"
                    size: "sm"
                    variant: "secondary"
                    onClicked: root.backToResults()
                }
            }

            OpsNotice {
                objectName: "spansActionNotice"
                width: parent.width
                text: root.actionMessage
                kind: root.actionKind
            }

            Row {
                visible: root.loading
                spacing: 8
                DesktopSpinner { width: 16; height: 16 }
                DesktopText { text: "Loading spans..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
            }

            OpsNotice {
                objectName: "spansLoadError"
                width: parent.width
                visible: root.loadError.length > 0
                text: root.loadError.length > 0 ? "Failed to load spans: " + root.loadError : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: root.refreshSpans(true)
            }

            OpsNotice {
                objectName: "spansRefreshError"
                width: parent.width
                visible: root.refreshError.length > 0
                text: root.refreshError.length > 0
                    ? "Failed to refresh spans: " + root.refreshError + " Showing the last retained snapshot." : ""
                kind: "warning"
                actionText: "Retry"
                onActionActivated: root.refreshSpans(false)
            }

            OpsNotice {
                objectName: "spansEvictedNotice"
                width: parent.width
                text: root.evicted ? "The selected span is no longer retained." : ""
                kind: "warning"
            }

            OpsNotice {
                objectName: "spansFilterError"
                width: parent.width
                text: root.validationError
                kind: "error"
            }

            // Filters
            Column {
                width: parent.width
                spacing: 6
                visible: root.focusedKey.length === 0

                Flow {
                    width: parent.width
                    spacing: 8
                    DesktopTextField {
                        id: searchField
                        objectName: "spansSearch"
                        width: 220
                        placeholderText: "Search spans"
                    }
                    DesktopComboBox {
                        id: serviceField
                        objectName: "spansService"
                        width: 170
                        options: root.serviceOptions
                        value: ""
                        onOptionSelected: function(value) {
                            root.serviceFilter = value
                        }
                    }
                    DesktopComboBox {
                        id: statusField
                        objectName: "spansStatus"
                        width: 150
                        options: [
                            { label: "All statuses", value: "all" },
                            { label: "Error", value: "error" },
                            { label: "Non-error", value: "non-error" }
                        ]
                        value: "all"
                        onOptionSelected: function(value) { root.statusFilter = value }
                    }
                    DesktopTextField {
                        id: minField
                        objectName: "spansMinDuration"
                        width: 150
                        placeholderText: "Min duration (ms)"
                    }
                    DesktopTextField {
                        id: maxField
                        objectName: "spansMaxDuration"
                        width: 150
                        placeholderText: "Max duration (ms)"
                    }
                }

                Flow {
                    width: parent.width
                    spacing: 8
                    DesktopComboBox {
                        id: sortField
                        objectName: "spansSort"
                        width: 140
                        options: [
                            { label: "Newest", value: "newest" },
                            { label: "Slowest", value: "slowest" }
                        ]
                        value: "newest"
                        onOptionSelected: function(value) { root.sortMode = value }
                    }
                    DesktopButton {
                        objectName: "spansApplyFilters"
                        text: "Apply filters"
                        size: "sm"
                        variant: "secondary"
                        onClicked: {
                            root.searchText = searchField.text
                            root.minDurationText = minField.text
                            root.maxDurationText = maxField.text
                        }
                    }
                    DesktopButton {
                        objectName: "spansResetFilters"
                        text: "Reset filters"
                        size: "sm"
                        variant: "ghost"
                        onClicked: root.resetFilters()
                    }
                }
            }

            Row {
                width: parent.width
                spacing: 10
                DesktopText {
                    objectName: "spansSummary"
                    text: root.spanSummary
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.foreground
                }
                DesktopText {
                    text: root.live ? "Live updates enabled." : "Snapshot paused. Refresh to load new spans, or enable Live."
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
            }

            Rectangle {
                width: parent.width
                height: 380
                radius: DesktopTheme.radius.lg
                color: DesktopTheme.color.card
                border.width: 1
                border.color: DesktopTheme.color.border
                clip: true

                Item {
                    anchors.fill: parent

                    Row {
                        id: timelineHeader
                        x: 12
                        y: 8
                        width: parent.width - 24
                        height: 24
                        DesktopText { width: 320; text: "Service & Operation"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                        DesktopText { width: parent.width - 420; text: "Timeline"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                        DesktopText { width: 100; text: "Duration"; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground; horizontalAlignment: Text.AlignRight }
                    }

                    Rectangle {
                        id: timelineHeaderLine
                        y: 34
                        width: parent.width
                        height: 1
                        color: DesktopTheme.color.border
                    }

                    ListView {
                        id: timelineList
                        objectName: "spansTimelineList"
                        anchors.left: parent.left
                        anchors.right: parent.right
                        anchors.top: timelineHeaderLine.bottom
                        anchors.bottom: parent.bottom
                        clip: true
                        model: root.timelineRows
                        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

                        delegate: Rectangle {
                            readonly property var span: modelData.span
                            readonly property bool isSelected: String(modelData.key) === root.selectedKey
                            width: timelineList.width
                            height: 34
                            color: isSelected ? DesktopTheme.color.highlight : "transparent"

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
                                anchors.leftMargin: 12
                                anchors.rightMargin: 12
                                spacing: 8

                                DesktopText {
                                    width: 320
                                    anchors.verticalCenter: parent.verticalCenter
                                    text: root._indent(Math.min(8, modelData.depth)) + String(span.service || "?") + " · " + String(span.operation_name || "?")
                                        + (root.isErrorSpan(span) ? " · ERROR" : "")
                                        + (modelData.missingParent ? " · missing parent" : "")
                                    typeRole: DesktopTheme.text.bodySm
                                    color: root.isErrorSpan(span) ? DesktopTheme.color.destructive : DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }

                                Item {
                                    width: Math.max(100, parent.width - 420)
                                    height: parent.height
                                    Rectangle {
                                        x: parent.width * Math.min(100, Math.max(0, modelData.offsetPercent)) / 100
                                        width: Math.max(2, parent.width * Math.min(100, Math.max(0, modelData.widthPercent)) / 100)
                                        height: 12
                                        y: (parent.height - height) / 2
                                        radius: 3
                                        color: root.isErrorSpan(span) ? DesktopTheme.color.destructive : DesktopTheme.color.primary
                                    }
                                }

                                DesktopText {
                                    width: 100
                                    anchors.verticalCenter: parent.verticalCenter
                                    horizontalAlignment: Text.AlignRight
                                    text: root._durationText(modelData.durationUs)
                                    typeRole: DesktopTheme.text.caption
                                    mono: true
                                    color: root.isErrorSpan(span) ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
                                }
                            }

                            MouseArea {
                                anchors.fill: parent
                                onClicked: {
                                    if (root.focusedKey.length > 0) root.toggleSelected(modelData.span)
                                    else root.openTrace(modelData.span)
                                }
                            }
                        }
                    }

                    DesktopText {
                        anchors.centerIn: parent
                        visible: !root.loading && root.loadError.length === 0 && root.refreshError.length === 0
                            && root.validationError.length === 0 && root.timelineRows.length === 0
                        text: root.focusedKey.length > 0 ? "No spans in this trace."
                            : (root.spans.length === 0 ? "No spans recorded."
                                : (root.validationError.length > 0 ? "Correct the duration filters to show results."
                                    : "No spans match the current filters."))
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }
                }
            }

            DesktopCard {
                objectName: "spansInspectorCard"
                width: parent.width
                visible: root.selectedSpan !== null
                title: "Span inspector"

                Column {
                    width: parent.width
                    spacing: 8

                    Row {
                        spacing: 10
                        DesktopText {
                            text: root.selectedSpan ? String(root.selectedSpan.operation_name || "") : ""
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.foreground
                        }
                        DesktopButton {
                            objectName: "spansInspectorClose"
                            text: "Close inspector"
                            size: "sm"
                            variant: "ghost"
                            onClicked: root.selectedKey = ""
                        }
                    }

                    Grid {
                        width: parent.width
                        columns: 2
                        columnSpacing: 16
                        rowSpacing: 6
                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Service"; value: root.selectedSpan ? String(root.selectedSpan.service || "") : "" }
                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Operation"; value: root.selectedSpan ? String(root.selectedSpan.operation_name || "") : "" }
                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Trace ID"; value: root.selectedSpan ? String(root.selectedSpan.trace_id || "") : ""; mono: true }
                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Span ID"; value: root.selectedSpan ? String(root.selectedSpan.span_id || "") : ""; mono: true }
                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Parent span ID"; value: root.selectedSpan && root.selectedSpan.parent_span_id ? String(root.selectedSpan.parent_span_id) : "None"; mono: true }
                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Kind"; value: root.selectedSpan ? String(root.selectedSpan.kind || "") : "" }
                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Start time"; value: root.selectedSpan ? root._spanTime(root.selectedSpan.start_time_us) : ""; mono: true }
                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Duration"; value: root.selectedSpan ? root._durationText(root.selectedSpan.duration_us) + " (" + String(root.selectedSpan.duration_us) + " µs)" : "" }
                        OpsKeyValue { width: (parent.width - 16) / 2; label: "HTTP status"; value: root.selectedSpan ? (root.spanHttpStatus(root.selectedSpan) || "None") : "" }
                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Telemetry status"; value: root.selectedSpan ? String(root.selectedSpan.status_code || "") : "" }
                        OpsKeyValue { width: (parent.width - 16) / 2; label: "Status message"; value: root.selectedSpan && root.selectedSpan.status_message ? String(root.selectedSpan.status_message) : "None" }
                        OpsKeyValue {
                            width: (parent.width - 16) / 2
                            label: "Source"
                            value: root.selectedSpan ? (root.selectedSpan.file_path === null || root.selectedSpan.file_path === undefined
                                ? "Not available"
                                : String(root.selectedSpan.file_path) + (root.selectedSpan.line_number !== null && root.selectedSpan.line_number !== undefined ? ":" + String(root.selectedSpan.line_number) : "")) : ""
                            mono: true
                        }
                    }

                    DesktopText {
                        text: "Attributes"
                        typeRole: DesktopTheme.text.label
                        color: DesktopTheme.color.mutedForeground
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.selectedSpan !== null && (!root.selectedSpan.attributes || Object.keys(root.selectedSpan.attributes).length === 0)
                        text: "No attributes recorded."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    Column {
                        width: parent.width
                        spacing: 4
                        Repeater {
                            model: root.selectedSpan && root.selectedSpan.attributes ? Object.keys(root.selectedSpan.attributes) : []
                            delegate: Row {
                                width: parent.width
                                spacing: 10
                                DesktopText {
                                    width: 200
                                    text: String(modelData)
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                                DesktopText {
                                    width: parent.width - 210
                                    text: root.selectedSpan && root.selectedSpan.attributes
                                        ? root._attributeText(root.selectedSpan.attributes[modelData]) : ""
                                    typeRole: DesktopTheme.text.caption
                                    mono: true
                                    color: DesktopTheme.color.foreground
                                    wrapMode: Text.WrapAnywhere
                                    elide: Text.ElideNone
                                }
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 12 }
        }
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "spansDeleteDialog"
        title: "Delete recorded spans?"
        message: "All retained spans will be removed. This cannot be undone."
        confirmText: root.deleting ? "Deleting..." : "Delete Spans"
        danger: true
        onAccepted: {
            root.deleteOpen = false
            root.deleteSpans()
        }
        onRejected: root.deleteOpen = false
    }

    Connections {
        target: root
        function onDeleteOpenChanged() {
            if (root.deleteOpen && !deleteDialog.opened) deleteDialog.open()
            else if (!root.deleteOpen && deleteDialog.opened) deleteDialog.close()
        }
    }
}
