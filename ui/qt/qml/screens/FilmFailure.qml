import QtQuick
import Baander.Theme
import Baander.Components

/** Says over the whole screen why a film or a disc's menu does not play, and what can be done about it. */
FocusScope {
    id: root
    property string heading: ""
    property string message: ""
    property string actionText: "Try again"
    readonly property alias actionButton: actionControl
    readonly property alias backButton: backControl
    readonly property alias messageText: messageLabel

    signal actionRequested()
    signal backRequested()

    function focusInitial() {
        actionControl.forceActiveFocus();
    }

    /** True for a key that this page has used, whichever window it came from. */
    function handleKey(name: string): bool {
        if (name === "escape") root.backRequested();
        else if (name === "left") actionControl.forceActiveFocus();
        else if (name === "right") backControl.forceActiveFocus();
        else if (name === "enter") (backControl.activeFocus ? backControl : actionControl).activated();
        else return false;
        return true;
    }

    // A press beside the buttons is not one on the film.
    MouseArea { anchors.fill: parent }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
        opacity: 0.82
    }

    Column {
        anchors.centerIn: parent
        width: Math.min(parent.width - 2 * Theme.safeArea.horizontal, 1120)
        spacing: 56

        TypeText {
            width: parent.width
            text: root.heading
            typeRole: Theme.text.titleLg
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap
            Accessible.role: Accessible.Heading
            Accessible.name: text
        }

        TypeText {
            id: messageLabel
            width: parent.width
            text: root.message
            color: Theme.color.destructive
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.Wrap
            // A message of the server can be of any length, and the buttons stay on the screen below it.
            maximumLineCount: 6
        }

        Row {
            anchors.horizontalCenter: parent.horizontalCenter
            spacing: 24

            FocusButton {
                id: actionControl
                objectName: "filmFailureAction"
                grows: false
                text: root.actionText
                variant: "primary"
                onActivated: root.actionRequested()
            }

            FocusButton {
                id: backControl
                objectName: "filmFailureBack"
                grows: false
                text: "Back"
                onActivated: root.backRequested()
            }
        }
    }
}
