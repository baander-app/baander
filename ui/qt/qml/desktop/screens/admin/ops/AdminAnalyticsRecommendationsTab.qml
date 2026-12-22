import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Recommendations analytics tab: coverage, quality, freshness, jobs and job actions. */
FocusScope {
    id: root
    objectName: "adminAnalyticsRecommendationsTab"

    property var api: null
    property var router: null
    property var controller: null

    readonly property var effectiveApi: api !== null && api !== undefined
        ? api
        : (typeof desktopApi !== "undefined" ? desktopApi : null)

    readonly property alias coverage: coverageRead.value
    readonly property alias quality: qualityRead.value
    readonly property alias freshness: freshnessRead.value
    readonly property alias jobs: jobsRead.rows
    readonly property alias coverageLoading: coverageRead.loading
    readonly property alias qualityLoading: qualityRead.loading
    readonly property alias freshnessLoading: freshnessRead.loading
    readonly property alias jobsLoading: jobsRead.loading

    property string mode: "incremental"
    property bool generating: false
    property string actionMessage: ""
    property string actionKind: "info"
    property string dialogAction: ""
    property string dialogJobId: ""

    property string selectedJobId: ""
    readonly property alias selectedJob: detailRead.value
    readonly property alias jobDetailLoading: detailRead.loading

    readonly property var activeJob: {
        for (let i = 0; i < root.jobs.length; ++i) {
            const status = String(root.jobs[i].status || "")
            if (status === "pending" || status === "in_progress") return root.jobs[i]
        }
        return null
    }
    readonly property bool generatingBlocked: root.generating || root.activeJob !== null
    readonly property var sourceQualityRows: {
        const rows = []
        const map = root.quality && root.quality.by_source_type ? root.quality.by_source_type : ({})
        const keys = Object.keys(map)
        for (let i = 0; i < keys.length; ++i) rows.push([keys[i], String(map[keys[i]])])
        return rows
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    component FigureRead: DesktopLiveRead {
        api: root.effectiveApi
        families: ["admin-metadata"]
        sampleInterval: 30000
    }

    FigureRead { id: coverageRead; path: "/api/admin/recommendations/coverage" }
    FigureRead { id: qualityRead; path: "/api/admin/recommendations/source-quality" }
    FigureRead { id: freshnessRead; path: "/api/admin/recommendations/freshness" }
    FigureRead { id: jobsRead; path: "/api/admin/recommendations/jobs"; query: ({ limit: 5 }); sampleInterval: 5000 }
    FigureRead {
        id: detailRead
        path: root.selectedJobId.length > 0
            ? "/api/admin/recommendations/jobs/" + encodeURIComponent(root.selectedJobId) : ""
        sampleInterval: 5000
    }

    DesktopRowModel { id: jobRows; keyField: "public_id"; items: root.jobs }

    Component.onCompleted: root.refreshAll()

    function refreshAll() {
        for (const read of [coverageRead, qualityRead, freshnessRead, jobsRead]) read.load()
    }

    /** After an action that this tab started: what is shown stays until the answers arrive. */
    function refreshShown() {
        for (const read of [coverageRead, qualityRead, freshnessRead, jobsRead, detailRead]) read.refresh()
    }

    function ageText(seconds) {
        if (seconds === null || seconds === undefined) return "—"
        const value = Number(seconds)
        if (!isFinite(value)) return "—"
        if (value < 3600) return Math.floor(value / 60) + " minutes"
        if (value < 86400) return (value / 3600).toFixed(1) + " hours"
        return (value / 86400).toFixed(1) + " days"
    }

    function generate() {
        root.actionMessage = ""
        root.generating = true
        net.post("/api/admin/recommendations/generate", { mode: root.mode }, {}, function(response) {
            root.generating = false
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to generate recommendations: " + fmt.apiError(response)
                return
            }
            const data = fmt.payload(response) || ({})
            root.actionKind = "success"
            if (data.execution === "async") {
                root.actionMessage = "Recommendation generation started (job " + String(data.public_id || data.job_id || "") + ")."
            } else {
                root.actionMessage = "Recommendation generation completed."
            }
            root.refreshShown()
        })
    }

    function askCancel(jobId) {
        root.dialogAction = "cancel"
        root.dialogJobId = String(jobId)
        confirmDialog.title = "Cancel recommendation job?"
        confirmDialog.message = "Cancel recommendation job " + String(jobId) + "? This cannot be undone."
        confirmDialog.confirmText = "Cancel Job"
        confirmDialog.danger = true
        confirmDialog.open()
    }

    function runDialogAction() {
        const action = root.dialogAction
        const id = root.dialogJobId
        root.dialogAction = ""
        root.dialogJobId = ""
        if (action === "cancel") cancelJob(id)
    }

    function cancelJob(publicId) {
        root.actionMessage = ""
        net.remove("/api/admin/recommendations/jobs/" + encodeURIComponent(publicId), {}, function(response) {
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to cancel recommendation job: " + fmt.apiError(response)
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Recommendation job cancelled."
            root.refreshShown()
        })
    }

    function requeueJob(publicId) {
        root.actionMessage = ""
        net.post("/api/admin/recommendations/jobs/" + encodeURIComponent(publicId) + "/requeue", {}, {}, function(response) {
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to requeue recommendation job: " + fmt.apiError(response)
                return
            }
            const data = fmt.payload(response) || ({})
            root.actionKind = "success"
            root.actionMessage = "Recommendation job requeued"
                + (data.public_id ? " as " + String(data.public_id) : "") + "."
            root.refreshShown()
        })
    }

    function openJob(publicId) {
        root.selectedJobId = String(publicId || "")
        detailRead.show(null, {})
        detailRead.load()
    }

    function jobStatusVariant(status) {
        if (status === "completed") return "success"
        if (status === "failed") return "danger"
        if (status === "cancelled") return "default"
        if (status === "in_progress") return "warning"
        return "info"
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            Flow {
                width: parent.width
                spacing: 8

                DesktopComboBox {
                    id: modeField
                    objectName: "recommendationsMode"
                    width: Math.min(170, parent.width)
                    enabled: !root.generatingBlocked
                    options: [
                        { label: "Incremental", value: "incremental" },
                        { label: "Full", value: "full" }
                    ]
                    value: root.mode
                    onOptionSelected: function(value) { root.mode = value }
                }

                DesktopButton {
                    objectName: "recommendationsGenerate"
                    text: root.generatingBlocked ? "Running..." : "Generate"
                    size: "sm"
                    variant: "primary"
                    iconName: "play"
                    enabled: !root.generatingBlocked
                    onClicked: root.generate()
                }

                DesktopButton {
                    objectName: "recommendationsRefresh"
                    text: "Refresh"
                    size: "sm"
                    variant: "secondary"
                    iconName: "refresh"
                    onClicked: root.refreshAll()
                }
            }

            OpsNotice {
                objectName: "recommendationsNotice"
                width: parent.width
                text: root.actionMessage
                kind: root.actionKind
            }

            DesktopCard {
                objectName: "recommendationsActiveJobCard"
                width: parent.width
                visible: root.activeJob !== null
                title: "Active Job"

                Column {
                    width: parent.width
                    spacing: 6
                    Row {
                        spacing: 10
                        DesktopBadge {
                            text: root.activeJob ? String(root.activeJob.status || "") : ""
                            variant: root.activeJob ? root.jobStatusVariant(root.activeJob.status) : "default"
                        }
                        DesktopText {
                            text: root.activeJob && root.activeJob.is_full ? "Full" : "Incremental"
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                        }
                    }
                    DesktopText {
                        width: parent.width
                        text: root.activeJob
                            ? String(root.activeJob.completed_songs || 0) + " / " + String(root.activeJob.total_songs || 0)
                                + " songs · " + Number(root.activeJob.progress_percentage || 0).toFixed(0) + "%"
                                + (root.activeJob.current_strategy ? " · " + String(root.activeJob.current_strategy) : "")
                            : ""
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.foreground
                    }
                    Rectangle {
                        width: parent.width
                        height: 6
                        radius: 3
                        color: DesktopTheme.color.secondary
                        Rectangle {
                            width: parent.width * Math.min(1, Math.max(0, Number(root.activeJob ? root.activeJob.progress_percentage : 0) / 100))
                            height: parent.height
                            radius: 3
                            color: DesktopTheme.color.primary
                        }
                    }
                    Row {
                        spacing: 8
                        DesktopButton {
                            objectName: "recommendationsCancelActive"
                            text: "Cancel"
                            size: "sm"
                            variant: "destructive"
                            onClicked: root.askCancel(root.activeJob.public_id)
                        }
                        DesktopButton {
                            text: "View detail"
                            size: "sm"
                            variant: "ghost"
                            onClicked: root.openJob(root.activeJob.public_id)
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "recommendationsCoverageCard"
                width: parent.width
                title: "Coverage"

                Column {
                    width: parent.width
                    spacing: 6
                    OpsReadState { width: parent.width; read: coverageRead; subject: "coverage" }
                    Column {
                        width: parent.width
                        spacing: 4
                        visible: root.coverage !== null
                        Row {
                            spacing: 12
                            DesktopText {
                                text: root.coverage ? Number(root.coverage.coverage_percentage || 0).toFixed(1) + "%" : "—"
                                typeRole: DesktopTheme.text.title
                                color: DesktopTheme.color.foreground
                            }
                            DesktopText {
                                text: "of tracks have recommendations"
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.mutedForeground
                                anchors.verticalCenter: parent.verticalCenter
                            }
                        }
                        Rectangle {
                            width: parent.width
                            height: 8
                            radius: 4
                            color: DesktopTheme.color.secondary
                            Rectangle {
                                width: parent.width * Math.min(1, Math.max(0, Number(root.coverage ? root.coverage.coverage_percentage : 0) / 100))
                                height: parent.height
                                radius: 4
                                color: DesktopTheme.color.primary
                            }
                        }
                        Row {
                            spacing: 24
                            DesktopText {
                                text: fmt.count(root.coverage ? root.coverage.tracks_with_recommendations : 0) + " covered"
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                            }
                            DesktopText {
                                text: fmt.count(root.coverage ? root.coverage.tracks_without_recommendations : 0) + " uncovered"
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                            }
                            DesktopText {
                                text: fmt.count(root.coverage ? root.coverage.total_tracks : 0) + " total"
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                            }
                        }
                    }
                }
            }

            GridLayout {
                width: parent.width
                columns: width >= 640 ? 2 : 1
                columnSpacing: 12
                rowSpacing: 12

                DesktopCard {
                    objectName: "recommendationsQualityCard"
                    Layout.fillWidth: true
                    Layout.alignment: Qt.AlignTop
                    title: "Source Quality"

                    Column {
                        width: parent.width
                        spacing: 6
                        OpsReadState { width: parent.width; read: qualityRead; subject: "source quality" }
                        Column {
                            width: parent.width
                            spacing: 4
                            visible: root.quality !== null
                            DesktopText {
                                text: "Avg confidence: " + (root.quality ? (Number(root.quality.avg_confidence_score || 0) * 100).toFixed(1) + "%" : "—")
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                            }
                            DesktopTable {
                                visible: root.sourceQualityRows.length > 0
                                width: parent.width
                                height: Math.max(100, root.sourceQualityRows.length * 36 + 40)
                                columns: ["Source Type", "Count"]
                                rows: root.sourceQualityRows
                                emptyText: "No recommendation sources."
                            }
                            DesktopText {
                                visible: root.sourceQualityRows.length === 0
                                text: "No recommendation sources."
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                            }
                        }
                    }
                }

                DesktopCard {
                    objectName: "recommendationsFreshnessCard"
                    Layout.fillWidth: true
                    Layout.alignment: Qt.AlignTop
                    title: "Freshness"

                    Column {
                        width: parent.width
                        spacing: 6
                        OpsReadState { width: parent.width; read: freshnessRead; subject: "freshness" }
                        Column {
                            width: parent.width
                            spacing: 4
                            visible: root.freshness !== null
                            DesktopText {
                                text: "Average age: " + root.ageText(root.freshness ? root.freshness.avg_age_seconds : null)
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                            }
                            DesktopText {
                                text: "Last generated: " + (root.freshness && root.freshness.last_generated_at ? fmt.dateTime(root.freshness.last_generated_at) : "Never")
                                typeRole: DesktopTheme.text.bodySm
                                color: DesktopTheme.color.foreground
                            }
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "recommendationsJobsCard"
                width: parent.width
                title: "Recent Jobs"

                Column {
                    width: parent.width
                    spacing: 6
                    OpsReadState { width: parent.width; read: jobsRead; subject: "jobs" }
                    DesktopText {
                        visible: jobsRead.value !== null && root.jobs.length === 0
                        text: "No jobs yet."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }
                    Column {
                        width: parent.width
                        spacing: 2
                        Repeater {
                            model: jobRows
                            delegate: Rectangle {
                                readonly property var job: JSON.parse(model.json)
                                objectName: "recommendationJob-" + String(job.public_id)
                                width: parent.width
                                height: Math.max(44, jobRow.implicitHeight + 16)
                                radius: DesktopTheme.radius.md
                                color: root.selectedJobId === String(job.public_id)
                                    ? DesktopTheme.color.highlight : DesktopTheme.color.card
                                RowLayout {
                                    id: jobRow
                                    anchors.left: parent.left
                                    anchors.right: parent.right
                                    anchors.leftMargin: 10
                                    anchors.rightMargin: 10
                                    anchors.verticalCenter: parent.verticalCenter
                                    spacing: 10
                                    DesktopBadge {
                                        Layout.alignment: Qt.AlignVCenter
                                        text: String(job.status || "")
                                        variant: root.jobStatusVariant(job.status)
                                    }
                                    DesktopText {
                                        Layout.fillWidth: true
                                        Layout.minimumWidth: 0
                                        Layout.alignment: Qt.AlignVCenter
                                        text: (job.is_full ? "Full" : "Incremental") + " · "
                                            + String(job.completed_songs || 0) + "/" + String(job.total_songs || 0)
                                            + " · " + fmt.dateTime(job.created_at)
                                            + (job.fail_reason ? " · " + String(job.fail_reason) : "")
                                        typeRole: DesktopTheme.text.bodySm
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }
                                    DesktopButton {
                                        objectName: "recommendationJobView-" + String(job.public_id)
                                        Layout.alignment: Qt.AlignVCenter
                                        text: "View"
                                        size: "sm"
                                        variant: "ghost"
                                        onClicked: root.openJob(job.public_id)
                                    }
                                    DesktopButton {
                                        objectName: "recommendationJobRequeue-" + String(job.public_id)
                                        visible: job.status === "failed" || job.status === "cancelled"
                                        Layout.alignment: Qt.AlignVCenter
                                        text: "Retry"
                                        size: "sm"
                                        variant: "secondary"
                                        onClicked: root.requeueJob(job.public_id)
                                    }
                                    DesktopButton {
                                        objectName: "recommendationJobCancel-" + String(job.public_id)
                                        visible: job.status === "pending" || job.status === "in_progress"
                                        Layout.alignment: Qt.AlignVCenter
                                        text: "Cancel"
                                        size: "sm"
                                        variant: "destructive"
                                        onClicked: root.askCancel(job.public_id)
                                    }
                                }
                            }
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "recommendationsJobDetailCard"
                width: parent.width
                visible: root.selectedJobId.length > 0
                title: "Recommendation job detail"

                Column {
                    width: parent.width
                    spacing: 8
                    OpsReadState { width: parent.width; read: detailRead; subject: "job detail" }
                    Column {
                        width: parent.width
                        spacing: 6
                        visible: root.selectedJob !== null
                        RowLayout {
                            width: parent.width
                            spacing: 10
                            DesktopBadge {
                                Layout.alignment: Qt.AlignVCenter
                                text: root.selectedJob ? String(root.selectedJob.status || "") : ""
                                variant: root.selectedJob ? root.jobStatusVariant(root.selectedJob.status) : "default"
                            }
                            DesktopText {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                Layout.alignment: Qt.AlignVCenter
                                text: root.selectedJob ? String(root.selectedJob.public_id || "") : ""
                                typeRole: DesktopTheme.text.bodySm
                                mono: true
                                color: DesktopTheme.color.foreground
                                elide: Text.ElideMiddle
                            }
                        }
                        Grid {
                            width: parent.width
                            columns: 2
                            columnSpacing: 16
                            rowSpacing: 6
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Status"; value: root.selectedJob ? String(root.selectedJob.status || "") : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Mode"; value: root.selectedJob ? (root.selectedJob.is_full ? "Full" : "Incremental") : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Progress"; value: root.selectedJob ? String(root.selectedJob.completed_songs || 0) + " / " + String(root.selectedJob.total_songs || 0) + " songs" : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Percentage"; value: root.selectedJob ? Number(root.selectedJob.progress_percentage || 0).toFixed(1) + "%" : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Current strategy"; value: root.selectedJob && root.selectedJob.current_strategy ? String(root.selectedJob.current_strategy) : "—" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Created"; value: root.selectedJob ? fmt.dateTime(root.selectedJob.created_at) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Started"; value: root.selectedJob ? fmt.dateTime(root.selectedJob.started_at) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Completed"; value: root.selectedJob ? fmt.dateTime(root.selectedJob.completed_at) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Original job"; value: root.selectedJob && root.selectedJob.original_job_id ? String(root.selectedJob.original_job_id) : "—"; mono: true }
                        }
                        OpsNotice {
                            width: parent.width
                            visible: root.selectedJob !== null && root.selectedJob.fail_reason != null
                            text: root.selectedJob ? "Failure: " + String(root.selectedJob.fail_reason || "") : ""
                            kind: "error"
                        }
                        DesktopText {
                            width: parent.width
                            text: root.selectedJob ? "Strategy counts: " + fmt.json(root.selectedJob.strategy_counts) : ""
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                        DesktopText {
                            width: parent.width
                            text: root.selectedJob ? "Metadata: " + fmt.json(root.selectedJob.metadata) : ""
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                        Row {
                            spacing: 8
                            DesktopButton {
                                visible: root.selectedJob !== null && (root.selectedJob.status === "pending" || root.selectedJob.status === "in_progress")
                                text: "Cancel Job"
                                size: "sm"
                                variant: "destructive"
                                onClicked: root.askCancel(root.selectedJobId)
                            }
                            DesktopButton {
                                visible: root.selectedJob !== null && (root.selectedJob.status === "failed" || root.selectedJob.status === "cancelled")
                                text: "Requeue"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.requeueJob(root.selectedJobId)
                            }
                            DesktopButton {
                                text: "Close"
                                size: "sm"
                                variant: "ghost"
                                onClicked: root.openJob("")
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
        objectName: "recommendationsConfirmDialog"
        onAccepted: root.runDialogAction()
    }
}
