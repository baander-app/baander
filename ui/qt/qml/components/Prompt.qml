import QtQuick
import Baander.Theme

/**
 * A question over the page that has to be answered before something happens. Declining leaves everything as it is, so it
 * also follows from Back and from a click beside the question, and it has the focus first. Without an `acceptText` there
 * is only something to read.
 */
FocusScope {
    id: root
    property bool open: false
    /** Something that takes the keys lies above it, and gives it the focus when it goes. */
    property bool covered: false
    property string title: ""
    property string message: ""
    property string acceptText: ""
    property string declineText: "Not now"
    property bool wasOpen: false
    property var savedFocusItem: null

    readonly property alias acceptButton: acceptButton
    readonly property alias declineButton: declineButton
    readonly property alias titleText: titleLabel
    readonly property alias messageText: messageLabel

    signal accepted()
    signal declined()
    signal closed()

    Accessible.role: Accessible.Dialog
    Accessible.name: root.title
    Accessible.description: root.message

    visible: open
    opacity: open ? 1 : 0
    Behavior on opacity {
        enabled: root.open
        NumberAnimation { duration: Motion.move; easing.type: Easing.OutCubic }
    }
    width: parent ? parent.width : 0
    height: parent ? parent.height : 0
    z: 200

    function focusInitial() {
        root.declineButton.forceActiveFocus();
    }

    function follow() {
        if (root.open === root.wasOpen) return;
        root.wasOpen = root.open;
        if (root.open) {
            root.savedFocusItem = root.Window.activeFocusItem;
            if (!root.covered) root.focusInitial();
            return;
        }
        const target = root.savedFocusItem;
        root.savedFocusItem = null;
        if (!root.covered && target && target.visible) target.forceActiveFocus();
        root.closed();
    }

    function accept() {
        if (!root.open || root.acceptText.length === 0) return;
        root.accepted();
        root.open = false;
    }

    function decline() {
        if (!root.open) return;
        root.declined();
        root.open = false;
    }

    onOpenChanged: root.follow()
    Component.onCompleted: root.follow()

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
        opacity: 0.6
    }

    MouseArea {
        anchors.fill: parent
        onClicked: root.decline()
    }

    Rectangle {
        id: card
        objectName: "promptCard"
        anchors.centerIn: parent
        width: Math.min(960, root.width - 2 * Theme.safeArea.horizontal)
        height: content.implicitHeight + 2 * content.x
        radius: Theme.radius.xl
        color: Theme.color.popover
        border.color: Theme.color.border
        border.width: 2

        // A click on the card is not one beside it.
        MouseArea { anchors.fill: parent }

        Column {
            id: content
            x: 56
            y: content.x
            width: card.width - 2 * content.x
            spacing: Theme.space.sm

            TypeText {
                id: titleLabel
                width: parent.width
                visible: text.length > 0
                text: root.title
                typeRole: Theme.text.titleLg
                wrapMode: Text.Wrap
                maximumLineCount: 4
            }

            TypeText {
                id: messageLabel
                width: parent.width
                visible: text.length > 0
                text: root.message
                typeRole: Theme.text.body
                color: Theme.color.mutedForeground
                wrapMode: Text.Wrap
                // A message of the server can be of any length, and the buttons stay on the screen below it.
                maximumLineCount: 8
            }

            Item {
                width: 1
                height: Theme.space.xs
            }

            Flow {
                width: parent.width
                spacing: 24

                FocusButton {
                    id: declineButton
                    text: root.declineText
                    variant: "secondary"
                    onActivated: root.decline()
                }

                FocusButton {
                    id: acceptButton
                    visible: root.acceptText.length > 0
                    text: root.acceptText
                    variant: "primary"
                    onActivated: root.accept()
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.decline();
            event.accepted = true;
            return;
        }
        const buttons = [root.declineButton, root.acceptButton];
        const next = Arrows.next(Arrows.focused(buttons), buttons, event.key);
        if (next) next.forceActiveFocus();
        // The page below has no part in it.
        event.accepted = next !== null || Arrows.isSideways(event.key) || event.key === Qt.Key_Up || event.key === Qt.Key_Down;
    }
}
