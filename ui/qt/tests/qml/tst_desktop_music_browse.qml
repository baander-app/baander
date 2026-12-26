import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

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
            property QtObject musicEngine: QtObject { property var currentTrack: ({}) }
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

    /** The shell's part in a selection, which marks the item the details panel holds. */
    Component {
        id: selectionHostComponent
        QtObject {
            property QtObject contextPanel: QtObject {
                property QtObject details: QtObject {
                    property string kind: ""
                    property string publicId: ""
                }
            }
            function followItem(kind, publicId) {
                contextPanel.details.kind = kind;
                contextPanel.details.publicId = publicId;
            }
            function selectItem(kind, publicId) { followItem(kind, publicId); }
        }
    }

    /** Stands for the settings of this device, which pages find under this name. */
    property QtObject desktopSettings: QtObject {
        property var kept: ({})
        function viewState(account, name) { return kept[account + "/" + name] || ""; }
        function setViewState(account, name, value) { kept[account + "/" + name] = value; }
    }

    property var selection: null
    property var toasts: null

    function init() {
        testCase.desktopSettings.kept = {};
        testCase.selection = createTemporaryObject(selectionHostComponent, testCase);
        testCase.toasts = createTemporaryObject(toastHostComponent, testCase);
        DesktopSelection.host = testCase.selection;
        DesktopToasts.host = testCase.toasts;
    }

    function cleanup() {
        DesktopSelection.host = null;
        DesktopToasts.host = null;
        DesktopTheme.textScale = 1;
    }

    function openBrowse(routes, view) {
        const api = createApi(routes);
        const page = createTemporaryObject(browseComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: createController(), router: createRouter(view ? { view: view } : {}),
            auth: createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem)
        });
        tryVerify(() => !page.view.read.loading);
        return page;
    }

    function openSongs(api) {
        const page = createTemporaryObject(songsComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: createController(), router: createRouter(),
            auth: createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem)
        });
        const browser = page.columnBrowser;
        tryVerify(() => [browser.genreColumn, browser.artistColumn, browser.albumColumn].every(column => !column.loading));
        tryVerify(() => browser.songsList.visible || findChild(browser, "columnBrowserSongsRetry").visible);
        return page;
    }

    /** The query of the last request to a path that `matches`. */
    function asked(api, path, matches) {
        tryVerify(() => matches(api.lastRequest("GET", path).query), 5000, path);
    }

    function songRow(view, index) {
        waitForItemPolished(view.list);
        return view.list.itemAtIndex(index);
    }

    readonly property var songRoutes: ({
        "GET /api/songs/": function(body, query) {
            const page = query.cursor ? Number(query.cursor) : 0;
            const songs = [];
            for (let i = page * 100; i < page * 100 + 100; ++i) {
                songs.push({ publicId: "song" + i, title: "Song " + i, artistName: "Artist", albumName: "Album",
                             albumId: "album1", available: i !== 2, length: 200, year: 2001, bitrate: 320000 });
            }
            return ok(envelope(songs, { next_cursor: page < 2 ? String(page + 1) : null, has_next_page: page < 2, total: 300 }));
        }
    })

    Component { id: songsComponent; MusicSongsPage { anchors.fill: parent } }
    Component { id: browseComponent; MusicBrowsePage { anchors.fill: parent } }

    function createApi(routes) {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        api.routes = routes;
        return api;
    }

    Component { id: clientComponent; ScriptedClient {} }

    /** The client core over the same routes. */
    function createClient(api) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api });
        tryCompare(client, "current", true);
        return client;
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
        const page = openSongs(api);
        const controller = page.controller;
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
        tryVerify(() => browser.songsList.itemAtIndex(1) !== null);
        const second = browser.songsList.itemAtIndex(1);
        waitForItemPolished(browser.songsList);
        mouseClick(second, 100, 10);
        compare(testCase.selection.contextPanel.details.publicId, "song2");
        compare(controller.playbackQueue.calls.length, 0);
        compare(browser.songsList.currentIndex, 1);
        verify(Math.abs(browser.genreColumn.width - browser.width / 3) <= 1);
        verify(browser.topHeight > 0 && browser.topHeight < browser.height);
        compare(browser.songsHeader.height, 32);
        compare(browser.songTableHeader.height, 30);

        browser.selectGenre("g1");
        asked(api, "/api/artists/", query => query.genre === "rock");
        compare(browser.selectedGenreId, "g1");
        compare(browser.selectedArtistId, "");
        asked(api, "/api/songs/", query => query.genres === "rock");
        tryVerify(() => browser.artists.length === 2);

        browser.selectArtist("artist1");
        asked(api, "/api/albums/", query => query.artistId === "artist1");
        asked(api, "/api/songs/", query => query.artistId === "artist1");
        tryVerify(() => browser.albums.length === 1);

        browser.selectAlbum("album1");
        asked(api, "/api/songs/", query => query.albumId === "album1");
        compare(browser.selectedAlbumTitle, "Album One");
        tryVerify(() => browser.songs.length === 2);

        browser.playSong(0);
        compare(controller.playbackQueue.calls.length, 1);
        compare(controller.playbackQueue.calls[0].id, "album1");
        compare(controller.playbackQueue.calls[0].tracks[0].publicId, "song1");

        browser.playSong(1);
        compare(testCase.toasts.shown, ["This song is unavailable."]);

        browser.albumColumn.selectIndex(0);
        compare(browser.selectedAlbumId, "");
        asked(api, "/api/songs/", query => query.albumId === undefined);
        browser.artistColumn.selectIndex(0);
        compare(browser.selectedArtistId, "");
        asked(api, "/api/albums/", query => query.artistId === undefined);
        browser.genreColumn.selectIndex(0);
        compare(browser.selectedGenreId, "");
        compare(browser.selectedGenreSlug, "");
        asked(api, "/api/artists/", query => query.genre === undefined);
    }

    ScreenReader { id: reader }

    function test_the_column_browser_is_used_from_the_keyboard_and_left_again() {
        const rows = (key, names) => names.map((name, index) => ({ publicId: key + index, name: name, title: name, slug: key + index, available: true }));
        const pages = { current_page: 1, last_page: 1 };
        const api = createApi({
            "GET /api/genres/": ok(envelope(rows("g", ["Jazz", "Rock"]))),
            "GET /api/artists/": ok(envelope(rows("r", ["Ada", "Bo"]), pages)),
            "GET /api/albums/": ok(envelope(rows("a", ["Early", "Late"]), pages)),
            "GET /api/songs/": ok(envelope(rows("s", ["One", "Two", "Three"]), { next_cursor: null, has_next_page: false, total: 3 }))
        });
        const page = openSongs(api);
        const browser = page.columnBrowser;
        const heard = () => reader.read(testCase.Window.window.activeFocusItem);
        page.focusInitial();
        tryVerify(() => browser.genreColumn.activeFocus);
        compare(heard().name, "All");
        keyClick(Qt.Key_Down);
        compare(browser.selectedGenreId, "g0");
        compare(heard().name, "Jazz");
        compare(heard().role, "ListItem");
        verify(heard().states.indexOf("selected") >= 0);
        // A list takes focus once it has laid out its rows, a frame after their answer arrived.
        const filled = () => [browser.artistColumn.listView, browser.albumColumn.listView, browser.songsList]
            .every(list => list.visible && list.itemAtIndex(0) !== null) && browser.songsList.activeFocusOnTab;
        asked(api, "/api/songs/", query => query.genres === "g0");
        tryVerify(filled);
        keyClick(Qt.Key_Home);
        compare(browser.selectedGenreId, "");
        asked(api, "/api/songs/", query => query.genres === undefined);
        tryVerify(filled);

        const stops = [browser.artistColumn, browser.albumColumn, browser.handle, browser.songsList];
        for (const stop of stops) {
            keyClick(Qt.Key_Tab);
            verify(stop.activeFocus, stop + " has no focus");
        }
        compare(heard().name, "One");
        keyClick(Qt.Key_End);
        compare(heard().name, "Three");
        keyClick(Qt.Key_Up);
        keyClick(Qt.Key_Return);
        compare(page.controller.playbackQueue.calls.length, 1);
        compare(page.controller.playbackQueue.calls[0].tracks[page.controller.playbackQueue.calls[0].index].publicId, "s1");
        keyClick(Qt.Key_F10, Qt.ShiftModifier);
        const row = browser.songsList.currentItem;
        tryVerify(() => row.contextMenu.item.menu.opened);
        keyClick(Qt.Key_Escape);
        tryVerify(() => row.activeFocus);

        for (const stop of stops.slice(0, -1).reverse().concat([browser.genreColumn])) {
            keyClick(Qt.Key_Tab, Qt.ShiftModifier);
            verify(stop.activeFocus, stop + " has no focus on the way back");
        }
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        verify(!browser.genreColumn.activeFocus, "Shift+Tab does not leave the first column");

        browser.handle.forceActiveFocus();
        const height = browser.topHeight;
        keyClick(Qt.Key_Down);
        compare(browser.topHeight, height + 24);
        keyClick(Qt.Key_Home);
        compare(browser.topHeight, height);
    }

    function test_a_song_brings_the_cover_of_its_album_to_the_player() {
        const songs = [
            { publicId: "song1", title: "One", albumId: "album1", available: true },
            { publicId: "song2", title: "Two", albumId: "album2", available: true, coverImage: { url: "http://baander.app/two.jpg" } },
            { publicId: "song3", title: "Three", albumId: "album3", available: true, coverImage: null }
        ];
        const nothing = ok(envelope([], { current_page: 1, last_page: 1 }));
        const routes = {
            "GET /api/genres/": nothing, "GET /api/artists/": nothing, "GET /api/albums/": nothing,
            "GET /api/songs/": ok(envelope(songs, { next_cursor: null, has_next_page: false, total: 3 }))
        };
        const covers = calls => calls[0].tracks.map(track => track.artworkUrl || "");
        const wanted = ["/api/albums/album1/cover?preset=small", "http://baander.app/two.jpg", ""];

        const page = openSongs(createApi(routes));
        page.columnBrowser.playSong(0);
        compare(covers(page.controller.playbackQueue.calls), wanted);

        const list = openBrowse(routes, "list");
        mouseDoubleClickSequence(songRow(list.view, 0), 100, 10);
        compare(covers(list.controller.playbackQueue.calls), wanted);
    }

    function test_songs_column_browser_surfaces_load_errors_and_retry() {
        const routes = {
            "GET /api/genres/": failure(500, "Genres down"),
            "GET /api/artists/": failure(500, "Artists down"),
            "GET /api/albums/": failure(500, "Albums down"),
            "GET /api/songs/": failure(500, "Songs down")
        };
        const api = createApi(routes);
        const page = openSongs(api);
        const browser = page.columnBrowser;
        compare(browser.genreColumn.errorMessage, "Genres down");
        compare(browser.artistColumn.errorMessage, "Artists down");
        verify(findChild(browser, "columnBrowserSongsRetry").visible);
        routes["GET /api/songs/"] = ok(envelope([
            { publicId: "song1", title: "Song One", available: true }
        ], { next_cursor: null, has_next_page: false, total: 1 }));
        api.routes = routes;
        findChild(browser, "columnBrowserSongsRetry").activate();
        tryVerify(() => browser.songs.length === 1);
        compare(browser.genreColumn.errorMessage, "Genres down");
    }

    function test_grid_reads_more_albums_on_request() {
        const page = openBrowse({
            "GET /api/albums/": function(body, query) {
                return ok(envelope([{ publicId: "album" + query.page, title: "Album " + query.page, artists: [] }],
                                   { current_page: query.page, last_page: 2, per_page: 24, total: 2 }));
            }
        });
        compare(page.title, "Browse Music");
        compare(page.viewMode, "grid");
        tryCompare(page.view.cards, "count", 1);
        verify(page.view.loadMore.button.visible);
        page.view.loadMore.button.activate();
        tryCompare(page.view.cards, "count", 2);
        verify(!page.view.loadMore.visible);
    }

    function test_song_list_sorts_from_its_header_and_reads_on_near_its_end() {
        const page = openBrowse(testCase.songRoutes, "list");
        const view = page.view;
        const query = () => page.client.server.lastRequest("GET", "/api/songs/").query;
        const count = findChild(page, "musicBrowseListCount");
        compare(count.text, "300 songs");
        tryVerify(() => Math.abs((count.y + count.height / 2) - count.parent.height / 2) < 1.5, 1000,
                  "list count label must be vertically centered in the filter row");
        compare(view.read.rows.length, 100);
        compare(songRow(view, 0).height, 32);

        view.list.positionViewAtEnd();
        tryVerify(() => view.read.rows.length === 200);
        compare(String(query().cursor), "1");

        const year = findChild(view.header, "musicListHeader-year");
        const ordered = (sort, order) => {
            asked(page.client.server, "/api/songs/", query => query.sort === sort && query.order === order);
            tryCompare(view.read, "loading", false);
        };
        mouseClick(year, 10, 10);
        ordered("year", "asc");
        compare(view.read.rows.length, 100);
        mouseClick(year, 10, 10);
        ordered("year", "desc");
        mouseClick(year, 10, 10);
        ordered("title", "asc");

        view.sortCombo.selectIndex(1);
        ordered("artist", "asc");
        view.orderCombo.selectIndex(1);
        ordered("artist", "desc");
    }

    function test_song_list_rows_select_play_and_mark_the_song_that_plays() {
        const page = openBrowse(testCase.songRoutes, "list");
        const calls = page.controller.playbackQueue.calls;
        const rows = [0, 1, 2].map(index => songRow(page.view, index));

        mouseClick(rows[1], 100, 10);
        verify(rows[1].selected);
        verify(!rows[0].selected);
        compare(calls.length, 0);
        mouseDoubleClickSequence(rows[1], 100, 10);
        compare(calls.length, 1);
        compare(calls[0].tracks[calls[0].index].publicId, "song1");

        rows[0].forceActiveFocus();
        keyClick(Qt.Key_Down);
        verify(rows[1].activeFocus);
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Return);
        compare(calls.length, 1);
        compare(testCase.toasts.shown, ["This song is unavailable."]);

        page.controller.musicEngine.currentTrack = { publicId: "song1" };
        verify(rows[1].playing);
        verify(!rows[0].playing);

        mouseClick(rows[0], 40, 20, Qt.RightButton);
        compare(rows[0].contextMenu.item.menu.opened, true);
        rows[0].contextMenu.item.menu.close();
    }

    /** The IDs of the selected entries. */
    function chosen(view) { return view.selection.rows.chosen.map(entry => entry.publicId); }

    function test_several_songs_of_the_list_are_selected_and_the_keys_scroll_to_them() {
        const view = openBrowse(testCase.songRoutes, "list").view;
        const row = songRow(view, 3);
        mouseClick(row, 100, 10);
        for (let i = 0; i < 40; ++i) keyClick(Qt.Key_Down, Qt.ShiftModifier);
        compare(view.selection.rows.count, 41);
        const last = view.list.itemAtIndex(43);
        verify(last !== null && last.activeFocus && last.marked);
        verify(last.y + last.height <= view.list.contentY + view.list.height + 1, "the last one stays above the bar");
        keyClick(Qt.Key_A, Qt.ControlModifier);
        compare(view.selection.rows.count, 100);
        view.list.positionViewAtEnd();
        tryVerify(() => view.read.rows.length === 200);
        compare(view.selection.rows.count, 100);
        view.sortBy("year", "asc");
        tryVerify(() => view.selection.rows.count > 0 && !view.read.loading);
    }

    function test_several_songs_below_the_columns_are_selected() {
        const songs = ["one", "two", "three"].map(name => ({ publicId: name, title: name, available: true, length: 60 }));
        const browser = openSongs(createApi({
            "GET /api/genres/": ok(envelope([])), "GET /api/artists/": ok(envelope([])), "GET /api/albums/": ok(envelope([])),
            "GET /api/songs/": ok(envelope(songs, { next_cursor: null, has_next_page: false, total: 3 }))
        })).columnBrowser;
        tryVerify(() => browser.songsList.itemAtIndex(2) !== null);
        waitForItemPolished(browser.songsList);
        mouseClick(browser.songsList.itemAtIndex(0), 200, 10);
        keyClick(Qt.Key_Down, Qt.ShiftModifier);
        compare(chosen(browser), ["one", "two"]);
        verify(browser.songsList.itemAtIndex(1).activeFocus);
        mouseClick(browser.songsList.itemAtIndex(2), 200, 10, Qt.LeftButton, Qt.ControlModifier);
        compare(chosen(browser), ["one", "two", "three"]);
        tryCompare(browser.selection, "text", "3 songs · 3 min");
        keyClick(Qt.Key_Up);
        verify(browser.songsList.itemAtIndex(1).activeFocus, "the arrows alone only move");
        compare(browser.selection.rows.count, 3);
    }

    function test_plays_of_several_days_are_selected_together() {
        const now = new Date().toISOString();
        const entry = (id, song, at) => ({ publicId: id, songId: song, songTitle: song, artistName: "", albumTitle: "", songAvailable: true,
                                           playCount: 1, lastPlayedAt: at, createdAt: at });
        const view = openBrowse({ "GET /api/activity/history": ok(envelope([entry("a1", "s1", now), entry("a2", "s2", now),
            entry("a3", "s3", "2020-01-01T00:00:00Z")], { total: 3, limit: 50, offset: 0 })) }, "activity").view;
        verify(waitForPolish(testCase.Window.window));
        const row = findChild(view, "musicActivityRow-a2");
        mouseClick(row, 200, 20);
        keyClick(Qt.Key_Down, Qt.ShiftModifier);
        compare(chosen(view), ["a2", "a3"]);
        verify(findChild(view, "musicActivityRow-a3").activeFocus);
        verify(findChild(row, "musicArtworkMark").visible);
        compare(view.selection.songs().map(song => song.publicId), ["s2", "s3"]);
    }

    function test_columns_and_view_return_after_a_restart() {
        const before = openBrowse(testCase.songRoutes);
        compare(before.viewMode, "grid");
        before.setViewMode("list");
        const header = before.view.header;
        const shown = () => header.layout.shown.map(column => column.id);
        waitForItemPolished(header);
        compare(shown(), ["#", "title", "artist", "album", "year", "duration"]);

        header.columnMenu.showAt(10, 10);
        const toggles = header.columnMenu.contentItem;
        tryVerify(() => findChild(toggles, "musicListColumnToggle-bitrate") !== null);
        findChild(toggles, "musicListColumnToggle-year").toggle();
        findChild(toggles, "musicListColumnToggle-bitrate").toggle();
        header.columnMenu.close();
        compare(shown(), ["#", "title", "artist", "album", "duration", "bitrate"]);
        tryVerify(() => !header.columnMenu.visible);

        // The edge follows the pointer, so the drag is given in the header's coordinates.
        const edge = findChild(header, "musicListResize-artist");
        const width = header.layout.fitted.artist;
        waitForItemPolished(edge.parent.parent);
        const grip = edge.mapToItem(header, 3, 10).x;
        mousePress(header, grip, 10);
        for (const step of [10, 25, 40]) mouseMove(header, grip + step, 10, -1, Qt.LeftButton);
        mouseRelease(header, grip + 40, 10);
        verify(Math.abs(header.layout.fitted.artist - width - 40) <= 1, header.layout.fitted.artist + " from " + width);

        const artist = findChild(header, "musicListHeader-artist");
        mouseDrag(artist, 20, 10, 190, 0, Qt.LeftButton, Qt.NoModifier, 20);
        tryCompare(header.layout, "order",
                   ["#", "title", "album", "artist", "duration", "bitrate", "year", "genre", "format", "createdAt"]);
        findChild(header, "musicListHeader-bitrate").forceActiveFocus();
        keyClick(Qt.Key_Left, Qt.ControlModifier);
        const order = ["#", "title", "album", "artist", "bitrate", "duration"];
        compare(shown(), order);
        const wide = header.layout.fitted.bitrate;
        keyClick(Qt.Key_Left, Qt.ShiftModifier);
        verify(Math.abs(header.layout.fitted.bitrate - wide + 16) <= 1, header.layout.fitted.bitrate + " from " + wide);
        keyClick(Qt.Key_F10, Qt.ShiftModifier);
        tryVerify(() => header.columnMenu.opened);
        keyClick(Qt.Key_Escape);
        tryVerify(() => !header.columnMenu.visible);
        const widths = header.layout.fitted;

        const after = openBrowse(testCase.songRoutes);
        compare(after.viewMode, "list");
        compare(after.view.columns.shown.map(column => column.id), order);
        waitForItemPolished(after.view.header);
        const columns = after.view.columns;
        for (const id of order) compare(Math.round(columns.fitted[id]), Math.round(widths[id]), id);
        // The kept widths follow the text size.
        const bitrate = columns.all.find(column => column.id === "bitrate");
        const kept = columns.widthOf(bitrate);
        DesktopTheme.textScale = 1.3;
        fuzzyCompare(columns.widthOf(bitrate), kept * 1.3, 0.01);
        const larger = columns.fitted.bitrate;
        columns.resize("bitrate", columns.fitted, 0);
        DesktopTheme.textScale = 1;
        fuzzyCompare(columns.widthOf(bitrate), larger / 1.3, 0.01);
    }

    function test_timeline_groups_albums_by_decade_and_collapses_one() {
        const page = openBrowse({
            "GET /api/albums/": ok(envelope([
                { publicId: "album90", title: "Nineties", year: 1999, artists: [] },
                { publicId: "album00", title: "Noughties", year: 2005, artists: [] },
                { publicId: "albumNoYear", title: "No Year", year: null, artists: [] }
            ], { current_page: 1, last_page: 1, per_page: 100, total: 3 }))
        }, "timeline");
        const view = page.view;
        compare(view.read.rows.map(decade => decade.label), ["2000s", "1990s", "Unknown"]);
        const decade = view.decadeRows.itemAt(0);
        waitForItemPolished(decade.parent);
        const height = decade.height;
        mouseClick(decade.toggleButton);
        verify(!decade.open);
        tryVerify(() => decade.height < height / 2);
        verify(view.decadeRows.itemAt(1).open);
        decade.toggleButton.forceActiveFocus();
        keyClick(Qt.Key_Space);
        verify(decade.open);
        tryCompare(decade, "height", height);
    }

    function test_activity_says_when_and_how_often_a_song_was_played() {
        const now = new Date();
        const history = [
            { publicId: "act1", songId: "song1", songTitle: "Played One", artistName: "Artist One", albumTitle: "Album One", albumId: "album1", songAvailable: true, playCount: 3, lastPlayedAt: now.toISOString(), createdAt: now.toISOString() },
            { publicId: "act2", songId: "song2", songTitle: "Played Two", artistName: "Artist Two", albumTitle: "Album Two", albumId: "album2", songAvailable: true, playCount: 1, lastPlayedAt: "2020-01-01T00:00:00Z", createdAt: "2020-01-01T00:00:00Z" },
            { publicId: "act3", songId: null, movieId: "movie1", songTitle: null, songAvailable: false, playCount: 1, lastPlayedAt: "2020-01-01T00:00:00Z", createdAt: "2020-01-01T00:00:00Z" }
        ];
        const page = openBrowse({
            "GET /api/activity/history": (body, query) => ok(envelope(history.slice(query.offset || 0, (query.offset || 0) + 1),
                                                                      { total: 3, limit: 50, offset: query.offset || 0 }))
        }, "activity");
        const view = page.view;
        const groups = () => view.read.rows.map(group => [group.label, group.items.length]);
        compare(groups(), [["Today", 1]]);
        view.loadMore.button.activate();
        tryVerify(() => groups().length === 2);
        view.loadMore.button.activate();
        tryVerify(() => !view.loadMore.visible);
        compare(page.client.server.lastRequest("GET", "/api/activity/history").query.offset, 2);
        compare(groups(), [["Today", 1], ["Older", 1]]);

        const row = findChild(page, "musicActivityRow-act1");
        compare(row.subtitle, "Artist One · Album One");
        compare(row.detailText, "3 plays");
        compare(row.durationText, DesktopRelativeTime.format(now.toISOString()));
        verify(waitForPolish(testCase.Window.window));
        mouseDoubleClickSequence(row, 200, 20);
        compare(page.controller.playbackQueue.calls.length, 1);
        compare(page.controller.playbackQueue.calls[0].tracks[0].publicId, "song1");
    }

    function test_discover_groups_recommendations_by_their_source() {
        const page = openBrowse({
            "GET /api/recommendations/": ok(envelope([
                { public_id: "rec1", name: "default", source_type: "album", source_id: "album1", sourceName: "Album One", target_type: "album", target_id: "album2", targetTitle: "Album Two", targetArtistName: "Artist Two", coverImageUrl: "http://baander.app/rec.jpg", position: 2 },
                { public_id: "rec2", name: "default", source_type: "album", source_id: "album1", sourceName: "Album One", target_type: "artist", target_id: "artist2", targetTitle: "Artist Two", position: 1 }
            ]))
        }, "discover");
        const cards = page.view.clusterRows.itemAt(0).cards.list;
        compare(page.view.clusterRows.count, 1);
        waitForItemPolished(cards);
        mouseClick(cards.itemAtIndex(0).titleText);
        mouseClick(cards.itemAtIndex(1).titleText);
        compare(page.router.navigations, ["/music/artists/artist2", "/music/albums/album2"]);

        const read = page.client.server.requests.length;
        verify(page.refreshButton.visible);
        page.refreshButton.activate();
        tryVerify(() => page.client.server.requests.length === read + 1);
    }

    function test_browse_shows_a_failure_with_retry_and_an_empty_library() {
        const page = openBrowse({ "GET /api/albums/": failure(503, "Catalog unavailable") }, "grid");
        const state = page.view.stateView;
        verify(state.errorState.visible);
        compare(state.errorMessage, "Catalog unavailable");
        page.client.server.routes = { "GET /api/albums/": ok(envelope([], { current_page: 1, last_page: 1, per_page: 24, total: 0 })) };
        state.errorState.retryButton.activate();
        tryVerify(() => state.emptyState.visible);
    }
}
