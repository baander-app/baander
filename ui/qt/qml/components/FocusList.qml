import QtQuick
import Baander.Theme

/**
 * Rows of one height below each other that scroll with the focus, which the page moves. Only the rows near its window
 * exist and load their pictures. The ring of the focused row lies in a margin of `ringSpace` on all four sides.
 */
Item {
    id: root
    property var model: []
    property alias delegate: rows.delegate
    property int rowHeight: Theme.row.listHeight
    readonly property int ringSpace: Theme.focus.ringOffset + Theme.focus.ringWidth
    readonly property int step: root.rowHeight + rows.spacing
    readonly property alias count: rows.count
    readonly property alias flickable: rows
    readonly property bool hasFocus: rows.activeFocus

    clip: true

    /** The row of an item, or null while it is not near the window. */
    function rowAt(index: int): Item {
        return rows.itemAtIndex(index);
    }

    /** A view that rows were put into or taken from above its window counts from another place than 0. */
    function placeOf(index: int): real {
        return rows.originY + index * root.step;
    }

    function scrollTo(y) {
        const end = root.placeOf(rows.count) - rows.spacing + rows.bottomMargin - rows.height;
        const from = rows.contentY;
        rows.contentY = Math.max(rows.originY - rows.topMargin, Math.min(end, y));
        glide.movedY(rows.contentY - from);
    }

    function ensureVisible(index) {
        const top = root.placeOf(index) - root.ringSpace;
        const bottom = top + Math.min(rows.height, root.rowHeight + 2 * root.ringSpace);
        if (top < rows.contentY) root.scrollTo(top);
        else if (bottom > rows.contentY + rows.height) root.scrollTo(bottom - rows.height);
    }

    /** Gives the row the focus. False when there is none. */
    function focusRow(index: int): bool {
        if (rows.count === 0) return false;
        const wanted = Math.max(0, Math.min(rows.count - 1, index));
        root.ensureVisible(wanted);
        rows.forceLayout();
        const row = root.rowAt(wanted);
        if (!row) return false;
        row.forceActiveFocus();
        return true;
    }

    /** The row that has the focus, or -1. */
    function focusedRow(): int {
        return Array.from(rows.contentItem.children).find(row => row.activeFocus)?.index ?? -1;
    }

    onModelChanged: root.takeModel()
    Component.onCompleted: root.takeModel()

    /** The items that the rows show, where the model is a list of them. */
    property var shown: []

    /**
     * Keeps the item, or when that has gone the place, with the focus. A view starts at its first row with every new list,
     * and gives that the focus.
     */
    function takeModel() {
        const y = rows.count > 0 ? rows.contentY : -rows.topMargin;
        const before = root.focusedRow();
        const index = SameItem.placeOf(root.shown, before, root.model);
        root.shown = root.model;
        rows.model = root.model;
        rows.currentIndex = -1;
        root.scrollTo(y <= -rows.topMargin ? y : y + (index - before) * root.step);
        glide.settle();
        if (index >= 0) root.focusRow(index);
    }

    Glide { id: glide; limit: 4 * root.step }

    ListView {
        id: rows
        transform: glide
        anchors.fill: parent
        anchors.leftMargin: root.ringSpace
        anchors.rightMargin: root.ringSpace
        spacing: Theme.space.xs
        topMargin: root.ringSpace
        bottomMargin: root.ringSpace
        interactive: false
        currentIndex: -1
        cacheBuffer: 4 * root.step
        // It has become shorter, because something stands below it.
        onHeightChanged: {
            const index = root.focusedRow();
            if (index >= 0) root.ensureVisible(index);
        }
    }
}
