import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A playlist with its songs. A click on a song shows it in the context panel and plays the playlist from there. */
FocusScope {
    id: page
    objectName: "musicPlaylistDetailPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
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
    readonly property alias trackRepeater: trackRepeater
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

    function openSongDetails(index) {
        const song = page.songs[index];
        if (!song || !song.publicId) return;
        page.navigate("/music/songs/" + encodeURIComponent(String(song.publicId)));
    }

    function removeSong(index) {
        page.change("playlists.removeSong", { songId: page.songs[index].publicId });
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

        MusicPageHeader {
            id: header
            width: parent.width
            backVisible: true
            title: page.playlistName
            subtitle: String(page.playlist.detailText || "")
            onBackRequested: page.goBack()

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

        DesktopText {
            id: actionErrorText
            objectName: "musicPlaylistDetailError"
            visible: page.actionError.length > 0
            width: parent.width
            text: page.actionError
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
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

        DesktopPageScrollArea {
            id: contentScroll
            router: page.router
            ready: page.state === "ready"
            width: parent.width
            height: Math.max(120, parent.height - header.height - 132)

            Column {
                width: Math.max(0, parent.width)
                spacing: 2

                DesktopText {
                    visible: page.songs.length === 0
                    width: parent.width
                    text: page.isSmart
                        ? "This smart playlist has no matching songs yet."
                        : "This playlist has no songs yet."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                Repeater {
                    id: trackRepeater
                    model: DesktopRowModel { items: page.songs }

                    delegate: MusicTrackRow {
                        readonly property int songIndex: index
                        readonly property var song: JSON.parse(model.json)
                        objectName: "musicPlaylistTrack-" + index
                        width: parent ? parent.width : 0
                        songData: song
                        client: page.client
                        api: page.api
                        controller: page.controller
                        router: page.router
                        auth: page.auth
                        numberText: song.numberText
                        title: String(song.title || song.publicId || "Unknown")
                        subtitle: song.creditText
                        durationText: song.lengthText
                        available: song.available !== false
                        badgeText: song.available === false ? "Unavailable" : ""
                        showDetails: true
                        showRemove: page.canEditSongs
                        showMoveUp: page.canEditSongs
                        showMoveDown: page.canEditSongs
                        canMoveUp: songIndex > 0
                        canMoveDown: songIndex < page.songs.length - 1
                        onActivated: {
                            DesktopSelection.select("song", String(song.publicId || ""));
                            page.playFrom(songIndex);
                        }
                        onDetailsRequested: page.openSongDetails(songIndex)
                        onRemoveRequested: page.removeSong(songIndex)
                        onMoveUpRequested: page.reorderSong(songIndex, songIndex - 1)
                        onMoveDownRequested: page.reorderSong(songIndex, songIndex + 1)
                    }
                }

                Item { width: 1; height: 12 }
            }
        }
    }
}
