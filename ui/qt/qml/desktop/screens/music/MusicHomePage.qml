import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The start page of music: starred stations, suggestions, recent plays, new albums and playlists, each on its own. */
FocusScope {
    id: page
    objectName: "musicHomePage"
    anchors.fill: parent
    property var controller: typeof appController !== "undefined" ? appController : null
    property var router: null
    property var params: ({})
    property string route: ""
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.home"
    property string title: "Music"
    property string subtitle: "Recently played, new music and playlists."

    readonly property var recentPlays: recentRead.rows.filter(entry => entry.title.length > 0)

    readonly property alias radioRow: radioRow
    readonly property alias forYouRow: forYouRow
    readonly property alias recentRow: recentRow
    readonly property alias addedRow: addedRow
    readonly property alias playlistRow: playlistRow
    readonly property alias albumRow: albumRow
    readonly property alias stateView: stateView
    readonly property alias contentScroll: contentScroll
    readonly property bool loading: radioRow.loading || [forYouRead, recentRead, addedRead, playlistRead, albumRead]
        .some(read => read.loading)
    readonly property bool empty: ![radioRow, forYouRow, recentRow, addedRow, playlistRow, albumRow].some(row => row.shown)

    function param(name) {
        return page.params && page.params[name] !== undefined ? String(page.params[name]) : "";
    }

    function focusInitial() { page.forceActiveFocus(); }

    ClientRead {
        id: starredRead
        client: page.client
        name: "radio.starred"
    }

    RadioStations {
        id: stations
        api: page.api
        ids: starredRead.loading || starredRead.errorMessage.length > 0 ? null : starredRead.rows.map(row => String(row.stationId))
    }

    ClientRead {
        id: forYouRead
        client: page.client
        name: "recommendations.forYou"
        parameters: ({ limit: 12 })
    }

    ClientRead {
        id: recentRead
        client: page.client
        name: "activity.history"
        parameters: ({ limit: 10 })
    }

    ClientRead {
        id: addedRead
        client: page.client
        name: "library.albums"
        parameters: ({ limit: 8, sort: "added", order: "desc" })
    }

    ClientRead {
        id: playlistRead
        client: page.client
        name: "library.playlists"
        parameters: ({ limit: 100 })
    }

    ClientRead {
        id: albumRead
        client: page.client
        name: "library.albums"
        parameters: ({ limit: 16, sort: "title", order: "asc" })
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    MusicStatePanel {
        id: stateView
        anchors.fill: parent
        anchors.margins: 24
        visible: page.empty
        state: "empty"
        emptyTitle: "Your library is empty"
        emptyDescription: "Add your music library to get started."
    }

    DesktopPageScrollArea {
        id: contentScroll
        anchors.fill: parent
        router: page.router
        ready: !page.loading
        visible: !page.empty

        Column {
            id: content
            x: 24
            y: 24
            width: Math.max(0, contentScroll.availableWidth - 48)
            spacing: 32
            bottomPadding: 24

            MusicPageHeader {
                width: parent.width
                title: page.title
                subtitle: page.subtitle

                DesktopButton {
                    text: "Albums"
                    size: "sm"
                    variant: "secondary"
                    onClicked: page.router.navigate("/music/albums")
                }
            }

            MusicHomeRow {
                id: radioRow
                objectName: "musicHomeRow-radio"
                width: parent.width
                title: "Radio Stations"
                route: "/music/radio"
                router: page.router
                items: stations.rows
                loading: starredRead.loading || stations.loading
                errorMessage: starredRead.errorMessage || stations.errorMessage
                onRetryRequested: {
                    if (starredRead.errorMessage.length > 0) starredRead.retry();
                    else stations.load();
                }
                delegate: MusicCoverCard {
                    readonly property var station: JSON.parse(model.json)
                    readonly property string positionKey: "radio-" + station.publicId
                    objectName: "musicHomeStation-" + index
                    width: 164
                    height: implicitHeight
                    title: String(station.name || "Unknown station")
                    subtitle: DesktopRadio.describe(station)
                    artworkSource: String(station.logo || "")
                    iconName: "radio"
                    marked: DesktopRadio.stationId === station.publicId
                    badgeText: marked ? DesktopRadio.statusText : ""
                    onActivated: DesktopRadio.play(station)
                }
            }

            MusicHomeRow {
                id: forYouRow
                objectName: "musicHomeRow-forYou"
                width: parent.width
                title: "For You"
                route: "/music/browse?view=discover"
                router: page.router
                items: forYouRead.rows
                keyField: "target_id"
                loading: forYouRead.loading
                errorMessage: forYouRead.errorMessage
                onRetryRequested: forYouRead.retry()
                delegate: MusicCoverCard {
                    id: forYouCard
                    readonly property var entry: JSON.parse(model.json)
                    readonly property string positionKey: "forYou-" + entry.song.publicId
                    objectName: "musicHomeSuggestion-" + index
                    width: 164
                    height: implicitHeight
                    contextKind: "song"
                    contextItem: entry.song
                    client: page.client
                    api: page.api
                    controller: page.controller
                    router: page.router
                    auth: page.auth
                    title: contextItem.title
                    subtitle: entry.explanation
                    iconName: "sparkles"
                    dimmed: !contextItem.available
                    badgeText: dimmed ? "Unavailable" : ""
                    onActivated: forYouCard.contextMenu.play("song", contextItem)
                }
            }

            MusicHomeRow {
                id: recentRow
                objectName: "musicHomeRow-recent"
                width: parent.width
                title: "Recently Played"
                route: "/music/browse?view=activity"
                router: page.router
                items: page.recentPlays
                loading: recentRead.loading
                errorMessage: recentRead.errorMessage
                onRetryRequested: recentRead.retry()
                delegate: MusicCoverCard {
                    readonly property var entry: JSON.parse(model.json)
                    readonly property var song: entry.song
                    readonly property string positionKey: "recent-" + entry.publicId
                    objectName: "musicHomeRecent-" + index
                    width: 164
                    height: implicitHeight
                    contextKind: song.publicId.length > 0 ? "song" : "album"
                    contextItem: song.publicId.length > 0 ? song : entry.album
                    selectKind: song.albumId.length > 0 ? "album" : contextKind
                    selectId: song.albumId || song.publicId
                    client: page.client
                    api: page.api
                    controller: page.controller
                    router: page.router
                    auth: page.auth
                    title: entry.title
                    subtitle: song.artistName || song.albumName
                    subtitle2: song.artistName.length > 0 ? song.albumName : ""
                    artworkSource: entry.album.artworkUrl
                    iconName: "albums"
                    dimmed: !song.available
                    badgeText: song.available ? "" : "Unavailable"
                    onActivated: page.router.navigate("/music/" + selectKind + "s/" + encodeURIComponent(selectId))
                }
            }

            MusicHomeRow {
                id: addedRow
                objectName: "musicHomeRow-added"
                width: parent.width
                title: "Recently Added"
                route: "/music/albums"
                router: page.router
                items: addedRead.rows
                loading: addedRead.loading
                errorMessage: addedRead.errorMessage
                onRetryRequested: addedRead.retry()
                delegate: albumCard
            }

            MusicHomeRow {
                id: playlistRow
                objectName: "musicHomeRow-playlists"
                width: parent.width
                title: "Playlists"
                route: "/music/playlists"
                router: page.router
                items: playlistRead.rows
                loading: playlistRead.loading
                errorMessage: playlistRead.errorMessage
                onRetryRequested: playlistRead.retry()
                delegate: MusicCoverCard {
                    readonly property var playlist: JSON.parse(model.json)
                    readonly property string positionKey: "playlist-" + playlist.publicId
                    objectName: "musicHomePlaylist-" + index
                    width: 164
                    height: implicitHeight
                    title: String(playlist.name || "Playlist")
                    subtitle: playlist.description || playlist.songsText
                    iconName: "playlists"
                    badgeText: playlist.isSmart === true ? "Smart" : ""
                    onActivated: page.router.navigate("/music/playlists/" + encodeURIComponent(playlist.publicId))
                }
            }

            MusicHomeRow {
                id: albumRow
                objectName: "musicHomeRow-albums"
                width: parent.width
                title: "Albums"
                route: "/music/albums"
                router: page.router
                items: albumRead.rows
                loading: albumRead.loading
                errorMessage: albumRead.errorMessage
                onRetryRequested: albumRead.retry()
                delegate: albumCard
            }
        }
    }

    Component {
        id: albumCard
        MusicCatalogCard {
            width: 164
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

    Connections {
        target: DesktopSelection
        function onSaved(kind) {
            if (kind !== "album") return;
            for (const read of [addedRead, albumRead]) read.refresh();
        }
    }
}
