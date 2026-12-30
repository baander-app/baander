import QtQuick
import Baander.Components
import Baander.Desktop.Components

/**
 * Songs or names below each other. Up and Down move the focus between them, and at an end leave the key to the page. A list
 * that grows or changes keeps the rows that it still has, with the focus.
 */
FocusList {
    id: root
    /** The core's songs, or anything else with a `publicId` and a `title`. */
    property var items: []
    property bool hasCovers: true
    /** The songs of an album have their numbers in place of its cover, and name an artist only where it is not `albumArtist`. */
    property bool numbered: false
    property string albumArtist: ""
    /** The song that the player has. */
    property string playingId: ""
    /** The place in the queue that the player is at, where a song may stand twice. */
    property int playingIndex: -1

    /** The row that has the focus, or had it last. */
    property int currentIndex: 0

    signal itemActivated(int index)
    /** The rows that are there will soon have been passed. */
    signal endNear()
    /** The list had the focus and has nothing any more that could take it. */
    signal emptied()

    model: DesktopRowModel { items: root.items }

    function focusCurrent(): bool {
        return root.focusRow(root.currentIndex);
    }

    /** Gives the focus to the row at this height of the list. */
    function focusNear(y: real): bool {
        return root.focusRow(Math.floor((y + root.flickable.contentY - root.placeOf(0)) / root.step));
    }

    function subtitleOf(song): string {
        const artist = song.artistName || "";
        if (root.numbered) return artist === root.albumArtist ? "" : artist;
        return artist || song.albumName || "";
    }

    function keepFocus() {
        root.flickable.forceLayout();
        if (!root.hasFocus || root.rowAt(root.currentIndex)?.activeFocus) return;
        if (!root.focusCurrent()) root.emptied();
    }

    function askForMore() {
        if (root.count - root.currentIndex < 30) root.endNear();
    }

    onCurrentIndexChanged: root.askForMore()
    /** The items before the last change. */
    property var earlier: []
    onItemsChanged: {
        // The row that has the focus says itself where it has gone.
        if (!root.hasFocus) root.currentIndex = SameItem.placeOf(root.earlier, root.currentIndex, root.items);
        root.earlier = root.items;
        Qt.callLater(root.keepFocus);
    }

    delegate: ListRow {
        id: row
        required property int index
        required property string json
        readonly property var song: JSON.parse(row.json)

        width: ListView.view.width
        height: root.rowHeight
        title: row.song.title || ""
        subtitle: root.subtitleOf(row.song)
        time: row.song.lengthText || ""
        number: root.numbered ? String(row.song.track || row.index + 1) : ""
        hasCover: root.hasCovers && !root.numbered
        artworkUrl: row.song.artworkUrl || ""
        playing: root.playingIndex >= 0 ? row.index === root.playingIndex
            : root.playingId.length > 0 && row.song.publicId === root.playingId
        available: row.song.available !== false

        onActivated: root.itemActivated(row.index)
        onActiveFocusChanged: if (row.activeFocus) root.currentIndex = row.index
        // A row that has gone has the index -1 and the focus until it is deleted.
        onIndexChanged: if (row.activeFocus && row.index >= 0) root.currentIndex = row.index
    }

    Keys.onPressed: function(event) {
        const step = event.key === Qt.Key_Up ? -1 : event.key === Qt.Key_Down ? 1 : 0;
        const next = root.currentIndex + step;
        event.accepted = step !== 0 && next >= 0 && next < root.count && root.focusRow(next);
    }
}
