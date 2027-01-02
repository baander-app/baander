import QtQuick
import Baander.Theme

/** A titled row of tiles that scrolls sideways with the focus. Only the tiles near its window exist and load their pictures. */
FocusScope {
    id: root
    property string title: ""
    property var model: []
    /** Which list this is, for a row that can get another one in its place. It is to be set before the model. */
    property string listId: ""
    property int currentIndex: 0
    property string tileKind: "poster"
    /** The `id` of the item that plays, which a station shows. */
    property string playingId: ""
    property int focusPadding: Theme.space.md
    /** How far the tiles go on beyond the row's own right side, up to the edge of the screen. */
    property int overhang: Theme.safeArea.horizontal

    /** Why the items that follow could not be read. The row then ends with a tile that asks for them. */
    property string rest: ""

    readonly property alias count: tiles.count
    readonly property bool hasRest: root.rest.length > 0 && root.count > 0
    readonly property RestTile restTile: tiles.footerItem?.tile ?? null
    readonly property alias tileSize: tileSize
    readonly property int headerHeight: title.length > 0 ? titleText.height : 0
    readonly property int step: tileSize.width + Theme.tile.gap

    readonly property alias flickable: tiles
    /** What is seen of the tiles, with room for the ring of the focused one. */
    readonly property alias viewport: viewport

    signal activated(int index, var item)
    /** Few tiles follow the focused one, for a list whose next part the page reads by then. */
    signal endNeared()
    signal restRequested()

    visible: count > 0
    implicitHeight: count > 0 ? headerHeight + tileSize.height + 2 * focusPadding : 0
    height: implicitHeight

    /** The tile of an item, or null while it is not near the window. */
    function tileAt(index: int): Focusable {
        return tiles.itemAtIndex(index) as Focusable;
    }

    function press(index, item) {
        root.currentIndex = index;
        root.activated(index, item);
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

    function focusRest() {
        // The view takes back a place behind its end, and the end moves with the layout.
        tiles.forceLayout();
        root.ensureVisible(root.count);
        root.restTile.forceActiveFocus();
    }

    /** Shows the first tile, without the focus. */
    function toStart() {
        root.currentIndex = 0;
        root.scrollTo(-root.focusPadding);
        glide.settle();
    }

    function scrollTo(x) {
        const end = (root.count + (root.hasRest ? 1 : 0)) * root.step - Theme.tile.gap + root.focusPadding - root.width;
        const from = tiles.contentX;
        tiles.contentX = Math.max(-root.focusPadding, Math.min(end, x));
        glide.movedX(tiles.contentX - from);
    }

    function ensureVisible(index) {
        const left = index * root.step - tileSize.reachX;
        const right = left + Math.min(root.width, tileSize.width + 2 * tileSize.reachX);
        if (index === 0) root.scrollTo(-root.focusPadding);
        else if (left < tiles.contentX) root.scrollTo(left);
        else if (right > tiles.contentX + root.width) root.scrollTo(right - root.width);
    }

    function askForMore() {
        if (root.count > 0 && root.currentIndex >= root.count - 12) root.endNeared();
    }

    function saveState() {
        return { currentIndex: root.currentIndex, contentX: tiles.contentX, shown: root.shown };
    }

    /** Without the focus, for a row beside the one that gets it. */
    function restorePosition(state) {
        root.currentIndex = Math.max(0, Math.min(Math.max(0, root.count - 1), SameItem.placeOf(state.shown, state.currentIndex || 0, root.model)));
        root.scrollTo(state.contentX || 0);
        glide.settle();
    }

    function restoreState(state) {
        if (!state || root.count === 0) return;
        root.restorePosition(state);
        root.ensureVisible(root.currentIndex);
        root.focusTile();
    }

    onCurrentIndexChanged: root.askForMore()
    // An item that is hidden keeps the focus.
    onHasRestChanged: if (!root.hasRest && root.restTile?.activeFocus) root.focusInitial()
    onModelChanged: root.takeModel()
    Component.onCompleted: root.takeModel()

    /** The items that the tiles show, and the list they are from. */
    property var shown: []
    property string shownId: ""

    /**
     * Keeps the item, or when that has gone the place, with the focus. A view starts at its first item with every new list,
     * and gives that the focus. When the rest has come, the focus goes on to its first item.
     */
    function takeModel() {
        const hadRestFocus = root.restTile?.activeFocus === true, isLonger = root.model.length > root.shown.length;
        const before = root.currentIndex;
        const index = hadRestFocus && isLonger ? root.shown.length
            : root.listId === root.shownId ? SameItem.placeOf(root.shown, before, root.model) : before;
        const x = tiles.contentX, focused = tiles.activeFocus, isAtStart = x <= -root.focusPadding;
        root.shown = root.model;
        root.shownId = root.listId;
        tiles.model = root.model;
        tiles.currentIndex = -1;
        if (root.count === 0) return;
        root.currentIndex = Math.min(root.count - 1, index);
        root.scrollTo(isAtStart ? x : x + (index - before) * root.step);
        root.ensureVisible(root.currentIndex);
        glide.settle();
        if (hadRestFocus && !isLonger && root.hasRest) root.focusRest();
        else if (focused) root.focusTile();
    }

    TileSize { id: tileSize; kind: root.tileKind }
    Glide { id: glide; limit: 2 * root.step }

    TypeText {
        id: titleText
        x: root.focusPadding
        y: 0
        width: Math.max(0, root.width - root.focusPadding)
        visible: root.title.length > 0
        text: root.title
        typeRole: Theme.text.title
        color: Theme.color.foreground
        horizontalAlignment: Text.AlignLeft
    }

    Item {
        id: viewport
        y: root.headerHeight
        width: root.width + root.overhang
        height: tileSize.height + 2 * root.focusPadding
        clip: true

        ListView {
            id: tiles
            y: root.focusPadding
            width: viewport.width
            transform: glide
            height: tileSize.height
            orientation: ListView.Horizontal
            spacing: Theme.tile.gap
            leftMargin: root.focusPadding
            rightMargin: root.focusPadding
            // The row moves the focus and scrolls by itself.
            interactive: false
            currentIndex: -1
            cacheBuffer: 2 * root.step

            delegate: tileSize.station ? stationTile : pictureTile

            footer: Item {
                readonly property alias tile: restTile
                width: root.hasRest ? root.step : 0
                height: tileSize.height

                RestTile {
                    id: restTile
                    objectName: "rowRest"
                    x: Theme.tile.gap
                    visible: root.hasRest
                    kind: root.tileKind
                    text: root.rest
                    onActivated: root.restRequested()
                }
            }
        }
    }

    Component {
        id: pictureTile

        MediaTile {
            required property int index
            required property var modelData

            kind: root.tileKind
            item: modelData
            onActivated: root.press(index, modelData)
            onActiveFocusChanged: if (activeFocus) root.currentIndex = index
        }
    }

    Component {
        id: stationTile

        StationTile {
            required property int index
            required property var modelData

            item: modelData
            playing: root.playingId.length > 0 && modelData.id === root.playingId
            onActivated: root.press(index, modelData)
            onActiveFocusChanged: if (activeFocus) root.currentIndex = index
        }
    }

    Keys.onPressed: function(event) {
        if (event.key === Qt.Key_Left) {
            // From the first tile the way goes on to what lies beside the row, but not at the end of a held key.
            if (root.restTile?.activeFocus) root.focusInitial();
            else if (root.currentIndex > 0) root.focusItem(root.currentIndex - 1);
            else if (!event.isAutoRepeat) return;
            event.accepted = true;
        } else if (event.key === Qt.Key_Right) {
            if (root.currentIndex < root.count - 1) root.focusItem(root.currentIndex + 1);
            else if (root.hasRest) root.focusRest();
            event.accepted = true;
        }
    }
}
