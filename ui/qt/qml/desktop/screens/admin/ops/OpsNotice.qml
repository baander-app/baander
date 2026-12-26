import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Inline admin banner for action feedback, validation errors and refusals. */
Rectangle {
    id: root

    property string kind: "info"
    property string text: ""
    property string actionText: ""
    readonly property alias messageText: messageLabel
    readonly property alias actionButton: actionButton

    signal actionActivated()

    function tint() {
        switch (root.kind) {
        case "error": return DesktopTheme.color.destructive
        case "warning": return DesktopTheme.color.warning
        case "success": return DesktopTheme.color.success
        default: return DesktopTheme.color.info
        }
    }

    Accessible.role: Accessible.AlertMessage
    Accessible.name: root.text
    visible: root.text.length > 0
    height: visible ? implicitHeight : 0
    implicitHeight: contentRow.implicitHeight + 16
    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.card
    border.width: 1
    border.color: root.tint()
    clip: true

    DesktopAnnouncement {
        item: root
        text: root.text
        urgent: root.kind === "error"
    }

    Row {
        id: contentRow
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.verticalCenter: parent.verticalCenter
        anchors.leftMargin: 12
        anchors.rightMargin: 12
        spacing: 10

        Rectangle {
            width: 4
            height: Math.min(32, Math.max(16, messageLabel.implicitHeight))
            radius: 2
            color: root.tint()
            anchors.verticalCenter: parent.verticalCenter
        }

        DesktopText {
            id: messageLabel
            width: Math.max(0, parent.width - 14 - (actionButton.visible ? actionButton.width + 10 : 0))
            text: root.text
            Accessible.ignored: true
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.foreground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopButton {
            id: actionButton
            visible: root.actionText.length > 0
            text: root.actionText
            size: "sm"
            variant: "ghost"
            anchors.verticalCenter: parent.verticalCenter
            onClicked: root.actionActivated()
        }
    }
}
