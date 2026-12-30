import QtQuick
import Baander.Theme
import Baander.Components

/**
 * Takes a PIN from the arrows and OK, from the digits of a remote, or from a real keyboard. What is typed goes with each
 * refusal. The page behind it says with `errorMessage` and `lockedForSeconds` what became of `submitted`.
 */
FocusScope {
    id: root
    objectName: "pinEntryScreen"
    property string memberName: ""
    property string title: root.memberName.length > 0 ? "PIN of " + root.memberName : "PIN"
    property string errorMessage: ""
    property int lockedForSeconds: 0
    /** Another way than this PIN, such as "Forgot the PIN?". Empty for none. */
    property string linkText: ""

    /** Seconds that the lock still lasts. */
    property int lockLeft: 0
    readonly property bool locked: root.lockLeft > 0
    readonly property bool canGoBack: true
    readonly property string problem: root.locked ? "Locked for " + root.lockLeft + (root.lockLeft === 1 ? " second." : " seconds.")
        : root.tooShort ? "A PIN is 4 to 12 digits." : root.lockedForSeconds > 0 ? "" : root.errorMessage
    property bool tooShort: false
    readonly property string pinDisplay: "●".repeat(root.enteredPin.length)

    property alias enteredPin: keyboard.text
    readonly property alias titleText: titleLabel
    readonly property alias pinText: dotsLabel
    readonly property alias errorText: errorLabel
    readonly property alias keyboard: keyboard
    readonly property alias enterButton: enterButton
    readonly property alias linkButton: linkButton

    signal submitted(string pin)
    signal cancelled()
    signal linkActivated()

    function reset() {
        keyboard.clear();
        keyboard.activeKeyIndex = 0;
    }

    function appendDigit(digit) {
        if (!root.locked) keyboard.add(String(digit));
    }

    /** What is too short to be a PIN goes nowhere, so that it costs no attempt. */
    function submit() {
        if (root.locked || root.enteredPin.length === 0) return;
        root.tooShort = root.enteredPin.length < 4;
        if (!root.tooShort) root.submitted(root.enteredPin);
    }

    function goBack() {
        root.cancelled();
    }

    function focusInitial() {
        keyboard.focusInitial();
    }

    onLockedForSecondsChanged: root.lockLeft = root.lockedForSeconds
    onErrorMessageChanged: keyboard.clear()
    onVisibleChanged: keyboard.clear()
    Component.onCompleted: root.lockLeft = root.lockedForSeconds

    Timer {
        interval: 1000
        repeat: true
        running: root.locked
        onTriggered: root.lockLeft -= 1
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Column {
        anchors.centerIn: parent
        spacing: Theme.space.md

        TypeText {
            id: titleLabel
            objectName: "pinTitle"
            anchors.horizontalCenter: parent.horizontalCenter
            width: Math.min(implicitWidth, root.width - 2 * Theme.safeArea.horizontal)
            text: root.title
            typeRole: Theme.text.titleLg
            Accessible.role: Accessible.Heading
            Accessible.name: root.title
        }

        TypeText {
            id: dotsLabel
            objectName: "pinDots"
            anchors.horizontalCenter: parent.horizontalCenter
            text: root.enteredPin.length > 0 ? root.pinDisplay : "4 to 12 digits"
            typeRole: Theme.text.body
            color: root.enteredPin.length > 0 ? Theme.color.foreground : Theme.color.mutedForeground
            Accessible.role: Accessible.StaticText
            Accessible.name: root.enteredPin.length > 0 ? root.enteredPin.length + " digits typed" : text
        }

        // The keys stay in their place when something is refused.
        Item {
            anchors.horizontalCenter: parent.horizontalCenter
            width: errorLabel.width
            height: Math.max(Theme.space.lg, errorLabel.height)

            TypeText {
                id: errorLabel
                objectName: "pinErrorText"
                width: Math.min(implicitWidth, root.width - 2 * Theme.safeArea.horizontal)
                visible: text.length > 0
                text: root.problem
                typeRole: Theme.text.body
                color: Theme.color.destructive
                wrapMode: Text.Wrap
                Accessible.role: Accessible.AlertMessage
                Accessible.name: text
            }
        }

        OnScreenKeyboard {
            id: keyboard
            objectName: "pinKeyboard"
            anchors.horizontalCenter: parent.horizontalCenter
            width: 400
            layout: "digits"
            columns: 3
            maxLength: 12
            // Enter then sends what somebody types, and presses no key of the pad.
            onTyped: enterButton.forceActiveFocus()
            onTextChanged: {
                root.tooShort = false;
                if (root.locked && text.length > 0) keyboard.clear();
            }
        }

        FocusButton {
            id: enterButton
            objectName: "pinEnterButton"
            anchors.horizontalCenter: parent.horizontalCenter
            text: "Continue"
            variant: "primary"
            onActivated: root.submit()
        }

        FocusButton {
            id: linkButton
            objectName: "pinLinkButton"
            anchors.horizontalCenter: parent.horizontalCenter
            visible: text.length > 0
            text: root.linkText
            variant: "link"
            onActivated: root.linkActivated()
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.goBack();
            event.accepted = true;
            return;
        }
        const items = keyboard.keyItems().concat([enterButton, linkButton]);
        const next = Arrows.next(Arrows.focused(items), items, event.key);
        if (next) next.forceActiveFocus();
        event.accepted = next !== null || keyboard.type(event);
    }
}
