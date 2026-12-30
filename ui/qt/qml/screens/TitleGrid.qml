import QtQuick
import Baander.Theme
import Baander.Components
import "titles.js" as Titles

/** Movies or series as posters in rows, with the letters they begin with. */
FocusScope {
    id: root
    property string title: ""
    /** The core's movies or series. */
    property var titles: []
    property bool loading: false
    property bool serverUnreachable: false
    property string errorMessage: ""
    property string emptyHeading: ""
    /** Without one, ListState says whom to ask. */
    property string emptyMessage: ""

    readonly property bool showsState: root.titles.length === 0
    readonly property string stateName: root.loading ? "loading" : root.serverUnreachable ? "serverUnreachable"
        : root.errorMessage.length > 0 ? "rowError" : "emptyHome"

    readonly property alias grid: grid
    readonly property alias stateView: stateView
    readonly property alias letterStrip: grid.letterStrip

    signal activated(var item)
    signal refreshRequested()

    function focusInitial() {
        if (root.showsState) stateView.focusInitial();
        else grid.focusInitial();
    }

    function saveState() {
        return root.showsState ? null : grid.saveState();
    }

    function restoreState(state) {
        if (root.showsState || !state) root.focusInitial();
        else grid.restoreState(state);
    }

    /** What had the focus is gone when the titles come, or when there are none left. */
    onStateNameChanged: Qt.callLater(root.keepFocus)
    onShowsStateChanged: Qt.callLater(root.keepFocus)

    function keepFocus() {
        if (root.visible && root.activeFocus && (root.showsState || !grid.activeFocus)) root.focusInitial();
    }

    TypeText {
        id: heading
        x: Theme.space.md
        width: root.width - 2 * Theme.space.md
        visible: root.showsState
        text: root.title
        typeRole: Theme.text.titleLg
    }

    ListState {
        id: stateView
        objectName: "gridState"
        y: heading.height
        width: root.width
        height: root.height - y
        visible: root.showsState
        state: root.stateName
        heading: root.stateName === "emptyHome" ? root.emptyHeading : ""
        message: root.stateName === "emptyHome" ? root.emptyMessage : root.stateName === "rowError" ? root.errorMessage : ""
        tileKind: "poster"
        onRetryRequested: root.refreshRequested()
    }

    MediaGrid {
        id: grid
        objectName: "titleGrid"
        anchors.fill: parent
        visible: !root.showsState
        title: root.title
        tileKind: "poster"
        model: Array.from(root.titles).map(Titles.tileOf)
        onActivated: function(index, item) { root.activated(item.source); }
    }
}
