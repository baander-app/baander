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

    property var overview: null
    property bool overviewLoading: false
    property string overviewError: ""

    property var jobs: []
    property string jobsCursor: ""
    property string jobsNextCursor: ""
    property bool jobsHasNext: false
    property bool jobsLoading: false
    property bool jobsLoadingMore: false
    property string jobsError: ""
    property string statusFilter: ""

    property string selectedJobId: ""
    property var jobDetail: null
    property bool jobDetailLoading: false
    property string jobDetailError: ""

    property string fromValue: fmt.isoHoursAgo(24)
    property string toValue: fmt.isoNow()
    property var analyticsSummary: null
    property bool summaryLoading: false
    property string summaryError: ""
    property var analyticsTiming: null
    property bool timingLoading: false
    property string timingError: ""
    property var analyticsFailures: null
    property bool failuresLoading: false
    property string failuresError: ""

    property var transport: null
    property bool transportLoading: false
    property string transportError: ""

    property var failedItems: []
    property var failedMeta: ({})
    property bool failedLoading: false
    property string failedError: ""
    property string selectedFailedId: ""
    property var selectedFailed: null
    property bool failedDetailLoading: false
    property string failedDetailError: ""

    property string actionMessage: ""
    property string actionKind: "info"
    property string dialogAction: ""
    property string dialogTargetId: ""

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    Component.onCompleted: root.refreshAll()

    function refreshAll() {
        loadOverview()
        reloadJobs()
        loadAnalytics()
        loadTransport()
        loadFailed()
    }

    function loadOverview() {
        root.overviewLoading = true
        root.overviewError = ""
        net.get("/api/monitor/status", {}, function(response) {
            root.overviewLoading = false
            if (!response || !response.ok) {
                root.overviewError = fmt.apiError(response)
                return
            }
            root.overview = fmt.payload(response)
        })
    }

    function jobsQuery(cursor) {
        const query = { limit: 25 }
        if (root.statusFilter.length > 0) query.status = root.statusFilter
        const name = nameField.text.trim()
        const queue = queueField.text.trim()
        if (name.length > 0) query.name = name
        if (queue.length > 0) query.queue = queue
        if (cursor && cursor.length > 0) query.cursor = cursor
        return query
    }

    function reloadJobs() {
        root.jobsCursor = ""
        root.jobsNextCursor = ""
        root.jobsLoading = true
        root.jobsError = ""
        errText.text = ""
        net.get("/api/monitor/jobs", jobsQuery(""), function(response) {
            root.jobsLoading = false
            if (!response || !response.ok) {
                root.jobsError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response) || ({})
            root.jobs = Array.isArray(data.items) ? data.items : []
            root.jobsNextCursor = data.next_cursor ? String(data.next_cursor) : ""
            root.jobsHasNext = data.has_next_page === true
        })
    }

    function loadMoreJobs() {
        if (!root.jobsHasNext || root.jobsLoadingMore || root.jobsNextCursor.length === 0) return
        root.jobsLoadingMore = true
        root.jobsError = ""
        net.get("/api/monitor/jobs", jobsQuery(root.jobsNextCursor), function(response) {
            root.jobsLoadingMore = false
            if (!response || !response.ok) {
                root.jobsError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response) || ({})
            const more = Array.isArray(data.items) ? data.items : []
            root.jobs = root.jobs.concat(more)
            root.jobsNextCursor = data.next_cursor ? String(data.next_cursor) : ""
            root.jobsHasNext = data.has_next_page === true
        })
    }

    function applyFilters() {
        root.statusFilter = statusField.value
        root.reloadJobs()
    }

    function clearFilters() {
        statusField.value = ""
        nameField.text = ""
        queueField.text = ""
        root.statusFilter = ""
        root.reloadJobs()
    }

    function openJob(jobId) {
        root.selectedJobId = String(jobId || "")
        root.jobDetail = null
        if (root.selectedJobId.length === 0) return
        root.jobDetailLoading = true
        root.jobDetailError = ""
        net.get("/api/monitor/jobs/" + encodeURIComponent(root.selectedJobId), {}, function(response) {
            root.jobDetailLoading = false
            if (!response || !response.ok) {
                root.jobDetailError = fmt.apiError(response)
                return
            }
            root.jobDetail = fmt.payload(response)
        })
    }

    function closeJob() {
        root.selectedJobId = ""
        root.jobDetail = null
        root.jobDetailError = ""
        root.jobDetailLoading = false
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
            root.openJob(jobId)
            root.reloadJobs()
            root.loadOverview()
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
            root.openJob(jobId)
            root.reloadJobs()
            root.loadOverview()
        })
    }

    function loadSummary() {
        root.summaryLoading = true
        root.summaryError = ""
        net.get("/api/monitor/analytics/summary", { from: root.fromValue, to: root.toValue }, function(response) {
            root.summaryLoading = false
            if (!response || !response.ok) {
                root.summaryError = fmt.apiError(response)
                return
            }
            root.analyticsSummary = fmt.payload(response)
        })
    }

    function loadTiming() {
        root.timingLoading = true
        root.timingError = ""
        net.get("/api/monitor/analytics/timing", { from: root.fromValue, to: root.toValue }, function(response) {
            root.timingLoading = false
            if (!response || !response.ok) {
                root.timingError = fmt.apiError(response)
                return
            }
            root.analyticsTiming = fmt.payload(response)
        })
    }

    function loadFailures() {
        root.failuresLoading = true
        root.failuresError = ""
        net.get("/api/monitor/analytics/failures", { from: root.fromValue, to: root.toValue, limit: 50 }, function(response) {
            root.failuresLoading = false
            if (!response || !response.ok) {
                root.failuresError = fmt.apiError(response)
                return
            }
            root.analyticsFailures = fmt.payload(response)
        })
    }

    function loadAnalytics() {
        const from = fromField.text.trim()
        const to = toField.text.trim()
        if (from.length === 0 || to.length === 0) {
            root.analyticsError = "Both range fields are required."
            return
        }
        root.analyticsError = ""
        root.fromValue = from
        root.toValue = to
        loadSummary()
        loadTiming()
        loadFailures()
    }

    property string analyticsError: ""

    function loadTransport() {
        root.transportLoading = true
        root.transportError = ""
        net.get("/api/monitor/transport/status", {}, function(response) {
            root.transportLoading = false
            if (!response || !response.ok) {
                root.transportError = fmt.apiError(response)
                return
            }
            root.transport = fmt.payload(response)
        })
    }

    function loadFailed() {
        root.failedLoading = true
        root.failedError = ""
        net.get("/api/monitor/transport/failed", { page: 1, limit: 20 }, function(response) {
            root.failedLoading = false
            if (!response || !response.ok) {
                root.failedError = fmt.apiError(response)
                return
            }
            const envelope = fmt.envelope(response) || ({})
            root.failedItems = Array.isArray(envelope.data) ? envelope.data : []
            root.failedMeta = envelope.meta || ({})
        })
    }

    function openFailed(id) {
        root.selectedFailedId = String(id || "")
        root.selectedFailed = null
        if (root.selectedFailedId.length === 0) return
        root.failedDetailLoading = true
        root.failedDetailError = ""
        net.get("/api/monitor/transport/failed/" + encodeURIComponent(root.selectedFailedId), {}, function(response) {
            root.failedDetailLoading = false
            if (!response || !response.ok) {
                root.failedDetailError = fmt.apiError(response)
                return
            }
            root.selectedFailed = fmt.payload(response)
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
            root.loadFailed()
            root.loadTransport()
            if (root.selectedFailedId === String(id)) root.openFailed(id)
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
            if (root.selectedFailedId === String(id)) {
                root.selectedFailedId = ""
                root.selectedFailed = null
            }
            root.loadFailed()
            root.loadTransport()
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
            root.selectedFailedId = ""
            root.selectedFailed = null
            root.loadTransport()
            root.loadFailed()
        })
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

                    Row {
                        visible: root.overviewLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText { text: "Loading monitor status..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }
                    OpsNotice {
                        width: parent.width
                        visible: root.overviewError.length > 0
                        text: root.overviewError.length > 0 ? "Failed to load monitor status: " + root.overviewError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.loadOverview()
                    }
                    Flow {
                        width: parent.width
                        visible: !root.overviewLoading && root.overviewError.length === 0
                        spacing: 16
                        Repeater {
                            model: root.overview && root.overview.counts ? Object.keys(root.overview.counts) : []
                            delegate: DesktopText {
                                text: String(modelData) + ": " + String(root.overview.counts[modelData])
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                            }
                        }
                    }
                    DesktopText {
                        visible: !root.overviewLoading && root.overviewError.length === 0 && !root.overview
                        text: "No monitor status available"
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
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
                            onOptionSelected: function(value) { root.statusFilter = value }
                        }

                        DesktopTextField {
                            id: nameField
                            objectName: "jobsNameFilter"
                            width: Math.min(180, parent.width)
                            placeholderText: "Filter by name..."
                        }

                        DesktopTextField {
                            id: queueField
                            objectName: "jobsQueueFilter"
                            width: Math.min(180, parent.width)
                            placeholderText: "Filter by queue..."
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

                    Row {
                        visible: root.jobsLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText { text: "Loading jobs..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }

                    OpsNotice {
                        width: parent.width
                        visible: root.jobsError.length > 0
                        text: root.jobsError.length > 0 ? "Failed to load jobs: " + root.jobsError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.reloadJobs()
                    }

                    DesktopText {
                        visible: !root.jobsLoading && root.jobsError.length === 0 && root.jobs.length === 0
                        text: "No jobs found"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    Column {
                        width: parent.width
                        spacing: 2
                        Repeater {
                            model: root.jobs
                            delegate: DesktopListRow {
                                objectName: "jobRow-" + String(modelData.jobId)
                                width: parent.width
                                title: String(modelData.name || modelData.jobId || "Job")
                                subtitle: String(modelData.status || "") + " · queue " + String(modelData.queue || "—")
                                    + " · attempt " + String(modelData.attempt != null ? modelData.attempt : 0)
                                trailingText: modelData.progress != null ? String(modelData.progress) + "%" : fmt.dateTime(modelData.createdAt)
                                selected: root.selectedJobId === String(modelData.jobId)
                                showSeparator: true
                                onClicked: root.openJob(modelData.jobId)
                            }
                        }
                    }

                    DesktopButton {
                        objectName: "jobsLoadMore"
                        visible: root.jobsHasNext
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

                    Row {
                        visible: root.jobDetailLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText { text: "Loading job detail..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }

                    OpsNotice {
                        width: parent.width
                        visible: root.jobDetailError.length > 0
                        text: root.jobDetailError.length > 0 ? "Failed to load job detail: " + root.jobDetailError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.openJob(root.selectedJobId)
                    }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: !root.jobDetailLoading && root.jobDetailError.length === 0 && root.jobDetail !== null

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

                    Flow {
                        width: parent.width
                        spacing: 8
                        DesktopTextField {
                            id: fromField
                            objectName: "jobsAnalyticsFrom"
                            width: Math.min(230, parent.width)
                            label: "From (ISO)"
                            text: root.fromValue
                        }
                        DesktopTextField {
                            id: toField
                            objectName: "jobsAnalyticsTo"
                            width: Math.min(230, parent.width)
                            label: "To (ISO)"
                            text: root.toValue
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

                    Column {
                        width: parent.width
                        spacing: 6
                        DesktopText { text: "Summary"; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground }
                        Row {
                            visible: root.summaryLoading
                            spacing: 8
                            DesktopSpinner { width: 14; height: 14 }
                            DesktopText { text: "Loading summary..."; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                        }
                        OpsNotice {
                            width: parent.width
                            visible: root.summaryError.length > 0
                            text: root.summaryError.length > 0 ? "Failed to load summary: " + root.summaryError : ""
                            kind: "error"
                            actionText: "Retry"
                            onActionActivated: root.loadSummary()
                        }
                        Column {
                            width: parent.width
                            visible: !root.summaryLoading && root.summaryError.length === 0 && root.analyticsSummary !== null
                            spacing: 4
                            Flow {
                                width: parent.width
                                spacing: 16
                                DesktopText {
                                    text: "Success rate: " + (root.analyticsSummary ? Math.round(Number(root.analyticsSummary.successRate || 0) * 100) + "%" : "—")
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                }
                                DesktopText {
                                    text: "Throughput: " + (root.analyticsSummary ? Number(root.analyticsSummary.throughputPerHour || 0).toFixed(1) + "/hr" : "—")
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                }
                            }
                            Flow {
                                width: parent.width
                                spacing: 8
                                Repeater {
                                    model: root.analyticsSummary && root.analyticsSummary.statusCounts ? Object.keys(root.analyticsSummary.statusCounts) : []
                                    delegate: DesktopBadge {
                                        text: String(modelData) + ": " + String(root.analyticsSummary.statusCounts[modelData])
                                        variant: "outline"
                                    }
                                }
                            }
                        }
                    }

                    Column {
                        width: parent.width
                        spacing: 6
                        DesktopText { text: "Timing"; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground }
                        Row {
                            visible: root.timingLoading
                            spacing: 8
                            DesktopSpinner { width: 14; height: 14 }
                            DesktopText { text: "Loading timing..."; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                        }
                        OpsNotice {
                            width: parent.width
                            visible: root.timingError.length > 0
                            text: root.timingError.length > 0 ? "Failed to load timing: " + root.timingError : ""
                            kind: "error"
                            actionText: "Retry"
                            onActionActivated: root.loadTiming()
                        }
                        Column {
                            width: parent.width
                            visible: !root.timingLoading && root.timingError.length === 0 && root.analyticsTiming !== null
                            spacing: 2
                            Repeater {
                                model: root.analyticsTiming && root.analyticsTiming.executionTimes ? root.analyticsTiming.executionTimes : []
                                delegate: DesktopText {
                                    width: parent.width
                                    text: String(modelData.name) + " · avg " + String(modelData.avg) + " · median " + String(modelData.median)
                                        + " · p95 " + String(modelData.p95)
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
                            Repeater {
                                model: root.analyticsTiming && root.analyticsTiming.queueLatency ? root.analyticsTiming.queueLatency : []
                                delegate: DesktopText {
                                    width: parent.width
                                    text: "Queue latency " + String(modelData.name) + " · avg " + String(modelData.avg)
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
                            DesktopText {
                                visible: root.analyticsTiming && (!root.analyticsTiming.executionTimes || root.analyticsTiming.executionTimes.length === 0)
                                    && (!root.analyticsTiming.queueLatency || root.analyticsTiming.queueLatency.length === 0)
                                text: "No timing data in this range"
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }
                        }
                    }

                    Column {
                        width: parent.width
                        spacing: 6
                        DesktopText { text: "Failures"; typeRole: DesktopTheme.text.label; color: DesktopTheme.color.mutedForeground }
                        Row {
                            visible: root.failuresLoading
                            spacing: 8
                            DesktopSpinner { width: 14; height: 14 }
                            DesktopText { text: "Loading failures..."; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                        }
                        OpsNotice {
                            width: parent.width
                            visible: root.failuresError.length > 0
                            text: root.failuresError.length > 0 ? "Failed to load failures: " + root.failuresError : ""
                            kind: "error"
                            actionText: "Retry"
                            onActionActivated: root.loadFailures()
                        }
                        Column {
                            width: parent.width
                            visible: !root.failuresLoading && root.failuresError.length === 0 && root.analyticsFailures !== null
                            spacing: 2
                            DesktopText {
                                text: "Retries: " + (root.analyticsFailures ? String(root.analyticsFailures.retryFrequency.retried) + "/"
                                    + String(root.analyticsFailures.retryFrequency.total) + " (" + Math.round(Number(root.analyticsFailures.retryFrequency.rate || 0) * 100) + "%)" : "—")
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }
                            Repeater {
                                model: root.analyticsFailures && root.analyticsFailures.topExceptionClasses ? root.analyticsFailures.topExceptionClasses : []
                                delegate: DesktopText {
                                    width: parent.width
                                    text: String(modelData.class) + " · " + String(modelData.count)
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }
                            }
                            Repeater {
                                model: root.analyticsFailures && root.analyticsFailures.recentFailures ? root.analyticsFailures.recentFailures.slice(0, 10) : []
                                delegate: DesktopText {
                                    width: parent.width
                                    text: fmt.dateTime(modelData.failedAt) + " · " + String(modelData.name || modelData.jobId)
                                        + (modelData.exceptionClass ? " · " + String(modelData.exceptionClass) : "")
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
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
                    Row {
                        visible: root.transportLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText { text: "Loading transport status..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }
                    OpsNotice {
                        width: parent.width
                        visible: root.transportError.length > 0
                        text: root.transportError.length > 0 ? "Failed to load transport status: " + root.transportError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.loadTransport()
                    }
                    Flow {
                        width: parent.width
                        visible: !root.transportLoading && root.transportError.length === 0 && root.transport !== null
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
                    Row {
                        visible: root.failedLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText { text: "Loading failed messages..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }
                    OpsNotice {
                        width: parent.width
                        visible: root.failedError.length > 0
                        text: root.failedError.length > 0 ? "Failed to load failed messages: " + root.failedError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.loadFailed()
                    }
                    DesktopText {
                        visible: !root.failedLoading && root.failedError.length === 0 && root.failedItems.length === 0
                        text: "No failed messages"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }
                    Column {
                        width: parent.width
                        spacing: 2
                        Repeater {
                            model: root.failedItems
                            delegate: Rectangle {
                                width: parent.width
                                implicitHeight: failedContent.implicitHeight + 16
                                height: implicitHeight
                                radius: DesktopTheme.radius.md
                                color: root.selectedFailedId === String(modelData.id) ? DesktopTheme.color.highlight : DesktopTheme.color.card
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
                                            text: String(modelData.messageClass || "Message") + " · " + String(modelData.id)
                                                + (modelData.errorClass ? " · " + String(modelData.errorClass) : "")
                                            typeRole: DesktopTheme.text.bodySm
                                            color: DesktopTheme.color.foreground
                                            elide: Text.ElideRight
                                        }
                                        DesktopText {
                                            Layout.preferredWidth: 110
                                            Layout.alignment: Qt.AlignVCenter
                                            text: fmt.dateTime(modelData.failedAt)
                                            typeRole: DesktopTheme.text.caption
                                            color: DesktopTheme.color.mutedForeground
                                            elide: Text.ElideRight
                                        }
                                    }
                                    Row {
                                        spacing: 6
                                        DesktopButton {
                                            objectName: "failedItemView-" + String(modelData.id)
                                            text: "View"
                                            size: "sm"
                                            variant: "ghost"
                                            onClicked: root.openFailed(modelData.id)
                                        }
                                        DesktopButton {
                                            objectName: "failedItemRetry-" + String(modelData.id)
                                            text: "Retry"
                                            size: "sm"
                                            variant: "ghost"
                                            onClicked: root.retryFailedItem(modelData.id)
                                        }
                                        DesktopButton {
                                            objectName: "failedItemDelete-" + String(modelData.id)
                                            text: "Delete"
                                            size: "sm"
                                            variant: "destructive"
                                            onClicked: root.askDialog("deleteFailed", String(modelData.id), "Delete failed message?",
                                                "Delete failed message " + String(modelData.id) + "? This cannot be undone.", "Delete", true)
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
                            Row {
                                visible: root.failedDetailLoading
                                spacing: 8
                                DesktopSpinner { width: 14; height: 14 }
                                DesktopText { text: "Loading failed message..."; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                            }
                            OpsNotice {
                                width: parent.width
                                visible: root.failedDetailError.length > 0
                                text: root.failedDetailError.length > 0 ? "Failed to load failed message: " + root.failedDetailError : ""
                                kind: "error"
                                actionText: "Retry"
                                onActionActivated: root.openFailed(root.selectedFailedId)
                            }
                            Column {
                                width: parent.width
                                visible: !root.failedDetailLoading && root.failedDetailError.length === 0 && root.selectedFailed !== null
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
                                        onClicked: root.selectedFailedId = ""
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

    // A hidden Text item keeps filter error text in the same binding graph without adding chrome.
    Text {
        id: errText
        visible: false
        text: ""
    }

    DesktopDialog {
        id: confirmDialog
        objectName: "jobsConfirmDialog"
        onAccepted: root.runDialogAction()
    }
}
