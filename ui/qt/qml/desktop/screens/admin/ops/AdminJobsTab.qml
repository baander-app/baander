import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Jobs tab: monitor status, filtered job list and detail, analytics and transport health. */
FocusScope {
    id: root
    objectName: "adminJobsTab"

    property var client: null
    property var router: null
    property var controller: null

    readonly property alias overview: overviewRead.value
    readonly property alias overviewLoading: overviewRead.loading

    /** What the list was last read with: `status`, `name` and `queue`. */
    property var jobFilter: ({})
    readonly property alias jobs: jobsRead.rows
    readonly property alias jobsLoading: jobsRead.loading

    property string selectedJobId: ""
    readonly property var jobDetail: detailRead.loading ? null : detailRead.value
    readonly property alias jobDetailLoading: detailRead.loading

    /** The time range that is shown, or null before the first. */
    property var range: null
    property string analyticsError: ""
    readonly property alias analyticsSummary: summaryRead.value
    readonly property alias summaryLoading: summaryRead.loading
    readonly property alias analyticsTiming: timingRead.value
    readonly property alias timingLoading: timingRead.loading
    readonly property alias analyticsFailures: failuresRead.value
    readonly property alias failuresLoading: failuresRead.loading
    readonly property var statusShares: root.analyticsSummary ? root.analyticsSummary.shares : []

    readonly property alias transport: transportRead.value
    readonly property alias transportLoading: transportRead.loading

    readonly property alias failedItems: failedRead.rows
    readonly property alias failedLoading: failedRead.loading
    property string selectedFailedId: ""
    readonly property var selectedFailed: failedDetailRead.loading ? null : failedDetailRead.value
    readonly property alias failedDetailLoading: failedDetailRead.loading

    property string actionMessage: ""
    property string actionKind: "info"
    property string dialogAction: ""
    property string dialogTargetId: ""

    anchors.fill: parent
    focus: false

    OpsFormat { id: fmt }

    component JobRead: ClientRead { client: root.client }
    component RangeRead: JobRead {
        active: root.range !== null
        parameters: root.range || ({})
    }

    JobRead { id: overviewRead; name: "adminJobs.status" }
    JobRead { id: jobsRead; name: "adminJobs.list"; parameters: root.jobFilter }
    JobRead {
        id: detailRead
        name: root.selectedJobId.length > 0 ? "adminJobs.job" : ""
        parameters: ({ jobId: root.selectedJobId })
    }
    RangeRead { id: summaryRead; name: "adminJobs.summary" }
    RangeRead { id: timingRead; name: "adminJobs.timing" }
    RangeRead { id: failuresRead; name: "adminJobs.failures" }
    JobRead { id: transportRead; name: "adminQueue.status" }
    JobRead { id: failedRead; name: "adminQueue.failed" }
    JobRead {
        id: failedDetailRead
        name: root.selectedFailedId.length > 0 ? "adminQueue.failedMessage" : ""
        parameters: ({ id: root.selectedFailedId })
    }
    ClientActions { id: actions; client: root.client }

    DesktopRowModel { id: jobRows; keyField: "jobId"; items: root.jobs }
    DesktopRowModel { id: failedRows; keyField: "id"; items: root.failedItems }

    Component.onCompleted: root.showPreset(24)

    function applyFilters() {
        const name = nameField.text.trim()
        const queue = queueField.text.trim()
        root.jobFilter = Object.assign({}, statusField.value.length > 0 ? { status: statusField.value } : {},
            name.length > 0 ? { name: name } : {}, queue.length > 0 ? { queue: queue } : {})
        jobsRead.retry()
    }

    function clearFilters() {
        statusField.value = ""
        nameField.text = ""
        queueField.text = ""
        root.applyFilters()
    }

    function openJob(jobId) {
        root.selectedJobId = String(jobId || "")
        detailRead.retry()
    }

    function closeJob() {
        DesktopKeys.leave(jobCard, jobRepeater.itemAt(root.jobs.findIndex(job => job.jobId === root.selectedJobId)))
        root.openJob("")
    }

    /** After an action on a job, or on the queue of failed messages. */
    function refreshJobs() {
        for (const read of [overviewRead, jobsRead, detailRead]) read.refresh()
    }

    function refreshTransport() {
        for (const read of [transportRead, failedRead, failedDetailRead]) read.refresh()
    }

    function closeFailed() {
        const row = failedRepeater.itemAt(root.failedItems.findIndex(failure => String(failure.id) === root.selectedFailedId))
        DesktopKeys.leave(failedCard, row ? row.viewButton : null)
        root.openFailed("")
    }

    function openFailed(id) {
        root.selectedFailedId = String(id || "")
        failedDetailRead.retry()
    }

    function showPreset(hours) {
        actions.call("adminJobs.range", { hours: hours }, function(answer) {
            if (!answer.ok) return
            fromField.text = answer.value.from
            toField.text = answer.value.to
            root.loadAnalytics()
            presets.hours = hours
        })
    }

    function loadAnalytics() {
        presets.hours = 0
        actions.call("adminJobs.range", { from: fromField.text, to: toField.text }, function(answer) {
            root.analyticsError = answer.error
            if (!answer.ok) return
            root.range = answer.value
            for (const read of [summaryRead, timingRead, failuresRead]) read.retry()
        })
    }

    function statusColor(status) {
        switch (status) {
        case "finished": return DesktopTheme.color.success
        case "failed": return DesktopTheme.color.destructive
        case "cancelled": return DesktopTheme.color.mutedForeground
        case "running": return DesktopTheme.color.warning
        default: return DesktopTheme.color.info
        }
    }

    function askDialog(action, id, title, message, confirmText, danger) {
        root.dialogAction = action
        root.dialogTargetId = id
        confirmDialog.title = title
        confirmDialog.message = message
        confirmDialog.confirmText = confirmText
        confirmDialog.danger = danger
        confirmDialog.open()
    }

    function runDialogAction() {
        const action = root.dialogAction
        const id = root.dialogTargetId
        root.dialogAction = ""
        root.dialogTargetId = ""
        if (action === "retryJob") retryJob(id)
        else if (action === "cancelJob") cancelJob(id)
        else if (action === "flushFailed") flushFailed()
        else if (action === "deleteFailed") deleteFailedItem(id)
    }

    function retryJob(jobId) {
        root.actionMessage = ""
        actions.call("adminJobs.retry", { jobId: jobId }, function(answer) {
            if (!answer.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to retry job: " + answer.error
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Job retried. New job ID: " + String(answer.value && answer.value.newJobId || "—")
            root.refreshJobs()
        })
    }

    function cancelJob(jobId) {
        root.actionMessage = ""
        actions.call("adminJobs.cancel", { jobId: jobId }, function(answer) {
            if (!answer.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to cancel job: " + answer.error
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Job cancelled."
            root.refreshJobs()
        })
    }

    function retryFailedItem(id) {
        root.actionMessage = ""
        actions.call("adminQueue.retry", { id: id }, function(answer) {
            if (!answer.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to retry failed item: " + answer.error
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Failed item " + String(id) + " retried."
            root.refreshTransport()
        })
    }

    function deleteFailedItem(id) {
        root.actionMessage = ""
        actions.call("adminQueue.delete", { id: id }, function(answer) {
            if (!answer.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to delete failed item: " + answer.error
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Failed item " + String(id) + " deleted."
            if (root.selectedFailedId === String(id)) root.closeFailed()
            root.refreshTransport()
        })
    }

    function flushFailed() {
        root.actionMessage = ""
        actions.call("adminQueue.flush", {}, function(answer) {
            if (!answer.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to flush failed transport: " + answer.error
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Flushed " + String(answer.value.flushed || 0) + " failed message(s)."
            root.closeFailed()
            root.refreshTransport()
        })
    }

    component ChartTitle: DesktopText {
        heading: true
        typeRole: DesktopTheme.text.label
        color: DesktopTheme.color.mutedForeground
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 16

            OpsNotice {
                objectName: "jobsActionNotice"
                width: parent.width
                text: root.actionMessage
                kind: root.actionKind
            }

            DesktopCard {
                objectName: "jobsOverviewCard"
                width: parent.width
                title: "Monitor status"

                Column {
                    width: parent.width
                    spacing: 8

                    OpsReadState { width: parent.width; read: overviewRead; subject: "monitor status" }
                    GridLayout {
                        id: overviewGrid
                        readonly property var counts: root.overview ? root.overview.counts || {} : {}
                        width: parent.width
                        visible: root.overview !== null
                        columns: Math.max(1, Math.min(6, Math.floor(width / 140)))
                        columnSpacing: 12
                        rowSpacing: 12

                        Repeater {
                            model: [
                                { status: "queued", label: "Queued", accent: "info" },
                                { status: "running", label: "Running", accent: "warning" },
                                { status: "finished", label: "Finished", accent: "success" },
                                { status: "failed", label: "Failed", accent: "danger" },
                                { status: "cancelled", label: "Cancelled", accent: "default" }
                            ]
                            delegate: OpsStatCard {
                                Layout.fillWidth: true
                                label: modelData.label
                                accent: modelData.accent
                                value: String(overviewGrid.counts[modelData.status] || 0)
                            }
                        }
                        OpsStatCard {
                            objectName: "jobsActiveCard"
                            Layout.fillWidth: true
                            label: "Active"
                            accent: "info"
                            value: root.overview ? String(root.overview.active) : ""
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "jobsListCard"
                width: parent.width
                title: "Jobs"

                Column {
                    width: parent.width
                    spacing: 10

                    Flow {
                        width: parent.width
                        spacing: 8

                        DesktopComboBox {
                            id: statusField
                            objectName: "jobsStatusFilter"
                            accessibleName: "Status"
                            width: Math.min(130, parent.width)
                            options: [
                                { label: "All statuses", value: "" },
                                { label: "Queued", value: "queued" },
                                { label: "Running", value: "running" },
                                { label: "Finished", value: "finished" },
                                { label: "Failed", value: "failed" },
                                { label: "Cancelled", value: "cancelled" }
                            ]
                            onOptionSelected: root.applyFilters()
                        }

                        DesktopTextField {
                            id: nameField
                            objectName: "jobsNameFilter"
                            width: Math.min(180, parent.width)
                            placeholderText: "Filter by name..."
                            onAccepted: root.applyFilters()
                        }

                        DesktopTextField {
                            id: queueField
                            objectName: "jobsQueueFilter"
                            width: Math.min(180, parent.width)
                            placeholderText: "Filter by queue..."
                            onAccepted: root.applyFilters()
                        }

                        DesktopButton {
                            objectName: "jobsApplyFilters"
                            text: "Apply"
                            size: "sm"
                            variant: "secondary"
                            onClicked: root.applyFilters()
                        }

                        DesktopButton {
                            objectName: "jobsClearFilters"
                            text: "Clear"
                            size: "sm"
                            variant: "ghost"
                            onClicked: root.clearFilters()
                        }
                    }

                    OpsReadState { width: parent.width; read: jobsRead; subject: "jobs" }

                    DesktopText {
                        visible: jobsRead.empty
                        text: "No jobs found"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    Column {
                        width: parent.width
                        spacing: 2
                        ArrowGroup {}
                        Repeater {
                            id: jobRepeater
                            model: jobRows
                            delegate: DesktopListRow {
                                readonly property var job: JSON.parse(model.json)
                                objectName: "jobRow-" + job.jobId
                                width: parent.width
                                title: job.title
                                subtitle: job.summary
                                trailingText: job.progressText || fmt.relative(job.createdAt)
                                selected: root.selectedJobId === job.jobId
                                showSeparator: true
                                onClicked: root.openJob(job.jobId)
                            }
                        }
                    }

                    OpsNotice {
                        width: parent.width
                        text: jobsRead.moreError
                        kind: "error"
                    }

                    DesktopButton {
                        objectName: "jobsLoadMore"
                        visible: !jobsRead.complete
                        text: jobsRead.loadingMore ? "Loading..." : "Load more"
                        size: "sm"
                        variant: "outline"
                        enabled: !jobsRead.loadingMore
                        onClicked: jobsRead.more()
                    }
                }
            }

            DesktopCard {
                id: jobCard
                objectName: "jobsDetailCard"
                width: parent.width
                visible: root.selectedJobId.length > 0
                title: "Job detail"

                Column {
                    width: parent.width
                    spacing: 8

                    OpsReadState { width: parent.width; read: detailRead; subject: "job detail" }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: root.jobDetail !== null

                        RowLayout {
                            width: parent.width
                            spacing: 10
                            DesktopBadge {
                                Layout.alignment: Qt.AlignTop
                                text: String(root.jobDetail ? root.jobDetail.status : "")
                                variant: root.jobDetail && root.jobDetail.status === "failed" ? "danger"
                                    : (root.jobDetail && root.jobDetail.status === "finished" ? "success" : "warning")
                            }
                            DesktopText {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                text: String(root.jobDetail ? (root.jobDetail.title || "Unnamed Job") : "")
                                typeRole: DesktopTheme.text.subtitle
                                color: DesktopTheme.color.foreground
                                wrapMode: Text.WordWrap
                                elide: Text.ElideNone
                            }
                        }

                        Grid {
                            width: parent.width
                            columns: 2
                            columnSpacing: 16
                            rowSpacing: 8

                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Status"; value: root.jobDetail ? String(root.jobDetail.status) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Queue"; value: root.jobDetail ? String(root.jobDetail.queue || "—") : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Job ID"; value: root.jobDetail ? String(root.jobDetail.jobId) : ""; mono: true }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Attempt"; value: root.jobDetail ? String(root.jobDetail.attempt) : "" }
                            OpsKeyValue { objectName: "jobClassName"; width: (parent.width - 16) / 2; label: "Class"; value: root.jobDetail ? String(root.jobDetail.name || "—") : ""; mono: true }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Created"; value: root.jobDetail ? fmt.dateTime(root.jobDetail.createdAt) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Started"; value: root.jobDetail ? fmt.dateTime(root.jobDetail.startedAt) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Finished"; value: root.jobDetail ? fmt.dateTime(root.jobDetail.finishedAt) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Duration"; value: root.jobDetail ? root.jobDetail.durationText : "" }
                        }

                        OpsNotice {
                            width: parent.width
                            visible: root.jobDetail !== null && root.jobDetail.exceptionClass != null
                            text: root.jobDetail ? "Exception: " + String(root.jobDetail.exceptionClass || "") : ""
                            kind: "error"
                        }

                        Row {
                            spacing: 8
                            ArrowGroup {}
                            DesktopButton {
                                objectName: "jobsRetryButton"
                                visible: root.jobDetail !== null && root.jobDetail.canRetry
                                text: "Retry Job"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.askDialog("retryJob", root.selectedJobId, "Retry job?",
                                    "Re-dispatch this job? A new job will be created.", "Retry", false)
                            }
                            DesktopButton {
                                objectName: "jobsCancelButton"
                                visible: root.jobDetail !== null && root.jobDetail.canCancel
                                text: "Cancel Job"
                                size: "sm"
                                variant: "destructive"
                                onClicked: root.askDialog("cancelJob", root.selectedJobId, "Cancel job?",
                                    "Cancel this job? This cannot be undone.", "Cancel Job", true)
                            }
                            DesktopButton {
                                objectName: "jobsCloseDetail"
                                text: "Close"
                                size: "sm"
                                variant: "ghost"
                                onClicked: root.closeJob()
                            }
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "jobsAnalyticsCard"
                width: parent.width
                title: "Analytics"

                Column {
                    width: parent.width
                    spacing: 10

                    OpsRangePresets {
                        id: presets
                        width: parent.width
                        presets: [{ label: "1h", hours: 1 }, { label: "6h", hours: 6 }, { label: "24h", hours: 24 },
                            { label: "7d", hours: 7 * 24 }, { label: "30d", hours: 30 * 24 }]
                        onPicked: hours => root.showPreset(hours)
                    }

                    Flow {
                        width: parent.width
                        spacing: 8
                        DesktopTextField {
                            id: fromField
                            objectName: "jobsAnalyticsFrom"
                            width: Math.min(230, parent.width)
                            label: "From (ISO)"
                            onAccepted: root.loadAnalytics()
                        }
                        DesktopTextField {
                            id: toField
                            objectName: "jobsAnalyticsTo"
                            width: Math.min(230, parent.width)
                            label: "To (ISO)"
                            onAccepted: root.loadAnalytics()
                        }
                        DesktopButton {
                            objectName: "jobsAnalyticsApply"
                            text: "Apply range"
                            size: "sm"
                            variant: "secondary"
                            onClicked: root.loadAnalytics()
                        }
                    }

                    OpsNotice {
                        width: parent.width
                        visible: root.analyticsError.length > 0
                        text: root.analyticsError
                        kind: "error"
                    }

                    OpsReadState { width: parent.width; read: summaryRead; subject: "summary" }

                    DesktopText {
                        objectName: "jobsNoData"
                        visible: root.analyticsSummary !== null && root.analyticsSummary.empty
                        text: "No job data in the selected time range."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    GridLayout {
                        width: parent.width
                        visible: root.analyticsSummary !== null
                        columns: width >= 360 ? 2 : 1
                        columnSpacing: 12
                        rowSpacing: 12
                        OpsStatCard {
                            Layout.fillWidth: true
                            label: "Success rate"
                            value: root.analyticsSummary ? root.analyticsSummary.successText : ""
                        }
                        OpsStatCard {
                            Layout.fillWidth: true
                            label: "Throughput"
                            value: root.analyticsSummary ? root.analyticsSummary.throughputText : ""
                        }
                    }

                    ChartTitle { text: "Job status distribution"; visible: root.statusShares.length > 0 }
                    Row {
                        id: shareBar
                        width: parent.width
                        visible: root.statusShares.length > 0
                        Repeater {
                            model: root.statusShares
                            delegate: Rectangle {
                                width: shareBar.width * modelData.share
                                height: 16
                                color: root.statusColor(modelData.status)
                            }
                        }
                    }
                    Flow {
                        width: parent.width
                        visible: root.statusShares.length > 0
                        spacing: 16
                        Repeater {
                            model: root.statusShares
                            delegate: Row {
                                spacing: 6
                                Rectangle {
                                    anchors.verticalCenter: parent.verticalCenter
                                    width: 8
                                    height: 8
                                    radius: 4
                                    color: root.statusColor(modelData.status)
                                }
                                DesktopText {
                                    objectName: "jobsStatusShare"
                                    text: modelData.text
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                }
                            }
                        }
                    }

                    OpsReadState { width: parent.width; read: timingRead; subject: "timing" }
                    ChartTitle { text: "Execution times"; visible: executionBars.count > 0 }
                    Repeater {
                        id: executionBars
                        model: root.analyticsTiming ? root.analyticsTiming.executionTimes : []
                        delegate: Column {
                            readonly property var time: modelData
                            width: parent.width
                            spacing: 4
                            DesktopText {
                                width: parent.width
                                text: String(time.title)
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }
                            Repeater {
                                model: [
                                    { label: "P95", key: "p95", color: DesktopTheme.color.chart3 },
                                    { label: "Median", key: "median", color: DesktopTheme.color.chart1 },
                                    { label: "Average", key: "average", color: DesktopTheme.color.chart2 }
                                ]
                                delegate: OpsBar {
                                    width: parent.width
                                    label: modelData.label
                                    valueText: time[modelData.key + "Text"]
                                    fraction: time[modelData.key + "Share"]
                                    barColor: modelData.color
                                }
                            }
                        }
                    }
                    Repeater {
                        model: root.analyticsTiming ? root.analyticsTiming.queueLatency : []
                        delegate: DesktopText {
                            width: parent.width
                            text: "Queue latency " + modelData.name + " · avg " + modelData.averageText
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                    }

                    OpsReadState { width: parent.width; read: failuresRead; subject: "failures" }
                    ChartTitle { text: "Top failure types"; visible: failureBars.count > 0 }
                    Repeater {
                        id: failureBars
                        model: root.analyticsFailures ? root.analyticsFailures.topExceptionClasses : []
                        delegate: OpsBar {
                            width: parent.width
                            label: modelData.label
                            labelWidth: Math.min(260, parent.width * 0.4)
                            valueText: String(modelData.count)
                            fraction: modelData.share
                            barColor: DesktopTheme.color.destructive
                        }
                    }
                    DesktopText {
                        visible: text.length > 0
                        text: root.analyticsFailures ? root.analyticsFailures.retryText : ""
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                    Repeater {
                        model: root.analyticsFailures ? (root.analyticsFailures.recentFailures || []).slice(0, 10) : []
                        delegate: DesktopText {
                            width: parent.width
                            text: fmt.dateTime(modelData.failedAt) + " · " + modelData.title
                                + (modelData.exceptionClass ? " · " + modelData.exceptionClass : "")
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "jobsTransportCard"
                width: parent.width
                title: "Transport health"

                Column {
                    width: parent.width
                    spacing: 8
                    OpsReadState { width: parent.width; read: transportRead; subject: "transport status" }
                    Flow {
                        width: parent.width
                        visible: root.transport !== null
                        spacing: 16
                        DesktopText {
                            text: "Async queue: " + (root.transport ? String(root.transport.asyncQueueDepth) : "—")
                            typeRole: DesktopTheme.text.bodySm
                            color: root.transport && Number(root.transport.asyncQueueDepth) > 0 ? DesktopTheme.color.warning : DesktopTheme.color.foreground
                        }
                        DesktopText {
                            text: "Failed queue: " + (root.transport ? String(root.transport.failedQueueDepth) : "—")
                            typeRole: DesktopTheme.text.bodySm
                            color: root.transport && root.transport.failedCount > 0 ? DesktopTheme.color.destructive : DesktopTheme.color.foreground
                        }
                        DesktopText {
                            text: "Consumer: " + (root.transport ? root.transport.consumerText : "—")
                            typeRole: DesktopTheme.text.bodySm
                            color: root.transport && root.transport.consumerRunning ? DesktopTheme.color.success : DesktopTheme.color.destructive
                        }
                    }
                    Row {
                        spacing: 8
                        visible: root.transport !== null && root.transport.failedCount > 0
                        DesktopButton {
                            id: flushButton
                            objectName: "jobsFlushFailed"
                            onVisibleChanged: if (!visible) DesktopKeys.leave(flushButton)
                            text: "Flush Failed Queue"
                            size: "sm"
                            variant: "destructive"
                            onClicked: root.askDialog("flushFailed", "", "Flush failed transport?",
                                "All " + String(root.transport ? root.transport.failedCount : 0)
                                + " failed message(s) will be discarded. This cannot be undone.", "Confirm Flush", true)
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "jobsFailedListCard"
                width: parent.width
                title: "Failed transport messages"

                Column {
                    width: parent.width
                    spacing: 8
                    OpsReadState { width: parent.width; read: failedRead; subject: "failed messages" }
                    DesktopText {
                        visible: failedRead.empty || failedRead.total > root.failedItems.length
                        text: root.failedItems.length === 0 ? "No failed messages"
                            : "The newest " + root.failedItems.length + " of " + failedRead.total + " failed messages"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }
                    Column {
                        width: parent.width
                        spacing: 2
                        ArrowGroup {}
                        Repeater {
                            id: failedRepeater
                            model: failedRows
                            delegate: Rectangle {
                                readonly property var failure: JSON.parse(model.json)
                                readonly property alias viewButton: viewButton
                                width: parent.width
                                implicitHeight: failedContent.implicitHeight + 16
                                height: implicitHeight
                                radius: DesktopTheme.radius.md
                                readonly property bool selected: root.selectedFailedId === String(failure.id)
                                color: selected ? DesktopTheme.color.selected : DesktopTheme.color.card
                                Column {
                                    id: failedContent
                                    x: 10
                                    y: 8
                                    width: parent.width - 20
                                    spacing: 6
                                    RowLayout {
                                        width: parent.width
                                        spacing: 10
                                        DesktopText {
                                            Layout.fillWidth: true
                                            Layout.minimumWidth: 0
                                            Layout.alignment: Qt.AlignVCenter
                                            text: failure.title
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }
                                        DesktopText {
                                            Layout.preferredWidth: DesktopTheme.scaled(110)
                                            Layout.alignment: Qt.AlignVCenter
                                            text: fmt.dateTime(failure.failedAt)
                                            typeRole: DesktopTheme.text.caption
                                            color: selected ? DesktopTheme.color.stateMutedForeground
                                                : DesktopTheme.color.mutedForeground
                                            elide: Text.ElideRight
                                        }
                                    }
                                    Row {
                                        spacing: 6
                                        DesktopButton {
                                            id: viewButton
                                            objectName: "failedItemView-" + String(failure.id)
                                            text: "View"
                                            Accessible.name: text + ": " + failure.title
                                            size: "sm"
                                            variant: "ghost"
                                            onClicked: root.openFailed(failure.id)
                                        }
                                        DesktopButton {
                                            objectName: "failedItemRetry-" + String(failure.id)
                                            text: "Retry"
                                            Accessible.name: text + ": " + failure.title
                                            size: "sm"
                                            variant: "ghost"
                                            onClicked: root.retryFailedItem(failure.id)
                                        }
                                        DesktopButton {
                                            objectName: "failedItemDelete-" + String(failure.id)
                                            text: "Delete"
                                            Accessible.name: text + ": " + failure.title
                                            size: "sm"
                                            variant: "destructive"
                                            onClicked: root.askDialog("deleteFailed", String(failure.id), "Delete failed message?",
                                                "Delete failed message " + String(failure.id) + "? This cannot be undone.", "Delete", true)
                                        }
                                    }
                                }
                            }
                        }
                    }
                    DesktopCard {
                        id: failedCard
                        objectName: "failedItemDetailCard"
                        width: parent.width
                        visible: root.selectedFailedId.length > 0
                        title: "Failed message detail"
                        Column {
                            width: parent.width
                            spacing: 6
                            OpsReadState { width: parent.width; read: failedDetailRead; subject: "failed message" }
                            Column {
                                width: parent.width
                                visible: root.selectedFailed !== null
                                spacing: 4
                                OpsKeyValue { width: parent.width; label: "ID"; value: root.selectedFailed ? String(root.selectedFailed.id) : ""; mono: true }
                                OpsKeyValue { width: parent.width; label: "Message class"; value: root.selectedFailed ? String(root.selectedFailed.messageClass) : ""; mono: true }
                                OpsKeyValue { width: parent.width; label: "Original transport"; value: root.selectedFailed ? String(root.selectedFailed.originalTransport || "—") : "" }
                                OpsKeyValue { width: parent.width; label: "Error"; value: root.selectedFailed ? root.selectedFailed.errorText : "" }
                                OpsKeyValue { width: parent.width; label: "Failed at"; value: root.selectedFailed ? fmt.dateTime(root.selectedFailed.failedAt) : "" }
                                OpsKeyValue { width: parent.width; label: "Retry count"; value: root.selectedFailed ? String(root.selectedFailed.retryCount) : "" }
                                Row {
                                    spacing: 8
                                    ArrowGroup {}
                                    DesktopButton {
                                        text: "Retry"
                                        size: "sm"
                                        variant: "secondary"
                                        onClicked: root.retryFailedItem(root.selectedFailedId)
                                    }
                                    DesktopButton {
                                        text: "Delete"
                                        size: "sm"
                                        variant: "destructive"
                                        onClicked: root.askDialog("deleteFailed", root.selectedFailedId, "Delete failed message?",
                                            "Delete failed message " + root.selectedFailedId + "? This cannot be undone.", "Delete", true)
                                    }
                                    DesktopButton {
                                        text: "Close"
                                        size: "sm"
                                        variant: "ghost"
                                        onClicked: root.closeFailed()
                                    }
                                }
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 16 }
        }
    }

    DesktopDialog {
        id: confirmDialog
        objectName: "jobsConfirmDialog"
        onAccepted: root.runDialogAction()
    }
}
