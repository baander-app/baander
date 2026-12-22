import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

FocusScope {
    id: page
    objectName: "musicSongDetailPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.song"
    property string title: "Song"
    property string subtitle: "Song details and playback information."

    property string state: "loading"
    property string errorMessage: ""
    property var song: ({})
    property bool loved: false
    property bool loveKnown: false
    property bool loveBusy: false
    property string actionError: ""
    property string statusMessage: ""
    property int generation: 0
    property bool songDone: false
    property bool loveDone: false
    property bool songFailed: false

    readonly property string publicId: page.param("publicId")
    readonly property bool available: page.song.available !== false
    readonly property string songTitle: String(page.song.title || "Song")
    readonly property string artistName: String(page.song.artistName || "")
    readonly property string albumName: String(page.song.albumName || "")
    readonly property string albumId: String(page.song.albumId || "")
    readonly property string durationText: player.formatDuration(page.song.length !== undefined ? page.song.length : page.song.duration)
    readonly property string detailsLine: {
        const parts = [];
        if (page.artistName.length > 0) parts.push(page.artistName);
        if (page.albumName.length > 0) parts.push(page.albumName);
        if (page.song.year) parts.push(String(page.song.year));
        if (page.durationText.length > 0) parts.push(page.durationText);
        return parts.join(" · ");
    }
    readonly property string technicalLine: {
        const parts = [];
        if (page.song.track !== undefined && page.song.track !== null) parts.push("Track " + String(page.song.track));
        if (page.song.disc !== undefined && page.song.disc !== null) parts.push("Disc " + String(page.song.disc));
        if (page.song.bitrate !== undefined && page.song.bitrate !== null) parts.push(String(page.song.bitrate) + " bps");
        if (page.song.explicit === true) parts.push("Explicit");
        return parts.join(" · ");
    }

    readonly property alias apiHelper: helper
    readonly property alias player: player
    readonly property alias header: header
    readonly property alias playButton: playButton
    readonly property alias loveButton: loveButton
    readonly property alias addButton: addButton
    readonly property alias stateView: stateView
    readonly property alias addDialog: addDialog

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
        else page.navigate("/music/songs");
    }

    function maybeFinish() {
        if (!page.songDone || !page.loveDone) return;
        page.state = page.songFailed ? "error" : "ready";
    }

    function load() {
        const generation = ++page.generation;
        const id = page.publicId;
        page.state = "loading";
        page.errorMessage = "";
        page.actionError = "";
        page.statusMessage = "";
        page.song = ({});
        page.loved = false;
        page.loveKnown = false;
        page.songDone = false;
        page.loveDone = false;
        page.songFailed = false;
        if (id.length === 0) {
            page.errorMessage = "The song has no public id.";
            page.state = "error";
            return;
        }
        helper.get("/api/songs/" + encodeURIComponent(id), null, function(response) {
            if (generation !== page.generation) return;
            page.songDone = true;
            if (!helper.ok(response)) {
                page.songFailed = true;
                page.errorMessage = helper.errorMessage(response, "Failed to load song.");
            } else {
                page.song = helper.payload(response) || ({});
            }
            page.maybeFinish();
        });
        helper.get("/api/user/songs/loved/state", { songIds: id }, function(response) {
            if (generation !== page.generation) return;
            page.loveDone = true;
            if (helper.ok(response)) {
                const data = helper.payload(response) || ({});
                page.loved = data[id] === true;
                page.loveKnown = true;
            }
            page.maybeFinish();
        });
    }

    function extras() {
        const artistList = page.song && Array.isArray(page.song.artists) ? page.song.artists : [];
        return {
            artworkUrl: "",
            albumName: page.albumName,
            albumId: page.albumId,
            albumLanguage: String(page.song.albumLanguage || ""),
            artistName: page.artistName,
            artists: artistList
        };
    }

    function play() {
        page.actionError = "";
        page.statusMessage = "";
        if (!page.available) {
            page.actionError = "This song is unavailable.";
            return;
        }
        if (!player.playTrack(page.song, page.extras())) page.actionError = player.lastError;
    }

    function toggleLove() {
        if (page.loveBusy || !page.loveKnown || page.publicId.length === 0) return;
        const target = !page.loved;
        page.loveBusy = true;
        page.actionError = "";
        page.statusMessage = "";
        const path = "/api/user/songs/loved/" + encodeURIComponent(page.publicId);
        const generation = ++page.generation;
        function finish(response) {
            if (generation !== page.generation) return;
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

    function openAlbum() {
        if (page.albumId.length > 0) page.navigate("/music/albums/" + encodeURIComponent(page.albumId));
    }

    function openAddDialog() {
        if (page.publicId.length === 0) return;
        addDialog.openFor(page.publicId, page.songTitle);
    }

    Component.onCompleted: page.load()

    Connections {
        target: DesktopSelection
        function onSaved(kind, item) {
            if (kind === "song" && item.publicId === page.publicId) page.song = Object.assign({}, page.song, item);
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
            loadingText: "Loading song..."
            onRetryRequested: page.load()
        }
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 14
        visible: page.state === "ready"

        MusicPageHeader {
            id: header
            width: parent.width
            backVisible: true
            title: page.songTitle
            subtitle: page.detailsLine
            onBackRequested: page.goBack()

            DesktopButton {
                id: playButton
                objectName: "musicSongPlay"
                text: "Play"
                iconName: "play"
                size: "sm"
                variant: "primary"
                enabled: page.available
                onClicked: page.play()
            }

            DesktopButton {
                id: loveButton
                objectName: "musicSongLove"
                text: !page.loveKnown ? "Favorite" : (page.loved ? "Unfavorite" : "Favorite")
                iconName: "star"
                size: "sm"
                variant: page.loved ? "primary" : "outline"
                enabled: page.loveKnown && !page.loveBusy
                onClicked: page.toggleLove()
            }

            DesktopButton {
                objectName: "musicSongEdit"
                visible: page.auth !== null && page.auth.isAdmin === true
                text: "Edit"
                iconName: "edit"
                size: "sm"
                variant: "outline"
                onClicked: DesktopSelection.edit("song", page.publicId)
            }

            DesktopButton {
                id: addButton
                objectName: "musicSongAddToPlaylist"
                text: "Add to playlist"
                iconName: "playlists"
                size: "sm"
                variant: "secondary"
                onClicked: page.openAddDialog()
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

        DesktopCard {
            width: Math.min(720, parent.width)
            title: page.songTitle

            Column {
                width: parent.width
                spacing: 8

                DesktopText {
                    width: parent.width
                    text: page.artistName.length > 0 ? page.artistName : "Unknown artist"
                    typeRole: DesktopTheme.text.body
                    color: DesktopTheme.color.cardForeground
                    elide: Text.ElideRight
                }

                DesktopButton {
                    visible: page.albumName.length > 0
                    text: page.albumName.length > 0 ? page.albumName : "View album"
                    iconName: "albums"
                    size: "sm"
                    variant: "link"
                    onClicked: page.openAlbum()
                }

                DesktopText {
                    visible: page.technicalLine.length > 0
                    width: parent.width
                    text: page.technicalLine
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopBadge {
                    visible: !page.available
                    text: "This song is unavailable."
                    variant: "warning"
                }
            }
        }
    }
}
