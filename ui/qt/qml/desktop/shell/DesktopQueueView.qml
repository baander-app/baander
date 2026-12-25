import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The Queue tab: plays, removes and reorders the queue's tracks. A row moves by dragging its
 * handle, or with the arrow keys while the handle has focus.
 */
Item {
    id: root
    /** DesktopPlaybackState */
    property var playback: null

    readonly property alias list: queueList

    property int dragFrom: -1
    /** The gap the dragged row would drop into: 0 is above the first row. */
    property int dropGap: -1

    /** Runs `change` and restores the scroll position, which a new array model resets. */
    function edit(change) {
        const view = queueList.listView;
        const y = view.contentY;
        change();
        view.forceLayout();
        view.contentY = Math.max(0, Math.min(y, view.contentHeight - view.height));
    }

    function remove(index) {
        root.edit(() => root.playback.removeFromQueue(index));
    }

    function move(from, to) {
        if (to < 0 || to >= root.playback.queueCount || to === from) return;
        root.edit(() => root.playback.moveInQueue(from, to));
    }

    function moveWithKeys(from, to) {
        root.move(from, to);
        queueList.listView.positionViewAtIndex(to, ListView.Contain);
        const row = queueList.listView.itemAtIndex(to);
        if (row) row.handle.forceActiveFocus();
    }

    function drop() {
        const from = root.dragFrom;
        const gap = root.dropGap;
        root.dragFrom = -1;
        root.dropGap = -1;
        if (from >= 0 && gap >= 0) root.move(from, gap > from ? gap - 1 : gap);
    }

    Column {
        anchors.fill: parent
        anchors.margins: 8
        spacing: 6

        Item {
            id: header
            width: parent.width
            height: DesktopTheme.scaled(28)

            DesktopText {
                x: 4
                anchors.verticalCenter: parent.verticalCenter
                text: root.playback.queueCount + (root.playback.queueCount === 1 ? " track" : " tracks")
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
            }

            DesktopButton {
                objectName: "contextQueueClear"
                anchors.right: parent.right
                visible: root.playback.queueCount > 0
                text: "Clear all"
                size: "sm"
                variant: "ghost"
                typeRoleOverride: DesktopTheme.text.caption
                onClicked: root.playback.clearQueue()
            }
        }

        DesktopListView {
            id: queueList
            objectName: "contextQueueList"
            width: parent.width
            height: Math.max(0, parent.height - header.height - parent.spacing)
            model: root.playback.queueTracks
            spacing: 2
            emptyTitle: "Queue is empty"
            emptyDescription: "Play an album, playlist or song to fill the queue."
            delegate: Item {
                id: entry
                readonly property alias handle: handle
                readonly property bool playing: index === root.playback.currentIndex

                width: ListView.view ? ListView.view.width : 240
                height: row.implicitHeight
                opacity: root.dragFrom === index ? 0.5 : 1

                HoverHandler { id: hover }

                DesktopButton {
                    id: handle
                    objectName: "contextQueueHandle-" + index
                    anchors.verticalCenter: parent.verticalCenter
                    width: 20
                    iconOnly: true
                    iconName: "grip"
                    size: "iconXs"
                    variant: "ghost"
                    horizontalPaddingOverride: 2
                    text: "Move " + row.title
                    Accessible.description: "Up and Down move the track"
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
                        onPositionChanged: mouse => dropTracker.follow(mapToItem(queueList, 0, mouse.y).y)
                        onReleased: {
                            dropTracker.stop();
                            root.drop();
                        }
                        onCanceled: {
                            dropTracker.stop();
                            root.dragFrom = -1;
                            root.dropGap = -1;
                        }
                    }

                    DesktopTooltip {
                        target: handle
                        shown: handle.hovered && root.dragFrom < 0
                        text: "Drag to reorder"
                    }
                }

                DesktopListRow {
                    id: row
                    objectName: "contextQueueRow-" + index
                    anchors.left: handle.right
                    anchors.right: removeButton.left
                    height: implicitHeight
                    title: modelData && modelData.title !== undefined ? String(modelData.title)
                        : (modelData && modelData.name !== undefined ? String(modelData.name) : "Untitled")
                    subtitle: modelData && modelData.artistName !== undefined ? String(modelData.artistName)
                        : (modelData && modelData.subtitle !== undefined ? String(modelData.subtitle)
                        : (modelData && modelData.albumName !== undefined ? String(modelData.albumName) : ""))
                    iconName: entry.playing ? "play" : "music"
                    selected: entry.playing
                    trailingText: entry.playing ? "Playing" : String(index + 1)
                    onClicked: root.playback.playQueueIndex(index)
                }

                DesktopIconButton {
                    id: removeButton
                    objectName: "contextQueueRemove-" + index
                    anchors.right: parent.right
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "close"
                    tooltip: "Remove from queue"
                    accessibleName: "Remove " + row.title + " from the queue"
                    size: "iconXs"
                    variant: "ghost"
                    horizontalPaddingOverride: 6
                    opacity: hover.hovered || removeButton.activeFocus || row.activeFocus ? 1 : 0
                    onClicked: root.remove(index)
                }
            }

            Rectangle {
                visible: root.dropGap >= 0
                y: {
                    const view = queueList.listView;
                    const last = root.dropGap >= view.count;
                    const item = root.dropGap >= 0 ? view.itemAtIndex(last ? view.count - 1 : root.dropGap) : null;
                    return item ? item.y + (last ? item.height : 0) - view.contentY - 1 : 0;
                }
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
                    const view = queueList.listView;
                    const y = Math.max(0, Math.min(view.contentHeight - 1, view.contentY + dropTracker.pointerY));
                    const index = view.indexAt(1, y);
                    if (index < 0) return;
                    const item = view.itemAtIndex(index);
                    root.dropGap = y > item.y + item.height / 2 ? index + 1 : index;
                }

                onTriggered: {
                    const view = queueList.listView;
                    const step = dropTracker.pointerY < dropTracker.edge ? -8
                        : (dropTracker.pointerY > view.height - dropTracker.edge ? 8 : 0);
                    const y = Math.max(0, Math.min(view.contentHeight - view.height, view.contentY + step));
                    if (step === 0 || y === view.contentY) return;
                    view.contentY = y;
                    dropTracker.locate();
                }
            }
        }
    }
}
