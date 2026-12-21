import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Scheduler tab: job list/detail, create/edit/delete and lifecycle actions. */
FocusScope {
    id: root
    objectName: "adminSchedulerTab"

    property var api: null
    property var router: null
    property var controller: null

    readonly property var effectiveApi: api !== null && api !== undefined
        ? api
        : (typeof desktopApi !== "undefined" ? desktopApi : null)

    property var jobs: []
    property bool jobsLoading: false
    property string jobsError: ""

    property var commandsData: null
    property bool commandsLoading: false
    property string commandsError: ""

    property string selectedJobId: ""
    property var selectedJob: null
    property bool detailLoading: false
    property string detailError: ""

    property bool formOpen: false
    property bool formEditing: false
    property string editingJobId: ""
    property string formJobType: "messenger"
    property string formCommand: ""
    property var formParamSchema: []
    property string formError: ""
    property string actionMessage: ""
    property string actionKind: "info"
    property string deleteTargetId: ""

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    Component.onCompleted: root.refreshAll()

    function refreshAll() {
        loadJobs()
        loadCommands()
    }

    function findJob(publicId) {
        for (let i = 0; i < root.jobs.length; ++i) {
            if (root.jobs[i] && String(root.jobs[i].publicId) === String(publicId)) return root.jobs[i]
        }
        return null
    }

    function loadJobs() {
        root.jobsLoading = true
        root.jobsError = ""
        net.get("/api/admin/scheduler/jobs", {}, function(response) {
            root.jobsLoading = false
            if (!response || !response.ok) {
                root.jobsError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response)
            root.jobs = Array.isArray(data) ? data : []
            if (root.selectedJobId.length > 0) {
                const found = root.findJob(root.selectedJobId)
                if (found) root.selectedJob = found
            }
        })
    }

    function loadCommands() {
        root.commandsLoading = true
        root.commandsError = ""
        net.get("/api/admin/scheduler/jobs/commands", {}, function(response) {
            root.commandsLoading = false
            if (!response || !response.ok) {
                root.commandsError = fmt.apiError(response)
                return
            }
            root.commandsData = fmt.payload(response) || ({})
            root.updateParamSchema()
        })
    }

    function openJob(jobId) {
        root.selectedJobId = String(jobId || "")
        root.selectedJob = null
        if (root.selectedJobId.length === 0) return
        const cached = root.findJob(root.selectedJobId)
        if (cached) root.selectedJob = cached
        root.detailLoading = true
        root.detailError = ""
        net.get("/api/admin/scheduler/jobs/" + encodeURIComponent(root.selectedJobId), {}, function(response) {
            root.detailLoading = false
            if (!response || !response.ok) {
                root.detailError = fmt.apiError(response)
                return
            }
            root.selectedJob = fmt.payload(response)
        })
    }

    function closeDetail() {
        root.selectedJobId = ""
        root.selectedJob = null
        root.detailError = ""
    }

    function commandsFor(jobType) {
        if (!root.commandsData) return ({})
        const group = jobType === "console" ? root.commandsData.console : root.commandsData.messenger
        return group && typeof group === "object" ? group : ({})
    }

    function commandOptions(jobType) {
        const group = commandsFor(jobType)
        const keys = Object.keys(group).sort()
        const options = [{ label: "Select a command...", value: "" }]
        for (let i = 0; i < keys.length; ++i) options.push({ label: keys[i], value: keys[i] })
        return options
    }

    function updateParamSchema() {
        const group = commandsFor(root.formJobType)
        const definition = group && root.formCommand.length > 0 ? group[root.formCommand] : null
        const parameters = definition && definition.parameters ? definition.parameters : {}
        const list = []
        const keys = Object.keys(parameters)
        for (let i = 0; i < keys.length; ++i) {
            const schema = parameters[keys[i]] || ({})
            list.push({
                key: keys[i],
                type: String(schema.type || "string"),
                description: String(schema.description || ""),
                default: schema.default,
                required: schema.required === true
            })
        }
        root.formParamSchema = list
    }

    function startCreate() {
        root.formOpen = true
        root.formEditing = false
        root.editingJobId = ""
        formName.text = ""
        formExpression.text = ""
        formDescription.text = ""
        root.formJobType = "messenger"
        root.formCommand = ""
        root.formError = ""
        root.pendingEditParameters = ({})
        formTypeField.value = "messenger"
        formCommandField.value = ""
        root.updateParamSchema()
        Qt.callLater(function() { formName.focusInput() })
    }

    function startEdit() {
        if (!root.selectedJob) return
        const job = root.selectedJob
        root.formOpen = true
        root.formEditing = true
        root.editingJobId = String(job.publicId || "")
        formName.text = String(job.name || "")
        formExpression.text = String(job.expression || "")
        formDescription.text = job.description ? String(job.description) : ""
        root.formJobType = String(job.jobType || "messenger")
        root.formCommand = String(job.command || "")
        formTypeField.value = root.formJobType
        formCommandField.value = root.formCommand
        root.formError = ""
        root.pendingEditParameters = job.parameters || ({})
        root.updateParamSchema()
    }

    property var pendingEditParameters: ({})

    function initialParamValue(item) {
        if (root.pendingEditParameters && root.pendingEditParameters[item.key] !== undefined)
            return String(root.pendingEditParameters[item.key])
        if (item.default !== null && item.default !== undefined) return String(item.default)
        return ""
    }

    function collectParameters() {
        const result = {}
        for (let i = 0; i < root.formParamSchema.length; ++i) {
            const schema = root.formParamSchema[i]
            const delegate = paramRepeater.itemAt(i)
            if (!delegate) continue
            const raw = String(delegate.fieldText).trim()
            if (raw.length === 0) continue
            if (schema.type === "integer") {
                const number = Number(raw)
                if (!Number.isInteger(number)) return null
                result[schema.key] = number
            } else if (schema.type === "number") {
                const number = Number(raw)
                if (!isFinite(number)) return null
                result[schema.key] = number
            } else if (schema.type === "boolean") {
                result[schema.key] = raw === "true" || raw === "1"
            } else {
                result[schema.key] = raw
            }
        }
        return result
    }

    function saveForm() {
        root.formError = ""
        const name = formName.text.trim()
        const expression = formExpression.text.trim()
        const description = formDescription.text.trim()
        if (name.length === 0) { root.formError = "Name is required."; return }
        if (expression.length === 0) { root.formError = "Schedule expression is required."; return }
        if (root.formCommand.length === 0) { root.formError = "Command is required."; return }
        const params = root.collectParameters()
        if (params === null) {
            root.formError = "Parameters must match their declared integer or number types."
            return
        }
        const payload = {
            name: name,
            expression: expression,
            jobType: root.formJobType,
            command: root.formCommand,
            description: description.length > 0 ? description : null
        }
        if (Object.keys(params).length > 0) payload.parameters = params
        const path = root.formEditing
            ? "/api/admin/scheduler/jobs/" + encodeURIComponent(root.editingJobId)
            : "/api/admin/scheduler/jobs"
        const method = root.formEditing ? "PUT" : "POST"
        net.call(method, path, payload, {}, function(response) {
            if (!response || !response.ok) {
                root.formError = (root.formEditing ? "Failed to update job: " : "Failed to create job: ") + fmt.apiError(response)
                return
            }
            const job = fmt.payload(response)
            root.actionKind = "success"
            root.actionMessage = root.formEditing ? "Scheduled job updated." : "Scheduled job created."
            root.formOpen = false
            root.formEditing = false
            root.editingJobId = ""
            root.pendingEditParameters = ({})
            root.loadJobs()
            if (job && job.publicId) root.openJob(job.publicId)
        })
    }

    function cancelForm() {
        root.formOpen = false
        root.formEditing = false
        root.editingJobId = ""
        root.formError = ""
        root.pendingEditParameters = ({})
    }

    function runJobAction(action) {
        if (root.selectedJobId.length === 0) return
        root.actionMessage = ""
        const path = "/api/admin/scheduler/jobs/" + encodeURIComponent(root.selectedJobId) + "/" + action
        net.post(path, {}, {}, function(response) {
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to " + action + " job: " + fmt.apiError(response)
                return
            }
            const data = fmt.payload(response)
            root.actionKind = "success"
            if (action === "trigger") {
                root.actionMessage = "Job triggered."
                    + (data && data.occurrenceId ? " Occurrence " + String(data.occurrenceId) : "")
            } else {
                const labels = { pause: "Job paused.", resume: "Job resumed.", enable: "Job enabled.", disable: "Job disabled." }
                root.actionMessage = labels[action] || ("Job " + action + " completed.")
            }
            root.loadJobs()
            root.openJob(root.selectedJobId)
        })
    }

    function askDelete() {
        if (root.selectedJobId.length === 0) return
        root.deleteTargetId = root.selectedJobId
        deleteDialog.open()
    }

    function confirmDelete() {
        const id = root.deleteTargetId
        root.actionMessage = ""
        net.remove("/api/admin/scheduler/jobs/" + encodeURIComponent(id), {}, function(response) {
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to delete job: " + fmt.apiError(response)
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Scheduled job deleted."
            if (root.selectedJobId === id) root.closeDetail()
            root.loadJobs()
        })
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 16

            Row {
                spacing: 8
                DesktopButton {
                    objectName: "schedulerCreateButton"
                    text: "Create Job"
                    size: "sm"
                    variant: "primary"
                    iconName: "plus"
                    onClicked: root.startCreate()
                }
                DesktopButton {
                    objectName: "schedulerRefreshButton"
                    text: "Refresh"
                    size: "sm"
                    variant: "ghost"
                    iconName: "refresh"
                    onClicked: root.refreshAll()
                }
            }

            OpsNotice {
                objectName: "schedulerActionNotice"
                width: parent.width
                text: root.actionMessage
                kind: root.actionKind
            }

            DesktopCard {
                objectName: "schedulerFormCard"
                visible: root.formOpen
                width: parent.width
                title: root.formEditing ? "Edit scheduled job" : "Create scheduled job"

                Column {
                    width: parent.width
                    spacing: 10

                    OpsNotice {
                        objectName: "schedulerFormError"
                        width: parent.width
                        text: root.formError
                        kind: "error"
                    }

                    DesktopTextField {
                        id: formName
                        objectName: "schedulerFormName"
                        width: parent.width
                        label: "Name"
                        placeholderText: "Job name"
                    }

                    DesktopTextField {
                        id: formExpression
                        objectName: "schedulerFormExpression"
                        width: parent.width
                        label: "Schedule expression"
                        placeholderText: "* * * * *"
                    }

                    Row {
                        spacing: 12
                        DesktopText {
                            text: "Schedule: 5-field cron (min hour day month weekday)"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }
                    }

                    Flow {
                        width: parent.width
                        spacing: 8
                        DesktopComboBox {
                            id: formTypeField
                            objectName: "schedulerFormJobType"
                            width: Math.min(180, parent.width)
                            label: "Job Type"
                            options: [
                                { label: "Messenger", value: "messenger" },
                                { label: "Console", value: "console" }
                            ]
                            value: root.formJobType
                            onOptionSelected: function(value) {
                                root.formJobType = value
                                root.formCommand = ""
                                formCommandField.value = ""
                                root.updateParamSchema()
                            }
                        }

                        DesktopComboBox {
                            id: formCommandField
                            objectName: "schedulerFormCommand"
                            width: Math.min(300, parent.width)
                            label: "Command"
                            options: root.commandOptions(root.formJobType)
                            value: root.formCommand
                            onOptionSelected: function(value) {
                                root.formCommand = value
                                root.updateParamSchema()
                            }
                        }
                    }

                    DesktopText {
                        width: parent.width
                        visible: root.formCommand.length > 0
                        text: {
                            const group = root.commandsFor(root.formJobType)
                            const def = group && root.formCommand.length > 0 ? group[root.formCommand] : null
                            return def && def.description ? String(def.description) : ""
                        }
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                    }

                    DesktopTextField {
                        id: formDescription
                        objectName: "schedulerFormDescription"
                        width: parent.width
                        label: "Description (optional)"
                    }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: root.formParamSchema.length > 0
                        DesktopText {
                            text: "Parameters"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                        }
                        Repeater {
                            id: paramRepeater
                            model: root.formParamSchema
                            delegate: Item {
                                id: paramDelegate
                                property alias fieldText: paramField.text
                                width: parent ? parent.width : 0
                                implicitHeight: paramField.implicitHeight
                                height: implicitHeight
                                DesktopTextField {
                                    id: paramField
                                    width: parent.width
                                    label: String(modelData.key) + (modelData.required ? " *" : "")
                                        + (modelData.description.length > 0 ? " (" + modelData.description + ")" : "")
                                    text: root.initialParamValue(modelData)
                                    placeholderText: modelData.default !== null && modelData.default !== undefined
                                        ? String(modelData.default) : ""
                                }
                            }
                        }
                    }

                    Row {
                        spacing: 8
                        DesktopButton {
                            objectName: "schedulerFormSave"
                            text: root.formEditing ? "Save Changes" : "Create Job"
                            size: "sm"
                            variant: "primary"
                            onClicked: root.saveForm()
                        }
                        DesktopButton {
                            objectName: "schedulerFormCancel"
                            text: "Cancel"
                            size: "sm"
                            variant: "ghost"
                            onClicked: root.cancelForm()
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "schedulerJobsCard"
                width: parent.width
                title: "Scheduled jobs"

                Column {
                    width: parent.width
                    spacing: 8

                    Row {
                        visible: root.jobsLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText { text: "Loading scheduled jobs..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }

                    OpsNotice {
                        width: parent.width
                        visible: root.jobsError.length > 0
                        text: root.jobsError.length > 0 ? "Failed to load scheduled jobs: " + root.jobsError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.loadJobs()
                    }

                    DesktopText {
                        visible: !root.jobsLoading && root.jobsError.length === 0 && root.jobs.length === 0
                        text: "No scheduled jobs found. Create one to get started."
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }

                    Column {
                        width: parent.width
                        spacing: 2
                        Repeater {
                            model: root.jobs
                            delegate: DesktopListRow {
                                objectName: "schedulerRow-" + String(modelData.publicId)
                                width: parent.width
                                title: String(modelData.name || "Job")
                                subtitle: String(modelData.expression || "") + " · " + String(modelData.jobType || "") + " " + String(modelData.command || "")
                                    + (modelData.description ? " · " + String(modelData.description) : "")
                                trailingText: String(modelData.status || "")
                                selected: root.selectedJobId === String(modelData.publicId)
                                showSeparator: true
                                onClicked: root.openJob(modelData.publicId)
                            }
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "schedulerDetailCard"
                width: parent.width
                visible: root.selectedJobId.length > 0
                title: "Scheduled job detail"

                Column {
                    width: parent.width
                    spacing: 8

                    Row {
                        visible: root.detailLoading
                        spacing: 8
                        DesktopSpinner { width: 16; height: 16 }
                        DesktopText { text: "Loading job detail..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
                    }

                    OpsNotice {
                        width: parent.width
                        visible: root.detailError.length > 0
                        text: root.detailError.length > 0 ? "Failed to load job detail: " + root.detailError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.openJob(root.selectedJobId)
                    }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: !root.detailLoading && root.detailError.length === 0 && root.selectedJob !== null

                        RowLayout {
                            width: parent.width
                            spacing: 10
                            DesktopBadge {
                                Layout.alignment: Qt.AlignTop
                                text: root.selectedJob ? String(root.selectedJob.status || "") : ""
                                variant: root.selectedJob && root.selectedJob.status === "active" ? "success"
                                    : (root.selectedJob && root.selectedJob.status === "paused" ? "warning" : "danger")
                            }
                            DesktopText {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                text: root.selectedJob ? String(root.selectedJob.name || "") : ""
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
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Expression"; value: root.selectedJob ? String(root.selectedJob.expression || "") : ""; mono: true }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Job type"; value: root.selectedJob ? String(root.selectedJob.jobType || "") : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Command"; value: root.selectedJob ? String(root.selectedJob.command || "") : ""; mono: true }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Last run"; value: root.selectedJob ? fmt.dateTime(root.selectedJob.lastRunAt) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Next run"; value: root.selectedJob ? fmt.dateTime(root.selectedJob.nextRunAt) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Run count"; value: root.selectedJob ? String(root.selectedJob.runCount) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Last failure"; value: root.selectedJob ? fmt.dateTime(root.selectedJob.lastFailureAt) : "" }
                            OpsKeyValue { width: (parent.width - 16) / 2; label: "Last result"; value: root.selectedJob && root.selectedJob.lastResult ? String(root.selectedJob.lastResult) : "—" }
                        }

                        OpsNotice {
                            width: parent.width
                            visible: root.selectedJob !== null && root.selectedJob.lastError != null
                            text: root.selectedJob ? "Last error: " + String(root.selectedJob.lastError || "") : ""
                            kind: "error"
                        }

                        Flow {
                            width: parent.width
                            spacing: 8
                            DesktopButton {
                                objectName: "schedulerEditButton"
                                text: "Edit"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.startEdit()
                            }
                            DesktopButton {
                                objectName: "schedulerPauseButton"
                                visible: root.selectedJob !== null && root.selectedJob.status === "active"
                                text: "Pause"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.runJobAction("pause")
                            }
                            DesktopButton {
                                objectName: "schedulerResumeButton"
                                visible: root.selectedJob !== null && root.selectedJob.status === "paused"
                                text: "Resume"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.runJobAction("resume")
                            }
                            DesktopButton {
                                objectName: "schedulerDisableButton"
                                visible: root.selectedJob !== null && (root.selectedJob.status === "active" || root.selectedJob.status === "paused")
                                text: "Disable"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.runJobAction("disable")
                            }
                            DesktopButton {
                                objectName: "schedulerEnableButton"
                                visible: root.selectedJob !== null && root.selectedJob.status === "disabled"
                                text: "Enable"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.runJobAction("enable")
                            }
                            DesktopButton {
                                objectName: "schedulerTriggerButton"
                                text: "Trigger Now"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.runJobAction("trigger")
                            }
                            DesktopButton {
                                objectName: "schedulerDeleteButton"
                                text: "Delete"
                                size: "sm"
                                variant: "destructive"
                                onClicked: root.askDelete()
                            }
                            DesktopButton {
                                objectName: "schedulerCloseDetail"
                                text: "Close"
                                size: "sm"
                                variant: "ghost"
                                onClicked: root.closeDetail()
                            }
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "schedulerCommandsCard"
                width: parent.width
                title: "Available commands"

                Column {
                    width: parent.width
                    spacing: 6
                    Row {
                        visible: root.commandsLoading
                        spacing: 8
                        DesktopSpinner { width: 14; height: 14 }
                        DesktopText { text: "Loading commands..."; typeRole: DesktopTheme.text.caption; color: DesktopTheme.color.mutedForeground }
                    }
                    OpsNotice {
                        width: parent.width
                        visible: root.commandsError.length > 0
                        text: root.commandsError.length > 0 ? "Failed to load commands: " + root.commandsError : ""
                        kind: "error"
                        actionText: "Retry"
                        onActionActivated: root.loadCommands()
                    }
                    Column {
                        width: parent.width
                        visible: !root.commandsLoading && root.commandsError.length === 0 && root.commandsData !== null
                        spacing: 4
                        DesktopText {
                            text: "Messenger: " + Object.keys(root.commandsFor("messenger")).length + " commands"
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                        }
                        DesktopText {
                            width: parent.width
                            text: Object.keys(root.commandsFor("messenger")).sort().join(", ")
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                        DesktopText {
                            text: "Console: " + Object.keys(root.commandsFor("console")).length + " commands"
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                        }
                        DesktopText {
                            width: parent.width
                            text: Object.keys(root.commandsFor("console")).sort().join(", ")
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }
                }
            }

            Item { width: 1; height: 16 }
        }
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "schedulerDeleteDialog"
        title: "Delete scheduled job?"
        message: "Permanently delete this scheduled job? This cannot be undone."
        confirmText: "Delete"
        danger: true
        onAccepted: root.confirmDelete()
    }
}
