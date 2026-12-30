import QtQuick
import Baander.Components
import Baander.Desktop.Components

/** The start page of the audiobooks: what the member can go on with, the newest books, and some series and authors. */
StartPage {
    id: root
    objectName: "audiobooksHomeScreen"
    /** The names of the client core for the member who listens. */
    property var client: null

    readonly property var reads: [begun, newest, series, authors]
    readonly property bool waiting: root.reads.some(read => read.loading)
    /** Each part has been answered once. Rows that come one after another would push the focused tile away. */
    property bool settled: false

    /** A book or an episode has begun to play. */
    signal playingRequested()
    signal bookOpened(string publicId)
    signal seriesOpened(string name)
    signal authorOpened(string name)

    function refresh() {
        const failed = root.reads.filter(read => read.errorMessage.length > 0);
        if (starts.refusal.length > 0) starts.retry();
        else for (const read of failed.length > 0 ? failed : root.reads) read.retry();
    }

    onWaitingChanged: if (!root.waiting) root.settled = true

    title: "Audiobooks"
    ways: [{ id: "books", label: "All audiobooks" }, { id: "authors", label: "Authors" }, { id: "series", label: "Series" }]
    loading: !root.settled
    errorMessage: starts.refusal || root.reads.map(read => read.errorMessage).find(message => message.length > 0) || ""
    emptyHeading: "There are no audiobooks yet"
    emptyMessage: "They appear here after a library scan."
    rows: !root.settled ? [] : [
        { id: "begun", title: "Continue listening", shape: "square", items: begun.rows.map(book => ListeningTiles.book(book)) },
        { id: "newest", title: "Recently added", shape: "square", items: newest.rows.map(book => ListeningTiles.book(book)) },
        { id: "series", title: "Series", shape: "square", items: series.rows.map(ListeningTiles.group) },
        { id: "authors", title: "Authors", shape: "square", items: authors.rows.map(ListeningTiles.group) }
    ].filter(row => row.items.length > 0)

    onActivated: function(rowId, index, item) {
        if (rowId === "begun") starts.start(item.source.publicId);
        else if (rowId === "newest") root.bookOpened(item.source.publicId);
        else if (rowId === "series") root.seriesOpened(item.source.name);
        else root.authorOpened(item.source.name);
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
        name: "audiobooks.continueListening"
        parameters: ({ limit: 20 })
    }

    ClientRead {
        id: newest
        client: root.client
        name: "audiobooks.books"
        parameters: ({ sort: "added_desc", limit: 20 })
    }

    ClientRead {
        id: series
        client: root.client
        name: "audiobooks.series"
        parameters: ({ limit: 20 })
    }

    ClientRead {
        id: authors
        client: root.client
        name: "audiobooks.authors"
        parameters: ({ limit: 20 })
    }
}
