import QtQuick
import Baander.Components

/** A new PIN for the member who listens, after the one that they have. */
FocusScope {
    id: root
    objectName: "newPinScreen"
    property bool hasPin: false

    /** What was so when the page opened: the new PIN is there before the page has gone. */
    property bool asksCurrent: false
    property string currentPin: ""
    property string problem: ""
    property int lockedForSeconds: 0

    readonly property alias pinEntry: pinEntry

    signal pinChosen(string currentPin, string newPin)
    signal pinForgotten()
    signal closeRequested()

    function focusInitial() {
        pinEntry.focusInitial();
    }

    function submit(pin) {
        root.problem = "";
        if (!root.asksCurrent || root.currentPin.length > 0) {
            root.pinChosen(root.currentPin, pin);
            return;
        }
        root.currentPin = pin;
        pinEntry.reset();
        pinEntry.focusInitial();
    }

    function finished(ok, message, lockedForSeconds) {
        if (ok) {
            root.closeRequested();
            return;
        }
        // Nobody knows which of the two they have mistyped.
        root.currentPin = "";
        root.problem = message;
        root.lockedForSeconds = lockedForSeconds;
        pinEntry.reset();
        pinEntry.focusInitial();
    }

    Component.onCompleted: root.asksCurrent = root.hasPin

    PinEntryScreen {
        id: pinEntry
        objectName: "newPinEntry"
        anchors.fill: parent
        title: !root.asksCurrent ? "Choose a PIN" : root.currentPin.length === 0 ? "Your present PIN" : "Your new PIN"
        errorMessage: root.problem
        lockedForSeconds: root.lockedForSeconds
        linkText: root.asksCurrent ? "Remove the PIN with your phone" : ""
        onSubmitted: pin => root.submit(pin)
        onLinkActivated: root.pinForgotten()
        onCancelled: root.closeRequested()
    }
}
