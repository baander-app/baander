import QtQuick
import Baander.Desktop.Components

/**
 * Cards of one size side by side in rows, like a `Flow`, of which only the rows near the visible part of `view` exist.
 * A card stays when it scrolls away while it holds the focus of the page, also behind its open menu or dialog, or while
 * its `busy` says that it waits for an answer. The delegate is a focus scope, gets its size from the grid and takes its
 * item from `model.json`, as for `DesktopRowModel`.
 */
Item {
    id: root
    /** The Flickable that scrolls the grid. */
    required property Flickable view
    required property real cellWidth
    required property real cellHeight
    property real spacing: 16
    property var items: []
    property alias keyField: rows.keyField
    property alias delegate: repeater.delegate

    readonly property alias cards: repeater
    readonly property int columns: Math.max(1, Math.floor((root.width + root.spacing) / (root.cellWidth + root.spacing)))
    readonly property int rowCount: Math.ceil(root.items.length / root.columns)
    /** The indexes of the items that have a card. */
    property var made: []
    /** The list that `keys` and `texts` are of. */
    property var known: null
    /** Names every item to `rows`, also the ones without a card, so that two of one key stay apart. */
    property var keys: []
    /** The JSON of each item that has had a card. */
    property var texts: []
    /** Whether the grid has its place in `view`. */
    property bool placed: false

    implicitHeight: Math.max(0, root.rowCount * (root.cellHeight + root.spacing) - root.spacing)

    /** Makes the cards of the visible part and of one height of `view` around it, keeps those in use and drops the others. */
    function look(also) {
        if (!root.visible) return;
        const changed = root.known !== root.items;
        if (changed) {
            root.known = root.items;
            root.keys = rows.keysOf(root.items);
            root.texts = [];
        }
        const pitch = root.cellHeight + root.spacing;
        const top = root.view.contentY - root.mapToItem(root.view.contentItem, 0, 0).y;
        const first = Math.max(0, Math.floor((top - root.view.height) / pitch)) * root.columns;
        const end = Math.min(root.items.length, Math.ceil((top + 2 * root.view.height) / pitch) * root.columns);
        const wanted = new Set(root.inUse());
        if (also !== undefined) wanted.add(also);
        for (let index = first; index < end; ++index) wanted.add(index);
        const next = Array.from(wanted).sort((a, b) => a - b);
        if (changed || next.length !== root.made.length || next.some((index, at) => index !== root.made[at])) {
            root.made = next;
            rows.show(next.map(index => ({ key: root.keys[index], json: root.textOf(index) })));
        }
        root.place();
    }

    function textOf(index) {
        if (root.texts[index] === undefined) root.texts[index] = JSON.stringify(root.items[index]);
        return root.texts[index];
    }

    /** The indexes now of the items whose cards must stay. */
    function inUse() {
        const indexes = [];
        for (let at = 0; at < repeater.count; ++at) {
            const card = repeater.itemAt(at);
            if (card && (card.focus || card.busy === true)) indexes.push(root.keys.indexOf(rows.get(at).key));
        }
        return indexes.filter(index => index >= 0);
    }

    /** The card of the first item named `key`, made when it is not near the visible part, or null without such an item. */
    function cardOf(key) {
        const index = root.items.findIndex(item => String(item[root.keyField]) === key);
        if (index < 0 || !root.visible || !root.placed) return null;
        root.look(index);
        return repeater.itemAt(root.made.indexOf(index));
    }

    function place() {
        for (let at = 0; at < repeater.count; ++at) {
            const card = repeater.itemAt(at);
            const index = root.made[at];
            if (!card) continue;
            card.x = (index % root.columns) * (root.cellWidth + root.spacing);
            card.y = Math.floor(index / root.columns) * (root.cellHeight + root.spacing);
            card.width = root.cellWidth;
            card.height = root.cellHeight;
        }
    }

    function lookLater() { Qt.callLater(root.placed ? root.look : root.settle); }

    /** Lays out what is around the grid. Before that, all the grids of a page lie at its top and would make cards there. */
    function settle() {
        for (let item = root.parent; item && item !== root.view.contentItem; item = item.parent) {
            if (typeof item.forceLayout === "function") item.forceLayout();
        }
        root.placed = true;
        // The other grids of the page do the same first.
        Qt.callLater(root.look);
    }

    onItemsChanged: root.lookLater()
    onColumnsChanged: root.lookLater()
    onCellWidthChanged: root.lookLater()
    onCellHeightChanged: root.lookLater()
    onVisibleChanged: root.lookLater()

    Connections {
        target: root.view
        function onContentYChanged() {
            if (root.placed) root.look();
            else root.lookLater();
        }
        function onHeightChanged() { root.lookLater(); }
        // The layout of what lies above moves the grid.
        function onContentHeightChanged() { root.lookLater(); }
    }

    Repeater {
        id: repeater
        model: DesktopRowModel { id: rows }
    }
}
