import QtQuick
import Baander.Desktop.Components

/** All songs of the library by title. More of them are read as the focus comes near the end of those that are there. */
FocusScope {
    id: root
    objectName: "songsScreen"
    /** The client core's names for the member who listens. */
    property var client: null
    /** The song that the player has. */
    property string playingId: ""

    readonly property bool ready: !stateView.isNeeded
    readonly property alias page: page
    readonly property alias stateView: stateView

    signal playRequested(var wanted)

    function focusInitial() {
        if (!root.ready || !page.focusInitial()) stateView.focusInitial();
    }

    /** The page is there, or has gone. */
    function keepFocus() {
        if (root.visible && root.activeFocus) root.focusInitial();
    }

    onReadyChanged: Qt.callLater(root.keepFocus)

    ClientRead {
        id: read
        client: root.client
        name: "library.songs"
        parameters: ({ sort: "title", order: "asc" })
        // After an error the core reads again what is there, and the end may still be near.
        onProgressChanged: if (!read.loadingMore && read.moreError.length === 0) page.list.askForMore()
    }

    MusicPage {
        id: page
        anchors.fill: parent
        visible: root.ready
        title: "Songs"
        reads: [read]
        list.items: read.rows
        list.playingId: root.playingId
        list.onEndNear: read.more()
        list.onItemActivated: index => root.playRequested({ kind: "songs", songs: read.rows, sourceId: "songs", name: "Songs", index: index })
    }

    ReadState {
        id: stateView
        objectName: "songsState"
        anchors.fill: parent
        read: read
        isEmpty: read.empty
        emptyHeading: "There are no songs yet"
        emptyMessage: "Music that is added to the library stands here."
    }
}
