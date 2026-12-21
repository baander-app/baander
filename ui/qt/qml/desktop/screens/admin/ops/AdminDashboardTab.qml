import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Dashboard tab of the admin overview: health, runtime stats, anomalies and quick actions. */
FocusScope {
    id: root
    objectName: "adminDashboardTab"

    property var api: null
    property var router: null
    property var controller: null

    readonly property var effectiveApi: api !== null && api !== undefined
        ? api
        : (typeof desktopApi !== "undefined" ? desktopApi : null)

    property var stats: null
    property var status: null
    property var transcodeSessions: []
    property var freshness: null
    property var storageStats: null
    property var healthResult: null
    property string healthMessage: ""
    property string healthKind: "info"
    property string actionMessage: ""
    property string actionKind: "info"

    property bool statsLoading: false
    property bool statusLoading: false
    property bool transcodeLoading: false
    property bool freshnessLoading: false
    property bool storageLoading: false
    property bool healthLoading: false
    property bool flushLoading: false
    property bool lyricsLoading: false

    property string statsError: ""
    property string statusError: ""
    property string transcodeError: ""
    property string freshnessError: ""
    property string storageError: ""
    property bool flushConfirmOpen: false

    readonly property var workers: stats && stats.workers ? stats.workers : []
    readonly property var counts: status && status.counts ? status.counts : ({})
    readonly property var runningJobs: status && status.running ? status.running : []
    readonly property int failedTranscodes: {
        let count = 0
        const list = root.transcodeSessions || []
        for (let i = 0; i < list.length; ++i) if (list[i] && list[i].state === "failed") count += 1
        return count
    }
    readonly property bool recsStale: root.freshness && root.freshness.avg_age_seconds != null
        && Number(root.freshness.avg_age_seconds) > 86400
    readonly property string uptimeText: workers.length > 0 && workers[0].process
        ? fmt.uptime(workers[0].process.uptime) : "—"
    readonly property string memoryText: workers.length > 0 ? sumMegabytes("usage") + " MB" : "—"
    readonly property string memoryPeakText: workers.length > 0 ? "Peak " + sumMegabytes("peak") + " MB" : "—"
    readonly property bool redisConnected: !!(stats && stats.redis && stats.redis.connected)
    readonly property int totalJobs: sumCounts(counts)
    readonly property int pendingJobs: Number(counts.pending || counts.new || 0)

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    function sumMegabytes(key) {
        let total = 0
        for (let i = 0; i < workers.length; ++i) {
            const memory = workers[i] && workers[i].memory ? workers[i].memory : null
            if (memory && memory[key] != null) total += Number(memory[key])
        }
        return Math.round(total * 100) / 100
    }

    function sumCounts(map) {
        let total = 0
        if (!map) return 0
        const keys = Object.keys(map)
        for (let i = 0; i < keys.length; ++i) total += Number(map[keys[i]] || 0)
        return total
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

    function loadStatus() {
        root.statusLoading = true
        root.statusError = ""
        net.get("/api/monitor/status", {}, function(response) {
            root.statusLoading = false
            if (!response || !response.ok) {
                root.statusError = fmt.apiError(response)
                return
            }
            root.status = fmt.payload(response)
        })
    }

    function loadTranscode() {
        root.transcodeLoading = true
        root.transcodeError = ""
        net.get("/api/transcode/sessions/", {}, function(response) {
            root.transcodeLoading = false
            if (!response || !response.ok) {
                root.transcodeError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response)
            root.transcodeSessions = Array.isArray(data) ? data : []
        })
    }

    function loadFreshness() {
        root.freshnessLoading = true
        root.freshnessError = ""
        net.get("/api/admin/recommendations/freshness", {}, function(response) {
            root.freshnessLoading = false
            if (!response || !response.ok) {
                root.freshnessError = fmt.apiError(response)
                return
            }
            root.freshness = fmt.payload(response)
        })
    }

    function loadStorage() {
        root.storageLoading = true
        root.storageError = ""
        net.get("/api/admin/media/storage-stats", {}, function(response) {
            root.storageLoading = false
            if (!response || !response.ok) {
                root.storageError = fmt.apiError(response)
                return
            }
            root.storageStats = fmt.payload(response)
        })
    }

    function refreshAll() {
        loadStats()
        loadStatus()
        loadTranscode()
        loadFreshness()
        loadStorage()
    }

    function runHealthCheck() {
        root.healthLoading = true
        root.healthMessage = ""
        net.get("/api/debug/health", {}, function(response) {
            root.healthLoading = false
            if (!response || !response.ok) {
                root.healthKind = "error"
                root.healthMessage = "Health check failed: " + fmt.apiError(response)
                return
            }
            root.healthResult = fmt.payload(response)
            const result = root.healthResult
            const checks = result && Array.isArray(result.checks) ? result.checks : []
            const failed = []
            for (let i = 0; i < checks.length; ++i) {
                if (checks[i] && checks[i].status !== "healthy") failed.push(String(checks[i].component || "check"))
            }
            if (result && result.status === "healthy" && failed.length === 0) {
                root.healthKind = "success"
                root.healthMessage = "Health check passed: " + checks.length + " checks healthy."
            } else {
                root.healthKind = failed.length > 0 ? "error" : "warning"
                root.healthMessage = "Health status: " + String(result && result.status ? result.status : "unknown")
                    + (failed.length > 0 ? " · failing: " + failed.join(", ") : "")
            }
        })
    }

    function flushFailedTransport() {
        root.flushLoading = true
        root.actionMessage = ""
        net.post("/api/monitor/transport/failed/flush", {}, { confirm: "true" }, function(response) {
            root.flushLoading = false
            root.flushConfirmOpen = false
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to flush failed transport: " + fmt.apiError(response)
                return
            }
            const data = fmt.payload(response) || ({})
            root.actionKind = "success"
            root.actionMessage = "Flushed " + String(data.flushed != null ? data.flushed : 0) + " failed message(s)."
            loadStatus()
        })
    }

    function runBulkLyrics() {
        root.lyricsLoading = true
        root.actionMessage = ""
        net.post("/api/admin/lyrics/bulk-fetch", {}, {}, function(response) {
            root.lyricsLoading = false
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Bulk lyrics fetch failed: " + fmt.apiError(response)
                return
            }
            const data = fmt.payload(response) || ({})
            root.actionKind = "success"
            root.actionMessage = "Bulk lyrics fetch queued " + String(data.jobsEnqueued != null ? data.jobsEnqueued : 0)
                + " job(s), skipped " + String(data.skippedNoArtist != null ? data.skippedNoArtist : 0) + " without artist and "
                + String(data.skippedNoLength != null ? data.skippedNoLength : 0) + " without length."
        })
    }

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    Component.onCompleted: root.refreshAll()

    DesktopScrollArea {
        id: scroll
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, scroll.availableWidth - 48)
            spacing: 16

            Flow {
                width: parent.width
                spacing: 8

                DesktopButton {
                    id: healthButton
                    objectName: "quickHealthCheck"
                    text: root.healthLoading ? "Checking..." : "Run Health Check"
                    size: "sm"
                    variant: "secondary"
                    iconName: "shield"
                    enabled: !root.healthLoading
                    onClicked: root.runHealthCheck()
                }

                DesktopButton {
                    id: flushButton
                    objectName: "quickFlushFailed"
                    text: root.flushLoading ? "Flushing..." : "Flush Failed Jobs"
                    size: "sm"
                    variant: "secondary"
                    iconName: "refresh"
                    enabled: !root.flushLoading
                    onClicked: root.flushConfirmOpen = true
                }

                DesktopButton {
                    id: lyricsButton
                    objectName: "quickBulkLyrics"
                    text: root.lyricsLoading ? "Queueing..." : "Bulk Fetch Lyrics"
                    size: "sm"
                    variant: "secondary"
                    iconName: "lyrics"
                    enabled: !root.lyricsLoading
                    onClicked: root.runBulkLyrics()
                }

                DesktopButton {
                    id: refreshButton
                    objectName: "quickRefreshStats"
                    text: "Refresh Stats"
                    size: "sm"
                    variant: "secondary"
                    iconName: "refresh"
                    onClicked: {
                        root.actionMessage = ""
                        root.healthMessage = ""
                        root.refreshAll()
                    }
                }
            }

            OpsNotice {
                objectName: "actionNotice"
                width: parent.width
                text: root.actionMessage
                kind: root.actionKind
            }

            OpsNotice {
                objectName: "healthNotice"
                width: parent.width
                text: root.healthMessage
                kind: root.healthKind
            }

            GridLayout {
                width: parent.width
                columns: width >= 640 ? 4 : (width >= 400 ? 2 : 1)
                columnSpacing: 12
                rowSpacing: 12

                OpsStatCard {
                    objectName: "dashboardUptimeCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 140
                    label: "Uptime"
                    value: root.statsLoading ? "…" : root.uptimeText
                    sub: root.stats ? root.workers.length + (root.workers.length === 1 ? " worker" : " workers") : "Loading..."
                    accent: "default"
                }

                OpsStatCard {
                    objectName: "dashboardMemoryCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 140
                    label: "Memory"
                    value: root.statsLoading ? "…" : root.memoryText
                    sub: root.statsLoading ? "Loading..." : root.memoryPeakText
                    accent: "warning"
                }

                OpsStatCard {
                    objectName: "dashboardRedisCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 140
                    label: "Redis"
                    value: root.statsLoading ? "…" : (root.redisConnected ? "Connected" : "Disconnected")
                    sub: root.stats && root.stats.redis && root.stats.redis.error ? String(root.stats.redis.error) : "Runtime cache"
                    accent: root.redisConnected ? "success" : "danger"
                }

                OpsStatCard {
                    objectName: "dashboardJobsCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 140
                    label: "Jobs"
                    value: root.statusLoading ? "…" : String(root.totalJobs)
                    sub: root.statusLoading ? "Loading..." : root.pendingJobs + " pending"
                    accent: "info"
                }
            }

            OpsNotice {
                objectName: "dashboardStatsError"
                width: parent.width
                visible: root.statsError.length > 0
                text: root.statsError.length > 0 ? "Failed to load server stats: " + root.statsError : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: root.loadStats()
            }

            DesktopText {
                text: "Anomalies"
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }

            GridLayout {
                width: parent.width
                columns: width >= 620 ? 3 : 1
                columnSpacing: 12
                rowSpacing: 12

                Rectangle {
                    objectName: "dashboardFailedTranscodeCard"
                    Layout.fillWidth: true
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.card
                    border.width: 1
                    border.color: root.failedTranscodes > 0 ? DesktopTheme.color.warning : DesktopTheme.color.border
                    implicitHeight: transcodeCardColumn.implicitHeight + 28
                    height: implicitHeight
                    Column {
                        id: transcodeCardColumn
                        anchors.fill: parent
                        anchors.margins: 14
                        spacing: 4
                        DesktopText { width: parent.width; text: "Failed Transcodes"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground; elide: Text.ElideRight }
                        DesktopText {
                            width: parent.width
                            text: root.transcodeLoading ? "…" : String(root.failedTranscodes)
                            typeRole: DesktopTheme.text.title
                            fontWeight: 600
                            color: root.failedTranscodes > 0 ? DesktopTheme.color.warning : DesktopTheme.color.foreground
                            elide: Text.ElideRight
                        }
                        DesktopText {
                            width: parent.width
                            text: root.transcodeError.length > 0 ? root.transcodeError
                                : (root.failedTranscodes > 0 ? root.failedTranscodes + " failed session(s)" : "No failed sessions")
                            typeRole: DesktopTheme.text.caption
                            color: root.transcodeError.length > 0 ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                        DesktopButton {
                            visible: root.transcodeError.length > 0
                            text: "Retry"
                            size: "sm"
                            variant: "ghost"
                            onClicked: root.loadTranscode()
                        }
                    }
                }

                Rectangle {
                    objectName: "dashboardRecommendationsCard"
                    Layout.fillWidth: true
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.card
                    border.width: 1
                    border.color: root.recsStale ? DesktopTheme.color.warning : DesktopTheme.color.border
                    implicitHeight: recsCardColumn.implicitHeight + 28
                    height: implicitHeight
                    Column {
                        id: recsCardColumn
                        anchors.fill: parent
                        anchors.margins: 14
                        spacing: 4
                        DesktopText { width: parent.width; text: "Recommendations"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground; elide: Text.ElideRight }
                        DesktopText {
                            width: parent.width
                            text: root.freshnessLoading ? "…" : (root.freshness ? (root.recsStale ? "Stale" : "Fresh") : "—")
                            typeRole: DesktopTheme.text.title
                            fontWeight: 600
                            color: root.recsStale ? DesktopTheme.color.warning : DesktopTheme.color.foreground
                            elide: Text.ElideRight
                        }
                        DesktopText {
                            width: parent.width
                            text: root.freshnessError.length > 0 ? root.freshnessError
                                : (root.freshness && root.freshness.avg_age_seconds != null
                                    ? "Avg age: " + Math.round(Number(root.freshness.avg_age_seconds) / 3600) + "h"
                                    : (root.freshnessLoading ? "Loading..." : "No freshness data"))
                            typeRole: DesktopTheme.text.caption
                            color: root.freshnessError.length > 0 ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                        DesktopButton {
                            visible: root.freshnessError.length > 0
                            text: "Retry"
                            size: "sm"
                            variant: "ghost"
                            onClicked: root.loadFreshness()
                        }
                    }
                }

                Rectangle {
                    objectName: "dashboardStorageCard"
                    Layout.fillWidth: true
                    radius: DesktopTheme.radius.lg
                    color: DesktopTheme.color.card
                    border.width: 1
                    border.color: DesktopTheme.color.border
                    implicitHeight: storageCardColumn.implicitHeight + 28
                    height: implicitHeight
                    Column {
                        id: storageCardColumn
                        anchors.fill: parent
                        anchors.margins: 14
                        spacing: 4
                        DesktopText { width: parent.width; text: "Storage"; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground; elide: Text.ElideRight }
                        DesktopText {
                            width: parent.width
                            text: root.storageLoading ? "…"
                                : (root.storageStats && root.storageStats.totalSize != null ? fmt.bytes(root.storageStats.totalSize) : "—")
                            typeRole: DesktopTheme.text.title
                            fontWeight: 600
                            color: DesktopTheme.color.foreground
                            elide: Text.ElideRight
                        }
                        DesktopText {
                            width: parent.width
                            text: root.storageError.length > 0 ? root.storageError
                                : (root.storageStats && root.storageStats.totalImages != null
                                    ? String(root.storageStats.totalImages) + " images" : "Loading...")
                            typeRole: DesktopTheme.text.caption
                            color: root.storageError.length > 0 ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                        DesktopButton {
                            visible: root.storageError.length > 0
                            text: "Retry"
                            size: "sm"
                            variant: "ghost"
                            onClicked: root.loadStorage()
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "dashboardMonitorCard"
                width: parent.width
                title: "Monitor status"

                Column {
                    width: parent.width
                    spacing: 10

                    Row {
                        visible: root.statusLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText {
                            text: "Loading monitor status..."
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                        }
                    }

                    OpsNotice {
                        visible: root.statusError.length > 0
                        width: parent.width
                        text: root.statusError.length > 0 ? "Failed to load monitor status: " + root.statusError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.loadStatus()
                    }

                    Flow {
                        width: parent.width
                        visible: !root.statusLoading && root.statusError.length === 0
                        spacing: 16

                        DesktopText { text: "Queued " + String(root.counts.queued || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.info }
                        DesktopText { text: "Running " + String(root.counts.running || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.warning }
                        DesktopText { text: "Finished " + String(root.counts.finished || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.success }
                        DesktopText { text: "Failed " + String(root.counts.failed || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.destructive }
                        DesktopText { text: "Cancelled " + String(root.counts.cancelled || 0); typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }

                    DesktopText {
                        visible: !root.statusLoading && root.statusError.length === 0 && root.runningJobs.length === 0
                        text: "No running jobs"
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    Column {
                        width: parent.width
                        spacing: 4
                        visible: !root.statusLoading && root.statusError.length === 0
                        Repeater {
                            model: root.runningJobs
                            delegate: RowLayout {
                                width: parent.width
                                spacing: 10
                                DesktopBadge { Layout.alignment: Qt.AlignVCenter; text: String(modelData.status || "running"); variant: "warning" }
                                DesktopText {
                                    Layout.fillWidth: true
                                    Layout.minimumWidth: 0
                                    Layout.alignment: Qt.AlignVCenter
                                    text: String(modelData.name || modelData.jobId || "Job") + " · " + String(modelData.queue || "")
                                        + (modelData.progress != null ? " · " + String(modelData.progress) + "%" : "")
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }
                            }
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "dashboardTranscodeCard"
                width: parent.width
                title: "Transcode sessions"

                Column {
                    width: parent.width
                    spacing: 8

                    Row {
                        visible: root.transcodeLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText { text: "Loading transcode sessions..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }

                    OpsNotice {
                        visible: root.transcodeError.length > 0
                        width: parent.width
                        text: root.transcodeError.length > 0 ? "Failed to load transcode sessions: " + root.transcodeError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.loadTranscode()
                    }

                    DesktopText {
                        visible: !root.transcodeLoading && root.transcodeError.length === 0 && root.transcodeSessions.length === 0
                        text: "No transcode sessions"
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    Repeater {
                        model: !root.transcodeLoading && root.transcodeError.length === 0 ? root.transcodeSessions.slice(0, 8) : []
                        delegate: RowLayout {
                            width: parent.width
                            spacing: 10
                            DesktopBadge {
                                Layout.alignment: Qt.AlignVCenter
                                text: String(modelData.state || "unknown")
                                variant: modelData.state === "failed" ? "danger"
                                    : (modelData.state === "active" || modelData.state === "preparing" ? "warning"
                                        : (modelData.state === "completed" ? "success" : "default"))
                            }
                            DesktopText {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                Layout.alignment: Qt.AlignVCenter
                                text: String(modelData.priority || "normal") + " · video "
                                    + fmt.truncate(modelData.videoId, 8)
                                    + (modelData.currentSegmentIndex != null ? " · segment " + String(modelData.currentSegmentIndex) : "")
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }
                            DesktopText {
                                Layout.preferredWidth: 100
                                Layout.alignment: Qt.AlignVCenter
                                horizontalAlignment: Text.AlignRight
                                text: fmt.time(modelData.updatedAt)
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                            }
                        }
                    }
                }
            }
        }
    }

    DesktopDialog {
        id: flushDialog
        objectName: "flushFailedDialog"
        title: "Flush failed transport?"
        message: "All failed messages in the transport failure queue will be discarded. This cannot be undone."
        confirmText: root.flushLoading ? "Flushing..." : "Flush Failed Jobs"
        danger: true
        onAccepted: {
            root.flushConfirmOpen = false
            root.flushFailedTransport()
        }
        onRejected: root.flushConfirmOpen = false
    }

    Connections {
        target: root
        function onFlushConfirmOpenChanged() {
            if (root.flushConfirmOpen && !flushDialog.opened) flushDialog.open()
            else if (!root.flushConfirmOpen && flushDialog.opened) flushDialog.close()
        }
    }
}
