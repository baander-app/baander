import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Read-only SQL over the log messages that the filter selects. */
DesktopScrollArea {
    id: root
    property var client: null
    /** Returns the filter to send, or null when the page shows why there is none. */
    property var filterOf: null
    property bool allowPartial: false
    readonly property alias loading: actions.busy
    property string errorText: ""
    property var result: null
    readonly property var rows: root.result ? root.result.rows || [] : []

    ClientActions { id: actions; client: root.client }
    OpsFormat { id: fmt }

    function run() {
        const filter = root.filterOf()
        if (filter === null) return
        root.errorText = ""
        const query = { sql: input.text, allowPartial: root.allowPartial, filter: filter }
        actions.call("adminLogs.query", query, function(answer) {
            if (answer.ok) root.result = answer.value
            else root.errorText = "Query failed: " + answer.error
        })
    }

    Column {
        width: parent.width
        spacing: 8

        DesktopTextArea {
            id: input
            objectName: "logsSqlInput"
            width: parent.width
            height: 150
            label: "Read-only SQL · selected sources and filters"
            text: "SELECT level, count(*) AS records FROM logs GROUP BY level ORDER BY records DESC"
        }

        Flow {
            width: parent.width
            spacing: 8
            DesktopCheckBox {
                objectName: "logsSqlAllowPartial"
                height: runButton.height
                text: "Allow an incomplete snapshot"
                onToggled: checked => root.allowPartial = checked
            }
            DesktopButton {
                id: runButton
                objectName: "logsSqlRun"
                text: root.loading ? "Running..." : "Run query"
                size: "sm"
                variant: "primary"
                enabled: input.text.trim().length > 0 && !root.loading
                onClicked: root.run()
            }
        }

        Row {
            visible: root.loading
            spacing: 8
            DesktopSpinner { width: 14; height: 14 }
            DesktopText {
                text: "Querying a bounded log snapshot..."
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }
        }

        OpsNotice {
            objectName: "logsSqlError"
            width: parent.width
            text: root.errorText
            kind: "error"
            actionText: "Retry"
            onActionActivated: root.run()
        }

        Column {
            readonly property var snapshot: root.result ? root.result.snapshot || {} : {}
            readonly property var coverage: root.result ? root.result.coverage || {} : {}
            width: parent.width
            visible: root.result !== null && !root.loading
            spacing: 6

            DesktopText {
                width: parent.width
                text: "Snapshot " + (parent.snapshot.id || "") + " · " + fmt.dateTime(parent.snapshot.createdAt) + " · "
                    + (parent.coverage.complete === false ? "Incomplete snapshot" : "Complete coverage")
                    + (root.result && root.result.truncated ? " · Result limit reached" : "")
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }

            AdminLogCoverage {
                width: parent.width
                title: "Query collection issues"
                complete: parent.coverage.complete !== false
                groups: [{ title: "", reasons: parent.coverage.reasons || [] }]
            }

            DesktopTable {
                objectName: "logsSqlResults"
                width: parent.width
                height: Math.max(160, Math.min(360, fittedHeight))
                accessibleName: "Query results"
                columns: root.result ? root.result.columns || [] : []
                rows: root.rows
                emptyText: "No rows returned."
            }
        }
    }
}
