import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Diagnostics tab: worker stats, Redis, coroutines, worker pools and retained spans. */
FocusScope {
    id: root
    objectName: "adminDiagnosticsTab"

    property var api: null
    property var router: null
    property var controller: null
    property bool superAuthorized: false

    readonly property var effectiveApi: api !== null && api !== undefined
        ? api
        : (typeof desktopApi !== "undefined" ? desktopApi : null)

    property var stats: null
    property bool statsLoading: false
    property string statsError: ""

    property var coroutines: null
    property bool coroutinesLoading: false
    property string coroutinesError: ""

    property var workerStats: null
    property bool workerStatsLoading: false
    property string workerStatsError: ""

    property var spans: []
    property bool spansLoading: false
    property string spansError: ""

    property bool clearing: false
    property string actionMessage: ""
    property string actionKind: "info"
    property bool deleteOpen: false

    readonly property var workerRows: {
        const rows = []
        const workers = root.stats && root.stats.workers ? root.stats.workers : []
        for (let i = 0; i < workers.length; ++i) {
            const w = workers[i] || ({})
            const memory = w.memory || ({})
            const process = w.process || ({})
            const coroutines = w.coroutines || ({})
            rows.push([
                String(w.worker_id),
                String(process.pid != null ? process.pid : "—"),
                fmt.uptime(process.uptime),
                fmt.count(memory.usage) + " MB",
                fmt.count(memory.peak) + " MB",
                fmt.count(memory.real) + " MB",
                fmt.count(coroutines.coroutine_num)
            ])
        }
        return rows
    }

    readonly property var coroutineRows: {
        const rows = []
        const workers = root.coroutines && root.coroutines.workers ? root.coroutines.workers : []
        for (let i = 0; i < workers.length; ++i) {
            const w = workers[i] || ({})
            const c = w.coroutines || ({})
            rows.push([
                String(w.worker_id),
                fmt.count(c.coroutine_num),
                fmt.count(c.coroutine_peak_num),
                String(Array.isArray(w.active_cids) ? w.active_cids.length : 0),
                String(Array.isArray(w.channels) ? w.channels.length : 0)
            ])
        }
        return rows
    }

    readonly property var spanRows: {
        const rows = []
        const list = Array.isArray(root.spans) ? root.spans : []
        for (let i = 0; i < list.length; ++i) {
            const s = list[i] || ({})
            const ms = Number(s.start_time_us) / 1000
            const iso = isFinite(ms) ? new Date(ms).toISOString() : null
            rows.push([
                String(s.service || "—"),
                String(s.operation_name || "—"),
                fmt.micros(s.duration_us),
                String(s.status_code || "—"),
                fmt.dateTime(iso)
            ])
        }
        return rows
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    Component.onCompleted: if (root.superAuthorized) root.refreshAll()

    function refreshAll() {
        if (!root.superAuthorized) return
        loadStats()
        loadCoroutines()
        loadWorkerStats()
        loadSpans()
    }

    function loadStats() {
        root.statsLoading = true
        root.statsError = ""
        net.get("/api/debug/stats", {}, function(response) {
            root.statsLoading = false
            if (!response || !response.ok) {
                root.statsError = fmt.apiError(response)
                return
            }
            root.stats = fmt.payload(response)
        })
    }

    function loadCoroutines() {
        root.coroutinesLoading = true
        root.coroutinesError = ""
        net.get("/api/debug/coroutines", {}, function(response) {
            root.coroutinesLoading = false
            if (!response || !response.ok) {
                root.coroutinesError = fmt.apiError(response)
                return
            }
            root.coroutines = fmt.payload(response)
        })
    }

    function loadWorkerStats() {
        root.workerStatsLoading = true
        root.workerStatsError = ""
        net.get("/api/debug/workers", {}, function(response) {
            root.workerStatsLoading = false
            if (!response || !response.ok) {
                root.workerStatsError = fmt.apiError(response)
                return
            }
            root.workerStats = fmt.payload(response)
        })
    }

    function loadSpans() {
        root.spansLoading = true
        root.spansError = ""
        net.get("/api/debug/spans", { limit: 50 }, function(response) {
            root.spansLoading = false
            if (!response || !response.ok) {
                root.spansError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response)
            root.spans = Array.isArray(data) ? data : []
        })
    }

    function deleteSpans() {
        root.clearing = true
        root.actionMessage = ""
        net.remove("/api/debug/spans", {}, function(response) {
            root.clearing = false
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to delete spans: " + fmt.apiError(response)
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Spans deleted."
            root.loadSpans()
        })
    }

    DesktopEmptyState {
        anchors.centerIn: parent
        width: Math.min(parent.width - 48, 460)
        visible: !root.superAuthorized
        iconName: "shield"
        title: "Super admin access required"
        description: "Server diagnostics are available to super administrators only."
    }

    DesktopScrollArea {
        anchors.fill: parent
        visible: root.superAuthorized

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            Row {
                spacing: 8
                DesktopButton {
                    objectName: "diagnosticsRefresh"
                    text: "Refresh"
                    size: "sm"
                    variant: "secondary"
                    iconName: "refresh"
                    onClicked: root.refreshAll()
                }
                DesktopButton {
                    objectName: "diagnosticsDeleteSpans"
                    text: root.clearing ? "Deleting..." : "Delete Spans"
                    size: "sm"
                    variant: "destructive"
                    enabled: !root.clearing
                    onClicked: root.deleteOpen = true
                }
            }

            OpsNotice {
                objectName: "diagnosticsActionNotice"
                width: parent.width
                text: root.actionMessage
                kind: root.actionKind
            }

            DesktopCard {
                objectName: "diagnosticsStatsCard"
                width: parent.width
                title: "Server stats"

                Column {
                    width: parent.width
                    spacing: 8
                    Row {
                        visible: root.statsLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText { text: "Loading server diagnostics..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }
                    OpsNotice {
                        width: parent.width
                        visible: root.statsError.length > 0
                        text: root.statsError.length > 0 ? "Failed to load server diagnostics: " + root.statsError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.loadStats()
                    }
                    OpsNotice {
                        width: parent.width
                        visible: root.stats !== null && ((root.stats.missing_workers && root.stats.missing_workers.length > 0)
                            || (root.stats.worker_errors && root.stats.worker_errors.length > 0))
                        kind: "warning"
                        text: {
                            if (!root.stats) return ""
                            const parts = []
                            const missing = root.stats.missing_workers || []
                            for (let i = 0; i < missing.length; ++i) parts.push("Worker " + String(missing[i]) + " did not answer in time.")
                            const errors = root.stats.worker_errors || []
                            for (let i = 0; i < errors.length; ++i) {
                                parts.push("Worker " + String(errors[i].worker_id) + " failed: " + String(errors[i].error || ""))
                            }
                            return parts.join(" ")
                        }
                    }
                    DesktopTable {
                        visible: root.stats !== null && !root.statsLoading && root.statsError.length === 0
                        width: parent.width
                        height: Math.max(120, root.workerRows.length * 36 + 40)
                        columns: ["Worker", "PID", "Uptime", "Memory", "Peak", "Real", "Coroutines"]
                        rows: root.workerRows
                        emptyText: "No worker answered"
                    }
                    Column {
                        width: parent.width
                        visible: root.stats !== null && !root.statsLoading && root.statsError.length === 0
                        spacing: 4
                        DesktopText { text: "Redis"; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground }
                        DesktopText {
                            width: parent.width
                            text: root.stats && root.stats.redis
                                ? (root.stats.redis.connected
                                    ? "Connected · ping " + (root.stats.redis.ping ? "PONG" : "failed")
                                        + " · DB size " + fmt.count(root.stats.redis.db_size)
                                        + " · clients " + fmt.count(root.stats.redis.connected_clients)
                                        + " · used " + (root.stats.redis.used_memory != null ? String(root.stats.redis.used_memory) + " MB" : "—")
                                        + " · max " + (root.stats.redis.maxmemory != null ? String(root.stats.redis.maxmemory) + " MB" : "—")
                                    : "Disconnected" + (root.stats.redis.error ? ": " + String(root.stats.redis.error) : ""))
                                : ""
                            typeRole: DesktopTheme.text.bodySm
                            color: root.stats && root.stats.redis && root.stats.redis.connected ? DesktopTheme.color.foreground : DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "diagnosticsCoroutinesCard"
                width: parent.width
                title: "Coroutines"

                Column {
                    width: parent.width
                    spacing: 8
                    Row {
                        visible: root.coroutinesLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText { text: "Loading coroutine statistics..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }
                    OpsNotice {
                        width: parent.width
                        visible: root.coroutinesError.length > 0
                        text: root.coroutinesError.length > 0 ? "Failed to load coroutine statistics: " + root.coroutinesError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.loadCoroutines()
                    }
                    OpsNotice {
                        width: parent.width
                        visible: root.coroutines !== null && ((root.coroutines.missing_workers && root.coroutines.missing_workers.length > 0)
                            || (root.coroutines.worker_errors && root.coroutines.worker_errors.length > 0))
                        kind: "warning"
                        text: "Coroutine statistics are incomplete for one or more workers."
                    }
                    DesktopTable {
                        visible: root.coroutines !== null && !root.coroutinesLoading && root.coroutinesError.length === 0
                        width: parent.width
                        height: Math.max(120, root.coroutineRows.length * 36 + 40)
                        columns: ["Worker", "Coroutines", "Peak", "Active CIDs", "Channels"]
                        rows: root.coroutineRows
                        emptyText: "No worker answered"
                    }
                }
            }

            DesktopCard {
                objectName: "diagnosticsWorkersCard"
                width: parent.width
                title: "Worker pools"

                Column {
                    width: parent.width
                    spacing: 8
                    Row {
                        visible: root.workerStatsLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText { text: "Loading worker pool statistics..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }
                    OpsNotice {
                        width: parent.width
                        visible: root.workerStatsError.length > 0
                        text: root.workerStatsError.length > 0 ? "Failed to load worker pool statistics: " + root.workerStatsError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.loadWorkerStats()
                    }
                    DesktopText {
                        width: parent.width
                        visible: root.workerStats !== null && !root.workerStatsLoading && root.workerStatsError.length === 0
                        text: root.workerStats !== null
                            ? "HTTP total " + fmt.count(root.workerStats.http_workers ? root.workerStats.http_workers.total : null)
                                + " · active " + fmt.count(root.workerStats.http_workers ? root.workerStats.http_workers.active : null)
                                + " · idle " + fmt.count(root.workerStats.http_workers ? root.workerStats.http_workers.idle : null)
                                + " · user workers " + fmt.count(root.workerStats.user_workers ? root.workerStats.user_workers.total : null)
                            : ""
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }
                }
            }

            DesktopCard {
                objectName: "diagnosticsSpansCard"
                width: parent.width
                title: "Recent spans"

                Column {
                    width: parent.width
                    spacing: 8
                    Row {
                        visible: root.spansLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText { text: "Loading spans..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }
                    OpsNotice {
                        width: parent.width
                        visible: root.spansError.length > 0
                        text: root.spansError.length > 0 ? "Failed to load spans: " + root.spansError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.loadSpans()
                    }
                    DesktopTable {
                        visible: !root.spansLoading && root.spansError.length === 0
                        width: parent.width
                        height: Math.max(120, Math.min(10, root.spanRows.length) * 36 + 40)
                        columns: ["Service", "Operation", "Duration", "Status", "Started"]
                        rows: root.spanRows.slice(0, 10)
                        emptyText: "No spans recorded"
                    }
                }
            }

            Item { width: 1; height: 16 }
        }
    }

    DesktopDialog {
        id: deleteSpansDialog
        objectName: "diagnosticsDeleteSpansDialog"
        title: "Delete recorded spans?"
        message: "All retained spans will be removed. This cannot be undone."
        confirmText: root.clearing ? "Deleting..." : "Delete Spans"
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
            if (root.deleteOpen && !deleteSpansDialog.opened) deleteSpansDialog.open()
            else if (!root.deleteOpen && deleteSpansDialog.opened) deleteSpansDialog.close()
        }
    }
}
