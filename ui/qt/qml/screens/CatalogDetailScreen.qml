import QtQuick
import Baander.Theme
import Baander.Components

FocusScope {
    id: root
    objectName: "catalogDetailScreen"
    property var detailModel: null
    property string kind: ""
    property string publicId: ""
    property int trackIndex: -1

    readonly property string modelKind: detailModel && detailModel.kind ? detailModel.kind : kind
    readonly property string modelPublicId: detailModel && detailModel.publicId ? detailModel.publicId : publicId
    readonly property string state: detailModel && detailModel.state ? detailModel.state : "loading"
    readonly property string errorMessage: detailModel && detailModel.errorMessage ? detailModel.errorMessage : ""
    readonly property string title: detailModel && detailModel.title ? detailModel.title : ""
    readonly property string subtitle: detailModel && detailModel.subtitle ? detailModel.subtitle : ""
    readonly property string description: detailModel && detailModel.description ? detailModel.description : ""
    readonly property var tracks: detailModel && detailModel.tracks ? detailModel.tracks : []
    readonly property var albums: detailModel && detailModel.albums ? detailModel.albums : []
    readonly property bool ready: state === "ready"

    property alias header: header
    property alias stateView: stateView
    property alias albumsRow: albumsRow
    property alias tracksFlickable: tracksFlickable
    property alias tracksColumn: tracksColumn
    property alias trackRepeater: trackRepeater

    signal backRequested()
    signal nowPlayingRequested()
    signal itemActivated(string kind, string publicId, var item)

    function isDescendant(item, ancestor) {
        let node = item;
        while (node) {
            if (node === ancestor) return true;
            node = node.parent;
        }
        return false;
    }

    function requestLoad() {
        if (!detailModel || typeof detailModel.load !== "function") return;
        const requestedKind = kind.length > 0 ? kind : modelKind;
        const requestedId = publicId.length > 0 ? publicId : modelPublicId;
        if (requestedKind.length === 0 || requestedId.length === 0) return;
        if (detailModel.kind !== requestedKind || detailModel.publicId !== requestedId) {
            detailModel.load(requestedKind, requestedId);
        } else if (detailModel.state === "loading" && (!tracks || (tracks.length === 0 && (!albums || albums.length === 0)))) {
            detailModel.load(requestedKind, requestedId);
        }
    }

    function play() {
        if (!root.ready || !root.detailModel) return;
        if (typeof root.detailModel.play === "function" && root.detailModel.play()) {
            root.nowPlayingRequested();
        }
    }

    function playFrom(index) {
        if (!root.ready || !root.detailModel) return;
        if (typeof root.detailModel.playFrom === "function") {
            if (root.detailModel.playFrom(index)) root.nowPlayingRequested();
        } else if (typeof root.detailModel.play === "function" && root.detailModel.play()) {
            root.nowPlayingRequested();
        }
    }

    function focusTrack(index) {
        if (trackRepeater.count === 0) return;
        const clamped = Math.max(0, Math.min(trackRepeater.count - 1, index));
        root.trackIndex = clamped;
        const item = trackRepeater.itemAt(clamped);
        if (item) {
            item.forceActiveFocus();
            ensureTrackVisible(clamped);
        }
    }

    function focusAlbums(index) {
        if (!albumsRow.visible) return;
        albumsRow.focusItem(index >= 0 ? index : albumsRow.currentIndex);
    }

    function ensureTrackVisible(index) {
        const item = trackRepeater.itemAt(index);
        if (!item) return;
        const top = item.y;
        const bottom = top + item.height;
        let y = tracksFlickable.contentY;
        const margin = Theme.space.md;
        if (top - margin < y) y = Math.max(0, top - margin);
        else if (bottom + margin > y + tracksFlickable.height) y = bottom + margin - tracksFlickable.height;
        const maxY = Math.max(0, tracksFlickable.contentHeight - tracksFlickable.height);
        tracksFlickable.contentY = Math.max(0, Math.min(maxY, y));
    }

    function focusInitial() {
        if (ready) header.focusInitial();
        else stateView.focusInitial();
    }

    function saveState() {
        return { trackIndex: root.trackIndex, contentY: tracksFlickable.contentY };
    }

    function restoreState(state) {
        if (!state) return;
        if (!root.ready) {
            stateView.focusInitial();
            return;
        }
        const maxY = Math.max(0, tracksFlickable.contentHeight - tracksFlickable.height);
        tracksFlickable.contentY = Math.max(0, Math.min(maxY, state.contentY || 0));
        if (state.trackIndex >= 0 && state.trackIndex < trackRepeater.count) {
            focusTrack(state.trackIndex);
        } else {
            header.focusInitial();
        }
    }

    Component.onCompleted: requestLoad()
    onKindChanged: requestLoad()
    onPublicIdChanged: requestLoad()
    onReadyChanged: {
        if (!root.visible) return;
        if (root.ready) {
            Qt.callLater(function() {
                if (!root.visible || !root.ready) return;
                const active = root.Window.activeFocusItem;
                if (!active || active === root || isDescendant(active, stateView)
                        || !isDescendant(active, root)) header.focusInitial();
            });
        } else {
            stateView.focusInitial();
        }
    }

    Rectangle {
        anchors.fill: parent
        color: Theme.color.background
    }

    Column {
        id: topColumn
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        spacing: Theme.space.sm

        DetailHeader {
            id: header
            objectName: "detailHeader"
            width: topColumn.width
            visible: root.ready
            title: root.title
            subtitle: root.subtitle
            primaryActionText: "Play"
            showSecondaryAction: false
            showBack: true
            onBackRequested: root.backRequested()
            onPrimaryActionTriggered: root.play()
        }

        TypeText {
            width: topColumn.width
            visible: root.ready && root.description.length > 0
            text: root.description
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }
    }

    MediaRow {
        id: albumsRow
        objectName: "detailAlbumsRow"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: topColumn.bottom
        anchors.topMargin: Theme.space.md
        visible: root.ready && root.albums.length > 0
        title: "Albums"
        model: root.albums
        tileKind: "square"
        onActivated: function(index, item) {
            root.itemActivated(item && item.kind ? item.kind : "album",
                               item && item.publicId ? item.publicId : "", item);
        }
    }

    Flickable {
        id: tracksFlickable
        objectName: "detailTracksFlickable"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: albumsRow.visible ? albumsRow.bottom : topColumn.bottom
        anchors.topMargin: albumsRow.visible || topColumn.visible ? Theme.space.md : 0
        anchors.bottom: parent.bottom
        visible: root.ready
        clip: true
        interactive: false
        contentWidth: width
        contentHeight: tracksColumn.height + 2 * Theme.space.md

        Column {
            id: tracksColumn
            x: 0
            y: Theme.space.md
            width: tracksFlickable.width
            spacing: Theme.space.xs

            Repeater {
                id: trackRepeater
                model: root.tracks

                delegate: Focusable {
                    id: trackItem
                    objectName: "detailTrack-" + index
                    width: tracksColumn.width
                    height: Theme.row.listHeight
                    radius: Theme.radius.md

                    onActivated: root.playFrom(trackItem.trackIndex)
                    onActiveFocusChanged: {
                        if (activeFocus) root.trackIndex = trackItem.trackIndex;
                    }

                    readonly property int trackIndex: index

                    Rectangle {
                        anchors.fill: parent
                        radius: Theme.radius.md
                        color: Theme.color.secondary
                    }

                    Row {
                        anchors.fill: parent
                        anchors.leftMargin: Theme.space.md
                        anchors.rightMargin: Theme.space.md
                        spacing: Theme.space.md

                        TypeText {
                            width: Theme.space.xl
                            height: parent.height
                            text: String(trackItem.trackIndex + 1)
                            typeRole: Theme.text.monoSm
                            color: Theme.color.mutedForeground
                            verticalAlignment: Text.AlignVCenter
                        }

                        Column {
                            width: parent.width - Theme.space.xl - Theme.space.md
                            anchors.verticalCenter: parent.verticalCenter
                            spacing: 0

                            TypeText {
                                width: parent.width
                                text: modelData && modelData.title ? modelData.title : ""
                                typeRole: Theme.text.body
                                color: Theme.color.foreground
                                elide: Text.ElideRight
                            }

                            TypeText {
                                width: parent.width
                                visible: text.length > 0
                                text: modelData && modelData.subtitle ? modelData.subtitle : ""
                                typeRole: Theme.text.bodySm
                                color: Theme.color.mutedForeground
                                elide: Text.ElideRight
                            }
                        }
                    }
                }
            }
        }
    }

    ListState {
        id: stateView
        objectName: "detailState"
        anchors.fill: parent
        visible: !root.ready
        state: root.state === "serverUnreachable" ? "serverUnreachable"
            : (root.state === "loading" ? "loading" : "rowError")
        message: (root.state === "serverUnreachable" || root.state === "rowError")
            && root.errorMessage.length > 0 ? root.errorMessage : ""
        onRetryRequested: {
            if (!root.detailModel) return;
            if (typeof root.detailModel.reload === "function") root.detailModel.reload();
            else if (typeof root.detailModel.load === "function") root.detailModel.load(root.kind || root.modelKind,
                                                                                      root.publicId || root.modelPublicId);
        }
    }

    Keys.onPressed: function(event) {
        const key = event.key;
        if (key === Qt.Key_Escape || key === Qt.Key_Back) return;
        if (!root.ready) return;
        const active = root.Window.activeFocusItem;
        if (root.isDescendant(active, header)) {
            if (key === Qt.Key_Left || key === Qt.Key_Right) {
                if (header.backButton.visible && header.primaryButton.visible) {
                    if (key === Qt.Key_Left && header.primaryButton.activeFocus) header.backButton.forceActiveFocus();
                    else if (key === Qt.Key_Right && header.backButton.activeFocus) header.primaryButton.forceActiveFocus();
                }
                event.accepted = true;
            } else if (key === Qt.Key_Down) {
                if (albumsRow.visible) focusAlbums(0);
                else if (trackRepeater.count > 0) focusTrack(0);
                event.accepted = true;
            } else if (key === Qt.Key_Up) {
                event.accepted = true;
            }
        } else if (albumsRow.visible && root.isDescendant(active, albumsRow)) {
            if (key === Qt.Key_Up) {
                header.focusInitial();
                event.accepted = true;
            } else if (key === Qt.Key_Down) {
                if (trackRepeater.count > 0) focusTrack(0);
                event.accepted = true;
            }
        } else if (root.isDescendant(active, tracksFlickable)) {
            if (key === Qt.Key_Up) {
                if (root.trackIndex <= 0) {
                    if (albumsRow.visible) focusAlbums(albumsRow.currentIndex);
                    else header.focusInitial();
                } else {
                    focusTrack(root.trackIndex - 1);
                }
                event.accepted = true;
            } else if (key === Qt.Key_Down) {
                if (root.trackIndex + 1 < trackRepeater.count) focusTrack(root.trackIndex + 1);
                event.accepted = true;
            } else if (key === Qt.Key_Left || key === Qt.Key_Right) {
                event.accepted = true;
            }
        }
    }
}
