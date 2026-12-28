import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property string text: ""
    property int columns: 6
    property int keyWidth: Theme.tile.squareWidth
    property int keyHeight: Theme.row.listHeight
    property int keyGap: Theme.tile.gap
    property int activeKeyIndex: 0
    property bool allowFocusExit: false
    /** "search" types letters for search; "url" adds digits and URL punctuation. */
    property string layout: "search"
    property string placeholder: "Use the arrows and OK to search."
    /** Lines of the typed text to show. */
    property int previewLines: 2

    readonly property var keys: buildKeys()
    readonly property int keyCount: keys.length
    /** A key too narrow for a word gives it the room of two. */
    readonly property int wordSpan: root.keyWidth < Theme.space.xl3 ? 2 : 1
    /** Where each key is: `row`, `column`, and how many columns it takes. */
    readonly property var places: {
        let cell = 0;
        return root.keys.map(key => {
            const span = key.length > 1 ? root.wordSpan : 1;
            const column = cell % root.columns;
            if (column + span > root.columns) cell += root.columns - column;
            const place = { row: Math.floor(cell / root.columns), column: cell % root.columns, span: span };
            cell += span;
            return place;
        });
    }
    readonly property int rowCount: root.places[root.keyCount - 1].row + 1

    property alias keyRepeater: keyRepeater
    property alias previewText: previewLabel

    signal submitted(string value)
    signal focusExitRequested(string direction)

    implicitWidth: columns * keyWidth + (columns - 1) * keyGap
    implicitHeight: previewArea.height + Theme.space.md + rowCount * keyHeight + (rowCount - 1) * keyGap
    width: implicitWidth
    height: implicitHeight

    function buildKeys() {
        if (root.layout === "url") {
            const list = "abcdefghijklmnopqrstuvwxyz0123456789.:/-_[]".split("");
            list.push("backspace");
            return list;
        }
        const list = "abcdefghijklmnopqrstuvwxyz".split("");
        list.push("backspace");
        list.push("space");
        return list;
    }

    function keyLabel(value) {
        if (value === "backspace") return "Backspace";
        if (value === "space") return "Space";
        return value.toUpperCase();
    }

    function keyAt(row, column) {
        return root.places.findIndex(place => place.row === row && column >= place.column && column < place.column + place.span);
    }

    function activateKey(index) {
        if (index < 0 || index >= root.keyCount) return;
        const key = root.keys[index];
        if (key === "backspace") root.text = root.text.slice(0, -1);
        else if (key === "space") root.text += " ";
        else root.text += key;
    }

    function focusKey(index) {
        const clamped = Math.max(0, Math.min(root.keyCount - 1, index));
        root.activeKeyIndex = clamped;
        const item = keyRepeater.itemAt(clamped);
        if (item) item.forceActiveFocus();
    }

    function focusInitial() {
        root.focusKey(root.activeKeyIndex);
    }

    function clear() {
        root.text = "";
    }

    Rectangle {
        id: previewArea
        x: 0
        y: 0
        width: root.width
        height: root.previewLines * Theme.row.listHeight
        radius: Theme.radius.lg
        color: Theme.color.card
        border.color: Theme.color.border
        border.width: 2

        TypeText {
            id: previewLabel
            anchors.fill: parent
            anchors.margins: Theme.space.sm
            text: root.text.length > 0 ? root.text : root.placeholder
            typeRole: Theme.text.body
            color: root.text.length > 0 ? Theme.color.foreground : Theme.color.mutedForeground
            wrapMode: root.previewLines > 1 ? Text.Wrap : Text.NoWrap
            // In one line the end is what has just been typed.
            elide: root.previewLines > 1 ? Text.ElideNone : Text.ElideLeft
        }
    }

    Item {
        y: previewArea.height + Theme.space.md

        Repeater {
            id: keyRepeater
            model: root.keys

            delegate: Focusable {
                id: keyItem
                readonly property var place: root.places[index]
                repeats: true
                x: keyItem.place.column * (root.keyWidth + root.keyGap)
                y: keyItem.place.row * (root.keyHeight + root.keyGap)
                width: keyItem.place.span * (root.keyWidth + root.keyGap) - root.keyGap
                height: root.keyHeight
                radius: Theme.radius.md

                onActivated: root.activateKey(index)
                onActiveFocusChanged: {
                    if (activeFocus) root.activeKeyIndex = index;
                }

                Rectangle {
                    anchors.fill: parent
                    radius: Theme.radius.md
                    color: Theme.color.secondary
                }

                TypeText {
                    anchors.fill: parent
                    text: root.keyLabel(modelData)
                    typeRole: modelData === "backspace" || modelData === "space"
                        ? Theme.text.bodySm : Theme.text.subtitle
                    color: Theme.color.foreground
                    horizontalAlignment: Text.AlignHCenter
                    verticalAlignment: Text.AlignVCenter
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        const index = root.activeKeyIndex;
        const place = root.places[index];
        let next = -1;
        let direction = "";
        if (event.key === Qt.Key_Left) {
            direction = "left";
            if (place.column > 0) next = index - 1;
        } else if (event.key === Qt.Key_Right) {
            direction = "right";
            if (place.column + place.span < root.columns && index + 1 < root.keyCount) next = index + 1;
        } else if (event.key === Qt.Key_Up) {
            direction = "up";
            next = root.keyAt(place.row - 1, place.column);
        } else if (event.key === Qt.Key_Down) {
            direction = "down";
            next = root.keyAt(place.row + 1, place.column);
        } else {
            return;
        }
        event.accepted = true;
        if (next >= 0) root.focusKey(next);
        else if (root.allowFocusExit) root.focusExitRequested(direction);
    }
}
