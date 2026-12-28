import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Diagnostics tab: worker stats, Redis, the database, coroutines, worker pools and retained spans. */
FocusScope {
    id: root
    objectName: "adminDiagnosticsTab"

    property var client: null
    property var router: null
    property var controller: null
    property bool superAuthorized: false

    readonly property alias stats: statsRead.value
    readonly property alias statsLoading: statsRead.loading
    readonly property alias statsError: statsRead.errorMessage

    readonly property alias coroutines: coroutinesRead.value
    readonly property alias coroutinesLoading: coroutinesRead.loading
    readonly property alias coroutinesError: coroutinesRead.errorMessage

    readonly property alias workerStats: workerStatsRead.value
    readonly property alias workerStatsLoading: workerStatsRead.loading
    readonly property alias workerStatsError: workerStatsRead.errorMessage

    readonly property alias spans: spansRead.rows
    readonly property alias spansLoading: spansRead.loading
    readonly property alias spansError: spansRead.errorMessage

    property bool clearing: false
    property string actionMessage: ""
    property string actionKind: "info"
    property bool deleteOpen: false

    readonly property var workerRows: root.stats ? root.stats.workers.map(worker => [
        String(worker.worker_id), String(worker.process && worker.process.pid != null ? worker.process.pid : "—"),
        worker.uptimeText, worker.memoryText, worker.realMemoryText, worker.coroutineText
    ]) : []
    readonly property var coroutineRows: root.coroutines ? root.coroutines.workers.map(worker => [
        String(worker.worker_id), worker.count, worker.peak, String(worker.activeCount), String(worker.channelCount)
    ]) : []

    readonly property var spanRows: root.spans.map(span => [
        String(span.service || "—"), String(span.operation_name || "—"), span.shortDurationText, String(span.status_code || "—"),
        fmt.dateTime(Number(span.start_time_us) / 1000)
    ])

    anchors.fill: parent
    focus: false

    OpsFormat { id: fmt }

    component RuntimeRead: ClientRead {
        client: root.client
        active: root.superAuthorized
    }

    RuntimeRead { id: statsRead; name: "adminDiagnostics.stats" }
    RuntimeRead { id: coroutinesRead; name: "adminDiagnostics.coroutines" }
    RuntimeRead { id: workerStatsRead; name: "adminDiagnostics.workers" }
    RuntimeRead { id: spansRead; name: "adminSpans.list"; parameters: ({ limit: 50 }); held: root.clearing }
    ClientActions { id: actions; client: root.client }

    function refreshAll() {
        for (const read of [statsRead, coroutinesRead, workerStatsRead, spansRead]) read.retry()
    }

    function deleteSpans() {
        root.clearing = true
        root.actionMessage = ""
        actions.call("adminSpans.clear", {}, function(answer) {
            root.clearing = false
            if (!answer.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to delete spans: " + answer.error
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Spans deleted."
            spansRead.refresh()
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

            Flow {
                width: parent.width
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
                DesktopButton {
                    objectName: "diagnosticsOpenSpans"
                    text: "Open spans"
                    size: "sm"
                    variant: "ghost"
                    onClicked: root.router.navigate("/admin/spans")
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
                        onActionActivated: statsRead.retry()
                    }
                    OpsNotice {
                        width: parent.width
                        text: root.stats ? root.stats.workerFailures : ""
                        kind: "warning"
                    }
                    DesktopTable {
                        visible: root.stats !== null && !root.statsLoading && root.statsError.length === 0
                        width: parent.width
                        height: Math.max(120, fittedHeight)
                        accessibleName: "Workers"
                        columns: ["Worker", "PID", "Uptime", "Memory / peak", "Real / peak", "Coroutines / peak"]
                        rows: root.workerRows
                        emptyText: "No worker answered"
                    }
                    Column {
                        width: parent.width
                        visible: root.stats !== null && !root.statsLoading && root.statsError.length === 0
                        spacing: 4
                        DesktopText { text: "Redis"; heading: true; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground }
                        DesktopText {
                            width: parent.width
                            text: root.stats ? root.stats.redisText : ""
                            typeRole: DesktopTheme.text.bodySm
                            color: root.stats && root.stats.redisConnected ? DesktopTheme.color.foreground : DesktopTheme.color.destructive
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }

                    Column {
                        width: parent.width
                        visible: root.stats !== null && !root.statsLoading && root.statsError.length === 0 && (root.stats.databaseText || "").length > 0
                        spacing: 4
                        DesktopText { text: "Database"; heading: true; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground }
                        DesktopText {
                            objectName: "diagnosticsDatabaseText"
                            width: parent.width
                            text: {
                                if (!root.stats) return "";
                                const since = DesktopRelativeTime.date(root.stats.databaseCountsSince);
                                return (root.stats.databaseText || "") + (since.length > 0 ? " · counted since " + since : "");
                            }
                            typeRole: DesktopTheme.text.bodySm
                            color: root.stats && root.stats.databaseConnected ? DesktopTheme.color.foreground : DesktopTheme.color.destructive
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
                        onActionActivated: coroutinesRead.retry()
                    }
                    OpsNotice {
                        width: parent.width
                        text: root.coroutines ? root.coroutines.workerFailures : ""
                        kind: "warning"
                    }
                    DesktopTable {
                        visible: root.coroutines !== null && !root.coroutinesLoading && root.coroutinesError.length === 0
                        width: parent.width
                        height: Math.max(120, fittedHeight)
                        accessibleName: "Coroutines"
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
                        onActionActivated: workerStatsRead.retry()
                    }
                    DesktopText {
                        width: parent.width
                        visible: root.workerStats !== null && !root.workerStatsLoading && root.workerStatsError.length === 0
                        text: root.workerStats ? root.workerStats.text : ""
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
                        onActionActivated: spansRead.retry()
                    }
                    DesktopTable {
                        visible: !root.spansLoading && root.spansError.length === 0
                        width: parent.width
                        height: Math.max(120, fittedHeight)
                        accessibleName: "Recent spans"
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
