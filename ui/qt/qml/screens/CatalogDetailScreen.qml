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
    readonly property var artworkUrls: detailModel && detailModel.artworkUrls ? detailModel.artworkUrls : []
    readonly property var tracks: detailModel && detailModel.tracks ? detailModel.tracks : []
    readonly property var albums: detailModel && detailModel.albums ? detailModel.albums : []
    readonly property bool ready: state === "ready"
    readonly property bool hasAlbums: root.ready && root.albums.length > 0
    /** The songs of an album all have the cover that its head shows. */
    readonly property bool tracksHaveCovers: modelKind === "playlist" || modelKind === "artist"
    /** On a low screen the albums need the place of the head while they have the focus. */
    readonly property bool albumsNeedHead: albumsRow.activeFocus && topColumn.height + Theme.space.md + albumsRow.height > root.height
    /** Where the focus goes once this page has its own item again. */
    property var placeToRestore: null

    property alias header: header
    property alias stateView: stateView
    property alias albumsRow: albumsRow
    readonly property alias trackList: trackList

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
        if (root.tracks.length === 0) return;
        root.trackIndex = Math.max(0, Math.min(root.tracks.length - 1, index));
        trackList.focusRow(root.trackIndex);
    }

    function focusAlbums(index) {
        if (!albumsRow.visible) return;
        albumsRow.focusItem(index >= 0 ? index : albumsRow.currentIndex);
    }

    function focusInitial() {
        if (ready) header.focusInitial();
        else stateView.focusInitial();
    }

    function saveState() {
        return {
            trackIndex: root.trackIndex,
            contentY: trackList.flickable.contentY,
            albums: albumsRow.activeFocus ? albumsRow.saveState() : null
        };
    }

    /** All of these pages share one model, which has another item after one of them was opened from this one. */
    function restoreState(state) {
        if (!state) return;
        root.requestLoad();
        if (!root.ready) {
            root.placeToRestore = state;
            stateView.focusInitial();
            return;
        }
        root.restorePlace(state);
    }

    function restorePlace(state) {
        root.placeToRestore = null;
        trackList.scrollTo(state.contentY ?? -Infinity);
        if (state.albums && root.hasAlbums) {
            albumsRow.restoreState(state.albums);
        } else if (state.trackIndex >= 0 && state.trackIndex < root.tracks.length) {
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
                if (active && active !== root && isDescendant(active, root) && !isDescendant(active, stateView)) return;
                if (root.placeToRestore) root.restorePlace(root.placeToRestore);
                else header.focusInitial();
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
        anchors.leftMargin: Theme.space.md
        anchors.rightMargin: Theme.space.md
        y: root.albumsNeedHead ? -(topColumn.height + Theme.space.md) : 0
        opacity: root.albumsNeedHead ? 0 : 1
        spacing: Theme.space.sm

        DetailHeader {
            id: header
            objectName: "detailHeader"
            width: topColumn.width
            visible: root.ready
            title: root.title
            subtitle: root.subtitle
            artworkUrls: root.artworkUrls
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
        visible: root.hasAlbums
        opacity: trackList.hasFocus ? 0 : 1
        title: "Albums"
        model: root.albums
        tileKind: "square"
        onActivated: function(index, item) {
            root.itemActivated(item && item.kind ? item.kind : "album",
                               item && item.publicId ? item.publicId : "", item);
        }
    }

    FocusList {
        id: trackList
        objectName: "detailTrackList"
        anchors.left: parent.left
        anchors.right: parent.right
        // The songs take the place of the albums while one of them has the focus.
        anchors.top: root.hasAlbums && !trackList.hasFocus ? albumsRow.bottom : topColumn.bottom
        anchors.bottom: parent.bottom
        anchors.leftMargin: Theme.space.md - trackList.ringSpace
        anchors.rightMargin: Theme.space.md - trackList.ringSpace
        anchors.topMargin: Theme.space.md - trackList.ringSpace
        visible: root.ready
        model: root.tracks

        delegate: Focusable {
            id: trackItem
            required property int index
            required property var modelData
            objectName: "detailTrack-" + index
            width: ListView.view.width
            height: trackList.rowHeight
            radius: Theme.radius.md
            grows: false

            onActivated: root.playFrom(trackItem.index)
            onActiveFocusChanged: if (activeFocus) root.trackIndex = trackItem.index

            Rectangle {
                anchors.fill: parent
                radius: Theme.radius.md
                color: Theme.color.secondary
            }

            TypeText {
                id: number
                x: Theme.space.md
                width: Theme.space.xl
                height: parent.height
                text: String(trackItem.index + 1)
                typeRole: Theme.text.monoSm
                color: Theme.color.mutedForeground
                verticalAlignment: Text.AlignVCenter
            }

            ArtworkImage {
                id: cover
                objectName: "trackCover"
                x: number.x + number.width + Theme.space.sm
                y: Math.round((parent.height - height) / 2)
                width: Theme.space.xl
                height: Theme.space.xl
                radius: Theme.radius.sm
                visible: root.tracksHaveCovers
                color: Theme.color.card
                source: root.tracksHaveCovers ? trackItem.modelData.artworkUrl || "" : ""
                standIn: NameLetters.initialOf(trackItem.modelData.title || "")
            }

            Column {
                x: (root.tracksHaveCovers ? cover.x + cover.width : number.x + number.width) + Theme.space.sm
                width: parent.width - x - Theme.space.md
                anchors.verticalCenter: parent.verticalCenter
                spacing: 0

                TypeText {
                    width: parent.width
                    text: trackItem.modelData.title || ""
                    typeRole: Theme.text.body
                    color: Theme.color.foreground
                    elide: Text.ElideRight
                }

                TypeText {
                    width: parent.width
                    visible: text.length > 0
                    text: trackItem.modelData.subtitle || ""
                    typeRole: Theme.text.bodySm
                    color: Theme.color.mutedForeground
                    elide: Text.ElideRight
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
                else if (root.tracks.length > 0) focusTrack(0);
                event.accepted = true;
            } else if (key === Qt.Key_Up) {
                event.accepted = true;
            }
        } else if (albumsRow.visible && root.isDescendant(active, albumsRow)) {
            if (key === Qt.Key_Up) {
                header.focusInitial();
                event.accepted = true;
            } else if (key === Qt.Key_Down) {
                if (root.tracks.length > 0) focusTrack(0);
                event.accepted = true;
            }
        } else if (root.isDescendant(active, trackList)) {
            if (key === Qt.Key_Up) {
                if (root.trackIndex <= 0) {
                    if (albumsRow.visible) focusAlbums(albumsRow.currentIndex);
                    else header.focusInitial();
                } else {
                    focusTrack(root.trackIndex - 1);
                }
                event.accepted = true;
            } else if (key === Qt.Key_Down) {
                if (root.trackIndex + 1 < root.tracks.length) focusTrack(root.trackIndex + 1);
                event.accepted = true;
            } else if (key === Qt.Key_Left || key === Qt.Key_Right) {
                event.accepted = true;
            }
        }
    }
}
