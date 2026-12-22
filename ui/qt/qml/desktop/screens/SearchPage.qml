import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Global search page with movie/people/franchise/collection results (`GET /api/movies/search`)
 * and music results (`GET /api/albums/`, `/api/artists/`, `/api/songs/`) by query and scope. A song
 * result plays with the other song results queued behind it.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var api: typeof desktopApi !== "undefined" ? desktopApi : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "search"
    property bool selfNavigating: false
    property string title: "Search"

    property string queryText: ""
    property string scope: "all"
    readonly property var movieResults: Object.assign({ movies: [], people: [], franchises: [], collections: [] },
                                                      moviesRead.value)
    readonly property alias moviesLoading: moviesRead.loading
    readonly property alias moviesError: moviesRead.errorMessage
    readonly property alias musicAlbums: albumsRead.rows
    readonly property alias musicArtists: artistsRead.rows
    readonly property alias musicSongs: songsRead.rows
    readonly property bool musicLoading: albumsRead.loading || artistsRead.loading || songsRead.loading
    readonly property string musicError: albumsRead.errorMessage || artistsRead.errorMessage || songsRead.errorMessage

    readonly property string activeMedia: root.router && root.router.mediaMode
        ? String(root.router.mediaMode) : "music"
    readonly property bool includesMovies: root.scope === "movies" || root.scope === "all"
    readonly property bool includesMusic: root.scope !== "movies"
    readonly property bool hasMovieResults: root.movieResults.movies.length > 0
        || root.movieResults.people.length > 0 || root.movieResults.franchises.length > 0
        || root.movieResults.collections.length > 0
    readonly property bool hasMusicResults: root.musicAlbums.length > 0
        || root.musicArtists.length > 0 || root.musicSongs.length > 0
    readonly property bool moviesEmpty: root.queryText.length > 0 && root.includesMovies
        && !root.moviesLoading && root.moviesError.length === 0 && !root.hasMovieResults
    readonly property bool musicEmpty: root.queryText.length > 0 && root.includesMusic
        && !root.musicLoading && root.musicError.length === 0 && !root.hasMusicResults
    readonly property string movieEmptyText: "No movie results for “" + root.queryText + "”."
    readonly property string musicEmptyText: "No results for “" + root.queryText + "”."
    readonly property string toggleLabel: root.scope === "all"
        ? "All media · Switch to " + root.activeMedia
        : root.capitalize(root.scope) + " · Switch to all"
    readonly property string promptText: root.scope === "movies"
        ? "Search movies, people, franchises, and your collections." : "Search your library."
    readonly property string fieldPlaceholder: root.scope === "movies" ? "Search movies" : "Search library"

    readonly property alias searchField: searchFieldItem
    readonly property alias scopeButton: scopeButtonItem
    readonly property alias promptState: promptStateItem
    readonly property alias moviesStateView: moviesStateViewItem
    readonly property alias musicStateView: musicStateViewItem
    readonly property alias movieRepeater: movieRepeaterItem
    readonly property alias peopleRepeater: peopleRepeaterItem
    readonly property alias franchiseRepeater: franchiseRepeaterItem
    readonly property alias collectionRepeater: collectionRepeaterItem
    readonly property alias albumRepeater: albumRepeaterItem
    readonly property alias artistRepeater: artistRepeaterItem
    readonly property alias songRepeater: songRepeaterItem
    readonly property alias addDialog: addDialogItem

    focus: false
    activeFocusOnTab: true
    anchors.fill: parent

    function param(name) {
        if (!root.params || root.params[name] === undefined) return "";
        return String(root.params[name]);
    }

    function focusInitial() { root.forceActiveFocus(); }

    function encode(value) {
        return encodeURIComponent(String(value === undefined || value === null ? "" : value));
    }

    function capitalize(value) {
        const text = String(value || "");
        return text.length > 0 ? text.charAt(0).toUpperCase() + text.slice(1) : text;
    }

    function queryParam(name, fallback) {
        const source = root.router && root.router.query ? root.router.query : root.params;
        if (source && source[name] !== undefined && source[name] !== null) return String(source[name]);
        return fallback;
    }

    function navigate(path) {
        if (!root.router || typeof root.router.navigate !== "function") return;
        root.selfNavigating = true;
        try { root.router.navigate(path); } finally { root.selfNavigating = false; }
    }

    function buildPath() {
        const parts = [];
        if (root.queryText.length > 0) parts.push("q=" + root.encode(root.queryText));
        parts.push("scope=" + root.encode(root.scope));
        return "/search?" + parts.join("&");
    }

    function readQuery() {
        root.queryText = root.queryParam("q", "");
        const explicitScope = root.queryParam("scope", "");
        if (explicitScope.length > 0) root.scope = explicitScope;
        else root.scope = root.activeMedia === "movies" ? "movies" : "all";
        if (root.searchField) root.searchField.text = root.queryText;
    }

    function load() {
        root.readQuery();
        moviesRead.load();
        root.loadMusic();
    }

    function loadMusic() {
        albumsRead.load();
        artistsRead.load();
        songsRead.load();
    }

    function submitSearch() {
        root.queryText = root.searchField.text.trim();
        root.navigate(root.buildPath());
        root.load();
    }

    function toggleScope() {
        root.scope = root.scope === "all" ? root.activeMedia : "all";
        root.navigate(root.buildPath());
        root.load();
    }

    function openFranchise(franchise) {
        if (!franchise) return;
        root.navigate("/movies/franchises/" + root.encode(franchise.collectionId));
    }

    function openCollection(collection) {
        if (!collection) return;
        root.navigate("/movies/collections/" + root.encode(collection.publicId));
    }

    function openAlbum(album) {
        if (!album) return;
        root.navigate("/music/albums/" + root.encode(album.publicId));
    }

    function openArtist(artist) {
        if (!artist) return;
        root.navigate("/music/artists/" + root.encode(artist.publicId));
    }

    /** Plays the song with every available result as its queue; an unavailable one opens its page. */
    function playSong(index) {
        const song = root.musicSongs[index];
        if (song.available === false) {
            root.navigate("/music/songs/" + root.encode(song.publicId));
        } else if (!player.playSongFromList("search:" + root.queryText, "Search: " + root.queryText,
                                            root.musicSongs, index, {})) {
            DesktopToasts.error(player.lastError);
        }
    }

    function albumArtist(album) {
        if (!album || !album.artists || album.artists.length === 0) return "";
        return album.artists[0] && album.artists[0].name ? String(album.artists[0].name) : "";
    }

    function coverOf(item) {
        return item.coverImage && item.coverImage.url ? String(item.coverImage.url) : "";
    }

    function formatDuration(seconds) {
        const value = Number(seconds);
        if (!isFinite(value) || value <= 0) return "";
        const total = Math.round(value);
        const minutes = Math.floor(total / 60);
        const secs = total % 60;
        return minutes + ":" + (secs < 10 ? "0" + secs : String(secs));
    }

    function movieCountText(item) {
        const count = Number(item && (item.count !== undefined ? item.count : item.movieCount)) || 0;
        return count + (count === 1 ? " movie" : " movies");
    }

    Component.onCompleted: root.load()

    DesktopLiveRead {
        id: moviesRead
        api: root.api
        path: root.queryText.length > 0 && root.includesMovies ? "/api/movies/search" : ""
        query: ({ q: root.queryText })
        failure: "Could not search movies. Try again."
        families: ["catalog"]
        sampleInterval: 30000
    }

    DesktopLiveRead {
        id: albumsRead
        api: root.api
        path: root.queryText.length > 0 && root.includesMusic ? "/api/albums/" : ""
        query: ({ q: root.queryText, limit: 20 })
        failure: "Could not search music. Try again."
        families: ["catalog"]
    }

    DesktopLiveRead {
        id: artistsRead
        api: root.api
        path: root.queryText.length > 0 && root.includesMusic ? "/api/artists/" : ""
        query: ({ q: root.queryText, limit: 20 })
        failure: "Could not search music. Try again."
        families: ["catalog"]
    }

    DesktopLiveRead {
        id: songsRead
        api: root.api
        path: root.queryText.length > 0 && root.includesMusic ? "/api/songs/" : ""
        query: ({ q: root.queryText, limit: 20 })
        failure: "Could not search music. Try again."
        families: ["catalog"]
    }

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() { if (root.selfNavigating) return; root.load(); }
    }

    MusicPlayer {
        id: player
        controller: root.controller
        api: root.api
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !root.moviesLoading && !root.musicLoading

        Column {
            x: 28
            y: 24
            width: Math.max(0, parent.width - 56)
            spacing: 18

            Column {
                width: parent.width
                spacing: 10

                RowLayout {
                    id: searchHeaderRow
                    objectName: "searchHeaderRow"
                    width: parent.width
                    spacing: 12

                    DesktopText {
                        Layout.alignment: Qt.AlignVCenter
                        text: "Search"
                        typeRole: DesktopTheme.text.hero
                        color: DesktopTheme.color.foreground
                    }

                    DesktopTextField {
                        id: searchFieldItem
                        objectName: "searchQueryField"
                        Layout.fillWidth: true
                        Layout.minimumWidth: 120
                        Layout.maximumWidth: 420
                        Layout.alignment: Qt.AlignVCenter
                        placeholderText: root.fieldPlaceholder
                        onAccepted: root.submitSearch()
                    }
                }

                Flow {
                    id: searchHeaderActions
                    objectName: "searchHeaderActions"
                    width: parent.width
                    spacing: 8

                    DesktopButton {
                        objectName: "searchSubmitButton"
                        text: "Search"
                        iconName: "search"
                        variant: "secondary"
                        size: "sm"
                        onClicked: root.submitSearch()
                    }

                    DesktopButton {
                        id: scopeButtonItem
                        objectName: "searchScopeToggle"
                        text: root.toggleLabel
                        variant: "ghost"
                        size: "sm"
                        onClicked: root.toggleScope()
                    }
                }
            }

            DesktopEmptyState {
                id: promptStateItem
                objectName: "searchPrompt"
                width: parent.width
                visible: root.queryText.length === 0
                iconName: "search"
                title: "Search"
                description: root.promptText
            }

            Column {
                width: parent.width
                spacing: 14
                visible: root.queryText.length > 0 && root.includesMovies

                MediaStateView {
                    id: moviesStateViewItem
                    width: parent.width
                    loading: root.moviesLoading
                    errorMessage: root.moviesError
                    empty: root.moviesEmpty
                    emptyTitle: "Movies"
                    emptyDescription: root.movieEmptyText
                    loadingText: "Searching movies…"
                    onRetryRequested: moviesRead.load()
                }

                Column {
                    width: parent.width
                    spacing: 10
                    visible: !root.moviesLoading && root.moviesError.length === 0
                        && root.movieResults.movies.length > 0

                    RowLayout {
                        width: parent.width
                        spacing: 8

                        DesktopText {
                            Layout.fillWidth: true
                            text: "Movies"
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.foreground
                        }

                        DesktopButton {
                            objectName: "searchAllMoviesLink"
                            text: "All matching movies"
                            variant: "link"
                            size: "sm"
                            onClicked: root.navigate("/movies/browse?q=" + root.encode(root.queryText))
                        }
                    }

                    Flow {
                        width: parent.width
                        spacing: 16

                        Repeater {
                            id: movieRepeaterItem
                            model: DesktopRowModel { items: root.movieResults.movies }
                            delegate: DesktopMovieCard {
                                positionKey: "movie:" + movieId
                                movie: JSON.parse(model.json)
                                api: root.api
                                controller: root.controller
                                router: root.router
                                auth: root.auth
                                onChanged: moviesRead.refresh()
                                onAddToCollectionRequested: function(movie) {
                                    addDialog.openFor(movie.publicId, movie.title);
                                }
                            }
                        }
                    }
                }

                Column {
                    width: parent.width
                    spacing: 10
                    visible: !root.moviesLoading && root.moviesError.length === 0
                        && root.movieResults.people.length > 0

                    RowLayout {
                        width: parent.width
                        spacing: 8

                        DesktopText {
                            Layout.fillWidth: true
                            text: "People"
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.foreground
                        }

                        DesktopButton {
                            objectName: "searchAllPeopleLink"
                            text: "All matching people"
                            variant: "link"
                            size: "sm"
                            onClicked: root.navigate("/movies/people?q=" + root.encode(root.queryText))
                        }
                    }

                    Flow {
                        width: parent.width
                        spacing: 14

                        Repeater {
                            id: peopleRepeaterItem
                            model: DesktopRowModel { items: root.movieResults.people }
                            delegate: DesktopPersonCard {
                                positionKey: "person:" + personId
                                person: JSON.parse(model.json)
                                router: root.router
                                routePrefix: "/people/"
                                subtitle: root.movieCountText(person)
                            }
                        }
                    }
                }

                Column {
                    width: parent.width
                    spacing: 10
                    visible: !root.moviesLoading && root.moviesError.length === 0
                        && root.movieResults.franchises.length > 0

                    RowLayout {
                        width: parent.width
                        spacing: 8

                        DesktopText {
                            Layout.fillWidth: true
                            text: "Franchises"
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.foreground
                        }

                        DesktopButton {
                            objectName: "searchAllFranchisesLink"
                            text: "All matching franchises"
                            variant: "link"
                            size: "sm"
                            onClicked: root.navigate("/movies/collections?q="
                                + root.encode(root.queryText) + "&section=franchises")
                        }
                    }

                    Flow {
                        width: parent.width
                        spacing: 10

                        Repeater {
                            id: franchiseRepeaterItem
                            model: DesktopRowModel { items: root.movieResults.franchises; keyField: "collectionId" }
                            delegate: DesktopButton {
                                readonly property var franchise: JSON.parse(model.json)
                                readonly property string positionKey: "franchise:" + franchise.collectionId
                                text: franchise.name + " · " + root.movieCountText(franchise)
                                variant: "secondary"
                                size: "sm"
                                onClicked: root.openFranchise(franchise)
                            }
                        }
                    }
                }

                Column {
                    width: parent.width
                    spacing: 10
                    visible: !root.moviesLoading && root.moviesError.length === 0
                        && root.movieResults.collections.length > 0

                    RowLayout {
                        width: parent.width
                        spacing: 8

                        DesktopText {
                            Layout.fillWidth: true
                            text: "Your collections"
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.foreground
                        }

                        DesktopButton {
                            objectName: "searchAllCollectionsLink"
                            text: "All matching collections"
                            variant: "link"
                            size: "sm"
                            onClicked: root.navigate("/movies/collections?q=" + root.encode(root.queryText))
                        }
                    }

                    Flow {
                        width: parent.width
                        spacing: 10

                        Repeater {
                            id: collectionRepeaterItem
                            model: DesktopRowModel { items: root.movieResults.collections }
                            delegate: DesktopButton {
                                readonly property var collection: JSON.parse(model.json)
                                readonly property string positionKey: "collection:" + collection.publicId
                                text: collection.name + " · " + root.movieCountText(collection)
                                variant: "secondary"
                                size: "sm"
                                onClicked: root.openCollection(collection)
                            }
                        }
                    }
                }
            }

            Column {
                width: parent.width
                spacing: 14
                visible: root.queryText.length > 0 && root.includesMusic

                MediaStateView {
                    id: musicStateViewItem
                    width: parent.width
                    loading: root.musicLoading
                    errorMessage: root.musicError
                    empty: root.musicEmpty
                    emptyTitle: "Music"
                    emptyDescription: root.musicEmptyText
                    loadingText: "Searching music…"
                    onRetryRequested: root.loadMusic()
                }

                Column {
                    width: parent.width
                    spacing: 10
                    visible: root.musicArtists.length > 0

                    DesktopText {
                        text: "Artists"
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                    }

                    Flow {
                        width: parent.width
                        spacing: 16

                        Repeater {
                            id: artistRepeaterItem
                            model: DesktopRowModel { items: root.musicArtists }
                            delegate: MusicCoverCard {
                                readonly property var artist: JSON.parse(model.json)
                                readonly property string positionKey: "artist:" + String(artist.publicId)
                                width: 140
                                height: implicitHeight
                                contextKind: "artist"
                                contextItem: artist
                                api: root.api
                                controller: root.controller
                                router: root.router
                                auth: root.auth
                                title: String(artist.name || "Unknown artist")
                                artworkSource: root.coverOf(artist)
                                iconName: "artists"
                                onActivated: root.openArtist(artist)
                            }
                        }
                    }
                }

                Column {
                    width: parent.width
                    spacing: 10
                    visible: root.musicAlbums.length > 0

                    DesktopText {
                        text: "Albums"
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                    }

                    Flow {
                        width: parent.width
                        spacing: 16

                        Repeater {
                            id: albumRepeaterItem
                            model: DesktopRowModel { items: root.musicAlbums }
                            delegate: MusicCoverCard {
                                readonly property var album: JSON.parse(model.json)
                                readonly property string positionKey: "album:" + String(album.publicId)
                                width: 168
                                height: implicitHeight
                                contextKind: "album"
                                contextItem: album
                                api: root.api
                                controller: root.controller
                                router: root.router
                                auth: root.auth
                                title: String(album.title || "Untitled")
                                subtitle: root.albumArtist(album)
                                artworkSource: root.coverOf(album)
                                iconName: "albums"
                                onActivated: root.openAlbum(album)
                            }
                        }
                    }
                }

                Column {
                    width: parent.width
                    spacing: 8
                    visible: root.musicSongs.length > 0

                    DesktopText {
                        text: "Songs"
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                    }

                    Column {
                        width: parent.width
                        spacing: 2

                        Repeater {
                            id: songRepeaterItem
                            model: DesktopRowModel { items: root.musicSongs }
                            delegate: MusicTrackRow {
                                readonly property var song: JSON.parse(model.json)
                                readonly property string positionKey: "song:" + String(song.publicId)
                                width: parent.width
                                title: String(song.title || "Untitled")
                                subtitle: String(song.artistName || song.albumName || "")
                                artworkSource: String(song.artworkUrl || "")
                                durationText: root.formatDuration(song.length)
                                badgeText: song.available === false ? "Unavailable" : ""
                                available: song.available !== false
                                songData: song
                                api: root.api
                                controller: root.controller
                                router: root.router
                                auth: root.auth
                                onActivated: root.playSong(index)
                            }
                        }
                    }
                }
            }

            Item { width: 1; height: 24 }
        }
    }

    DesktopAddToCollectionDialog {
        id: addDialogItem
        api: root.api
        onCreateCollectionRequested: root.navigate("/movies/collections")
    }
}
