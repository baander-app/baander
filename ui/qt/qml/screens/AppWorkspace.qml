import QtQuick
import Baander.Components

/**
 * The in-shell content area: the persistent music/search root and the viewing flow for Movies
 * and TV. Rail entries switch the section; Back at a root leaves focus on the rail.
 */
FocusScope {
    id: workspace
    objectName: "appWorkspace"
    property var controller: null
    property string section: "library"
    property string viewingKind: "movies"
    property bool crossSectionDetail: false
    readonly property bool nowPlayingOpen: workspace.section === "library" && libraryRoot.currentScreen !== null
        && libraryRoot.currentScreen.objectName === "nowPlayingScreen"
    readonly property bool canGoBack: workspace.section === "library" ? libraryRoot.navigationStack.depth > 1
        : workspace.section === "settings" ? settingsRoot.navigationStack.depth > 1 : viewingStack.depth > 1 || workspace.crossSectionDetail

    property alias libraryRoot: libraryRoot
    property alias viewingStack: viewingStack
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
        const screen = viewingStack.currentScreen;
        if (screen && typeof screen.focusInitial === "function") screen.focusInitial();
        else viewingStack.forceActiveFocus();
    }

    function handleRailEntry(id) {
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

    function showLibrary() {
        section = "library";
        crossSectionDetail = false;
    }

    function showNowPlaying() {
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

    Component {
        id: movieHomeComponent
        MoviesHome {
            title: "Movies"
            continueWatching: workspace.controller ? workspace.controller.movieContinueWatching : []
            upNext: workspace.controller ? workspace.controller.upNext : []
            loading: workspace.controller ? workspace.controller.moviesLoading : false
            serverUnreachable: workspace.controller ? workspace.controller.moviesUnreachable : false
            errorMessage: workspace.controller ? workspace.controller.moviesError : ""
            onContinueWatchingActivated: function(index, item) { workspace.activateViewingItem(item); }
            onUpNextActivated: function(index, item) { workspace.activateViewingItem(item); }
            onBrowseRequested: viewingStack.push(movieGridComponent)
            onRefreshRequested: if (workspace.controller) workspace.controller.refreshMoviesHome()
        }
    }

    Component {
        id: movieGridComponent
        MovieGrid {
            title: "Movies"
            movies: workspace.controller ? workspace.controller.movies : []
            loading: workspace.controller ? workspace.controller.moviesGridLoading : false
            serverUnreachable: workspace.controller ? workspace.controller.moviesGridUnreachable : false
            errorMessage: workspace.controller ? workspace.controller.moviesGridError : ""
            onMovieActivated: function(index, movie) { workspace.openMovieDetail(movie.publicId, false); }
            onRefreshRequested: if (workspace.controller) workspace.controller.refreshMovies()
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
            creditExcludedMembers: workspace.controller ? workspace.controller.creditExcludedMembers : []
            creditWarning: workspace.controller ? workspace.controller.creditWarning : ""
            onBackRequested: workspace.detailBack()
            onPlayRequested: function(videoId, startSeconds) {
                if (workspace.controller) workspace.controller.playMovieVideo(videoId, startSeconds);
            }
            onRefreshRequested: if (workspace.controller) workspace.controller.reloadMovieDetail()
        }
    }

    Component {
        id: tvHomeComponent
        TvHome {
            title: "TV"
            continueWatching: workspace.controller ? workspace.controller.tvContinueWatching : []
            upNext: workspace.controller ? workspace.controller.upNext : []
            loading: workspace.controller ? workspace.controller.tvLoading : false
            serverUnreachable: workspace.controller ? workspace.controller.tvUnreachable : false
            errorMessage: workspace.controller ? workspace.controller.tvError : ""
            onContinueWatchingActivated: function(index, item) { workspace.activateViewingItem(item); }
            onUpNextActivated: function(index, item) { workspace.activateViewingItem(item); }
            onBrowseRequested: viewingStack.push(seriesGridComponent)
            onRefreshRequested: if (workspace.controller) workspace.controller.refreshTvHome()
        }
    }

    Component {
        id: seriesGridComponent
        SeriesGrid {
            title: "TV"
            series: workspace.controller ? workspace.controller.series : []
            loading: workspace.controller ? workspace.controller.seriesGridLoading : false
            serverUnreachable: workspace.controller ? workspace.controller.seriesGridUnreachable : false
            errorMessage: workspace.controller ? workspace.controller.seriesGridError : ""
            onSeriesActivated: function(index, item) { workspace.openSeriesDetail(item.publicId, false); }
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
            creditExcludedMembers: workspace.controller ? workspace.controller.creditExcludedMembers : []
            creditWarning: workspace.controller ? workspace.controller.creditWarning : ""
            onBackRequested: workspace.detailBack()
            onPlayRequested: function(videoId, startSeconds) {
                if (workspace.controller) workspace.controller.playEpisodeVideo(videoId, startSeconds);
            }
            onRefreshRequested: if (workspace.controller) workspace.controller.reloadSeriesDetail()
        }
    }
}
