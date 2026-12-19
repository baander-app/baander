import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    property string title: "TV"
    property var series: []
    property bool loading: false
    property bool serverUnreachable: false
    property string errorMessage: ""

    readonly property bool hasSeries: series !== null && series !== undefined && series.length > 0
    readonly property bool showsState: loading || serverUnreachable || !hasSeries
    readonly property string stateName: loading ? "loading"
        : serverUnreachable ? "serverUnreachable" : "noResults"
    readonly property var gridModel: buildModel(series)

    property alias grid: grid
    property alias stateView: stateView
    property alias letterStrip: grid.letterStrip

    signal seriesActivated(int index, var item)
    signal refreshRequested()

    function buildModel(source) {
        const out = [];
        if (!source) return out;
        for (let i = 0; i < source.length; i++) {
            const show = source[i];
            if (!show) continue;
            let detail = "";
            const seasons = show.seasons || [];
            let counted = 0;
            for (let s = 0; s < seasons.length; s++) {
                if (seasons[s] && seasons[s].number > 0) counted += 1;
            }
            if (counted === 1) detail = "1 season";
            else if (counted > 1) detail = counted + " seasons";
            else if (show.unseasonedCount > 0) detail = "Specials";
            out.push({
                title: show.name || "",
                subtitle: detail,
                publicId: show.publicId || "",
                source: show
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
        heading: root.stateName === "noResults" ? "No TV shows in your library" : ""
        message: root.stateName === "noResults" ? "Series will appear here after a library scan." : ""
        autoRetry: root.serverUnreachable
        onRetryRequested: root.refreshRequested()
    }

    MediaGrid {
        id: grid
        objectName: "seriesGrid"
        anchors.fill: parent
        visible: !root.showsState
        title: root.title
        tileKind: "poster"
        model: root.gridModel
        onActivated: function(index, item) {
            root.seriesActivated(index, item && item.source ? item.source : item);
        }
    }
}
