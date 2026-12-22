import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

TestCase {
    id: testCase
    name: "DesktopMusicBrowse"
    when: windowShown
    width: 1440
    height: 900

    function ok(data, status) {
        return {
            ok: true, status: status || 200, data: data, error: "", errorCode: "",
            errorReason: "", retryAfterSeconds: 0, networkError: 0
        };
    }

    function failure(status, message) {
        return {
            ok: false, status: status || 500, data: null, error: message || "Request failed.",
            errorCode: String(status || 500), errorReason: "", retryAfterSeconds: 0, networkError: 0
        };
    }

    function envelope(data, meta) {
        return { data: data, meta: meta || undefined };
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var routes: ({})
            property var requests: []

            function record(method, path, body, query) {
                requests.push({ method: method, path: path, body: body || ({}), query: query || ({}) });
            }

            function respond(method, path, body, query, callback) {
                const key = method + " " + path;
                let handler = routes[key];
                if (handler === undefined) handler = routes["*"];
                let response;
                if (typeof handler === "function") response = handler(body, query, path, method);
                else if (handler !== undefined) response = handler;
                else response = failure(404, "Unexpected request " + key);
                if (typeof callback === "function") callback(response);
            }

            function get(path, callback) { record("GET", path, null, {}); respond("GET", path, null, {}, callback); }
            function getWithQuery(path, query, callback) { record("GET", path, null, query); respond("GET", path, null, query, callback); }
            function post(path, body, callback) { record("POST", path, body, {}); respond("POST", path, body, {}, callback); }
            function postWithQuery(path, body, query, callback) { record("POST", path, body, query); respond("POST", path, body, query, callback); }
            function put(path, body, callback) { record("PUT", path, body, {}); respond("PUT", path, body, {}, callback); }
            function putWithQuery(path, body, query, callback) { record("PUT", path, body, query); respond("PUT", path, body, query, callback); }
            function patch(path, body, callback) { record("PATCH", path, body, {}); respond("PATCH", path, body, {}, callback); }
            function patchWithQuery(path, body, query, callback) { record("PATCH", path, body, query); respond("PATCH", path, body, query, callback); }
            function remove(path, body, callback) { record("DELETE", path, body, {}); respond("DELETE", path, body, {}, callback); }
            function removeWithQuery(path, body, query, callback) { record("DELETE", path, body, query); respond("DELETE", path, body, query, callback); }

            function lastRequest(method, path) {
                for (let i = requests.length - 1; i >= 0; --i) {
                    if (requests[i].method === method && requests[i].path === path) return requests[i];
                }
                return null;
            }
        }
    }

    Component {
        id: fakeControllerComponent
        QtObject {
            property QtObject playbackQueue: QtObject {
                property var queue: []
                property int currentIndex: 0
                property var currentTrack: ({})
                property string currentTitle: ""
                property string currentSubtitle: ""
                property string sourceTitle: ""
                property bool playing: false
                property bool hasQueue: false
                property var calls: []
                function startPlaylist(id, name, tracks, startIndex) {
                    calls.push({ fn: "startPlaylist", id: id, name: name, tracks: tracks, index: startIndex });
                    queue = tracks.slice();
                    currentIndex = 0;
                    currentTrack = tracks.length > 0 ? tracks[0] : ({});
                    currentTitle = currentTrack.title || "";
                    sourceTitle = name;
                    playing = tracks.length > 0;
                    hasQueue = tracks.length > 0;
                    return tracks.length > 0;
                }
                function playAt(index) { calls.push({ fn: "playAt", index: index }); currentIndex = index; if (index < queue.length) currentTrack = queue[index]; playing = true; }
                function previous() {}
                function next() {}
                function togglePlaying() {}
                function clear() {}
            }
        }
    }

    Component {
        id: fakeAuthComponent
        QtObject {
            property bool authenticated: true
            property string publicId: "viewer1"
            property bool isAdmin: false
            property var roles: []
        }
    }

    Component {
        id: fakeRouterComponent
        QtObject {
            property string path: "/music"
            property var query: ({})
            property var navigations: []
            property bool canGoBack: false
            function navigate(target) { navigations.push(String(target)); path = String(target); }
            function back() { return false; }
        }
    }

    Component {
        id: toastHostComponent
        QtObject {
            property var shown: []
            function notify(text, kind) { shown = shown.concat([String(text)]); }
        }
    }

    Component { id: songsComponent; MusicSongsPage { anchors.fill: parent } }
    Component { id: browseComponent; MusicBrowsePage { anchors.fill: parent } }

    function createApi(routes) {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        api.routes = routes;
        return api;
    }

    function createController() {
        return createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
    }

    function createRouter(query) {
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
        router.query = query || ({});
        return router;
    }

    function test_songs_column_browser_loads_cascades_plays_and_navigates() {
        const api = createApi({
            "GET /api/genres/": ok(envelope([
                { publicId: "g1", name: "Rock", slug: "rock" },
                { publicId: "g2", name: "Jazz", slug: "jazz" }
            ])),
            "GET /api/artists/": ok(envelope([
                { publicId: "artist1", name: "Artist One" },
                { publicId: "artist2", name: "Artist Two" }
            ], { current_page: 1, last_page: 1 })),
            "GET /api/albums/": ok(envelope([
                { publicId: "album1", title: "Album One", year: 2001, artists: [{ name: "Artist One" }] }
            ], { current_page: 1, last_page: 1 })),
            "GET /api/songs/": ok(envelope([
                { publicId: "song1", title: "Song One", artistName: "Artist One", albumName: "Album One", albumId: "album1", available: true, length: 200 },
                { publicId: "song2", title: "Song Two", artistName: "Artist Two", albumName: "Album One", albumId: "album1", available: false, length: 180 }
            ], { next_cursor: null, prev_cursor: null, has_next_page: false, has_previous_page: false, total: 2, per_page: 100, stale_cursor: false }))
        });
        const controller = createController();
        const router = createRouter();
        const page = createTemporaryObject(songsComponent, testCase.Window.window.contentItem, {
            api: api, controller: controller, router: router, auth: createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem)
        });
        wait(0);
        const browser = page.columnBrowser;
        compare(page.title, "Songs");
        compare(browser.genres.length, 2);
        compare(browser.artists.length, 2);
        compare(browser.albums.length, 1);
        compare(browser.songs.length, 2);
        compare(browser.genreColumn.items.length, 2);
        compare(browser.genreColumn.listView.count, 3);
        compare(browser.songsList.count, 2);
        compare(browser.genreColumn.rows[0].isAll, true);
        const shell = createTemporaryObject(selectionHostComponent, testCase);
        DesktopSelection.host = shell;
        browser.songsList.itemAtIndex(1).selected();
        DesktopSelection.host = null;
        compare(shell.followed, ["song", "song2"]);
        compare(browser.focusedSongIndex, 1);
        verify(Math.abs(browser.genreColumn.width - browser.width / 3) <= 1);
        verify(browser.topHeight > 0 && browser.topHeight < browser.height);
        compare(browser.songsHeader.height, 32);
        compare(browser.songTableHeader.height, 30);

        browser.selectGenre("g1");
        let request = api.lastRequest("GET", "/api/artists/");
        compare(request.query.genre, "rock");
        compare(browser.selectedGenreId, "g1");
        compare(browser.selectedArtistId, "");
        compare(api.lastRequest("GET", "/api/songs/").query.genres, "rock");

        browser.selectArtist("artist1");
        compare(api.lastRequest("GET", "/api/albums/").query.artistId, "artist1");
        compare(api.lastRequest("GET", "/api/songs/").query.artistId, "artist1");

        browser.selectAlbum("album1");
        compare(api.lastRequest("GET", "/api/songs/").query.albumId, "album1");
        compare(browser.selectedAlbumTitle, "Album One");

        browser.playSong(0);
        compare(controller.playbackQueue.calls.length, 1);
        compare(controller.playbackQueue.calls[0].id, "album1");
        compare(controller.playbackQueue.calls[0].tracks[0].publicId, "song1");

        const toasts = createTemporaryObject(toastHostComponent, testCase);
        DesktopToasts.host = toasts;
        browser.playSong(1);
        DesktopToasts.host = null;
        compare(toasts.shown, ["This song is unavailable."]);

        browser.openSongDetails(0);
        compare(router.navigations[router.navigations.length - 1], "/music/songs/song1");
        browser.openAddDialog(0);
        wait(0);
        verify(browser.addDialog.opened);
        browser.addDialog.close();

        browser.albumColumn.selectIndex(0);
        wait(0);
        compare(browser.selectedAlbumId, "");
        verify(api.lastRequest("GET", "/api/songs/").query.albumId === undefined);
        browser.artistColumn.selectIndex(0);
        wait(0);
        compare(browser.selectedArtistId, "");
        verify(api.lastRequest("GET", "/api/albums/").query.artistId === undefined);
        browser.genreColumn.selectIndex(0);
        wait(0);
        compare(browser.selectedGenreId, "");
        compare(browser.selectedGenreSlug, "");
        verify(api.lastRequest("GET", "/api/artists/").query.genre === undefined);
    }

    Component {
        id: selectionHostComponent
        QtObject {
            property var followed: []
            function followItem(kind, publicId) { followed = [kind, publicId]; }
        }
    }

    function test_songs_column_browser_surfaces_load_errors_and_retry() {
        const routes = {
            "GET /api/genres/": failure(500, "Genres down"),
            "GET /api/artists/": failure(500, "Artists down"),
            "GET /api/albums/": failure(500, "Albums down"),
            "GET /api/songs/": failure(500, "Songs down")
        };
        const api = createApi(routes);
        const page = createTemporaryObject(songsComponent, testCase.Window.window.contentItem, {
            api: api, controller: createController(), router: createRouter(),
            auth: createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem)
        });
        wait(0);
        const browser = page.columnBrowser;
        compare(browser.genresError, "Genres down");
        compare(browser.songsError, "Songs down");
        routes["GET /api/songs/"] = ok(envelope([
            { publicId: "song1", title: "Song One", available: true }
        ], { next_cursor: null, has_next_page: false, total: 1 }));
        api.routes = routes;
        browser.loadSongs();
        wait(0);
        compare(browser.songsError, "");
        compare(browser.songs.length, 1);
    }

    function test_browse_modes_grid_list_timeline_activity_discover_and_columns() {
        const api = createApi({
            "GET /api/genres/": ok(envelope([{ publicId: "g1", name: "Rock", slug: "rock" }])),
            "GET /api/artists/": ok(envelope([{ publicId: "artist1", name: "Artist One" }], { current_page: 1, last_page: 1 })),
            "GET /api/albums/": function(body, query) {
                if (query.sort === "year") {
                    return ok(envelope([
                        { publicId: "album90", title: "Nineties", year: 1999, artists: [] },
                        { publicId: "album00", title: "Noughties", year: 2005, artists: [] },
                        { publicId: "albumNoYear", title: "No Year", year: null, artists: [] }
                    ], { current_page: 1, last_page: 1, per_page: 100, total: 3 }));
                }
                const pageNumber = Number(query.page) || 1;
                return ok(envelope(
                    pageNumber === 1
                        ? [{ publicId: "album1", title: "Album One", year: 2020, artists: [{ name: "Artist One" }], coverImage: { url: "http://baander.app/a1.jpg" } }]
                        : [{ publicId: "album2", title: "Album Two", year: 2021, artists: [] }],
                    { current_page: pageNumber, last_page: 2, per_page: 24, total: 2 }
                ));
            },
            "GET /api/songs/": function(body, query) {
                if (query.cursor === "cursor1") {
                    return ok(envelope([
                        { publicId: "song3", title: "Song Three", artistName: "Artist One", albumName: "Album One", albumId: "album1", available: true, length: 100 }
                    ], { next_cursor: null, prev_cursor: "cursor0", has_next_page: false, has_previous_page: true, total: 3, per_page: 100, stale_cursor: false }));
                }
                return ok(envelope([
                    { publicId: "song1", title: "Song One", artistName: "Artist One", albumName: "Album One", albumId: "album1", available: true, length: 200 },
                    { publicId: "song2", title: "Song Two", artistName: "Artist Two", albumName: "Album Two", albumId: "album2", available: true, length: 180 }
                ], { next_cursor: "cursor1", prev_cursor: null, has_next_page: true, has_previous_page: false, total: 3, per_page: 100, stale_cursor: false }));
            },
            "GET /api/activity/history": function(body, query) {
                const offset = Number(query.offset) || 0;
                const now = new Date().toISOString();
                if (offset === 0) {
                    return ok(envelope([
                        { publicId: "act1", songId: "song1", songTitle: "Played One", artistName: "Artist One", albumName: "Album One", albumId: "album1", songAvailable: true, playCount: 3, lastPlayedAt: now, createdAt: now }
                    ], { total: 2, limit: 50, offset: 0 }));
                }
                return ok(envelope([
                    { publicId: "act2", songId: "song2", songTitle: "Played Two", artistName: "Artist Two", albumName: "Album Two", albumId: "album2", songAvailable: true, playCount: 1, lastPlayedAt: "2020-01-01T00:00:00Z", createdAt: "2020-01-01T00:00:00Z" }
                ], { total: 2, limit: 50, offset: 1 }));
            },
            "GET /api/recommendations/": ok(envelope([
                { public_id: "rec1", name: "default", source_type: "album", source_id: "album1", sourceName: "Album One", target_type: "album", target_id: "album2", targetTitle: "Album Two", targetArtistName: "Artist Two", coverImageUrl: "http://baander.app/rec.jpg", position: 2 },
                { public_id: "rec2", name: "default", source_type: "album", source_id: "album1", sourceName: "Album One", target_type: "artist", target_id: "artist2", targetTitle: "Artist Two", position: 1 }
            ]))
        });
        const controller = createController();
        const router = createRouter();
        const page = createTemporaryObject(browseComponent, testCase.Window.window.contentItem, {
            api: api, controller: controller, router: router, auth: createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem)
        });
        wait(0);
        compare(page.title, "Browse Music");
        compare(page.viewMode, "grid");
        compare(page.state, "ready");
        compare(page.albums.length, 1);
        verify(page.gridLoadMore.visible);
        page.gridLoadMore.activate();
        wait(0);
        compare(page.albums.length, 2);
        verify(!page.gridLoadMore.visible);

        page.setViewMode("list");
        wait(0);
        compare(page.state, "ready");
        compare(page.songs.length, 2);
        const songCountLabel = findChild(page, "musicBrowseListCount");
        verify(songCountLabel !== null);
        verify(songCountLabel.visible);
        verify(Math.abs((songCountLabel.y + songCountLabel.height / 2) - songCountLabel.parent.height / 2) < 1.5,
               "list count label must be vertically centered in the filter row");
        verify(page.listLoadMore.visible);
        page.listLoadMore.activate();
        wait(0);
        compare(page.songs.length, 3);
        compare(api.lastRequest("GET", "/api/songs/").query.cursor, "cursor1");
        page.sortCombo.selectIndex(1);
        wait(0);
        compare(api.lastRequest("GET", "/api/songs/").query.sort, "artist");
        page.orderCombo.selectIndex(1);
        wait(0);
        compare(api.lastRequest("GET", "/api/songs/").query.order, "desc");

        const listHeader = page.listHeader;
        compare(listHeader.orderedColumns().length, 6);
        listHeader.columnMenu.showAt(10, 10);
        wait(0);
        compare(listHeader.columnMenu.opened, true);
        const yearToggle = findChild(listHeader.columnMenu.contentItem, "musicListColumnToggle-year");
        verify(yearToggle !== null);
        yearToggle.toggle();
        wait(0);
        compare(page.visibleColumns.indexOf("year"), -1);
        compare(listHeader.orderedColumns().length, 5);
        yearToggle.toggle();
        wait(0);
        verify(page.visibleColumns.indexOf("year") >= 0);
        listHeader.columnMenu.close();
        page.sortByField("year");
        wait(0);
        compare(api.lastRequest("GET", "/api/songs/").query.sort, "year");
        const listRow = findChild(page, "musicBrowseSongRow-0");
        verify(listRow !== null);
        mouseClick(listRow, 40, 20, Qt.RightButton);
        wait(0);
        compare(listRow.contextMenu.menu.opened, true);
        listRow.contextMenu.menu.close();

        page.setViewMode("timeline");
        wait(0);
        compare(page.state, "ready");
        compare(page.timelineAlbums.length, 3);
        compare(page.timelineGroups.length, 3);
        compare(page.timelineGroups[0].label, "2000s");
        compare(page.timelineGroups[1].label, "1990s");
        compare(page.timelineGroups[2].label, "Unknown");

        page.setViewMode("activity");
        wait(0);
        compare(page.state, "ready");
        compare(page.activityEntries.length, 1);
        compare(page.activityGroups[0].label, "Today");
        verify(page.activityLoadMore.visible);
        page.activityLoadMore.activate();
        wait(0);
        compare(page.activityEntries.length, 2);
        compare(api.lastRequest("GET", "/api/activity/history").query.offset, 1);
        verify(!page.activityLoadMore.visible);
        page.playActivityEntry(page.activityEntries[0]);
        compare(controller.playbackQueue.calls.length, 1);
        compare(controller.playbackQueue.calls[0].tracks[0].publicId, "song1");

        page.setViewMode("discover");
        wait(0);
        compare(page.state, "ready");
        compare(page.recommendations.length, 2);
        compare(page.discoverClusters.length, 1);
        compare(page.discoverClusters[0].sourceName, "Album One");
        compare(page.discoverClusters[0].items[0].target_id, "artist2");
        page.openRecommendation(page.discoverClusters[0].items[0]);
        compare(router.navigations[router.navigations.length - 1], "/music/artists/artist2");
        page.openRecommendation(page.discoverClusters[0].items[1]);
        compare(router.navigations[router.navigations.length - 1], "/music/albums/album2");
        page.refreshButton.activate();
        wait(0);
        compare(page.state, "ready");

        page.setViewMode("columns");
        wait(0);
        verify(page.columnsLoader.item !== null);
        compare(page.columnsLoader.item.genres.length, 1);
    }

    function test_browse_error_retry_and_initial_view_query() {
        const routes = {
            "GET /api/albums/": failure(503, "Catalog unavailable"),
            "GET /api/songs/": ok(envelope([], { next_cursor: null, has_next_page: false, total: 0 }))
        };
        const api = createApi(routes);
        const page = createTemporaryObject(browseComponent, testCase.Window.window.contentItem, {
            api: api, controller: createController(), router: createRouter({ view: "grid" }),
            auth: createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem)
        });
        wait(0);
        compare(page.viewMode, "grid");
        compare(page.state, "error");
        compare(page.errorMessage, "Catalog unavailable");
        verify(page.stateView.errorState.visible);
        routes["GET /api/albums/"] = ok(envelope([], { current_page: 1, last_page: 1, per_page: 24, total: 0 }));
        api.routes = routes;
        page.stateView.errorState.retryButton.activate();
        wait(0);
        compare(page.state, "empty");
        verify(page.stateView.emptyState.visible);

        const listPage = createTemporaryObject(browseComponent, testCase.Window.window.contentItem, {
            api: api, controller: createController(), router: createRouter({ view: "list" }),
            auth: createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem)
        });
        wait(0);
        compare(listPage.viewMode, "list");
        compare(listPage.state, "empty");
    }
}
