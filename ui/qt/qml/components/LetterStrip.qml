import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property var letters: []
    property int currentIndex: 0
    property alias flickable: flickable
    property alias repeater: letterRepeater
    readonly property int letterSize: Theme.space.lg
    /** How far the focused letter reaches into the space around it, with its growth and its ring. */
    readonly property int reach: Math.ceil(root.letterSize * (Theme.focus.scale - 1) / 2
        + (Theme.focus.ringOffset + Theme.focus.ringWidth) * Theme.focus.scale)

    signal chosen(string letter)
    signal dismissed()

    implicitWidth: Theme.space.xl2
    implicitHeight: flickable.contentHeight
    width: implicitWidth
    height: implicitHeight

    function focusLetter(letter) {
        let index = root.letters.indexOf(letter);
        if (index < 0) index = 0;
        root.focusIndex(index);
    }

    function focusIndex(index) {
        if (root.letters.length === 0) {
            root.forceActiveFocus();
            return;
        }
        const clamped = Math.max(0, Math.min(root.letters.length - 1, index));
        root.currentIndex = clamped;
        const item = letterRepeater.itemAt(clamped);
        if (item) {
            item.forceActiveFocus();
            root.ensureVisible(clamped);
        }
    }

    function focusInitial() {
        root.focusIndex(root.currentIndex);
    }

    function ensureVisible(index) {
        const item = letterRepeater.itemAt(index);
        if (!item) return;
        const top = item.y;
        const bottom = top + item.height + 2 * root.reach;
        let y = flickable.contentY;
        if (top < y) y = top;
        else if (bottom > y + flickable.height) y = bottom - flickable.height;
        const maxY = Math.max(0, flickable.contentHeight - flickable.height);
        flickable.contentY = Math.max(0, Math.min(maxY, y));
    }

    Flickable {
        id: flickable
        anchors.fill: parent
        contentWidth: width
        contentHeight: column.height + 2 * root.reach
        clip: true
        interactive: false

        Column {
            id: column
            y: root.reach
            width: root.width

            Repeater {
                id: letterRepeater
                model: root.letters
                delegate: Focusable {
                    id: letterItem
                    anchors.horizontalCenter: parent.horizontalCenter
                    width: root.letterSize
                    height: root.letterSize
                    radius: Theme.radius.sm

                    onActivated: root.chosen(modelData)
                    onActiveFocusChanged: {
                        if (activeFocus) {
                            root.currentIndex = index;
                            root.ensureVisible(index);
                        }
                    }

                    TypeText {
                        anchors.fill: parent
                        text: modelData
                        typeRole: Theme.text.bodySm
                        color: Theme.color.foreground
                        horizontalAlignment: Text.AlignHCenter
                        verticalAlignment: Text.AlignVCenter
                    }
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Up) {
            root.focusIndex(root.currentIndex - 1);
            event.accepted = true;
        } else if (event.key === Qt.Key_Down) {
            root.focusIndex(root.currentIndex + 1);
            event.accepted = true;
        } else if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.dismissed();
            event.accepted = true;
        } else if (event.key === Qt.Key_Left || event.key === Qt.Key_Right) {
            event.accepted = true;
        }
    }
}
