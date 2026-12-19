import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Rate limiters tab: list every configured limiter and let super admins clear all state. */
FocusScope {
    id: root
    objectName: "adminRateLimitsTab"

    property var api: null
    property var router: null
    property var controller: null
    property bool superAuthorized: false

    readonly property var effectiveApi: api !== null && api !== undefined
        ? api
        : (typeof desktopApi !== "undefined" ? desktopApi : null)

    property var limiters: []
    property int limiterCount: 0
    property bool loading: false
    property string loadError: ""
    property bool clearing: false
    property string actionMessage: ""
    property string actionKind: "info"

    readonly property var limiterRows: {
        const rows = []
        for (let i = 0; i < root.limiters.length; ++i) {
            const entry = root.limiters[i]
            const config = entry.config || ({})
            const policy = String(config.policy || "")
            const policyLabel = policy === "sliding_window" ? "Sliding Window"
                : (policy === "fixed_window" ? "Fixed Window" : policy)
            rows.push([
                String(entry.name),
                policyLabel,
                String(config.limit != null ? config.limit : ""),
                config.interval != null ? String(config.interval) : "—",
                config.description != null ? String(config.description) : ""
            ])
        }
        return rows
    }

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    Component.onCompleted: root.loadLimiters()

    function loadLimiters() {
        root.loading = true
        root.loadError = ""
        net.get("/api/monitor/rate-limiters", {}, function(response) {
            root.loading = false
            if (!response || !response.ok) {
                root.loadError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response) || ({})
            const map = data.limiters && typeof data.limiters === "object" ? data.limiters : ({})
            const names = Object.keys(map).sort()
            const list = []
            for (let i = 0; i < names.length; ++i) list.push({ name: names[i], config: map[names[i]] || ({}) })
            root.limiters = list
            root.limiterCount = data.count != null ? Number(data.count) : list.length
        })
    }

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
        net.remove("/api/monitor/rate-limiters/clear", { confirm: "true" }, function(response) {
            root.clearing = false
            if (!response || !response.ok) {
                root.actionKind = "error"
                root.actionMessage = "Failed to clear rate limiters: " + fmt.apiError(response)
                return
            }
            const data = fmt.payload(response) || ({})
            root.actionKind = "success"
            const cleared = data.limiters && Array.isArray(data.limiters) ? data.limiters.length : 0
            root.actionMessage = data.cleared === false
                ? "Rate limiter clear did not complete."
                : "Cleared rate limiter state for " + cleared + " limiter(s)."
            root.loadLimiters()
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
                    height: 34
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
                onActionActivated: root.loadLimiters()
            }

            DesktopTable {
                objectName: "rateLimitsTable"
                width: parent.width
                height: Math.max(160, root.limiterRows.length * 36 + 40)
                visible: !root.loading && root.loadError.length === 0
                columns: ["Name", "Policy", "Limit", "Interval", "Description"]
                rows: root.limiterRows
                emptyText: "No rate limiters configured"
            }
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
