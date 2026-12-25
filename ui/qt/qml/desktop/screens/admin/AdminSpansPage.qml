import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import "ops"
import "spans"

/** The recorded spans of a super admin: a filtered list, and the waterfall and inspector of one trace. */
OpsPage {
    id: root
    routeName: "admin.spans"
    title: "Spans"
    subtitle: "Retained request traces, timelines and span inspection."
    iconName: "admin"
    requiresSuperAdmin: true

    readonly property alias spans: spansRead.rows
    readonly property alias loading: spansRead.loading
    readonly property alias loadError: spansRead.errorMessage
    readonly property alias refreshing: spansRead.refreshing
    readonly property alias refreshError: spansRead.refreshError
    property bool live: false
    readonly property alias deleting: actions.busy
    property string actionMessage: ""
    property string actionKind: "info"

    /** The span that opened the trace that is shown. */
    property string focusedKey: ""
    property string selectedKey: ""
    property bool evicted: false

    readonly property var services: Array.from(new Set(root.spans.map(span => String(span.service))
        .concat(serviceField.value.length > 0 ? [serviceField.value] : []))).sort((a, b) => a.localeCompare(b))
    /** What the two duration fields limit the list to, in microseconds, with what is wrong with them. */
    property var durations: ({ min: null, max: null, minError: "", maxError: "", valid: true })
    readonly property alias minText: minField.text
    readonly property alias maxText: maxField.text
    readonly property var filteredSpans: root.durations.valid ? root.matching() : []
    readonly property var focusedSpan: root.spanOf(root.focusedKey)
    readonly property var selectedSpan: root.spanOf(root.selectedKey)
    readonly property var timeline: root.focusedSpan !== null
        ? spanFormat.trace(root.spans, root.focusedSpan.trace_id) : spanFormat.timeline(root.filteredSpans)
    readonly property alias timelineRows: waterfall.visibleRows

    AdminSpanFormat { id: spanFormat }
    ClientActions { id: actions; client: root.client }
    ClientRead {
        id: spansRead
        client: root.client
        name: "adminSpans.list"
        parameters: ({ limit: 500 })
        active: root.allowed
        held: !root.live || root.deleting
    }

    onMinTextChanged: root.checkDurations()
    onMaxTextChanged: root.checkDurations()

    // Looks the spans up itself: this can run before the bindings on `spans`.
    onSpansChanged: {
        root.evicted = root.focusedKey.length > 0 && root.spanOf(root.focusedKey) === null
        if (root.evicted) root.backToResults()
        else if (root.spanOf(root.selectedKey) === null) root.selectedKey = ""
    }

    function spanOf(key) { return root.spans.find(span => span.key === key) || null }

    function checkDurations() {
        actions.call("adminSpans.checkDurations", { min: root.minText, max: root.maxText }, answer => {
            if (answer.ok) root.durations = answer.value
        })
    }

    function matching() {
        const text = searchField.text.trim().toLowerCase()
        const found = root.spans.filter(span => {
            const us = Number(span.duration_us)
            if (serviceField.value.length > 0 && span.service !== serviceField.value) return false
            if (statusField.value !== "all" && span.isError !== (statusField.value === "error")) return false
            if (root.durations.min !== null && us < root.durations.min) return false
            if (root.durations.max !== null && us > root.durations.max) return false
            return text.length === 0 || [span.operation_name, span.service, span.trace_id, span.span_id,
                span.parent_span_id || "", JSON.stringify(span.attributes)].join(" ").toLowerCase().indexOf(text) >= 0
        })
        const slowest = sortField.value === "slowest"
        return found.sort((a, b) => (slowest ? Number(b.duration_us) - Number(a.duration_us) : 0)
            || Number(b.start_time_us) - Number(a.start_time_us)
            || a.trace_id.localeCompare(b.trace_id) || a.span_id.localeCompare(b.span_id))
    }

    function toggleLive() {
        root.live = !root.live
        if (root.live) spansRead.refresh()
    }

    function openTrace(span) {
        root.focusedKey = span.key
        root.selectedKey = ""
        root.evicted = false
        waterfall.collapsed = {}
        waterfall.cursorKey = root.focusedKey
    }

    function backToResults() {
        const opened = root.focusedKey
        root.focusedKey = ""
        root.selectedKey = ""
        waterfall.moveTo(waterfall.indexOf(opened))
    }

    function toggleSelected(span) {
        const key = span.key
        root.selectedKey = root.selectedKey === key ? "" : key
    }

    function closeInspector() {
        if (inspector.activeFocus) waterfall.list.forceActiveFocus()
        root.selectedKey = ""
    }

    function resetFilters() {
        searchField.text = ""
        serviceField.value = ""
        statusField.value = "all"
        minField.text = ""
        maxField.text = ""
        sortField.value = "newest"
    }

    function deleteSpans() {
        root.actionMessage = ""
        actions.call("adminSpans.clear", {}, function(answer) {
            root.actionKind = answer.ok ? "success" : "error"
            root.actionMessage = answer.ok ? "Recorded spans deleted." : "Failed to delete spans: " + answer.error
            if (!answer.ok) return
            root.backToResults()
            root.evicted = false
            spansRead.refresh()
        })
    }

    ColumnLayout {
        anchors.fill: parent
        anchors.leftMargin: 24
        anchors.rightMargin: 24
        anchors.topMargin: 12
        anchors.bottomMargin: 12
        spacing: 10

        Flow {
            Layout.fillWidth: true
            spacing: 8
            DesktopButton {
                objectName: "spansBack"
                visible: root.focusedSpan !== null
                text: "Back to results"
                iconName: "chevron-left"
                size: "sm"
                variant: "secondary"
                onClicked: {
                    root.backToResults()
                    waterfall.list.forceActiveFocus()
                }
            }
            DesktopButton {
                objectName: "spansLiveToggle"
                text: root.live ? "Pause" : "Live"
                iconName: root.live ? "pause" : "play"
                size: "sm"
                variant: root.live ? "secondary" : "outline"
                onClicked: root.toggleLive()
            }
            DesktopButton {
                objectName: "spansRefresh"
                text: root.refreshing ? "Refreshing..." : "Refresh"
                iconName: "refresh"
                size: "sm"
                variant: "ghost"
                enabled: !root.refreshing
                onClicked: spansRead.refresh()
            }
            DesktopButton {
                objectName: "spansDelete"
                text: root.deleting ? "Deleting..." : "Delete Spans"
                size: "sm"
                variant: "destructive"
                enabled: !root.deleting
                onClicked: deleteDialog.open()
            }
        }

        OpsNotice {
            objectName: "spansActionNotice"
            Layout.fillWidth: true
            text: root.actionMessage
            kind: root.actionKind
        }
        OpsNotice {
            objectName: "spansLoadError"
            Layout.fillWidth: true
            text: root.loadError.length > 0 ? "Failed to load spans: " + root.loadError : ""
            kind: "error"
            actionText: "Retry"
            onActionActivated: spansRead.retry()
        }
        OpsNotice {
            objectName: "spansRefreshError"
            Layout.fillWidth: true
            text: root.refreshError.length > 0
                ? "Failed to refresh spans: " + root.refreshError + " Showing the last retained snapshot." : ""
            kind: "warning"
            actionText: "Retry"
            onActionActivated: spansRead.refresh()
        }
        OpsNotice {
            objectName: "spansEvictedNotice"
            Layout.fillWidth: true
            text: root.evicted ? "The selected span is no longer retained." : ""
            kind: "warning"
        }

        Flow {
            Layout.fillWidth: true
            visible: root.focusedSpan === null
            spacing: 8
            DesktopTextField {
                id: searchField
                objectName: "spansSearch"
                width: Math.min(220, parent.width)
                placeholderText: "Search spans"
            }
            DesktopComboBox {
                id: serviceField
                objectName: "spansService"
                accessibleName: "Service"
                width: 170
                options: [{ label: "All services", value: "" }].concat(root.services.map(name => ({ label: name, value: name })))
            }
            DesktopComboBox {
                id: statusField
                objectName: "spansStatus"
                accessibleName: "Status"
                width: 140
                value: "all"
                options: [
                    { label: "All statuses", value: "all" },
                    { label: "Error", value: "error" },
                    { label: "Non-error", value: "non-error" }
                ]
            }
            DesktopTextField {
                id: minField
                objectName: "spansMinDuration"
                width: 160
                placeholderText: "Min duration (ms)"
                errorText: root.durations.minError
            }
            DesktopTextField {
                id: maxField
                objectName: "spansMaxDuration"
                width: 160
                placeholderText: "Max duration (ms)"
                errorText: root.durations.maxError
            }
            DesktopComboBox {
                id: sortField
                objectName: "spansSort"
                accessibleName: "Sort by"
                width: 120
                value: "newest"
                options: [{ label: "Newest", value: "newest" }, { label: "Slowest", value: "slowest" }]
            }
            DesktopButton {
                objectName: "spansResetFilters"
                text: "Reset filters"
                size: "sm"
                variant: "ghost"
                onClicked: root.resetFilters()
            }
        }

        DesktopText {
            objectName: "spansSummary"
            Layout.fillWidth: true
            visible: root.focusedSpan === null
            text: root.filteredSpans.length + " of " + root.spans.length + " retained spans · "
                + (root.live ? "Live updates enabled." : "Snapshot paused. Refresh to load new spans, or enable Live.")
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        AdminSpanTraceHeader {
            objectName: "spansTraceHeader"
            Layout.fillWidth: true
            visible: root.focusedSpan !== null
            trace: visible ? root.timeline : ({ duration: 0, rows: [] })
        }

        Flow {
            Layout.fillWidth: true
            visible: root.focusedSpan !== null
            spacing: 8
            DesktopComboBox {
                id: zoomField
                objectName: "spansZoom"
                accessibleName: "Zoom"
                width: 90
                value: "1"
                options: [{ label: "Fit", value: "1" }, { label: "2×", value: "2" }, { label: "4×", value: "4" }, { label: "8×", value: "8" }]
            }
            DesktopButton {
                objectName: "spansToggleAll"
                visible: waterfall.timeline.rows.some(row => row.childCount > 0)
                text: waterfall.allCollapsed ? "Expand all spans" : "Collapse all spans"
                iconName: waterfall.allCollapsed ? "expand" : "collapse"
                size: "sm"
                variant: "ghost"
                onClicked: waterfall.setAllCollapsed(!waterfall.allCollapsed)
            }
        }

        AdminSpanWaterfall {
            id: waterfall
            Layout.fillWidth: true
            Layout.fillHeight: true
            Layout.minimumHeight: 100
            timeline: root.timeline
            branches: root.focusedSpan !== null
            zoom: branches ? Number(zoomField.value) : 1
            selectedKey: root.selectedKey
            emptyText: {
                if (root.loading) return "Loading spans..."
                if (root.loadError.length > 0) return ""
                if (root.spans.length === 0) return "No spans recorded."
                return root.durations.valid ? "No spans match the current filters." : "Correct the duration filters to show results."
            }
            onActivated: span => root.focusedSpan === null ? root.openTrace(span) : root.toggleSelected(span)
            onCloseRequested: root.closeInspector()
        }

        AdminSpanInspector {
            id: inspector
            objectName: "spansInspectorCard"
            Layout.fillWidth: true
            Layout.preferredHeight: Math.min(280, root.height * 0.4)
            visible: root.selectedSpan !== null
            span: root.selectedSpan
            onCloseRequested: root.closeInspector()
        }
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "spansDeleteDialog"
        title: "Delete recorded spans?"
        message: "All retained spans will be removed. This cannot be undone."
        confirmText: "Delete Spans"
        danger: true
        onAccepted: root.deleteSpans()
    }
}
