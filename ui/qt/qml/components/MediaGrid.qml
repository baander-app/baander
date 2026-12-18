import QtQuick
import Baander.Theme

FocusScope {
    id: root
    property string title: ""
    property var model: []
    property string tileKind: "poster"
    property int columns: 0
    property int currentIndex: 0
    property int horizontalPadding: Theme.space.sm
    property int verticalPadding: Theme.space.md
    property int stripWidth: Theme.space.xl2

    readonly property int count: model ? model.length : 0
    readonly property int tileWidth: tileKind === "wide" ? Theme.tile.wideWidth
        : tileKind === "square" ? Theme.tile.squareWidth : Theme.tile.posterWidth
    readonly property int tileHeight: tileKind === "wide" ? Theme.tile.wideHeight
        : tileKind === "square" ? Theme.tile.squareHeight : Theme.tile.posterHeight
    readonly property int headerHeight: title.length > 0 ? titleText.height + Theme.space.sm : 0
    readonly property int availableColumns: Math.max(1, Math.floor(
        (Math.max(0, flickable.width) - 2 * horizontalPadding + Theme.tile.gap) / (tileWidth + Theme.tile.gap)))
    readonly property int effectiveColumns: columns > 0 ? columns : availableColumns
    readonly property var letters: {
        const seen = {};
        const out = [];
        for (let i = 0; i < root.count; i++) {
            const letter = root.letterFor(root.model[i]);
            if (!seen[letter]) {
                seen[letter] = true;
                out.push(letter);
            }
        }
        out.sort(function(a, b) {
            if (a === "#") return 1;
            if (b === "#") return -1;
            return a < b ? -1 : a > b ? 1 : 0;
        });
        return out;
    }
    readonly property int focusMarginX: Math.ceil((tileWidth * (Theme.focus.scale - 1)) / 2
        + Theme.focus.ringOffset + Theme.focus.ringWidth)
    readonly property int focusMarginY: Math.ceil((tileHeight * (Theme.focus.scale - 1)) / 2
        + Theme.focus.ringOffset + Theme.focus.ringWidth)

    property alias flickable: flickable
    property alias tileRepeater: tileRepeater
    property alias letterStrip: letterStrip

    signal activated(int index, var item)
    signal letterJumped(string letter)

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

    function letterFor(item) {
        const title = root.titleFor(item);
        if (title.length === 0) return "#";
        const first = title.charAt(0).toUpperCase();
        return first >= "A" && first <= "Z" ? first : "#";
    }

    function focusIndex(index) {
        if (root.count === 0) {
            root.forceActiveFocus();
            return;
        }
        const clamped = Math.max(0, Math.min(root.count - 1, index));
        root.currentIndex = clamped;
        const item = tileRepeater.itemAt(clamped);
        if (item) {
            item.forceActiveFocus();
            root.ensureVisible(clamped);
        }
    }

    function focusInitial() {
        if (root.count > 0) root.focusIndex(root.currentIndex);
        else root.forceActiveFocus();
    }

    function itemLeft(index) {
        const col = index % root.effectiveColumns;
        return root.horizontalPadding + col * (root.tileWidth + Theme.tile.gap);
    }

    function itemTop(index) {
        const row = Math.floor(index / root.effectiveColumns);
        return root.verticalPadding + row * (root.tileHeight + Theme.tile.gap);
    }

    function ensureVisible(index) {
        if (index < 0 || index >= root.count) return;
        const left = root.itemLeft(index);
        const top = root.itemTop(index);
        const right = left + root.tileWidth;
        const bottom = top + root.tileHeight;
        let x = flickable.contentX;
        let y = flickable.contentY;
        if (left - root.focusMarginX < x) x = left - root.focusMarginX;
        else if (right + root.focusMarginX > x + flickable.width) x = right + root.focusMarginX - flickable.width;
        if (top - root.focusMarginY < y) y = top - root.focusMarginY;
        else if (bottom + root.focusMarginY > y + flickable.height) y = bottom + root.focusMarginY - flickable.height;
        const maxX = Math.max(0, flickable.contentWidth - flickable.width);
        const maxY = Math.max(0, flickable.contentHeight - flickable.height);
        flickable.contentX = Math.max(0, Math.min(maxX, x));
        flickable.contentY = Math.max(0, Math.min(maxY, y));
    }

    function openLetterStrip() {
        if (root.letters.length === 0) return;
        const item = root.model[root.currentIndex];
        letterStrip.focusLetter(root.letterFor(item));
    }

    function jumpToLetter(letter) {
        for (let i = 0; i < root.count; i++) {
            if (root.letterFor(root.model[i]) === letter) {
                root.focusIndex(i);
                root.letterJumped(letter);
                return;
            }
        }
        root.returnToGrid();
    }

    function returnToGrid() {
        root.focusIndex(root.currentIndex);
    }

    function saveState() {
        return { currentIndex: root.currentIndex, contentY: flickable.contentY };
    }

    function restoreState(state) {
        if (!state) return;
        const index = Math.max(0, Math.min(Math.max(0, root.count - 1), state.currentIndex || 0));
        root.currentIndex = index;
        const item = tileRepeater.itemAt(index);
        if (item) item.forceActiveFocus();
        const maxY = Math.max(0, flickable.contentHeight - flickable.height);
        flickable.contentY = Math.max(0, Math.min(maxY, state.contentY || 0));
    }

    TypeText {
        id: titleText
        x: root.horizontalPadding
        y: 0
        width: Math.max(0, root.width - 2 * root.horizontalPadding)
        visible: root.title.length > 0
        text: root.title
        typeRole: Theme.text.title
        color: Theme.color.foreground
        horizontalAlignment: Text.AlignLeft
    }

    LetterStrip {
        id: letterStrip
        x: 0
        y: root.headerHeight
        width: root.stripWidth
        height: Math.max(0, root.height - root.headerHeight)
        visible: root.letters.length > 0
        letters: root.letters

        onChosen: function(letter) {
            root.jumpToLetter(letter);
        }

        onDismissed: {
            root.returnToGrid();
        }
    }

    Flickable {
        id: flickable
        x: letterStrip.visible ? root.stripWidth : 0
        y: root.headerHeight
        width: Math.max(0, root.width - x)
        height: Math.max(0, root.height - root.headerHeight)
        clip: true
        interactive: false
        contentWidth: Math.max(width, root.horizontalPadding + contentGrid.width + root.horizontalPadding)
        contentHeight: root.verticalPadding + contentGrid.height + root.verticalPadding

        Grid {
            id: contentGrid
            x: root.horizontalPadding
            y: root.verticalPadding
            columns: root.effectiveColumns
            spacing: Theme.tile.gap
            width: implicitWidth
            height: implicitHeight

            Repeater {
                id: tileRepeater
                model: root.model

                delegate: MediaTile {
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
        if (root.letterStrip.activeFocus) return;
        if (root.count === 0) return;
        const cols = root.effectiveColumns;
        const index = root.currentIndex;
        const col = index % cols;
        if (event.key === Qt.Key_Left) {
            if (col === 0) root.openLetterStrip();
            else root.focusIndex(index - 1);
            event.accepted = true;
        } else if (event.key === Qt.Key_Right) {
            if (col < cols - 1 && index + 1 < root.count) root.focusIndex(index + 1);
            event.accepted = true;
        } else if (event.key === Qt.Key_Up) {
            if (index - cols >= 0) root.focusIndex(index - cols);
            event.accepted = true;
        } else if (event.key === Qt.Key_Down) {
            if (index + cols < root.count) root.focusIndex(index + cols);
            event.accepted = true;
        }
    }
}
