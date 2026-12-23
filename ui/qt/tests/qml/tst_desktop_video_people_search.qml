import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopVideoPeopleSearch"
    when: windowShown
    width: 1440
    height: 900

    Component {
        id: fakeApiComponent
        QtObject {
            id: fakeApi
            property ScriptedClient client: ScriptedClient {
                server: fakeApi
                connects: false
            }
            property var requests: []
            property var responder: null
            property int nextId: 1
            function dispatch(method, path, body, query, callback) {
                requests = requests.concat([{ method: method, path: path, body: body || {}, query: query || {} }]);
                let response = {
                    ok: true, status: 200, data: null, error: "", errorCode: "",
                    errorReason: "", retryAfterSeconds: 0, networkError: 0
                };
                if (typeof responder === "function") response = responder(method, path, body || {}, query || {});
                if (typeof callback === "function") callback(response);
                return nextId++;
            }
            function get(path, callback) { return dispatch("GET", path, {}, {}, callback); }
            function getWithQuery(path, query, callback) { return dispatch("GET", path, {}, query || {}, callback); }
            function post(path, body, callback) { return dispatch("POST", path, body || {}, {}, callback); }
            function put(path, body, callback) { return dispatch("PUT", path, body || {}, {}, callback); }
            function patch(path, body, callback) { return dispatch("PATCH", path, body || {}, {}, callback); }
            function remove(path, body, callback) { return dispatch("DELETE", path, body || {}, {}, callback); }
        }
    }

    Component {
        id: fakeRouterComponent
        QtObject {
            property string route: "/people"
            property string path: "/people"
            property var query: ({})
            property string mediaMode: "movies"
            property var navigated: []
            function parse(text) {
                const result = {};
                if (!text) return result;
                const parts = String(text).split("&");
                for (let i = 0; i < parts.length; ++i) {
                    const eq = parts[i].indexOf("=");
                    const key = decodeURIComponent(eq >= 0 ? parts[i].slice(0, eq) : parts[i]);
                    const value = decodeURIComponent((eq >= 0 ? parts[i].slice(eq + 1) : "").replace(/\+/g, " "));
                    result[key] = value;
                }
                return result;
            }
            function navigate(value) {
                navigated = navigated.concat([String(value)]);
                const next = String(value);
                const question = next.indexOf("?");
                path = question >= 0 ? next.slice(0, question) : next;
                query = parse(question >= 0 ? next.slice(question + 1) : "");
                route = next;
            }
            function replace(value) { navigate(value); }
        }
    }

    Component {
        id: fakeControllerComponent
        QtObject {
            property bool playerOpen: false
            property var calls: []
            property var playlists: []
            property int playedIndex: 0
            property QtObject playbackQueue: QtObject {
                function startPlaylist(id, name, tracks, startIndex) {
                    playlists = playlists.concat([{ id: id, name: name, tracks: tracks }]);
                    playedIndex = startIndex || 0;
                }
            }
            function playViewingItem(item) { calls = calls.concat([item]); }
        }
    }

    Component {
        id: toastHostComponent
        QtObject {
            property var messages: []
            function notify(text, kind) { messages = messages.concat([{ text: text, kind: kind }]); }
        }
    }

    function musicResponder(songs) {
        return function(method, path) {
            if (path === "/api/albums/") {
                return respondOk({ data: [{ publicId: "album-1", title: "Night Album",
                    coverImage: { url: "" }, artists: [{ name: "Night Artist" }] }] });
            }
            if (path === "/api/artists/") {
                return respondOk({ data: [{ publicId: "artist-1", name: "Night Artist" }] });
            }
            if (path === "/api/songs/") return respondOk({ data: songs });
            return respondOk({ data: [] });
        };
    }

    function searchedSongs() {
        const songs = [];
        for (let i = 1; i <= 5; ++i) {
            songs.push({ publicId: "song-" + i, title: "Night Song " + i, artistName: "Night Artist",
                         albumName: "Night Album", albumId: "album-1", length: 200, available: i !== 2 });
        }
        return songs;
    }

    function openSearch(api, controller, router) {
        const page = createTemporaryObject(searchComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: router
        });
        tryVerify(function() { return page.songRepeater.count > 0; });
        waitForRendering(page);
        return page;
    }

    Component { id: peopleComponent; PeoplePage { anchors.fill: parent } }
    Component { id: personComponent; PersonDetailPage { anchors.fill: parent } }
    Component { id: searchComponent; SearchPage { anchors.fill: parent } }
    Component { id: searchHostComponent; Item { width: 616; height: 626 } }

    Component { id: clientComponent; ScriptedClient {} }

    /** The client core over the same server. */
    function createClient(api) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api });
        tryCompare(client, "current", true);
        return client;
    }

    function makeApi(parent) {
        return createTemporaryObject(fakeApiComponent, parent);
    }

    /** Waits until the pages have asked for everything that the answers lead to. */
    function settle(api) {
        for (let count = -1; count !== api.requests.length; wait(30)) count = api.requests.length;
    }

    function makeRouter(parent, route, mediaMode) {
        const router = createTemporaryObject(fakeRouterComponent, parent, { mediaMode: mediaMode || "movies" });
        router.navigate(route);
        router.navigated = [];
        return router;
    }

    function respondOk(data, status) {
        return { ok: true, status: status || 200, data: data, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: 0 };
    }

    function respondError(status, message) {
        return { ok: false, status: status, data: null, error: message, errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: 0 };
    }

    function requestsFor(api, method, path) {
        const out = [];
        for (let i = 0; i < api.requests.length; ++i) {
            const request = api.requests[i];
            if (request.method === method && request.path === path) out.push(request);
        }
        return out;
    }

    function test_people_page_search_and_paging() {
        const api = makeApi(testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/people?q=Mira&page=2", "movies");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        api.responder = function(method, path, body, query) {
            if (path === "/api/people") {
                return respondOk({ data: [{ publicId: "person-1", name: "Mira Jensen",
                    profileUrl: "", movieCount: 2 }], meta: { current_page: Number(query.page) || 1,
                    last_page: 3, total: 120 } });
            }
            return respondOk({ data: [] });
        };
        const page = createTemporaryObject(peopleComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router
        });
        settle(api);
        compare(page.routeName, "people.list");
        compare(page.people.length, 1);
        compare(page.people[0].name, "Mira Jensen");
        compare(page.totalPages, 3);
        const first = requestsFor(api, "GET", "/api/people")[0];
        compare(first.query.q, "Mira");
        compare(first.query.page, 2);
        compare(first.query.limit, 50);

        page.searchField.text = "Mira J";
        page.applySearch();
        settle(api);
        const second = requestsFor(api, "GET", "/api/people")[1];
        compare(second.query.q, "Mira J");
        compare(second.query.page, 1);
        page.setPage(3);
        settle(api);
        compare(requestsFor(api, "GET", "/api/people")[2].query.page, 3);
        page.openPerson(page.people[0]);
        compare(router.navigated[router.navigated.length - 1], "/people/person-1");
    }

    function test_person_detail_facts_kind_tabs_credit_search_paging_and_works() {
        const api = makeApi(testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/people/person-1", "movies");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const person = {
            publicId: "person-1", name: "Mira Jensen", profileUrl: "", biography: "A director and actor.",
            aliases: ["M. Jensen"], birthDate: "1970-01-02", deathDate: null, birthplace: "Aarhus",
            sex: "female", gender: "Female", age: 56, isDeceased: false,
            movieCount: 2, seriesCount: 1, episodeCount: 0, songCount: 0, albumCount: 0
        };
        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/people/person-1") return respondOk({ data: person });
            if (method === "GET" && path === "/api/people/person-1/credits") {
                if (query.kind === "series") {
                    return respondOk({ data: [{ kind: "series", publicId: "series-1", title: "Severance",
                        roles: [{ role: "crew", job: "Director", characterName: null, creditedName: null }] }],
                        meta: { current_page: 1, last_page: 2, total: 3 } });
                }
                return respondOk({ data: [{ kind: "movie", publicId: "movie-1", title: "Arrival",
                    roles: [{ role: "cast", job: "Actor", characterName: "Louise Banks", creditedName: null }] }],
                    meta: { current_page: 1, last_page: 1, total: 1 } });
            }
            return respondOk({ data: null });
        };
        const page = createTemporaryObject(personComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router, params: { publicId: "person-1" }
        });
        settle(api);
        compare(page.routeName, "people.person");
        compare(page.displayTitle, "Mira Jensen");
        compare(page.profileLoading, false);
        compare(page.creditsKind, "movie");
        compare(page.credits.length, 1);
        compare(page.kindTabsControl.count, 5);
        compare(page.credits[0].roleLine, "Actor as Louise Banks");
        compare(page.facts.length, 6);
        compare(page.biographyText.text, "A director and actor.");
        compare(requestsFor(api, "GET", "/api/people/person-1/credits")[0].query.kind, "movie");
        const creditTitle = findChild(page.creditsRepeater.itemAt(0), "personCreditTitle");
        compare(creditTitle.label.mapToItem(creditTitle.parent, 0, 0).x, 0, "the title starts at the text column");

        page.selectKind("series");
        settle(api);
        compare(page.creditsKind, "series");
        compare(page.credits[0].title, "Severance");
        compare(page.totalPages, 2);
        verify(router.navigated[router.navigated.length - 1].indexOf("kind=series") >= 0);
        verify(page.nextButton.visible);

        page.searchField.text = "Severance";
        page.applySearch();
        settle(api);
        const searchRequest = requestsFor(api, "GET", "/api/people/person-1/credits");
        compare(searchRequest[searchRequest.length - 1].query.q, "Severance");
        page.setPage(2);
        settle(api);
        compare(requestsFor(api, "GET", "/api/people/person-1/credits")[searchRequest.length].query.page, 2);

        page.openWork(page.credits[0]);
        compare(router.navigated[router.navigated.length - 1], "/tv/series/series-1");
        compare(page.workPath({ kind: "movie", publicId: "m" }), "/movies/m");
        compare(page.workPath({ kind: "episode", publicId: "e" }), "/tv/episodes/e");
        compare(page.workPath({ kind: "album", publicId: "a" }), "/music/albums/a");
        compare(page.workPath({ kind: "song", publicId: "s" }), "/music/songs/s");
    }

    function test_person_detail_not_found_and_profile_error_retry() {
        const api = makeApi(testCase.Window.window.contentItem);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        api.responder = function(method, path) {
            if (path === "/api/people/missing") return respondError(404, "Not found");
            return respondOk({ data: null });
        };
        const missing = createTemporaryObject(personComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, params: { publicId: "missing" }
        });
        settle(api);
        compare(missing.notFound, true);
        verify(missing.stateView.empty);
        compare(missing.stateView.emptyState.title, "Person not found");

        const retryApi = makeApi(testCase.Window.window.contentItem);
        let fail = true;
        retryApi.responder = function(method, path) {
            if (path === "/api/people/person-2" && fail) return respondError(503, "Offline");
            if (path === "/api/people/person-2") {
                return respondOk({ data: { publicId: "person-2", name: "Jeremy Renner",
                    profileUrl: "", aliases: [], movieCount: 1, seriesCount: 0, episodeCount: 0,
                    songCount: 0, albumCount: 0 } });
            }
            return respondOk({ data: [], meta: { current_page: 1, last_page: 1 } });
        };
        const page = createTemporaryObject(personComponent, testCase.Window.window.contentItem, {
            client: retryApi.client, controller: controller, params: { publicId: "person-2" }
        });
        settle(retryApi);
        compare(page.profileError, "Offline");
        fail = false;
        page.stateView.retryButton.activate();
        settle(retryApi);
        compare(page.profileError, "");
        compare(page.person.name, "Jeremy Renner");
    }

    function test_search_page_movie_scope_actions_and_music_all_scope() {
        const api = makeApi(testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/search?q=night&scope=movies", "movies");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        api.responder = function(method, path, body, query) {
            if (path === "/api/movies/search") {
                return respondOk({ data: {
                    movies: [{ publicId: "movie-1", title: "Night Signal", videos: [],
                               defaultVideoPublicId: null, watched: false, progress: 0 }],
                    people: [{ publicId: "person-1", name: "Mira Jensen", profileUrl: "", movieCount: 2 }],
                    franchises: [{ collectionId: 41, name: "Night Signal series", count: 2 }],
                    collections: [{ publicId: "col-1", name: "Friday Picks", revision: 1, count: 3 }]
                } });
            }
            if (path === "/api/albums/") {
                return respondOk({ data: [{ publicId: "album-1", title: "Night Album",
                    coverImage: { url: "" }, artists: [{ name: "Night Artist" }] }] });
            }
            if (path === "/api/artists/") {
                return respondOk({ data: [{ publicId: "artist-1", name: "Night Artist" }] });
            }
            if (path === "/api/songs/") {
                return respondOk({ data: [{ publicId: "song-1", title: "Night Song",
                    artistName: "Night Artist", length: 200, available: true }] });
            }
            return respondOk({ data: [] });
        };
        const page = createTemporaryObject(searchComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: router
        });
        wait(0);
        compare(page.routeName, "search");
        compare(page.scope, "movies");
        compare(page.includesMovies, true);
        compare(page.includesMusic, false);
        tryVerify(() => page.movieResults.movies.length === 1);
        compare(page.movieResults.people.length, 1);
        compare(page.movieResults.franchises.length, 1);
        compare(page.movieResults.collections.length, 1);
        compare(page.movieRepeater.count, 1);
        compare(page.peopleRepeater.count, 1);
        compare(page.franchiseRepeater.count, 1);
        compare(page.collectionRepeater.count, 1);
        compare(requestsFor(api, "GET", "/api/movies/search")[0].query.q, "night");
        compare(requestsFor(api, "GET", "/api/albums/").length, 0);
        compare(requestsFor(api, "GET", "/api/artists/").length, 0);
        compare(requestsFor(api, "GET", "/api/songs/").length, 0);
        verify(page.scopeButton.text.indexOf("Switch to all") >= 0);

        page.peopleRepeater.itemAt(0).activate();
        compare(router.navigated[router.navigated.length - 1], "/people/person-1");
        router.navigate("/search?q=night&scope=movies");
        tryVerify(() => page.movieRepeater.count === 1);
        page.openFranchise(page.movieResults.franchises[0]);
        compare(router.navigated[router.navigated.length - 1], "/movies/franchises/41");
        page.openCollection(page.movieResults.collections[0]);
        compare(router.navigated[router.navigated.length - 1], "/movies/collections/col-1");
        page.movieRepeater.itemAt(0).activate();
        compare(router.navigated[router.navigated.length - 1], "/movies/movie-1");
        router.navigate("/search?q=night&scope=movies");

        page.toggleScope();
        wait(0);
        compare(page.scope, "all");
        compare(page.includesMovies, true);
        compare(page.includesMusic, true);
        tryVerify(() => page.musicAlbums.length === 1);
        compare(page.musicArtists.length, 1);
        compare(page.musicSongs.length, 1);
        compare(page.musicLoading, false);
        compare(page.musicError, "");
        compare(page.albumRepeater.count, 1);
        compare(page.artistRepeater.count, 1);
        compare(page.songRepeater.count, 1);
        const albumRequest = requestsFor(api, "GET", "/api/albums/")[0];
        compare(albumRequest.query.q, "night");
        compare(albumRequest.query.limit, 20);
        compare(requestsFor(api, "GET", "/api/artists/")[0].query.q, "night");
        compare(requestsFor(api, "GET", "/api/songs/")[0].query.q, "night");
        verify(page.scopeButton.text.indexOf("Switch to movies") >= 0);

        page.openAlbum(page.musicAlbums[0]);
        compare(router.navigated[router.navigated.length - 1], "/music/albums/album-1");
        page.openArtist(page.musicArtists[0]);
        compare(router.navigated[router.navigated.length - 1], "/music/artists/artist-1");
    }

    function test_clicking_the_third_song_plays_it_with_all_results_queued() {
        const window = testCase.Window.window.contentItem;
        const api = makeApi(window);
        api.responder = musicResponder(searchedSongs());
        const router = makeRouter(window, "/search?q=night&scope=music", "music");
        const controller = createTemporaryObject(fakeControllerComponent, window);
        const page = openSearch(api, controller, router);

        mouseClick(page.songRepeater.itemAt(2));
        compare(controller.playlists.length, 1);
        // The second result is unavailable, so the queue goes on without it.
        compare(controller.playlists[0].tracks.map(function(track) { return track.publicId; }),
                ["song-1", "song-3", "song-4", "song-5"]);
        compare(controller.playedIndex, 1);
        compare(router.navigated, []);
    }

    function test_an_unavailable_song_result_opens_its_page_instead_of_playing() {
        const window = testCase.Window.window.contentItem;
        const api = makeApi(window);
        api.responder = musicResponder(searchedSongs());
        const router = makeRouter(window, "/search?q=night&scope=music", "music");
        const controller = createTemporaryObject(fakeControllerComponent, window);
        const page = openSearch(api, controller, router);

        mouseClick(page.songRepeater.itemAt(1));
        compare(controller.playlists.length, 0);
        compare(router.navigated, ["/music/songs/song-2"]);
    }

    function test_a_song_that_cannot_start_shows_a_message() {
        const window = testCase.Window.window.contentItem;
        const api = makeApi(window);
        api.responder = musicResponder(searchedSongs());
        const host = createTemporaryObject(toastHostComponent, testCase);
        DesktopToasts.host = host;
        const page = openSearch(api, null, makeRouter(window, "/search?q=night&scope=music", "music"));
        mouseClick(page.songRepeater.itemAt(0));
        compare(host.messages, [{ text: "Playback is not available.", kind: "error" }]);
        DesktopToasts.host = null;
    }

    function test_music_results_open_their_item_menus_data() {
        return [
            { tag: "song", repeater: "songRepeater", kind: "song", id: "song-1" },
            { tag: "album", repeater: "albumRepeater", kind: "album", id: "album-1" },
            { tag: "artist", repeater: "artistRepeater", kind: "artist", id: "artist-1" }
        ];
    }

    function test_music_results_open_their_item_menus(row) {
        const window = testCase.Window.window.contentItem;
        const api = makeApi(window);
        api.responder = musicResponder(searchedSongs());
        const controller = createTemporaryObject(fakeControllerComponent, window);
        const page = openSearch(api, controller, makeRouter(window, "/search?q=night&scope=music", "music"));
        const item = page[row.repeater].itemAt(0);
        mouseClick(item, 30, 20, Qt.RightButton);
        tryCompare(item.contextMenu.menu, "opened", true);
        compare(item.contextMenu.kind, row.kind);
        compare(item.contextMenu.contextItem.publicId, row.id);
        item.contextMenu.menu.close();
    }

    function test_search_result_headings_fit_a_narrow_window() {
        const host = createTemporaryObject(searchHostComponent, testCase.Window.window.contentItem, { width: 364 });
        const api = makeApi(host);
        api.responder = function(method, path) {
            return respondOk({ data: {
                movies: [{ publicId: "movie-1", title: "Night Signal", videos: [], watched: false }],
                people: [{ publicId: "person-1", name: "Mira Jensen", movieCount: 2 }],
                franchises: [{ collectionId: 41, name: "Night Signal series", count: 2 }],
                collections: [{ publicId: "col-1", name: "Friday Picks", count: 3 }]
            } });
        };
        const page = createTemporaryObject(searchComponent, host, {
            client: createClient(api), controller: null, router: makeRouter(host, "/search?q=night&scope=movies", "movies")
        });
        tryVerify(() => page.collectionRepeater.count === 1);
        waitForRendering(page);
        const links = ["searchAllMoviesLink", "searchAllPeopleLink", "searchAllFranchisesLink", "searchAllCollectionsLink"];
        for (const name of links) {
            const link = findChild(page, name);
            verify(link !== null && link.visible, name);
            const right = link.mapToItem(host, link.width, 0).x;
            verify(right <= host.width - 28 + 0.5, name + " ends at " + right);
        }
    }

    function test_search_page_empty_prompt_error_retry_and_scope_submit() {
        const api = makeApi(testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/search", "movies");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        let fail = true;
        api.responder = function(method, path) {
            if (path === "/api/movies/search" && fail) return respondError(500, "Search unavailable");
            if (path === "/api/movies/search") {
                return respondOk({ data: { movies: [], people: [], franchises: [], collections: [] } });
            }
            return respondOk({ data: [] });
        };
        const page = createTemporaryObject(searchComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: router
        });
        wait(0);
        compare(page.scope, "movies");
        verify(page.promptState.visible);
        compare(page.promptState.descriptionText.text,
                "Search movies, people, franchises, and your collections.");
        compare(page.queryText, "");

        page.searchField.text = "night";
        page.submitSearch();
        compare(page.queryText, "night");
        tryCompare(page, "moviesError", "Search unavailable");
        verify(page.moviesStateView.hasError);
        fail = false;
        page.moviesStateView.retryButton.activate();
        tryCompare(page, "moviesEmpty", true);
        compare(page.moviesError, "");
        compare(page.moviesStateView.emptyState.descriptionText.text, "No movie results for “night”.");
        verify(router.navigated[router.navigated.length - 1].indexOf("/search?q=night&scope=movies") === 0);

        // The same words again read again.
        const reads = requestsFor(api, "GET", "/api/movies/search").length;
        page.submitSearch();
        tryVerify(() => requestsFor(api, "GET", "/api/movies/search").length === reads + 1);
    }

    function test_search_header_controls_stay_inside_narrow_content_width() {
        const host = createTemporaryObject(searchHostComponent, testCase.Window.window.contentItem);
        const api = makeApi(host);
        api.responder = function(method, path) {
            return respondOk({ data: { movies: [], people: [], franchises: [], collections: [] } });
        };
        const router = makeRouter(host, "/search?q=night&scope=movies", "movies");
        const controller = createTemporaryObject(fakeControllerComponent, host);
        const page = createTemporaryObject(searchComponent, host, {
            client: createClient(api), controller: controller, router: router
        });
        verify(page !== null);
        wait(0);
        const row = findChild(page, "searchHeaderRow");
        const actions = findChild(page, "searchHeaderActions");
        const field = findChild(page, "searchQueryField");
        const submit = findChild(page, "searchSubmitButton");
        const toggle = findChild(page, "searchScopeToggle");
        verify(row !== null && actions !== null && field !== null && submit !== null && toggle !== null);
        // The first layout is done with a later frame, not with the creation.
        tryVerify(() => submit.mapToItem(host, 0, 0).y >= row.mapToItem(host, 0, row.height).y - 0.5, 5000,
                  "search actions wrap below the title row");
        const controls = [field, submit, toggle];
        for (let i = 0; i < controls.length; ++i) {
            const item = controls[i];
            const point = item.mapToItem(host, 0, 0);
            verify(point.x >= -0.5, "search control left overflow: " + point.x);
            verify(point.x + item.width <= host.width + 0.5,
                   "search control right overflow: " + (point.x + item.width) + " > " + host.width);
            verify(point.y + item.height <= host.height + 0.5);
        }
        verify(field.width >= 120, "search field must keep a usable minimum width");
        verify(actions.mapToItem(host, 0, 0).x >= -0.5);
        verify(actions.width <= host.width + 0.5);
    }
}
