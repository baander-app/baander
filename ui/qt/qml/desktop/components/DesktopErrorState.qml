import QtQuick
import Baander.DesktopTheme

/** Error state with a retry action. */
FocusScope {
    id: root
    property string title: "Something went wrong"
    property string message: ""
    property string retryText: "Try again"

    readonly property alias titleText: titleLabel
    readonly property alias messageText: messageLabel
    readonly property alias retryButton: retryButton

    signal retryRequested()

    implicitWidth: 320
    implicitHeight: content.implicitHeight
    Accessible.role: Accessible.AlertMessage
    Accessible.name: root.title
    Accessible.description: root.message
    Accessible.focusable: true

    function focusInitial() {
        if (retryButton.visible) retryButton.forceActiveFocus();
        else root.forceActiveFocus();
    }

    Column {
        id: content
        anchors.centerIn: parent
        width: Math.min(parent.width, 420)
        spacing: 10

        DesktopIcon {
            anchors.horizontalCenter: parent.horizontalCenter
            name: "warning"
            size: 28
            tone: "warning"
        }

        DesktopText {
            id: titleLabel
            width: parent.width
            text: root.title
            Accessible.ignored: true
            typeRole: DesktopTheme.text.subtitle
            color: DesktopTheme.color.foreground
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopText {
            id: messageLabel
            width: parent.width
            visible: root.message.length > 0
            text: root.message
            Accessible.ignored: true
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopButton {
            id: retryButton
            anchors.horizontalCenter: parent.horizontalCenter
            visible: root.retryText.length > 0
            text: root.retryText
            variant: "secondary"
            size: "sm"
            onClicked: root.retryRequested()
        }
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: -4
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        radius: DesktopTheme.radius.md
        visible: root.activeFocus
        z: 1000
    }
}
