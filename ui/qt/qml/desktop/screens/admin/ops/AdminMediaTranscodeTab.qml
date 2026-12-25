import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Transcode tab of admin media: active sessions and recent history. */
FocusScope {
    id: root
    objectName: "adminMediaTranscodeTab"

    property var client: null

    readonly property alias sessions: sessionsRead.rows
    readonly property alias loading: sessionsRead.loading
    readonly property alias loadError: sessionsRead.errorMessage

    readonly property var activeSessions: root.sessions.filter(session => session.group === "active")
    readonly property var historySessions: root.sessions.filter(session => session.group === "history").slice(0, 20)
    readonly property int activeCount: countState("active")
    readonly property int preparingCount: countState("preparing") + countState("pending")
    readonly property int completedCount: countState("completed")
    readonly property int failedCount: countState("failed")

    anchors.fill: parent
    focus: false

    OpsFormat { id: fmt }

    ClientRead { id: sessionsRead; client: root.client; name: "adminMedia.transcodes" }

    function countState(state) {
        return root.sessions.filter(session => session.state === state).length
    }

    function stateVariant(state) {
        if (state === "failed") return "danger"
        if (state === "completed") return "success"
        if (state === "active" || state === "preparing") return "warning"
        return "default"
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
                    onClicked: sessionsRead.retry()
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
                onActionActivated: sessionsRead.retry()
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
                            DesktopBadge { Layout.alignment: Qt.AlignVCenter; text: modelData.stateText; variant: root.stateVariant(modelData.state) }
                            Column {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                Layout.alignment: Qt.AlignVCenter
                                spacing: 2
                                DesktopText {
                                    width: parent.width
                                    text: modelData.title
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }
                                DesktopText {
                                    width: parent.width
                                    text: modelData.subtitle
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
                            DesktopText {
                                Layout.preferredWidth: DesktopTheme.scaled(120)
                                Layout.alignment: Qt.AlignVCenter
                                horizontalAlignment: Text.AlignRight
                                text: modelData.elapsedText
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
                            DesktopBadge { Layout.alignment: Qt.AlignVCenter; text: modelData.stateText; variant: root.stateVariant(modelData.state) }
                            Column {
                                Layout.fillWidth: true
                                Layout.minimumWidth: 0
                                Layout.alignment: Qt.AlignVCenter
                                spacing: 2
                                DesktopText {
                                    width: parent.width
                                    text: modelData.title
                                    typeRole: DesktopTheme.text.bodySm
                                    color: DesktopTheme.color.foreground
                                    elide: Text.ElideRight
                                }
                                DesktopText {
                                    width: parent.width
                                    text: modelData.subtitle
                                    typeRole: DesktopTheme.text.caption
                                    color: DesktopTheme.color.mutedForeground
                                    elide: Text.ElideRight
                                }
                            }
                            DesktopText {
                                Layout.preferredWidth: DesktopTheme.scaled(120)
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
