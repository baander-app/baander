import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property bool open: false
    property string title: ""
    property string message: ""
    property string acceptText: "Accept"
    property string declineText: "Decline"
    property int timeoutSeconds: 30
    property int remainingSeconds: timeoutSeconds
    property bool externalCountdown: false
    property bool wasOpen: false
    property var savedFocusItem: null

    readonly property string countdownText: remainingSeconds + " s"

    property alias acceptButton: acceptButton
    property alias declineButton: declineButton
    property alias countdownLabel: countdownLabel

    signal accepted()
    signal declined()
    signal timedOut()
    signal closed()

    visible: open
    width: parent ? parent.width : 0
    height: parent ? parent.height : 0
    z: 200

    function activateOpen() {
        if (root.wasOpen) return;
        root.wasOpen = true;
        if (!root.externalCountdown) root.remainingSeconds = root.timeoutSeconds;
        root.savedFocusItem = root.Window.activeFocusItem;
        root.declineButton.forceActiveFocus();
    }

    function deactivateOpen() {
        if (!root.wasOpen) return;
        root.wasOpen = false;
        const target = root.savedFocusItem;
        if (target && target.visible) target.forceActiveFocus();
        root.savedFocusItem = null;
        root.closed();
    }

    function accept() {
        if (!root.open) return;
        root.accepted();
        if (root.open) root.open = false;
    }

    function decline() {
        if (!root.open) return;
        root.declined();
        if (root.open) root.open = false;
    }

    onOpenChanged: {
        if (open) activateOpen();
        else deactivateOpen();
    }

    Component.onCompleted: {
        if (open) activateOpen();
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
        opacity: 0.75
    }

    Rectangle {
        id: card
        anchors.centerIn: parent
        width: Math.min(Math.max(0, root.width) - 2 * Theme.space.xl, Theme.space.xl3 * 7)
        height: content.implicitHeight + 2 * Theme.space.lg
        radius: Theme.radius.xl
        color: Theme.color.popover
        border.color: Theme.color.border
        border.width: 2

        Column {
            id: content
            x: Theme.space.lg
            y: Theme.space.lg
            width: card.width - 2 * Theme.space.lg
            spacing: Theme.space.md

            TypeText {
                width: parent.width
                visible: text.length > 0
                text: root.title
                typeRole: Theme.text.title
                color: Theme.color.foreground
                horizontalAlignment: Text.AlignLeft
                wrapMode: Text.WordWrap
            }

            TypeText {
                width: parent.width
                visible: text.length > 0
                text: root.message
                typeRole: Theme.text.body
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
                wrapMode: Text.WordWrap
            }

            TypeText {
                id: countdownLabel
                width: parent.width
                text: root.countdownText
                typeRole: Theme.text.timecode
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
            }

            Item {
                width: parent.width
                height: buttonsRow.height

                Row {
                    id: buttonsRow
                    anchors.right: parent.right
                    spacing: Theme.space.sm

                    FocusButton {
                        id: declineButton
                        text: root.declineText
                        variant: "secondary"
                        onActivated: root.decline()
                    }

                    FocusButton {
                        id: acceptButton
                        text: root.acceptText
                        variant: "primary"
                        onActivated: root.accept()
                    }
                }
            }
        }
    }

    Timer {
        id: countdownTimer
        interval: 1000
        repeat: true
        running: root.open && !root.externalCountdown && root.remainingSeconds > 0
        onTriggered: {
            if (root.externalCountdown) return;
            root.remainingSeconds -= 1;
            if (root.remainingSeconds <= 0) {
                root.timedOut();
                if (root.open) root.open = false;
            }
        }
    }

    Keys.onPressed: function(event) {
        if (!root.open) return;
        if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.decline();
            event.accepted = true;
        } else if (event.key === Qt.Key_Left || event.key === Qt.Key_Right) {
            if (root.declineButton.activeFocus) root.acceptButton.forceActiveFocus();
            else if (root.acceptButton.activeFocus) root.declineButton.forceActiveFocus();
            event.accepted = true;
        }
    }
}
