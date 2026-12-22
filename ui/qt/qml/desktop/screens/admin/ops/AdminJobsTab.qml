import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Jobs tab: monitor status, filtered job list and detail, analytics and transport health. */
FocusScope {
    id: root
    objectName: "adminJobsTab"

    property var api: null
    property var router: null
    property var controller: null

    readonly property var effectiveApi: api !== null && api !== undefined
        ? api
        : (typeof desktopApi !== "undefined" ? desktopApi : null)

    readonly property alias overview: overviewRead.value
    readonly property alias overviewLoading: overviewRead.loading

    /** The live read answers at most this many jobs. Older ones are read once, and hold the live read. */
    readonly property int liveJobLimit: 200
    property int jobLimit: 25
    property string jobStatus: ""
    property string jobName: ""
    property string jobQueue: ""
    property var olderJobs: []
    property var olderPage: null
    readonly property var jobPage: root.olderPage !== null ? root.olderPage : (jobsRead.value || ({}))
    readonly property var jobs: jobsRead.rows.concat(root.olderJobs)
    readonly property alias jobsLoading: jobsRead.loading
    property bool jobsLoadingMore: false
    property string jobsMoreError: ""

    property string selectedJobId: ""
    readonly property alias jobDetail: detailRead.value
    readonly property alias jobDetailLoading: detailRead.loading

    property string fromValue: ""
    property string toValue: ""
    property string analyticsError: ""
    readonly property alias analyticsSummary: summaryRead.value
    readonly property alias summaryLoading: summaryRead.loading
    readonly property alias analyticsTiming: timingRead.value
    readonly property alias timingLoading: timingRead.loading
    readonly property alias analyticsFailures: failuresRead.value
    readonly property alias failuresLoading: failuresRead.loading
    readonly property var statusShares: {
        const counts = root.analyticsSummary ? root.analyticsSummary.statusCounts || {} : {}
        const order = ["finished", "failed", "cancelled", "running", "queued"]
        const place = status => order.indexOf(status) >= 0 ? order.indexOf(status) : order.length
        const shown = Object.keys(counts).filter(status => counts[status] > 0).sort((a, b) => place(a) - place(b))
        const total = shown.reduce((sum, status) => sum + counts[status], 0)
        return shown.map(status => ({ status: status, count: counts[status], share: counts[status] / total }))
    }

    readonly property alias transport: transportRead.value
    readonly property alias transportLoading: transportRead.loading

    readonly property alias failedItems: failedRead.rows
    readonly property alias failedLoading: failedRead.loading
    property string selectedFailedId: ""
    readonly property alias selectedFailed: failedDetailRead.value
    readonly property alias failedDetailLoading: failedDetailRead.loading

    property string actionMessage: ""
    property string actionKind: "info"
    property string dialogAction: ""
    property string dialogTargetId: ""

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    component JobRead: DesktopLiveRead {
        api: root.effectiveApi
        families: ["admin-jobs"]
        sampleInterval: 5000
    }
    component RangeRead: JobRead {
        query: ({ from: root.fromValue, to: root.toValue })
        sampleInterval: 30000
    }

    JobRead { id: overviewRead; path: "/api/monitor/status" }
    JobRead {
        id: jobsRead
        path: "/api/monitor/jobs"
        query: root.jobsQuery(root.jobLimit)
        rowsOf: value => value ? value.items : []
        held: root.olderJobs.length > 0
    }
    JobRead {
        id: detailRead
        path: root.selectedJobId.length > 0 ? "/api/monitor/jobs/" + encodeURIComponent(root.selectedJobId) : ""
    }
    RangeRead { id: summaryRead; path: "/api/monitor/analytics/summary" }
    RangeRead { id: timingRead; path: "/api/monitor/analytics/timing" }
    RangeRead {
        id: failuresRead
        path: "/api/monitor/analytics/failures"
        query: ({ from: root.fromValue, to: root.toValue, limit: 50 })
    }
    JobRead { id: transportRead; path: "/api/monitor/transport/status"; sampleInterval: 30000 }
    JobRead { id: failedRead; path: "/api/monitor/transport/failed"; limit: 20; sampleInterval: 30000 }
    JobRead {
        id: failedDetailRead
        path: root.selectedFailedId.length > 0
            ? "/api/monitor/transport/failed/" + encodeURIComponent(root.selectedFailedId) : ""
        sampleInterval: 0
    }

    DesktopRowModel { id: jobRows; keyField: "jobId"; items: root.jobs }
    DesktopRowModel { id: failedRows; keyField: "id"; items: root.failedItems }

    Component.onCompleted: {
        root.showPreset(24)
        for (const read of [overviewRead, jobsRead, transportRead, failedRead]) read.load()
    }

    function jobsQuery(limit) {
        const query = { limit: limit }
        if (root.jobStatus.length > 0) query.status = root.jobStatus
        if (root.jobName.length > 0) query.name = root.jobName
        if (root.jobQueue.length > 0) query.queue = root.jobQueue
        return query
    }

    function applyFilters() {
        root.jobStatus = statusField.value
        root.jobName = nameField.text.trim()
        root.jobQueue = queueField.text.trim()
        root.olderJobs = []
        root.olderPage = null
        root.jobLimit = 25
        root.jobsMoreError = ""
        jobsRead.load()
    }

    function clearFilters() {
        statusField.value = ""
        nameField.text = ""
        queueField.text = ""
        root.applyFilters()
    }

    function loadMoreJobs() {
        if (root.jobsLoadingMore) return
        root.jobsLoadingMore = true
        root.jobsMoreError = ""
        if (root.jobLimit < root.liveJobLimit) {
            root.jobLimit += 25
            jobsRead.fetch(function(answered) {
                root.jobsLoadingMore = false
                if (answered) return
                root.jobLimit -= 25
                root.jobsMoreError = "Could not load more jobs. Try again."
            })
            return
        }
        const query = Object.assign(root.jobsQuery(root.liveJobLimit), { cursor: root.jobPage.next_cursor })
        net.get(jobsRead.path, query, function(response) {
            root.jobsLoadingMore = false
            if (!response || !response.ok) {
                root.jobsMoreError = "Could not load more jobs: " + fmt.apiError(response)
                return
            }
            root.olderPage = fmt.payload(response)
            root.olderJobs = root.olderJobs.concat(root.olderPage.items)
        })
    }

    function jobTime(job) {
        if (!job.startedAt) return "not started"
        const end = job.finishedAt ? Date.parse(job.finishedAt) : Date.now()
        return fmt.durationSeconds((end - Date.parse(job.startedAt)) / 1000)
    }

    function openJob(jobId) {
        root.selectedJobId = String(jobId || "")
        detailRead.show(null, {})
        detailRead.load()
    }

    function closeJob() { root.openJob("") }

    /** After an action on a job, or on the queue of failed messages. */
    function refreshJobs() {
        for (const read of [overviewRead, jobsRead, detailRead]) read.refresh()
    }

    function refreshTransport() {
        for (const read of [transportRead, failedRead, failedDetailRead]) read.refresh()
    }

    function openFailed(id) {
        root.selectedFailedId = String(id || "")
        failedDetailRead.show(null, {})
        failedDetailRead.load()
    }

    function showPreset(hours) {
        // Whole seconds, so the range holds exactly the hours of the preset.
        const to = Math.floor(Date.now() / 1000) * 1000
        fromField.text = root.isoSeconds(to - hours * 3600000)
        toField.text = root.isoSeconds(to)
        root.loadAnalytics()
        presets.hours = hours
    }

    function isoSeconds(time) { return new Date(time).toISOString().slice(0, 19) + "Z" }

    function loadAnalytics() {
        const from = fromField.text.trim()
        const to = toField.text.trim()
        presets.hours = 0
        if (from.length === 0 || to.length === 0) {
            root.analyticsError = "Both range fields are required."
            return
        }
        root.analyticsError = ""
        root.fromValue = from
        root.toValue = to
        for (const read of [summaryRead, timingRead, failuresRead]) read.load()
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
        net.post("/api/monitor/jobs/" + encodeURIComponent(jobId) + "/retry", {}, {}, function(response) {
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to retry job: " + fmt.apiError(response)
                return
            }
            const data = fmt.payload(response) || ({})
            root.actionKind = "success"
            root.actionMessage = "Job retried. New job ID: " + String(data.newJobId || "—")
            root.refreshJobs()
        })
    }

    function cancelJob(jobId) {
        root.actionMessage = ""
        net.post("/api/monitor/jobs/" + encodeURIComponent(jobId) + "/cancel", {}, {}, function(response) {
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to cancel job: " + fmt.apiError(response)
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Job cancelled."
            root.refreshJobs()
        })
    }

    function retryFailedItem(id) {
        root.actionMessage = ""
        net.post("/api/monitor/transport/failed/" + encodeURIComponent(id) + "/retry", {}, {}, function(response) {
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to retry failed item: " + fmt.apiError(response)
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Failed item " + String(id) + " retried."
            root.refreshTransport()
        })
    }

    function deleteFailedItem(id) {
        root.actionMessage = ""
        net.remove("/api/monitor/transport/failed/" + encodeURIComponent(id), {}, function(response) {
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to delete failed item: " + fmt.apiError(response)
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Failed item " + String(id) + " deleted."
            if (root.selectedFailedId === String(id)) root.openFailed("")
            root.refreshTransport()
        })
    }

    function flushFailed() {
        root.actionMessage = ""
        net.post("/api/monitor/transport/failed/flush", {}, { confirm: "true" }, function(response) {
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to flush failed transport: " + fmt.apiError(response)
                return
            }
            const data = fmt.payload(response) || ({})
            root.actionKind = "success"
            root.actionMessage = "Flushed " + String(data.flushed != null ? data.flushed : 0) + " failed message(s)."
            root.openFailed("")
            root.refreshTransport()
        })
    }

    component ChartTitle: DesktopText {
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
                                value: fmt.count(overviewGrid.counts[modelData.status] || 0)
                            }
                        }
                        OpsStatCard {
                            objectName: "jobsActiveCard"
                            Layout.fillWidth: true
                            label: "Active"
                            accent: "info"
                            value: fmt.count((overviewGrid.counts.queued || 0) + (overviewGrid.counts.running || 0))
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
                        visible: jobsRead.value !== null && root.jobs.length === 0
                        text: "No jobs found"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    Column {
                        width: parent.width
                        spacing: 2
                        Repeater {
                            model: jobRows
                            delegate: DesktopListRow {
                                readonly property var job: JSON.parse(model.json)
                                objectName: "jobRow-" + job.jobId
                                width: parent.width
                                title: String(job.name || job.jobId)
                                subtitle: job.status + " · queue " + (job.queue || "—") + " · attempt " + job.attempt
                                    + " · " + root.jobTime(job)
                                trailingText: job.status === "running" && job.progress !== null
                                    ? Math.round(job.progress) + "%" : fmt.relative(job.createdAt)
                                selected: root.selectedJobId === job.jobId
                                showSeparator: true
                                onClicked: root.openJob(job.jobId)
                            }
                        }
                    }

                    OpsNotice {
                        width: parent.width
                        text: root.jobsMoreError
                        kind: "error"
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.olderJobs.length > 0
                        text: "A list of more than " + root.liveJobLimit + " jobs does not update itself. Apply the filters to read it again."
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopButton {
                        objectName: "jobsLoadMore"
                        visible: root.jobPage.has_next_page === true
                        text: root.jobsLoadingMore ? "Loading..." : "Load more"
                        size: "sm"
                        variant: "outline"
                        enabled: !root.jobsLoadingMore
                        onClicked: root.loadMoreJobs()
                    }
                }
            }

            DesktopCard {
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
                                text: String(root.jobDetail ? (root.jobDetail.name || "Unnamed Job") : "")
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
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Created"; value: root.jobDetail ? fmt.dateTime(root.jobDetail.createdAt) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Started"; value: root.jobDetail ? fmt.dateTime(root.jobDetail.startedAt) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Finished"; value: root.jobDetail ? fmt.dateTime(root.jobDetail.finishedAt) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Duration"; value: root.jobDetail ? fmt.durationMs(root.jobDetail.duration) : "" }
                        }

                        OpsNotice {
                            width: parent.width
                            visible: root.jobDetail !== null && root.jobDetail.exceptionClass != null
                            text: root.jobDetail ? "Exception: " + String(root.jobDetail.exceptionClass || "") : ""
                            kind: "error"
                        }

                        Row {
                            spacing: 8
                            DesktopButton {
                                objectName: "jobsRetryButton"
                                visible: root.jobDetail !== null && root.jobDetail.status === "failed" && root.jobDetail.retried !== true
                                text: "Retry Job"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.askDialog("retryJob", root.selectedJobId, "Retry job?",
                                    "Re-dispatch this job? A new job will be created.", "Retry", false)
                            }
                            DesktopButton {
                                objectName: "jobsCancelButton"
                                visible: root.jobDetail !== null && root.jobDetail.cancellable === true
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
                        visible: root.analyticsSummary !== null && root.statusShares.length === 0
                            && !(root.analyticsSummary.throughputPerHour > 0)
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
                            value: root.analyticsSummary ? Math.round(Number(root.analyticsSummary.successRate || 0) * 100) + "%" : ""
                        }
                        OpsStatCard {
                            Layout.fillWidth: true
                            label: "Throughput"
                            value: root.analyticsSummary ? Number(root.analyticsSummary.throughputPerHour || 0).toFixed(1) + "/hr" : ""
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
                                    text: modelData.status.charAt(0).toUpperCase() + modelData.status.slice(1) + " " + modelData.count
                                        + " (" + (modelData.share * 100).toFixed(1) + "%)"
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
                        readonly property var times: root.analyticsTiming ? root.analyticsTiming.executionTimes || [] : []
                        readonly property real longest: times.reduce((max, time) => Math.max(max, time.p95, time.median, time.avg), 0)
                        model: times
                        delegate: Column {
                            readonly property var time: modelData
                            width: parent.width
                            spacing: 4
                            DesktopText {
                                width: parent.width
                                text: String(time.name)
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideRight
                            }
                            Repeater {
                                model: [
                                    { label: "P95", key: "p95", color: DesktopTheme.color.chart3 },
                                    { label: "Median", key: "median", color: DesktopTheme.color.chart1 },
                                    { label: "Average", key: "avg", color: DesktopTheme.color.chart2 }
                                ]
                                delegate: OpsBar {
                                    width: parent.width
                                    label: modelData.label
                                    valueText: fmt.durationMs(time[modelData.key])
                                    fraction: executionBars.longest > 0 ? time[modelData.key] / executionBars.longest : 0
                                    barColor: modelData.color
                                }
                            }
                        }
                    }
                    Repeater {
                        model: root.analyticsTiming ? root.analyticsTiming.queueLatency || [] : []
                        delegate: DesktopText {
                            width: parent.width
                            text: "Queue latency " + modelData.name + " · avg " + fmt.durationMs(modelData.avg)
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }
                    }

                    OpsReadState { width: parent.width; read: failuresRead; subject: "failures" }
                    ChartTitle { text: "Top failure types"; visible: failureBars.count > 0 }
                    Repeater {
                        id: failureBars
                        model: root.analyticsFailures ? root.analyticsFailures.topExceptionClasses || [] : []
                        delegate: OpsBar {
                            width: parent.width
                            label: String(modelData["class"]).split("\\").pop()
                            labelWidth: Math.min(260, parent.width * 0.4)
                            valueText: String(modelData.count)
                            fraction: modelData.count / failureBars.model.reduce((max, entry) => Math.max(max, entry.count), 1)
                            barColor: DesktopTheme.color.destructive
                        }
                    }
                    DesktopText {
                        visible: !!root.analyticsFailures && !!root.analyticsFailures.retryFrequency
                        text: visible ? "Retries: " + root.analyticsFailures.retryFrequency.retried + "/"
                            + root.analyticsFailures.retryFrequency.total + " ("
                            + Math.round(Number(root.analyticsFailures.retryFrequency.rate || 0) * 100) + "%)" : ""
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                    Repeater {
                        model: root.analyticsFailures ? (root.analyticsFailures.recentFailures || []).slice(0, 10) : []
                        delegate: DesktopText {
                            width: parent.width
                            text: fmt.dateTime(modelData.failedAt) + " · " + (modelData.name || modelData.jobId)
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
                            color: root.transport && Number(root.transport.failedQueueDepth) > 0 ? DesktopTheme.color.destructive : DesktopTheme.color.foreground
                        }
                        DesktopText {
                            text: "Consumer: " + (root.transport ? String(root.transport.consumerName || "—") + (root.transport.consumerRunning ? " (running)" : " (stopped)") : "—")
                            typeRole: DesktopTheme.text.bodySm
                            color: root.transport && root.transport.consumerRunning ? DesktopTheme.color.success : DesktopTheme.color.destructive
                        }
                    }
                    Row {
                        spacing: 8
                        visible: root.transport !== null && Number(root.transport.failedQueueDepth || 0) > 0
                        DesktopButton {
                            objectName: "jobsFlushFailed"
                            text: "Flush Failed Queue"
                            size: "sm"
                            variant: "destructive"
                            onClicked: root.askDialog("flushFailed", "", "Flush failed transport?",
                                "All " + String(root.transport ? root.transport.failedQueueDepth : 0)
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
                        readonly property int total: Number(failedRead.meta.total) || 0
                        visible: failedRead.value !== null && (root.failedItems.length === 0 || total > root.failedItems.length)
                        text: root.failedItems.length === 0 ? "No failed messages"
                            : "The newest " + root.failedItems.length + " of " + total + " failed messages"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }
                    Column {
                        width: parent.width
                        spacing: 2
                        Repeater {
                            model: failedRows
                            delegate: Rectangle {
                                readonly property var failure: JSON.parse(model.json)
                                width: parent.width
                                implicitHeight: failedContent.implicitHeight + 16
                                height: implicitHeight
                                radius: DesktopTheme.radius.md
                                color: root.selectedFailedId === String(failure.id) ? DesktopTheme.color.highlight : DesktopTheme.color.card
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
                                            text: String(failure.messageClass || "Message") + " · " + String(failure.id)
                                                + (failure.errorClass ? " · " + String(failure.errorClass) : "")
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }
                                        DesktopText {
                                            Layout.preferredWidth: 110
                                            Layout.alignment: Qt.AlignVCenter
                                            text: fmt.dateTime(failure.failedAt)
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideRight
                                        }
                                    }
                                    Row {
                                        spacing: 6
                                        DesktopButton {
                                            objectName: "failedItemView-" + String(failure.id)
                                            text: "View"
                                            size: "sm"
                                            variant: "ghost"
                                            onClicked: root.openFailed(failure.id)
                                        }
                                        DesktopButton {
                                            objectName: "failedItemRetry-" + String(failure.id)
                                            text: "Retry"
                                            size: "sm"
                                            variant: "ghost"
                                            onClicked: root.retryFailedItem(failure.id)
                                        }
                                        DesktopButton {
                                            objectName: "failedItemDelete-" + String(failure.id)
                                            text: "Delete"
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
                                OpsKeyValue { width: parent.width; label: "Error"; value: root.selectedFailed ? String(root.selectedFailed.errorClass || "—") + (root.selectedFailed.errorMessage ? ": " + String(root.selectedFailed.errorMessage) : "") : "" }
                                OpsKeyValue { width: parent.width; label: "Failed at"; value: root.selectedFailed ? fmt.dateTime(root.selectedFailed.failedAt) : "" }
                                OpsKeyValue { width: parent.width; label: "Retry count"; value: root.selectedFailed ? String(root.selectedFailed.retryCount) : "" }
                                Row {
                                    spacing: 8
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
                                        onClicked: root.openFailed("")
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
