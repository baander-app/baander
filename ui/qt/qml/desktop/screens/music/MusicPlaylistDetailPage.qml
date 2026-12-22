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
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.playlist"
    property string title: "Playlist"
    property string subtitle: "Playlist details, tracks and editing actions."

    property string state: "loading"
    property string errorMessage: ""
    property string actionError: ""
    property string statusMessage: ""
    property var playlist: ({})
    property var songs: []
    property string revision: ""
    property int generation: 0
    property int loveGeneration: 0
    property bool mutationBusy: false
    property bool deleteBusy: false
    property bool deleteDialogOpen: false

    readonly property string publicId: page.param("publicId")
    readonly property string playlistName: String(page.playlist.name || "Playlist")
    readonly property bool isSmart: page.playlist.isSmart === true
    readonly property bool isOwner: {
        const viewer = page.viewerPublicId;
        return viewer.length > 0 && String(page.playlist.ownerPublicId || "") === viewer;
    }
    readonly property bool isCollaborator: {
        const viewer = page.viewerPublicId;
        if (viewer.length === 0) return false;
        const ids = Array.isArray(page.playlist.collaboratorPublicIds) ? page.playlist.collaboratorPublicIds : [];
        return ids.indexOf(viewer) >= 0;
    }
    readonly property bool canEditSongs: !page.isSmart && (page.isOwner || (page.isCollaborator && page.playlist.isCollaborative === true))
    readonly property string viewerPublicId: {
        const value = page.auth;
        if (!value) return "";
        if (value.publicId) return String(value.publicId);
        if (value.profile && value.profile.publicId) return String(value.profile.publicId);
        if (value.user && value.user.publicId) return String(value.user.publicId);
        return "";
    }
    readonly property string metaLine: {
        const count = page.songs.length;
        const total = page.songs.reduce(function(sum, song) {
            const length = Number(song && song.length);
            return sum + (isFinite(length) && length > 0 ? length : 0);
        }, 0);
        const parts = [count === 1 ? "1 song" : count + " songs"];
        if (total > 0) parts.push(player.formatDuration(total));
        if (page.isSmart) parts.push("Smart");
        return parts.join(" · ");
    }

    readonly property alias apiHelper: helper
    readonly property alias liveReload: liveReload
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

    function clear() {
        page.playlist = ({});
        page.songs = [];
        page.revision = "";
    }

    function load() {
        page.state = "loading";
        page.errorMessage = "";
        page.actionError = "";
        page.clear();
        if (page.publicId.length === 0) {
            ++page.generation;
            page.errorMessage = "The playlist has no public id.";
            page.state = "error";
            return;
        }
        page.fetch(null);
    }

    /** With `done`, the read replaces what is shown only once it answers and keeps it when it fails. */
    function fetch(done) {
        const generation = ++page.generation;
        helper.get("/api/playlists/" + encodeURIComponent(page.publicId), null, function(response) {
            if (generation !== page.generation) {
                if (done) done(false);
                return;
            }
            if (!helper.ok(response)) {
                const refused = liveReload.refused(response);
                if (!done || refused || page.state === "loading") {
                    page.clear();
                    page.errorMessage = helper.errorMessage(response, "Playlist not found.");
                    page.state = "error";
                }
                if (done) done(refused);
                return;
            }
            const data = helper.payload(response) || ({});
            const songs = Array.isArray(data.songs) ? data.songs : [];
            if (liveReload.differs(page.playlist, data)) page.playlist = data;
            if (liveReload.differs(page.songs, songs)) page.songs = songs;
            page.revision = data.revision ? String(data.revision) : "";
            page.state = "ready";
            if (done) done(true);
        });
    }

    function reload() {
        const keepStatus = page.statusMessage;
        page.load();
        page.statusMessage = keepStatus;
    }

    function playAll() {
        page.actionError = "";
        page.statusMessage = "";
        if (!player.playAll(page.publicId, page.playlistName, page.songs, {
            albumName: page.playlistName
        }, false)) {
            page.actionError = player.lastError;
        }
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
        if (!player.playSongFromList(page.publicId, page.playlistName, page.songs, index, {
            albumName: page.playlistName
        })) {
            page.actionError = player.lastError;
        }
    }

    function openSongDetails(index) {
        const song = page.songs[index];
        if (!song || !song.publicId) return;
        page.navigate("/music/songs/" + encodeURIComponent(String(song.publicId)));
    }

    function removeSong(index) {
        if (page.mutationBusy || !page.canEditSongs) return;
        const song = page.songs[index];
        if (!song || !song.publicId) return;
        page.mutationBusy = true;
        page.actionError = "";
        page.statusMessage = "";
        helper.remove("/api/playlists/" + encodeURIComponent(page.publicId) +
                      "/songs/" + encodeURIComponent(String(song.publicId)), function(response) {
            page.mutationBusy = false;
            if (!helper.ok(response)) {
                page.actionError = helper.errorMessage(response, "The song could not be removed.");
                return;
            }
            page.statusMessage = "Song removed.";
            page.reload();
        });
    }

    function reorderSong(fromIndex, toIndex) {
        if (page.mutationBusy || !page.canEditSongs) return;
        if (toIndex < 0 || toIndex >= page.songs.length || fromIndex === toIndex) return;
        const reordered = page.songs.slice();
        const moved = reordered[fromIndex];
        reordered[fromIndex] = reordered[toIndex];
        reordered[toIndex] = moved;
        const ids = [];
        for (let i = 0; i < reordered.length; ++i) {
            const id = reordered[i] && reordered[i].publicId ? String(reordered[i].publicId) : "";
            if (id.length === 0) {
                page.actionError = "The playlist changed; reload it before reordering.";
                return;
            }
            ids.push(id);
        }
        page.mutationBusy = true;
        page.actionError = "";
        page.statusMessage = "";
        // The order is applied without a new read, so an answer from before it must not land after it.
        ++page.generation;
        helper.post("/api/playlists/" + encodeURIComponent(page.publicId) + "/reorder", {
            expectedRevision: page.revision,
            songIds: ids
        }, function(response) {
            page.mutationBusy = false;
            if (!helper.ok(response)) {
                page.actionError = helper.errorMessage(response, "The playlist changed; reload it before reordering.");
                return;
            }
            const data = helper.payload(response) || ({});
            if (data.revision) page.revision = String(data.revision);
            page.songs = reordered;
            page.statusMessage = "Songs reordered.";
        });
    }

    function openAddSong() {
        if (!page.canEditSongs) return;
        addSongDialog.openFor(page.publicId);
    }

    function openEdit() {
        if (!page.isOwner) return;
        editDialog.openFor(page.playlist);
    }

    function openShare() {
        if (!page.isOwner) return;
        shareDialog.openFor(page.playlist);
    }

    function requestDelete() {
        if (!page.isOwner) return;
        page.deleteBusy = false;
        page.deleteDialogOpen = true;
        deleteDialog.open();
    }

    function confirmDelete() {
        if (page.deleteBusy || !page.isOwner) return;
        page.deleteBusy = true;
        page.actionError = "";
        helper.remove("/api/playlists/" + encodeURIComponent(page.publicId), function(response) {
            page.deleteBusy = false;
            page.deleteDialogOpen = false;
            deleteDialog.reject();
            if (!helper.ok(response)) {
                page.actionError = helper.errorMessage(response, "Only the owner may delete this playlist.");
                return;
            }
            page.navigate("/music/playlists");
        });
    }

    function leavePlaylist() {
        if (page.mutationBusy || page.viewerPublicId.length === 0) return;
        page.mutationBusy = true;
        page.actionError = "";
        helper.remove("/api/playlists/" + encodeURIComponent(page.publicId) +
                      "/collaborators/" + encodeURIComponent(page.viewerPublicId), function(response) {
            page.mutationBusy = false;
            if (!helper.ok(response)) {
                page.actionError = helper.errorMessage(response, "You could not leave the playlist.");
                return;
            }
            page.navigate("/music/playlists");
        });
    }

    function handleUpdated() {
        page.statusMessage = "Playlist updated.";
        page.reload();
    }

    onPlaylistChanged: {
        if (shareDialog && shareDialog.opened) {
            shareDialog.playlist = page.playlist;
        }
    }

    Component.onCompleted: page.load()

    MusicApi { id: helper; api: page.api }
    MusicPlayer { id: player; controller: page.controller; api: page.api }

    DesktopLiveReload {
        id: liveReload
        families: ["playlists"]
        held: page.mutationBusy || page.publicId.length === 0
        reload: done => page.fetch(done)
    }

    MusicShareDialog {
        id: shareDialog
        api: page.api
        playlist: page.playlist
        onUpdated: page.handleUpdated()
    }

    MusicEditPlaylistDialog {
        id: editDialog
        api: page.api
        current: page.playlist
        onUpdated: page.handleUpdated()
    }

    MusicPlaylistAddSongDialog {
        id: addSongDialog
        api: page.api
        onSongAdded: function(songPublicId) {
            page.statusMessage = "Song added.";
            page.reload();
        }
    }

    DesktopDialog {
        id: deleteDialog
        objectName: "musicPlaylistDetailDeleteDialog"
        title: "Delete playlist"
        message: "Delete \"" + page.playlistName + "\"? This cannot be undone."
        confirmText: page.deleteBusy ? "Deleting..." : "Delete"
        cancelText: "Cancel"
        danger: true
        showCancel: true
        onAccepted: page.confirmDelete()
        onRejected: page.deleteDialogOpen = false
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Item {
        anchors.fill: parent
        anchors.margins: 24
        visible: page.state !== "ready"

        MusicStatePanel {
            id: stateView
            anchors.fill: parent
            state: page.state === "error" ? "error" : "loading"
            errorMessage: page.errorMessage
            loadingText: "Loading playlist..."
            onRetryRequested: page.load()
        }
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
            subtitle: String(page.playlist.description || "").length > 0
                ? String(page.playlist.description) + " · " + page.metaLine
                : page.metaLine
            onBackRequested: page.goBack()

            DesktopButton {
                id: playButton
                objectName: "musicPlaylistPlay"
                text: "Play all"
                iconName: "play"
                size: "sm"
                variant: "primary"
                visible: page.songs.some(song => song.available !== false)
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
                visible: page.isCollaborator && !page.isOwner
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
                        api: page.api
                        controller: page.controller
                        router: page.router
                        auth: page.auth
                        numberText: String(song.position !== undefined && song.position !== null ? Number(song.position) + 1 : index + 1)
                        title: String(song.title || song.publicId || "Unknown")
                        subtitle: [song.artistName || "Unknown artist", song.albumName].filter(part => part).join(" · ")
                        durationText: player.formatDuration(song.length)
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
