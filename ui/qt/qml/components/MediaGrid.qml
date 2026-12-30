import QtQuick
import Baander.Theme

/**
 * Tiles in rows below each other, with the letters they begin with beside them. As many as fit stand in a row, and fill its
 * width. Only the rows near its window exist and load their pictures.
 */
FocusScope {
    id: root
    property string title: ""
    property var model: []
    property string tileKind: "poster"
    property int currentIndex: 0
    /** The focused tile and its ring have room above the first row, below the last one and between two. */
    readonly property int rowGap: Math.max(Theme.tile.gap, tileSize.reachY)
    property int verticalPadding: Math.max(Theme.space.md, tileSize.reachY)
    property int stripWidth: Theme.space.xl2
    /** False for tiles in another order than that of their names. */
    property bool lettered: true

    readonly property alias count: tiles.count
    readonly property alias tileSize: tileSize
    /** The first row has its padding above it. */
    readonly property int headerHeight: title.length > 0 ? titleText.height : 0
    /** Half of the gap between two tiles lies on each side of a tile. */
    readonly property int halfGap: Theme.tile.gap / 2
    readonly property int effectiveColumns: tileSize.columnsIn(root.tilesRoom)
    readonly property int tilesX: root.letters.length > 0 ? root.stripWidth : Theme.space.md - root.halfGap
    /** From the first tile of a row to the margin at the right of the page. */
    readonly property int tilesRoom: Math.max(0, root.width - root.tilesX - root.halfGap - Theme.space.md)
    /** The letter of each item. */
    readonly property var itemLetters: Array.from(root.model || []).map(item => NameLetters.indexLetterOf(item.title || ""))
    readonly property var letters: {
        if (!root.lettered) return [];
        const letters = Array.from(new Set(root.itemLetters)).sort();
        return letters[0] === "#" ? letters.slice(1).concat("#") : letters;
    }

    /** The tiles run on to the edge of the screen, and the one with the focus stays inside the safe area. 0 where something follows below. */
    property int below: Theme.safeArea.vertical

    readonly property alias flickable: tiles
    /** What is seen of the tiles, with room for the ring of the focused one. */
    readonly property alias viewport: viewport
    property alias letterStrip: letterStrip

    signal activated(int index, var item)
    signal letterJumped(string letter)

    height: implicitHeight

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
        const end = rows * tiles.cellHeight - root.rowGap + tiles.bottomMargin - tiles.height;
        const from = tiles.contentY;
        tiles.contentY = Math.max(-tiles.topMargin, Math.min(end, y));
        glide.movedY(tiles.contentY - from);
    }

    function ensureVisible(index) {
        const row = Math.floor(index / root.effectiveColumns);
        const top = row * tiles.cellHeight - tileSize.reachY;
        const bottom = top + Math.min(tiles.height - root.below, tileSize.height + 2 * tileSize.reachY);
        if (row === 0) root.scrollTo(-tiles.topMargin);
        else if (top < tiles.contentY) root.scrollTo(top);
        else if (bottom > tiles.contentY + tiles.height - root.below) root.scrollTo(bottom - tiles.height + root.below);
    }

    function openLetterStrip() {
        if (root.letters.length === 0) return;
        letterStrip.focusLetter(root.itemLetters[root.currentIndex]);
    }

    function jumpToLetter(letter) {
        const index = root.itemLetters.indexOf(letter);
        if (index < 0) {
            root.returnToGrid();
            return;
        }
        root.focusIndex(index);
        root.letterJumped(letter);
    }

    function returnToGrid() {
        root.focusIndex(root.currentIndex);
    }

    function saveState() {
        return { currentIndex: root.currentIndex, contentY: tiles.contentY, shown: root.shown };
    }

    function restoreState(state) {
        if (!state || root.count === 0) return;
        root.currentIndex = Math.max(0, Math.min(root.count - 1, SameItem.placeOf(state.shown, state.currentIndex || 0, root.model)));
        root.scrollTo(state.contentY || 0);
        root.ensureVisible(root.currentIndex);
        glide.settle();
        root.focusTile();
    }

    /** The grid has become shorter, because something stands below it. */
    function keepInView() {
        if (tiles.activeFocus && root.count > 0) root.ensureVisible(root.currentIndex);
    }

    onModelChanged: root.takeModel()
    Component.onCompleted: root.takeModel()

    /** The items that the tiles show. */
    property var shown: []

    /**
     * Keeps the item, or when that has gone the place, with the focus. A view starts at its first item with every new list,
     * and gives that the focus.
     */
    function takeModel() {
        const before = root.currentIndex, index = SameItem.placeOf(root.shown, before, root.model);
        const y = tiles.contentY, focused = tiles.activeFocus, isAtStart = y <= -tiles.topMargin;
        root.shown = root.model;
        tiles.model = root.model;
        tiles.currentIndex = -1;
        if (root.count === 0) return;
        root.currentIndex = Math.min(root.count - 1, index);
        const rows = Math.floor(index / root.effectiveColumns) - Math.floor(before / root.effectiveColumns);
        root.scrollTo(isAtStart ? y : y + rows * tiles.cellHeight);
        root.ensureVisible(root.currentIndex);
        glide.settle();
        if (focused) root.focusTile();
    }

    TileSize { id: tileSize; kind: root.tileKind; fittedWidth: tileSize.widthIn(root.tilesRoom) }
    Glide { id: glide; limit: 2 * tiles.cellHeight }

    TypeText {
        id: titleText
        x: Theme.space.md
        y: 0
        width: Math.max(0, root.width - 2 * Theme.space.md)
        visible: root.title.length > 0
        text: root.title
        typeRole: Theme.text.titleLg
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
        readonly property int overhang: Math.max(0, tileSize.reachX - root.halfGap)
        x: root.tilesX - viewport.overhang
        y: root.headerHeight
        width: Math.max(0, root.width - root.tilesX) + 2 * viewport.overhang
        height: Math.max(0, root.height - root.headerHeight) + root.below
        clip: true

        GridView {
            id: tiles
            x: viewport.overhang + root.halfGap
            width: root.effectiveColumns * tiles.cellWidth
            height: viewport.height
            cellWidth: tileSize.width + Theme.tile.gap
            cellHeight: tileSize.height + root.rowGap
            topMargin: root.verticalPadding
            bottomMargin: root.verticalPadding + root.below
            // The grid moves the focus and scrolls by itself.
            interactive: false
            currentIndex: -1
            cacheBuffer: tiles.cellHeight
            onHeightChanged: root.keepInView()
            onBottomMarginChanged: root.keepInView()

            delegate: MediaTile {
                required property int index
                required property var modelData

                kind: root.tileKind
                fittedWidth: tileSize.fittedWidth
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
            // From the first column the way goes on to the letters or to what lies beside the grid, but not at the end of a held key.
            if (col > 0) root.focusIndex(index - 1);
            else if (!event.isAutoRepeat) {
                if (root.letters.length === 0) return;
                root.openLetterStrip();
            }
            event.accepted = true;
        } else if (event.key === Qt.Key_Right) {
            if (col < cols - 1 && index + 1 < root.count) root.focusIndex(index + 1);
            event.accepted = true;
        } else if (event.key === Qt.Key_Up) {
            if (index - cols >= 0) root.focusIndex(index - cols);
            else if (!event.isAutoRepeat) return;
            event.accepted = true;
        } else if (event.key === Qt.Key_Down) {
            // Above a last row that is shorter, the way down leads to its end.
            const last = root.count - 1;
            if (Math.floor(index / cols) < Math.floor(last / cols)) root.focusIndex(Math.min(index + cols, last));
            else if (!event.isAutoRepeat) return;
            event.accepted = true;
        }
    }
}
