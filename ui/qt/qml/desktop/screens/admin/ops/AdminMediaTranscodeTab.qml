import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Transcode tab of admin media: active sessions and recent history. */
FocusScope {
    id: root
    objectName: "adminMediaTranscodeTab"

    property var api: null

    readonly property var effectiveApi: api !== null && api !== undefined
        ? api
        : (typeof desktopApi !== "undefined" ? desktopApi : null)

    property var sessions: []
    property bool loading: false
    property string loadError: ""
    property string actionMessage: ""
    property string actionKind: "info"

    readonly property var activeSessions: {
        const list = []
        for (let i = 0; i < root.sessions.length; ++i) {
            const state = String(root.sessions[i].state || "")
            if (state === "pending" || state === "preparing" || state === "active") list.push(root.sessions[i])
        }
        return list
    }
    readonly property var historySessions: {
        const list = []
        for (let i = 0; i < root.sessions.length; ++i) {
            const state = String(root.sessions[i].state || "")
            if (state === "completed" || state === "failed" || state === "cancelled") list.push(root.sessions[i])
        }
        return list.slice(0, 20)
    }
    readonly property int activeCount: countState("active")
    readonly property int preparingCount: countState("preparing") + countState("pending")
    readonly property int completedCount: countState("completed")
    readonly property int failedCount: countState("failed")

    anchors.fill: parent
    focus: false
    activeFocusOnTab: true

    OpsApi { id: net; api: root.effectiveApi }
    OpsFormat { id: fmt }

    Component.onCompleted: root.loadSessions()

    function countState(state) {
        let count = 0
        for (let i = 0; i < root.sessions.length; ++i) {
            if (String(root.sessions[i].state || "") === state) count += 1
        }
        return count
    }

    function loadSessions() {
        root.loading = true
        root.loadError = ""
        net.get("/api/transcode/sessions/", {}, function(response) {
            root.loading = false
            if (!response || !response.ok) {
                root.loadError = fmt.apiError(response)
                return
            }
            const data = fmt.payload(response)
            root.sessions = Array.isArray(data) ? data : []
        })
    }

    function stateLabel(state) {
        const value = String(state || "")
        return value.length > 0 ? value.charAt(0).toUpperCase() + value.slice(1) : "Unknown"
    }

    function stateVariant(state) {
        if (state === "failed") return "danger"
        if (state === "completed") return "success"
        if (state === "active" || state === "preparing") return "warning"
        return "default"
    }

    function elapsed(iso) {
        if (!iso) return "—"
        const date = new Date(iso)
        if (isNaN(date.getTime())) return "—"
        return fmt.durationSeconds(Math.max(0, Math.floor((Date.now() - date.getTime()) / 1000)))
    }

    DesktopScrollArea {
        anchors.fill: parent

        Column {
            x: 24
            y: 20
            width: Math.max(0, parent.width - 48)
            spacing: 14

            Row {
                spacing: 8
                DesktopButton {
                    objectName: "transcodeRefresh"
                    text: "Refresh"
                    size: "sm"
                    variant: "secondary"
                    iconName: "refresh"
                    onClicked: root.loadSessions()
                }
            }

            Row {
                visible: root.loading
                spacing: 8
                DesktopSpinner { width: 16; height: 16 }
                DesktopText { text: "Loading transcode sessions..."; typeRole: DesktopTheme.text.bodySm; color: DesktopTheme.color.mutedForeground }
            }

            OpsNotice {
                objectName: "transcodeError"
                width: parent.width
                visible: root.loadError.length > 0
                text: root.loadError.length > 0 ? "Failed to load transcode sessions: " + root.loadError : ""
                kind: "error"
                actionText: "Retry"
                onActionActivated: root.loadSessions()
            }

            GridLayout {
                width: parent.width
                columns: width >= 560 ? 4 : 2
                columnSpacing: 12
                rowSpacing: 12
                visible: !root.loading && root.loadError.length === 0

                OpsStatCard { objectName: "transcodeActiveCard"; Layout.fillWidth: true; Layout.minimumWidth: 130; label: "Active"; value: String(root.activeCount); accent: "info" }
                OpsStatCard { objectName: "transcodePreparingCard"; Layout.fillWidth: true; Layout.minimumWidth: 130; label: "Preparing"; value: String(root.preparingCount); accent: "warning" }
                OpsStatCard { objectName: "transcodeCompletedCard"; Layout.fillWidth: true; Layout.minimumWidth: 130; label: "Completed"; value: String(root.completedCount); accent: "success" }
                OpsStatCard { objectName: "transcodeFailedCard"; Layout.fillWidth: true; Layout.minimumWidth: 130; label: "Failed"; value: String(root.failedCount); accent: root.failedCount > 0 ? "danger" : "default" }
            }

            DesktopCard {
                objectName: "transcodeActiveCardBox"
                width: parent.width
                visible: !root.loading && root.loadError.length === 0
                title: "Active Sessions"

                Column {
                    width: parent.width
                    spacing: 8
                    DesktopText {
                        visible: root.activeSessions.length === 0
                        text: "No active transcode sessions"
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                    }
                    Repeater {
                        model: root.activeSessions
                        delegate: RowLayout {
                            width: parent.width
                            spacing: 12
                            DesktopBadge { Layout.alignment: Qt.AlignVCenter; text: root.stateLabel(modelData.state); variant: root.stateVariant(modelData.state) }
                            Column {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                Layout.alignment: Qt.AlignVCenter
                                spacing: 2
                                DesktopText {
                                    width: parent.width
                                    text: String(modelData.priority || "normal") + " · video " + fmt.truncate(modelData.videoId, 8)
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }
                                DesktopText {
                                    width: parent.width
                                    text: "Session " + fmt.truncate(modelData.publicId, 12)
                                        + (modelData.currentSegmentIndex != null ? " · seg " + String(modelData.currentSegmentIndex) : "")
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
                            DesktopText {
                                Layout.preferredWidth: 120
                                Layout.alignment: Qt.AlignVCenter
                                horizontalAlignment: Text.AlignRight
                                text: root.elapsed(modelData.createdAt)
                                typeRole: DesktopTheme.text.caption
                                color: DesktopTheme.color.mutedForeground
                                elide: Text.ElideRight
                            }
                        }
                    }
                }
            }

            DesktopCard {
                objectName: "transcodeHistoryCardBox"
                width: parent.width
                visible: !root.loading && root.loadError.length === 0 && root.historySessions.length > 0
                title: "Recent History"

                Column {
                    width: parent.width
                    spacing: 8
                    Repeater {
                        model: root.historySessions
                        delegate: RowLayout {
                            width: parent.width
                            spacing: 12
                            DesktopBadge { Layout.alignment: Qt.AlignVCenter; text: root.stateLabel(modelData.state); variant: root.stateVariant(modelData.state) }
                            Column {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                Layout.alignment: Qt.AlignVCenter
                                spacing: 2
                                DesktopText {
                                    width: parent.width
                                    text: String(modelData.priority || "normal") + " · video " + fmt.truncate(modelData.videoId, 8)
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }
                                DesktopText {
                                    width: parent.width
                                    text: "Session " + fmt.truncate(modelData.publicId, 12)
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
                            DesktopText {
                                Layout.preferredWidth: 120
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

            DesktopText {
                visible: !root.loading && root.loadError.length === 0 && root.sessions.length === 0
                text: "No transcode sessions"
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
            }

            Item { width: 1; height: 16 }
        }
    }
}
