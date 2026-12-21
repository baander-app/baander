import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Global search page with movie/people/franchise/collection results (`GET /api/movies/search`)
 * and music results (`GET /api/albums/`, `/api/artists/`, `/api/songs/`) by query and scope.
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
    property var movieResults: ({ movies: [], people: [], franchises: [], collections: [] })
    property bool moviesLoading: false
    property string moviesError: ""
    property var musicAlbums: []
    property var musicArtists: []
    property var musicSongs: []
    property bool musicLoading: false
    property string musicError: ""
    property int musicPending: 0

    readonly property string activeMedia: root.router && root.router.mediaMode
        ? String(root.router.mediaMode) : "music"
    readonly property bool includesMovies: root.scope === "movies" || root.scope === "all"
    readonly property bool includesMusic: root.scope !== "movies"
    readonly property bool hasMovieResults: root.movieResults
        && ((root.movieResults.movies && root.movieResults.movies.length > 0)
            || (root.movieResults.people && root.movieResults.people.length > 0)
            || (root.movieResults.franchises && root.movieResults.franchises.length > 0)
            || (root.movieResults.collections && root.movieResults.collections.length > 0))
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
        root.movieResults = { movies: [], people: [], franchises: [], collections: [] };
        root.moviesError = "";
        root.moviesLoading = false;
        root.musicAlbums = [];
        root.musicArtists = [];
        root.musicSongs = [];
        root.musicError = "";
        root.musicLoading = false;
        root.musicPending = 0;
        if (root.queryText.length === 0) return;
        if (root.includesMovies) root.loadMovies();
        if (root.includesMusic) root.loadMusic();
    }

    function loadMovies() {
        if (!root.api || typeof root.api.getWithQuery !== "function") {
            root.moviesLoading = false;
            root.moviesError = "";
            return;
        }
        root.moviesLoading = true;
        root.moviesError = "";
        const queryText = root.queryText;
        root.api.getWithQuery("/api/movies/search", { q: queryText }, function(response) {
            if (root.queryText !== queryText) return;
            root.moviesLoading = false;
            if (!response || response.ok !== true) {
                root.moviesError = response && response.error ? String(response.error)
                    : "Could not search movies. Try again.";
                root.movieResults = { movies: [], people: [], franchises: [], collections: [] };
                return;
            }
            const body = response.data || {};
            const data = body.data && typeof body.data === "object" ? body.data : {};
            root.movieResults = {
                movies: Array.isArray(data.movies) ? data.movies : [],
                people: Array.isArray(data.people) ? data.people : [],
                franchises: Array.isArray(data.franchises) ? data.franchises : [],
                collections: Array.isArray(data.collections) ? data.collections : []
            };
            root.moviesError = "";
        });
    }

    function loadMusic() {
        if (!root.api || typeof root.api.getWithQuery !== "function") {
            root.musicLoading = false;
            root.musicError = "";
            return;
        }
        root.musicLoading = true;
        root.musicError = "";
        root.musicPending = 3;
        const queryText = root.queryText;
        const settle = function() {
            root.musicPending -= 1;
            if (root.musicPending <= 0) root.musicLoading = false;
        };
        root.api.getWithQuery("/api/albums/", { q: queryText, limit: 20 }, function(response) {
            if (root.queryText !== queryText) return;
            settle();
            if (response && response.ok === true) {
                const body = response.data || {};
                root.musicAlbums = Array.isArray(body.data) ? body.data : [];
            } else if (root.musicError.length === 0) {
                root.musicError = response && response.error ? String(response.error)
                    : "Could not search music. Try again.";
            }
        });
        root.api.getWithQuery("/api/artists/", { q: queryText, limit: 20 }, function(response) {
            if (root.queryText !== queryText) return;
            settle();
            if (response && response.ok === true) {
                const body = response.data || {};
                root.musicArtists = Array.isArray(body.data) ? body.data : [];
            } else if (root.musicError.length === 0) {
                root.musicError = response && response.error ? String(response.error)
                    : "Could not search music. Try again.";
            }
        });
        root.api.getWithQuery("/api/songs/", { q: queryText, limit: 20 }, function(response) {
            if (root.queryText !== queryText) return;
            settle();
            if (response && response.ok === true) {
                const body = response.data || {};
                root.musicSongs = Array.isArray(body.data) ? body.data : [];
            } else if (root.musicError.length === 0) {
                root.musicError = response && response.error ? String(response.error)
                    : "Could not search music. Try again.";
            }
        });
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

    function retryMovies() { root.loadMovies(); }
    function retryMusic() { root.loadMusic(); }

    function openMovie(movie) {
        if (!movie) return;
        root.navigate("/movies/" + root.encode(movie.publicId));
    }

    function openPerson(person) {
        if (!person) return;
        root.navigate("/people/" + root.encode(person.publicId));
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

    function openSong(song) {
        if (!song) return;
        root.navigate("/music/songs/" + root.encode(song.publicId));
    }

    function albumArtist(album) {
        if (!album || !album.artists || album.artists.length === 0) return "";
        return album.artists[0] && album.artists[0].name ? String(album.artists[0].name) : "";
    }

    function albumCover(album) {
        if (!album || !album.coverImage || !album.coverImage.url) return "";
        return String(album.coverImage.url);
    }

    function artistInitial(artist) {
        if (!artist || !artist.name) return "?";
        return String(artist.name).charAt(0).toUpperCase();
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

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() { if (root.selfNavigating) return; root.load(); }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopScrollArea {
        anchors.fill: parent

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
                    onRetryRequested: root.retryMovies()
                }

                Column {
                    width: parent.width
                    spacing: 10
                    visible: !root.moviesLoading && root.moviesError.length === 0
                        && root.movieResults.movies && root.movieResults.movies.length > 0

                    Row {
                        width: parent.width
                        spacing: 8

                        DesktopText {
                            text: "Movies"
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.foreground
                        }

                        Item { width: Math.max(0, parent.width - 180); height: 1 }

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
                            model: root.movieResults.movies || []
                            delegate: DesktopMovieCard {
                                movie: modelData
                                api: root.api
                                controller: root.controller
                                router: root.router
                                onChanged: root.loadMovies()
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
                        && root.movieResults.people && root.movieResults.people.length > 0

                    Row {
                        width: parent.width
                        spacing: 8

                        DesktopText {
                            text: "People"
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.foreground
                        }

                        Item { width: Math.max(0, parent.width - 200); height: 1 }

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
                            model: root.movieResults.people || []
                            delegate: DesktopPersonCard {
                                person: modelData
                                router: root.router
                                routePrefix: "/people/"
                                subtitle: root.movieCountText(modelData)
                                onOpenRequested: root.openPerson(modelData)
                            }
                        }
                    }
                }

                Column {
                    width: parent.width
                    spacing: 10
                    visible: !root.moviesLoading && root.moviesError.length === 0
                        && root.movieResults.franchises && root.movieResults.franchises.length > 0

                    Row {
                        width: parent.width
                        spacing: 8

                        DesktopText {
                            text: "Franchises"
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.foreground
                        }

                        Item { width: Math.max(0, parent.width - 250); height: 1 }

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
                            model: root.movieResults.franchises || []
                            delegate: DesktopButton {
                                text: (modelData && modelData.name ? String(modelData.name) : "Franchise")
                                    + " · " + root.movieCountText(modelData)
                                variant: "secondary"
                                size: "sm"
                                onClicked: root.openFranchise(modelData)
                            }
                        }
                    }
                }

                Column {
                    width: parent.width
                    spacing: 10
                    visible: !root.moviesLoading && root.moviesError.length === 0
                        && root.movieResults.collections && root.movieResults.collections.length > 0

                    Row {
                        width: parent.width
                        spacing: 8

                        DesktopText {
                            text: "Your collections"
                            typeRole: DesktopTheme.text.subtitle
                            color: DesktopTheme.color.foreground
                        }

                        Item { width: Math.max(0, parent.width - 250); height: 1 }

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
                            model: root.movieResults.collections || []
                            delegate: DesktopButton {
                                text: (modelData && modelData.name ? String(modelData.name) : "Collection")
                                    + " · " + root.movieCountText(modelData)
                                variant: "secondary"
                                size: "sm"
                                onClicked: root.openCollection(modelData)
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
                    onRetryRequested: root.retryMusic()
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
                        spacing: 12

                        Repeater {
                            id: artistRepeaterItem
                            model: root.musicArtists
                            delegate: Rectangle {
                                width: 140
                                height: 128
                                radius: DesktopTheme.radius.lg
                                color: DesktopTheme.color.card
                                border.color: DesktopTheme.color.border
                                border.width: 1

                                Column {
                                    anchors.centerIn: parent
                                    spacing: 8
                                    width: parent.width - 16

                                    Rectangle {
                                        anchors.horizontalCenter: parent.horizontalCenter
                                        width: 64
                                        height: 64
                                        radius: 32
                                        color: DesktopTheme.color.secondary

                                        DesktopText {
                                            anchors.centerIn: parent
                                            text: root.artistInitial(modelData)
                                            typeRole: DesktopTheme.text.title
                                            color: DesktopTheme.color.foreground
                                        }
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: modelData && modelData.name ? String(modelData.name) : "Artist"
                                        typeRole: DesktopTheme.text.bodySm
                                        fontWeight: 500
                                        color: DesktopTheme.color.foreground
                                        horizontalAlignment: Text.AlignHCenter
                                        elide: Text.ElideRight
                                    }
                                }

                                MouseArea {
                                    anchors.fill: parent
                                    hoverEnabled: true
                                    cursorShape: Qt.PointingHandCursor
                                    onClicked: root.openArtist(modelData)
                                }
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
                        spacing: 14

                        Repeater {
                            id: albumRepeaterItem
                            model: root.musicAlbums
                            delegate: Rectangle {
                                width: 164
                                height: 232
                                radius: DesktopTheme.radius.lg
                                color: DesktopTheme.color.card
                                border.color: DesktopTheme.color.border
                                border.width: 1

                                Column {
                                    anchors.fill: parent
                                    anchors.margins: 10
                                    spacing: 6

                                    Rectangle {
                                        width: parent.width
                                        height: 150
                                        radius: DesktopTheme.radius.md
                                        color: DesktopTheme.color.muted
                                        clip: true

                                        DesktopArtwork {
                                            anchors.fill: parent
                                            source: root.albumCover(modelData)
                                            iconName: "albums"
                                            iconSize: 28
                                        }
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: modelData && modelData.title
                                            ? String(modelData.title) : "Untitled"
                                        typeRole: DesktopTheme.text.bodySm
                                        fontWeight: 500
                                        color: DesktopTheme.color.foreground
                                        elide: Text.ElideRight
                                    }

                                    DesktopText {
                                        width: parent.width
                                        text: root.albumArtist(modelData)
                                        typeRole: DesktopTheme.text.caption
                                        color: DesktopTheme.color.mutedForeground
                                        elide: Text.ElideRight
                                    }
                                }

                                MouseArea {
                                    anchors.fill: parent
                                    hoverEnabled: true
                                    cursorShape: Qt.PointingHandCursor
                                    onClicked: root.openAlbum(modelData)
                                }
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
                            model: root.musicSongs
                            delegate: DesktopListRow {
                                width: parent.width
                                height: 50
                                iconName: "songs"
                                title: modelData && modelData.title
                                    ? String(modelData.title) : "Untitled"
                                subtitle: modelData && (modelData.artistName || modelData.albumName)
                                    ? String(modelData.artistName || modelData.albumName) : ""
                                trailingText: modelData && modelData.available === false
                                    ? "Unavailable" : root.formatDuration(modelData && modelData.length)
                                onClicked: root.openSong(modelData)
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
