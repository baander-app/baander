import QtQuick
import Baander.Theme
import Baander.Components
import Baander.Desktop.Components

/** All books, authors, series or shows, or the books of one author or series, as tiles with the letters beside them. */
FocusScope {
    id: root
    objectName: "spokenGridScreen"
    /** The names of the client core for the member who listens. */
    property var client: null
    property string title: ""
    /** The list by its name in the client core. */
    property string name: ""
    property var parameters: ({})
    /** What a tile shows of a row, one of the functions of ListeningTiles. */
    property var tileOf: null
    /** The tiles stand in the order of their names, so that letters lead to them. */
    property bool lettered: true
    property string emptyHeading: ""
    property string emptyMessage: ""

    readonly property var tiles: read.rows.map(row => root.tileOf(row))
    readonly property bool ready: root.tiles.length > 0

    readonly property alias grid: grid
    readonly property alias stateView: stateView
    readonly property alias rest: rest

    signal activated(var source)

    function focusInitial() {
        if (root.ready) grid.focusInitial();
        else stateView.focusInitial();
    }

    function saveState() { return root.ready ? grid.saveState() : null; }
    function restoreState(state) { if (state && root.ready) grid.restoreState(state); }

    /** What was below the tiles has gone, with the focus. */
    function keepFocus() {
        if (root.visible && root.activeFocus && root.ready && !grid.activeFocus) grid.focusInitial();
    }

    onReadyChanged: if (root.visible) Qt.callLater(root.focusInitial)

    ClientRead {
        id: read
        client: root.client
        name: root.name
        parameters: Object.assign({ limit: 100 }, root.parameters)
        // The letters lead anywhere in the list, so all of it is read.
        onProgressChanged: if (!read.complete && !read.loadingMore && read.moreError.length === 0) read.more()
    }

    Timer {
        interval: 5000
        repeat: true
        running: root.visible && read.moreError.length > 0
        onTriggered: read.more()
    }

    MediaGrid {
        id: grid
        objectName: "spokenGrid"
        width: root.width
        height: root.height - rest.height
        below: rest.visible ? 0 : Theme.safeArea.vertical
        visible: root.ready
        title: root.title
        lettered: root.lettered
        model: root.tiles
        tileKind: "square"
        onActivated: (index, item) => root.activated(item.source)
    }

    ReadOn {
        id: rest
        anchors.bottom: parent.bottom
        width: root.width
        reads: root.ready ? [read] : []
        onGone: Qt.callLater(root.keepFocus)
    }

    ListState {
        id: stateView
        objectName: "spokenGridState"
        anchors.fill: parent
        visible: !root.ready
        state: read.errorMessage.length > 0 ? "rowError" : read.loading ? "loading" : "emptyHome"
        heading: read.errorMessage.length > 0 ? "" : root.emptyHeading
        message: read.errorMessage || root.emptyMessage
        tileKind: "square"
        onStateChanged: if (activeFocus) Qt.callLater(root.focusInitial)
        onRetryRequested: read.retry()
    }

    Keys.onPressed: function(event) {
        event.accepted = event.key === Qt.Key_Down && rest.visible && grid.activeFocus || event.key === Qt.Key_Up && rest.activeFocus;
        if (!event.accepted) return;
        if (rest.activeFocus) grid.focusInitial();
        else rest.focusInitial();
    }
}
