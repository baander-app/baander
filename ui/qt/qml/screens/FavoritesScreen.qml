import QtQuick
import Baander.Desktop.Components
import "musicTiles.js" as Tiles

/** The member's favorite albums and artists in a row each, and the favorite songs below them. */
FocusScope {
    id: root
    objectName: "favoritesScreen"
    /** The client core's names for the member who listens. */
    property var client: null
    /** The song that the player has. */
    property string playingId: ""

    readonly property bool ready: !stateView.isNeeded
    readonly property alias page: page
    readonly property alias stateView: stateView

    signal playRequested(var wanted)
    signal itemActivated(string kind, string publicId, var item)

    function focusInitial() {
        if (!root.ready || !page.focusInitial()) stateView.focusInitial();
    }

    /** The page is there, or has gone. */
    function keepFocus() {
        if (root.visible && root.activeFocus) root.focusInitial();
    }

    onReadyChanged: Qt.callLater(root.keepFocus)

    WholeRead { id: albums; client: root.client; name: "favorites.albums" }
    WholeRead { id: artists; client: root.client; name: "favorites.artists" }
    ClientRead {
        id: songs
        client: root.client
        name: "favorites.songs"
        // After an error the core reads again what is there, and the end may still be near.
        onProgressChanged: if (!songs.loadingMore && songs.moreError.length === 0) page.list.askForMore()
    }

    MusicPage {
        id: page
        anchors.fill: parent
        visible: root.ready
        title: "Favorites"
        rows: [
            { id: "albums", title: "Albums", items: albums.rows.map(Tiles.album) },
            { id: "artists", title: "Artists", items: artists.rows.map(Tiles.artist) }
        ].filter(row => row.items.length > 0)
        listTitle: page.rows.length > 0 ? "Songs" : ""
        reads: [albums, artists, songs]
        list.items: songs.rows
        list.playingId: root.playingId
        list.onEndNear: songs.more()
        list.onItemActivated: index => root.playRequested({ kind: "songs", songs: songs.rows, sourceId: "favorites", name: "Favorite songs", index: index })
        onTileActivated: (kind, publicId) => root.itemActivated(kind, publicId, null)
    }

    ReadState {
        id: stateView
        objectName: "favoritesState"
        anchors.fill: parent
        // All three are there before the page shows, so that nothing comes above what has the focus.
        read: [albums, artists].find(one => one.loading || one.errorMessage.length > 0) ?? songs
        isEmpty: albums.empty && artists.empty && songs.empty
        emptyHeading: "You have no favorites yet"
        emptyMessage: "Songs, albums and artists that you add to your favorites on another device stand here."
    }
}
