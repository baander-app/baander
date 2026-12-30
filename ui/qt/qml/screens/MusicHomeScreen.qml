import QtQuick
import Baander.Components
import Baander.Desktop.Components
import "musicTiles.js" as Tiles

/** The start page of the music: what was played and added last, the member's playlists and favorites, and the ways to all of it. */
FocusScope {
    id: root
    objectName: "musicHomeScreen"
    /** The client core's names for the member who listens. */
    property var client: null

    readonly property var shelves: [
        { read: recentlyPlayed, id: "recentlyPlayed", title: "Recently played", tiles: Tiles.playedOnce(recentlyPlayed.rows) },
        { read: recentlyAdded, id: "recentlyAdded", title: "Recently added", tiles: recentlyAdded.rows.map(Tiles.album) },
        { read: playlists, id: "playlists", title: "Playlists", tiles: playlists.rows.map(Tiles.playlist) },
        { read: notPlayed, id: "notPlayed", title: "Not played in a while", tiles: notPlayed.rows.map(Tiles.played) },
        { read: favorites, id: "favorites", title: "Favorites", tiles: favorites.rows.map(Tiles.album) }
    ]
    readonly property var failed: root.shelves.filter(shelf => shelf.read.errorMessage.length > 0)
    readonly property alias page: page

    signal wayOpened(string id)
    signal itemActivated(string kind, string publicId, var item)

    function focusInitial() { page.focusInitial(); }
    function saveState() { return page.saveState(); }
    function restoreState(state) { page.restoreState(state); }

    ClientRead { id: recentlyPlayed; client: root.client; name: "activity.recent"; parameters: ({ mediaType: "music", limit: 20 }) }
    ClientRead { id: recentlyAdded; client: root.client; name: "library.albums"; parameters: ({ sort: "added", order: "desc", limit: 20 }) }
    ClientRead { id: playlists; client: root.client; name: "library.playlists"; parameters: ({ limit: 20 }) }
    ClientRead { id: notPlayed; client: root.client; name: "activity.notPlayed" }
    ClientRead { id: favorites; client: root.client; name: "favorites.albums"; parameters: ({ limit: 20 }) }

    StartPage {
        id: page
        anchors.fill: parent
        title: "Music"
        ways: [
            { id: "albums", label: "Albums" }, { id: "artists", label: "Artists" }, { id: "songs", label: "Songs" },
            { id: "playlists", label: "Playlists" }, { id: "genres", label: "Genres" }, { id: "favorites", label: "Favorites" }
        ]
        rows: root.shelves.filter(shelf => shelf.tiles.length > 0)
            .map(shelf => ({ id: shelf.id, title: shelf.title, shape: "square", items: shelf.tiles }))
        loading: root.shelves.some(shelf => shelf.read.loading)
        errorMessage: root.failed.length > 0 ? root.failed[0].read.errorMessage : ""
        emptyHeading: "There is no music here yet"
        onWayOpened: id => root.wayOpened(id)
        onActivated: (rowId, index, item) => root.itemActivated(item.kind, item.publicId, item)
        // Without a failure somebody asks whether there is something now.
        onRefreshRequested: {
            for (const shelf of root.failed.length > 0 ? root.failed : root.shelves) shelf.read.retry();
        }
    }
}
