import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Rate limiters tab: list every configured limiter and let super admins clear all state. */
FocusScope {
    id: root
    objectName: "adminRateLimitsTab"

    property var client: null
    property var router: null
    property var controller: null
    property bool superAuthorized: false

    readonly property alias loading: limitersRead.loading
    readonly property alias loadError: limitersRead.errorMessage
    property bool clearing: false
    property string actionMessage: ""
    property string actionKind: "info"

    readonly property var limiters: limitersRead.value ? limitersRead.value.limiters : []
    readonly property var limiterRows: root.limiters.map(one => [one.name, one.policyText, one.limitText, one.intervalText, one.description])

    anchors.fill: parent
    focus: false

    ClientRead { id: limitersRead; client: root.client; name: "adminDiagnostics.rateLimiters" }
    ClientActions { id: actions; client: root.client }

    function askClear() {
        clearDialog.open()
    }

    function clearAll() {
        if (!root.superAuthorized) {
            root.actionKind = "error"
            root.actionMessage = "Only super admins can clear rate limiters."
            return
        }
        root.clearing = true
        root.actionMessage = ""
        actions.call("adminDiagnostics.clearRateLimiters", {}, function(answer) {
            root.clearing = false
            if (!answer.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to clear rate limiters: " + answer.error
                return
            }
            root.actionKind = "success"
            root.actionMessage = answer.value.cleared === false
                ? "Rate limiter clear did not complete."
                : "Cleared rate limiter state for " + (answer.value.limiters || []).length + " limiter(s)."
            limitersRead.refresh()
        })
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            Row {
                width: parent.width

                DesktopText {
                    visible: !root.superAuthorized
                    width: parent.width
                    text: "Only super admins can clear rate limiters."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                Item {
                    visible: root.superAuthorized
                    width: parent.width
                    height: DesktopTheme.scaled(34)
                    DesktopButton {
                        objectName: "rateLimitsClearButton"
                        visible: root.superAuthorized
                        anchors.right: parent.right
                        anchors.verticalCenter: parent.verticalCenter
                        text: root.clearing ? "Clearing..." : "Clear All"
                        size: "sm"
                        variant: "destructive"
                        enabled: !root.clearing
                        onClicked: root.askClear()
                    }
                }
            }

            OpsNotice {
                objectName: "rateLimitsNotice"
                width: parent.width
                text: root.actionMessage
                kind: root.actionKind
            }

            Row {
                visible: root.loading
                spacing: 8
                DesktopSpinner { width: 16; height: 16 }
                DesktopText { text: "Loading rate limiters..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
            }

            OpsNotice {
                width: parent.width
                visible: root.loadError.length > 0
                text: root.loadError.length > 0 ? "Error loading rate limiters: " + root.loadError : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: limitersRead.retry()
            }

            DesktopTable {
                objectName: "rateLimitsTable"
                width: parent.width
                height: Math.max(160, fittedHeight)
                visible: !root.loading && root.loadError.length === 0
                accessibleName: "Rate limiters"
                columns: ["Name", "Policy", "Limit", "Interval", "Description"]
                rows: root.limiterRows
                emptyText: "No rate limiters configured"
            }

            Item { width: 1; height: 16 }
        }
    }

    DesktopDialog {
        id: clearDialog
        objectName: "rateLimitsClearDialog"
        title: "Clear all rate limiters?"
        message: "All rate limiter state will be cleared from Redis. This resets limits for every limiter and unblocks all rate-limited clients."
        confirmText: root.clearing ? "Clearing..." : "Confirm Clear"
        danger: true
        onAccepted: root.clearAll()
    }
}
