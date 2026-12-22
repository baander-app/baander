import QtQuick
import Baander.Desktop.Components

/**
 * The pointer on a music card or row: a click selects its item, a double click plays it, a right click asks for its
 * menu. An item without a `kind` is not selectable, and a click activates it.
 *
 * A click marks the item at once and opens the context panel after the double-click interval, because the opening
 * panel moves or covers the cards and the second click would reach another one.
 */
MouseArea {
    id: root
    /** `album`, `artist` or `song`. */
    property string kind: ""
    property string publicId: ""

    signal activated()
    signal playRequested()
    signal menuRequested(real x, real y)

    readonly property bool selectable: root.kind.length > 0 && root.publicId.length > 0
    readonly property bool selected: root.selectable && DesktopSelection.shows(root.kind, root.publicId)

    acceptedButtons: Qt.LeftButton | Qt.RightButton
    hoverEnabled: true
    cursorShape: root.selectable ? Qt.ArrowCursor : Qt.PointingHandCursor

    onPressed: mouse => {
        root.parent.forceActiveFocus();
        if (mouse.button === Qt.RightButton) root.menuRequested(mouse.x, mouse.y);
    }
    onClicked: mouse => {
        if (mouse.button !== Qt.LeftButton) return;
        if (!root.selectable) {
            root.activated();
            return;
        }
        DesktopSelection.follow(root.kind, root.publicId);
        panelDelay.restart();
    }
    onDoubleClicked: mouse => {
        if (mouse.button !== Qt.LeftButton || !root.selectable) return;
        panelDelay.stop();
        root.playRequested();
    }

    Timer {
        id: panelDelay
        interval: Application.styleHints.mouseDoubleClickInterval
        onTriggered: DesktopSelection.select(root.kind, root.publicId)
    }
}
