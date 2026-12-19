import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    objectName: "catalogGridScreen"
    property var gridModel: null
    property string kind: "albums"
    property string title: ""

    readonly property string modelKind: gridModel && gridModel.kind ? gridModel.kind : kind
    readonly property var items: gridModel && gridModel.items ? gridModel.items : []
    readonly property string state: gridModel && gridModel.state ? gridModel.state : "loading"
    readonly property string errorMessage: gridModel && gridModel.errorMessage ? gridModel.errorMessage : ""
    readonly property bool ready: state === "ready" && items.length > 0
    readonly property string resolvedTitle: {
        if (title.length > 0) return title;
        if (modelKind === "albums") return "Albums A–Z";
        if (modelKind === "artists") return "Artists A–Z";
        if (modelKind === "playlists") return "Playlists A–Z";
        return "A–Z";
    }
    readonly property string emptyHeading: {
        if (modelKind === "albums") return "No albums yet";
        if (modelKind === "artists") return "No artists yet";
        if (modelKind === "playlists") return "No playlists yet";
        return "Nothing here yet";
    }
    readonly property string emptyMessage: {
        if (modelKind === "albums") return "Albums in your library appear here.";
        if (modelKind === "artists") return "Artists in your library appear here.";
        if (modelKind === "playlists") return "Playlists you own or collaborate on appear here.";
        return "The library is empty.";
    }

    property alias mediaGrid: mediaGrid
    property alias stateView: stateView

    signal itemActivated(string kind, string publicId, var item)

    function singularKind() {
        if (modelKind === "albums") return "album";
        if (modelKind === "artists") return "artist";
        if (modelKind === "playlists") return "playlist";
        return modelKind;
    }

    function requestLoad() {
        if (!gridModel || typeof gridModel.load !== "function") return;
        if (gridModel.kind !== kind || (gridModel.state === "loading" && (gridModel.items ? gridModel.items.length : 0) === 0)) {
            gridModel.load(kind);
        }
    }

    function focusInitial() {
        if (ready) mediaGrid.focusInitial();
        else stateView.focusInitial();
    }

    function saveState() {
        return ready ? mediaGrid.saveState() : null;
    }

    function restoreState(state) {
        if (ready) mediaGrid.restoreState(state);
        else stateView.focusInitial();
    }

    onReadyChanged: {
        if (!root.visible) return;
        Qt.callLater(function() {
            if (root.visible && root.ready) root.focusInitial();
        });
    }

    Component.onCompleted: requestLoad()
    onKindChanged: requestLoad()

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    MediaGrid {
        id: mediaGrid
        objectName: "catalogGrid"
        anchors.fill: parent
        visible: root.ready
        title: root.resolvedTitle
        model: root.items
        tileKind: "square"
        onActivated: function(index, item) {
            const kind = item && item.kind ? item.kind : root.singularKind();
            const publicId = item && item.publicId ? item.publicId : "";
            root.itemActivated(kind, publicId, item);
        }
    }

    ListState {
        id: stateView
        objectName: "catalogGridState"
        anchors.fill: parent
        visible: !root.ready
        state: root.state === "ready" || root.state === "empty" ? "empty" : root.state
        heading: root.state === "ready" || root.state === "empty" ? root.emptyHeading : ""
        message: root.state === "ready" || root.state === "empty"
            ? root.emptyMessage
            : ((root.state === "serverUnreachable" || root.state === "rowError") && root.errorMessage.length > 0
                ? root.errorMessage : "")
        onRetryRequested: {
            if (!root.gridModel) return;
            if (typeof root.gridModel.reload === "function") root.gridModel.reload();
            else if (typeof root.gridModel.load === "function") root.gridModel.load(root.kind);
        }
    }
}
