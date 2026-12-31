import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopExtrasRadio"
    when: windowShown
    width: 1280
    height: 900

    Component {
        id: apiComponent
        QtObject {
            property var calls: []
            /** Answers by "METHOD path": rows, a function of the body, or a number for a failure with that status. */
            property var routes: ({})
            function invoke(method, path, input, callback) {
                calls = calls.concat([{ method: method, path: path, input: input }]);
                const route = routes[method + " " + path];
                const answer = typeof route === "function" ? route(input) : route;
                if (answer === undefined || typeof answer === "number") {
                    callback({ ok: false, status: answer || 404, error: "The service is away." });
                    return;
                }
                const rows = path.endsWith("/stations") ? answer.slice(input.offset, input.offset + input.limit) : answer;
                callback({ ok: true, status: 200, data: { data: rows, meta: { total: answer.length } } });
            }
            function get(path, callback) { invoke("GET", path, {}, callback); }
            function getWithQuery(path, query, callback) { invoke("GET", path, query, callback); }
            function post(path, body, callback) { invoke("POST", path, body, callback); }
            function remove(path, body, callback) { invoke("DELETE", path, body, callback); }
            function made(method, path) { return calls.filter(call => call.method === method && call.path === path); }
        }
    }

    Component { id: clientComponent; ScriptedClient {} }

    /** Plays a station at once. */
    Component {
        id: radioComponent
        QtObject {
            property var station: null
            property string state: ""
            property string statusText: ""
            function play(wanted) {
                station = wanted;
                state = "playing";
                statusText = "LIVE";
                return "";
            }
            function stop() {
                station = null;
                state = "";
                statusText = "";
            }
            function toggle(wanted) {
                if (!station || station.publicId !== wanted.publicId) return play(wanted);
                stop();
                return "";
            }
        }
    }
    Component {
        id: toastsComponent
        QtObject {
            property string text: ""
            function notify(text) { this.text = text; }
        }
    }
    Component { id: pageComponent; MusicRadioPage {} }

    function station(id, name, country) {
        return {
            publicId: id, name: name, country: country, language: "Danish", genres: ["Pop"], logo: null,
            streams: [{ url: "https://stream.baander.app/" + id, format: "mp3", bitrate: 128, reliability: 1 }]
        };
    }

    readonly property var everyStation: [station("st-1", "Radio One", "DK"), station("st-2", "Radio Two", "SE"), station("st-3", "Radio Three", "DK")]

    function createPage(routes) {
        const state = {
            subscriptions: [{ publicId: "sub-1", sourceId: "src-1", countryCode: "DK", lastSyncedAt: "2026-12-24T12:00:00+00:00" }],
            starred: [{ stationId: "st-1" }, { stationId: "gone" }]
        };
        const api = createTemporaryObject(apiComponent, testCase);
        api.routes = Object.assign({
            "GET /api/radio/countries": [{ code: "SE", name: "Sweden", station_count: 9 }, { code: "DK", name: "Denmark", station_count: 5 }],
            "GET /api/radio/subscriptions": () => state.subscriptions,
            "POST /api/radio/subscriptions": body => {
                state.subscriptions = state.subscriptions.concat([{ publicId: "sub-2", sourceId: "src-2", countryCode: body.countryCode }]);
                return [];
            },
            "DELETE /api/radio/subscriptions/DK": () => { state.subscriptions = []; return []; },
            "POST /api/radio/subscriptions/DK/refresh": [],
            "GET /api/radio/starred": () => state.starred,
            "POST /api/radio/starred": body => { state.starred = state.starred.concat([{ stationId: body.stationId }]); return []; },
            "DELETE /api/radio/starred/st-1": () => { state.starred = state.starred.filter(star => star.stationId !== "st-1"); return []; },
            "GET /api/radio/stations": query => query.publicIds
                ? everyStation.filter(row => query.publicIds.split(",").indexOf(row.publicId) >= 0)
                : everyStation.filter(row => (!query.country || row.country === query.country)
                    && (!query.q || row.name.indexOf(query.q) >= 0))
        }, routes || {});
        DesktopRadio.host = createTemporaryObject(radioComponent, testCase);
        const toasts = createTemporaryObject(toastsComponent, testCase);
        DesktopToasts.host = toasts;
        const client = createTemporaryObject(clientComponent, testCase, { server: api });
        tryCompare(client, "current", true);
        const page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem, { client: client });
        tryCompare(page.countriesRead, "loading", false);
        tryVerify(() => page.countriesRepeater.count > 0 || page.visibleCountries.length === 0);
        return { api: api, client: client, page: page, toasts: toasts, state: state };
    }

    function cleanup() {
        DesktopRadio.host = null;
        DesktopToasts.host = null;
    }

    function test_subscribed_countries_come_first_and_the_filter_narrows_them() {
        const f = createPage();
        compare(f.page.visibleCountries.map(country => country.code), ["DK", "SE"]);
        compare(f.page.countriesRepeater.count, 2);
        f.page.countryFilter = "swe";
        compare(f.page.visibleCountries.map(country => country.code), ["SE"]);
        f.page.countryFilter = "nowhere";
        verify(f.page.countriesEmptyState.visible);
        compare(f.page.countriesEmptyState.title, "No countries match your filter.");
    }

    function test_a_long_list_keeps_the_button_in_use_and_reaches_its_ends_with_the_keyboard() {
        const letters = "ABCDEFGHIJKLMNOPQRSTUVWXYZ";
        const codes = Array.from({ length: 240 }, (_, i) => letters[Math.floor(i / 26)] + letters[i % 26]);
        const f = createPage({ "GET /api/radio/countries": codes.map(code => ({ code: code, name: "Country " + code, station_count: 1 })) });
        const repeater = f.page.countriesRepeater;
        const button = code => findChild(f.page, "radioCountrySubscribe-" + code);
        verify(repeater.count < 120, repeater.count + " cards");
        const shown = f.page.visibleCountries;
        const first = shown[0].code;
        const last = shown[shown.length - 1].code;
        const scroll = repeater.parent.view;
        const filter = findChild(f.page, "radioCountryFilter");
        waitForRendering(f.page);
        scroll.contentY = Math.round(scroll.contentHeight / 2);
        waitForRendering(f.page);
        filter.forceActiveFocus();
        keyClick(Qt.Key_Tab);
        const entered = testCase.Window.activeFocusItem;
        verify(entered.objectName.startsWith("radioCountrySubscribe-"), entered.objectName);
        compare(scroll.contentY, Math.round(scroll.contentHeight / 2), "Tab goes to a country in sight");
        keyClick(Qt.Key_Down);
        const next = testCase.Window.activeFocusItem;
        verify(next !== entered);
        const place = scroll.contentY;
        filter.forceActiveFocus();
        keyClick(Qt.Key_Tab);
        compare(testCase.Window.activeFocusItem, next, "Tab comes back to the country that had the focus");
        compare(scroll.contentY, place);

        scroll.contentY = 0;
        waitForRendering(f.page);
        button(first).forceActiveFocus();
        keyClick(Qt.Key_End);
        tryVerify(() => button(last) !== null && button(last).activeFocus);
        verify(repeater.count < 120, repeater.count + " cards");
        keyClick(Qt.Key_Home);
        tryVerify(() => button(first) !== null && button(first).activeFocus);
    }

    function test_subscribe_unsubscribe_and_update_the_stations() {
        const f = createPage();
        findChild(f.page, "radioCountrySubscribe-SE").activate();
        tryVerify(() => f.page.subscribedCodes.length === 2);
        compare(f.api.made("POST", "/api/radio/subscriptions")[0].input, { countryCode: "SE" });
        compare(f.page.subscribedCodes, ["DK", "SE"]);
        tryVerify(() => findChild(f.page, "radioCountrySubscribed-SE").visible, 1000, "a check marks it");
        tryCompare(f.page, "subscribing", false);

        findChild(f.page, "radioCountryRefresh-DK").activate();
        tryCompare(f.toasts, "text", "The stations of Denmark are being updated.");
        compare(f.api.made("POST", "/api/radio/subscriptions/DK/refresh").length, 1);

        findChild(f.page, "radioCountrySubscribe-DK").activate();
        tryVerify(() => f.page.subscribedCodes.length === 0);
        compare(f.api.made("DELETE", "/api/radio/subscriptions/DK")[0].input, { sourceId: "src-1" });
        compare(f.page.subscribedCodes, []);
        tryVerify(() => !findChild(f.page, "radioCountrySubscribed-DK").visible);
    }

    function test_a_refused_subscription_says_so() {
        const f = createPage({ "POST /api/radio/subscriptions": 500 });
        findChild(f.page, "radioCountrySubscribe-SE").activate();
        tryVerify(() => f.toasts.text.indexOf("The service is away.") >= 0, 5000, f.toasts.text);
        compare(f.page.subscribing, false);
        compare(f.page.subscribedCodes, ["DK"]);
    }

    function test_failed_subscriptions_are_shown_and_read_again() {
        const f = createPage({ "GET /api/radio/subscriptions": 500 });
        verify(f.page.subscriptionsNotice.visible);
        // The countries stay in place, but which of them are subscribed is unknown.
        compare(f.page.countriesRepeater.count, 2);
        verify(!findChild(f.page, "radioCountrySubscribe-DK").enabled);

        f.api.routes = Object.assign({}, f.api.routes, { "GET /api/radio/subscriptions": f.state.subscriptions });
        findChild(f.page, "radioSubscriptionsRetry").activate();
        tryVerify(() => !f.page.subscriptionsNotice.visible && !f.page.countriesRead.loading);
        compare(f.page.subscribedCodes, ["DK"]);
        verify(findChild(f.page, "radioCountrySubscribe-DK").enabled);
    }

    function test_failed_countries_offer_a_retry() {
        const f = createPage({ "GET /api/radio/countries": 500 });
        verify(f.page.countriesErrorState.visible);
        compare(f.page.countriesErrorState.message, "The service is away.");
        f.api.routes = Object.assign({}, f.api.routes, { "GET /api/radio/countries": [] });
        f.page.countriesErrorState.retryRequested();
        tryVerify(() => f.page.countriesEmptyState.visible);
        compare(f.page.countriesEmptyState.title, "No countries available.");
    }

    function test_stations_are_searched_and_picked_by_country() {
        const f = createPage();
        compare(f.api.made("GET", "/api/radio/stations").length, 0);
        f.page.selectTab("stations");
        tryCompare(f.page.stationsList, "count", 3);
        findChild(f.page, "radioStationCountry-DK").activate();
        tryCompare(f.page.stationsList, "count", 2);
        findChild(f.page, "radioStationSearch").text = "Three";
        tryCompare(f.page.stationsList, "count", 1);
        const queries = f.api.made("GET", "/api/radio/stations").map(call => call.input);
        compare(queries[queries.length - 1], { limit: 200, offset: 0, country: "DK", q: "Three" });
        findChild(f.page, "radioStationSearch").text = "Four";
        tryVerify(() => f.page.stationsEmptyState.visible);
        compare(f.page.stationsEmptyState.title, "No stations found.");
    }

    function test_a_country_without_stations_says_when_the_server_has_not_fetched_them() {
        const f = createPage({
            "GET /api/radio/subscriptions": [{ publicId: "sub-1", sourceId: "src-1", countryCode: "DK", lastSyncedAt: null }],
            "GET /api/radio/stations": []
        });
        f.page.selectTab("stations");
        tryVerify(() => f.page.stationsEmptyState.visible);
        compare(f.page.stationsEmptyState.title, "No stations found.");
        findChild(f.page, "radioStationCountry-DK").activate();
        tryCompare(f.page.stationsEmptyState, "title", "The server has not fetched this country's stations yet.");
    }

    function test_the_stations_of_a_large_country_are_read_as_the_list_scrolls() {
        const many = Array.from({ length: 250 }, (_, index) => station("st-" + index, "Radio " + index, "DK"));
        const f = createPage({ "GET /api/radio/stations": many });
        f.page.selectTab("stations");
        tryCompare(f.page.stationsList, "count", 200);
        f.page.stationsList.positionViewAtEnd();
        tryCompare(f.page.stationsList, "count", 250);
        verify(f.page.stationsList.contentY > 0);
        verify(f.page.stations.complete);
    }

    function test_star_and_unstar_a_station() {
        const f = createPage();
        f.page.selectTab("starred");
        tryCompare(f.page.starredList, "count", 1);
        compare(f.api.made("GET", "/api/radio/stations")[0].input.publicIds, "st-1,gone");

        f.page.selectTab("stations");
        tryCompare(f.page.stationsList, "count", 3);
        tryVerify(() => f.page.stationsList.itemAtIndex(1) !== null);
        const second = f.page.stationsList.itemAtIndex(1);
        compare(second.starButton.text, "Star station");
        compare(second.starButton.checked, false);
        compare(second.starButton.tooltip, "Star station");
        second.starButton.activate();
        tryCompare(second.starButton, "checked", true);
        compare(second.starButton.tooltip, "Unstar station");
        compare(second.starButton.text, "Star station");
        compare(f.api.made("POST", "/api/radio/starred")[0].input, { stationId: "st-2" });
        f.page.selectTab("starred");
        tryCompare(f.page.starredList, "count", 2);
        tryVerify(() => f.page.starredList.itemAtIndex(0) !== null);

        f.page.starredList.itemAtIndex(0).starButton.activate();
        tryCompare(f.page.starredList, "count", 1);
        compare(f.api.made("DELETE", "/api/radio/starred/st-1").length, 1);
    }

    function test_no_starred_stations() {
        const f = createPage({ "GET /api/radio/starred": [] });
        f.page.selectTab("starred");
        tryVerify(() => f.page.starredEmptyState.visible);
        compare(f.page.starredEmptyState.title, "No starred stations yet.");
    }

    function test_a_row_plays_and_stops_its_station() {
        const f = createPage();
        f.page.selectTab("stations");
        tryCompare(f.page.stationsList, "count", 3);
        tryVerify(() => f.page.stationsList.itemAtIndex(1) !== null);
        const first = f.page.stationsList.itemAtIndex(0);
        const second = f.page.stationsList.itemAtIndex(1);
        compare(first.playButton.text, "Play");
        first.playButton.activate();
        compare(DesktopRadio.stationId, "st-1");
        compare(first.playButton.text, "Stop");
        compare(findChild(first, "radioStationStatus").text, "LIVE");
        verify(!second.active);
        second.playButton.activate();
        verify(!first.active);
        second.playButton.activate();
        compare(DesktopRadio.station, null);
        compare(second.playButton.text, "Play");
    }

    function test_a_change_on_the_server_keeps_the_rows() {
        const f = createPage();
        f.page.selectTab("stations");
        tryCompare(f.page.stationsList, "count", 3);
        tryVerify(() => f.page.stationsList.itemAtIndex(2) !== null);
        const first = f.page.stationsList.itemAtIndex(0);
        f.state.starred = [{ stationId: "st-3" }];
        f.client.change(["radio"]);
        tryVerify(() => f.page.stationsList.itemAtIndex(2).starred);
        verify(!first.starred);
        verify(f.page.stationsList.itemAtIndex(0) === first);
    }
}
