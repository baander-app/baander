import QtQuick
import Baander.Desktop.Components

/**
 * The pointer on a music card or row: a click selects its item, a double click plays it, a right click asks for its
 * menu. An item without a `kind` is not selectable, and a click activates it.
 *
 * A click marks the item at once and opens the context panel after the double-click interval, because the opening
 * panel moves or covers the cards and the second click would reach another one.
 *
 * A row in a list with a `selection` takes part in it: Ctrl and Shift select several rows, and a drag carries them.
 */
MouseArea {
    id: root
    /** `album`, `artist` or `song`. */
    property string kind: ""
    property string publicId: ""
    /** The `MusicSongSelection` of the list, or null for a card or a row on its own. */
    property var selection: null
    /** Names the row in the selection. */
    property string rowKey: root.publicId
    /** Names the card or row on its page, where another one can stand for the same item. */
    property string place: root.rowKey
    /** Whether the card or row stands for the item that a click selects. */
    property bool own: true
    readonly property bool marked: root.selection !== null && root.selection.rows.revision >= 0 && root.selection.rows.holds(root.rowKey)
    property bool dragging: false
    /** The press has become a drag, which is no click. */
    property bool dragged: false
    property point pressedAt: Qt.point(0, 0)

    signal activated()
    signal playRequested()
    signal menuRequested(real x, real y)

    readonly property bool selectable: root.kind.length > 0 && root.publicId.length > 0
    readonly property bool selected: root.selectable && DesktopSelection.shows(root.kind, root.publicId, root.place, root.own)

    acceptedButtons: Qt.LeftButton | Qt.RightButton
    hoverEnabled: true
    cursorShape: root.dragging ? Qt.ClosedHandCursor : Qt.PointingHandCursor

    onPressed: mouse => {
        // A second button ends the drag of the first one and does nothing else.
        root.preventStealing = false;
        if (mouse.buttons !== mouse.button) {
            if (root.dragging) DesktopSongDrag.cancel();
            root.dragging = false;
            return;
        }
        root.parent.forceActiveFocus();
        root.dragged = false;
        root.pressedAt = Qt.point(mouse.x, mouse.y);
        // A list takes the drag of a finger over to scroll, but not that of a mouse.
        root.preventStealing = root.selection !== null && mouse.button === Qt.LeftButton && mouse.source === Qt.MouseEventNotSynthesized;
        if (mouse.button === Qt.RightButton) root.menuRequested(mouse.x, mouse.y);
    }
    onPositionChanged: mouse => {
        if (root.dragging) DesktopSongDrag.moveTo(root.mapToItem(null, mouse.x, mouse.y));
        if (root.dragged || !root.preventStealing || !(mouse.buttons & Qt.LeftButton)) return;
        const way = Math.abs(mouse.x - root.pressedAt.x) + Math.abs(mouse.y - root.pressedAt.y);
        if (way < Application.styleHints.startDragDistance) return;
        root.dragged = true;
        panelDelay.stop();
        root.dragging = root.selection.drag(root.rowKey, root.mapToItem(null, mouse.x, mouse.y));
        // A list that scrolls under the drag keeps its current row, and the pointer with it.
        const view = root.parent.ListView.view;
        if (view) view.currentIndex = view.indexAt(root.parent.x + 1, root.parent.y + 1);
    }
    onReleased: mouse => {
        if (mouse.button !== Qt.LeftButton) return;
        if (root.dragging) DesktopSongDrag.drop();
        root.dragging = false;
    }
    onCanceled: {
        if (root.dragging) DesktopSongDrag.cancel();
        root.dragging = false;
    }
    Component.onDestruction: if (root.dragging) DesktopSongDrag.cancel()
    onClicked: mouse => { if (mouse.button === Qt.LeftButton && !root.dragged) root.click(mouse.modifiers); }

    function click(modifiers) {
        if (root.selection !== null && !root.selection.click(root.rowKey, modifiers)) {
            panelDelay.stop();
            return;
        }
        if (!root.selectable) {
            root.activated();
            return;
        }
        DesktopSelection.follow(root.kind, root.publicId, root.place);
        panelDelay.restart();
    }
    onDoubleClicked: mouse => {
        if (mouse.button !== Qt.LeftButton || !root.selectable || mouse.modifiers & (Qt.ShiftModifier | Qt.ControlModifier)) return;
        panelDelay.stop();
        root.playRequested();
    }

    Timer {
        id: panelDelay
        interval: Application.styleHints.mouseDoubleClickInterval
        onTriggered: {
            // By now it can be one of several, while the panel is about one, or the page would move under a drag.
            if (DesktopSongDrag.active || root.selection !== null && root.selection.several) return;
            if (!DesktopSelection.isLastClick(root.kind, root.publicId, root.place)) return;
            DesktopSelection.select(root.kind, root.publicId, root.place);
        }
    }
}
