import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The movies, people, franchises, collections, music, podcasts, audiobooks, books, magazines, newspapers and comics that
 * match some words. A song result plays with the other song results queued behind it.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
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
    readonly property var musicResults: musicRead.value || ({ albums: [], artists: [], songs: [] })
    readonly property var musicAlbums: root.musicResults.albums
    readonly property var musicArtists: root.musicResults.artists
    readonly property var musicSongs: root.musicResults.songs
    readonly property alias musicLoading: musicRead.loading
    readonly property alias musicError: musicRead.errorMessage
    /** The media types that the switcher offers the member. */
    readonly property var offeredTypes: kinds.types
    /** The scopes that are searched alone. Music has no such page, so its search goes through all media. */
    readonly property var ownScopes: ["movies", "podcasts", "audiobooks", "ebooks"]

    readonly property string activeMedia: root.router && root.router.mediaMode
        ? String(root.router.mediaMode) : "music"
    readonly property bool includesMovies: root.scope === "movies" || root.scope === "all"
    readonly property bool includesMusic: !root.ownScopes.includes(root.scope)
    readonly property bool includesPodcasts: root.scope === "podcasts" || root.scope === "all" && root.offeredTypes.includes("podcasts")
    readonly property bool includesAudiobooks: root.scope === "audiobooks" || root.scope === "all" && root.offeredTypes.includes("audiobooks")
    readonly property bool includesReading: root.scope === "ebooks" || root.scope === "all" && root.offeredTypes.includes("ebooks")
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
        ? "All media · Switch to " + root.labelOf(root.activeMedia)
        : root.capitalize(root.labelOf(root.scope)) + " · Switch to all"
    readonly property string promptText: ({
        movies: "Search movies, people, franchises, and your collections.",
        podcasts: "Search podcast shows and episodes by title or author.",
        audiobooks: "Search audiobooks by title, series, author or narrator.",
        ebooks: "Search magazines, newspapers and comics by title, their issues by date, week, number or the name of a story, and books by title, author or series."
    })[root.scope] || "Search your library."
    readonly property string fieldPlaceholder: ({ movies: "Search movies", podcasts: "Search podcasts", audiobooks: "Search audiobooks", ebooks: "Search titles, issues and books" })[root.scope] || "Search library"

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
    readonly property alias podcastResults: podcastResults
    readonly property alias audiobookResults: audiobookResults
    readonly property alias readingResults: readingResults
    readonly property alias bookResults: bookResults
    readonly property alias addDialog: addDialogItem
    readonly property alias selection: selection

    focus: false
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

    /** Reading is the name of the media type `ebooks`. */
    function labelOf(media) { return media === "ebooks" ? "reading" : media; }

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
        else root.scope = root.ownScopes.includes(root.activeMedia) ? root.activeMedia : "all";
        if (root.searchField) root.searchField.text = root.queryText;
    }

    function submitSearch() {
        const again = root.queryText === root.searchField.text.trim();
        root.queryText = root.searchField.text.trim();
        root.navigate(root.buildPath());
        root.readQuery();
        if (again) for (const read of [moviesRead, musicRead, podcastsRead, audiobooksRead, booksRead, readingRead]) read.retry();
    }

    function toggleScope() {
        root.scope = root.scope === "all" ? root.activeMedia : "all";
        root.navigate(root.buildPath());
        root.readQuery();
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
        } else {
            player.play({
                kind: "songs", songs: root.musicSongs, index: index,
                sourceId: "search:" + root.queryText, name: "Search: " + root.queryText
            });
        }
    }

    Component.onCompleted: root.readQuery()

    ClientRead {
        id: moviesRead
        client: root.client
        name: root.queryText.length > 0 && root.includesMovies ? "search.movies" : ""
        parameters: ({ q: root.queryText })
    }

    ClientRead {
        id: musicRead
        client: root.client
        name: root.queryText.length > 0 && root.includesMusic ? "search.music" : ""
        parameters: ({ q: root.queryText })
    }

    ClientRead {
        id: podcastsRead
        client: root.client
        name: root.queryText.length > 0 && root.includesPodcasts ? "search.podcasts" : ""
        parameters: ({ q: root.queryText, dates: SystemDates.words })
    }

    ClientRead {
        id: audiobooksRead
        client: root.client
        name: root.queryText.length > 0 && root.includesAudiobooks ? "search.audiobooks" : ""
        parameters: ({ q: root.queryText })
    }

    ReadingKinds {
        id: kinds
        client: root.client
    }

    ClientRead {
        id: booksRead
        client: root.client
        name: root.queryText.length > 0 && root.includesReading && kinds.books ? "search.books" : ""
        parameters: ({ q: root.queryText })
    }

    ClientRead {
        id: readingRead
        client: root.client
        name: root.queryText.length > 0 && root.includesReading && kinds.issues ? "search.reading" : ""
        parameters: ({ q: root.queryText, dates: SystemDates.words })
    }

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() { if (!root.selfNavigating) root.readQuery(); }
    }

    MusicSongSelection {
        id: selection
        items: root.musicSongs
        client: root.client
        controller: root.controller
        auth: root.auth
        rowAt: index => songRepeaterItem.itemAt(index)
    }

    MusicPlayer {
        id: player
        client: root.client
        controller: root.controller
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        anchors.bottomMargin: selectionBar.room
        router: root.router
        ready: !root.moviesLoading && !root.musicLoading && !podcastsRead.loading && !audiobooksRead.loading && !booksRead.loading && !readingRead.loading

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: 18

            DesktopPageHeader {
                id: headerItem
                width: parent.width
                title: "Search"

                DesktopTextField {
                    id: searchFieldItem
                    objectName: "searchQueryField"
                    width: Math.min(420, headerItem.width)
                    placeholderText: root.fieldPlaceholder
                    onAccepted: root.submitSearch()
                }

                DesktopButton {
                    objectName: "searchSubmitButton"
                    text: "Search"
                    variant: "secondary"
                    onClicked: root.submitSearch()
                }

                DesktopButton {
                    id: scopeButtonItem
                    objectName: "searchScopeToggle"
                    text: root.toggleLabel
                    variant: "ghost"
                    onClicked: root.toggleScope()
                }
            }

            DesktopEmptyState {
                id: promptStateItem
                objectName: "searchPrompt"
                width: parent.width
                visible: root.queryText.length === 0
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
                    onRetryRequested: moviesRead.retry()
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
                            heading: true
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

                        ArrowGroup {}

                        Repeater {
                            id: movieRepeaterItem
                            model: DesktopRowModel { items: root.movieResults.movies }
                            delegate: DesktopMovieCard {
                                positionKey: "movie:" + movieId
                                movie: JSON.parse(model.json)
                                client: root.client
                                controller: root.controller
                                router: root.router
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
                            heading: true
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

                        ArrowGroup {}

                        Repeater {
                            id: peopleRepeaterItem
                            model: DesktopRowModel { items: root.movieResults.people }
                            delegate: DesktopPersonCard {
                                positionKey: "person:" + personId
                                person: JSON.parse(model.json)
                                router: root.router
                                routePrefix: "/people/"
                                subtitle: person.countText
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
                            heading: true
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

                        ArrowGroup {}

                        Repeater {
                            id: franchiseRepeaterItem
                            model: DesktopRowModel { items: root.movieResults.franchises; keyField: "collectionId" }
                            delegate: DesktopButton {
                                readonly property var franchise: JSON.parse(model.json)
                                readonly property string positionKey: "franchise:" + franchise.collectionId
                                text: franchise.name + " · " + franchise.countText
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
                            heading: true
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

                        ArrowGroup {}

                        Repeater {
                            id: collectionRepeaterItem
                            model: DesktopRowModel { items: root.movieResults.collections }
                            delegate: DesktopButton {
                                readonly property var collection: JSON.parse(model.json)
                                readonly property string positionKey: "collection:" + collection.publicId
                                text: collection.name + " · " + collection.countText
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
                    onRetryRequested: musicRead.retry()
                }

                Column {
                    width: parent.width
                    spacing: 10
                    visible: root.musicArtists.length > 0

                    DesktopText {
                        text: "Artists"
                        heading: true
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                    }

                    Flow {
                        width: parent.width
                        spacing: 16

                        ArrowGroup {}

                        Repeater {
                            id: artistRepeaterItem
                            model: DesktopRowModel { items: root.musicArtists }
                            delegate: MusicCoverCard {
                                readonly property var artist: JSON.parse(model.json)
                                positionKey: "artist:" + String(artist.publicId)
                                width: 140
                                height: implicitHeight
                                contextKind: "artist"
                                contextItem: artist
                                client: root.client
                                controller: root.controller
                                router: root.router
                                auth: root.auth
                                title: String(artist.name || "Unknown artist")
                                artworkSource: artist.artworkUrl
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
                        heading: true
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                    }

                    Flow {
                        width: parent.width
                        spacing: 16

                        ArrowGroup {}

                        Repeater {
                            id: albumRepeaterItem
                            model: DesktopRowModel { items: root.musicAlbums }
                            delegate: MusicCoverCard {
                                readonly property var album: JSON.parse(model.json)
                                positionKey: "album:" + String(album.publicId)
                                width: 168
                                height: implicitHeight
                                contextKind: "album"
                                contextItem: album
                                client: root.client
                                controller: root.controller
                                router: root.router
                                auth: root.auth
                                title: String(album.title || "Untitled")
                                subtitle: album.artistName
                                artworkSource: album.artworkUrl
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
                        heading: true
                        typeRole: DesktopTheme.text.subtitle
                        color: DesktopTheme.color.foreground
                    }

                    Column {
                        width: parent.width
                        spacing: 2

                        ArrowGroup {}

                        Repeater {
                            id: songRepeaterItem
                            model: DesktopRowModel { items: root.musicSongs }
                            delegate: MusicTrackRow {
                                readonly property var song: JSON.parse(model.json)
                                readonly property string positionKey: "song:" + String(song.publicId)
                                width: parent.width
                                title: String(song.title || "Untitled")
                                subtitle: String(song.artistName || song.albumName || "")
                                artworkSource: song.artworkUrl
                                durationText: song.lengthText
                                badgeText: song.available === false ? "Unavailable" : ""
                                available: song.available !== false
                                songData: song
                                selection: root.selection
                                client: root.client
                                controller: root.controller
                                router: root.router
                                auth: root.auth
                                onActivated: root.playSong(index)
                            }
                        }
                    }
                }
            }

            PodcastSearchResults {
                id: podcastResults
                width: parent.width
                visible: root.queryText.length > 0 && root.includesPodcasts
                read: podcastsRead
                words: root.queryText
                client: root.client
                controller: root.controller
                auth: root.auth
                router: root.router
            }

            AudiobookSearchResults {
                id: audiobookResults
                width: parent.width
                visible: root.queryText.length > 0 && root.includesAudiobooks
                read: audiobooksRead
                words: root.queryText
                client: root.client
                controller: root.controller
                auth: root.auth
                router: root.router
            }

            BookSearchResults {
                id: bookResults
                width: parent.width
                visible: root.queryText.length > 0 && root.includesReading && kinds.books
                read: booksRead
                words: root.queryText
                client: root.client
                router: root.router
            }

            ReadingSearchResults {
                id: readingResults
                width: parent.width
                visible: root.queryText.length > 0 && root.includesReading && kinds.issues
                read: readingRead
                words: root.queryText
                client: root.client
                router: root.router
            }

            Item { width: 1; height: 24 }
        }
    }

    MusicSelectionBar {
        id: selectionBar
        selection: selection
        anchors.bottom: parent.bottom
        anchors.bottomMargin: 12
        x: DesktopTheme.layout.pageMargin
        width: parent.width - 2 * x
    }

    DesktopAddToCollectionDialog {
        id: addDialogItem
        client: root.client
        onCreateCollectionRequested: root.navigate("/movies/collections")
    }
}
