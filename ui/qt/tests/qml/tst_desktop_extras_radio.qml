import QtQuick
import QtTest
import Baander.Desktop.Screens

TestCase {
    id: testCase
    name: "DesktopExtrasRadio"
    when: windowShown
    width: 1280
    height: 900

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function response(ok, status, data) {
        const map = { ok: ok, status: status, data: data, error: ok ? "" : "Request failed" };
        if (!ok) {
            map.error = "Request failed";
            map.errorCode = "ERR";
            map.errorReason = "";
            map.retryAfterSeconds = 0;
            map.networkError = 0;
        }
        return map;
    }

    function errorResponse(status, message, reason) {
        return {
            ok: false, status: status, data: null, error: message,
            errorCode: "ERR", errorReason: reason || "", retryAfterSeconds: 0, networkError: 0
        };
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var calls: []
            property var handler: null
            function dispatch(method, path, body, query, callback) {
                const record = { method: method, path: path, body: body || {}, query: query || {} };
                calls = calls.concat([record]);
                let answer = { ok: false, status: 404, data: null, error: "No handler", errorCode: "ERR", errorReason: "", retryAfterSeconds: 0, networkError: 0 };
                if (handler) answer = handler(method, path, body || {}, query || {}) || answer;
                if (callback && typeof callback === "function") callback(answer);
            }
            function get(path, callback) { dispatch("GET", path, {}, {}, callback); }
            function getWithQuery(path, query, callback) { dispatch("GET", path, {}, query || {}, callback); }
            function post(path, body, callback) { dispatch("POST", path, body || {}, {}, callback); }
            function patch(path, body, callback) { dispatch("PATCH", path, body || {}, {}, callback); }
            function remove(path, body, callback) { dispatch("DELETE", path, body || {}, {}, callback); }
            function del(path, body, callback) { dispatch("DELETE", path, body || {}, {}, callback); }
        }
    }

    Component {
        id: fakeControllerComponent
        QtObject {
            property QtObject musicEngine: QtObject {
                property var playCalls: []
                property int stopCalls: 0
                property bool playResult: true
                property string state: "idle"
                property string errorMessage: ""
                property string lastPlayedUrl: ""
                function playRadioStream(url, title, stationId, artworkUrl) {
                    playCalls = playCalls.concat([{ url: url, title: title, stationId: stationId, artworkUrl: artworkUrl }]);
                    lastPlayedUrl = url;
                    if (playResult) {
                        state = "playing";
                        errorMessage = "";
                    } else {
                        errorMessage = "The stream is unavailable.";
                    }
                    return playResult;
                }
                function stopRadioStream() {
                    stopCalls += 1;
                    state = "idle";
                }
                function stop() { stopCalls += 1; state = "idle"; }
            }
        }
    }

    Component {
        id: fakeAuthComponent
        QtObject {
            property bool authenticated: true
            property string publicId: "user-1"
            property bool guest: false
        }
    }

    Component {
        id: fakeRouterComponent
        QtObject {
            property string path: "/music/radio"
            property var navigations: []
            function navigate(path) { navigations = navigations.concat([path]); this.path = path; }
            function replace(path) { navigations = navigations.concat([path]); this.path = path; }
        }
    }

    Component {
        id: radioPageComponent
        MusicRadioPage {}
    }

    readonly property string logo: "data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7"

    function station(id, name, country, streams) {
        return {
            publicId: id, sourceId: "src-1", externalId: "ext-" + id, name: name,
            country: country, language: "Danish", genres: ["Pop"], tags: [],
            streams: streams || [{ url: "https://stream.example/" + id, format: "mp3", bitrate: 128, reliability: 1.0 }],
            logo: testCase.logo, website: null, lastCheckedAt: null, createdAt: "2026-01-01T00:00:00Z",
            updatedAt: "2026-01-01T00:00:00Z"
        };
    }

    function makePage(api, controller, router) {
        return create(radioPageComponent, {
            api: api,
            controller: controller,
            auth: create(fakeAuthComponent),
            router: router || create(fakeRouterComponent)
        });
    }

    function test_countries_subscriptions_filter_and_refresh() {
        const api = create(fakeApiComponent);
        const controller = create(fakeControllerComponent);
        let subscriptions = [
            { publicId: "sub-1", userId: "user-1", sourceId: "src-1", countryCode: "DK", lastSyncedAt: null, createdAt: "2026-01-01T00:00:00Z" }
        ];
        let refreshCalls = 0;
        const countries = [
            { code: "DK", name: "Denmark", station_count: 5 },
            { code: "SE", name: "Sweden", station_count: 3 }
        ];
        api.handler = function(method, path, body, query) {
            if (method === "GET" && path === "/api/radio/countries") return response(true, 200, { data: countries });
            if (method === "GET" && path === "/api/radio/subscriptions") return response(true, 200, { data: subscriptions });
            if (method === "GET" && path === "/api/radio/starred") return response(true, 200, { data: [] });
            if (method === "POST" && path === "/api/radio/subscriptions") {
                const created = { publicId: "sub-2", userId: "user-1", sourceId: "src-2", countryCode: body.countryCode, lastSyncedAt: null, createdAt: "2026-01-01T00:00:00Z" };
                subscriptions = subscriptions.concat([created]);
                return response(true, 201, { data: created });
            }
            if (method === "DELETE" && path === "/api/radio/subscriptions/DK") {
                subscriptions = subscriptions.filter(function(sub) { return sub.countryCode !== "DK"; });
                return response(true, 204, null);
            }
            if (method === "POST" && path === "/api/radio/subscriptions/SE/refresh") {
                refreshCalls += 1;
                return response(true, 200, { data: { synced: "queued" } });
            }
            return errorResponse(404, "Unexpected " + method + " " + path);
        };
        const page = makePage(api, controller);
        verify(page !== null);
        wait(0);
        compare(page.routeName, "music.radio");
        compare(page.countriesState, "ready");
        compare(page.countries.length, 2);
        compare(page.subscriptionsState, "ready");
        compare(page.isSubscribed("DK"), true);
        compare(page.visibleCountries[0].code, "DK");
        compare(page.countriesRepeater.count, 2);

        page.countryFilter = "swe";
        wait(0);
        compare(page.visibleCountries.length, 1);
        compare(page.visibleCountries[0].code, "SE");
        page.countryFilter = "";
        wait(0);

        page.toggleCountrySubscription("DK");
        wait(0);
        const deleteCall = api.calls.filter(function(c) { return c.method === "DELETE"; })[0];
        verify(deleteCall !== undefined);
        compare(deleteCall.path, "/api/radio/subscriptions/DK");
        compare(deleteCall.body.sourceId, "src-1");
        compare(page.isSubscribed("DK"), false);
        verify(page.notice.indexOf("Unsubscribed") >= 0);

        page.toggleCountrySubscription("SE");
        wait(0);
        const postSub = api.calls.filter(function(c) { return c.method === "POST" && c.path === "/api/radio/subscriptions"; })[0];
        verify(postSub !== undefined);
        compare(postSub.body.countryCode, "SE");
        compare(page.isSubscribed("SE"), true);

        page.refreshCountry("SE");
        wait(0);
        compare(refreshCalls, 1);
        const refreshCall = api.calls.filter(function(c) { return c.path === "/api/radio/subscriptions/SE/refresh"; })[0];
        verify(refreshCall !== undefined);
        compare(refreshCall.method, "POST");
        verify(page.notice.indexOf("queued") >= 0);
    }

    function test_countries_error_and_empty_states() {
        const api = create(fakeApiComponent);
        const controller = create(fakeControllerComponent);
        api.handler = function(method, path) {
            if (path === "/api/radio/countries") return errorResponse(500, "Radio service unavailable");
            if (path === "/api/radio/subscriptions") return response(true, 200, { data: [] });
            if (path === "/api/radio/starred") return response(true, 200, { data: [] });
            return errorResponse(404, "unexpected");
        };
        const page = makePage(api, controller);
        wait(0);
        compare(page.countriesState, "error");
        compare(page.countriesError, "Radio service unavailable");
        compare(page.state, "error");
        verify(page.countriesErrorState.visible);

        api.handler = function(method, path) {
            if (path === "/api/radio/countries") return response(true, 200, { data: [] });
            if (path === "/api/radio/subscriptions") return response(true, 200, { data: [] });
            if (path === "/api/radio/starred") return response(true, 200, { data: [] });
            return errorResponse(404, "unexpected");
        };
        page.loadCountries();
        wait(0);
        compare(page.countriesState, "ready");
        compare(page.countries.length, 0);
        verify(page.countriesEmptyState.visible);
    }

    function test_stations_search_star_play_stop_and_starred_tab() {
        const api = create(fakeApiComponent);
        const controller = create(fakeControllerComponent);
        const stationOne = station("st-1", "Radio One", "DK", [
            { url: "https://stream.example/one-low", format: "mp3", bitrate: 64, reliability: 0.4 },
            { url: "https://stream.example/one-high", format: "aac", bitrate: 192, reliability: 0.9 }
        ]);
        const stationTwo = station("st-2", "Radio Two", "SE");
        const stationThree = station("st-3", "No Streams", "DK", []);
        let starred = [{ userId: "user-1", stationId: "st-1", starredAt: "2026-01-01T00:00:00Z" }];
        const allStations = [stationOne, stationTwo, stationThree];
        api.handler = function(method, path, body, query) {
            if (method === "GET" && path === "/api/radio/countries") return response(true, 200, { data: [{ code: "DK", name: "Denmark", station_count: 3 }] });
            if (method === "GET" && path === "/api/radio/subscriptions") return response(true, 200, { data: [{ publicId: "sub-1", countryCode: "DK", sourceId: "src-1" }] });
            if (method === "GET" && path === "/api/radio/starred") return response(true, 200, { data: starred });
            if (method === "GET" && path === "/api/radio/stations") {
                if (query.publicIds) {
                    const wanted = String(query.publicIds).split(",");
                    return response(true, 200, { data: allStations.filter(function(item) { return wanted.indexOf(item.publicId) >= 0; }), meta: { total: wanted.length, limit: query.limit, offset: 0 } });
                }
                let rows = allStations.slice();
                if (query.country) rows = rows.filter(function(item) { return item.country === query.country; });
                if (query.q) {
                    const needle = String(query.q).toLowerCase();
                    rows = rows.filter(function(item) { return item.name.toLowerCase().indexOf(needle) >= 0; });
                }
                return response(true, 200, { data: rows, meta: { total: rows.length, limit: query.limit, offset: query.offset || 0 } });
            }
            if (method === "POST" && path === "/api/radio/starred") {
                starred = starred.concat([{ userId: "user-1", stationId: body.stationId, starredAt: "2026-01-02T00:00:00Z" }]);
                return response(true, 201, { data: starred[starred.length - 1] });
            }
            if (method === "DELETE" && path === "/api/radio/starred/st-2") {
                starred = starred.filter(function(item) { return item.stationId !== "st-2"; });
                return response(true, 204, null);
            }
            if (method === "POST" && path === "/api/radio/session/start") return response(true, 200, { data: { stationId: body.stationId, streamUrl: body.streamUrl } });
            if (method === "POST" && path === "/api/radio/session/stop") return response(true, 200, { data: null });
            return errorResponse(404, "Unexpected " + method + " " + path);
        };
        const page = makePage(api, controller);
        wait(0);
        compare(page.countriesState, "ready");
        compare(page.starredState, "ready");

        page.selectTab("stations");
        wait(0);
        compare(page.stationsState, "ready");
        compare(page.stationRepeater.count, 3);
        compare(page.stations[0].publicId, "st-1");

        page.stationQuery = "Two";
        wait(0);
        page.loadStations();
        wait(0);
        compare(page.stations.length, 1);
        compare(page.stations[0].publicId, "st-2");
        const searchCall = api.calls.filter(function(c) { return c.path === "/api/radio/stations" && c.query.q === "Two"; })[0];
        verify(searchCall !== undefined);
        compare(page.stationsState, "ready");

        page.stationQuery = "";
        page.stationCountry = "DK";
        page.loadStations();
        wait(0);
        compare(page.stations.length, 2);
        verify(api.calls.some(function(c) { return c.path === "/api/radio/stations" && c.query.country === "DK"; }));
        page.stationsState = "idle";
        page.stationCountry = "";
        page.selectTab("stations");
        page.loadStations();
        wait(0);
        compare(page.stations.length, 3);

        compare(page.isStarred("st-1"), true);
        page.toggleStar("st-2");
        wait(0);
        compare(page.isStarred("st-2"), true);
        const starCall = api.calls.filter(function(c) { return c.method === "POST" && c.path === "/api/radio/starred"; })[0];
        verify(starCall !== undefined);
        compare(starCall.body.stationId, "st-2");
        page.toggleStar("st-2");
        wait(0);
        verify(api.calls.some(function(c) { return c.method === "DELETE" && c.path === "/api/radio/starred/st-2"; }));
        compare(page.isStarred("st-2"), false);

        page.selectTab("starred");
        wait(0);
        compare(page.starredStationsState, "ready");
        compare(page.starredStations.length, 1);
        compare(page.starredStations[0].publicId, "st-1");
        verify(api.calls.some(function(c) { return c.path === "/api/radio/stations" && c.query.publicIds === "st-1"; }));
        compare(page.starredRepeater.count, 1);

        page.togglePlayStation(stationOne);
        wait(0);
        const engine = controller.musicEngine;
        compare(engine.playCalls.length, 1);
        compare(engine.playCalls[0].url, "https://stream.example/one-high");
        compare(engine.playCalls[0].title, "Radio One");
        compare(engine.playCalls[0].stationId, "st-1");
        compare(engine.playCalls[0].artworkUrl, testCase.logo);
        compare(page.playing, true);
        compare(page.activeStation.publicId, "st-1");
        verify(page.activeStationCard.visible);
        const startSession = api.calls.filter(function(c) { return c.path === "/api/radio/session/start"; })[0];
        verify(startSession !== undefined);
        compare(startSession.body.stationId, "st-1");
        compare(startSession.body.streamUrl, "https://stream.example/one-high");

        page.togglePlayStation(stationOne);
        wait(0);
        compare(engine.stopCalls, 1);
        compare(page.playing, false);
        compare(page.activeStation, null);
        verify(api.calls.some(function(c) { return c.path === "/api/radio/session/stop"; }));

        page.playStation(stationThree);
        wait(0);
        verify(page.actionError.indexOf("no streams") >= 0);
        compare(page.allStreamsFailed, true);
        compare(engine.playCalls.length, 1);

        engine.playResult = false;
        page.playStation(stationTwo);
        wait(0);
        verify(page.actionError.length > 0);
        compare(page.playing, false);
        compare(page.allStreamsFailed, true);
        compare(page.streamError, "The stream is unavailable.");
    }
}
