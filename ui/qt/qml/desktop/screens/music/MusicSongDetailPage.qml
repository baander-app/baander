import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A song with its technical facts and a way to its album. */
FocusScope {
    id: page
    objectName: "musicSongDetailPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.song"
    property string title: "Song"
    property string subtitle: "Song details and playback information."

    readonly property string publicId: page.param("publicId")
    readonly property var song: songRead.value || ({})
    readonly property bool available: page.song.available !== false
    readonly property string songTitle: String(page.song.title || "Song")
    readonly property string artistName: String(page.song.artistName || "")
    readonly property string albumName: String(page.song.albumName || "")
    readonly property string albumId: String(page.song.albumId || "")
    readonly property string durationText: String(page.song.lengthText || "")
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
        if (page.song.bitrateText) parts.push(page.song.bitrateText);
        if (page.song.explicit === true) parts.push("Explicit");
        return parts.join(" · ");
    }

    readonly property alias read: songRead
    readonly property alias player: player
    readonly property alias header: header
    readonly property alias playButton: playButton
    readonly property alias loveButton: loveButton
    readonly property alias addButton: addButton
    readonly property alias stateView: stateView
    readonly property alias addDialog: addDialog

    function param(name) {
        return page.params && page.params[name] !== undefined ? String(page.params[name]) : "";
    }

    function focusInitial() {
        if (stateView.visible) stateView.focusInitial();
        else page.forceActiveFocus();
    }

    function goBack() {
        if (page.router.canGoBack === true) page.router.back();
        else page.router.navigate("/music/songs");
    }

    function play() {
        player.play({ kind: "song", item: page.song });
    }

    Connections {
        target: DesktopSelection
        function onSaved() { songRead.refresh(); }
    }

    ClientRead {
        id: songRead
        client: page.client
        name: page.publicId.length > 0 ? "library.song" : ""
        parameters: ({ publicId: page.publicId })
    }

    MusicPlayer {
        id: player
        client: page.client
        controller: page.controller
    }

    MusicAddToPlaylistDialog {
        id: addDialog
        client: page.client
        auth: page.auth
        onAdded: (playlistPublicId, playlistName) => DesktopToasts.success("Added to " + playlistName + ".")
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopItemContextMenu {
        id: headerMenu
        objectName: "musicSongHeaderMenu"
        parent: header
        client: page.client
        api: page.api
        controller: page.controller
        router: page.router
        auth: page.auth
    }

    MusicReadState {
        id: stateView
        anchors.fill: parent
        anchors.margins: 24
        read: songRead
        empty: songRead.value === null
        loadingText: "Loading song…"
        emptyTitle: "Song not found"
    }

    Column {
        anchors.fill: parent
        anchors.margins: 24
        spacing: 14
        visible: !stateView.visible

        MusicPageHeader {
            id: header
            width: parent.width
            backVisible: true
            title: page.songTitle
            subtitle: page.detailsLine
            onBackRequested: page.goBack()
            onMenuRequested: (x, y) => headerMenu.openFor(x, y, "song", page.song)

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

            MusicLoveButton {
                id: loveButton
                objectName: "musicSongLove"
                client: page.client
                kind: "song"
                publicId: page.publicId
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
                onClicked: addDialog.openFor(page.publicId, page.songTitle)
            }

            DesktopIconButton {
                id: menuButton
                objectName: "musicSongMenu"
                iconName: "more"
                tooltip: "Options for " + page.songTitle
                size: "iconSm"
                variant: "ghost"
                onClicked: {
                    const corner = menuButton.mapToItem(header, 0, menuButton.height + 4);
                    headerMenu.openFor(corner.x, corner.y, "song", page.song);
                }
            }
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

                DesktopTextLink {
                    objectName: "musicSongAlbumLink"
                    visible: page.albumName.length > 0
                    text: page.albumName
                    iconName: "albums"
                    onClicked: page.router.navigate("/music/albums/" + encodeURIComponent(page.albumId))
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
