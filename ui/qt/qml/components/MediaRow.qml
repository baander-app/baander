import QtQuick
import Baander.Theme

/** A titled row of tiles that scrolls sideways with the focus. Only the tiles near its window exist and load their pictures. */
FocusScope {
    id: root
    property string title: ""
    property var model: []
    property int currentIndex: 0
    property string tileKind: "poster"
    property int focusPadding: Theme.space.md

    readonly property alias count: tiles.count
    readonly property alias tileSize: tileSize
    readonly property int headerHeight: title.length > 0 ? titleText.height + Theme.space.sm : 0
    readonly property int step: tileSize.width + Theme.tile.gap

    readonly property alias flickable: tiles
    /** What is seen of the tiles, with room for the ring of the focused one. */
    readonly property alias viewport: viewport

    signal activated(int index, var item)

    visible: count > 0
    implicitHeight: count > 0 ? headerHeight + tileSize.height + 2 * focusPadding : 0
    height: implicitHeight

    /** The tile of an item, or null while it is not near the window. */
    function tileAt(index: int): MediaTile {
        return tiles.itemAtIndex(index) as MediaTile;
    }

    function focusItem(index) {
        if (root.count === 0) return;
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
        root.focusItem(root.currentIndex);
    }

    function scrollTo(x) {
        const end = root.count * root.step - Theme.tile.gap + root.focusPadding - tiles.width;
        tiles.contentX = Math.max(-root.focusPadding, Math.min(end, x));
    }

    function ensureVisible(index) {
        const left = index * root.step - tileSize.reachX;
        const right = left + Math.min(tiles.width, tileSize.width + 2 * tileSize.reachX);
        if (index === 0) root.scrollTo(-root.focusPadding);
        else if (left < tiles.contentX) root.scrollTo(left);
        else if (right > tiles.contentX + tiles.width) root.scrollTo(right - tiles.width);
    }

    function saveState() {
        return { currentIndex: root.currentIndex, contentX: tiles.contentX };
    }

    /** Without the focus, for a row beside the one that gets it. */
    function restorePosition(state) {
        root.currentIndex = Math.max(0, Math.min(Math.max(0, root.count - 1), state.currentIndex || 0));
        root.scrollTo(state.contentX || 0);
    }

    function restoreState(state) {
        if (!state || root.count === 0) return;
        root.restorePosition(state);
        root.ensureVisible(root.currentIndex);
        root.focusTile();
    }

    onModelChanged: root.takeModel()
    Component.onCompleted: root.takeModel()

    /** Keeps the place and the focus. A view starts at its first item with every new list, and gives that the focus. */
    function takeModel() {
        const index = root.currentIndex, x = tiles.contentX, focused = tiles.activeFocus;
        tiles.model = root.model;
        tiles.currentIndex = -1;
        if (root.count === 0) return;
        root.currentIndex = Math.min(root.count - 1, index);
        root.scrollTo(x);
        root.ensureVisible(root.currentIndex);
        if (focused) root.focusTile();
    }

    TileSize { id: tileSize; kind: root.tileKind }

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

    Item {
        id: viewport
        y: root.headerHeight
        width: root.width
        height: tileSize.height + 2 * root.focusPadding
        clip: true

        ListView {
            id: tiles
            y: root.focusPadding
            width: root.width
            height: tileSize.height
            orientation: ListView.Horizontal
            spacing: Theme.tile.gap
            leftMargin: root.focusPadding
            rightMargin: root.focusPadding
            // The row moves the focus and scrolls by itself.
            interactive: false
            currentIndex: -1
            cacheBuffer: 2 * root.step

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
        if (event.key === Qt.Key_Left) {
            if (root.currentIndex > 0) root.focusItem(root.currentIndex - 1);
            event.accepted = true;
        } else if (event.key === Qt.Key_Right) {
            if (root.currentIndex < root.count - 1) root.focusItem(root.currentIndex + 1);
            event.accepted = true;
        }
    }
}
