import QtQuick
import Baander.Theme
import Baander.Components
import "musicTiles.js" as Tiles

/** All albums, artists or playlists, or the albums of a genre. */
FocusScope {
    id: root
    objectName: "catalogGridScreen"
    /** The client core's names for the member who listens. */
    property var client: null
    /** `albums`, `artists` or `playlists`. */
    property string kind: "albums"
    /** The slug of the genre whose albums these are, or nothing. */
    property string genre: ""
    property string genreName: ""

    readonly property string title: root.genreName || ({ albums: "Albums", artists: "Artists", playlists: "Playlists" })[root.kind] || ""
    readonly property bool ready: !stateView.isNeeded
    readonly property alias grid: grid
    readonly property alias stateView: stateView
    readonly property alias rest: rest

    signal itemActivated(string kind, string publicId, var item)

    function focusInitial() {
        if (root.ready) grid.focusInitial();
        else stateView.focusInitial();
    }

    /** The page is there, or a part of it that had the focus has gone. An item that is hidden still has it. */
    function keepFocus() {
        const isInPlace = root.ready && (grid.activeFocus || rest.visible && rest.activeFocus);
        if (root.visible && root.activeFocus && !isInPlace) root.focusInitial();
    }

    onReadyChanged: Qt.callLater(root.keepFocus)

    WholeRead {
        id: read
        client: root.client
        name: "library." + root.kind
        parameters: root.kind === "playlists" ? {}
            : Object.assign({ sort: root.kind === "artists" ? "name" : "title", order: "asc" }, root.genre.length > 0 ? { genre: root.genre } : {})
    }

    MediaGrid {
        id: grid
        objectName: "catalogGrid"
        width: root.width
        height: root.height - rest.height
        below: rest.visible ? 0 : Theme.safeArea.vertical
        visible: root.ready
        title: root.title
        tileKind: "square"
        model: read.rows.map(root.kind === "artists" ? Tiles.artist : root.kind === "playlists" ? Tiles.playlist : Tiles.album)
        onActivated: (index, item) => root.itemActivated(item.kind, item.publicId, item)
    }

    ReadOn {
        id: rest
        anchors.bottom: parent.bottom
        width: root.width
        reads: root.ready ? [read] : []
        onGone: Qt.callLater(root.keepFocus)
    }

    ReadState {
        id: stateView
        objectName: "catalogGridState"
        anchors.fill: parent
        read: read
        isEmpty: read.empty
        tileKind: "square"
        emptyHeading: root.genre.length > 0 ? "There is nothing in this genre"
            : root.kind === "playlists" ? "You have no playlists yet" : "There are no " + root.kind + " yet"
        emptyMessage: root.kind === "playlists" ? "Playlists that you make on another device, or that somebody shares with you, stand here."
            : "Music that is added to the library stands here."
    }

    Keys.onPressed: function(event) {
        event.accepted = event.key === Qt.Key_Down && rest.visible && grid.activeFocus || event.key === Qt.Key_Up && rest.activeFocus;
        if (!event.accepted) return;
        if (rest.activeFocus) grid.focusInitial();
        else rest.focusInitial();
    }
}
