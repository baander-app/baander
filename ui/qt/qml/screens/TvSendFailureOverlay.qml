import QtQuick
import Baander.Theme
import Baander.Components

/**
 * Shown when an accepted send's prepare fails. It names the failure and offers the previous
 * member's item at its stored position, if one played; nothing restarts until Resume is chosen.
 */
FocusScope {
    id: root
    objectName: "tvSendFailureOverlay"
    property bool failureOpen: false
    property string senderName: ""
    property string message: ""
    /** Empty when nothing played before the send. */
    property string resumeText: ""
    readonly property bool canResume: resumeText.length > 0
    property string previousMemberName: ""
    property double previousPosition: 0
    property bool wasOpen: false
    property var savedFocusItem: null
    property alias resumeButton: resumeControl
    property alias dismissButton: dismissControl
    property alias titleText: titleLabel
    property alias messageText: messageLabel
    property alias resumeDetailText: resumeDetailLabel

    signal resumeRequested()
    signal dismissed()

    visible: failureOpen
    enabled: failureOpen
    z: 310
    width: parent ? parent.width : 0
    height: parent ? parent.height : 0

    function formatPosition(seconds) {
        const total = Math.max(0, Math.floor(seconds));
        const hours = Math.floor(total / 3600);
        const minutes = Math.floor((total % 3600) / 60);
        const secs = total % 60;
        const two = function(value) { return value < 10 ? "0" + value : String(value); };
        return hours > 0
            ? hours + ":" + two(minutes) + ":" + two(secs)
            : two(minutes) + ":" + two(secs);
    }

    function focusInitial() {
        if (root.failureOpen) (root.canResume ? resumeControl : dismissControl).forceActiveFocus();
    }

    function resume() {
        if (!root.failureOpen) return;
        root.resumeRequested();
    }

    function dismiss() {
        if (!root.failureOpen) return;
        root.dismissed();
    }

    function activateOpen() {
        if (root.wasOpen) return;
        root.wasOpen = true;
        root.savedFocusItem = root.Window.activeFocusItem;
        root.focusInitial();
    }

    function deactivateOpen() {
        if (!root.wasOpen) return;
        root.wasOpen = false;
        const target = root.savedFocusItem;
        if (target && target.visible) target.forceActiveFocus();
        root.savedFocusItem = null;
    }

    onFailureOpenChanged: {
        if (failureOpen) activateOpen();
        else deactivateOpen();
    }

    Component.onCompleted: {
        if (failureOpen) activateOpen();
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
                id: titleLabel
                width: parent.width
                text: root.senderName.length > 0
                    ? "Couldn't play " + root.senderName + "'s send"
                    : "Couldn't play the send"
                typeRole: Theme.text.title
                color: Theme.color.foreground
                horizontalAlignment: Text.AlignLeft
                wrapMode: Text.WordWrap
            }

            TypeText {
                id: messageLabel
                width: parent.width
                text: root.message
                typeRole: Theme.text.body
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
                wrapMode: Text.WordWrap
            }

            TypeText {
                id: resumeDetailLabel
                width: parent.width
                visible: text.length > 0
                text: root.previousMemberName.length > 0
                    ? root.previousMemberName + " was at " + root.formatPosition(root.previousPosition)
                    : ""
                typeRole: Theme.text.body
                color: Theme.color.mutedForeground
                horizontalAlignment: Text.AlignLeft
                wrapMode: Text.WordWrap
            }

            Item {
                width: parent.width
                height: buttonsRow.height

                Row {
                    id: buttonsRow
                    anchors.right: parent.right
                    spacing: Theme.space.sm

                    FocusButton {
                        id: dismissControl
                        text: "Dismiss"
                        variant: "secondary"
                        onActivated: root.dismiss()
                    }

                    FocusButton {
                        id: resumeControl
                        visible: root.canResume
                        text: root.resumeText
                        variant: "primary"
                        onActivated: root.resume()
                    }
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        if (!root.failureOpen) return;
        if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.dismiss();
            event.accepted = true;
        } else if (event.key === Qt.Key_Left || event.key === Qt.Key_Right) {
            if (resumeControl.activeFocus) dismissControl.forceActiveFocus();
            else if (dismissControl.activeFocus && root.canResume) resumeControl.forceActiveFocus();
            event.accepted = true;
        }
    }
}
