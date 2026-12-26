import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Scheduler tab: job list/detail, create/edit/delete and lifecycle actions. */
FocusScope {
    id: root
    objectName: "adminSchedulerTab"

    property var client: null
    property var router: null
    property var controller: null

    readonly property alias jobs: jobsRead.rows
    readonly property alias jobsLoading: jobsRead.loading
    readonly property alias jobsError: jobsRead.errorMessage

    readonly property alias commandsData: commandsRead.value
    readonly property alias commandsLoading: commandsRead.loading

    property string selectedJobId: ""
    readonly property var selectedJob: detailRead.value !== null && detailRead.value.publicId === root.selectedJobId
        ? detailRead.value : root.findJob(root.selectedJobId)
    readonly property alias detailLoading: detailRead.loading
    readonly property alias detailError: detailRead.errorMessage

    property bool formOpen: false
    property bool formSaving: false
    /** The button that opened the form. */
    property Item formOpener: null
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

    OpsFormat { id: fmt }

    // The form keeps what it was opened with, so nothing below it changes until it closes.
    ClientRead { id: jobsRead; client: root.client; name: "adminScheduler.jobs"; held: root.formOpen }
    ClientRead {
        id: detailRead
        client: root.client
        name: root.selectedJobId.length > 0 ? "adminScheduler.job" : ""
        parameters: ({ id: root.selectedJobId })
        held: root.formOpen
    }
    ClientRead {
        id: commandsRead
        client: root.client
        name: "adminScheduler.commands"
        onChanged: root.updateParamSchema()
    }
    ClientActions { id: actions; client: root.client }

    DesktopRowModel { id: jobRows; items: root.jobs }

    function refreshAll() {
        jobsRead.retry()
        commandsRead.retry()
    }

    function findJob(publicId) {
        return root.jobs.find(job => job.publicId === publicId) || null
    }

    function openJob(jobId) {
        root.selectedJobId = String(jobId || "")
        detailRead.retry()
    }

    function closeDetail() {
        focusReturn.leave(detailCard, jobRepeater.itemAt(root.jobs.findIndex(job => job.publicId === root.selectedJobId)))
        root.openJob("")
    }

    function commandsFor(jobType) {
        return root.commandsData ? root.commandsData[jobType] || [] : []
    }

    function commandNames(jobType) { return root.commandsFor(jobType).map(command => command.name) }

    function commandOptions(jobType) {
        return [{ label: "Select a command...", value: "" }]
            .concat(root.commandNames(jobType).map(name => ({ label: name, value: name })))
    }

    /** What the server says of the command in the form, or null. */
    function formDefinition() {
        return root.commandsFor(root.formJobType).find(command => command.name === root.formCommand) || null
    }

    function updateParamSchema() {
        const definition = root.formDefinition()
        root.formParamSchema = definition ? definition.parameters : []
    }

    function showForm(opener) {
        root.formOpen = true
        root.formOpener = opener
        // The form has no place on the page until it is laid out.
        Qt.callLater(() => {
            formCard.parent.ensurePolished()
            focusReturn.focusByTab(formName, Qt.TabFocusReason)
        })
    }

    function startCreate() {
        root.showForm(createButton)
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
    }

    function startEdit() {
        if (!root.selectedJob) return
        const job = root.selectedJob
        root.showForm(editButton)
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

    function saveForm() {
        if (root.formSaving) return
        root.formSaving = true
        root.formError = ""
        const job = Object.assign(root.formEditing ? { id: root.editingJobId } : {}, {
            name: formName.text,
            expression: formExpression.text,
            jobType: root.formJobType,
            command: root.formCommand,
            description: formDescription.text,
            parameters: root.formParamSchema.map((parameter, index) => ({
                key: parameter.key,
                type: parameter.type,
                text: paramRepeater.itemAt(index) ? paramRepeater.itemAt(index).fieldText : ""
            }))
        })
        actions.call(root.formEditing ? "adminScheduler.update" : "adminScheduler.create", job, function(answer) {
            root.formSaving = false
            if (!answer.ok) {
                root.formError = answer.code === "invalid_job" ? answer.error
                    : (root.formEditing ? "Failed to update job: " : "Failed to create job: ") + answer.error
                return
            }
            root.actionKind = "success"
            root.actionMessage = root.formEditing ? "Scheduled job updated." : "Scheduled job created."
            root.cancelForm()
            jobsRead.refresh()
            if (answer.value && answer.value.publicId) root.openJob(answer.value.publicId)
        })
    }

    function cancelForm() {
        if (root.formSaving) return
        focusReturn.leave(formCard, root.formOpener)
        root.formOpen = false
        root.formEditing = false
        root.editingJobId = ""
        root.formError = ""
        root.pendingEditParameters = ({})
    }

    function runJobAction(action) {
        if (root.selectedJobId.length === 0) return
        root.actionMessage = ""
        actions.call("adminScheduler." + action, { id: root.selectedJobId }, function(answer) {
            if (!answer.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to " + action + " job: " + answer.error
                return
            }
            root.actionKind = "success"
            if (action === "trigger") {
                root.actionMessage = "Job triggered."
                    + (answer.value && answer.value.occurrenceId ? " Occurrence " + String(answer.value.occurrenceId) : "")
            } else {
                const labels = { pause: "Job paused.", resume: "Job resumed.", enable: "Job enabled.", disable: "Job disabled." }
                root.actionMessage = labels[action] || ("Job " + action + " completed.")
            }
            jobsRead.refresh()
            detailRead.refresh()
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
        actions.call("adminScheduler.delete", { id: id }, function(answer) {
            if (!answer.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to delete job: " + answer.error
                return
            }
            root.actionKind = "success"
            root.actionMessage = "Scheduled job deleted."
            if (root.selectedJobId === id) root.closeDetail()
            jobsRead.refresh()
        })
    }

    OpsFocusReturn { id: focusReturn }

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
                    id: createButton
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
                id: formCard
                objectName: "schedulerFormCard"
                Keys.onEscapePressed: root.cancelForm()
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
                        onAccepted: root.saveForm()
                    }

                    OpsCronField {
                        id: formExpression
                        client: root.client
                        objectName: "schedulerFormExpression"
                        width: parent.width
                        onAccepted: root.saveForm()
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
                        text: root.formDefinition() ? root.formDefinition().description : ""
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                    }

                    DesktopTextField {
                        id: formDescription
                        objectName: "schedulerFormDescription"
                        width: parent.width
                        label: "Description (optional)"
                        onAccepted: root.saveForm()
                    }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: root.formParamSchema.length > 0
                        DesktopText {
                            text: "Parameters"
                            heading: true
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
                                    onAccepted: root.saveForm()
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
                            enabled: !root.formSaving
                            onClicked: root.saveForm()
                        }
                        DesktopButton {
                            objectName: "schedulerFormCancel"
                            text: "Cancel"
                            size: "sm"
                            variant: "ghost"
                            enabled: !root.formSaving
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

                    OpsReadState { width: parent.width; read: jobsRead; subject: "scheduled jobs" }

                    DesktopText {
                        visible: !root.jobsLoading && root.jobsError.length === 0 && root.jobs.length === 0
                        text: "No scheduled jobs found. Create one to get started."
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
                                objectName: "schedulerRow-" + job.publicId
                                width: parent.width
                                title: String(job.name || "Job")
                                subtitle: job.summary
                                trailingText: String(job.status || "")
                                selected: root.selectedJobId === String(job.publicId)
                                showSeparator: true
                                onClicked: root.openJob(job.publicId)
                            }
                        }
                    }
                }
            }

            DesktopCard {
                id: detailCard
                objectName: "schedulerDetailCard"
                width: parent.width
                visible: root.selectedJobId.length > 0
                title: "Scheduled job detail"

                Column {
                    width: parent.width
                    spacing: 8

                    OpsReadState { width: parent.width; read: detailRead; subject: "job detail" }

                    Column {
                        width: parent.width
                        spacing: 8
                        visible: root.detailError.length === 0 && root.selectedJob !== null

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
                            ArrowGroup {}
                            DesktopButton {
                                id: editButton
                                objectName: "schedulerEditButton"
                                text: "Edit"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.startEdit()
                            }
                            DesktopButton {
                                objectName: "schedulerPauseButton"
                                visible: root.selectedJob !== null && root.selectedJob.actions.includes("pause")
                                text: "Pause"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.runJobAction("pause")
                            }
                            DesktopButton {
                                objectName: "schedulerResumeButton"
                                visible: root.selectedJob !== null && root.selectedJob.actions.includes("resume")
                                text: "Resume"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.runJobAction("resume")
                            }
                            DesktopButton {
                                objectName: "schedulerDisableButton"
                                visible: root.selectedJob !== null && root.selectedJob.actions.includes("disable")
                                text: "Disable"
                                size: "sm"
                                variant: "secondary"
                                onClicked: root.runJobAction("disable")
                            }
                            DesktopButton {
                                objectName: "schedulerEnableButton"
                                visible: root.selectedJob !== null && root.selectedJob.actions.includes("enable")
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
                    OpsReadState { width: parent.width; read: commandsRead; subject: "commands" }
                    Column {
                        width: parent.width
                        visible: root.commandsData !== null
                        spacing: 4
                        DesktopText {
                            text: "Messenger: " + root.commandNames("messenger").length + " commands"
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                        }
                        DesktopText {
                            width: parent.width
                            text: root.commandNames("messenger").join(", ")
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                        DesktopText {
                            text: "Console: " + root.commandNames("console").length + " commands"
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                        }
                        DesktopText {
                            width: parent.width
                            text: root.commandNames("console").join(", ")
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
