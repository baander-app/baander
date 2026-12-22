import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

FocusScope {
    id: page
    objectName: "musicAlbumDetailPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.album"
    property string title: "Album"
    property string subtitle: "Album details, track list and playback actions."

    property string state: "loading"
    property string errorMessage: ""
    property var album: ({})
    property var songs: []
    property bool loved: false
    property bool loveKnown: false
    property bool loveBusy: false
    property string actionError: ""
    property string statusMessage: ""
    property int generation: 0
    property bool albumDone: false
    property bool loveDone: false
    property bool albumFailed: false
    property int loveGeneration: 0

    readonly property string publicId: page.param("publicId")
    readonly property string albumTitle: String(page.album.title || "Album")
    readonly property string artistName: {
        const artists = page.album && Array.isArray(page.album.artists) ? page.album.artists : [];
        const names = [];
        for (let i = 0; i < artists.length; ++i) {
            const entry = artists[i];
            if (entry && entry.name) names.push(String(entry.name));
            else if (typeof entry === "string" && entry.length > 0) names.push(entry);
        }
        return names.join(", ");
    }
    readonly property string firstArtistId: {
        const artists = page.album && Array.isArray(page.album.artists) ? page.album.artists : [];
        return artists.length > 0 && artists[0] && artists[0].publicId ? String(artists[0].publicId) : "";
    }
    readonly property string artworkUrl: {
        const cover = page.album && page.album.coverImage;
        return cover && cover.url ? String(cover.url) : "";
    }
    readonly property string metaLine: {
        const parts = [];
        if (page.artistName.length > 0) parts.push(page.artistName);
        if (page.album.year) parts.push(String(page.album.year));
        if (page.album.type) parts.push(String(page.album.type));
        if (page.album.label) parts.push(String(page.album.label));
        if (page.album.language) parts.push(String(page.album.language));
        return parts.join(" · ");
    }

    readonly property alias apiHelper: helper
    readonly property alias player: player
    readonly property alias header: header
    readonly property alias playButton: playButton
    readonly property alias shuffleButton: shuffleButton
    readonly property alias loveButton: loveButton
    readonly property alias stateView: stateView
    readonly property alias contentScroll: contentScroll
    readonly property alias trackRepeater: trackRepeater
    readonly property alias addDialog: addDialog
    readonly property bool isAdmin: page.auth !== null && page.auth.isAdmin === true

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
        else page.navigate("/music/albums");
    }

    function load() {
        const generation = ++page.generation;
        const id = page.publicId;
        page.state = "loading";
        page.errorMessage = "";
        page.actionError = "";
        page.statusMessage = "";
        page.album = ({});
        page.songs = [];
        page.loved = false;
        page.loveKnown = false;
        page.albumFailed = false;
        page.albumDone = false;
        page.loveDone = false;
        if (id.length === 0) {
            page.errorMessage = "The album has no public id.";
            page.state = "error";
            return;
        }
        function maybeFinish() {
            if (!page.albumDone || !page.loveDone) return;
            page.state = page.albumFailed ? "error" : "ready";
        }
        helper.get("/api/albums/" + encodeURIComponent(id), null, function(response) {
            if (generation !== page.generation) return;
            page.albumDone = true;
            if (!helper.ok(response)) {
                page.albumFailed = true;
                page.errorMessage = helper.errorMessage(response, "Failed to load album.");
            } else {
                const data = helper.payload(response) || ({});
                page.album = data;
                page.songs = Array.isArray(data.songs) ? data.songs : [];
            }
            maybeFinish();
        });
        helper.get("/api/user/albums/loved/state", { albumIds: id }, function(response) {
            if (generation !== page.generation) return;
            page.loveDone = true;
            if (helper.ok(response)) {
                const data = helper.payload(response) || ({});
                page.loved = data[id] === true;
                page.loveKnown = true;
            }
            maybeFinish();
        });
    }

    function extras() {
        return {
            artworkUrl: page.artworkUrl,
            albumName: page.albumTitle,
            albumId: page.publicId,
            albumLanguage: String(page.album.language || ""),
            artistName: page.artistName
        };
    }

    function playAll() {
        page.actionError = "";
        page.statusMessage = "";
        if (!player.playAll(page.publicId, page.albumTitle, page.songs, page.extras(), false)) {
            page.actionError = player.lastError;
        }
    }

    function playShuffle() {
        page.actionError = "";
        page.statusMessage = "";
        if (!player.playAll(page.publicId, page.albumTitle, page.songs, page.extras(), true)) {
            page.actionError = player.lastError;
        }
    }

    function playFrom(index) {
        page.actionError = "";
        page.statusMessage = "";
        if (!player.playSongFromList(page.publicId, page.albumTitle, page.songs, index, page.extras())) {
            page.actionError = player.lastError;
        }
    }

    function toggleLove() {
        if (page.loveBusy || !page.loveKnown || page.publicId.length === 0) return;
        const target = !page.loved;
        page.loveBusy = true;
        page.actionError = "";
        page.statusMessage = "";
        const path = "/api/user/albums/loved/" + encodeURIComponent(page.publicId);
        const generation = ++page.loveGeneration;
        function finish(response) {
            if (generation !== page.loveGeneration) return;
            page.loveBusy = false;
            if (!helper.ok(response)) {
                page.actionError = helper.errorMessage(response, "Could not update Favorites. Try again.");
                return;
            }
            page.loved = target;
            page.statusMessage = target ? "Added to Favorites." : "Removed from Favorites.";
        }
        if (target) helper.put(path, {}, finish);
        else helper.remove(path, finish);
    }

    function openSongDetails(index) {
        const song = page.songs[index];
        if (!song || !song.publicId) return;
        page.navigate("/music/songs/" + encodeURIComponent(String(song.publicId)));
    }

    function openArtist() {
        if (page.firstArtistId.length > 0) page.navigate("/music/artists/" + encodeURIComponent(page.firstArtistId));
    }

    function openAddDialog(index) {
        const song = page.songs[index];
        if (!song || !song.publicId) return;
        addDialog.openFor(String(song.publicId), String(song.title || ""));
    }

    Component.onCompleted: page.load()

    Connections {
        target: DesktopSelection
        function onSaved(kind, item) {
            if (kind === "album" && item.publicId === page.publicId) {
                page.album = Object.assign({}, page.album, item);
                // A MusicBrainz match can change the songs as well.
                if (item.songs) page.songs = item.songs;
            } else if (kind === "song") helper.updateSaved(page, "songs", item);
            else if (kind === "artist" && page.album.artists) {
                page.album = Object.assign({}, page.album, { artists: helper.withSaved(page.album.artists, item) });
            }
        }
    }

    MusicApi { id: helper; api: page.api }
    MusicPlayer { id: player; controller: page.controller; api: page.api }

    MusicAddToPlaylistDialog {
        id: addDialog
        api: page.api
        onAdded: function(playlistPublicId, playlistName) {
            page.statusMessage = "Added to " + playlistName + ".";
        }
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
            loadingText: "Loading album..."
            onRetryRequested: page.load()
        }
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 12
        visible: page.state === "ready"

        MusicPageHeader {
            id: header
            width: parent.width
            backVisible: true
            title: page.albumTitle
            subtitle: page.metaLine
            onBackRequested: page.goBack()

            DesktopButton {
                id: playButton
                objectName: "musicAlbumPlay"
                text: "Play"
                iconName: "play"
                size: "sm"
                variant: "primary"
                onClicked: page.playAll()
            }

            DesktopButton {
                id: shuffleButton
                objectName: "musicAlbumShuffle"
                text: "Shuffle"
                iconName: "shuffle"
                size: "sm"
                variant: "secondary"
                onClicked: page.playShuffle()
            }

            DesktopButton {
                id: loveButton
                objectName: "musicAlbumLove"
                text: !page.loveKnown ? "Favorite" : (page.loved ? "Unfavorite" : "Favorite")
                iconName: "star"
                size: "sm"
                variant: page.loved ? "primary" : "outline"
                enabled: page.loveKnown && !page.loveBusy
                onClicked: page.toggleLove()
            }

            DesktopButton {
                objectName: "musicAlbumEdit"
                visible: page.isAdmin
                text: "Edit"
                iconName: "edit"
                size: "sm"
                variant: "outline"
                onClicked: DesktopSelection.edit("album", page.publicId)
            }
        }

        MusicDuplicateNotice {
            id: duplicateNotice
            objectName: "musicDuplicateNotice"
            width: parent.width
            api: page.api
            albumId: page.publicId
            isAdmin: page.isAdmin
            onMerged: (targetId, sourceId) => {
                if (sourceId === page.publicId) page.router.replace("/music/albums/" + encodeURIComponent(targetId));
                else page.load();
            }
        }

        DesktopText {
            visible: page.actionError.length > 0
            width: parent.width
            text: page.actionError
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.destructive
            wrapMode: Text.WordWrap
            elide: Text.ElideNone
        }

        DesktopText {
            visible: page.statusMessage.length > 0
            width: parent.width
            text: page.statusMessage
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.success
        }

        DesktopScrollArea {
            id: contentScroll
            width: parent.width
            height: parent.height - header.height - 72 - (duplicateNotice.visible ? duplicateNotice.height + 12 : 0)

            Column {
                width: Math.max(0, parent.width)
                spacing: 16

                Row {
                    width: parent.width
                    spacing: 20

                    DesktopArtwork {
                        objectName: "musicAlbumArtwork"
                        width: 208
                        height: 208
                        radius: DesktopTheme.radius.lg
                        source: page.artworkUrl
                        iconName: "albums"
                        iconSize: 46
                    }

                    Column {
                        width: Math.max(120, parent.width - 228)
                        anchors.verticalCenter: parent.verticalCenter
                        spacing: 6

                        DesktopText {
                            width: parent.width
                            text: page.albumTitle
                            typeRole: DesktopTheme.text.title
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopText {
                            visible: page.artistName.length > 0
                            width: parent.width
                            text: page.artistName
                            typeRole: DesktopTheme.text.body
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }

                        DesktopButton {
                            visible: page.firstArtistId.length > 0
                            text: "View artist"
                            size: "sm"
                            variant: "link"
                            onClicked: page.openArtist()
                        }
                    }
                }

                Rectangle {
                    width: parent.width
                    height: 1
                    color: DesktopTheme.color.border
                }

                DesktopText {
                    visible: page.songs.length === 0
                    width: parent.width
                    text: "This album has no songs."
                    typeRole: DesktopTheme.text.bodySm
                    color: DesktopTheme.color.mutedForeground
                }

                Column {
                    width: parent.width
                    spacing: 2

                    Repeater {
                        id: trackRepeater
                        model: page.songs

                        delegate: MusicTrackRow {
                            readonly property int trackIndex: index
                            readonly property var song: modelData || ({})
                            objectName: "musicAlbumTrack-" + index
                            width: parent ? parent.width : 0
                            songData: song
                            api: page.api
                            controller: page.controller
                            router: page.router
                            auth: page.auth
                            numberText: String(song.track !== undefined && song.track !== null ? song.track : index + 1)
                            title: String(song.title || "Unknown")
                            subtitle: [song.artistName, song.albumName || page.albumTitle].filter(function(v) {
                                return v !== undefined && v !== null && String(v).length > 0;
                            }).join(" · ")
                            artworkSource: page.artworkUrl
                            durationText: player.formatDuration(song.length)
                            available: song.available !== false
                            badgeText: song.available === false ? "Unavailable" : ""
                            showAdd: true
                            showDetails: true
                            onActivated: page.playFrom(trackIndex)
                            onAddRequested: page.openAddDialog(trackIndex)
                            onDetailsRequested: page.openSongDetails(trackIndex)
                        }
                    }
                }

                Item { width: 1; height: 8 }
            }
        }
    }
}
