import QtQuick
import Baander.Components
import Baander.Desktop.Components

/** The start page of the podcasts: what the member can go on with, the newest episodes of all shows, and the shows. */
StartPage {
    id: root
    objectName: "podcastsHomeScreen"
    /** The names of the client core for the member who listens. */
    property var client: null

    readonly property var reads: [begun, newest, shows]
    readonly property bool waiting: root.reads.some(read => read.loading)
    /** Each part has been answered once. Rows that come one after another would push the focused tile away. */
    property bool settled: false

    /** A book or an episode has begun to play. */
    signal playingRequested()
    signal showOpened(string publicId)

    function refresh() {
        const failed = root.reads.filter(read => read.errorMessage.length > 0);
        if (starts.refusal.length > 0) starts.retry();
        else for (const read of failed.length > 0 ? failed : root.reads) read.retry();
    }

    onWaitingChanged: if (!root.waiting) root.settled = true

    title: "Podcasts"
    ways: [{ id: "shows", label: "All shows" }]
    loading: !root.settled
    errorMessage: starts.refusal || root.reads.map(read => read.errorMessage).find(message => message.length > 0) || ""
    emptyHeading: "There are no podcasts yet"
    emptyMessage: "Bånder does not subscribe to podcasts itself. Episodes appear here when somebody puts them into the folder of a podcast library, by hand or with a download program, and the library is scanned."
    rows: !root.settled ? [] : [
        { id: "begun", title: "Continue listening", shape: "square", items: begun.rows.map(ListeningTiles.episode) },
        { id: "newest", title: "Newest episodes", shape: "square", items: newest.rows.map(ListeningTiles.episode) },
        { id: "shows", title: "Shows", shape: "square", items: shows.rows.map(ListeningTiles.show) }
    ].filter(row => row.items.length > 0)

    onActivated: function(rowId, index, item) {
        if (rowId === "shows") root.showOpened(item.source.publicId);
        else starts.start(item.source.publicId);
    }
    onRefreshRequested: root.refresh()

    SpokenStart {
        id: starts
        client: root.client
        onStarted: if (root.visible) root.playingRequested()
    }

    ClientRead {
        id: begun
        client: root.client
        name: "podcasts.continueListening"
        parameters: ({ limit: 20 })
    }

    ClientRead {
        id: newest
        client: root.client
        name: "podcasts.episodes"
        parameters: ({ limit: 20 })
    }

    ClientRead {
        id: shows
        client: root.client
        name: "podcasts.shows"
        parameters: ({ sort: "latest_desc", limit: 20 })
    }
}
