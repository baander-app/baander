import QtQuick
import Baander.DesktopTheme

/** Error state with a retry action. A right click or the Menu key copies what it says. */
FocusScope {
    id: root
    property string title: "Something went wrong"
    property string message: ""
    property string retryText: "Try again"
    /** For a surface on which muted text is too faint. */
    property color messageColor: DesktopTheme.color.mutedForeground

    readonly property alias titleText: titleLabel
    readonly property alias messageText: messageLabel
    readonly property alias retryButton: retryButton
    readonly property string wholeText: root.message.length > 0 ? root.title + ". " + root.message : root.title

    signal retryRequested()

    implicitWidth: 320
    implicitHeight: content.implicitHeight
    Accessible.role: Accessible.AlertMessage
    Accessible.name: root.title
    Accessible.description: root.message
    Accessible.focusable: true

    DesktopAnnouncement {
        item: root
        text: root.wholeText
    }

    DesktopCopyMenu {
        id: copyMenu
        text: root.wholeText
        label: "Copy message"
    }

    TapHandler {
        acceptedButtons: Qt.RightButton
        // Takes the press, which a page below would open its own menu for.
        gesturePolicy: TapHandler.WithinBounds
        onTapped: point => copyMenu.openAt(root, point.position.x, point.position.y)
    }

    Keys.onPressed: event => {
        if (!DesktopKeys.opensMenu(event)) return;
        copyMenu.openAt(root, root.width / 2, root.height / 2);
        event.accepted = true;
    }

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
            color: root.messageColor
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

    DesktopFocusRing {}
}
