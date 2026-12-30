import QtQuick
import Baander.Theme
import Baander.Components
import Baander.Desktop.Components

/**
 * What a search finds of one kind: a row of tiles or, in its place, why the kind could not be searched. It reads by itself,
 * so that no kind waits for another, and stays as it was until there is an answer for other words.
 */
FocusScope {
    id: root
    /** The names of the client core for the member who searches. */
    property var client: null
    /** A row of the client core's `search.kinds`. */
    property var kind: ({})
    /** What is looked for, or nothing. */
    property string words: ""
    /** The station that the player has. */
    property string playingId: ""
    /** The page says itself that nothing could be searched. */
    property bool silent: false

    readonly property alias loading: read.loading
    /** Why it could not be searched. The client core forgets that at each new attempt, and this stays until its end. */
    property string problem: ""
    /** Somebody has asked for another attempt, which goes on. */
    property bool triesAgain: false
    readonly property string statusText: root.triesAgain ? "Searching…" : root.problem

    readonly property bool showsProblem: root.problem.length > 0 && !root.silent
    readonly property bool shows: tiles.count > 0 || root.showsProblem
    /** What is shown has the focus. An item that is hidden keeps it. */
    readonly property bool isInPlace: root.showsProblem ? line.activeFocus : tiles.count > 0 && tiles.activeFocus

    readonly property alias tiles: tiles
    readonly property alias line: line

    /** See ListeningTiles. The client core makes the tiles of all others. */
    readonly property var tileOf: ({
        show: ListeningTiles.show, episode: ListeningTiles.episode, book: book => ListeningTiles.book(book), author: ListeningTiles.group,
        bookSeries: ListeningTiles.group, station: ListeningTiles.station
    })[root.kind.kind] ?? (tile => tile)

    /** An item as the client core has it. */
    signal activated(var item)

    function focusInitial() {
        if (root.showsProblem) line.focusInitial();
        else tiles.focusInitial();
    }

    function retry() {
        root.triesAgain = true;
        read.retry();
    }

    function settle() {
        if (read.loading) return;
        root.problem = read.errorMessage;
        root.triesAgain = false;
    }

    implicitHeight: root.showsProblem ? failure.height : tiles.height
    height: implicitHeight
    onWordsChanged: tiles.toStart()

    ClientRead {
        id: read
        client: root.client
        name: root.words.length > 0 ? "search.found" : ""
        parameters: ({ kind: root.kind.id, q: root.words })
        onRowsChanged: {
            tiles.listId = root.words;
            tiles.model = read.rows.map(row => root.tileOf(row));
        }
        onLoadingChanged: root.settle()
        // It forgets an error before it says that it loads.
        onErrorMessageChanged: Qt.callLater(root.settle)
    }

    MediaRow {
        id: tiles
        width: root.width
        title: root.kind.title || ""
        tileKind: root.kind.shape || "square"
        playingId: root.playingId
        onActivated: (index, item) => root.activated(item.source ?? item)
    }

    Column {
        id: failure
        width: root.width
        visible: root.showsProblem
        bottomPadding: Theme.space.md

        TypeText {
            x: Theme.space.md
            width: failure.width - 2 * x
            bottomPadding: Theme.space.sm
            text: root.kind.title || ""
            typeRole: Theme.text.title
        }

        RetryLine {
            id: line
            objectName: "searchFailure"
            width: failure.width
            text: root.statusText
            onRetryRequested: root.retry()
        }
    }
}
