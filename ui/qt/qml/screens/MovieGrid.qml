import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    property string title: "Movies"
    property var movies: []
    property bool loading: false
    property bool serverUnreachable: false
    property string errorMessage: ""

    readonly property bool hasMovies: movies !== null && movies !== undefined && movies.length > 0
    readonly property bool showsState: loading || serverUnreachable || !hasMovies
    readonly property string stateName: loading ? "loading"
        : serverUnreachable ? "serverUnreachable" : "noResults"
    readonly property var gridModel: buildModel(movies)

    property alias grid: grid
    property alias stateView: stateView
    property alias letterStrip: grid.letterStrip

    signal movieActivated(int index, var movie)
    signal refreshRequested()

    function buildModel(source) {
        const out = [];
        if (!source) return out;
        for (let i = 0; i < source.length; i++) {
            const movie = source[i];
            if (!movie) continue;
            const parts = [];
            if (movie.year !== null && movie.year !== undefined) parts.push(String(movie.year));
            if (movie.genres && movie.genres.length > 0) {
                const names = [];
                for (let g = 0; g < movie.genres.length; g++) {
                    if (movie.genres[g] && movie.genres[g].name) names.push(movie.genres[g].name);
                }
                if (names.length > 0) parts.push(names.join(", "));
            }
            out.push({
                title: movie.title || "",
                subtitle: parts.join(" · "),
                publicId: movie.publicId || "",
                source: movie
            });
        }
        return out;
    }

    function isDescendant(item, ancestor) {
        if (!item || !ancestor) return false;
        let node = item;
        while (node) {
            if (node === ancestor) return true;
            node = node.parent;
        }
        return false;
    }

    onShowsStateChanged: {
        if (!root.visible) return;
        Qt.callLater(function() {
            if (root.visible) root.focusInitial();
        });
    }

    function focusInitial() {
        if (root.showsState) {
            root.stateView.focusInitial();
            if (!root.isDescendant(root.Window.activeFocusItem, root.stateView)) {
                root.stateView.forceActiveFocus();
            }
        } else {
            root.grid.focusInitial();
        }
    }

    function saveState() {
        if (root.showsState) return { showsState: true };
        return root.grid.saveState();
    }

    function restoreState(state) {
        if (!state || root.showsState) return;
        root.grid.restoreState(state);
    }

    ListState {
        id: stateView
        objectName: "gridState"
        anchors.fill: parent
        visible: root.showsState
        state: root.stateName
        heading: root.stateName === "noResults" ? "No movies in your library" : ""
        message: root.stateName === "noResults" ? "Movies will appear here after a library scan." : ""
        autoRetry: root.serverUnreachable
        onRetryRequested: root.refreshRequested()
    }

    MediaGrid {
        id: grid
        objectName: "movieGrid"
        anchors.fill: parent
        visible: !root.showsState
        title: root.title
        tileKind: "poster"
        model: root.gridModel
        onActivated: function(index, item) {
            root.movieActivated(index, item && item.source ? item.source : item);
        }
    }
}
