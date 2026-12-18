import QtQuick
import Baander.Components

/**
 * The TV's send prompt. It names the sender, shows the countdown driven by SendArbitrator and
 * keeps Decline as the default focus, so OK declines, Back declines and Right then OK accepts.
 * It sits above the rail, picker and video player alike.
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
    property alias prompt: promptDialog

    signal accepted()
    signal declined()

    z: 300
    visible: root.promptOpen
    enabled: root.promptOpen
    width: parent ? parent.width : 0
    height: parent ? parent.height : 0

    function focusInitial() {
        if (root.promptOpen) promptDialog.declineButton.forceActiveFocus();
    }

    onPromptOpenChanged: {
        if (!promptDialog) return;
        promptDialog.open = root.promptOpen;
        if (root.promptOpen) promptDialog.declineButton.forceActiveFocus();
    }

    Component.onCompleted: {
        if (promptDialog) promptDialog.open = root.promptOpen;
    }

    Prompt {
        id: promptDialog
        anchors.fill: parent
        width: root.width
        height: root.height
        externalCountdown: true
        timeoutSeconds: root.timeoutSeconds
        remainingSeconds: root.remainingSeconds
        title: root.title.length > 0
            ? root.title
            : (root.senderName.length > 0 ? "Switch to " + root.senderName + "?" : "Switch member?")
        message: root.message.length > 0
            ? root.message
            : (root.senderName.length > 0 ? root.senderName + " wants to play on this TV." : "")
        acceptText: "Switch"
        declineText: "Decline"
        onAccepted: root.accepted()
        onDeclined: root.declined()
    }
}
