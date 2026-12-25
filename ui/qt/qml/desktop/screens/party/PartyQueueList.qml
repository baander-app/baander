import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The items that wait in a party's queue. The host removes them, and moves them by dragging a row's handle
 * or with the arrow keys while the handle has focus. A long queue scrolls by itself.
 */
Item {
    id: root
    /** The waiting items as `party.session` describes them. */
    property var items: []
    property bool editable: false
    property bool busy: false

    /** The rows on screen, which stay under a drag and while only the state of the party's members changes. */
    property var shown: []
    /** The IDs in the order that the host has asked for, until the party has it or refuses it. */
    property var asked: null
    /** The moves that the party has not answered yet. */
    property int moves: 0
    property int dragFrom: -1
    /** The gap the dragged row would drop into: 0 is above the first row. */
    property int dropGap: -1

    readonly property int rowHeight: DesktopTheme.scaled(48)
    readonly property int visibleRows: 8
    readonly property alias count: list.count
    readonly property alias listView: list

    signal moveRequested(string itemId, int index)
    signal removeRequested(string itemId)

    implicitHeight: Math.min(root.shown.length, root.visibleRows) * (root.rowHeight + list.spacing)

    /** What the server has, in the asked order where there is one. */
    function show() {
        if (root.dragFrom >= 0) return;
        let next = root.items;
        if (root.asked !== null) {
            // An item that came meanwhile stands at the end.
            const place = item => (root.asked.indexOf(item.publicId) + root.asked.length + 1) % (root.asked.length + 1);
            next = next.slice().sort((a, b) => place(a) - place(b));
        }
        if (JSON.stringify(next) === JSON.stringify(root.shown)) return;
        const y = list.contentY;
        root.shown = next;
        list.forceLayout();
        list.contentY = Math.max(0, Math.min(y, list.contentHeight - list.height));
    }

    /** Moves an item to a place among the waiting ones, at once here and then in the party. */
    function move(from, to) {
        if (from < 0 || to < 0 || to >= root.shown.length || to === from) return;
        const ids = root.shown.map(item => item.publicId);
        const [id] = ids.splice(from, 1);
        ids.splice(to, 0, id);
        root.asked = ids;
        root.moves += 1;
        root.show();
        root.moveRequested(id, to);
    }

    /** The party has answered a move. Its own order counts again after the last one, not between two of them. */
    function settle() {
        root.moves -= 1;
        if (root.moves > 0) return;
        root.asked = null;
        root.show();
    }

    function moveWithKeys(from, to) {
        root.move(from, to);
        list.positionViewAtIndex(to, ListView.Contain);
        const row = list.itemAtIndex(to);
        if (row) row.handle.forceActiveFocus();
    }

    function endDrag() {
        dropTracker.stop();
        root.dragFrom = -1;
        root.dropGap = -1;
        root.show();
    }

    function drop() {
        const from = root.dragFrom;
        const gap = root.dropGap;
        root.dragFrom = -1;
        if (gap >= 0) root.move(from, gap > from ? gap - 1 : gap);
        root.endDrag();
    }

    onItemsChanged: root.show()
    Component.onCompleted: root.show()

    ListView {
        id: list
        objectName: "partyQueueList"
        anchors.fill: parent
        clip: true
        spacing: 2
        // Rows by their number keep their focus while the queue changes under them.
        model: root.shown.length
        interactive: list.contentHeight > list.height
        boundsBehavior: Flickable.StopAtBounds
        ScrollBar.vertical: ScrollBar { policy: ScrollBar.AsNeeded }

        highlightFollowsCurrentItem: false

        ArrowGroup {}
        FocusReveal { view: list }

        delegate: Item {
            id: entry
            readonly property var item: root.shown[index] || ({})
            readonly property string itemId: String(entry.item.publicId || "")
            readonly property string title: String(entry.item.title || "Item")
            readonly property alias facts: factsText.text
            readonly property alias handle: handle
            readonly property alias removeButton: removeButton
            width: ListView.view ? ListView.view.width : 0
            height: root.rowHeight
            opacity: root.dragFrom === index ? 0.5 : 1

            HoverHandler { id: hover }

            DesktopButton {
                id: handle
                objectName: "partyQueueHandle-" + index
                anchors.verticalCenter: parent.verticalCenter
                width: 20
                visible: root.editable
                iconOnly: true
                iconName: "grip"
                size: "iconXs"
                variant: "ghost"
                horizontalPaddingOverride: 2
                text: "Move " + entry.title
                Accessible.description: "Up and Down move it"
                foregroundOverride: DesktopTheme.color.mutedForeground
                opacity: hover.hovered || handle.activeFocus || root.dragFrom === index ? 1 : 0.4
                Keys.onUpPressed: root.moveWithKeys(index, index - 1)
                Keys.onDownPressed: root.moveWithKeys(index, index + 1)

                MouseArea {
                    anchors.fill: parent
                    cursorShape: root.dragFrom >= 0 ? Qt.ClosedHandCursor : Qt.OpenHandCursor
                    // The list would take the drag over to scroll.
                    preventStealing: true
                    onPressed: {
                        handle.forceActiveFocus();
                        root.dragFrom = index;
                    }
                    onPositionChanged: mouse => dropTracker.follow(mapToItem(list, 0, mouse.y).y)
                    onReleased: root.drop()
                    onCanceled: root.endDrag()
                }

                DesktopTooltip {
                    target: handle
                    shown: handle.hovered && root.dragFrom < 0
                    text: "Drag to reorder"
                }
            }

            Column {
                anchors.verticalCenter: parent.verticalCenter
                x: handle.visible ? handle.width + 8 : 0
                width: Math.max(0, (removeButton.visible ? removeButton.x - 8 : parent.width) - x)
                spacing: 2

                DesktopText {
                    width: parent.width
                    text: entry.title
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.foreground
                    elide: Text.ElideRight
                }

                DesktopText {
                    id: factsText
                    width: parent.width
                    visible: text.length > 0
                    text: [entry.item.mark, entry.item.subtitle, entry.item.addedByLine].filter(part => part).join(" · ")
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    elide: Text.ElideRight
                }
            }

            DesktopIconButton {
                id: removeButton
                objectName: "partyQueueRemove-" + index
                anchors.right: parent.right
                anchors.rightMargin: list.interactive ? 12 : 0
                anchors.verticalCenter: parent.verticalCenter
                visible: root.editable
                enabled: !root.busy
                iconName: "close"
                tooltip: "Remove from the queue"
                accessibleName: "Remove " + entry.title + " from the queue"
                size: "iconXs"
                variant: "ghost"
                horizontalPaddingOverride: 6
                onClicked: root.removeRequested(entry.itemId)
            }
        }
    }

    Rectangle {
        objectName: "partyQueueDropLine"
        visible: root.dropGap >= 0
        y: Math.max(0, Math.min(root.height - height, root.dropGap * (root.rowHeight + list.spacing) - list.contentY - 1))
        width: parent.width
        height: 2
        color: DesktopTheme.color.primary
    }

    /** Follows the dragged row, and scrolls the list while the pointer is at one of its edges. */
    Timer {
        id: dropTracker
        property real pointerY: 0
        readonly property int edge: 24
        interval: 16
        repeat: true

        function follow(y) {
            dropTracker.pointerY = y;
            dropTracker.locate();
            dropTracker.start();
        }

        function locate() {
            const gap = Math.round((list.contentY + dropTracker.pointerY) / (root.rowHeight + list.spacing));
            root.dropGap = Math.max(0, Math.min(root.shown.length, gap));
        }

        onTriggered: {
            const step = dropTracker.pointerY < dropTracker.edge ? -8
                : (dropTracker.pointerY > list.height - dropTracker.edge ? 8 : 0);
            const y = Math.max(0, Math.min(list.contentHeight - list.height, list.contentY + step));
            if (step === 0 || y === list.contentY) return;
            list.contentY = y;
            dropTracker.locate();
        }
    }
}
