import QtQuick
import Baander.Components

/**
 * Asks whoever uses the TV whether another member may play on it. SendArbitrator counts the seconds and declines at the
 * end. It lies over every page and over a film.
 */
Item {
    id: root
    objectName: "tvPromptOverlay"
    property bool promptOpen: false
    property string senderId: ""
    property string senderName: ""
    property string title: ""
    property string message: ""
    property int remainingSeconds: 30
    property int timeoutSeconds: 30
    /** See Prompt. */
    property alias covered: promptDialog.covered
    readonly property alias prompt: promptDialog

    signal accepted()
    signal declined()

    z: 300
    visible: root.promptOpen
    enabled: root.promptOpen
    width: parent ? parent.width : 0
    height: parent ? parent.height : 0

    function focusInitial() {
        if (root.promptOpen) promptDialog.focusInitial();
    }

    onPromptOpenChanged: promptDialog.open = root.promptOpen
    Component.onCompleted: promptDialog.open = root.promptOpen

    Prompt {
        id: promptDialog
        anchors.fill: parent
        title: root.title.length > 0 ? root.title : "Switch to " + root.senderName + "?"
        message: [root.message.length > 0 ? root.message : root.senderName + " sent something to this TV.",
            "Without an answer it is declined in " + root.remainingSeconds + " s."].join(" ")
        acceptText: "Play"
        declineText: "Decline"
        onAccepted: root.accepted()
        onDeclined: root.declined()
    }
}
