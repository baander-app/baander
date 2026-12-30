import QtQuick
import Baander.Components

/**
 * Says why something that was sent and let in does not play, and offers to go back to what it has ended. Nothing starts
 * before somebody chooses that.
 */
Item {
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
    /** See Prompt. */
    property alias covered: promptDialog.covered
    readonly property alias prompt: promptDialog

    signal resumeRequested()
    signal dismissed()

    z: 310
    visible: root.failureOpen
    enabled: root.failureOpen
    width: parent ? parent.width : 0
    height: parent ? parent.height : 0

    function clock(seconds: real): string {
        const total = Math.max(0, Math.floor(seconds));
        const two = value => String(value).padStart(2, "0");
        const minutes = Math.floor(total / 60) % 60, hours = Math.floor(total / 3600);
        return hours > 0 ? hours + ":" + two(minutes) + ":" + two(total % 60) : minutes + ":" + two(total % 60);
    }

    function focusInitial() {
        if (root.failureOpen) promptDialog.focusInitial();
    }

    onFailureOpenChanged: promptDialog.open = root.failureOpen
    Component.onCompleted: promptDialog.open = root.failureOpen

    Prompt {
        id: promptDialog
        anchors.fill: parent
        title: root.senderName.length > 0 ? "What " + root.senderName + " sent does not play" : "What was sent does not play"
        message: root.canResume && root.previousMemberName.length > 0
            ? root.message + " " + root.previousMemberName + " was at " + root.clock(root.previousPosition) + "." : root.message
        acceptText: root.resumeText
        declineText: "Close"
        onAccepted: root.resumeRequested()
        onDeclined: root.dismissed()
    }
}
