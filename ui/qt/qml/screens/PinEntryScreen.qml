import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    objectName: "pinEntryScreen"
    property string title: "Enter PIN"
    property string memberName: ""
    property string enteredPin: ""
    property int maxLength: 12
    property string errorMessage: ""
    property int lockedForSeconds: 0
    property int columns: 4
    property int activeKeyIndex: 0
    property var keyList: ["1", "2", "3", "4", "5", "6", "7", "8", "9", "0",
                           "backspace", "clear", "submit", "cancel"]

    readonly property bool locked: lockedForSeconds > 0
    readonly property int keyCount: keyList.length
    readonly property string pinDisplay: {
        let out = "";
        for (let i = 0; i < root.enteredPin.length; ++i) out += "●";
        return out;
    }

    property alias titleText: titleLabel
    property alias memberText: memberLabel
    property alias pinText: dotsLabel
    property alias errorText: errorLabel
    property alias lockedText: lockedLabel
    property alias keyRepeater: keyRepeaterItem
    property alias keyGrid: keyGrid

    signal submitted(string pin)
    signal cancelled()

    function keyLabel(value) {
        if (value === "backspace") return "Backspace";
        if (value === "clear") return "Clear";
        if (value === "submit") return "Submit";
        if (value === "cancel") return "Cancel";
        return String(value);
    }

    function reset() {
        root.enteredPin = "";
        root.errorMessage = "";
        root.lockedForSeconds = 0;
        root.activeKeyIndex = 0;
    }

    function appendDigit(digit) {
        if (root.locked) return;
        const text = String(digit);
        if (text.length !== 1 || text < "0" || text > "9") return;
        if (root.enteredPin.length >= root.maxLength) return;
        root.enteredPin += text;
    }

    function backspace() {
        if (root.locked) return;
        root.enteredPin = root.enteredPin.slice(0, -1);
    }

    function clear() {
        if (root.locked) return;
        root.enteredPin = "";
    }

    function submit() {
        if (root.locked) return;
        root.submitted(root.enteredPin);
    }

    function cancel() {
        root.cancelled();
    }

    function activateKey(value) {
        if (value === "backspace") root.backspace();
        else if (value === "clear") root.clear();
        else if (value === "submit") root.submit();
        else if (value === "cancel") root.cancel();
        else root.appendDigit(value);
    }

    function focusKey(index) {
        if (root.keyCount === 0) return;
        const clamped = Math.max(0, Math.min(root.keyCount - 1, index));
        root.activeKeyIndex = clamped;
        const item = keyRepeaterItem.itemAt(clamped);
        if (item) item.forceActiveFocus();
    }

    function focusInitial() {
        root.focusKey(root.activeKeyIndex);
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Column {
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.verticalCenter: parent.verticalCenter
        anchors.leftMargin: Theme.safeArea.horizontal
        anchors.rightMargin: Theme.safeArea.horizontal
        spacing: Theme.space.md

        TypeText {
            id: titleLabel
            width: parent.width
            text: root.title
            typeRole: Theme.text.title
            color: Theme.color.foreground
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap
        }

        TypeText {
            id: memberLabel
            width: parent.width
            visible: text.length > 0
            text: root.memberName
            typeRole: Theme.text.subtitle
            color: Theme.color.mutedForeground
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap
        }

        Rectangle {
            anchors.horizontalCenter: parent.horizontalCenter
            width: Math.min(parent.width, 960)
            height: Theme.row.listHeight + 2 * Theme.space.sm
            radius: Theme.radius.xl
            color: Theme.color.card
            border.color: Theme.color.border
            border.width: 2

            Text {
                id: dotsLabel
                objectName: "pinDots"
                anchors.fill: parent
                anchors.margins: Theme.space.sm
                text: root.pinDisplay.length > 0 ? root.pinDisplay : "Enter a 4 to 12 digit PIN"
                color: root.pinDisplay.length > 0 ? Theme.color.foreground : Theme.color.mutedForeground
                font.family: Theme.font.mono
                font.pixelSize: Theme.text.timecode.size
                horizontalAlignment: Text.AlignHCenter
                verticalAlignment: Text.AlignVCenter
                elide: Text.ElideRight
            }
        }

        TypeText {
            id: lockedLabel
            objectName: "pinLockedText"
            width: parent.width
            visible: root.locked
            text: root.locked ? "Locked for " + root.lockedForSeconds + " seconds" : ""
            typeRole: Theme.text.body
            color: Theme.color.warning
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap
        }

        TypeText {
            id: errorLabel
            objectName: "pinErrorText"
            width: parent.width
            visible: text.length > 0
            text: root.errorMessage
            typeRole: Theme.text.body
            color: Theme.color.destructive
            horizontalAlignment: Text.AlignHCenter
            wrapMode: Text.WordWrap
        }

        Grid {
            id: keyGrid
            anchors.horizontalCenter: parent.horizontalCenter
            columns: root.columns
            spacing: Theme.space.sm
            opacity: root.locked ? 0.5 : 1.0

            Repeater {
                id: keyRepeaterItem
                model: root.keyList

                delegate: Focusable {
                    id: keyItem
                    readonly property string value: modelData
                    objectName: "pinKey-" + value
                    width: Math.max(Theme.space.xl3, 200)
                    height: Theme.row.listHeight
                    radius: Theme.radius.md

                    onActivated: root.activateKey(value)
                    onActiveFocusChanged: {
                        if (activeFocus) root.activeKeyIndex = index;
                    }

                    Rectangle {
                        anchors.fill: parent
                        radius: Theme.radius.md
                        color: root.activeKeyIndex === index ? Theme.color.highlight : Theme.color.secondary
                    }

                    TypeText {
                        anchors.fill: parent
                        text: root.keyLabel(modelData)
                        typeRole: Theme.text.body
                        color: Theme.color.foreground
                        horizontalAlignment: Text.AlignHCenter
                        verticalAlignment: Text.AlignVCenter
                        elide: Text.ElideNone
                    }
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        const cols = root.columns;
        const index = root.activeKeyIndex;
        const col = index % cols;
        let next = index;
        if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.cancel();
            event.accepted = true;
            return;
        }
        if (event.key === Qt.Key_Left) {
            if (col > 0) next = index - 1;
            event.accepted = true;
        } else if (event.key === Qt.Key_Right) {
            if (col < cols - 1 && index + 1 < root.keyCount) next = index + 1;
            event.accepted = true;
        } else if (event.key === Qt.Key_Up) {
            if (index - cols >= 0) next = index - cols;
            event.accepted = true;
        } else if (event.key === Qt.Key_Down) {
            if (index + cols < root.keyCount) next = index + cols;
            event.accepted = true;
        } else if (event.key >= Qt.Key_0 && event.key <= Qt.Key_9) {
            root.appendDigit(String(event.key - Qt.Key_0));
            event.accepted = true;
            return;
        } else if (event.key === Qt.Key_Backspace) {
            root.backspace();
            event.accepted = true;
            return;
        } else if (event.key === Qt.Key_Return || event.key === Qt.Key_Enter) {
            root.submit();
            event.accepted = true;
            return;
        }
        if (next !== index) root.focusKey(next);
    }
}
