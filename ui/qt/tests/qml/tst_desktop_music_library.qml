import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopMusicLibrary"
    when: windowShown
    width: 1440
    height: 900

    function ok(data, status) {
        return {
            ok: true, status: status || 200, data: data, error: "", errorCode: "",
            errorReason: "", retryAfterSeconds: 0, networkError: 0
        };
    }

    function failure(status, message, reason) {
        return {
            ok: false, status: status || 500, data: null, error: message || "Request failed.",
            errorCode: String(status || 500), errorReason: reason || "", retryAfterSeconds: status === 429 ? 30 : 0,
            networkError: 0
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
            property bool holdResponses: false
            property var pending: []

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
                else response = failure(404, "Unexpected request " + key, "not_found");
                if (!response || typeof response !== "object") response = failure(500, "No fake response for " + key);
                if (holdResponses) {
                    pending.push({ callback: callback, response: response, key: key });
                } else if (typeof callback === "function") {
                    callback(response);
                }
            }

            function flush() {
                const items = pending.slice();
                pending = [];
                for (let i = 0; i < items.length; ++i) {
                    if (typeof items[i].callback === "function") items[i].callback(items[i].response);
                }
            }

            function get(path, callback) {
                record("GET", path, null, {});
                respond("GET", path, null, {}, callback);
            }

            function getWithQuery(path, query, callback) {
                record("GET", path, null, query);
                respond("GET", path, null, query, callback);
            }

            function post(path, body, callback) {
                record("POST", path, body, {});
                respond("POST", path, body, {}, callback);
            }

            function postWithQuery(path, body, query, callback) {
                record("POST", path, body, query);
                respond("POST", path, body, query, callback);
            }

            function put(path, body, callback) {
                record("PUT", path, body, {});
                respond("PUT", path, body, {}, callback);
            }

            function putWithQuery(path, body, query, callback) {
                record("PUT", path, body, query);
                respond("PUT", path, body, query, callback);
            }

            function patch(path, body, callback) {
                record("PATCH", path, body, {});
                respond("PATCH", path, body, {}, callback);
            }

            function patchWithQuery(path, body, query, callback) {
                record("PATCH", path, body, query);
                respond("PATCH", path, body, query, callback);
            }

            function remove(path, body, callback) {
                record("DELETE", path, body, {});
                respond("DELETE", path, body, {}, callback);
            }

            function removeWithQuery(path, body, query, callback) {
                record("DELETE", path, body, query);
                respond("DELETE", path, body, query, callback);
            }

            function lastRequest(method, path) {
                for (let i = requests.length - 1; i >= 0; --i) {
                    if (requests[i].method === method && requests[i].path === path) return requests[i];
                }
                return null;
            }

            function requestsFor(method, path) {
                const out = [];
                for (let i = 0; i < requests.length; ++i) {
                    if (requests[i].method === method && requests[i].path === path) out.push(requests[i]);
                }
                return out;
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
                    currentSubtitle = currentTrack.subtitle || "";
                    sourceTitle = name;
                    playing = tracks.length > 0;
                    hasQueue = tracks.length > 0;
                    return tracks.length > 0;
                }

                function playAt(index) {
                    calls.push({ fn: "playAt", index: index });
                    currentIndex = index;
                    if (index >= 0 && index < queue.length) currentTrack = queue[index];
                    playing = queue.length > 0;
                }

                function previous() {}
                function next() {}
                function togglePlaying() { playing = !playing; }
                function clear() { queue = []; currentIndex = 0; playing = false; hasQueue = false; }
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

    /** The shell's part in a selection: it keeps the item and says whether its panel was opened for it. */
    Component {
        id: selectionHostComponent
        QtObject {
            property var opened: []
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
            function selectItem(kind, publicId) {
                followItem(kind, publicId);
                opened = opened.concat([kind + " " + publicId]);
            }
        }
    }

    Component {
        id: toastHostComponent
        QtObject {
            property var shown: []
            function notify(text, kind) { shown = shown.concat([String(text)]); }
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
        DesktopSelection.clicked = null;
        testCase.toasts = createTemporaryObject(toastHostComponent, testCase);
        DesktopSelection.host = testCase.selection;
        DesktopToasts.host = testCase.toasts;
    }

    function cleanup() {
        DesktopSelection.host = null;
        DesktopToasts.host = null;
    }

    function named(item, name) {
        tryVerify(() => findChild(item, name) !== null, 1000, name);
        const child = findChild(item, name);
        waitForItemPolished(child.parent);
        return child;
    }

    Component { id: homeComponent; MusicHomePage { anchors.fill: parent } }
    Component { id: albumsComponent; MusicAlbumsPage { anchors.fill: parent } }
    Component { id: albumDetailComponent; MusicAlbumDetailPage { anchors.fill: parent } }
    Component { id: artistsComponent; MusicArtistsPage { anchors.fill: parent } }
    Component { id: artistDetailComponent; MusicArtistDetailPage { anchors.fill: parent } }
    Component { id: songDetailComponent; MusicSongDetailPage { anchors.fill: parent } }
    Component { id: genresComponent; MusicGenresPage { anchors.fill: parent } }
    Component { id: favoritesComponent; MusicFavoritesPage { anchors.fill: parent } }

    function createApi(routes) {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        api.routes = routes || ({});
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

    function createAuth(extra) {
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        if (extra) {
            const keys = Object.keys(extra);
            for (let i = 0; i < keys.length; ++i) auth[keys[i]] = extra[keys[i]];
        }
        return auth;
    }

    function createRouter() {
        return createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
    }

    readonly property var homeRoutes: ({
        "GET /api/radio/starred": ok(envelope([])),
        "GET /api/albums/": ok(envelope([
            { publicId: "album1", title: "Album One", year: 2020, artists: [{ name: "Artist One" }], coverImage: { url: "http://baander.app/a.jpg" } }
        ], { current_page: 1, last_page: 1, per_page: 20, total: 1 })),
        "GET /api/activity/history": ok(envelope([
            { publicId: "act1", songTitle: "Played Song", songPublicId: "song1", albumTitle: "Album One", albumPublicId: "album1", artistName: "Artist One", songAvailable: true, coverImage: { url: "http://baander.app/cover.jpg" } }
        ], { total: 1, limit: 10, offset: 0 })),
        "GET /api/playlists/": ok(envelope([
            { publicId: "pl1", name: "Road Trip", songCount: 3, isSmart: false, ownerPublicId: "viewer1",
              coverImages: [1, 2, 3, 4].map(n => ({ url: "/api/images/cover" + n + "/file", blurhash: null })) }
        ], { total: 1, limit: 100, offset: 0 })),
        "GET /api/recommendations/for-you": ok(envelope([
            { target_id: "song2", target_type: "song", explanation: "Because you like Artist One", song: { public_id: "song2", title: "Recommended", album_id: "album2", length: 180, available: true } }
        ]))
    })

    function openHome(routes, controller, router) {
        const api = createApi(Object.assign({}, testCase.homeRoutes, routes));
        const page = createTemporaryObject(homeComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller || createController(),
            router: router || createRouter(), auth: createAuth()
        });
        verify(!page.empty);
        tryCompare(page, "loading", false);
        return page;
    }

    function test_home_cards_select_play_and_open() {
        const controller = createController();
        const router = createRouter();
        const calls = controller.playbackQueue.calls;
        const page = openHome({}, controller, router);
        tryVerify(() => !page.radioRow.visible);
        verify(page.client.server.requestsFor("GET", "/api/albums/").some(({ query }) => query.sort === "added" && query.order === "desc"));

        const recent = named(page, "musicHomeRecent-0");
        compare(recent.title, "Played Song");
        mouseClick(recent, 60, 60);
        compare(calls.length, 0);
        verify(recent.selected);
        tryCompare(testCase.selection, "opened", ["album album1"]);
        mouseDoubleClickSequence(recent, 60, 60);
        compare(calls.length, 1);
        compare(calls[0].tracks[0].publicId, "song1");

        mouseClick(named(page, "musicHomeSuggestion-0"), 60, 60);
        compare(calls.length, 2);
        compare(calls[1].tracks[0].publicId, "song2");

        page.contentScroll.flickableItem.contentY = page.playlistRow.y;
        verify(named(page, "musicHomePlaylist-0").artwork.parted, "four covers stand for the playlist");
        verify(!recent.artwork.parted && recent.artwork.single.visible);
        mouseClick(named(page, "musicHomePlaylist-0"), 60, 60);
        compare(router.navigations, ["/music/playlists/pl1"]);
    }

    /** Songs of one album select the album, which "Recently Added" and "Albums" also show. */
    function test_a_click_marks_the_card_it_hits_and_no_other_of_the_album() {
        const play = number => ({ publicId: "act" + number, songTitle: "Song " + number, songPublicId: "song" + number, albumTitle: "Album One", albumPublicId: "album1", artistName: "Artist One", songAvailable: true });
        const page = openHome({ "GET /api/activity/history": ok(envelope([play(1), play(2)], { total: 2, limit: 10, offset: 0 })) });
        tryVerify(() => !page.radioRow.visible);
        const first = named(page, "musicHomeRecent-0");
        const second = named(page, "musicHomeRecent-1");
        const added = page.addedRow.cards.itemAtIndex(0);
        const inAlbums = page.albumRow.cards.itemAtIndex(0);
        const marked = () => [first, second, added, inAlbums].map(card => card.selected);

        mouseClick(first, 60, 60);
        compare(marked(), [true, false, false, false]);
        mouseClick(second, 60, 60);
        compare(marked(), [false, true, false, false]);
        tryCompare(testCase.selection, "opened", ["album album1"]);
        compare(marked(), [false, true, false, false]);

        page.contentScroll.flickableItem.contentY = page.addedRow.y;
        mouseClick(added, 60, 60);
        compare(marked(), [false, false, true, false]);

        DesktopSelection.follow("album", "album1");
        compare(marked(), [false, false, true, false], "opening the album's page keeps the mark");
        DesktopSelection.follow("song", "song9");
        compare(marked(), [false, false, false, false]);
        DesktopSelection.follow("album", "album1");
        compare(marked(), [false, false, true, true], "chosen elsewhere, the album is marked where it stands for itself");
    }

    function test_a_failed_home_request_leaves_the_other_rows() {
        const page = openHome({ "GET /api/activity/history": failure(500, "Activity is down") });
        compare(page.recentRow.errorMessage, "Activity is down");
        verify(page.recentRow.retryButton.visible);
        verify(!page.recentRow.cards.visible);
        for (const row of [page.forYouRow, page.addedRow, page.playlistRow, page.albumRow]) {
            compare(row.errorMessage, "", row.title);
            verify(row.cards.visible, row.title);
        }

        const read = page.client.server.requests.length;
        page.client.server.routes = testCase.homeRoutes;
        page.recentRow.retryButton.activate();
        compare(page.recentRow.errorMessage, "");
        tryVerify(() => page.recentRow.cards.visible);
        compare(page.client.server.requests.length, read + 1);
    }

    function test_home_without_music_says_so() {
        const nothing = ok(envelope([]));
        const page = openHome({
            "GET /api/albums/": nothing, "GET /api/activity/history": nothing,
            "GET /api/playlists/": nothing, "GET /api/recommendations/for-you": nothing
        });
        tryVerify(() => page.empty);
        verify(page.stateView.emptyState.visible);
    }

    function test_albums_search_sort_filter_paging_and_view_modes() {
        let pageOne = true;
        const api = createApi({
            "GET /api/genres/": ok(envelope([
                { publicId: "g1", name: "Rock", slug: "rock" },
                { publicId: "g2", name: "Jazz", slug: "jazz" }
            ])),
            "GET /api/albums/": function(body, query) {
                const rows = query.page === 1 ? [
                    { publicId: "album1", title: "First", year: 2001, type: "album", artists: [{ name: "Artist" }], coverImage: { url: "http://baander.app/1.jpg" } }
                ] : [
                    { publicId: "album2", title: "Second", year: 2020, type: "album", artists: [] }
                ];
                return ok(envelope(rows, { current_page: query.page || 1, last_page: 2, per_page: 24, total: 25 }));
            }
        });
        const router = createRouter();
        const page = createTemporaryObject(albumsComponent, testCase.Window.window.contentItem, {
            client: createClient(api), router: router, controller: createController(), auth: createAuth()
        });
        tryVerify(() => page.rows.length === 1 && page.genreOptions.length === 3);
        compare(page.genreOptions.map(option => option.value), ["", "jazz", "rock"]);
        compare(page.pageLabel.text, "1 / 2");
        verify(page.nextButton.enabled);

        page.queryField.text = "abba";
        page.searchButton.activate();
        /** The query of the read that begins with the next turn of the event loop. */
        let reads = 1;
        const query = function() {
            tryVerify(() => api.requestsFor("GET", "/api/albums/").length === reads + 1);
            ++reads;
            tryCompare(page.read, "loading", false);
            return api.lastRequest("GET", "/api/albums/").query;
        };
        let asked = query();
        compare([asked.q, asked.page], ["abba", 1]);

        page.sortCombo.selectIndex(4);
        asked = query();
        compare([asked.sort, asked.order], ["year", "asc"]);

        page.genreCombo.selectIndex(2);
        compare(query().genre, "rock");

        page.nextButton.activate();
        compare(query().page, 2);
        compare(page.rows[0].publicId, "album2");
        const address = router.navigations[router.navigations.length - 1];
        compare(address.split("?")[0], "/music/albums");
        compare(address.split("?")[1].split("&").map(part => part.split("=")[0]), ["q", "genre", "sort", "page"]);

        page.viewButton.activate();
        compare(page.viewMode, "list");
        const row = named(page, "musicAlbumsRow-0");
        row.forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(router.navigations[router.navigations.length - 1], "/music/albums/album2");
    }

    function test_albums_follow_the_route_and_keep_the_view_of_the_account() {
        const routes = {
            "GET /api/genres/": ok(envelope([{ publicId: "g1", name: "Jazz", slug: "jazz" }])),
            "GET /api/albums/": ok(envelope([{ publicId: "album1", title: "First", artists: [] }],
                                            { current_page: 3, last_page: 4, per_page: 24, total: 90 }))
        };
        const open = function(query, account) {
            const router = createRouter();
            router.query = query;
            return createTemporaryObject(albumsComponent, testCase.Window.window.contentItem, {
                client: createClient(createApi(routes)), router: router, controller: createController(), auth: createAuth({ publicId: account })
            });
        };
        const page = open({ genre: "jazz", sort: "year_desc", page: "3" }, "viewer1");
        tryVerify(() => page.rows.length === 1);
        const query = page.client.server.lastRequest("GET", "/api/albums/").query;
        compare([query.genre, query.sort, query.order, query.page], ["jazz", "year", "desc", 3]);
        compare(page.genreCombo.value, "jazz");
        compare(page.viewMode, "grid");
        page.viewButton.activate();

        compare(open({}, "viewer1").viewMode, "list");
        compare(open({}, "viewer2").viewMode, "grid");
    }

    function test_an_album_card_selects_on_a_click_and_plays_once_on_a_double_click() {
        const album = { publicId: "album1", title: "First", artists: [{ name: "Artist" }] };
        const controller = createController();
        const router = createRouter();
        const api = createApi({
            "GET /api/genres/": ok(envelope([])),
            "GET /api/albums/": ok(envelope([album], { current_page: 1, last_page: 1, per_page: 24, total: 1 })),
            "GET /api/albums/album1": ok(envelope(Object.assign({
                songs: [{ publicId: "song1", title: "One", available: true }, { publicId: "song2", title: "Two", available: true }]
            }, album)))
        });
        const page = createTemporaryObject(albumsComponent, testCase.Window.window.contentItem, {
            client: createClient(api), router: router, controller: controller, auth: createAuth()
        });
        const card = named(page, "musicAlbumsCard-0");
        const calls = controller.playbackQueue.calls;

        mouseClick(card, 60, 60);
        verify(card.selected);
        compare(testCase.selection.opened, []);
        tryCompare(testCase.selection, "opened", ["album album1"]);
        compare(calls.length, 0);
        compare(router.navigations, []);

        mouseDoubleClickSequence(card, 60, 60);
        tryVerify(() => calls.length === 1);
        compare(calls[0].tracks.map(track => track.publicId), ["song1", "song2"]);
        wait(Application.styleHints.mouseDoubleClickInterval + 50);
        compare(calls.length, 1);
        compare(testCase.selection.opened, ["album album1"]);

        mouseClick(card.titleText);
        compare(router.navigations, ["/music/albums/album1"]);
        card.forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(router.navigations.length, 2);
        compare(calls.length, 1);
    }

    function test_album_detail_play_love_add_and_error_retry() {
        const api = createApi({
            "GET /api/albums/album1": ok(envelope({
                publicId: "album1", title: "Gold", year: 1976, label: "Label", language: "eng",
                artists: [{ publicId: "artist1", name: "ABBA" }],
                coverImage: { url: "http://baander.app/gold.jpg" },
                songs: [
                    { publicId: "song1", albumId: "album1", title: "One", available: true, length: 120, track: 1, artistName: "ABBA", albumName: "Gold" },
                    { publicId: "song2", albumId: "album1", title: "Two", available: false, length: 150, track: 2, artistName: "ABBA", albumName: "Gold" }
                ]
            })),
            "GET /api/user/albums/loved/state": ok(envelope({ album1: true })),
            "PUT /api/user/albums/loved/album1": ok(envelope({ albumPublicId: "album1", favorited: false })),
            "DELETE /api/user/albums/loved/album1": ok(envelope({ albumPublicId: "album1", favorited: true }))
        });
        const controller = createController();
        const router = createRouter();
        const page = createTemporaryObject(albumDetailComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: router, auth: createAuth(),
            params: { publicId: "album1" }
        });
        tryVerify(() => page.songs.length === 2);
        compare(page.albumTitle, "Gold");
        tryVerify(() => page.loveButton.loved);
        compare(page.loveButton.text, "Unfavorite");
        const calls = controller.playbackQueue.calls;

        page.playButton.activate();
        compare(calls.length, 1);
        compare(calls[0].id, "album1");
        compare(calls[0].tracks.map(track => track.publicId), ["song1"]);
        compare(calls[0].tracks[0].albumId, "album1");
        compare(calls[0].tracks[0].artworkUrl, "http://baander.app/gold.jpg");

        page.shuffleButton.activate();
        compare(calls.length, 2);

        page.loveButton.activate();
        tryVerify(() => !page.loveButton.loved);

        findChild(page, "musicAlbumMenu").activate();
        tryVerify(() => page.headerMenu.menu.opened);
        compare(page.headerMenu.kind, "album");
        page.headerMenu.menu.close();
        verify(api.lastRequest("DELETE", "/api/user/albums/loved/album1") !== null);
        compare(page.loveButton.text, "Favorite");
        page.loveButton.activate();
        tryVerify(() => page.loveButton.loved);
        verify(api.lastRequest("PUT", "/api/user/albums/loved/album1") !== null);
        compare(testCase.toasts.shown, ["Removed from Favorites.", "Added to Favorites."]);

        const track = named(page, "musicAlbumTrack-0");
        mouseClick(track, 200, 20);
        verify(track.selected);
        compare(calls.length, 2);
        mouseDoubleClickSequence(track, 200, 20);
        compare(calls.length, 3);
        compare(calls[2].tracks[calls[2].index].publicId, "song1");
        mouseDoubleClickSequence(named(page, "musicAlbumTrack-1"), 200, 20);
        compare(calls.length, 3);
        compare(testCase.toasts.shown.length, 3);

        verify(!page.facts.visible);
        page.factsButton.activate();
        verify(page.facts.visible);
        verify(page.facts.facts.some(fact => fact.value === "Label"));

        compare(page.header.link.text, "ABBA");
        mouseClick(page.header.link);
        compare(router.navigations, ["/music/artists/artist1"]);

        api.routes["GET /api/albums/album1"] = failure(404, "Album not found");
        page.read.retry();
        tryVerify(() => page.stateView.errorState.visible);
        compare(page.stateView.errorMessage, "Album not found");
    }

    function test_artists_list_and_artist_detail_play_love_and_albums() {
        const api = createApi({
            "GET /api/genres/": ok(envelope([{ publicId: "g1", name: "Jazz", slug: "jazz" }])),
            "GET /api/artists/": ok(envelope([
                { publicId: "artist1", name: "Miles", disambiguation: "Trumpeter", type: "Person", country: "US" }
            ], { current_page: 1, last_page: 1, per_page: 24, total: 1 })),
            "GET /api/artists/artist1": ok(envelope({
                publicId: "artist1", name: "Miles", type: "Person", disambiguation: "Trumpeter", country: "US", biography: "A jazz trumpeter."
            })),
            "GET /api/albums/": function(body, query, path) {
                if (query && query.artistId === "artist1") {
                    return ok(envelope([
                        { publicId: "album9", title: "Kind of Blue", year: 1959, artists: [{ name: "Miles" }], coverImage: { url: "http://baander.app/kob.jpg" } }
                    ], { current_page: 1, last_page: 2, per_page: 24, total: 25 }));
                }
                return ok(envelope([
                    { publicId: "album1", title: "First", year: 2001, artists: [{ name: "Miles" }] }
                ], { current_page: 1, last_page: 1, per_page: 24, total: 1 }));
            },
            "GET /api/artists/artist1/person": ok(envelope({ publicId: "person1" })),
            "GET /api/user/artists/loved/state": ok(envelope({ artist1: false })),
            "PUT /api/user/artists/loved/artist1": ok(envelope({ artistPublicId: "artist1", favorited: true })),
            "GET /api/songs/": ok(envelope([
                { publicId: "s1", title: "So What", available: true, length: 560, albumId: "album9", artistName: "Miles", albumName: "Kind of Blue" }
            ], { next_cursor: null, prev_cursor: null, has_next_page: false, has_previous_page: false, total: 1, per_page: 100, stale_cursor: false }))
        });
        const router = createRouter();
        const artistsPage = createTemporaryObject(artistsComponent, testCase.Window.window.contentItem, {
            client: createClient(api), router: router, controller: createController(), auth: createAuth()
        });
        tryVerify(() => artistsPage.rows.length === 1 && artistsPage.genreOptions.length === 2);
        const asked = () => api.lastRequest("GET", "/api/artists/").query;
        artistsPage.queryField.text = "miles";
        artistsPage.applySearch();
        tryVerify(() => asked().q === "miles");
        artistsPage.sortCombo.selectIndex(1);
        tryVerify(() => asked().order === "desc");
        artistsPage.genreCombo.selectIndex(1);
        tryVerify(() => asked().genre === "jazz");
        tryCompare(artistsPage.read, "loading", false);
        mouseClick(named(artistsPage, "musicArtistsCard-0").titleText);
        compare(router.navigations[router.navigations.length - 1], "/music/artists/artist1");
        artistsPage.destroy();

        const controller = createController();
        const detail = createTemporaryObject(artistDetailComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: router, auth: createAuth(),
            params: { publicId: "artist1" }
        });
        tryCompare(detail, "artistName", "Miles");
        tryVerify(() => detail.albumsRead.rows.length === 1);
        compare(detail.albumsRead.total, 25);
        verify(detail.loadMore.button.visible);
        tryVerify(() => detail.personLink.visible);
        mouseClick(named(detail, "musicArtistPerson"));
        compare(router.navigations[router.navigations.length - 1], "/people/person1");

        detail.playButton.activate();
        tryVerify(() => controller.playbackQueue.calls.length === 1);
        compare(controller.playbackQueue.calls[0].id, "artist1");
        compare(controller.playbackQueue.calls[0].tracks[0].publicId, "s1");

        tryVerify(() => detail.loveButton.known);
        detail.loveButton.activate();
        tryVerify(() => detail.loveButton.loved);
        verify(api.lastRequest("PUT", "/api/user/artists/loved/artist1") !== null);

        const beforeAlbums = api.requestsFor("GET", "/api/albums/").length;
        detail.loadMore.button.activate();
        tryVerify(() => api.requestsFor("GET", "/api/albums/").length === beforeAlbums + 1);
        compare(api.lastRequest("GET", "/api/albums/").query.page, 2);
    }

    function test_artist_shuffle_starts_a_shuffled_queue_on_the_first_press() {
        const songs = [];
        for (let i = 0; i < 40; ++i) songs.push({ publicId: "s" + i, title: "Song " + i, available: true, length: 100 });
        const inOrder = songs.map(function(song) { return song.publicId; }).join();
        const api = createApi({
            "GET /api/artists/artist1": ok(envelope({ publicId: "artist1", name: "Miles" })),
            "GET /api/albums/": ok(envelope([], { current_page: 1, last_page: 1, per_page: 24, total: 0 })),
            "GET /api/user/artists/loved/state": ok(envelope({ artist1: false })),
            "GET /api/songs/": ok(envelope(songs, { next_cursor: null, has_next_page: false }))
        });
        const controller = createController();
        const page = createTemporaryObject(artistDetailComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: createRouter(), auth: createAuth(),
            params: { publicId: "artist1" }
        });
        tryCompare(page, "artistName", "Miles");
        const queued = function(call) {
            return controller.playbackQueue.calls[call].tracks.map(function(track) { return track.publicId; });
        };

        page.shuffleButton.activate();
        tryVerify(() => controller.playbackQueue.calls.length === 1);
        compare(queued(0).length, 40);
        verify(queued(0).join() !== inOrder);
        compare(queued(0).sort().join(), inOrder.split(",").sort().join());

        page.playButton.activate();
        tryVerify(() => controller.playbackQueue.calls.length === 2);
        compare(queued(1).join(), inOrder);
        verify(!page.personLink.visible);
    }

    function test_song_detail_play_toggle_love_album_link_and_unavailable() {
        const api = createApi({
            "GET /api/songs/song1": ok(envelope({
                publicId: "song1", albumId: "alb1", title: "One", artistName: "ABBA",
                albumName: "Gold", albumLanguage: "eng", available: true, length: 181,
                year: 1976, track: 1, disc: 1, bitrate: 320000
            })),
            "GET /api/user/songs/loved/state": ok(envelope({ song1: false })),
            "PUT /api/user/songs/loved/song1": ok(envelope({ songPublicId: "song1", favorited: true })),
            "DELETE /api/user/songs/loved/song1": ok(envelope({ songPublicId: "song1", favorited: false }))
        });
        const controller = createController();
        const router = createRouter();
        const page = createTemporaryObject(songDetailComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: router, auth: createAuth(),
            params: { publicId: "song1" }
        });
        tryCompare(page, "songTitle", "One");
        compare(page.artistName, "ABBA");
        compare(page.durationText, "3:01");
        compare(page.technicalLine, "Track 1 · Disc 1 · 320 kbps");
        page.playButton.activate();
        compare(controller.playbackQueue.calls.length, 1);
        compare(controller.playbackQueue.calls[0].tracks[0].publicId, "song1");
        compare(controller.playbackQueue.calls[0].name, "One");
        compare(controller.playbackQueue.calls[0].tracks[0].albumId, "alb1");

        tryVerify(() => page.loveButton.known);
        page.loveButton.activate();
        tryVerify(() => page.loveButton.loved);
        verify(api.lastRequest("PUT", "/api/user/songs/loved/song1") !== null);
        page.loveButton.activate();
        tryVerify(() => !page.loveButton.loved);
        verify(api.lastRequest("DELETE", "/api/user/songs/loved/song1") !== null);

        mouseClick(named(page, "musicSongAlbumLink"));
        compare(router.navigations[router.navigations.length - 1], "/music/albums/alb1");

        api.routes["GET /api/songs/song1"] = ok(envelope({
            publicId: "song1", albumId: "alb1", title: "One", available: false, length: 181
        }));
        page.read.retry();
        tryVerify(() => !page.available);
        verify(!page.playButton.enabled);
    }

    function test_genres_open_filtered_albums_and_admin_create() {
        let genres = [
            { publicId: "g1", name: "Rock", slug: "rock" },
            { publicId: "g2", name: "Ambient", slug: "ambient" }
        ];
        const api = createApi({
            "GET /api/genres/": function() { return ok(envelope(genres)); },
            "POST /api/genres/": function(body) {
                if (!body.name || !body.slug) return failure(422, "Validation failed");
                genres = genres.concat([{ publicId: "g3", name: body.name, slug: body.slug }]);
                return ok(envelope({ publicId: "g3", name: body.name, slug: body.slug }), 201);
            }
        });
        const router = createRouter();
        const page = createTemporaryObject(genresComponent, testCase.Window.window.contentItem, {
            client: createClient(api), router: router, controller: createController(), auth: createAuth({ isAdmin: true })
        });
        tryVerify(() => page.genres.length === 2);
        compare(page.genres[0].name, "Ambient");
        verify(page.createButton.visible);
        mouseClick(named(page, "musicGenreCard-1"));
        compare(router.navigations, ["/music/albums?genre=rock"]);

        page.openCreate();
        wait(0);
        compare(page.createOpen, true);
        verify(page.createDialog.opened);
        page.newName = "Synth";
        page.newSlug = "";
        page.createGenre();
        compare(page.createError, "Name and slug are required.");
        page.newSlug = "synth";
        page.newMbid = "";
        page.createGenre();
        tryVerify(() => page.genres.length === 3);
        const request = api.lastRequest("POST", "/api/genres/");
        compare(request.body.name, "Synth");
        compare(request.body.slug, "synth");
        compare(page.createOpen, false);

        const nonAdmin = createTemporaryObject(genresComponent, testCase.Window.window.contentItem, {
            client: createClient(api), router: createRouter(), controller: createController(), auth: createAuth({ isAdmin: false })
        });
        verify(!nonAdmin.createButton.visible);
    }

    function test_favorites_tabs_paging_play_love_and_errors() {
        let songs = [
            { publicId: "song1", title: "Song One", artistName: "Artist", albumName: "Album", albumId: "album1", available: true, length: 200 }
        ];
        let albums = [
            { publicId: "album1", title: "Loved Album", year: 2020, artists: [{ name: "Artist" }], coverImage: { url: "http://baander.app/loved.jpg" } }
        ];
        const api = createApi({
            "GET /api/user/songs/loved": function(body, query) {
                return ok(envelope(songs, { current_page: Number(query.page) || 1, last_page: 2, per_page: 48, total: 50 }));
            },
            "GET /api/user/albums/loved": function(body, query) {
                return ok(envelope(albums, { current_page: 1, last_page: 1, per_page: 48, total: 1 }));
            },
            "GET /api/user/artists/loved": function() {
                return failure(500, "Favorite artists unavailable");
            },
            "DELETE /api/user/songs/loved/song1": function() { songs = []; return ok(null, 204); },
            "DELETE /api/user/albums/loved/album1": function() { albums = []; return ok(null, 204); }
        });
        const controller = createController();
        const router = createRouter();
        const page = createTemporaryObject(favoritesComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: router, auth: createAuth()
        });
        compare(page.tab, "songs");
        tryCompare(page, "state", "ready");
        compare(page.items.length, 1);
        compare(page.lastPage, 2);
        const pageAsked = () => api.lastRequest("GET", "/api/user/songs/loved").query.page;
        page.nextButton.activate();
        tryVerify(() => pageAsked() === 2);
        tryCompare(page, "state", "ready");
        page.changePage(-1);
        tryVerify(() => pageAsked() === 1);
        tryCompare(page, "state", "ready");

        compare(router.navigations, ["/music/favorites?tab=songs&page=2", "/music/favorites?tab=songs"]);

        const song = named(page, "musicFavoriteSong-0");
        mouseClick(song, 200, 20);
        verify(song.selected);
        compare(controller.playbackQueue.calls.length, 0);
        mouseDoubleClickSequence(song, 200, 20);
        compare(controller.playbackQueue.calls.length, 1);
        compare(controller.playbackQueue.calls[0].tracks[0].publicId, "song1");

        named(page, "musicFavoriteSong-0").loveButton.activate();
        tryCompare(page, "state", "empty");
        compare(page.statusMessage, "Removed from Favorites.");
        const deleteRequest = api.lastRequest("DELETE", "/api/user/songs/loved/song1");
        verify(deleteRequest !== null);
        verify(!deleteRequest.body || Object.keys(deleteRequest.body).length === 0);

        page.tabs.select("albums");
        compare(page.tab, "albums");
        tryCompare(page, "state", "ready");
        compare(page.items[0].title, "Loved Album");
        mouseClick(named(page, "albumsFavoriteCard-0").titleText);
        compare(router.navigations[router.navigations.length - 1], "/music/albums/album1");
        named(page, "albumsFavoriteUnlove-0").activate();
        tryCompare(page, "state", "empty");
        verify(api.lastRequest("DELETE", "/api/user/albums/loved/album1") !== null);

        page.tabs.select("artists");
        compare(page.tab, "artists");
        tryCompare(page, "state", "error");
        verify(page.stateView.errorState.visible);
        compare(page.errorMessage, "Favorite artists unavailable");
    }

    function test_favorites_open_the_tab_and_page_of_the_route() {
        const router = createRouter();
        router.query = { tab: "albums", page: "2" };
        const page = createTemporaryObject(favoritesComponent, testCase.Window.window.contentItem, {
            client: createClient(createApi({ "GET /api/user/albums/loved": ok(envelope([], { current_page: 1, last_page: 1, total: 0 })) })),
            controller: createController(), router: router, auth: createAuth()
        });
        compare(page.tab, "albums");
        tryCompare(page, "state", "empty");
        compare(page.client.server.requestsFor("GET", "/api/user/albums/loved")[0].query.page, 2);
        compare(page.stateView.emptyState.description, "Favorite an album from its menu or page to find it here.");
    }
}
