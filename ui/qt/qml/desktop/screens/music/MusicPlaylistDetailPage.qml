import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A playlist with its songs. A click on a song selects it, a double click plays the playlist from there. Songs are dragged
 * to another place in it.
 */
FocusScope {
    id: page
    objectName: "musicPlaylistDetailPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.playlist"
    property string title: "Playlist"
    property string subtitle: "Playlist details, tracks and editing actions."

    property string actionError: ""
    property string statusMessage: ""

    readonly property string publicId: page.param("publicId")
    readonly property string viewerPublicId: page.auth ? String(page.auth.publicId || "") : ""
    readonly property var playlist: playlistRead.value || ({})
    readonly property var songs: page.playlist.songs || []
    readonly property string revision: String(page.playlist.revision || "")
    readonly property string playlistName: String(page.playlist.name || "Playlist")
    readonly property bool isSmart: page.playlist.isSmart === true
    readonly property bool isOwner: page.playlist.isOwned === true
    readonly property bool isCollaborator: page.playlist.isCollaborator === true
    readonly property bool canEditSongs: page.playlist.mayEditSongs === true
    readonly property string state: stateView.state
    readonly property alias errorMessage: playlistRead.errorMessage
    readonly property alias mutationBusy: actions.busy

    readonly property alias read: playlistRead
    readonly property alias player: player
    readonly property alias header: header
    readonly property alias playButton: playButton
    readonly property alias addSongButton: addSongButton
    readonly property alias editButton: editButton
    readonly property alias shareButton: shareButton
    readonly property alias deleteButton: deleteButton
    readonly property alias leaveButton: leaveButton
    readonly property alias stateView: stateView
    readonly property alias contentScroll: contentScroll
    readonly property alias tracks: tracks
    readonly property alias selection: selection
    readonly property alias actionErrorText: actionErrorText
    readonly property alias statusText: statusText
    readonly property alias shareDialog: shareDialog
    readonly property alias editDialog: editDialog
    readonly property alias addSongDialog: addSongDialog
    readonly property alias deleteDialog: deleteDialog

    function param(name) {
        if (!page.params || page.params[name] === undefined) return "";
        return String(page.params[name]);
    }

    function focusInitial() {
        if (page.state === "ready") page.forceActiveFocus();
        else stateView.focusInitial();
    }

    function navigate(path) {
        if (page.router && typeof page.router.navigate === "function") page.router.navigate(path);
    }

    function goBack() {
        if (page.router && typeof page.router.back === "function" && page.router.canGoBack === true) page.router.back();
        else page.navigate("/music/playlists");
    }

    function playAll() {
        page.actionError = "";
        page.statusMessage = "";
        player.play(page.choice(), error => page.actionError = error);
    }

    function choice() {
        return { kind: "songs", songs: page.songs, sourceId: page.publicId, name: page.playlistName, from: { albumName: page.playlistName } };
    }

    function playFrom(index) {
        page.actionError = "";
        page.statusMessage = "";
        const song = page.songs[index];
        if (!song) return;
        if (song.available === false) {
            page.actionError = "This song is unavailable.";
            return;
        }
        player.play(Object.assign({ index: index }, page.choice()), error => page.actionError = error);
    }

    function removeSong(index) { MusicSongActions.removeFromPlaylist(page, page.playlist, [page.songs[index]]); }

    /** Puts songs of the playlist into the gap before the one at `gap`, together and in their order. */
    function moveSongs(songs, gap) {
        page.change("playlists.moveSongs", { songIds: MusicSongActions.idsOf(songs), order: MusicSongActions.idsOf(page.songs),
            gap: gap, expectedRevision: page.revision });
    }

    /** Lets two songs trade places. */
    function reorderSong(fromIndex, toIndex) {
        if (toIndex < 0 || toIndex >= page.songs.length) return;
        const songIds = page.songs.map(song => song.publicId);
        [songIds[fromIndex], songIds[toIndex]] = [songIds[toIndex], songIds[fromIndex]];
        page.change("playlists.reorder", { songIds: songIds, expectedRevision: page.revision });
    }

    function leavePlaylist() {
        page.change("playlists.leave", { viewer: page.viewerPublicId }, () => page.navigate("/music/playlists"));
    }

    function confirmDelete() {
        page.change("playlists.delete", {}, () => page.navigate("/music/playlists"));
    }

    /** `done` replaces the message of a change that went well. */
    function change(name, values, done) {
        if (actions.busy) return;
        page.actionError = "";
        page.statusMessage = "";
        actions.call(name, Object.assign({ publicId: page.publicId }, values), answer => {
            if (!answer.ok) page.actionError = answer.error;
            else if (done) done();
            else page.statusMessage = answer.value.message;
        });
    }

    function openAddSong() {
        addSongDialog.openFor(page.publicId);
    }

    function openEdit() {
        editDialog.openFor(page.playlist);
    }

    function openShare() {
        shareDialog.open();
    }

    function requestDelete() {
        deleteDialog.open();
    }

    ClientRead {
        id: playlistRead
        client: page.client
        name: page.publicId.length > 0 ? "library.playlist" : ""
        parameters: ({ publicId: page.publicId, viewer: page.viewerPublicId })
    }

    MusicSongSelection {
        id: selection
        items: page.songs
        client: page.client
        controller: page.controller
        auth: page.auth
        playlist: page.playlist.publicId ? page.playlist : null
        rowAt: index => {
            tracks.positionViewAtIndex(index, ListView.Contain);
            return tracks.itemAtIndex(index);
        }
    }

    ClientActions { id: actions; client: page.client }
    MusicPlayer { id: player; client: page.client; controller: page.controller }

    MusicShareDialog {
        id: shareDialog
        client: page.client
        playlist: page.playlist
        onUpdated: message => page.statusMessage = message
    }

    MusicEditPlaylistDialog {
        id: editDialog
        client: page.client
        current: page.playlist
        onUpdated: message => page.statusMessage = message
    }

    MusicPlaylistAddSongDialog {
        id: addSongDialog
        client: page.client
        onAdded: message => page.statusMessage = message
    }

    DesktopCopyMenu {
        id: copyMenu
        text: page.playlistName
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "musicPlaylistDetailDeleteDialog"
        title: "Delete playlist"
        message: "Delete \"" + page.playlistName + "\"? This cannot be undone."
        confirmText: "Delete"
        cancelText: "Cancel"
        danger: true
        showCancel: true
        onAccepted: page.confirmDelete()
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    MusicReadState {
        id: stateView
        anchors.fill: parent
        anchors.margins: 24
        read: playlistRead
        empty: playlistRead.value === null
        loadingText: "Loading playlist..."
        emptyTitle: "Playlist not found"
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 10
        visible: page.state === "ready"

        DesktopPageHeader {
            id: header
            width: parent.width
            backVisible: true
            title: page.playlistName
            subtitle: String(page.playlist.detailText || "")
            onBackRequested: page.goBack()
            onMenuRequested: (x, y) => copyMenu.openAt(header, x, y)

            DesktopButton {
                id: playButton
                objectName: "musicPlaylistPlay"
                text: "Play all"
                iconName: "play"
                size: "sm"
                variant: "primary"
                visible: page.playlist.playable === true
                onClicked: page.playAll()
            }
        }

        Row {
            width: parent.width
            spacing: 8

            DesktopButton {
                id: addSongButton
                objectName: "musicPlaylistAddSong"
                visible: page.canEditSongs
                text: "Add song"
                iconName: "plus"
                size: "sm"
                variant: "secondary"
                enabled: !page.mutationBusy
                onClicked: page.openAddSong()
            }

            DesktopButton {
                id: editButton
                objectName: "musicPlaylistEdit"
                visible: page.isOwner
                text: "Edit"
                iconName: "edit"
                size: "sm"
                variant: "secondary"
                enabled: !page.mutationBusy
                onClicked: page.openEdit()
            }

            DesktopButton {
                id: shareButton
                objectName: "musicPlaylistShare"
                visible: page.isOwner
                text: "Share"
                iconName: "users"
                size: "sm"
                variant: "outline"
                enabled: !page.mutationBusy
                onClicked: page.openShare()
            }

            DesktopButton {
                id: deleteButton
                objectName: "musicPlaylistDelete"
                visible: page.isOwner
                text: "Delete"
                iconName: "trash"
                size: "sm"
                variant: "destructive"
                enabled: !page.mutationBusy
                onClicked: page.requestDelete()
            }

            DesktopButton {
                id: leaveButton
                objectName: "musicPlaylistLeave"
                visible: page.playlist.mayLeave === true
                text: "Leave playlist"
                iconName: "close"
                size: "sm"
                variant: "outline"
                enabled: !page.mutationBusy
                onClicked: page.leavePlaylist()
            }
        }

        DesktopText {
            visible: page.isSmart
            width: parent.width
            text: "Smart playlists are generated from their rules and cannot be edited manually here."
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopErrorText {
            id: actionErrorText
            objectName: "musicPlaylistDetailError"
            width: parent.width
            text: page.actionError
            typeRole: DesktopTheme.text.caption
        }

        DesktopText {
            id: statusText
            objectName: "musicPlaylistDetailStatus"
            visible: page.statusMessage.length > 0
            width: parent.width
            text: page.statusMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.success
        }

        Rectangle {
            width: parent.width
            height: 1
            color: DesktopTheme.color.border
        }

        DesktopText {
            objectName: "musicPlaylistDetailEmpty"
            visible: page.songs.length === 0
            width: parent.width
            text: page.isSmart ? "This smart playlist has no matching songs yet." : "This playlist has no songs yet."
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
        }

        DesktopPageScrollArea {
            id: contentScroll
            router: page.router
            ready: page.state === "ready"
            width: parent.width
            height: Math.max(120, parent.height - y - (selectionBar.visible ? selectionBar.height + parent.spacing : 0))

            contentItem: ListView {
                id: tracks
                spacing: 2
                boundsBehavior: Flickable.StopAtBounds
                highlightFollowsCurrentItem: false
                model: DesktopRowModel { items: page.songs }

                ArrowGroup {}

                /** For `DesktopPageScrollArea`: a view always has its current delegate. */
                function cardOf(key) {
                    const index = page.songs.findIndex(song => song.publicId === key);
                    if (index < 0 || index >= tracks.count) return null;
                    tracks.currentIndex = index;
                    return tracks.currentItem;
                }

                delegate: MusicTrackRow {
                    readonly property int songIndex: index
                    readonly property var song: JSON.parse(model.json)
                    objectName: "musicPlaylistTrack-" + index
                    width: ListView.view.width
                    songData: song
                    selection: page.selection
                    client: page.client
                    controller: page.controller
                    router: page.router
                    auth: page.auth
                    numberText: song.numberText
                    title: String(song.title || song.publicId || "Unknown")
                    subtitle: song.creditText
                    durationText: song.lengthText
                    available: song.available !== false
                    badgeText: song.available === false ? "Unavailable" : ""
                    showRemove: page.canEditSongs
                    showMoveUp: page.canEditSongs
                    showMoveDown: page.canEditSongs
                    canMoveUp: songIndex > 0
                    canMoveDown: songIndex < page.songs.length - 1
                    onActivated: {
                        DesktopSelection.select("song", String(song.publicId || ""));
                        page.playFrom(songIndex);
                    }
                    onRemoveRequested: page.removeSong(songIndex)
                    onMoveUpRequested: page.reorderSong(songIndex, songIndex - 1)
                    onMoveDownRequested: page.reorderSong(songIndex, songIndex + 1)
                }

                footer: Item { width: 1; height: 12 }
            }
        }

        MusicSelectionBar {
            id: selectionBar
            selection: selection
            width: parent.width
        }
    }

    // Over the list, whose own songs are dropped between two others.
    Item {
        parent: contentScroll
        x: tracks.x
        y: tracks.y
        width: tracks.width
        height: tracks.height

        DropArea {
            objectName: "musicPlaylistDrop"
            anchors.fill: parent
            enabled: page.canEditSongs && DesktopSongDrag.origin === selection
            keys: ["songs"]
            onEntered: drag => dropTracker.follow(drag.y)
            onPositionChanged: drag => dropTracker.follow(drag.y)
            onExited: dropTracker.leave()
            onDropped: drop => {
                drop.accept();
                page.moveSongs(DesktopSongDrag.songs, dropTracker.leave());
            }
        }

        DesktopDropLine { tracker: dropTracker }

        DesktopDropTracker {
            id: dropTracker
            view: tracks
        }
    }
}
