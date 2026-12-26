import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

/**
 * The Queue tab: plays, removes and reorders the queue's tracks. A row moves by dragging its
 * handle, or with the arrow keys while the handle has focus. Songs that are dragged here from a page join the queue
 * where they are dropped.
 */
Item {
    id: root
    /** DesktopPlaybackState */
    property var playback: null

    readonly property alias list: queueList

    property int dragFrom: -1
    property var client: null
    property var controller: null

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
        const gap = dropTracker.leave();
        root.dragFrom = -1;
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
                        onReleased: root.drop()
                        onCanceled: {
                            dropTracker.leave();
                            root.dragFrom = -1;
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

            DesktopDropLine { tracker: dropTracker }

            DesktopDropTracker {
                id: dropTracker
                view: queueList.listView
            }

            // Songs from a list on a page go to the place where they are dropped.
            DropArea {
                objectName: "contextQueueDrop"
                anchors.fill: parent
                keys: ["songs"]
                onPositionChanged: drag => dropTracker.follow(drag.y)
                onEntered: drag => dropTracker.follow(drag.y)
                onExited: dropTracker.leave()
                onDropped: drop => {
                    drop.accept();
                    const gap = dropTracker.leave();
                    root.edit(() => MusicSongActions.queue(root, DesktopSongDrag.songs, gap));
                }
            }
        }
    }
}
