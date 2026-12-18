import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property string title: ""
    property var model: []
    property int currentIndex: 0
    property string tileKind: "poster"
    property int focusPadding: Theme.space.md

    readonly property int count: model ? model.length : 0
    readonly property int tileWidth: tileKind === "wide" ? Theme.tile.wideWidth
        : tileKind === "square" ? Theme.tile.squareWidth : Theme.tile.posterWidth
    readonly property int tileHeight: tileKind === "wide" ? Theme.tile.wideHeight
        : tileKind === "square" ? Theme.tile.squareHeight : Theme.tile.posterHeight
    readonly property int headerHeight: title.length > 0 ? titleText.height + Theme.space.sm : 0
    readonly property int focusMarginX: Math.ceil((tileWidth * (Theme.focus.scale - 1)) / 2
        + Theme.focus.ringOffset + Theme.focus.ringWidth)
    readonly property int focusMarginY: Math.ceil((tileHeight * (Theme.focus.scale - 1)) / 2
        + Theme.focus.ringOffset + Theme.focus.ringWidth)

    property alias flickable: flickable
    property alias repeater: itemRepeater

    signal activated(int index, var item)

    visible: count > 0
    implicitHeight: count > 0 ? headerHeight + tileHeight + 2 * focusPadding : 0
    height: implicitHeight

    function titleFor(item) {
        if (item === null || item === undefined) return "";
        if (typeof item === "string") return item;
        return item.title || item.label || item.name || "";
    }

    function subtitleFor(item) {
        if (item && typeof item === "object") return item.subtitle || item.artist || "";
        return "";
    }

    function focusItem(index) {
        if (root.count === 0) return;
        const clamped = Math.max(0, Math.min(root.count - 1, index));
        root.currentIndex = clamped;
        const item = itemRepeater.itemAt(clamped);
        if (item) {
            item.forceActiveFocus();
            root.ensureVisible(clamped);
        }
    }

    function focusInitial() {
        root.focusItem(root.currentIndex);
    }

    function ensureVisible(index) {
        const item = itemRepeater.itemAt(index);
        if (!item) return;
        const x = root.focusPadding + item.x;
        const right = x + item.width;
        let contentX = flickable.contentX;
        if (x - root.focusMarginX < contentX) contentX = x - root.focusMarginX;
        else if (right + root.focusMarginX > contentX + flickable.width) {
            contentX = right + root.focusMarginX - flickable.width;
        }
        const maxX = Math.max(0, flickable.contentWidth - flickable.width);
        flickable.contentX = Math.max(0, Math.min(maxX, contentX));
    }

    function saveState() {
        return { currentIndex: root.currentIndex, contentX: flickable.contentX };
    }

    function restoreState(state) {
        if (!state) return;
        const index = Math.max(0, Math.min(Math.max(0, root.count - 1), state.currentIndex || 0));
        root.currentIndex = index;
        const item = itemRepeater.itemAt(index);
        if (item) item.forceActiveFocus();
        const maxX = Math.max(0, flickable.contentWidth - flickable.width);
        flickable.contentX = Math.max(0, Math.min(maxX, state.contentX || 0));
    }

    TypeText {
        id: titleText
        x: root.focusPadding
        y: 0
        width: Math.max(0, root.width - 2 * root.focusPadding)
        visible: root.title.length > 0
        text: root.title
        typeRole: Theme.text.title
        color: Theme.color.foreground
        horizontalAlignment: Text.AlignLeft
    }

    Flickable {
        id: flickable
        x: 0
        y: root.headerHeight
        width: root.width
        height: root.tileHeight + 2 * root.focusPadding
        clip: true
        interactive: false
        contentWidth: contentRow.width + 2 * root.focusPadding
        contentHeight: height

        Row {
            id: contentRow
            x: root.focusPadding
            y: root.focusPadding
            spacing: Theme.tile.gap

            Repeater {
                id: itemRepeater
                model: root.model

                delegate: MediaTile {
                    id: tile
                    width: root.tileWidth
                    height: root.tileHeight
                    kind: root.tileKind
                    title: root.titleFor(modelData)
                    subtitle: root.subtitleFor(modelData)

                    onActivated: {
                        root.currentIndex = index;
                        root.activated(index, modelData);
                    }

                    onActiveFocusChanged: {
                        if (activeFocus) root.currentIndex = index;
                    }
                }
            }
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Left) {
            if (root.currentIndex > 0) root.focusItem(root.currentIndex - 1);
            event.accepted = true;
        } else if (event.key === Qt.Key_Right) {
            if (root.currentIndex < root.count - 1) root.focusItem(root.currentIndex + 1);
            event.accepted = true;
        }
    }
}
