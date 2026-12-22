import QtQuick
import Baander.DesktopTheme

/**
 * Resolves the desktop router path against the route table and loads the matching screen file
 * from Baander.Desktop.Screens. Screen contract: a root Item/FocusScope with `controller`,
 * `params`, `route` (and optionally `router`) properties and an optional `focusInitial()`.
 * A screen with a `selfNavigating` property reads the router's query itself: it stays loaded, with its
 * unsaved input, while only the query changes. The property is true while the screen itself navigates.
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
        { name: "music.home", pattern: "/music", source: "music/MusicHomePage.qml" },
        { name: "music.albums", pattern: "/music/albums", source: "music/MusicAlbumsPage.qml" },
        { name: "music.album", pattern: "/music/albums/:publicId", source: "music/MusicAlbumDetailPage.qml" },
        { name: "music.artists", pattern: "/music/artists", source: "music/MusicArtistsPage.qml" },
        { name: "music.artist", pattern: "/music/artists/:publicId", source: "music/MusicArtistDetailPage.qml" },
        { name: "music.songs", pattern: "/music/songs", source: "music/MusicSongsPage.qml" },
        { name: "music.song", pattern: "/music/songs/:publicId", source: "music/MusicSongDetailPage.qml" },
        { name: "music.genres", pattern: "/music/genres", source: "music/MusicGenresPage.qml" },
        { name: "music.browse", pattern: "/music/browse", source: "music/MusicBrowsePage.qml" },
        { name: "music.playlists", pattern: "/music/playlists", source: "music/MusicPlaylistsPage.qml" },
        { name: "music.playlist", pattern: "/music/playlists/:publicId", source: "music/MusicPlaylistDetailPage.qml" },
        { name: "music.favorites", pattern: "/music/favorites", source: "music/MusicFavoritesPage.qml" },
        { name: "music.radio", pattern: "/music/radio", source: "music/MusicRadioPage.qml" },
        { name: "movies.home", pattern: "/movies", source: "movies/MoviesHomePage.qml" },
        { name: "movies.browse", pattern: "/movies/browse", source: "movies/MoviesBrowsePage.qml" },
        { name: "movies.genres", pattern: "/movies/genres", source: "movies/MoviesGenresPage.qml" },
        { name: "movies.people", pattern: "/movies/people", source: "movies/MoviesPeoplePage.qml" },
        { name: "movies.collections", pattern: "/movies/collections", source: "movies/MoviesCollectionsPage.qml" },
        { name: "movies.collection", pattern: "/movies/collections/:publicId", source: "movies/MoviesCollectionDetailPage.qml" },
        { name: "movies.franchise", pattern: "/movies/franchises/:collectionId", source: "movies/MoviesFranchisePage.qml" },
        { name: "movies.favorites", pattern: "/movies/favorites", source: "movies/MoviesFavoritesPage.qml" },
        { name: "movies.recent", pattern: "/movies/recent", source: "movies/MoviesRecentlyWatchedPage.qml" },
        { name: "movies.directors", pattern: "/movies/directors", source: "movies/MoviesDirectorsPage.qml" },
        { name: "movies.director", pattern: "/movies/directors/:publicId", source: "movies/MoviesDirectorDetailPage.qml" },
        { name: "movies.movie", pattern: "/movies/:publicId", source: "movies/MovieDetailPage.qml" },
        { name: "tv.home", pattern: "/tv", source: "tv/TvHomePage.qml" },
        { name: "tv.shows", pattern: "/tv/shows", source: "tv/TvShowsPage.qml" },
        { name: "tv.browse", pattern: "/tv/browse", source: "tv/TvBrowsePage.qml" },
        { name: "tv.series", pattern: "/tv/series/:publicId", source: "tv/TvSeriesDetailPage.qml" },
        { name: "tv.episode", pattern: "/tv/episodes/:publicId", source: "tv/TvEpisodeDetailPage.qml" },
        { name: "podcasts.home", pattern: "/podcasts", source: "podcasts/PodcastsHomePage.qml" },
        { name: "concerts.home", pattern: "/concerts", source: "concerts/ConcertsHomePage.qml" },
        { name: "ebooks.home", pattern: "/ebooks", source: "ebooks/EbooksHomePage.qml" },
        { name: "people.list", pattern: "/people", source: "PeoplePage.qml" },
        { name: "people.person", pattern: "/people/:publicId", source: "PersonDetailPage.qml" },
        { name: "search", pattern: "/search", source: "SearchPage.qml" },
        { name: "equalizer", pattern: "/equalizer", source: "EqualizerPage.qml" },
        { name: "settings", pattern: "/settings", source: "SettingsPage.qml" },
        { name: "downloads", pattern: "/downloads", source: "downloads/DownloadsPage.qml" },
        { name: "party.invitations", pattern: "/party/invitations", source: "party/PartyInvitationsPage.qml" },
        { name: "party.rooms", pattern: "/party/rooms", source: "party/PartyRoomsPage.qml" },
        { name: "party.room", pattern: "/party/rooms/:publicId", source: "party/PartyRoomPage.qml" },
        { name: "party.link", pattern: "/party/:publicId", source: "party/PartyLinkPage.qml" },
        { name: "admin.overview", pattern: "/admin", source: "admin/AdminOverviewPage.qml" },
        { name: "admin.library", pattern: "/admin/library", source: "admin/AdminLibraryPage.qml" },
        { name: "admin.libraryDetail", pattern: "/admin/library/:id", source: "admin/AdminLibraryDetailPage.qml" },
        { name: "admin.security", pattern: "/admin/security", source: "admin/AdminSecurityPage.qml" },
        { name: "admin.media", pattern: "/admin/media", source: "admin/AdminMediaPage.qml" },
        { name: "admin.radio", pattern: "/admin/radio", source: "admin/AdminRadioPage.qml" },
        { name: "admin.analytics", pattern: "/admin/analytics", source: "admin/AdminAnalyticsPage.qml" },
        { name: "admin.settings", pattern: "/admin/settings", source: "admin/AdminSettingsPage.qml" },
        { name: "admin.logs", pattern: "/admin/logs", source: "admin/AdminLogsPage.qml" },
        { name: "admin.spans", pattern: "/admin/spans", source: "admin/AdminSpansPage.qml" },
        { name: "admin.parties", pattern: "/admin/parties", source: "admin/AdminPartiesPage.qml" }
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
            const mediaRoots = root.router && root.router.mediaRoots ? root.router.mediaRoots : {};
            const firstSegment = String(root.router.path || "").split("/")[1] || "";
            const fallback = mediaRoots[firstSegment] ? String(mediaRoots[firstSegment]) : "/music";
            if (typeof root.router.replace === "function") root.router.replace(fallback);
            else if (typeof root.router.navigate === "function") root.router.navigate(fallback);
            return;
        }
        const page = root.currentScreen;
        const stays = page && page.selfNavigating !== undefined && root.currentMatch.name === match.name
            && JSON.stringify(root.currentMatch.params) === JSON.stringify(match.params);
        root.currentMatch = match;
        if (stays) {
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
                root.screenLoaded(item)
                Qt.callLater(function() {
                    if (item && typeof item.focusInitial === "function") item.focusInitial();
                })
            }
        }
    }
}
