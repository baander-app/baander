import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property string text: ""
    property var results: []
    property int columns: 6
    property int keyWidth: Theme.tile.squareWidth
    property int keyHeight: Theme.row.listHeight
    property int keyGap: Theme.tile.gap
    property int activeKeyIndex: 0
    property bool allowFocusExit: false
    /** "search" types letters for search; "url" adds digits and URL punctuation. */
    property string layout: "search"
    /** Whether results are joined in the preview; false shows the typed text itself. */
    property bool resultsPreview: true
    property string placeholder: "Use the arrows and OK to search."
    property string emptyText: "No results found"

    readonly property var keys: buildKeys()
    readonly property int keyCount: keys.length
    readonly property int rowCount: Math.ceil(keyCount / columns)
    readonly property string resultPreview: {
        if (!root.resultsPreview) {
            return root.text.length > 0 ? root.text : root.placeholder;
        }
        if (root.results && root.results.length > 0) {
            const labels = [];
            for (let i = 0; i < root.results.length; i++) {
                const item = root.results[i];
                labels.push(typeof item === "string"
                    ? item
                    : (item.label || item.title || item.name || ""));
            }
            return labels.join("   ");
        }
        if (root.text.length > 0) return root.emptyText;
        return root.placeholder;
    }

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
        height: 2 * Theme.row.listHeight
        radius: Theme.radius.lg
        color: Theme.color.card
        border.color: Theme.color.border
        border.width: 2

        TypeText {
            id: previewLabel
            anchors.fill: parent
            anchors.margins: Theme.space.sm
            text: root.resultPreview
            typeRole: Theme.text.body
            color: root.resultsPreview && root.text.length > 0
                       && (!root.results || root.results.length === 0)
                ? Theme.color.mutedForeground : Theme.color.foreground
            horizontalAlignment: Text.AlignLeft
            verticalAlignment: Text.AlignVCenter
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }

    Grid {
        id: keyGrid
        x: 0
        y: previewArea.height + Theme.space.md
        columns: root.columns
        spacing: root.keyGap

        Repeater {
            id: keyRepeater
            model: root.keys

            delegate: Focusable {
                repeats: true
                id: keyItem
                width: root.keyWidth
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
        const cols = root.columns;
        const index = root.activeKeyIndex;
        const col = index % cols;
        let next = index;
        if (event.key === Qt.Key_Left) {
            if (col > 0) next = index - 1;
            else if (root.allowFocusExit) root.focusExitRequested("left");
            event.accepted = true;
        } else if (event.key === Qt.Key_Right) {
            if (col < cols - 1 && index + 1 < root.keyCount) next = index + 1;
            else if (root.allowFocusExit) root.focusExitRequested("right");
            event.accepted = true;
        } else if (event.key === Qt.Key_Up) {
            if (index - cols >= 0) next = index - cols;
            else if (root.allowFocusExit) root.focusExitRequested("up");
            event.accepted = true;
        } else if (event.key === Qt.Key_Down) {
            if (index + cols < root.keyCount) next = index + cols;
            else if (root.allowFocusExit) root.focusExitRequested("down");
            event.accepted = true;
        }
        if (next !== index) root.focusKey(next);
    }
}
