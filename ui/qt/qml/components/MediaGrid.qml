import QtQuick
import Baander.Theme

/** Tiles in rows below each other, with the letters they begin with beside them. Only the rows near its window exist and load their pictures. */
FocusScope {
    id: root
    property string title: ""
    property var model: []
    property string tileKind: "poster"
    property int currentIndex: 0
    property int verticalPadding: Theme.space.md
    property int stripWidth: Theme.space.xl2

    readonly property int count: model ? model.length : 0
    readonly property alias tileSize: tileSize
    readonly property int headerHeight: title.length > 0 ? titleText.height + Theme.space.sm : 0
    /** Half of the gap between two tiles lies on each side of a tile. */
    readonly property int inset: Theme.tile.gap / 2
    readonly property int effectiveColumns: Math.max(1, Math.floor((root.width - root.tilesX) / tiles.cellWidth))
    readonly property int tilesX: root.letters.length > 0 ? root.stripWidth : 0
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

    readonly property alias flickable: tiles
    /** What is seen of the tiles, with room for the ring of the focused one. */
    readonly property alias viewport: viewport
    property alias letterStrip: letterStrip

    signal activated(int index, var item)
    signal letterJumped(string letter)

    height: implicitHeight

    function letterFor(item) {
        const first = String(item.title || "").charAt(0).toUpperCase();
        return first >= "A" && first <= "Z" ? first : "#";
    }

    /** The tile of an item, or null while it is not near the window. */
    function tileAt(index: int): MediaTile {
        return tiles.itemAtIndex(index) as MediaTile;
    }

    function focusIndex(index) {
        if (root.count === 0) {
            root.forceActiveFocus();
            return;
        }
        root.currentIndex = Math.max(0, Math.min(root.count - 1, index));
        root.ensureVisible(root.currentIndex);
        root.focusTile();
    }

    function focusTile() {
        tiles.forceLayout();
        const tile = root.tileAt(root.currentIndex);
        if (tile) tile.forceActiveFocus();
        else root.forceActiveFocus();
    }

    function focusInitial() {
        root.focusIndex(root.currentIndex);
    }

    function scrollTo(y) {
        const rows = Math.ceil(root.count / root.effectiveColumns);
        const end = rows * tiles.cellHeight - Theme.tile.gap + tiles.bottomMargin - tiles.height;
        tiles.contentY = Math.max(-tiles.topMargin, Math.min(end, y));
    }

    function ensureVisible(index) {
        const row = Math.floor(index / root.effectiveColumns);
        const top = row * tiles.cellHeight - tileSize.reachY;
        const bottom = top + Math.min(tiles.height, tileSize.height + 2 * tileSize.reachY);
        if (row === 0) root.scrollTo(-tiles.topMargin);
        else if (top < tiles.contentY) root.scrollTo(top);
        else if (bottom > tiles.contentY + tiles.height) root.scrollTo(bottom - tiles.height);
    }

    function openLetterStrip() {
        if (root.letters.length === 0) return;
        letterStrip.focusLetter(root.letterFor(root.model[root.currentIndex]));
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
        return { currentIndex: root.currentIndex, contentY: tiles.contentY };
    }

    function restoreState(state) {
        if (!state || root.count === 0) return;
        root.currentIndex = Math.max(0, Math.min(root.count - 1, state.currentIndex || 0));
        root.scrollTo(state.contentY || 0);
        root.ensureVisible(root.currentIndex);
        root.focusTile();
    }

    TileSize { id: tileSize; kind: root.tileKind }

    TypeText {
        id: titleText
        x: root.inset
        y: 0
        width: Math.max(0, root.width - 2 * root.inset)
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

    Item {
        id: viewport
        readonly property int overhang: Math.max(0, tileSize.reachX - root.inset)
        x: root.tilesX - viewport.overhang
        y: root.headerHeight
        width: Math.max(0, root.width - root.tilesX) + 2 * viewport.overhang
        height: Math.max(0, root.height - root.headerHeight)
        clip: true

        GridView {
            id: tiles
            x: viewport.overhang + root.inset
            width: root.effectiveColumns * tiles.cellWidth
            height: viewport.height
            cellWidth: tileSize.width + Theme.tile.gap
            cellHeight: tileSize.height + Theme.tile.gap
            topMargin: root.verticalPadding
            bottomMargin: root.verticalPadding
            // The grid moves the focus and scrolls by itself.
            interactive: false
            currentIndex: -1
            cacheBuffer: tiles.cellHeight
            model: root.model

            delegate: MediaTile {
                required property int index
                required property var modelData

                kind: root.tileKind
                item: modelData

                onActivated: {
                    root.currentIndex = index;
                    root.activated(index, modelData);
                }

                onActiveFocusChanged: if (activeFocus) root.currentIndex = index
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
