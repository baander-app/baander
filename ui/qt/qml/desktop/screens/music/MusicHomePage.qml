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
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property string routeName: "music.home"
    property string title: "Music"
    property string subtitle: "Recently played, new music and playlists."

    readonly property var forYouSongs: forYouRead.rows.filter(entry => entry.song && entry.song.public_id)
    readonly property var recentPlays: recentRead.rows.filter(entry => entry.songTitle || entry.albumTitle)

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

    function forYouSong(entry) {
        return {
            publicId: String(entry.song.public_id),
            title: String(entry.song.title || "Unknown"),
            albumId: String(entry.song.album_id || ""),
            length: entry.song.length,
            available: entry.song.available === true
        };
    }

    function recentSong(entry) {
        return {
            publicId: String(entry.songPublicId || ""),
            title: String(entry.songTitle || ""),
            artistName: String(entry.artistName || ""),
            albumName: String(entry.albumTitle || ""),
            albumId: String(entry.albumPublicId || ""),
            coverImage: entry.coverImage,
            available: entry.songAvailable !== false
        };
    }

    function recentAlbum(entry) {
        return {
            publicId: String(entry.albumPublicId || ""),
            title: String(entry.albumTitle || ""),
            artists: entry.artistName ? [{ name: String(entry.artistName) }] : [],
            coverImage: entry.coverImage
        };
    }

    DesktopLiveRead {
        id: starredRead
        api: page.api
        path: "/api/radio/starred"
        families: ["radio"]
        failure: "Your starred stations could not be loaded."
        Component.onCompleted: load()
    }

    RadioStations {
        id: stations
        api: page.api
        ids: starredRead.value !== null ? starredRead.rows.map(row => String(row.stationId)) : null
    }

    DesktopLiveRead {
        id: forYouRead
        api: page.api
        path: "/api/recommendations/for-you"
        query: ({ limit: 12 })
        families: ["recommendations"]
        failure: "Recommendations could not be loaded."
        Component.onCompleted: load()
    }

    DesktopLiveRead {
        id: recentRead
        api: page.api
        path: "/api/activity/history"
        query: ({ limit: 10, offset: 0 })
        families: ["activity"]
        failure: "Recently played music could not be loaded."
        Component.onCompleted: load()
    }

    DesktopLiveRead {
        id: addedRead
        api: page.api
        path: "/api/albums/"
        query: ({ page: 1, limit: 8, sort: "added", order: "desc" })
        families: ["catalog"]
        failure: "Recently added albums could not be loaded."
        Component.onCompleted: load()
    }

    DesktopLiveRead {
        id: playlistRead
        api: page.api
        path: "/api/playlists/"
        query: ({ limit: 100, offset: 0 })
        families: ["playlists"]
        failure: "Playlists could not be loaded."
        Component.onCompleted: load()
    }

    DesktopLiveRead {
        id: albumRead
        api: page.api
        path: "/api/albums/"
        query: ({ page: 1, limit: 16, sort: "title", order: "asc" })
        families: ["catalog"]
        failure: "Albums could not be loaded."
        Component.onCompleted: load()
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
                    if (starredRead.errorMessage.length > 0) starredRead.load();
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
                items: page.forYouSongs
                keyField: "target_id"
                loading: forYouRead.loading
                errorMessage: forYouRead.errorMessage
                onRetryRequested: forYouRead.load()
                delegate: MusicCoverCard {
                    id: forYouCard
                    readonly property var entry: JSON.parse(model.json)
                    readonly property string positionKey: "forYou-" + entry.song.public_id
                    objectName: "musicHomeSuggestion-" + index
                    width: 164
                    height: implicitHeight
                    contextKind: "song"
                    contextItem: page.forYouSong(entry)
                    api: page.api
                    controller: page.controller
                    router: page.router
                    auth: page.auth
                    title: contextItem.title
                    subtitle: String(entry.explanation || "Recommended for you")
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
                onRetryRequested: recentRead.load()
                delegate: MusicCoverCard {
                    readonly property var entry: JSON.parse(model.json)
                    readonly property var song: page.recentSong(entry)
                    readonly property string positionKey: "recent-" + entry.publicId
                    objectName: "musicHomeRecent-" + index
                    width: 164
                    height: implicitHeight
                    contextKind: song.publicId.length > 0 ? "song" : "album"
                    contextItem: song.publicId.length > 0 ? song : page.recentAlbum(entry)
                    selectKind: song.albumId.length > 0 ? "album" : contextKind
                    selectId: song.albumId || song.publicId
                    api: page.api
                    controller: page.controller
                    router: page.router
                    auth: page.auth
                    title: song.title || song.albumName
                    subtitle: song.artistName || song.albumName
                    subtitle2: song.artistName.length > 0 ? song.albumName : ""
                    artworkSource: song.coverImage && song.coverImage.url ? String(song.coverImage.url) : ""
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
                onRetryRequested: addedRead.load()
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
                onRetryRequested: playlistRead.load()
                delegate: MusicCoverCard {
                    readonly property var playlist: JSON.parse(model.json)
                    readonly property string positionKey: "playlist-" + playlist.publicId
                    objectName: "musicHomePlaylist-" + index
                    width: 164
                    height: implicitHeight
                    title: String(playlist.name || "Playlist")
                    subtitle: playlist.description
                        || (playlist.songCount === 1 ? "1 song" : (playlist.songCount || 0) + " songs")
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
                onRetryRequested: albumRead.load()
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
            api: page.api
            controller: page.controller
            router: page.router
            auth: page.auth
        }
    }

    Connections {
        target: DesktopSelection
        function onSaved(kind, item) {
            if (kind !== "album") return;
            for (const read of [addedRead, albumRead]) read.merge(item);
        }
    }
}
