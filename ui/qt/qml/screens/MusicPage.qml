pragma ComponentBehavior: Bound

import QtQuick
import Baander.Theme
import Baander.Components

/**
 * Rows of tiles and below them a list of songs, which scroll with the focus as one page. Of the songs only those near the
 * window exist, however many there are.
 */
FocusScope {
    id: root
    property string title: ""
    /** Objects with `id`, `title` and `items`, each of which is what a MediaTile shows. */
    property var rows: []
    /** Above the songs. */
    property string listTitle: ""
    /** The ClientReads whose next parts the page shows. */
    property var reads: []
    readonly property alias rest: rest
    readonly property alias list: songs
    readonly property alias titleText: titleLabel
    readonly property alias rowRepeater: rowRepeater

    readonly property bool isEmpty: root.rows.length === 0 && songs.count === 0
    /** The list has the focus, or had it last; otherwise it is this row. */
    property bool isInList: false
    property int lastRow: 0

    /** Where the page is while the list has the focus: its title stays, or the rows give it their room. */
    readonly property real listTop: root.rows.length === 0 ? 0 : songs.y - (listLabel.visible ? listLabel.height : 0)
    readonly property real scrolled: root.isInList ? root.listTop : root.lastRow > 0 ? root.rowAt(root.lastRow)?.y ?? 0 : 0

    signal tileActivated(string kind, string publicId)

    function rowAt(index: int): MediaRow {
        return rowRepeater.itemAt(index) as MediaRow;
    }

    function focusedRow(): int {
        for (let i = 0; i < rowRepeater.count; ++i) {
            if (root.rowAt(i)?.activeFocus) return i;
        }
        return -1;
    }

    function focusRow(index: int): bool {
        const row = root.rowAt(index);
        if (!row || row.count === 0) return false;
        row.focusInitial();
        return true;
    }

    /** Where the focus was last, and at first the first tile or song. */
    function focusInitial(): bool {
        if (root.isInList && songs.focusCurrent()) return true;
        return root.focusRow(Math.min(root.lastRow, root.rows.length - 1)) || songs.focusCurrent();
    }

    /** Gives the focus to what lies at this height of the page. */
    function focusNear(y: real): bool {
        const place = y + root.scrolled;
        if (place >= songs.y && songs.focusNear(place - songs.y)) return true;
        for (let i = rowRepeater.count - 1; i >= 0; --i) {
            if (root.rowAt(i).y <= place && root.focusRow(i)) return true;
        }
        return root.focusInitial();
    }

    /** What had the focus may have gone with the news. An item that is hidden still has it. */
    function keepFocus() {
        if (root.activeFocus && root.focusedRow() < 0 && !songs.hasFocus && !(rest.visible && rest.activeFocus)) root.focusInitial();
    }

    onRowsChanged: Qt.callLater(root.keepFocus)

    Item {
        // The rows run on to the edge of the screen, and rings reach out of the page.
        x: -Theme.space.md
        width: root.width + Theme.space.md + Theme.safeArea.horizontal
        height: root.height - rest.height
        clip: true

        Item {
            id: content
            x: Theme.space.md
            y: -root.scrolled
            width: root.width
            Behavior on y { NumberAnimation { duration: Motion.move; easing.type: Easing.OutCubic } }

            Column {
                id: above
                width: root.width

                TypeText {
                    id: titleLabel
                    objectName: "pageTitle"
                    x: Theme.space.md
                    width: root.width - 2 * Theme.space.md
                    bottomPadding: Theme.space.sm
                    visible: text.length > 0
                    text: root.title
                    typeRole: Theme.text.titleLg
                    Accessible.role: Accessible.Heading
                    Accessible.name: root.title
                }

                Repeater {
                    id: rowRepeater
                    // By number, so that a row which is read again keeps its tiles' place and the focus.
                    model: root.rows.length

                    MediaRow {
                        id: line
                        required property int index
                        readonly property var row: root.rows[line.index] ?? ({})
                        onRowChanged: {
                            line.listId = line.row.id ?? "";
                            line.model = line.row.items ?? [];
                        }
                        objectName: "musicRow-" + (line.row.id ?? line.index)
                        width: root.width
                        title: line.row.title ?? ""
                        tileKind: "square"
                        onActiveFocusChanged: {
                            if (!line.activeFocus) return;
                            root.lastRow = line.index;
                            root.isInList = false;
                        }
                        onActivated: function(index, item) { root.tileActivated(item.kind, item.publicId); }
                    }
                }

                TypeText {
                    id: listLabel
                    x: Theme.space.md
                    width: root.width - 2 * Theme.space.md
                    bottomPadding: Theme.space.xs
                    visible: text.length > 0 && songs.count > 0
                    text: root.listTitle
                    typeRole: Theme.text.title
                    Accessible.role: Accessible.Heading
                    Accessible.name: root.listTitle
                }
            }

            SongList {
                id: songs
                objectName: "songList"
                // The text of its rows stands in line with the titles, and their rings lie in a margin of its own.
                x: Theme.space.md - Theme.space.sm - songs.ringSpace
                y: above.height
                width: root.width - x + songs.ringSpace
                height: root.height - rest.height - (songs.y - root.listTop)
                visible: songs.count > 0
                onHasFocusChanged: if (songs.hasFocus) root.isInList = true
                onEmptied: root.keepFocus()
            }
        }
    }

    ReadOn {
        id: rest
        anchors.bottom: parent.bottom
        width: root.width
        reads: root.isEmpty ? [] : root.reads
        onGone: Qt.callLater(root.keepFocus)
    }

    Keys.onPressed: function(event) {
        const row = root.focusedRow();
        if (event.key === Qt.Key_Up && rest.activeFocus) {
            event.accepted = root.focusInitial();
        } else if (event.key === Qt.Key_Down) {
            event.accepted = row >= 0 && (root.focusRow(row + 1) || songs.focusCurrent());
            if (event.accepted || rest.activeFocus || !rest.visible) return;
            rest.focusInitial();
            event.accepted = true;
        } else if (event.key === Qt.Key_Up) {
            event.accepted = row > 0 ? root.focusRow(row - 1) : row < 0 && songs.hasFocus && root.focusRow(root.rows.length - 1);
        } else {
            event.accepted = false;
        }
    }
}
