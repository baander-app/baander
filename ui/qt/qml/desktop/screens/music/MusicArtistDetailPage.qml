import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** An artist with their albums, and a way to the person behind the name when the server knows them. */
FocusScope {
    id: page
    objectName: "musicArtistDetailPage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.artist"
    property string title: "Artist"
    property string subtitle: "Artist details, albums songs and playback actions."

    readonly property string publicId: page.param("publicId")
    readonly property var artist: artistRead.value || ({})
    readonly property string artistName: String(page.artist.name || "Artist")
    readonly property string artworkUrl: String(page.artist.artworkUrl || "")
    readonly property string metaLine: {
        const count = albumsRead.total === 0 ? "" : (albumsRead.total === 1 ? "1 album" : albumsRead.total + " albums");
        return [page.artist.disambiguation, page.artist.type, page.artist.country, count].filter(part => part).join(" · ");
    }
    readonly property string personId: personRead.value !== null ? String(personRead.value.publicId || "") : ""

    readonly property alias read: artistRead
    readonly property alias albumsRead: albumsRead
    readonly property alias header: header
    readonly property alias headerMenu: headerMenu
    readonly property alias playButton: playButton
    readonly property alias shuffleButton: shuffleButton
    readonly property alias loveButton: loveButton
    readonly property alias personLink: personLink
    readonly property alias stateView: stateView
    readonly property alias albumCards: albumCards
    readonly property alias loadMore: loadMore
    readonly property alias contentScroll: contentScroll

    function param(name) {
        return page.params && page.params[name] !== undefined ? String(page.params[name]) : "";
    }

    function focusInitial() {
        if (stateView.visible) stateView.focusInitial();
        else page.forceActiveFocus();
    }

    function goBack() {
        if (page.router.canGoBack === true) page.router.back();
        else page.router.navigate("/music/artists");
    }

    Connections {
        target: DesktopSelection
        function onSaved(kind) {
            if (kind === "album") albumsRead.refresh();
            else if (kind === "artist") artistRead.refresh();
        }
    }

    ClientRead {
        id: artistRead
        client: page.client
        name: page.publicId.length > 0 ? "library.artist" : ""
        parameters: ({ publicId: page.publicId })
    }

    ClientRead {
        id: albumsRead
        client: page.client
        name: page.publicId.length > 0 ? "library.albums" : ""
        parameters: ({ artistId: page.publicId, sort: "title", order: "asc", limit: 24 })
    }

    // Most artists have no person, and the page is complete without the link.
    ClientRead {
        id: personRead
        client: page.client
        name: page.publicId.length > 0 ? "library.artistPerson" : ""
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
        read: artistRead
        empty: artistRead.value === null
        loadingText: "Loading artist…"
        emptyTitle: "Artist not found"
    }

    MusicPageHeader {
        id: header
        x: 24
        y: 24
        width: parent.width - 48
        visible: !stateView.visible
        backVisible: true
        title: page.artistName
        subtitle: page.metaLine
        onBackRequested: page.goBack()
        onMenuRequested: (x, y) => headerMenu.openFor(x, y, "artist", page.artist)

        DesktopButton {
            id: playButton
            objectName: "musicArtistPlay"
            text: "Play"
            iconName: "play"
            size: "sm"
            variant: "primary"
            onClicked: headerMenu.play("artist", page.artist)
        }

        DesktopButton {
            id: shuffleButton
            objectName: "musicArtistShuffle"
            text: "Shuffle"
            iconName: "shuffle"
            size: "sm"
            variant: "secondary"
            onClicked: headerMenu.play("artist", page.artist, true)
        }

        MusicLoveButton {
            id: loveButton
            objectName: "musicArtistLove"
            client: page.client
            kind: "artist"
            publicId: page.publicId
        }

        DesktopButton {
            objectName: "musicArtistEdit"
            visible: page.auth !== null && page.auth.isAdmin === true
            text: "Edit"
            iconName: "edit"
            size: "sm"
            variant: "outline"
            onClicked: DesktopSelection.edit("artist", page.publicId)
        }

        DesktopIconButton {
            id: menuButton
            objectName: "musicArtistMenu"
            iconName: "more"
            tooltip: "Options for " + page.artistName
            size: "iconSm"
            variant: "ghost"
            onClicked: {
                const corner = menuButton.mapToItem(header, 0, menuButton.height + 4);
                headerMenu.openFor(corner.x, corner.y, "artist", page.artist);
            }
        }
    }

    DesktopItemContextMenu {
        id: headerMenu
        objectName: "musicArtistHeaderMenu"
        parent: header
        client: page.client
        api: page.api
        controller: page.controller
        router: page.router
        auth: page.auth
    }

    DesktopPageScrollArea {
        id: contentScroll
        anchors.top: header.bottom
        anchors.topMargin: 12
        anchors.bottom: parent.bottom
        x: 24
        width: parent.width - 48
        visible: !stateView.visible
        router: page.router
        ready: !artistRead.loading && !albumsRead.loading

        Column {
            width: parent.width
            spacing: 16
            bottomPadding: 24

            Row {
                width: parent.width
                spacing: 16

                DesktopArtwork {
                    width: 72
                    height: 72
                    radius: 36
                    source: page.artworkUrl
                    iconName: "artists"
                    iconSize: 30
                }

                Column {
                    width: Math.max(120, parent.width - 88)
                    anchors.verticalCenter: parent.verticalCenter
                    spacing: 4

                    DesktopText {
                        width: parent.width
                        text: page.artistName
                        typeRole: DesktopTheme.text.title
                        color: DesktopTheme.color.foreground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopTextLink {
                        id: personLink
                        objectName: "musicArtistPerson"
                        visible: page.personId.length > 0
                        text: "Person and credits"
                        onClicked: page.router.navigate("/people/" + encodeURIComponent(page.personId))
                    }

                    DesktopText {
                        visible: text.length > 0
                        width: parent.width
                        text: String(page.artist.biography || "")
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        wrapMode: Text.WordWrap
                        elide: Text.ElideRight
                        maximumLineCount: 3
                    }
                }
            }

            Rectangle {
                width: parent.width
                height: 1
                color: DesktopTheme.color.border
            }

            MusicReadState {
                objectName: "musicArtistAlbumsState"
                width: parent.width
                height: 220
                read: albumsRead
                loadingText: "Loading albums…"
                emptyTitle: "No albums for this artist"
            }

            Flow {
                objectName: "musicArtistAlbumsFlow"
                width: parent.width
                spacing: 16
                visible: albumsRead.rows.length > 0

                Repeater {
                    id: albumCards
                    model: DesktopRowModel { items: albumsRead.rows }

                    delegate: MusicCatalogCard {
                        objectName: "musicArtistAlbumCard-" + index
                        kind: "album"
                        item: JSON.parse(model.json)
                        subtitle2: String(item.year || "")
                        client: page.client
                        api: page.api
                        controller: page.controller
                        router: page.router
                        auth: page.auth
                    }
                }
            }

            MusicLoadMore {
                id: loadMore
                width: parent.width
                read: albumsRead
            }
        }
    }
}
