import QtQuick
import Baander.DesktopTheme

/**
 * Resolves the desktop router path against the route table and loads the matching screen file
 * from Baander.Desktop.Screens. Screen contract: a root Item/FocusScope with `controller`,
 * `params`, `route` (and optionally `router`) properties and an optional `focusInitial()`.
 * A screen with a `selfNavigating` property reads the router's query itself: it stays loaded, with its
 * unsaved input, while only the query changes. The property is true while the screen itself navigates. One whose
 * `takesParams` is true also stays when the route goes to another of its kind, and gets the new `params`.
 * Later feature workers replace the placeholder files in this module.
 */
FocusScope {
    id: root
    property var router: null
    property var controller: null
    property var currentMatch: ({})
    property alias loader: routeLoader
    readonly property var currentScreen: routeLoader.item

    signal screenLoaded(var screen)

    readonly property var routes: [
        { name: "music.home", title: "Music", pattern: "/music", source: "music/MusicHomePage.qml" },
        { name: "music.albums", title: "Albums", pattern: "/music/albums", source: "music/MusicAlbumsPage.qml" },
        { name: "music.album", title: "Album", pattern: "/music/albums/:publicId", source: "music/MusicAlbumDetailPage.qml" },
        { name: "music.artists", title: "Artists", pattern: "/music/artists", source: "music/MusicArtistsPage.qml" },
        { name: "music.artist", title: "Artist", pattern: "/music/artists/:publicId", source: "music/MusicArtistDetailPage.qml" },
        { name: "music.songs", title: "Songs", pattern: "/music/songs", source: "music/MusicSongsPage.qml" },
        { name: "music.song", title: "Song", pattern: "/music/songs/:publicId", source: "music/MusicSongDetailPage.qml" },
        { name: "music.genres", title: "Genres", pattern: "/music/genres", source: "music/MusicGenresPage.qml" },
        { name: "music.browse", title: "Browse music", pattern: "/music/browse", source: "music/MusicBrowsePage.qml" },
        { name: "music.playlists", title: "Playlists", pattern: "/music/playlists", source: "music/MusicPlaylistsPage.qml" },
        { name: "music.playlist", title: "Playlist", pattern: "/music/playlists/:publicId", source: "music/MusicPlaylistDetailPage.qml" },
        { name: "music.favorites", title: "Favorite music", pattern: "/music/favorites", source: "music/MusicFavoritesPage.qml" },
        { name: "music.radio", title: "Radio", pattern: "/music/radio", source: "music/MusicRadioPage.qml" },
        { name: "movies.home", title: "Movies", pattern: "/movies", source: "movies/MoviesHomePage.qml" },
        { name: "movies.browse", title: "Browse movies", pattern: "/movies/browse", source: "movies/MoviesBrowsePage.qml" },
        { name: "movies.genres", title: "Movie genres", pattern: "/movies/genres", source: "movies/MoviesGenresPage.qml" },
        { name: "movies.people", title: "Movie cast and crew", pattern: "/movies/people", source: "movies/MoviesPeoplePage.qml" },
        { name: "movies.collections", title: "Collections", pattern: "/movies/collections", source: "movies/MoviesCollectionsPage.qml" },
        { name: "movies.collection", title: "Collection", pattern: "/movies/collections/:publicId", source: "movies/MoviesCollectionDetailPage.qml" },
        { name: "movies.franchise", title: "Franchise", pattern: "/movies/franchises/:collectionId", source: "movies/MoviesFranchisePage.qml" },
        { name: "movies.favorites", title: "Favorite movies", pattern: "/movies/favorites", source: "movies/MoviesFavoritesPage.qml" },
        { name: "movies.recent", title: "Recently watched movies", pattern: "/movies/recent", source: "movies/MoviesRecentlyWatchedPage.qml" },
        { name: "movies.directors", title: "Directors", pattern: "/movies/directors", source: "movies/MoviesDirectorsPage.qml" },
        { name: "movies.director", title: "Director", pattern: "/movies/directors/:publicId", source: "movies/MoviesDirectorDetailPage.qml" },
        { name: "movies.movie", title: "Movie", pattern: "/movies/:publicId", source: "movies/MovieDetailPage.qml" },
        { name: "tv.home", title: "TV", pattern: "/tv", source: "tv/TvHomePage.qml" },
        { name: "tv.shows", title: "TV shows", pattern: "/tv/shows", source: "tv/TvShowsPage.qml" },
        { name: "tv.browse", title: "Browse TV", pattern: "/tv/browse", source: "tv/TvBrowsePage.qml" },
        { name: "tv.series", title: "Series", pattern: "/tv/series/:publicId", source: "tv/TvSeriesDetailPage.qml" },
        { name: "tv.episode", title: "Episode", pattern: "/tv/episodes/:publicId", source: "tv/TvEpisodeDetailPage.qml" },
        { name: "podcasts.home", title: "Podcasts", pattern: "/podcasts", source: "podcasts/PodcastsHomePage.qml" },
        { name: "podcasts.shows", title: "All shows", pattern: "/podcasts/shows", source: "podcasts/PodcastShowsPage.qml" },
        { name: "podcasts.show", title: "Podcast", pattern: "/podcasts/shows/:publicId", source: "podcasts/PodcastShowPage.qml" },
        { name: "podcasts.episode", title: "Episode", pattern: "/podcasts/episodes/:publicId", source: "podcasts/PodcastEpisodePage.qml" },
        { name: "concerts.home", title: "Concerts", pattern: "/concerts", source: "concerts/ConcertsHomePage.qml" },
        { name: "audiobooks.home", title: "Audiobooks", pattern: "/audiobooks", source: "audiobooks/AudiobooksHomePage.qml" },
        { name: "audiobooks.books", title: "All audiobooks", pattern: "/audiobooks/books", source: "audiobooks/AudiobooksPage.qml" },
        { name: "audiobooks.book", title: "Audiobook", pattern: "/audiobooks/books/:publicId", source: "audiobooks/AudiobookPage.qml" },
        { name: "audiobooks.authors", title: "Authors", pattern: "/audiobooks/authors", source: "audiobooks/AudiobookGroupsPage.qml" },
        { name: "audiobooks.author", title: "Author", pattern: "/audiobooks/authors/:name", source: "audiobooks/AudiobookGroupPage.qml" },
        { name: "audiobooks.series", title: "Series", pattern: "/audiobooks/series", source: "audiobooks/AudiobookGroupsPage.qml" },
        { name: "audiobooks.seriesBooks", title: "Series", pattern: "/audiobooks/series/:name", source: "audiobooks/AudiobookGroupPage.qml" },
        { name: "reading.home", title: "Reading", pattern: "/reading", source: "reading/ReadingHomePage.qml" },
        { name: "reading.publications", title: "All titles", pattern: "/reading/publications", source: "reading/ReadingTitlesPage.qml" },
        { name: "reading.publication", title: "Title", pattern: "/reading/publications/:publicId", source: "reading/ReadingTitlePage.qml" },
        { name: "reading.bookmarks", title: "Bookmarks", pattern: "/reading/bookmarks", source: "reading/ReadingMarksPage.qml" },
        { name: "books.books", title: "Books", pattern: "/reading/books", source: "books/BooksPage.qml" },
        { name: "books.authors", title: "Authors of books", pattern: "/reading/books/authors", source: "books/BookGroupsPage.qml" },
        { name: "books.author", title: "Author", pattern: "/reading/books/authors/:name", source: "books/BookGroupPage.qml" },
        { name: "books.series", title: "Series of books", pattern: "/reading/books/series", source: "books/BookGroupsPage.qml" },
        { name: "books.seriesBooks", title: "Series", pattern: "/reading/books/series/:name", source: "books/BookGroupPage.qml" },
        { name: "books.book", title: "Book", pattern: "/reading/books/:publicId", source: "books/BookPage.qml" },
        { name: "books.reader", title: "Book", pattern: "/reading/books/:publicId/read", source: "books/BookReaderPage.qml" },
        { name: "reading.issue", title: "Issue", pattern: "/reading/issues/:publicId", source: "reading/IssueReaderPage.qml" },
        { name: "people.list", title: "People", pattern: "/people", source: "PeoplePage.qml" },
        { name: "people.person", title: "Person", pattern: "/people/:publicId", source: "PersonDetailPage.qml" },
        { name: "search", title: "Search", pattern: "/search", source: "SearchPage.qml" },
        { name: "equalizer", title: "Equalizer", pattern: "/equalizer", source: "EqualizerPage.qml" },
        { name: "settings", title: "Settings", pattern: "/settings", source: "SettingsPage.qml" },
        { name: "downloads", title: "Downloads", pattern: "/downloads", source: "downloads/DownloadsPage.qml" },
        { name: "party.invitations", title: "Party invitations", pattern: "/party/invitations", source: "party/PartyInvitationsPage.qml" },
        { name: "party.rooms", title: "Party rooms", pattern: "/party/rooms", source: "party/PartyRoomsPage.qml" },
        { name: "party.room", title: "Party room", pattern: "/party/rooms/:publicId", source: "party/PartyRoomPage.qml" },
        { name: "party.link", title: "Party", pattern: "/party/:publicId", source: "party/PartyLinkPage.qml" },
        { name: "admin.overview", title: "Admin overview", pattern: "/admin", source: "admin/AdminOverviewPage.qml" },
        { name: "admin.library", title: "Admin libraries", pattern: "/admin/library", source: "admin/AdminLibraryPage.qml" },
        { name: "admin.libraryDetail", title: "Library", pattern: "/admin/library/:id", source: "admin/AdminLibraryDetailPage.qml" },
        { name: "admin.security", title: "Admin security", pattern: "/admin/security", source: "admin/AdminSecurityPage.qml" },
        { name: "admin.media", title: "Admin media", pattern: "/admin/media", source: "admin/AdminMediaPage.qml" },
        { name: "admin.radio", title: "Admin radio", pattern: "/admin/radio", source: "admin/AdminRadioPage.qml" },
        { name: "admin.analytics", title: "Admin analytics", pattern: "/admin/analytics", source: "admin/AdminAnalyticsPage.qml" },
        { name: "admin.settings", title: "Admin settings", pattern: "/admin/settings", source: "admin/AdminSettingsPage.qml" },
        { name: "admin.logs", title: "Admin logs", pattern: "/admin/logs", source: "admin/AdminLogsPage.qml" },
        { name: "admin.spans", title: "Admin spans", pattern: "/admin/spans", source: "admin/AdminSpansPage.qml" },
        { name: "admin.parties", title: "Admin parties", pattern: "/admin/parties", source: "admin/AdminPartiesPage.qml" }
    ]

    function decodeSegment(value) {
        try { return decodeURIComponent(String(value)); } catch (error) { return String(value); }
    }

    function splitPath(value) {
        const raw = String(value || "/").split("/");
        const out = [];
        for (let i = 0; i < raw.length; ++i) if (raw[i].length > 0) out.push(raw[i]);
        return out;
    }

    function matchRoute(route, path) {
        const patternParts = splitPath(route.pattern);
        const pathParts = splitPath(path);
        if (patternParts.length !== pathParts.length) return null;
        const params = {};
        let score = 0;
        for (let i = 0; i < patternParts.length; ++i) {
            const part = patternParts[i];
            if (part.charAt(0) === ":") {
                params[part.slice(1)] = decodeSegment(pathParts[i]);
            } else if (part !== pathParts[i]) {
                return null;
            } else {
                score += 100;
            }
        }
        return { params: params, score: score + patternParts.length };
    }

    function resolve(path) {
        let best = null;
        let bestRoute = null;
        for (let i = 0; i < routes.length; ++i) {
            const match = matchRoute(routes[i], path);
            if (match === null) continue;
            if (best === null || match.score > best.score) {
                best = match;
                bestRoute = routes[i];
            }
        }
        if (bestRoute === null) return null;
        const params = best !== null ? best.params : {};
        return {
            name: bestRoute.name,
            title: bestRoute.title,
            pattern: bestRoute.pattern,
            source: bestRoute.source,
            params: params,
            path: path
        };
    }

    function loadRoute() {
        if (!root.router) return;
        const match = root.resolve(root.router.path);
        if (match === null) {
            const media = typeof root.router.mediaOf === "function" ? root.router.mediaOf(root.router.path) : "";
            const fallback = media.length > 0 ? root.router.mediaRoots[media] : "/music";
            if (typeof root.router.replace === "function") root.router.replace(fallback);
            else if (typeof root.router.navigate === "function") root.router.navigate(fallback);
            return;
        }
        const page = root.currentScreen;
        const sameParams = JSON.stringify(root.currentMatch.params) === JSON.stringify(match.params);
        const stays = page && page.selfNavigating !== undefined && root.currentMatch.name === match.name
            && (sameParams || page.takesParams === true);
        root.currentMatch = match;
        if (stays) {
            if (!sameParams) page.params = match.params;
            page.route = root.router.route;
            return;
        }
        routeLoader.setSource(Qt.resolvedUrl(match.source), {
            controller: root.controller,
            router: root.router,
            params: match.params,
            route: root.router.route
        });
    }

    function focusInitial() {
        if (root.currentScreen && typeof root.currentScreen.focusInitial === "function") {
            root.currentScreen.focusInitial();
        } else if (root.currentScreen && root.currentScreen.forceActiveFocus) {
            root.currentScreen.forceActiveFocus();
        }
    }

    /** Behind the sign-in the focus belongs to its form. The shell asks again once it is shown. */
    function focusLoadedScreen() {
        if (root.visible && root.currentScreen && typeof root.currentScreen.focusInitial === "function") root.currentScreen.focusInitial();
    }

    /** Qt lets Tab start only from a Tab stop, which a screen is not, and otherwise goes to the window's first control. */
    function moveFocus(event) {
        event.accepted = !(event.modifiers & (Qt.ControlModifier | Qt.AltModifier));
        if (!event.accepted) return;
        // Backwards from an item that is no Tab stop, the chain can lead into that item.
        const next = root.Window.activeFocusItem.nextItemInFocusChain();
        if (event.key === Qt.Key_Backtab || event.modifiers & Qt.ShiftModifier)
            next.nextItemInFocusChain(false).forceActiveFocus(Qt.BacktabFocusReason);
        else next.forceActiveFocus(Qt.TabFocusReason);
    }

    Keys.onTabPressed: event => root.moveFocus(event)
    Keys.onBacktabPressed: event => root.moveFocus(event)

    Component.onCompleted: Qt.callLater(root.loadRoute)

    Connections {
        target: root.router
        enabled: root.router !== null
        ignoreUnknownSignals: true
        function onRouteChanged() { root.loadRoute(); }
    }

    Loader {
        id: routeLoader
        anchors.fill: parent
        onLoaded: {
            if (item) {
                // The screen takes the focus, so a reader starts with the name of the page.
                item.Accessible.role = Accessible.Pane
                item.Accessible.name = root.currentMatch.title
                item.Accessible.focusable = true
                root.screenLoaded(item)
                Qt.callLater(root.focusLoadedScreen)
            }
        }
    }
}
