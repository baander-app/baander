import QtQuick
import Baander.Components

/**
 * The in-shell content area: the persistent music/search root, the viewing flow for Movies and TV, and the one for radio,
 * podcasts and audiobooks. Rail entries switch the section; Back at a root leaves focus on the rail.
 */
FocusScope {
    id: workspace
    objectName: "appWorkspace"
    property var controller: null
    property string section: "library"
    property string viewingKind: "movies"
    property bool crossSectionDetail: false
    readonly property Item openScreen: workspace.section === "library" ? libraryRoot.currentScreen
        : workspace.section === "listening" ? listeningStack.currentScreen : null
    readonly property bool nowPlayingOpen: workspace.openScreen !== null && workspace.openScreen.objectName === "nowPlayingScreen"
    readonly property bool canGoBack: workspace.section === "library" ? libraryRoot.navigationStack.depth > 1
        : workspace.section === "listening" ? listeningStack.depth > 1
        : workspace.section === "settings" ? settingsRoot.navigationStack.depth > 1
        : viewingStack.depth > 1 || workspace.crossSectionDetail
    /** The names of the client core for the member who uses the TV. */
    readonly property var memberClient: workspace.controller?.memberClient ?? null

    property alias libraryRoot: libraryRoot
    property alias viewingStack: viewingStack
    property alias listeningStack: listeningStack
    readonly property alias settingsRoot: settingsRoot

    signal backToRailRequested()
    signal signOutRequested(var member)
    signal serverRequested()

    function focusInitial() {
        if (section === "library") {
            const screen = libraryRoot.currentScreen;
            if (screen && typeof screen.focusInitial === "function") screen.focusInitial();
            else libraryRoot.forceActiveFocus();
            return;
        }
        if (section === "settings") {
            settingsRoot.focusInitial();
            return;
        }
        const stack = section === "listening" ? listeningStack : viewingStack;
        const screen = stack.currentScreen;
        if (screen && typeof screen.focusInitial === "function") screen.focusInitial();
        else stack.forceActiveFocus();
    }

    function handleRailEntry(id) {
        const start = ({ radio: radioComponent, podcasts: podcastsComponent, audiobooks: audiobooksComponent })[id];
        if (start) {
            section = "listening";
            crossSectionDetail = false;
            listeningStack.reset(start);
            return true;
        }
        if (id === "nowPlaying" && section === "listening") {
            showNowPlaying();
            focusInitial();
            return true;
        }
        if (id === "music" || id === "search" || id === "nowPlaying") {
            section = "library";
            crossSectionDetail = false;
            if (id === "nowPlaying") {
                if (libraryRoot.playbackQueue && !libraryRoot.playbackQueue.hasQueue) return false;
                libraryRoot.openNowPlaying();
                return true;
            }
            return libraryRoot.handleRailEntry(id);
        }
        if (id === "settings") {
            section = "settings";
            crossSectionDetail = false;
            settingsRoot.open();
            return true;
        }
        if (id === "movies") {
            section = "viewing";
            viewingKind = "movies";
            crossSectionDetail = false;
            viewingStack.reset(movieHomeComponent);
            if (controller && typeof controller.refreshMoviesHome === "function") controller.refreshMoviesHome();
            return true;
        }
        if (id === "tv") {
            section = "viewing";
            viewingKind = "tv";
            crossSectionDetail = false;
            viewingStack.reset(tvHomeComponent);
            if (controller && typeof controller.refreshTvHome === "function") controller.refreshTvHome();
            return true;
        }
        return false;
    }

    function openBook(publicId) {
        listeningStack.push(bookComponent, { publicId: publicId });
    }

    /** The books of an author or of a series. */
    function openBooksOf(name, isSeries) {
        listeningStack.push(booksOfComponent, { title: name, series: isSeries });
    }

    function showLibrary() {
        section = "library";
        crossSectionDetail = false;
    }

    /** Over the page of radio, podcasts or audiobooks that is open, so that Back leads there. */
    function showNowPlaying() {
        if (section === "listening") {
            if (!nowPlayingOpen) listeningStack.push(playingComponent);
            return;
        }
        section = "library";
        crossSectionDetail = false;
        libraryRoot.openNowPlaying();
    }

    function openMovieDetail(publicId, fromLibrary) {
        if (controller && typeof controller.openMovieDetail === "function") controller.openMovieDetail(publicId);
        if (fromLibrary === true) {
            section = "viewing";
            crossSectionDetail = true;
            viewingStack.reset(movieDetailComponent);
            return;
        }
        crossSectionDetail = false;
        viewingStack.push(movieDetailComponent);
    }

    function openSeriesDetail(publicId, fromLibrary) {
        if (controller && typeof controller.openSeriesDetail === "function") controller.openSeriesDetail(publicId);
        if (fromLibrary === true) {
            section = "viewing";
            crossSectionDetail = true;
            viewingStack.reset(seriesDetailComponent);
            return;
        }
        crossSectionDetail = false;
        viewingStack.push(seriesDetailComponent);
    }

    function goBack() {
        if (workspace.section === "library") libraryRoot.navigationStack.pop();
        else if (workspace.section === "listening") listeningStack.pop();
        else if (workspace.section === "settings") settingsRoot.navigationStack.pop();
        else workspace.detailBack();
    }

    function detailBack() {
        if (viewingStack.depth > 1) {
            viewingStack.pop();
            return;
        }
        if (crossSectionDetail) {
            crossSectionDetail = false;
            section = "library";
            focusInitial();
            return;
        }
        if (viewingStack.depth === 1) viewingStack.pop();
        else backToRailRequested();
    }

    function activateViewingItem(item) {
        if (!item) return;
        if (String(item.titleKind || "") === "movie") {
            openMovieDetail(String(item.titleId || ""), false);
            return;
        }
        if (controller && typeof controller.playViewingItem === "function") controller.playViewingItem(item);
    }

    LibraryRoot {
        id: libraryRoot
        anchors.fill: parent
        controller: workspace.controller
        visible: workspace.section === "library"
        enabled: visible
        homeModel: workspace.controller ? workspace.controller.homeModel : null
        gridModel: workspace.controller ? workspace.controller.gridModel : null
        detailModel: workspace.controller ? workspace.controller.detailModel : null
        searchModel: workspace.controller ? workspace.controller.searchModel : null
        playbackQueue: workspace.controller ? workspace.controller.playbackQueue : null
        engine: workspace.controller ? workspace.controller.musicEngine : null
        nowPlaying: workspace.controller && workspace.controller.nowPlaying ? workspace.controller.nowPlaying : ({})
        lyricsModel: workspace.controller ? workspace.controller.lyricsModel : null
        onDetailRequested: function(kind, publicId, item) {
            if (kind === "movie") workspace.openMovieDetail(publicId, true);
            else if (kind === "series") workspace.openSeriesDetail(publicId, true);
        }
    }

    SettingsRoot {
        id: settingsRoot
        anchors.fill: parent
        visible: workspace.section === "settings"
        enabled: visible
        controller: workspace.controller
        onSignOutRequested: member => workspace.signOutRequested(member)
        onServerRequested: workspace.serverRequested()
        onBackAtRoot: workspace.backToRailRequested()
    }

    Connections {
        target: libraryRoot.navigationStack
        function onBackAtRoot() { workspace.backToRailRequested(); }
    }

    NavigationStack {
        id: viewingStack
        objectName: "viewingNavigationStack"
        anchors.fill: parent
        visible: workspace.section === "viewing"
        enabled: visible
        onBackAtRoot: workspace.backToRailRequested()
    }

    NavigationStack {
        id: listeningStack
        objectName: "listeningNavigationStack"
        anchors.fill: parent
        visible: workspace.section === "listening"
        enabled: visible
        onBackAtRoot: workspace.backToRailRequested()
    }

    Component {
        id: playingComponent
        NowPlayingPage {
            controller: workspace.controller
            playbackQueue: workspace.controller?.playbackQueue ?? null
            engine: workspace.controller?.musicEngine ?? null
            nowPlaying: workspace.controller?.nowPlaying ?? ({})
            lyricsModel: workspace.controller?.lyricsModel ?? null
        }
    }

    Component {
        id: radioComponent
        RadioHomeScreen {
            client: workspace.memberClient
            radio: workspace.controller?.musicEngine?.radio ?? null
            onWayOpened: listeningStack.push(countriesComponent)
        }
    }

    Component {
        id: countriesComponent
        RadioCountriesScreen { client: workspace.memberClient }
    }

    Component {
        id: podcastsComponent
        PodcastsHomeScreen {
            client: workspace.memberClient
            onWayOpened: listeningStack.push(showsComponent)
            onShowOpened: publicId => listeningStack.push(showComponent, { publicId: publicId })
            onPlayingRequested: workspace.showNowPlaying()
        }
    }

    Component {
        id: showsComponent
        SpokenGridScreen {
            client: workspace.memberClient
            title: "All shows"
            name: "podcasts.shows"
            parameters: ({ sort: "title_asc" })
            tileOf: ListeningTiles.show
            emptyHeading: "There are no podcasts yet"
            emptyMessage: "They appear here after a library scan."
            onActivated: show => listeningStack.push(showComponent, { publicId: show.publicId })
        }
    }

    Component {
        id: showComponent
        PodcastScreen {
            client: workspace.memberClient
            nowPlaying: workspace.controller?.nowPlaying ?? ({})
            onPlayingRequested: workspace.showNowPlaying()
        }
    }

    Component {
        id: audiobooksComponent
        AudiobooksHomeScreen {
            client: workspace.memberClient
            onWayOpened: id => listeningStack.push(id === "books" ? booksComponent : groupsComponent, id === "books" ? {} : { series: id === "series" })
            onBookOpened: publicId => workspace.openBook(publicId)
            onAuthorOpened: name => workspace.openBooksOf(name, false)
            onSeriesOpened: name => workspace.openBooksOf(name, true)
            onPlayingRequested: workspace.showNowPlaying()
        }
    }

    Component {
        id: booksComponent
        SpokenGridScreen {
            client: workspace.memberClient
            title: "All audiobooks"
            name: "audiobooks.books"
            parameters: ({ sort: "title_asc" })
            tileOf: book => ListeningTiles.book(book)
            emptyHeading: "There are no audiobooks yet"
            emptyMessage: "They appear here after a library scan."
            onActivated: book => workspace.openBook(book.publicId)
        }
    }

    /** All authors, or all series. */
    Component {
        id: groupsComponent
        SpokenGridScreen {
            id: groups
            property bool series: false
            client: workspace.memberClient
            title: groups.series ? "Series" : "Authors"
            name: groups.series ? "audiobooks.series" : "audiobooks.authors"
            tileOf: ListeningTiles.group
            emptyHeading: groups.series ? "There are no series yet" : "There are no authors yet"
            emptyMessage: groups.series ? "A book belongs to one when its files or folders name it." : "They appear here with their audiobooks."
            onActivated: group => workspace.openBooksOf(group.name, groups.series)
        }
    }

    /** The books of an author, or those of a series in its order. */
    Component {
        id: booksOfComponent
        SpokenGridScreen {
            id: booksOf
            property bool series: false
            client: workspace.memberClient
            name: "audiobooks.books"
            parameters: booksOf.series ? { series: booksOf.title } : { author: booksOf.title }
            tileOf: book => ListeningTiles.book(book, booksOf.series ? book.placeText : book.seriesText)
            lettered: false
            emptyHeading: "There are no audiobooks here"
            emptyMessage: "They appear here after a library scan."
            onActivated: book => workspace.openBook(book.publicId)
        }
    }

    Component {
        id: bookComponent
        AudiobookScreen {
            client: workspace.memberClient
            nowPlaying: workspace.controller?.nowPlaying ?? ({})
            onAuthorOpened: name => workspace.openBooksOf(name, false)
            onSeriesOpened: name => workspace.openBooksOf(name, true)
            onPauseRequested: workspace.controller.togglePlaying()
            onPlayingRequested: workspace.showNowPlaying()
        }
    }

    Component {
        id: movieHomeComponent
        MoviesHome {
            titleRows: workspace.controller ? workspace.controller.movieRows : []
            loading: workspace.controller ? workspace.controller.moviesLoading : false
            serverUnreachable: workspace.controller ? workspace.controller.moviesUnreachable : false
            errorMessage: workspace.controller ? workspace.controller.moviesError : ""
            onBegunActivated: function(item) { workspace.activateViewingItem(item); }
            onTitleActivated: function(kind, publicId) { workspace.openMovieDetail(publicId, false); }
            onWayOpened: function(id) {
                if (id === "favorites") workspace.controller.openFavoriteMovies();
                viewingStack.push(id === "movies" ? movieGridComponent : id === "genres" ? movieGenresComponent : someMoviesComponent);
            }
            onRefreshRequested: if (workspace.controller) workspace.controller.refreshMoviesHome()
        }
    }

    Component {
        id: movieGridComponent
        MovieGrid {
            titles: workspace.controller ? workspace.controller.movies : []
            loading: workspace.controller ? workspace.controller.moviesGridLoading : false
            serverUnreachable: workspace.controller ? workspace.controller.moviesGridUnreachable : false
            errorMessage: workspace.controller ? workspace.controller.moviesGridError : ""
            onActivated: function(movie) { workspace.openMovieDetail(movie.publicId, false); }
            onRefreshRequested: if (workspace.controller) workspace.controller.refreshMovies()
        }
    }

    Component {
        id: movieGenresComponent
        MovieGenres {
            genres: workspace.controller ? workspace.controller.movieGenres : []
            loading: workspace.controller ? workspace.controller.moviesLoading : false
            serverUnreachable: workspace.controller ? workspace.controller.moviesUnreachable : false
            errorMessage: workspace.controller ? workspace.controller.moviesError : ""
            onActivated: function(genre) {
                workspace.controller.openMovieGenre(genre.slug);
                viewingStack.push(someMoviesComponent, { title: genre.name, emptyHeading: "There is nothing in this genre", emptyMessage: "" });
            }
            onRefreshRequested: if (workspace.controller) workspace.controller.refreshMoviesHome()
        }
    }

    Component {
        id: someMoviesComponent
        TitleGrid {
            title: "Favorites"
            emptyHeading: "You have no favorite movies yet"
            emptyMessage: "A movie that you mark as a favorite in the web app, on your phone or in the desktop mode appears here."
            titles: workspace.controller ? workspace.controller.someMovies : []
            loading: workspace.controller ? workspace.controller.someMoviesLoading : false
            serverUnreachable: workspace.controller ? workspace.controller.someMoviesUnreachable : false
            errorMessage: workspace.controller ? workspace.controller.someMoviesError : ""
            onActivated: function(movie) { workspace.openMovieDetail(movie.publicId, false); }
            onRefreshRequested: if (workspace.controller) workspace.controller.refreshSomeMovies()
        }
    }

    Component {
        id: movieDetailComponent
        MovieDetailScreen {
            movie: workspace.controller ? workspace.controller.movieDetail : null
            credits: workspace.controller ? workspace.controller.movieCredits : []
            loading: workspace.controller ? workspace.controller.movieDetailLoading : false
            serverUnreachable: workspace.controller ? workspace.controller.movieDetailUnreachable : false
            errorMessage: workspace.controller ? workspace.controller.movieDetailError : ""
            creditWarning: workspace.controller ? workspace.controller.creditWarning : ""
            onPlayRequested: function(videoId, startSeconds) {
                if (workspace.controller) workspace.controller.playMovieVideo(videoId, startSeconds);
            }
            onRefreshRequested: if (workspace.controller) workspace.controller.reloadMovieDetail()
        }
    }

    Component {
        id: tvHomeComponent
        TvHome {
            titleRows: workspace.controller ? workspace.controller.tvRows : []
            loading: workspace.controller ? workspace.controller.tvLoading : false
            serverUnreachable: workspace.controller ? workspace.controller.tvUnreachable : false
            errorMessage: workspace.controller ? workspace.controller.tvError : ""
            onBegunActivated: function(item) { workspace.activateViewingItem(item); }
            onTitleActivated: function(kind, publicId) { workspace.openSeriesDetail(publicId, false); }
            onWayOpened: viewingStack.push(seriesGridComponent)
            onRefreshRequested: if (workspace.controller) workspace.controller.refreshTvHome()
        }
    }

    Component {
        id: seriesGridComponent
        SeriesGrid {
            titles: workspace.controller ? workspace.controller.series : []
            loading: workspace.controller ? workspace.controller.seriesGridLoading : false
            serverUnreachable: workspace.controller ? workspace.controller.seriesGridUnreachable : false
            errorMessage: workspace.controller ? workspace.controller.seriesGridError : ""
            onActivated: function(item) { workspace.openSeriesDetail(item.publicId, false); }
            onRefreshRequested: if (workspace.controller) workspace.controller.refreshSeries()
        }
    }

    Component {
        id: seriesDetailComponent
        SeriesDetailScreen {
            series: workspace.controller ? workspace.controller.seriesDetail : null
            episodes: workspace.controller ? workspace.controller.seriesEpisodes : []
            credits: workspace.controller ? workspace.controller.seriesCredits : []
            loading: workspace.controller ? workspace.controller.seriesDetailLoading : false
            serverUnreachable: workspace.controller ? workspace.controller.seriesDetailUnreachable : false
            errorMessage: workspace.controller ? workspace.controller.seriesDetailError : ""
            creditWarning: workspace.controller ? workspace.controller.creditWarning : ""
            onPlayRequested: function(videoId, startSeconds) {
                if (workspace.controller) workspace.controller.playEpisodeVideo(videoId, startSeconds);
            }
            onRefreshRequested: if (workspace.controller) workspace.controller.reloadSeriesDetail()
        }
    }
}
