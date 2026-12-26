import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopVideoMovies"
    when: windowShown
    width: 1440
    height: 900

    Facts { id: facts }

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
            /** While true, answers wait in `held` until the test calls them. */
            property bool holding: false
            property var held: []
            function dispatch(method, path, body, query, callback) {
                const request = { method: method, path: path, body: body || {}, query: query || {} };
                requests = requests.concat([request]);
                let response = {
                    ok: true, status: 200, data: null, error: "", errorCode: "",
                    errorReason: "", retryAfterSeconds: 0, networkError: 0
                };
                if (typeof responder === "function") {
                    response = responder(method, path, body || {}, query || {});
                }
                if (holding) held = held.concat([function() { callback(response); }]);
                else if (typeof callback === "function") callback(response);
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

    Component { id: clientComponent; ScriptedClient {} }
    Component {
        id: fakeAuthComponent
        QtObject {
            property bool isAdmin: true
        }
    }

    Component {
        id: fakeRouterComponent
        QtObject {
            property string route: "/movies"
            property string path: "/movies"
            property var query: ({})
            property string mediaMode: "movies"
            property var navigated: []
            property bool canGoBack: false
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
                route = String(value);
                const question = route.indexOf("?");
                path = question >= 0 ? route.slice(0, question) : route;
                query = parse(question >= 0 ? route.slice(question + 1) : "");
            }
            function replace(value) { navigate(value); }
            function back() {}
            function forward() {}
        }
    }

    Component {
        id: fakeControllerComponent
        QtObject {
            property bool playerOpen: false
            property string playerTitle: ""
            property string videoError: ""
            property string playbackCreditWarning: ""
            property var movieDetail: ({ publicId: "" })
            property var movieContinueWatching: []
            property var tvContinueWatching: []
            property var upNext: []
            property var seriesNextEpisode: ({})
            property var calls: []
            property var playMovieCalls: []
            property var playEpisodeCalls: []
            property var playViewingCalls: []
            property var openMovieCalls: []
            property var discMenuCalls: []
            function openDiscMenu(request) { discMenuCalls = discMenuCalls.concat([request]); }
            property var openSeriesCalls: []
            property int leaveCalls: 0
            property int retryCalls: 0
            function openMovieDetail(id) {
                openMovieCalls = openMovieCalls.concat([String(id)]);
                movieDetail = { publicId: String(id) };
            }
            function openSeriesDetail(id) {
                openSeriesCalls = openSeriesCalls.concat([String(id)]);
            }
            function playMovieVideo(videoId, startSeconds) {
                playMovieCalls = playMovieCalls.concat([{ videoId: String(videoId), startSeconds: Number(startSeconds) }]);
            }
            function playEpisodeVideo(videoId, startSeconds) {
                playEpisodeCalls = playEpisodeCalls.concat([{ videoId: String(videoId), startSeconds: Number(startSeconds) }]);
            }
            function playViewingItem(item) {
                playViewingCalls = playViewingCalls.concat([item]);
            }
            function requestLeavePlayer() { leaveCalls += 1; }
            function retryVideoPlayback() { retryCalls += 1; }
        }
    }

    Component { id: homeComponent; MoviesHomePage { anchors.fill: parent } }
    Component { id: browseComponent; MoviesBrowsePage { anchors.fill: parent } }
    Component { id: detailComponent; MovieDetailPage { anchors.fill: parent } }
    Component { id: collectionsComponent; MoviesCollectionsPage { anchors.fill: parent } }
    Component { id: collectionDetailComponent; MoviesCollectionDetailPage { anchors.fill: parent } }
    Component { id: genresComponent; MoviesGenresPage { anchors.fill: parent } }
    Component { id: peopleComponent; MoviesPeoplePage { anchors.fill: parent } }
    Component { id: directorsComponent; MoviesDirectorsPage { anchors.fill: parent } }
    Component { id: directorDetailComponent; MoviesDirectorDetailPage { anchors.fill: parent } }
    Component { id: franchiseComponent; MoviesFranchisePage { anchors.fill: parent } }
    Component { id: favoritesComponent; MoviesFavoritesPage { anchors.fill: parent } }
    Component { id: recentComponent; MoviesRecentlyWatchedPage { anchors.fill: parent } }
    Component { id: cardComponent; DesktopMovieCard { width: 168; height: 336 } }
    /** A card in a list that the client core reads. */
    Component {
        id: cardHostComponent
        Item {
            id: cardHost
            property alias card: hostedCard
            property alias client: listRead.client
            ClientRead { id: listRead; name: "movies.list" }
            DesktopMovieCard {
                id: hostedCard
                movie: listRead.rows[0]
                client: listRead.client
            }
        }
    }
    Component { id: rowComponent; DesktopMovieRow { width: 600 } }
    Component {
        id: selectionHostComponent
        QtObject {
            property var selected: []
            property QtObject contextPanel: QtObject {
                property QtObject details: QtObject {
                    property string kind: ""
                    property string publicId: ""
                }
            }
            function selectItem(kind, publicId) {
                selected = selected.concat([kind + ":" + publicId]);
                contextPanel.details.kind = kind;
                contextPanel.details.publicId = publicId;
            }
        }
    }
    Component { id: viewingCardComponent; DesktopViewingCard { width: 144 } }
    Component { id: narrowHostComponent; Item { width: 616; height: 626 } }
    Component {
        id: addDialogComponent
        Item {
            width: 800
            height: 600
            property alias dialog: addDialogItem
            DesktopAddToCollectionDialog {
                id: addDialogItem
            }
        }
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
        router.navigate(route || "/movies");
        router.navigated = [];
        return router;
    }

    function respondOk(data, status) {
        return { ok: true, status: status || 200, data: data, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: 0 };
    }

    function respondError(status, message) {
        return { ok: false, status: status, data: null, error: message, errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: 0 };
    }

    function sampleMovie(id, title) {
        return {
            publicId: id, title: title || "Night Signal", year: 2024, rating: 7.5,
            runtime: 110, overview: "A signal in the night.", posterUrl: "", backdropUrl: "",
            genres: [{ slug: "scifi", name: "Science Fiction" }],
            videos: [{ publicId: "video-" + id, duration: 6600, positionSeconds: 120,
                       source: { kind: "file", format: null, menu: false, playable: true, unavailableReason: null } }],
            defaultVideoPublicId: "video-" + id, watched: false, progress: 0.25,
            metadataSource: "tmdb", tmdbCollectionId: 42, collectionName: "Night Saga"
        };
    }

    function sampleViewing(kind, id, title, extra) {
        const item = {
            titleKind: kind, titleId: id, videoId: "video-" + id, title: title,
            posterUrl: "", seriesTitle: kind === "episode" ? "Voyage" : null,
            seasonNumber: kind === "episode" ? 2 : null, episodeNumber: kind === "episode" ? 1 : null,
            positionSeconds: 720, lastPlayedAt: null, expiresAt: null
        };
        if (extra) for (const key in extra) item[key] = extra[key];
        return item;
    }

    function requestsFor(api, method, path) {
        const out = [];
        for (let i = 0; i < api.requests.length; ++i) {
            const request = api.requests[i];
            if (request.method === method && request.path === path) out.push(request);
        }
        return out;
    }

    function test_movies_home_loads_discovery_viewing_collections_and_navigates() {
        const api = makeApi(testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/movies", "movies");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const movie = sampleMovie("movie-1", "Night Signal");
        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/movies/discovery") {
                return respondOk({ data: {
                    featured: movie,
                    recentlyAdded: [movie],
                    genres: [{ slug: "scifi", name: "Science Fiction", count: 3, posterUrl: "/api/images/scifi" }],
                    franchises: [{ collectionId: 42, name: "Night Saga", count: 2 }]
                } });
            }
            if (method === "GET" && path === "/api/movies/collections") {
                return respondOk({ data: [{ publicId: "col-1", name: "Friday Picks", count: 2 }],
                                   meta: { current_page: 1, last_page: 1 } });
            }
            if (method === "GET" && path === "/api/user/movies/recent") {
                return respondOk({ data: [movie], meta: { current_page: 1, last_page: 1 } });
            }
            if (method === "GET" && path === "/api/user/continue-watching") {
                return respondOk({ data: { items: [sampleViewing("movie", "movie-1", "Night Signal")] } });
            }
            if (method === "GET" && path === "/api/user/up-next") {
                return respondOk({ data: { items: [sampleViewing("episode", "episode-1", "Arrival")] } });
            }
            return respondOk({ data: { data: [] } });
        };
        const page = createTemporaryObject(homeComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router
        });
        verify(page !== null);
        settle(api);
        compare(page.routeName, "movies.home");
        compare(page.loading, false);
        compare(page.errorMessage, "");
        compare(page.discovery.recentlyAdded.length, 1);
        compare(page.collections.length, 1);
        compare(page.recentlyWatched.length, 1);
        compare(page.continueRow.items.length, 1);
        compare(page.upNextRow.items.length, 1);
        verify(page.featuredCard.visible);
        compare(page.recentlyAddedRepeater.count, 1);
        compare(page.collectionRepeater.count, 1);
        compare(requestsFor(api, "GET", "/api/movies/collections")[0].query.limit, 12);
        compare(requestsFor(api, "GET", "/api/user/continue-watching")[0].query.kind, "movie");

        page.continueRow.repeater.itemAt(0).activate();
        compare(controller.playViewingCalls.length, 1);
        compare(controller.playViewingCalls[0].titleId, "movie-1");
        findChild(page, "moviesFeaturedPlay").activate();
        compare(controller.playViewingCalls.length, 2);
        compare(controller.playViewingCalls[1].title, "Night Signal");
        compare(controller.playViewingCalls[1].videoId, movie.videos[0].publicId);
        compare(controller.playViewingCalls[1].positionSeconds, movie.videos[0].positionSeconds || 0);

        const genre = page.genreRepeater.itemAt(0);
        compare(genre.group.posterUrl, "/api/images/scifi");
        compare(genre.group.countText, "3 movies");
        genre.activated();
        compare(router.navigated[router.navigated.length - 1], "/movies/browse?genre=scifi");
        page.navigate("/movies/collections/col-1");
        compare(router.navigated[router.navigated.length - 1], "/movies/collections/col-1");
    }

    function test_the_poster_previews_the_movie_and_the_title_opens_it_data() {
        return [{ tag: "card", component: cardComponent }, { tag: "list row", component: rowComponent }];
    }

    function test_the_poster_previews_the_movie_and_the_title_opens_it(row) {
        const host = createTemporaryObject(selectionHostComponent, testCase);
        DesktopSelection.host = host;
        const window = testCase.Window.window.contentItem;
        const router = makeRouter(window, "/movies", "movies");
        const item = createTemporaryObject(row.component, window, { movie: facts.movie(sampleMovie("movie-1")), router: router });
        const other = createTemporaryObject(row.component, window, { y: 400, movie: facts.movie(sampleMovie("movie-2")), router: router });
        waitForRendering(item);
        const mark = findChild(item, "selectionMark");
        verify(!mark.visible);

        mouseClick(item.poster);
        compare(host.selected, ["movie:movie-1"]);
        compare(router.navigated, []);
        verify(item.activeFocus);
        verify(mark.visible);
        verify(!findChild(other, "selectionMark").visible);

        // The space beside the title belongs to neither.
        mouseClick(item, item.width / 2, item.height - 2);
        compare(host.selected.length, 1);
        compare(router.navigated, []);

        mouseClick(item.titleText, 4, 4);
        compare(router.navigated, ["/movies/movie-1"]);
        for (const key of [Qt.Key_Return, Qt.Key_Enter, Qt.Key_Space]) {
            router.navigated = [];
            item.forceActiveFocus();
            keyClick(key);
            compare(router.navigated, ["/movies/movie-1"]);
        }
        compare(host.selected.length, 1);

        host.selectItem("album", "movie-1");
        verify(!mark.visible);
        host.selectItem("movie", "movie-2");
        verify(!mark.visible);
        verify(findChild(other, "selectionMark").visible);
        DesktopSelection.host = null;
        verify(!findChild(other, "selectionMark").visible);
    }

    function test_movie_and_viewing_cards_fit_long_text_without_overflow() {
        const movie = sampleMovie("movie-long", "A very long movie title that cannot fit on one card line");
        const card = createTemporaryObject(cardComponent, testCase.Window.window.contentItem, { movie: facts.movie(movie) });
        waitForRendering(card);
        verify(card.titleText.clip);
        verify(card.titleText.mapToItem(card, 0, card.titleText.height).y <= card.height + 0.01);
        compare(card.menu.entries[0].id, "play");
        compare(card.menu.entries[0].enabled, true);
        verify(card.height >= card.posterHeight + 8);
        verify(card.height <= 360);

        const item = sampleViewing("episode", "episode-long", "A very long episode title that must wrap inside the card");
        const viewing = createTemporaryObject(viewingCardComponent, testCase.Window.window.contentItem, {
            item: facts.viewingItem(item),
            resume: true
        });
        waitForRendering(viewing);
        compare(viewing.width, 144);
        compare(viewing.poster.width, 128);
        compare(viewing.poster.height, 192);
        verify(viewing.titleText.clip);
        verify(viewing.titleText.lineCount <= 2);
        verify(viewing.titleText.mapToItem(viewing, 0, viewing.titleText.height).y <= viewing.height + 0.01);
        verify(viewing.height >= 16 + 192);
        verify(viewing.height <= 360);
    }

    function test_movies_home_error_state_and_retry() {
        const api = makeApi(testCase.Window.window.contentItem);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        let fail = true;
        api.responder = function(method, path) {
            if (path === "/api/movies/discovery" && fail) return respondError(503, "Library offline");
            if (path === "/api/movies/discovery") {
                return respondOk({ data: { featured: null, recentlyAdded: [sampleMovie("movie-1")], genres: [], franchises: [] } });
            }
            return respondOk({ data: [], meta: { current_page: 1, last_page: 1 } });
        };
        const page = createTemporaryObject(homeComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller
        });
        settle(api);
        compare(page.errorMessage, "Library offline");
        verify(page.stateView.hasError);
        verify(page.stateView.errorState.visible);
        fail = false;
        page.stateView.retryButton.activate();
        settle(api);
        compare(page.errorMessage, "");
        compare(page.recentlyAdded.length, 1);
    }

    /** Answers a paged viewing list of `total` titles, 20 at a time, and everything else with nothing. */
    function viewingResponder(total) {
        return function(method, path, body, query) {
            if (path === "/api/user/continue-watching" || path === "/api/user/up-next") {
                const kind = path === "/api/user/up-next" ? "episode" : query.kind;
                const items = [];
                for (let i = query.offset; i < Math.min(total, query.offset + query.limit); ++i) {
                    items.push(sampleViewing(kind, kind + "-" + i, "Title " + i));
                }
                const next = query.offset + query.limit;
                return respondOk({ data: { items: items, nextOffset: next < total ? next : null } });
            }
            if (path === "/api/movies/discovery") {
                return respondOk({ data: { featured: sampleMovie("movie-1"), recentlyAdded: [], genres: [], franchises: [] } });
            }
            return respondOk({ data: [], meta: { current_page: 1, last_page: 1 } });
        };
    }

    function makeHome(api, controller, router) {
        const page = createTemporaryObject(homeComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router || null
        });
        settle(api);
        waitForRendering(page);
        return page;
    }

    function test_show_more_continue_watching_reads_the_next_titles_and_appends_them() {
        const api = makeApi(testCase.Window.window.contentItem);
        api.responder = viewingResponder(25);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const row = makeHome(api, controller).continueRow;
        compare(row.repeater.count, 20);
        compare(row.showMoreButton.text, "Show more Continue Watching");

        row.showMoreButton.activate();
        settle(api);
        const requests = requestsFor(api, "GET", "/api/user/continue-watching");
        compare(requests.length, 2);
        compare(requests[1].query, { offset: 20, limit: 20, kind: "movie" });
        compare(row.items.map(function(item) { return item.title; }).slice(18), ["Title 18", "Title 19", "Title 20",
                "Title 21", "Title 22", "Title 23", "Title 24"]);
        compare(row.repeater.count, 25);
        verify(!row.showMoreButton.visible);
    }

    function test_closing_the_player_reads_the_titles_on_show_again() {
        const api = makeApi(testCase.Window.window.contentItem);
        api.responder = viewingResponder(45);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const row = makeHome(api, controller).continueRow;
        row.showMoreButton.activate();
        settle(api);
        api.requests = [];
        controller.playerOpen = true;
        compare(api.requests.length, 0);
        controller.playerOpen = false;
        tryVerify(() => requestsFor(api, "GET", "/api/user/continue-watching").length === 2);
        settle(api);
        compare(requestsFor(api, "GET", "/api/user/continue-watching").map(function(request) {
            return request.query.offset;
        }), [0, 20]);
        compare(row.repeater.count, 40);
    }

    function test_viewing_card_shows_a_resume_position_past_an_hour_in_full() {
        const card = createTemporaryObject(viewingCardComponent, testCase.Window.window.contentItem, {
            item: facts.viewingItem({ titleKind: "movie", titleId: "movie-1", videoId: "video-1", title: "Portrait of a Lady on Fire",
                                      posterUrl: "", positionSeconds: 5999 })
        });
        const resume = findChild(card, "viewingCardResume");
        verify(resume !== null);
        compare(resume.text, "Resume at 1:39:59");
        verify(!resume.truncated);
    }

    function test_viewing_rows_fail_and_recover_on_their_own() {
        const api = makeApi(testCase.Window.window.contentItem);
        const answer = viewingResponder(25);
        let failing = "/api/user/continue-watching";
        api.responder = function(method, path, body, query) {
            return path === failing ? respondError(503, "The server is busy.") : answer(method, path, body, query);
        };
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const page = makeHome(api, controller);
        compare(page.continueRow.messageText.text, "Unable to load Continue Watching. The server is busy.");
        verify(page.upNextRow.repeater.count > 0);
        compare(page.upNextRow.messageText.text, "");

        failing = "";
        page.continueRow.retryButton.activate();
        settle(api);
        compare(page.continueRow.messageText.text, "");
        compare(page.continueRow.repeater.count, 20);

        failing = "/api/user/continue-watching";
        page.continueRow.showMoreButton.activate();
        settle(api);
        compare(page.continueRow.repeater.count, 20);
        compare(page.continueRow.messageText.text, "Unable to refresh Continue Watching. The server is busy.");

        api.responder = viewingResponder(0);
        controller.playerOpen = true;
        controller.playerOpen = false;
        tryCompare(page.continueRow.messageText, "text", "Nothing to continue yet.");
        settle(api);
        verify(!page.upNextRow.visible);
    }

    function test_viewing_cards_and_the_featured_movie_open_the_shared_menu() {
        const api = makeApi(testCase.Window.window.contentItem);
        api.responder = viewingResponder(1);
        const router = makeRouter(testCase.Window.window.contentItem, "/movies", "movies");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const page = makeHome(api, controller, router);

        const card = page.continueRow.repeater.itemAt(0);
        mouseClick(card, 40, 40, Qt.RightButton);
        compare(controller.playViewingCalls.length, 0);
        tryCompare(card.menu.menu, "opened", true);
        compare(card.menu.entries[0].label, "Resume");
        card.menu.menu.close();
        card.menuButton.activate();
        tryCompare(card.menu.menu, "opened", true);
        card.menu.trigger("open");
        compare(router.navigated, ["/movies/movie-0"]);
        card.menu.menu.close();

        const next = page.upNextRow.repeater.itemAt(0);
        compare(next.menu.kind, "episode");
        next.menu.trigger("open");
        compare(router.navigated[1], "/tv/episodes/episode-0");

        mouseClick(page.featuredCard, 20, 20, Qt.RightButton);
        const menu = findChild(page, "moviesFeaturedMenu");
        tryCompare(menu.menu, "opened", true);
        menu.trigger("addToCollection");
        compare(page.addDialog.movieId, "movie-1");
        page.addDialog.close();
        menu.menu.close();
    }

    function test_browse_list_rows_open_the_shared_menu() {
        const api = makeApi(testCase.Window.window.contentItem);
        api.responder = function(method, path) {
            if (path === "/api/movies/") return respondOk({ data: [sampleMovie("movie-1", "Arrival")], meta: {} });
            return respondOk({ data: [], meta: {} });
        };
        const router = makeRouter(testCase.Window.window.contentItem, "/movies/browse?view=list", "movies");
        const page = createTemporaryObject(browseComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: createTemporaryObject(fakeControllerComponent, testCase), router: router
        });
        settle(api);
        waitForRendering(page);
        const row = page.listRepeater.itemAt(0);
        compare(findChild(row, "movieRowMeta").text, "2024 · 7.5 · In progress");
        mouseClick(row, 80, 20, Qt.RightButton);
        tryCompare(row.menu.menu, "opened", true);
        compare(router.navigated, []);
        row.menu.menu.close();
        mouseClick(row.titleText, 4, 4);
        compare(router.navigated, ["/movies/movie-1"]);
    }

    function openMovie(movie, properties) {
        const api = makeApi(testCase.Window.window.contentItem);
        api.responder = function(method, path, body) {
            if (path === "/api/movies/" + movie.publicId) return respondOk({ data: Object.assign({}, movie) });
            if (path === "/api/user/movies/loved/state") return respondOk({ data: {} });
            if (path === "/api/activity/watched/movie/" + movie.publicId) movie.watched = body.watched === true;
            if (method === "PUT") return respondOk({ data: { watched: body.watched === true } });
            if (path === "/api/downloads/choices") return respondError(503, "Not now.");
            return respondOk({ data: [], meta: {} });
        };
        const page = createTemporaryObject(detailComponent, testCase.Window.window.contentItem, Object.assign({
            api: api, client: api.client, controller: createTemporaryObject(fakeControllerComponent, testCase),
            router: makeRouter(testCase.Window.window.contentItem, "/movies/" + movie.publicId, "movies"),
            params: { publicId: movie.publicId }
        }, properties || {}));
        settle(api);
        waitForRendering(page);
        return page;
    }

    function linkItems(item, use) {
        if (item.url !== undefined && item.label !== undefined || item.genre !== undefined) use(item);
        for (let i = 0; i < item.children.length; ++i) linkItems(item.children[i], use);
    }

    function test_text_links_start_at_the_text_column() {
        const movie = Object.assign(sampleMovie("movie-1", "Arrival"), {
            collectionName: "War", tmdbId: 329865, imdbId: "tt2543164",
            genres: [{ slug: "war", name: "War" }, { name: "No page" }, { slug: "drama", name: "Drama" }]
        });
        const page = openMovie(movie);
        const left = item => item.mapToItem(page, 0, 0).x;
        const franchise = findChild(page, "movieFranchiseLink");
        const column = left(franchise.parent);
        compare(left(franchise.label), column);
        compare(left(findChild(page, "movieAttribution")), column);
        compare(left(findChild(page, "tmdbLogo")), column);

        const genres = [];
        linkItems(page, item => { if (item.genre !== undefined) genres.push(item); });
        compare(genres.map(item => item.text), ["War", "Drama"]);
        compare(left(genres[0].label) - (left(franchise.label) + franchise.label.width), 16);

        for (const name of ["movieTmdbLink", "movieImdbLink"]) {
            const link = findChild(page, name);
            compare(left(link.icon), left(link.parent), name);
        }
        compare(left(findChild(page, "movieDetailsToggle").icon), left(page.details));
    }

    function test_the_favorites_button_shows_the_answer_that_follows_the_movie() {
        const window = testCase.Window.window.contentItem;
        const api = makeApi(window);
        api.responder = function(method, path, body, query) {
            if (path === "/api/movies/movie-1") return respondOk({ data: sampleMovie("movie-1") });
            if (path === "/api/user/movies/loved/state") return respondOk({ data: { "movie-1": query.movieIds === "movie-1" } });
            return respondOk({ data: [], meta: {} });
        };
        api.holding = true;
        const page = createTemporaryObject(detailComponent, window, {
            client: api.client, router: makeRouter(window, "/movies/movie-1", "movies"), params: { publicId: "movie-1" }
        });
        for (settle(api); api.held.length > 0; settle(api)) {
            const answers = api.held;
            api.held = [];
            for (const answer of answers) answer();
        }
        verify(page.favoriteKnown);
        compare(page.favorite, true);
        compare(requestsFor(api, "GET", "/api/user/movies/loved/state").length, 1);
    }

    function test_metadata_provider_is_credited_as_it_requires_data() {
        return [
            { tag: "tmdb", notice: "This product uses the TMDB API but is not endorsed or certified by TMDB.",
              url: "https://www.themoviedb.org" },
            { tag: "tvdb", notice: "Metadata provided by", url: "https://thetvdb.com" },
            { tag: "local", notice: "", url: "" }
        ];
    }

    function test_metadata_provider_is_credited_as_it_requires(row) {
        const page = openMovie(Object.assign(sampleMovie("movie-1"), { metadataSource: row.tag }));
        const credit = findChild(page, "movieAttribution");
        compare(credit.visible, row.notice.length > 0);
        if (row.notice.length === 0) return;
        compare(credit.noticeText.text, row.notice);
        verify(credit.link.visible);
        compare(credit.link.url, row.url);
    }

    function test_movie_detail_shows_tagline_language_versions_and_provider_pages() {
        const movie = Object.assign(sampleMovie("movie-1", "Arrival"), {
            tagline: "Why are they here?", originalLanguage: "en", tmdbId: 329865, imdbId: "tt2543164"
        });
        movie.videos = [
            { publicId: "video-movie-1", width: 1920, height: 1080, duration: 6960, positionSeconds: 0 },
            { publicId: "video-2", width: null, height: null, duration: 125, positionSeconds: 0,
              source: { kind: "disc", format: "bluray", menu: true, playable: true } }
        ];
        const page = openMovie(movie);
        compare(findChild(page, "movieTagline").text, "“Why are they here?”");
        compare(page.metadataText, "2024 · 1h 50m · 7.5 rating");
        compare(findChild(page, "movieLanguage").value, "EN");
        compare(findChild(page, "movieRuntime").value, "1h 50m");
        compare(findChild(page, "movieTmdbLink").url, "https://www.themoviedb.org/movie/329865");
        compare(findChild(page, "movieImdbLink").url, "https://www.imdb.com/title/tt2543164");
        const versions = page.details.versionRepeater;
        compare(versions.count, 2);
        compare(versions.itemAt(0).labelText.text, "Version 1 · 1920 × 1080");
        compare(versions.itemAt(0).durationText.text, "1:56:00");
        compare(versions.itemAt(1).labelText.text, "Version 2 · Blu-ray");
        compare(versions.itemAt(1).durationText.text, "2:05");

        page.details.toggleButton.activate();
        verify(!versions.itemAt(0).visible);

        const plain = openMovie(sampleMovie("movie-2"));
        verify(!findChild(plain, "movieTagline").visible);
        verify(!findChild(plain, "movieLanguage").visible);
        verify(!findChild(plain, "movieTmdbLink").visible);
        verify(!plain.details.versionRepeater.itemAt(0).visible);
    }

    function test_movie_detail_menu_plays_the_chosen_version_and_shares_the_page_state() {
        const movie = sampleMovie("movie-1", "Arrival");
        movie.videos.push({ publicId: "video-2", duration: 6600, positionSeconds: 30 });
        const page = openMovie(movie);
        page.selectedVideoId = "video-2";
        mouseClick(findChild(page, "movieHeaderArea"), 20, 20, Qt.RightButton);
        tryCompare(page.menu.menu, "opened", true);
        verify(!page.menu.entries.some(function(entry) { return entry.id === "open"; }));
        page.menu.trigger("play");
        compare(page.controller.playViewingCalls[0].videoId, "video-2");
        compare(page.controller.playViewingCalls[0].positionSeconds, 30);
        page.menu.trigger("watched");
        settle(page.client.server);
        compare(page.isWatched, true);
        verify(page.menu.entries.some(entry => entry.id === "unwatched"));
        page.menu.trigger("favorite");
        settle(page.client.server);
        compare(page.favoriteButton.text, "Remove from Favorites");
        page.menu.menu.close();
    }

    function test_an_extra_plays_from_its_card() {
        const movie = sampleMovie("movie-1", "Arrival");
        movie.extras = [{ placementPublicId: "extra-1", videoPublicId: "extra-video-1", kind: "trailer",
                          duration: 60, positionSeconds: 5, disc: null }];
        const page = openMovie(movie);
        findChild(page.extrasRow, "extraPlayButton").activate();
        compare(page.controller.playViewingCalls, [{ titleKind: "extra", titleId: "extra-1",
                videoId: "extra-video-1", title: "Trailer", positionSeconds: 5 }]);
    }

    Component {
        id: fakeDownloadsComponent
        QtObject {
            property string deviceId: "device-uuid"
            property double freeBytes: -1
            function deviceCapabilities() { return {}; }
        }
    }

    function chosenVideos(page) {
        return page.client.server.requests.filter(call => call.path === "/api/downloads/choices").map(call => call.body.video);
    }

    function test_the_page_downloads_the_chosen_version_and_its_extras() {
        const movie = sampleMovie("movie-1", "Arrival");
        movie.videos.push({ publicId: "video-2", duration: 6600, positionSeconds: 0 });
        movie.extras = [{ placementPublicId: "extra-1", videoPublicId: "extra-video-1", kind: "trailer",
                          duration: 60, positionSeconds: 0, disc: { title: 3, name: "Disc 2" } }];
        const page = openMovie(movie);
        const offersDownload = () => page.menu.entries.some(entry => entry.id === "download");
        verify(!offersDownload());
        verify(!findChild(page.extrasRow, "extraMenuButton").visible);

        const service = createTemporaryObject(fakeDownloadsComponent, testCase);
        page.client.downloads = service;
        page.menu.downloads = service;
        page.extrasRow.downloads = service;
        page.selectedVideoId = "video-2";
        verify(offersDownload());
        page.menu.trigger("download");
        tryVerify(() => chosenVideos(page).length === 1);
        compare(chosenVideos(page), ["video-2"]);
        page.menu.download.dialog.close();

        findChild(page.extrasRow, "extraMenuButton").activate();
        tryCompare(page.extrasRow.menu, "opened", true);
        page.extrasRow.menu.triggerIndex(0);
        const target = page.extrasRow.download.target();
        compare(target.title, "Arrival · Title 3 (1:00)");
        compare(target.titleKind, "extra");
        compare(target.titleId, "extra-1");
        tryVerify(() => chosenVideos(page).length === 2);
        compare(chosenVideos(page), ["video-2", "extra-video-1"]);
        page.extrasRow.download.dialog.close();
    }

    function test_titles_of_several_discs_name_their_disc_data() {
        return [
            { tag: "one disc", second: "Disc 1", shown: "", title: "Title 2" },
            { tag: "two discs", second: "Disc 2", shown: "Disc 1", title: "Title 2 · Disc 1" }
        ];
    }

    function test_titles_of_several_discs_name_their_disc(row) {
        const movie = sampleMovie("movie-1", "Arrival");
        movie.extras = ["Disc 1", row.second].map((name, i) => ({
            placementPublicId: "extra-" + i, videoPublicId: "extra-video-" + i, kind: "extra", duration: null,
            positionSeconds: 0, disc: { title: 2, name: name }
        }));
        const page = openMovie(movie);
        const card = page.extrasRow.repeater.itemAt(0);
        compare(card.extra.discName, row.shown);
        findChild(card, "extraPlayButton").activate();
        compare(page.controller.playViewingCalls[0].title, row.title);
    }

    function test_closing_the_player_refreshes_the_resume_position() {
        const movie = sampleMovie("movie-1", "Arrival");
        const page = openMovie(movie);
        compare(page.resumeSeconds, 120);
        page.controller.playerOpen = true;
        movie.videos = [Object.assign({}, movie.videos[0], { positionSeconds: 3000 })];
        page.controller.playerOpen = false;
        tryCompare(page, "resumeSeconds", 3000);
        verify(page.hasMovie);
    }

    function test_movie_detail_actions_play_watched_favorite_extras_credits_and_links() {
        const api = makeApi(testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/movies/movie-1", "movies");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const movie = sampleMovie("movie-1", "Arrival");
        movie.videos = [
            { publicId: "video-1", width: 1920, height: 1080, duration: 6600, positionSeconds: 120,
              source: { kind: "file", format: null, menu: false, playable: true, unavailableReason: null } },
            { publicId: "video-2", width: 1280, height: 720, duration: 6600, positionSeconds: 0,
              source: { kind: "file", format: null, menu: false, playable: true, unavailableReason: null } }
        ];
        movie.defaultVideoPublicId = "video-1";
        movie.extras = [
            { placementPublicId: "extra-1", videoPublicId: "extra-video-1", kind: "trailer",
              duration: 60, positionSeconds: 5, disc: null }
        ];
        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/movies/movie-1") {
                return respondOk({ data: JSON.parse(JSON.stringify(movie)) });
            }
            if (method === "GET" && path === "/api/movies/movie-1/credits") {
                return respondOk({ data: [{ publicId: "credit-1", personPublicId: "person-1",
                    name: "Amy Adams", profileUrl: "", role: { role: "cast", job: "Actor",
                    characterName: "Louise Banks", department: "Acting" } }],
                    meta: { current_page: 1, last_page: 1, total: 1 } });
            }
            if (method === "GET" && path === "/api/user/movies/loved/state") {
                return respondOk({ data: { "movie-1": true } });
            }
            if (method === "PUT" && path === "/api/activity/watched/movie/movie-1") {
                movie.watched = body.watched === true;
                return respondOk({ data: { watched: body.watched === true, titles: 1 } });
            }
            if (method === "DELETE" && path === "/api/user/movies/loved/movie-1") {
                return respondOk({ data: { moviePublicId: "movie-1", favorited: false } });
            }
            if (method === "PUT" && path === "/api/user/movies/loved/movie-1") {
                return respondOk({ data: { moviePublicId: "movie-1", favorited: true } });
            }
            return respondOk({ data: null });
        };
        const page = createTemporaryObject(detailComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router, params: { publicId: "movie-1" }
        });
        settle(api);
        compare(page.routeName, "movies.movie");
        compare(page.displayTitle, "Arrival");
        compare(page.errorMessage, "");
        compare(controller.openMovieCalls.length, 0);
        compare(page.selectedVideoId, "video-1");
        compare(page.resumeSeconds, 120);
        compare(page.playButton.text, "Resume");
        verify(page.favoriteKnown);
        compare(page.favorite, true);
        compare(page.credits.length, 1);
        compare(page.extras.length, 1);

        page.playSelected();
        settle(api);
        compare(controller.playViewingCalls.length, 1);
        compare(controller.playViewingCalls[0], {
            titleKind: "movie", titleId: "movie-1", videoId: "video-1", title: "Arrival", positionSeconds: 120
        });
        page.menu.trigger("startOver");
        settle(api);
        compare(controller.playViewingCalls.length, 2);
        compare(controller.playViewingCalls[1].positionSeconds, 0);
        controller.playViewingCalls = [];

        page.openDiscMenu(0);
        compare(controller.discMenuCalls.length, 0);
        const discMenus = () => page.menu.entries.filter(entry => entry.id.startsWith("disc:"));
        compare(discMenus().length, 0);
        movie.videos[0].source = { kind: "disc", format: "bluray", name: "Arrival", menu: true, playable: true, unavailableReason: null };
        controller.playerOpen = true;
        controller.playerOpen = false;
        tryVerify(() => discMenus().length === 1);
        compare(discMenus()[0].label, "Disc menu");
        page.menu.trigger(discMenus()[0].id);
        compare(controller.playViewingCalls.length, 0);
        const film = {
            titleKind: "movie", titleId: "movie-1", videoId: "video-1", title: "Arrival", positionSeconds: 120,
            extras: [{ videoId: "extra-video-1", titleId: "extra-1" }]
        };
        compare(controller.discMenuCalls, [Object.assign({ discVideoId: "video-1", format: "bluray" }, film)]);

        // The extra lies on a disc of its own, whose menu the page offers beside the film's.
        movie.extras[0].disc = { name: "Bonus", format: "dvd", title: 3 };
        controller.playerOpen = true;
        controller.playerOpen = false;
        const several = () => page.menu.entries.find(entry => entry.id === "discs");
        tryVerify(() => several() !== undefined);
        compare(several().submenu.map(entry => entry.label), ["Arrival", "Bonus"]);
        page.menu.trigger(several().submenu[1].id);
        compare(controller.discMenuCalls[1], Object.assign({ discVideoId: "extra-video-1", format: "dvd" }, film));

        page.menu.trigger("watched");
        settle(api);
        compare(page.isWatched, true);
        compare(requestsFor(api, "PUT", "/api/activity/watched/movie/movie-1").length, 1);

        page.toggleFavorite();
        settle(api);
        compare(page.favorite, false);
        compare(requestsFor(api, "DELETE", "/api/user/movies/loved/movie-1").length, 1);
        page.toggleFavorite();
        settle(api);
        compare(page.favorite, true);
        compare(requestsFor(api, "PUT", "/api/user/movies/loved/movie-1").length, 1);

        page.openPerson("person-1");
        compare(router.navigated[router.navigated.length - 1], "/people/person-1");
        page.openGenre({ slug: "scifi" });
        compare(router.navigated[router.navigated.length - 1], "/movies/browse?genre=scifi");
        page.openFranchise();
        compare(router.navigated[router.navigated.length - 1], "/movies/franchises/42");

        page.selectedVideoId = "video-2";
        settle(api);
        compare(page.selectedVideo.publicId, "video-2");
    }

    function test_movie_metadata_edit_poster_backdrop_and_admin_visibility() {
        const api = makeApi(testCase.Window.window.contentItem);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/movies/movie-1", "movies");
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const movie = sampleMovie("movie-1", "Arrival");
        movie.summary = "Original summary";
        movie.overview = "Original overview";
        movie.tagline = "Original tagline";
        movie.originalLanguage = "en";
        movie.releaseDate = "2016-11-10";
        let stored = Object.assign({}, movie);
        let patchRequests = [];
        api.responder = function(method, path, body) {
            if (method === "GET" && path === "/api/movies/movie-1") return respondOk({ data: stored });
            if (method === "GET" && path === "/api/movies/movie-1/credits") {
                return respondOk({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } });
            }
            if (method === "GET" && path === "/api/user/movies/loved/state") return respondOk({ data: {} });
            if (method === "PATCH" && path === "/api/movies/movie-1") {
                patchRequests = patchRequests.concat([body]);
                const updated = Object.assign({}, stored);
                for (const key in body) {
                    if (key === "clearFields") {
                        for (let i = 0; i < body.clearFields.length; ++i) updated[body.clearFields[i]] = null;
                    } else {
                        updated[key] = body[key];
                    }
                }
                stored = updated;
                return respondOk({ data: updated });
            }
            if (method === "POST" && path === "/api/movies/movie-1/artwork/poster") {
                stored = Object.assign({}, stored, { posterUrl: "/api/images/img-poster/file", lockedFields: ["posterUrl"] });
                return respondOk({ data: { publicId: "img-poster", url: "/api/images/img-poster/file",
                    size: 12, width: 4, height: 6 } });
            }
            if (method === "POST" && path === "/api/movies/movie-1/artwork/backdrop") {
                stored = Object.assign({}, stored, { backdropUrl: "/api/images/img-backdrop/file" });
                return respondOk({ data: { publicId: "img-backdrop", url: "/api/images/img-backdrop/file",
                    size: 20, width: 8, height: 4 } });
            }
            if (method === "DELETE" && path === "/api/movies/movie-1/artwork/poster") {
                stored = Object.assign({}, stored, { posterUrl: null });
                return { ok: true, status: 204, data: null, error: "", errorCode: "",
                         errorReason: "", retryAfterSeconds: 0, networkError: 0 };
            }
            return respondOk({ data: null });
        };
        const page = createTemporaryObject(detailComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router, auth: auth, params: { publicId: "movie-1" }
        });
        settle(api);
        findChild(page, "movieMenuButton").activate();
        tryVerify(() => page.menu.menu !== null && page.menu.menu.opened);
        verify(page.menu.entries.some(entry => entry.id === "edit"));
        page.menu.menu.close();
        page.menu.trigger("edit");
        settle(api);
        verify(page.editDialog.opened);
        const titleField = findChild(page.editDialog, "movieEditTitle");
        const yearField = findChild(page.editDialog, "movieEditYear");
        const summaryField = findChild(page.editDialog, "movieEditSummary");
        const ratingField = findChild(page.editDialog, "movieEditRating");
        const languageField = findChild(page.editDialog, "movieEditLanguage");
        const releaseField = findChild(page.editDialog, "movieEditReleaseDate");
        verify(titleField !== null);
        compare(titleField.text, "Arrival");
        compare(yearField.text, "2024");
        compare(summaryField.text, "Original summary");
        compare(ratingField.text, "7.5");
        compare(languageField.text, "en");
        compare(releaseField.text, "2016-11-10");

        titleField.text = "Arrival Remastered";
        yearField.text = "2017";
        summaryField.text = "New summary";
        ratingField.text = "";
        languageField.text = "fr";
        settle(api);
        page.editDialog.confirmButton.activate();
        settle(api);
        compare(patchRequests.length, 1);
        compare(patchRequests[0].title, "Arrival Remastered");
        compare(patchRequests[0].year, 2017);
        compare(patchRequests[0].summary, "New summary");
        compare(patchRequests[0].originalLanguage, "fr");
        verify(patchRequests[0].clearFields.indexOf("rating") >= 0);
        compare(page.movie.title, "Arrival Remastered");
        compare(page.displayTitle, "Arrival Remastered");
        compare(page.videos.length, 1);

        page.menu.trigger("edit");
        settle(api);
        const picture = Qt.resolvedUrl("cover.png");
        page.editDialog.uploadArtwork("poster", picture);
        tryCompare(page.editDialog, "artworkBusy", false);
        settle(api);
        compare(page.editDialog.posterError, "");
        compare(requestsFor(api, "POST", "/api/movies/movie-1/artwork/poster").length, 1);
        compare(page.movie.posterUrl, "/api/images/img-poster/file");
        verify(page.movie.lockedFields.indexOf("posterUrl") >= 0);
        page.editDialog.uploadArtwork("backdrop", picture);
        tryCompare(page.editDialog, "artworkBusy", false);
        settle(api);
        compare(page.movie.backdropUrl, "/api/images/img-backdrop/file");
        page.editDialog.removeArtwork("poster");
        tryCompare(page.editDialog, "artworkBusy", false);
        settle(api);
        compare(requestsFor(api, "DELETE", "/api/movies/movie-1/artwork/poster").length, 1);
        compare(page.movie.posterUrl, null);

        // Invalid input keeps the dialog open and sends no metadata change.
        const before = patchRequests.length;
        const currentTitle = findChild(page.editDialog, "movieEditTitle");
        const currentYear = findChild(page.editDialog, "movieEditYear");
        currentTitle.text = "Another title";
        currentYear.text = "not-a-year";
        settle(api);
        page.editDialog.confirmButton.activate();
        settle(api);
        compare(patchRequests.length, before);
        tryCompare(page.editDialog, "opened", true);
        verify(page.editDialog.errorText.indexOf("Year") >= 0);
        page.editDialog.reject();

        const memberAuth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem,
            { isAdmin: false });
        const memberPage = createTemporaryObject(detailComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router, auth: memberAuth, params: { publicId: "movie-1" }
        });
        settle(api);
        verify(!memberPage.menu.entries.some(entry => entry.id === "edit"));
    }

    function test_movie_detail_not_found_and_retry() {
        const api = makeApi(testCase.Window.window.contentItem);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        api.responder = function(method, path) {
            if (path === "/api/movies/missing") return respondError(404, "Not found");
            return respondOk({ data: null });
        };
        const page = createTemporaryObject(detailComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, params: { publicId: "missing" }
        });
        settle(api);
        compare(page.notFound, true);
        verify(page.stateView.empty);
        compare(page.stateView.emptyState.title, "Movie unavailable");
    }

    function test_movies_browse_filters_sort_view_and_pagination() {
        const api = makeApi(testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/movies/browse?genre=scifi", "movies");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        api.responder = function(method, path, body, query) {
            if (path === "/api/movies/") {
                return respondOk({ data: [sampleMovie("movie-1", "Arrival")],
                    meta: { current_page: Number(query.page) || 1, last_page: 2, total: 25 } });
            }
            if (path === "/api/movies/genres") {
                return respondOk({ data: [{ slug: "scifi", name: "Science Fiction", count: 3 }],
                    meta: { current_page: 1, last_page: 1 } });
            }
            return respondOk({ data: [] });
        };
        const page = createTemporaryObject(browseComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router
        });
        settle(api);
        compare(page.routeName, "movies.browse");
        compare(page.loading, false);
        compare(page.selectedGenre, "scifi");
        compare(page.page, 1);
        compare(page.genres.length, 1);
        compare(page.movies.length, 1);
        compare(page.totalPages, 2);

        const first = requestsFor(api, "GET", "/api/movies/")[0];
        compare(first.query.genre, "scifi");
        // Four rows of the seven cards that fit side by side.
        compare(first.query.limit, 28);
        compare(first.query.watched, "all");
        compare(first.query.sort, "title_asc");

        page.searchField.text = "arrival";
        page.yearField.text = "2016";
        page.watchedCombo.optionSelected("watched");
        page.applyFilters();
        settle(api);
        const filteredRequest = requestsFor(api, "GET", "/api/movies/")[1];
        compare(filteredRequest.query.q, "arrival");
        compare(filteredRequest.query.year, 2016);
        compare(filteredRequest.query.watched, "watched");
        compare(filteredRequest.query.genre, "scifi");
        verify(router.navigated[router.navigated.length - 1].indexOf("/movies/browse?") === 0);

        page.changeSort("rating_desc");
        settle(api);
        compare(page.sort, "rating_desc");
        page.setPage(2);
        settle(api);
        compare(page.page, 2);
        verify(page.previousButton.enabled);
        compare(requestsFor(api, "GET", "/api/movies/")[requestsFor(api, "GET", "/api/movies/").length - 1].query.page, 2);

        page.toggleView();
        compare(page.viewMode, "list");
        page.clearFilters();
        settle(api);
        compare(page.watched, "all");
        compare(page.searchField.text, "");
    }

    function test_a_chosen_filter_applies_with_the_apply_button() {
        const window = testCase.Window.window.contentItem;
        const api = makeApi(window);
        const router = makeRouter(window, "/movies/browse", "movies");
        api.responder = function(method, path) {
            if (path === "/api/movies/genres") return respondOk({ data: [{ slug: "scifi", name: "Science Fiction", count: 3 }] });
            return respondOk({ data: [], meta: { current_page: 1, last_page: 3 } });
        };
        const page = createTemporaryObject(browseComponent, window, { client: api.client, router: router });
        settle(api);
        waitForRendering(page);
        page.genreCombo.optionSelected("scifi");
        page.watchedCombo.optionSelected("unwatched");
        compare(page.genreCombo.value, "scifi");
        compare(page.watchedCombo.value, "unwatched");
        verify(!findChild(page, "moviesClearFilters").visible);
        compare(page.emptyText, "Your movie library is empty.");

        page.changeSort("rating_desc");
        compare(router.route, "/movies/browse?sort=rating_desc");
        page.toggleView();
        compare(router.route, "/movies/browse?sort=rating_desc&view=list");
        settle(api);
        const sorted = requestsFor(api, "GET", "/api/movies/").pop().query;
        compare(sorted.genre, undefined);
        compare(sorted.watched, "all");
        compare(page.genreCombo.value, "scifi");

        page.yearField.text = "20266";
        page.applyFilters();
        compare(router.route, "/movies/browse?genre=scifi&watched=unwatched&sort=rating_desc&view=list");
        compare(page.yearField.text, "");
        settle(api);
        const applied = requestsFor(api, "GET", "/api/movies/").pop().query;
        compare(applied.genre, "scifi");
        compare(applied.watched, "unwatched");
        verify(findChild(page, "moviesClearFilters").visible);
        page.clearFilters();
        compare(page.genreCombo.value, "");
        compare(page.watchedCombo.value, "all");
    }

    function test_movie_genres_people_directors_franchise_favorites_and_recent() {
        const api = makeApi(testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/movies/genres", "movies");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const movie = sampleMovie("movie-1", "Arrival");
        api.responder = function(method, path, body, query) {
            if (path === "/api/movies/genres") {
                return respondOk({ data: [{ slug: "scifi", name: "Science Fiction", count: 1 }],
                    meta: { current_page: 1, last_page: 1 } });
            }
            if (path === "/api/user/movies/loved" || path === "/api/user/movies/recent") {
                return respondOk({ data: [movie], meta: { current_page: 1, last_page: 2 } });
            }
            if (path === "/api/movies/search/people" || path === "/api/movies/directors") {
                return respondOk({ data: [{ publicId: "person-1", name: "Mira Jensen",
                    profileUrl: "", movieCount: 2 }], meta: { current_page: 1, last_page: 1 } });
            }
            if (path === "/api/movies/directors/person-1") {
                return respondOk({ data: { publicId: "person-1", name: "Mira Jensen", profileUrl: "", movieCount: 2 } });
            }
            if (path === "/api/movies/directors/person-1/movies") {
                return respondOk({ data: [movie], meta: { current_page: 1, last_page: 1 } });
            }
            if (path === "/api/movies/franchises/42") {
                return respondOk({ data: { collectionId: 42, name: "Night Saga", count: 1, movies: [movie] },
                    meta: { current_page: 1, last_page: 1 } });
            }
            return respondOk({ data: [], meta: { current_page: 1, last_page: 1 } });
        };

        const genres = createTemporaryObject(genresComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router
        });
        settle(api);
        compare(genres.repeater.count, 1);
        genres.openGenre({ slug: "scifi" });
        compare(router.navigated[router.navigated.length - 1], "/movies/browse?genre=scifi");

        const people = createTemporaryObject(peopleComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router
        });
        settle(api);
        compare(people.gridRepeater.count, 1);
        compare(people.people[0].name, "Mira Jensen");
        people.searchField.text = "Mira";
        people.applySearch();
        settle(api);
        verify(requestsFor(api, "GET", "/api/movies/search/people")[requestsFor(api, "GET", "/api/movies/search/people").length - 1].query.q === "Mira");

        const directors = createTemporaryObject(directorsComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router
        });
        settle(api);
        compare(directors.directors[0].name, "Mira Jensen");
        directors.openDirector(directors.directors[0]);
        compare(router.navigated[router.navigated.length - 1], "/movies/directors/person-1");

        const detailRouter = makeRouter(testCase.Window.window.contentItem, "/movies/directors/person-1", "movies");
        const directorDetail = createTemporaryObject(directorDetailComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: detailRouter, params: { publicId: "person-1" }
        });
        settle(api);
        compare(directorDetail.director.name, "Mira Jensen");
        compare(directorDetail.movies.length, 1);
        compare(directorDetail.gridRepeater.count, 1);
        directorDetail.navigate("/people/person-1");

        const franchise = createTemporaryObject(franchiseComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router, params: { collectionId: "42" }
        });
        settle(api);
        compare(franchise.displayTitle, "Night Saga");
        compare(franchise.movies.length, 1);
        verify(franchise.gridRepeater.count === 1);
        verify(findChild(franchise, "franchiseMoviesTitle").visible);

        const favorites = createTemporaryObject(favoritesComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router
        });
        settle(api);
        compare(favorites.gridRepeater.count, 1);
        verify(favorites.nextButton.visible);
        favorites.setPage(2);
        settle(api);
        compare(requestsFor(api, "GET", "/api/user/movies/loved")[1].query.page, 2);

        const recent = createTemporaryObject(recentComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router
        });
        settle(api);
        compare(recent.gridRepeater.count, 1);
        compare(recent.movies[0].title, "Arrival");
    }

    function test_movie_card_actions_and_add_to_collection_dialog() {
        const api = makeApi(testCase.Window.window.contentItem);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/movies", "movies");
        const movie = sampleMovie("movie-1", "Arrival");
        api.responder = function(method, path, body) {
            if (path === "/api/movies/") return respondOk({ data: [movie], meta: { current_page: 1, last_page: 1 } });
            if (path === "/api/user/movies/loved/state") return respondOk({ data: { "movie-1": false } });
            if (method === "PUT" && path === "/api/activity/watched/movie/movie-1") {
                return respondOk({ data: { watched: body.watched === true, titles: 1 } });
            }
            if (method === "PUT" && path === "/api/user/movies/loved/movie-1") {
                return respondOk({ data: { moviePublicId: "movie-1", favorited: true } });
            }
            if (method === "DELETE" && path === "/api/user/movies/loved/movie-1") {
                return respondOk({ data: { moviePublicId: "movie-1", favorited: false } });
            }
            if (method === "DELETE" && path === "/api/movies/collections/col-9/movies/movie-1") {
                return { ok: true, status: 204, data: null, error: "", errorCode: "",
                         errorReason: "", retryAfterSeconds: 0, networkError: 0 };
            }
            if (method === "GET" && path === "/api/movies/collections") {
                return respondOk({ data: [{ publicId: "col-1", name: "Friday Picks", count: 1 }],
                    meta: { current_page: 1, last_page: 1 } });
            }
            if (method === "PUT" && path === "/api/movies/collections/col-1/movies/movie-1") {
                return respondOk({ data: { publicId: "col-1", name: "Friday Picks", revision: 2,
                    count: 1, movies: [movie] } });
            }
            return respondOk({ data: null });
        };
        const card = createTemporaryObject(cardHostComponent, testCase.Window.window.contentItem, {
            client: api.client
        }).card;
        card.controller = controller;
        card.router = router;
        card.collectionId = "col-9";
        settle(api);
        compare(card.movieTitle, "Arrival");
        const menu = card.menu;
        menu.openAt(card, 10, 10);
        settle(api);
        compare(menu.favoriteKnown, true);
        compare(menu.favorite, false);
        let changed = 0;
        card.changed.connect(function() { changed += 1; });

        menu.trigger("play");
        compare(controller.playViewingCalls.length, 1);
        compare(controller.playViewingCalls[0].titleKind, "movie");
        compare(controller.playViewingCalls[0].titleId, "movie-1");
        compare(controller.playViewingCalls[0].title, "Arrival");
        compare(controller.playViewingCalls[0].videoId, "video-movie-1");
        compare(controller.playViewingCalls[0].positionSeconds, 120);

        menu.trigger("watched");
        settle(api);
        compare(card.isWatched, true);
        compare(requestsFor(api, "PUT", "/api/activity/watched/movie/movie-1")[0].body.watched, true);
        menu.trigger("unwatched");
        settle(api);
        compare(card.isWatched, false);
        compare(requestsFor(api, "PUT", "/api/activity/watched/movie/movie-1")[1].body.watched, false);

        menu.trigger("favorite");
        settle(api);
        compare(menu.favorite, true);
        menu.trigger("unfavorite");
        settle(api);
        compare(menu.favorite, false);
        compare(requestsFor(api, "DELETE", "/api/user/movies/loved/movie-1").length, 1);

        let chosen = null;
        card.addToCollectionRequested.connect(function(movie) { chosen = movie; });
        menu.trigger("addToCollection");
        compare(chosen.publicId, "movie-1");

        menu.trigger("removeFromCollection");
        settle(api);
        compare(requestsFor(api, "DELETE", "/api/movies/collections/col-9/movies/movie-1").length, 1);
        verify(changed >= 4);

        const dialogWrapper = createTemporaryObject(addDialogComponent, testCase.Window.window.contentItem);
        const dialog = dialogWrapper.dialog;
        dialog.client = api.client;
        let added = [];
        dialog.added.connect(function(id) { added = added.concat([String(id)]); });
        dialog.openFor("movie-1", "Arrival");
        settle(api);
        compare(dialog.collections.length, 1);
        compare(dialog.collectionRepeater.count, 1);
        dialog.chooseCollection("col-1");
        settle(api);
        compare(added.length, 1);
        compare(added[0], "col-1");
        compare(Object.keys(requestsFor(api, "PUT", "/api/movies/collections/col-1/movies/movie-1")[0].body).length, 0);
    }

    function test_movie_collections_create_search_and_collection_detail_order_conflict() {
        const api = makeApi(testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/movies/collections", "movies");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        let failOrder = true;
        let revision = 3;
        const movies = [sampleMovie("movie-1", "First Movie"), sampleMovie("movie-2", "Second Movie")];
        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/movies/collections") {
                return respondOk({ data: [{ publicId: "col-1", name: "Friday Picks", count: 2 }],
                    meta: { current_page: 1, last_page: 1 } });
            }
            if (method === "POST" && path === "/api/movies/collections") {
                return respondOk({ data: { publicId: "col-new", name: body.name, revision: 1, count: 0, movies: [] } }, 201);
            }
            if (method === "GET" && path === "/api/movies/franchises") {
                return respondOk({ data: [{ collectionId: 42, name: "Night Saga", count: 2 }],
                    meta: { current_page: 1, last_page: 1 } });
            }
            if (method === "GET" && path === "/api/movies/collections/col-1") {
                return respondOk({ data: { publicId: "col-1", name: "Friday Picks",
                    revision: revision, count: 2, movies: movies } });
            }
            if (method === "PATCH" && path === "/api/movies/collections/col-1") {
                return respondOk({ data: { publicId: "col-1", name: body.name,
                    revision: revision + 1, count: 2, movies: movies } });
            }
            if (method === "PUT" && path === "/api/movies/collections/col-1/order") {
                if (failOrder) return respondError(409, "Conflict");
                return respondOk({ data: { publicId: "col-1", name: "Friday Picks",
                    revision: body.revision + 1, count: 2, movies: movies } });
            }
            if (method === "DELETE" && path === "/api/movies/collections/col-1") {
                return { ok: true, status: 204, data: null, error: "", errorCode: "",
                         errorReason: "", retryAfterSeconds: 0, networkError: 0 };
            }
            return respondOk({ data: [] });
        };

        const page = createTemporaryObject(collectionsComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router
        });
        settle(api);
        compare(page.collectionRepeater.count, 1);
        compare(page.franchiseRepeater.count, 1);
        page.searchField.text = "Friday";
        page.applySearch();
        settle(api);
        compare(requestsFor(api, "GET", "/api/movies/collections")[1].query.q, "Friday");
        page.nameField.text = "New Picks";
        page.createCollection();
        settle(api);
        compare(requestsFor(api, "POST", "/api/movies/collections")[0].body.name, "New Picks");
        compare(router.navigated[router.navigated.length - 1], "/movies/collections/col-new");

        const detailRouter = makeRouter(testCase.Window.window.contentItem, "/movies/collections/col-1", "movies");
        const detail = createTemporaryObject(collectionDetailComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: detailRouter, params: { publicId: "col-1" }
        });
        settle(api);
        compare(detail.collection.name, "Friday Picks");
        compare(detail.movieRepeater.count, 2);
        const firstCard = detail.movieRepeater.itemAt(0).children[0];
        firstCard.menu.trigger("addToCollection");
        settle(api);
        compare(detail.addDialog.opened, true);
        compare(detail.addDialog.movieId, "movie-1");
        detail.addDialog.close();
        detail.moveMovie(1, -1);
        settle(api);
        const order = requestsFor(api, "PUT", "/api/movies/collections/col-1/order");
        compare(order.length, 1);
        compare(order[0].body.revision, 3);
        compare(order[0].body.movieIds.join(","), "movie-2,movie-1");
        compare(detail.conflict, true);
        compare(detail.saveError, "This collection changed. Reload it before changing its order.");
        verify(detail.reloadButton.visible);
        failOrder = false;
        revision = 4;
        detail.reloadOrder();
        settle(api);
        compare(detail.collection.revision, 4);
        detail.moveMovie(1, -1);
        settle(api);
        const second = requestsFor(api, "PUT", "/api/movies/collections/col-1/order")[1];
        compare(second.body.revision, 4);
        compare(detail.conflict, false);
        detail.nameField.text = "Renamed Picks";
        detail.rename();
        settle(api);
        compare(requestsFor(api, "PATCH", "/api/movies/collections/col-1")[0].body.name, "Renamed Picks");
        const deleteButton = findChild(detail, "collectionDeleteButton");
        deleteButton.forceActiveFocus();
        keyClick(Qt.Key_Return);
        verify(detail.confirmDeleteRow.visible);
        keyClick(Qt.Key_Escape);
        verify(!detail.confirmDeleteRow.visible);
        compare(deleteButton.activeFocus, true);
        detail.requestDelete();
        detail.confirmDeleteCollection();
        settle(api);
        compare(requestsFor(api, "DELETE", "/api/movies/collections/col-1").length, 1);
        compare(detailRouter.navigated[detailRouter.navigated.length - 1], "/movies/collections");
    }

    function test_collections_route_scrolls_to_the_franchises_it_asks_for() {
        const api = makeApi(testCase.Window.window.contentItem);
        const group = function(key, count) {
            const rows = [];
            for (let i = 0; i < count; ++i) rows.push({ publicId: key + i, collectionId: i, name: key + " " + i, count: 1 });
            return respondOk({ data: rows, meta: { current_page: 1, last_page: 2 } });
        };
        api.responder = function(method, path) { return group(path.slice(-10), 60); };
        api.holding = true;
        const router = makeRouter(testCase.Window.window.contentItem, "/movies/collections?q=Night&section=franchises", "movies");
        const page = createTemporaryObject(collectionsComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: null, router: router
        });
        settle(api);
        const flickable = page.scrollArea.flickableItem;
        const paths = api.requests.map(function(request) { return request.path; });
        compare(paths.slice().sort(), ["/api/movies/collections", "/api/movies/franchises"]);
        // The collections above the franchises answer last and push them down.
        api.held[paths.indexOf("/api/movies/franchises")]();
        settle(api);
        api.held[paths.indexOf("/api/movies/collections")]();
        tryVerify(function() {
            return Math.abs(page.franchisesHeading.mapToItem(page, 0, 0).y) < 2;
        }, 1000);

        flickable.contentY = 0;
        api.holding = false;
        page.setCollectionPage(2);
        settle(api);
        compare(flickable.contentY, 0);
    }

    function test_movies_browse_header_fits_title_and_actions_at_narrow_width() {
        const host = createTemporaryObject(narrowHostComponent, testCase.Window.window.contentItem);
        const api = makeApi(host);
        api.responder = function(method, path, body, query) {
            return respondOk({ data: [], meta: { current_page: 1, last_page: 1, total: 0 } });
        };
        const router = makeRouter(host, "/movies/browse", "movies");
        const controller = createTemporaryObject(fakeControllerComponent, host);
        const page = createTemporaryObject(browseComponent, host, {
            client: api.client, controller: controller, router: router
        });
        verify(page !== null);
        wait(20);
        const title = findChild(page, "pageTitle");
        const sortCombo = findChild(page, "moviesSortCombo");
        const viewToggle = findChild(page, "moviesViewToggle");
        const backButton = findChild(page, "moviesBrowseBack");
        verify(title !== null && sortCombo !== null && viewToggle !== null && backButton !== null);
        verify(!title.truncated, "the title must not elide when actions wrap");
        verify(title.width + 0.5 >= title.implicitWidth);
        const titleBottom = title.mapToItem(page, 0, title.height).y;
        const controls = [backButton, sortCombo, viewToggle];
        for (let i = 0; i < controls.length; ++i) {
            const control = controls[i];
            const point = control.mapToItem(page, 0, 0);
            verify(point.x >= -0.5);
            verify(point.x + control.width <= host.width + 0.5);
            verify(point.y >= titleBottom + 8,
                   control.objectName + " must wrap below the page title at narrow widths");
        }
    }
}
