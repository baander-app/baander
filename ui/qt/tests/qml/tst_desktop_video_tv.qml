import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopVideoTv"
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
            property string route: "/tv"
            property string path: "/tv"
            property var query: ({})
            property string mediaMode: "tv"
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
                route = String(value);
                const question = route.indexOf("?");
                path = question >= 0 ? route.slice(0, question) : route;
                query = parse(question >= 0 ? route.slice(question + 1) : "");
            }
            function replace(value) { navigate(value); }
        }
    }

    Component {
        id: fakeControllerComponent
        QtObject {
            property bool playerOpen: false
            property string playerTitle: ""
            property string videoError: ""
            property string playbackCreditWarning: ""
            property var tvContinueWatching: []
            property var upNext: []
            property var seriesNextEpisode: ({})
            property var openSeriesCalls: []
            property var playEpisodeCalls: []
            property var playViewingCalls: []
            function openSeriesDetail(id) { openSeriesCalls = openSeriesCalls.concat([String(id)]); }
            function playEpisodeVideo(videoId, startSeconds) {
                playEpisodeCalls = playEpisodeCalls.concat([{ videoId: String(videoId), startSeconds: Number(startSeconds) }]);
            }
            function playViewingItem(item) { playViewingCalls = playViewingCalls.concat([item]); }
            function requestLeavePlayer() {}
        }
    }

    Component { id: tvHomeComponent; TvHomePage { anchors.fill: parent } }
    Component { id: tvShowsComponent; TvShowsPage { anchors.fill: parent } }
    Component { id: tvBrowseComponent; TvBrowsePage { anchors.fill: parent } }
    Component { id: seriesComponent; TvSeriesDetailPage { anchors.fill: parent } }
    Component { id: episodeComponent; TvEpisodeDetailPage { anchors.fill: parent } }

    function makeApi(parent) {
        return createTemporaryObject(fakeApiComponent, parent);
    }

    /** Waits until the pages have asked for everything that the answers lead to. */
    function settle(api) {
        for (let count = -1; count !== api.requests.length; wait(30)) count = api.requests.length;
    }

    function makeRouter(parent, route) {
        const router = createTemporaryObject(fakeRouterComponent, parent);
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

    function sampleSeries() {
        return {
            publicId: "series-1", name: "Severance",
            overview: "Work-life balance, severed.", posterUrl: "", backdropUrl: "",
            libraryPublicId: "lib-tv", metadataSource: "tmdb",
            seasons: [
                { publicId: "season-1", number: 1, name: "Season 1", ownedCount: 1, totalCount: 1, watchedCount: 0 },
                { publicId: "season-2", number: 2, name: "Season 2", ownedCount: 1, totalCount: 1, watchedCount: 0 }
            ],
            unseasonedCount: 0,
            extras: [{ placementPublicId: "extra-1", videoPublicId: "extra-video-1",
                       kind: "behind_the_scenes", duration: 90, positionSeconds: 0, disc: null }]
        };
    }

    function sampleEpisode(id, season, title, videoPosition) {
        return {
            publicId: id, name: title, overview: "Overview", stillUrl: "", airDate: "2024-01-01",
            seasonNumber: season, episodeNumber: 1, seriesPublicId: "series-1", seriesName: "Severance",
            seasonPublicId: "season-" + season, defaultVideoPublicId: "video-" + id,
            watched: false, progress: 0.25,
            videos: [{ publicId: "video-" + id, duration: 3000, positionSeconds: videoPosition }]
        };
    }

    function sampleViewing(kind, id, title) {
        return {
            titleKind: kind, titleId: id, videoId: "video-" + id, title: title,
            posterUrl: "", seriesTitle: kind === "episode" ? "Severance" : null,
            seasonNumber: kind === "episode" ? 1 : null, episodeNumber: kind === "episode" ? 1 : null,
            positionSeconds: 300, lastPlayedAt: null, expiresAt: null
        };
    }

    function test_tv_routes_render_shared_browser_with_viewing_library_search_and_navigation() {
        const api = makeApi(testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/tv");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const series = sampleSeries();
        api.responder = function(method, path, body, query) {
            if (path === "/api/tv/series") {
                return respondOk({ data: [series], meta: { current_page: 1, last_page: 2, total: 1 } });
            }
            if (path === "/api/user/continue-watching") {
                return respondOk({ data: { items: [sampleViewing("episode", "episode-1", "Good News")] } });
            }
            if (path === "/api/user/up-next") {
                return respondOk({ data: { items: [sampleViewing("episode", "episode-2", "Troy")] } });
            }
            if (path === "/api/libraries") {
                return respondOk({ data: [{ publicId: "lib-tv", name: "TV Library", type: "tv_show" }] });
            }
            return respondOk({ data: [] });
        };
        const home = createTemporaryObject(tvHomeComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router
        });
        settle(api);
        compare(home.routeName, "tv.home");
        compare(home.browser.series.length, 1);
        compare(home.browser.continueRow.items.length, 1);
        compare(home.browser.upNextRow.items.length, 1);
        compare(home.browser.libraryOptions.length, 2);
        compare(home.browser.totalPages, 2);
        compare(requestsFor(api, "GET", "/api/tv/series")[0].query.limit, 49);
        compare(requestsFor(api, "GET", "/api/user/continue-watching")[0].query.kind, "episode");

        home.browser.continueRow.repeater.itemAt(0).activate();
        compare(controller.playViewingCalls.length, 1);
        compare(controller.playViewingCalls[0].titleId, "episode-1");

        home.browser.searchField.text = "Severance";
        home.browser.applySearch();
        settle(api);
        compare(requestsFor(api, "GET", "/api/tv/series")[1].query.q, "Severance");
        verify(router.navigated[router.navigated.length - 1].indexOf("q=Severance") >= 0);

        home.browser.selectLibrary("lib-tv");
        settle(api);
        compare(requestsFor(api, "GET", "/api/tv/series")[2].query.library, "lib-tv");

        home.browser.setPage(2);
        settle(api);
        compare(requestsFor(api, "GET", "/api/tv/series")[3].query.page, 2);

        home.browser.openSeries(series);
        compare(router.navigated[router.navigated.length - 1], "/tv/series/series-1");

        const shows = createTemporaryObject(tvShowsComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router
        });
        const browse = createTemporaryObject(tvBrowseComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router
        });
        settle(api);
        compare(shows.routeName, "tv.shows");
        compare(browse.routeName, "tv.browse");
        compare(shows.browser.series.length, 1);
        compare(browse.browser.series.length, 1);
    }

    function test_tv_browser_error_and_empty_states() {
        const api = makeApi(testCase.Window.window.contentItem);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        let fail = true;
        api.responder = function(method, path) {
            if (path === "/api/tv/series" && fail) return respondError(503, "TV offline");
            if (path === "/api/tv/series") return respondOk({ data: [], meta: { current_page: 1, last_page: 1 } });
            return respondOk({ data: { items: [] } });
        };
        const page = createTemporaryObject(tvHomeComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller
        });
        settle(api);
        compare(page.browser.errorMessage, "TV offline");
        verify(page.browser.stateView.hasError);
        fail = false;
        page.browser.stateView.retryButton.activate();
        settle(api);
        compare(page.browser.errorMessage, "");
        verify(page.browser.stateView.empty);
    }

    function test_series_detail_seasons_episodes_play_watched_next_extras_and_credits() {
        const api = makeApi(testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/tv/series/series-1");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const series = sampleSeries();
        api.responder = function(method, path, body, query) {
            if (method === "GET" && path === "/api/tv/series/series-1") return respondOk({ data: series });
            if (method === "GET" && path === "/api/tv/series/series-1/episodes") {
                if (query.season === "season-2") {
                    return respondOk({ data: [sampleEpisode("episode-2", 2, "Troy", 600)],
                        meta: { current_page: 1, last_page: 1 } });
                }
                return respondOk({ data: [sampleEpisode("episode-1", 1, "Good News", 30)],
                    meta: { current_page: 1, last_page: 2 } });
            }
            if (method === "GET" && path === "/api/tv/series/series-1/credits") {
                return respondOk({ data: [{ publicId: "credit-1", personPublicId: "person-1",
                    name: "Adam Scott", profileUrl: "", role: { role: "cast", job: "Actor",
                    characterName: "Mark", department: "Acting" } }],
                    meta: { current_page: 1, last_page: 1 } });
            }
            if (method === "GET" && path === "/api/user/up-next") {
                return respondOk({ data: { items: [{
                    titleKind: "episode", titleId: "episode-2", videoId: "video-episode-2",
                    title: "Troy", seriesTitle: "Severance", seasonNumber: 2, episodeNumber: 1,
                    positionSeconds: 0
                }] } });
            }
            if (method === "PUT" && path.indexOf("/api/activity/watched/") === 0) {
                return respondOk({ data: { watched: body.watched === true, titles: 1 } });
            }
            return respondOk({ data: null });
        };
        const page = createTemporaryObject(seriesComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router, params: { publicId: "series-1" }
        });
        settle(api);
        compare(page.routeName, "tv.series");
        compare(page.displayTitle, "Severance");
        compare(page.selectedSeasonId, "season-2", "the season of the next episode");
        compare(page.episodes[0].name, "Troy");
        page.selectSeason("season-1");
        settle(api);
        compare(page.selectedSeasonId, "season-1");
        compare(page.episodes.length, 1);
        compare(page.episodes[0].name, "Good News");
        compare(page.credits.length, 1);
        compare(page.extras.length, 1);
        compare(page.nextEpisode.title, "Troy");
        compare(page.nextEpisodeTitle, "Troy");
        verify(page.nextEpisodeCard.visible);
        compare(controller.openSeriesCalls.length, 0);
        compare(page.seasonTabsControl.count, 2);
        compare(page.episodeRepeater.count, 1);

        const episodeRow = page.episodeRepeater.itemAt(0);
        const still = findChild(episodeRow, "seriesEpisodeStill-0");
        verify(still.visible);
        tryVerify(() => still.width >= 72);
        const episodeTitle = findChild(episodeRow, "seriesEpisodeTitle-0");
        compare(episodeTitle.label.mapToItem(episodeTitle.parent, 0, 0).x, 0, "the title starts at the text column");
        findChild(episodeRow, "seriesEpisodePlay-0").activate();
        compare(controller.playViewingCalls.length, 1);
        compare(controller.playViewingCalls[0].titleKind, "episode");
        compare(controller.playViewingCalls[0].titleId, "episode-1");
        compare(controller.playViewingCalls[0].videoId, "video-episode-1");
        compare(controller.playViewingCalls[0].positionSeconds, 30);
        controller.playViewingCalls = [];

        const seriesHeader = findChild(page, "seriesHeaderArea");
        verify(seriesHeader !== null);
        verify(waitForPolish(testCase.Window.window));
        mouseClick(seriesHeader, 40, 40, Qt.RightButton);
        settle(api);
        tryCompare(page.seriesWatchMenu.menu, "opened", true);
        page.seriesWatchMenu.menu.triggerIndex(0);
        settle(api);
        compare(requestsFor(api, "PUT", "/api/activity/watched/series/series-1").length, 1);

        const seasonTabs = page.seasonTabsControl;
        mouseClick(seasonTabs, 20, 12, Qt.RightButton);
        settle(api);
        const seasonContextMenu = findChild(page, "seasonContextWatchMenu");
        verify(seasonContextMenu !== null);
        compare(seasonContextMenu.menu.opened, true);
        seasonContextMenu.menu.triggerIndex(0);
        settle(api);
        compare(requestsFor(api, "PUT", "/api/activity/watched/season/season-1").length, 1);

        mouseClick(episodeRow, 20, 20, Qt.RightButton);
        tryCompare(episodeRow.menu.menu, "opened", true);
        compare(episodeRow.menu.entries[0].label, "Resume");
        episodeRow.menu.menu.close();
        episodeRow.menu.trigger("watched");
        settle(api);
        compare(requestsFor(api, "PUT", "/api/activity/watched/episode/episode-1")[0].body.watched, true);

        page.nextEpisodePlayButton.forceActiveFocus();
        keyClick(Qt.Key_F10, Qt.ShiftModifier);
        const nextMenu = findChild(page, "seriesNextEpisodeMenu");
        tryCompare(nextMenu.menu, "opened", true);
        nextMenu.menu.close();
        tryCompare(nextMenu.menu, "opened", false);

        page.nextEpisodePlayButton.activate();
        compare(controller.playViewingCalls.length, 1);
        compare(controller.playViewingCalls[0].titleId, "episode-2");
        findChild(page, "seriesNextEpisodeMenu").openDetails();
        compare(router.navigated[router.navigated.length - 1], "/tv/episodes/episode-2");

        findChild(page.extrasRow, "extraPlayButton").activate();
        compare(controller.playViewingCalls.length, 2);
        compare(controller.playViewingCalls[1].titleKind, "extra");
        compare(controller.playViewingCalls[1].titleId, "extra-1");

        page.selectSeason("season-2");
        settle(api);
        compare(page.selectedSeasonId, "season-2");
        compare(page.episodes[0].publicId, "episode-2");
        const episodeRequests = requestsFor(api, "GET", "/api/tv/series/series-1/episodes");
        compare(episodeRequests[episodeRequests.length - 1].query.season, "season-2");
        verify(router.navigated[router.navigated.length - 1].indexOf("season=season-2") >= 0);

        page.openPerson("person-1");
        compare(router.navigated[router.navigated.length - 1], "/people/person-1");
    }

    Component {
        id: toastHostComponent
        QtObject {
            property var messages: []
            function notify(text, kind) { messages = messages.concat([{ text: text, kind: kind }]); }
        }
    }

    /** Opens the series with one episode whose watched state and position `state` holds. */
    function openSeries(state) {
        const window = testCase.Window.window.contentItem;
        const api = makeApi(window);
        api.responder = function(method, path, body) {
            if (path === "/api/tv/series/series-1") return respondOk({ data: state.series || sampleSeries() });
            if (path === "/api/tv/series/series-1/episodes") {
                return respondOk({ data: [Object.assign(sampleEpisode("episode-1", 1, "Good News", state.position),
                                                        { watched: state.watched, progress: state.position / 3000 })],
                                   meta: {} });
            }
            if (method === "PUT") {
                if (state.refused) return respondError(503, "The server is busy.");
                state.watched = body.watched;
                return respondOk({ data: { watched: body.watched } });
            }
            return respondOk({ data: [], meta: {} });
        };
        const page = createTemporaryObject(seriesComponent, window, {
            client: api.client, controller: createTemporaryObject(fakeControllerComponent, window),
            router: makeRouter(window, "/tv/series/series-1"), params: { publicId: "series-1" }
        });
        settle(api);
        waitForRendering(page);
        return page;
    }

    function test_marking_the_season_or_series_updates_the_episode_rows_data() {
        return [{ tag: "season", menu: "seasonWatchMenu" }, { tag: "series", menu: "seriesWatchMenu" }];
    }

    function test_marking_the_season_or_series_updates_the_episode_rows(row) {
        const page = openSeries({ watched: false, position: 0 });
        verify(!page.episodeRepeater.itemAt(0).menu.isWatched);
        page[row.menu].markWatched();
        settle(page.client.server);
        verify(page.episodeRepeater.itemAt(0).menu.isWatched);
    }

    PointerShape { id: pointer }

    /** What the window shows with the pointer over the middle of `item`. */
    function pointerOver(item) {
        mouseMove(item, item.width / 2 - 1, item.height / 2);
        mouseMove(item, item.width / 2, item.height / 2);
        return pointer.over(item);
    }

    function test_the_right_click_areas_leave_the_buttons_their_hand() {
        const page = openSeries({ watched: false, position: 750 });
        waitForRendering(page);
        const row = page.episodeRepeater.itemAt(0);
        for (const name of ["seriesEpisodePlay-0", "seriesEpisodeDetails-0", "seriesEpisodeMenu-0"]) {
            tryVerify(() => pointerOver(findChild(row, name)) === Qt.PointingHandCursor, 1000, name);
        }
        const play = findChild(row, "seriesEpisodePlay-0");
        mouseClick(play, play.width / 2, play.height / 2, Qt.RightButton);
        tryVerify(() => row.menu.menu !== null && row.menu.menu.opened, 1000, "also over a button");
    }

    function test_a_row_shows_how_far_its_episode_was_watched() {
        const page = openSeries({ watched: false, position: 750 });
        const bar = findChild(page.episodeRepeater.itemAt(0), "seriesEpisodeProgress-0");
        verify(bar.visible);
        compare(bar.children[0].width, bar.width / 4);
        page.seasonWatchMenu.markWatched();
        settle(page.client.server);
        verify(!bar.visible);
    }

    function test_a_season_without_available_episodes_cannot_be_marked() {
        const series = sampleSeries();
        series.seasons[1].ownedCount = 0;
        const page = openSeries({ watched: false, position: 0, series: series });
        verify(page.seriesWatchMenu.button.enabled);
        verify(page.seasonWatchMenu.button.enabled);
        page.selectSeason("season-2");
        verify(page.seriesWatchMenu.button.enabled);
        verify(!page.seasonWatchMenu.button.enabled);

        series.seasons[0].ownedCount = 0;
        const empty = openSeries({ watched: false, position: 0, series: series });
        verify(!empty.seriesWatchMenu.button.enabled);
    }

    function test_a_refused_season_change_shows_a_message() {
        const host = createTemporaryObject(toastHostComponent, testCase);
        DesktopToasts.host = host;
        const page = openSeries({ watched: false, position: 0, refused: true });
        page.seasonWatchMenu.markWatched();
        settle(page.client.server);
        compare(host.messages, [{ text: "The server is busy.", kind: "error" }]);
        DesktopToasts.host = null;
    }

    function test_closing_the_player_refreshes_the_episode_rows() {
        const state = { watched: false, position: 0 };
        const page = openSeries(state);
        const play = findChild(page.episodeRepeater.itemAt(0), "seriesEpisodePlay-0");
        compare(play.text, "Play");
        page.controller.playerOpen = true;
        state.position = 600;
        page.controller.playerOpen = false;
        tryVerify(() => findChild(page.episodeRepeater.itemAt(0), "seriesEpisodePlay-0").text === "Resume");
    }

    function test_metadata_provider_is_credited_on_series_and_episodes() {
        const series = openSeries({ watched: false, position: 0 });
        const notice = "This product uses the TMDB API but is not endorsed or certified by TMDB.";
        const seriesCredit = findChild(series, "seriesAttribution");
        verify(seriesCredit.visible);
        compare(seriesCredit.noticeText.text, notice);

        const window = testCase.Window.window.contentItem;
        const api = makeApi(window);
        api.responder = function(method, path) {
            if (path !== "/api/tv/episodes/episode-1") return respondOk({ data: [], meta: {} });
            return respondOk({ data: Object.assign(sampleEpisode("episode-1", 1, "Good News", 0),
                                                   { metadataSource: "tvdb" }) });
        };
        const episode = createTemporaryObject(episodeComponent, window, {
            client: api.client, params: { publicId: "episode-1" }
        });
        settle(api);
        waitForRendering(episode);
        const credit = findChild(episode, "episodeAttribution");
        compare(credit.noticeText.text, "Metadata provided by");
        compare(credit.link.text, "TheTVDB.com");
        compare(credit.link.url, "https://thetvdb.com");
    }

    function test_series_detail_not_found_and_episode_retry() {
        const api = makeApi(testCase.Window.window.contentItem);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        api.responder = function(method, path) {
            if (path === "/api/tv/series/missing") return respondError(404, "Not found");
            return respondOk({ data: null });
        };
        const page = createTemporaryObject(seriesComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, params: { publicId: "missing" }
        });
        settle(api);
        compare(page.notFound, true);
        verify(page.stateView.empty);
        compare(page.emptyText, "This series is unavailable.");

        const episodeApi = makeApi(testCase.Window.window.contentItem);
        let fail = true;
        episodeApi.responder = function(method, path) {
            if (path === "/api/tv/episodes/episode-1" && fail) return respondError(503, "Unavailable");
            return respondOk({ data: sampleEpisode("episode-1", 1, "Good News", 0) });
        };
        const episode = createTemporaryObject(episodeComponent, testCase.Window.window.contentItem, {
            client: episodeApi.client, controller: controller, params: { publicId: "episode-1" }
        });
        settle(episodeApi);
        compare(episode.errorMessage, "Unavailable");
        fail = false;
        episode.stateView.retryButton.activate();
        settle(episodeApi);
        compare(episode.errorMessage, "");
        compare(episode.displayTitle, "Good News");
    }

    function test_episode_detail_play_watched_intro_credits_and_back() {
        const api = makeApi(testCase.Window.window.contentItem);
        const router = makeRouter(testCase.Window.window.contentItem, "/tv/episodes/episode-1");
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const episodeData = sampleEpisode("episode-1", 1, "Good News", 45);
        api.responder = function(method, path, body) {
            if (method === "GET" && path === "/api/tv/episodes/episode-1") return respondOk({ data: episodeData });
            if (method === "GET" && path === "/api/tv/episodes/episode-1/credits") {
                return respondOk({ data: [{ publicId: "credit-1", personPublicId: "person-1",
                    name: "Adam Scott", profileUrl: "", role: { role: "cast", job: "Actor",
                    characterName: "Mark", department: "Acting" } }],
                    meta: { current_page: 1, last_page: 1 } });
            }
            if (method === "GET" && path === "/api/tv/episodes/episode-1/videos/video-episode-1/intro-segments") {
                return respondOk({ data: { segments: [{ episodePublicId: "episode-1", type: "intro", start: 0, end: 30 }] } });
            }
            if (method === "PUT" && path === "/api/activity/watched/episode/episode-1") {
                episodeData.watched = body.watched === true;
                return respondOk({ data: { watched: body.watched === true, titles: 1 } });
            }
            if (path === "/api/downloads/choices") return respondError(503, "Not now.");
            return respondOk({ data: null });
        };
        const page = createTemporaryObject(episodeComponent, testCase.Window.window.contentItem, {
            client: api.client, controller: controller, router: router, params: { publicId: "episode-1" }
        });
        settle(api);
        compare(page.routeName, "tv.episode");
        compare(page.displayTitle, "Good News");
        compare(page.seriesName, "Severance");
        compare(page.playButton.text, "Resume");
        compare(page.episode.positionSeconds, 45);
        compare(page.credits.length, 1);
        compare(page.introSegments.length, 1);
        compare(controller.openSeriesCalls.length, 0);

        page.playEpisode();
        compare(controller.playViewingCalls.length, 1);
        compare(controller.playViewingCalls[0].titleId, "episode-1");
        compare(controller.playViewingCalls[0].videoId, "video-episode-1");
        compare(controller.playViewingCalls[0].positionSeconds, 45);

        page.toggleWatched();
        settle(api);
        compare(page.isWatched, true);
        compare(requestsFor(api, "PUT", "/api/activity/watched/episode/episode-1").length, 1);

        page.openPerson("person-1");
        compare(router.navigated[router.navigated.length - 1], "/people/person-1");
        page.backToSeries();
        compare(router.navigated[router.navigated.length - 1], "/tv/series/series-1");

        const headerArea = findChild(page, "episodeHeaderArea");
        verify(headerArea !== null);
        verify(waitForPolish(testCase.Window.window));
        mouseClick(headerArea, 40, 40, Qt.RightButton);
        settle(api);
        tryCompare(page.menu.menu, "opened", true);
        verify(!page.menu.entries.some(function(entry) { return entry.id === "open"; }));
        page.menu.menu.close();
        page.menu.trigger("unwatched");
        settle(api);
        compare(requestsFor(api, "PUT", "/api/activity/watched/episode/episode-1").length, 2);
        compare(page.isWatched, false);
        compare(page.watchedButton.text, "Mark as watched");

        const button = findChild(page, "episodeDownloadButton");
        verify(!button.visible);
        const service = createTemporaryObject(fakeDownloadsComponent, testCase);
        page.client.downloads = service;
        page.menu.downloads = service;
        verify(button.visible);
        button.activate();
        tryCompare(page.menu.download.dialog, "opened", true);
        compare(page.menu.download.dialog.videoId, "video-episode-1");
        page.menu.download.dialog.close();
    }

    Component {
        id: fakeDownloadsComponent
        QtObject {
            property string deviceId: "device-uuid"
            property double freeBytes: -1
            function deviceCapabilities() { return {}; }
        }
    }
}
