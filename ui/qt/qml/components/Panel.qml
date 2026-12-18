import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property bool open: false
    property string title: ""
    property var model: []
    property int optionHeight: Theme.row.listHeight
    property int preferredWidth: 480
    property bool autoFocus: false
    property Item returnFocusItem: null
    property int activeIndex: 0
    property bool wasOpen: false
    property var savedFocusItem: null

    readonly property int optionCount: model ? model.length : 0
    property alias optionRepeater: optionRepeater
    readonly property alias optionsColumn: optionsColumn

    signal chosen(int index, var value)
    signal closed()

    visible: open
    width: preferredWidth
    height: card.height

    function optionLabel(value) {
        if (value === null || value === undefined) return "";
        if (typeof value === "string") return value;
        return value.label || value.name || value.title || String(value);
    }

    function focusAt(index) {
        if (root.optionCount === 0) {
            root.forceActiveFocus();
            return;
        }
        const clamped = Math.max(0, Math.min(root.optionCount - 1, index));
        root.activeIndex = clamped;
        const item = optionRepeater.itemAt(clamped);
        if (item) item.forceActiveFocus();
    }

    function focusFirst() {
        root.focusAt(0);
    }

    function choose(index) {
        if (index < 0 || index >= root.optionCount) return;
        const value = root.model[index];
        root.chosen(index, value);
        if (root.open) root.open = false;
    }

    function close() {
        if (root.open) root.open = false;
    }

    function isDescendant(item, ancestor) {
        let node = item;
        while (node) {
            if (node === ancestor) return true;
            node = node.parent;
        }
        return false;
    }

    function activateOpen() {
        if (root.wasOpen) return;
        root.wasOpen = true;
        root.activeIndex = 0;
        root.savedFocusItem = root.returnFocusItem ? root.returnFocusItem : root.Window.activeFocusItem;
        if (root.autoFocus) root.focusFirst();
    }

    function deactivateOpen() {
        if (!root.wasOpen) return;
        root.wasOpen = false;
        const current = root.Window.activeFocusItem;
        const currentInside = current !== null && isDescendant(current, root);
        const target = root.returnFocusItem ? root.returnFocusItem : root.savedFocusItem;
        if (target && target.visible && (current === null || currentInside)) target.forceActiveFocus();
        root.savedFocusItem = null;
        root.closed();
    }

    onOpenChanged: {
        if (open) activateOpen();
        else deactivateOpen();
    }

    Component.onCompleted: {
        if (open) activateOpen();
    }

    Rectangle {
        id: card
        width: parent.width
        height: layout.implicitHeight + 2 * Theme.space.sm
        color: Theme.color.popover
        radius: Theme.radius.xl
        border.color: Theme.color.border
        border.width: 2
    }

    Column {
        id: layout
        x: Theme.space.sm
        y: Theme.space.sm
        width: root.width - 2 * Theme.space.sm
        spacing: Theme.space.xs

        TypeText {
            width: parent.width
            visible: root.title.length > 0
            text: root.title
            typeRole: Theme.text.subtitle
            color: Theme.color.foreground
            horizontalAlignment: Text.AlignLeft
        }

        Column {
            id: optionsColumn
            width: parent.width
            spacing: Theme.space.xs

            Repeater {
                id: optionRepeater
                model: root.model

                delegate: Focusable {
                    id: optionItem
                    width: optionsColumn.width
                    height: root.optionHeight
                    radius: Theme.radius.md

                    onActivated: root.choose(index)
                    onActiveFocusChanged: {
                        if (activeFocus) root.activeIndex = index;
                    }

                    Rectangle {
                        anchors.fill: parent
                        radius: Theme.radius.md
                        color: root.activeIndex === index ? Theme.color.highlight : "transparent"
                    }

                    TypeText {
                        anchors.fill: parent
                        anchors.leftMargin: Theme.space.md
                        anchors.rightMargin: Theme.space.md
                        text: root.optionLabel(modelData)
                        typeRole: Theme.text.body
                        color: Theme.color.foreground
                        horizontalAlignment: Text.AlignLeft
                        verticalAlignment: Text.AlignVCenter
                        elide: Text.ElideRight
                    }
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        if (!root.open) return;
        if (event.key === Qt.Key_Up) {
            root.focusAt(root.activeIndex - 1);
            event.accepted = true;
        } else if (event.key === Qt.Key_Down) {
            root.focusAt(root.activeIndex + 1);
            event.accepted = true;
        } else if (event.key === Qt.Key_Escape || event.key === Qt.Key_Back) {
            root.close();
            event.accepted = true;
        }
    }
}
