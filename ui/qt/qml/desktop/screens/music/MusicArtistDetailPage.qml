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
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.artist"
    property string title: "Artist"
    property string subtitle: "Artist details, albums songs and playback actions."

    readonly property string publicId: page.param("publicId")
    readonly property var artist: artistRead.value || ({})
    readonly property string artistName: String(page.artist.name || "Artist")
    readonly property string artworkUrl: page.artist.coverImage && page.artist.coverImage.url
        ? String(page.artist.coverImage.url) : ""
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

    Component.onCompleted: {
        artistRead.load();
        albumsRead.load();
        personRead.load();
    }

    Connections {
        target: DesktopSelection
        function onSaved(kind, item) {
            if (kind === "album") albumsRead.merge(item);
            else if (kind === "artist" && item.publicId === page.publicId && artistRead.value !== null) {
                artistRead.show(Object.assign({}, page.artist, item), artistRead.meta);
            }
        }
    }

    DesktopLiveRead {
        id: artistRead
        api: page.api
        path: page.publicId.length > 0 ? "/api/artists/" + encodeURIComponent(page.publicId) : ""
        families: ["catalog"]
        failure: "Could not load the artist."
    }

    DesktopPagedRead {
        id: albumsRead
        api: page.api
        path: "/api/albums/"
        query: ({ artistId: page.publicId, sort: "title", order: "asc" })
        limit: 24
        families: ["catalog"]
        failure: "Could not load the artist's albums."
        moreFailure: "Could not load more albums."
    }

    // Most artists have no person, and the page is complete without the link.
    DesktopLiveRead {
        id: personRead
        api: page.api
        path: page.publicId.length > 0 ? "/api/artists/" + encodeURIComponent(page.publicId) + "/person" : ""
        families: ["catalog"]
        sampleInterval: 30000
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
            api: page.api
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
