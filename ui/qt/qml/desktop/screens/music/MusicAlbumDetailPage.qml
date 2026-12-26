import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** An album with its facts and songs. A click on a song selects it, a double click plays the album from there. */
FocusScope {
    id: page
    objectName: "musicAlbumDetailPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.album"
    property string title: "Album"
    property string subtitle: "Album details, track list and playback actions."

    property bool factsShown: false

    readonly property string publicId: page.param("publicId")
    readonly property var album: albumRead.value || ({})
    readonly property var songs: page.album.songs || []
    readonly property var artists: page.album.artists || []
    readonly property string albumTitle: String(page.album.title || "Album")
    readonly property string artistName: String(page.album.artistName || "")
    readonly property string firstArtistId: page.artists.length > 0 ? String(page.artists[0].publicId || "") : ""
    readonly property string artworkUrl: String(page.album.artworkUrl || "")
    readonly property string metaLine: [page.firstArtistId.length > 0 ? "" : page.artistName, page.album.year, page.album.type, page.album.label, page.album.language]
        .filter(part => part).join(" · ")
    readonly property bool playable: page.album.playable === true
    readonly property bool isAdmin: page.auth !== null && page.auth.isAdmin === true

    readonly property alias read: albumRead
    readonly property alias player: player
    readonly property alias header: header
    readonly property alias headerMenu: headerMenu
    readonly property alias playButton: playButton
    readonly property alias shuffleButton: shuffleButton
    readonly property alias loveButton: loveButton
    readonly property alias factsButton: factsButton
    readonly property alias facts: facts
    readonly property alias stateView: stateView
    readonly property alias contentScroll: contentScroll
    readonly property alias trackRepeater: trackRepeater
    readonly property alias selection: selection

    function param(name) {
        return page.params && page.params[name] !== undefined ? String(page.params[name]) : "";
    }

    function focusInitial() {
        if (stateView.visible) stateView.focusInitial();
        else page.forceActiveFocus();
    }

    function goBack() {
        if (page.router.canGoBack === true) page.router.back();
        else page.router.navigate("/music/albums");
    }

    function playAll(shuffle) {
        player.play({ kind: "album", item: page.album, shuffle: shuffle });
    }

    function playFrom(index) {
        player.play({ kind: "album", item: page.album, index: index });
    }

    Connections {
        target: DesktopSelection
        function onSaved() { albumRead.refresh(); }
    }

    MusicPlayer {
        id: player
        client: page.client
        controller: page.controller
    }

    MusicSongSelection {
        id: selection
        items: page.songs
        client: page.client
        controller: page.controller
        auth: page.auth
        rowAt: index => trackRepeater.itemAt(index)
    }

    ClientRead {
        id: albumRead
        client: page.client
        name: page.publicId.length > 0 ? "library.album" : ""
        parameters: ({ publicId: page.publicId })
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    MusicReadState {
        id: stateView
        anchors.fill: parent
        anchors.margins: 24
        read: albumRead
        empty: albumRead.value === null
        loadingText: "Loading album…"
        emptyTitle: "Album not found"
    }

    Column {
        id: top
        x: 24
        y: 24
        width: parent.width - 48
        spacing: 12
        visible: !stateView.visible

        DesktopPageHeader {
            id: header
            width: parent.width
            backVisible: true
            artworkIcon: "albums"
            artworkSource: page.artworkUrl
            title: page.albumTitle
            linkText: page.firstArtistId.length > 0 ? page.artistName : ""
            subtitle: page.metaLine
            onLinkRequested: page.router.navigate("/music/artists/" + encodeURIComponent(page.firstArtistId))
            onBackRequested: page.goBack()
            onMenuRequested: (x, y) => headerMenu.openFor(x, y, "album", page.album)

            DesktopButton {
                id: playButton
                objectName: "musicAlbumPlay"
                text: "Play"
                iconName: "play"
                size: "sm"
                variant: "primary"
                enabled: page.playable
                onClicked: page.playAll(false)
            }

            DesktopButton {
                id: shuffleButton
                objectName: "musicAlbumShuffle"
                text: "Shuffle"
                iconName: "shuffle"
                size: "sm"
                variant: "secondary"
                enabled: page.playable
                onClicked: page.playAll(true)
            }

            MusicLoveButton {
                id: loveButton
                objectName: "musicAlbumLove"
                client: page.client
                kind: "album"
                publicId: page.publicId
            }

            DesktopButton {
                id: factsButton
                objectName: "musicAlbumFactsToggle"
                visible: facts.facts.length > 0
                text: page.factsShown ? "Hide info" : "Info"
                Accessible.expandable: true
                Accessible.expanded: page.factsShown
                iconName: "details"
                size: "sm"
                variant: "ghost"
                onClicked: page.factsShown = !page.factsShown
            }

            DesktopIconButton {
                id: menuButton
                objectName: "musicAlbumMenu"
                iconName: "more"
                tooltip: "Options for " + page.albumTitle
                size: "iconSm"
                variant: "ghost"
                onClicked: {
                    const corner = menuButton.mapToItem(header, 0, menuButton.height + 4);
                    headerMenu.openFor(corner.x, corner.y, "album", page.album);
                }
            }
        }

        MusicDuplicateNotice {
            objectName: "musicDuplicateNotice"
            width: parent.width
            client: page.client
            albumId: page.publicId
            isAdmin: page.isAdmin
            onMerged: (targetId, sourceId) => {
                if (sourceId === page.publicId) page.router.replace("/music/albums/" + encodeURIComponent(targetId));
                else albumRead.retry();
            }
        }
    }

    DesktopItemContextMenu {
        id: headerMenu
        objectName: "musicAlbumHeaderMenu"
        parent: header
        client: page.client
        controller: page.controller
        router: page.router
        auth: page.auth
    }

    DesktopPageScrollArea {
        id: contentScroll
        anchors.top: top.bottom
        anchors.topMargin: 12
        anchors.bottom: parent.bottom
        anchors.bottomMargin: selectionBar.room
        x: 24
        width: parent.width - 48
        visible: !stateView.visible
        router: page.router
        ready: !albumRead.loading

        Column {
            width: parent.width
            spacing: 16
            bottomPadding: 24

            MusicAlbumFacts {
                id: facts
                objectName: "musicAlbumFacts"
                width: parent.width
                visible: page.factsShown
                album: page.album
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
                id: tracks
                width: parent.width
                spacing: 2

                ArrowGroup {}

                Repeater {
                    id: trackRepeater
                    model: DesktopRowModel { items: page.songs }

                    delegate: MusicTrackRow {
                        readonly property var song: JSON.parse(model.json)
                        objectName: "musicAlbumTrack-" + index
                        width: tracks.width
                        selection: page.selection
                        compact: true
                        songData: song
                        client: page.client
                        controller: page.controller
                        router: page.router
                        auth: page.auth
                        numberText: String(song.track !== undefined && song.track !== null ? song.track : index + 1)
                        title: String(song.title || "Unknown")
                        subtitle: song.artistName && song.artistName !== page.artistName ? String(song.artistName) : ""
                        durationText: song.lengthText
                        available: song.available !== false
                        badgeText: song.available === false ? "Unavailable" : ""
                        onActivated: page.playFrom(index)
                    }
                }
            }
        }
    }

    MusicSelectionBar {
        id: selectionBar
        selection: selection
        anchors.bottom: parent.bottom
        anchors.bottomMargin: 12
        x: 24
        width: parent.width - 48
    }
}
