import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Dashboard tab of the admin overview: health, runtime stats, anomalies, recent alerts and quick actions. */
FocusScope {
    id: root
    objectName: "adminDashboardTab"

    property var client: null
    property var router: null
    property var controller: null
    property bool superAuthorized: false

    readonly property alias stats: statsRead.value
    readonly property alias status: statusRead.value
    readonly property alias transcodeSessions: transcodeRead.rows
    readonly property alias freshness: freshnessRead.value
    readonly property alias storageStats: storageRead.value
    readonly property alias alerts: alertsRead.rows
    property string healthMessage: ""
    property string healthKind: "info"
    property string actionMessage: ""
    property string actionKind: "info"

    readonly property alias statsLoading: statsRead.loading
    readonly property alias statusLoading: statusRead.loading
    readonly property alias transcodeLoading: transcodeRead.loading
    readonly property alias freshnessLoading: freshnessRead.loading
    readonly property alias storageLoading: storageRead.loading
    property bool healthLoading: false
    property bool flushLoading: false
    property bool lyricsLoading: false

    readonly property alias statsError: statsRead.errorMessage
    readonly property alias statusError: statusRead.errorMessage
    readonly property alias transcodeError: transcodeRead.errorMessage
    readonly property alias freshnessError: freshnessRead.errorMessage
    readonly property alias storageError: storageRead.errorMessage
    property bool flushConfirmOpen: false

    readonly property var workers: stats ? stats.workers : []
    readonly property var counts: status && status.counts ? status.counts : ({})
    readonly property var runningJobs: status ? status.running : []
    readonly property int failedTranscodes: transcodeSessions.filter(session => session.state === "failed").length
    readonly property bool recsStale: freshness !== null && freshness.stale
    readonly property bool redisConnected: stats !== null && stats.redisConnected
    readonly property string uptimeText: stats ? stats.uptimeText : "—"
    readonly property string memoryText: stats ? stats.memoryText : "—"
    readonly property int totalJobs: status ? status.total : 0

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    function refreshAll() {
        for (const read of [statsRead, statusRead, transcodeRead, freshnessRead, storageRead, alertsRead]) read.retry()
    }

    function runHealthCheck() {
        root.healthLoading = true
        root.healthMessage = ""
        actions.call("adminDiagnostics.health", {}, function(answer) {
            root.healthLoading = false
            if (!answer.ok) {
                root.healthKind = "error"
                root.healthMessage = "Health check failed: " + answer.error
                return
            }
            const health = answer.value.value
            root.healthKind = health.passed ? "success" : (health.failing.length > 0 ? "error" : "warning")
            root.healthMessage = health.message
        })
    }

    function flushFailedTransport() {
        root.flushLoading = true
        root.actionMessage = ""
        actions.call("adminQueue.flush", {}, function(answer) {
            root.flushLoading = false
            root.flushConfirmOpen = false
            if (!answer.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to flush failed transport: " + answer.error
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Flushed " + String(answer.value.flushed || 0) + " failed message(s)."
            statusRead.refresh()
        })
    }

    function runBulkLyrics() {
        root.lyricsLoading = true
        root.actionMessage = ""
        actions.call("adminMedia.fetchLyrics", {}, function(answer) {
            root.lyricsLoading = false
            if (!answer.ok) {
                root.actionKind = "error"
                root.actionMessage = "Bulk lyrics fetch failed: " + answer.error
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Bulk lyrics fetch queued " + String(answer.value.jobsEnqueued || 0)
                + " job(s), skipped " + String(answer.value.skippedNoArtist || 0) + " without artist and "
                + String(answer.value.skippedNoLength || 0) + " without length."
        })
    }

    component OverviewRead: ClientRead { client: root.client }

    OverviewRead { id: statsRead; name: "adminDiagnostics.stats" }
    OverviewRead { id: statusRead; name: "adminJobs.status" }
    OverviewRead { id: transcodeRead; name: "adminMedia.transcodes" }
    OverviewRead { id: storageRead; name: "adminMedia.storage" }
    OverviewRead { id: freshnessRead; name: "adminRecommendations.freshness" }
    OverviewRead { id: alertsRead; name: "adminDiagnostics.alerts" }
    ClientActions { id: actions; client: root.client }

    OpsFormat { id: fmt }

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
                    link: root.superAuthorized ? "/admin?tab=diagnostics" : ""
                    onActivated: root.router.navigate(link)
                    value: root.statsLoading ? "…" : root.uptimeText
                    sub: root.stats ? root.workers.length + (root.workers.length === 1 ? " worker" : " workers") : "Loading..."
                    accent: "default"
                }

                OpsStatCard {
                    objectName: "dashboardMemoryCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 140
                    label: "Memory"
                    link: root.superAuthorized ? "/admin?tab=diagnostics" : ""
                    onActivated: root.router.navigate(link)
                    value: root.statsLoading ? "…" : root.memoryText
                    sub: root.statsLoading ? "Loading..." : (root.stats ? root.stats.memoryPeakText : "—")
                    accent: "warning"
                }

                OpsStatCard {
                    objectName: "dashboardRedisCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 140
                    label: "Redis"
                    link: root.superAuthorized ? "/admin?tab=diagnostics" : ""
                    onActivated: root.router.navigate(link)
                    value: root.statsLoading ? "…" : (root.redisConnected ? "Connected" : "Disconnected")
                    sub: root.stats && root.stats.redis && root.stats.redis.error ? String(root.stats.redis.error) : "Runtime cache"
                    accent: root.redisConnected ? "success" : "danger"
                }

                OpsStatCard {
                    objectName: "dashboardJobsCard"
                    Layout.fillWidth: true
                    Layout.minimumWidth: 140
                    label: "Jobs"
                    link: "/admin?tab=jobs"
                    onActivated: root.router.navigate(link)
                    value: root.statusLoading ? "…" : String(root.totalJobs)
                    sub: root.statusLoading ? "Loading..." : String(root.counts.queued || 0) + " pending"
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
                onActionActivated: statsRead.retry()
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

                OpsStatCard {
                    objectName: "dashboardFailedTranscodeCard"
                    Layout.fillWidth: true
                    label: "Failed Transcodes"
                    link: "/admin/media?tab=transcode"
                    value: root.transcodeLoading ? "…" : String(root.failedTranscodes)
                    sub: root.failedTranscodes > 0 ? root.failedTranscodes + " failed session(s)" : "No failed sessions"
                    accent: root.failedTranscodes > 0 ? "warning" : "default"
                    outlined: root.failedTranscodes > 0
                    errorText: root.transcodeError
                    onActivated: root.router.navigate(link)
                    onRetryRequested: transcodeRead.retry()
                }

                OpsStatCard {
                    objectName: "dashboardRecommendationsCard"
                    Layout.fillWidth: true
                    label: "Recommendations"
                    link: "/admin/analytics?tab=recommendations"
                    value: root.freshnessLoading ? "…" : (root.freshness ? (root.recsStale ? "Stale" : "Fresh") : "—")
                    sub: root.freshness && root.freshness.averageText.length > 0
                        ? root.freshness.averageText : (root.freshnessLoading ? "Loading..." : "No freshness data")
                    accent: root.recsStale ? "warning" : "default"
                    outlined: root.recsStale
                    errorText: root.freshnessError
                    onActivated: root.router.navigate(link)
                    onRetryRequested: freshnessRead.retry()
                }

                OpsStatCard {
                    objectName: "dashboardStorageCard"
                    Layout.fillWidth: true
                    label: "Storage"
                    link: "/admin/media"
                    value: root.storageLoading ? "…"
                        : (root.storageStats ? root.storageStats.sizeText : "—")
                    sub: root.storageStats ? root.storageStats.countText + " images" : (root.storageLoading ? "Loading..." : "")
                    errorText: root.storageError
                    onActivated: root.router.navigate(link)
                    onRetryRequested: storageRead.retry()
                }
            }

            DesktopCard {
                objectName: "dashboardAlertsCard"
                width: parent.width
                title: "Recent Alerts"

                Column {
                    width: parent.width
                    spacing: 8

                    OpsNotice {
                        width: parent.width
                        text: alertsRead.errorMessage.length > 0 ? "Failed to load alerts: " + alertsRead.errorMessage : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: alertsRead.retry()
                    }

                    DesktopText {
                        visible: alertsRead.errorMessage.length === 0 && root.alerts.length === 0
                        text: alertsRead.loading ? "Loading alerts..." : "No recent alerts"
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }

                    Repeater {
                        model: root.alerts
                        delegate: RowLayout {
                            id: alertRow
                            required property var modelData
                            objectName: "dashboardAlert"
                            readonly property alias title: alertTitle.text
                            width: parent.width
                            spacing: 10

                            Rectangle {
                                Layout.preferredWidth: 2
                                Layout.fillHeight: true
                                color: DesktopTheme.color.accentText
                            }
                            DesktopText {
                                id: alertTitle
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                text: String(alertRow.modelData.title || alertRow.modelData.eventType)
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }
                            DesktopText {
                                text: fmt.relative(alertRow.modelData.createdAt)
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }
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
                        onActionActivated: statusRead.retry()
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
                                    text: modelData.text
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
                        onActionActivated: transcodeRead.retry()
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
                                text: modelData.title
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
