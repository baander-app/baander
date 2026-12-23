import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

/** The lyrics dialog of a library song: reading, the LRCLIB actions of an administrator and timestamps. */
TestCase {
    id: testCase
    name: "DesktopLyricsDialog"
    when: windowShown
    width: 1200
    height: 800

    Component {
        id: apiComponent
        QtObject {
            id: api
            property var routes: ({})
            property var requests: []
            property var holding: []
            property var held: []

            function send(method, path, body, query, callback) {
                const key = method + " " + path;
                api.requests = api.requests.concat([{ key: key, body: body, query: query }]);
                const route = api.routes[key];
                const response = typeof route === "function" ? route(body, query)
                    : (route || testCase.failure(404, "No route for " + key));
                if (api.holding.indexOf(key) >= 0) api.held = api.held.concat([() => callback(response)]);
                else callback(response);
            }
            function sent(key) { return api.requests.filter(request => request.key === key); }
            function get(path, callback) { api.send("GET", path, null, {}, callback); }
            function getWithQuery(path, query, callback) { api.send("GET", path, null, query, callback); }
            function post(path, body, callback) { api.send("POST", path, body, {}, callback); }
        }
    }

    Component { id: clientComponent; ScriptedClient {} }
    Component { id: authComponent; QtObject { property bool isAdmin: true } }
    Component {
        id: controllerComponent
        QtObject {
            property var lyricsModel: QtObject {
                property string songId: "song-1"
                property int reloads: 0
                function reload() { reloads += 1; }
            }
        }
    }
    Component {
        id: toastHostComponent
        QtObject {
            property var shown: []
            function notify(text, kind) { shown = shown.concat([[kind, text]]); }
        }
    }
    // The menu that owns the dialog fills one row of a page.
    Component {
        id: rowComponent
        Item {
            id: row
            property var client: null
            property var api: null
            property var auth: null
            property var controller: null
            property alias lyrics: menu.lyricsDialog
            property alias playlists: menu.addDialog
            x: 700
            y: 500
            width: 300
            height: 40
            DesktopItemContextMenu { id: menu; client: row.client; api: row.api; auth: row.auth; controller: row.controller }
        }
    }

    readonly property string read: "GET /api/songs/song-1/lyrics"
    readonly property string fetch: "POST /api/songs/song-1/lyrics/fetch"
    readonly property string search: "GET /api/lyrics/search"
    readonly property string apply: "POST /api/lyrics/search/42/apply"

    function ok(data) { return { ok: true, status: 200, data: { data: data }, error: "", errorCode: "", errorReason: "" }; }
    function failure(status, error, reason) {
        return { ok: false, status: status, data: null, error: error, errorCode: "", errorReason: reason || "" };
    }

    function result() {
        return { id: 42, trackName: "Dancing Queen", artistName: "ABBA", albumName: "Arrival", duration: 230.4,
                 instrumental: false, plainLyrics: "You can dance\nYou can jive" };
    }

    function openDialog(routes, isAdmin) {
        const parent = testCase.Window.window.contentItem;
        const f = {
            stored: null,
            api: createTemporaryObject(apiComponent, testCase),
            controller: createTemporaryObject(controllerComponent, testCase),
            toasts: createTemporaryObject(toastHostComponent, testCase)
        };
        f.api.routes = Object.assign({
            [read]: () => f.stored ? ok(f.stored) : failure(404, "No lyrics"),
            [search]: ok([result()]),
            [apply]: () => ok(f.stored = { plainLyrics: "You can dance", syncedLyrics: "[00:12.30]You can dance", source: "lrclib", isInstrumental: false })
        }, routes || {});
        DesktopToasts.host = f.toasts;
        const row = createTemporaryObject(rowComponent, parent, {
            client: createTemporaryObject(clientComponent, testCase, { server: f.api }), api: f.api, controller: f.controller, auth: createTemporaryObject(authComponent, testCase, { isAdmin: isAdmin !== false })
        });
        f.row = row;
        f.dialog = row.lyrics;
        f.dialog.openFor({ publicId: "song-1", title: "Dancing Queen", artistName: "ABBA" });
        tryCompare(f.dialog, "opened", true);
        tryVerify(() => f.dialog.state !== "loading");
        f.item = name => findChild(f.dialog.contentItem, name);
        return f;
    }

    /** Presses “Auto” and waits for what the search finds. */
    function searchAutomatically(f) {
        f.item("musicLyricsAuto").activate();
        tryVerify(() => f.item("musicLyricsResult-0") !== null);
    }

    /** Waits for that many toasts. */
    function toasted(f, count) {
        tryVerify(() => f.toasts.shown.length === count);
        return f.toasts.shown;
    }

    function openSearch(routes) {
        const f = openDialog(routes);
        f.item("musicLyricsTabs").select("search");
        return f;
    }

    function cleanup() { DesktopToasts.host = null; }

    function test_the_dialogs_of_a_row_menu_open_in_the_middle_of_the_window() {
        const f = openDialog();
        const centre = f.dialog.contentItem.mapToItem(null, f.dialog.contentItem.width / 2, 0).x;
        fuzzyCompare(centre, testCase.Window.window.width / 2, 2);
        f.dialog.close();
        f.row.playlists.openFor("song-1", "Dancing Queen");
        tryCompare(f.row.playlists, "opened", true);
        const other = f.row.playlists.contentItem;
        fuzzyCompare(other.mapToItem(null, other.width / 2, 0).x, testCase.Window.window.width / 2, 2);
        f.row.playlists.close();
    }

    function test_an_applied_result_replaces_the_open_lyrics() {
        const f = openDialog();
        compare(f.dialog.state, "empty");
        f.item("musicLyricsTabs").select("search");
        const pane = f.item("musicLyricsSearch");
        verify(pane.visible);
        compare(f.item("musicLyricsSearchHint").text, "Press “Auto” to search for “Dancing Queen ABBA”.");
        searchAutomatically(f);
        compare(f.api.sent(search)[0].query, { q: "Dancing Queen ABBA" });
        const row = f.item("musicLyricsResult-0");
        compare(row.title, "Dancing Queen");
        compare(row.subtitle, "ABBA · Arrival · 3:50");
        compare(row.detail, "You can dance You can jive");

        row.activate();
        compare(toasted(f, 1), [["success", "Lyrics applied"]]);
        compare(f.api.sent(apply).map(request => request.body), [{ songPublicId: "song-1" }]);
        verify(!pane.visible);
        tryCompare(f.dialog, "state", "ready");
        compare(f.dialog.lines[0].content, "You can dance");
        // The song is the playing one, whose lyrics the panel and the full-screen view show.
        compare(f.controller.lyricsModel.reloads, 1);
    }

    function test_the_playing_song_keeps_its_lyrics_when_another_song_changes() {
        const f = openSearch();
        f.controller.lyricsModel.songId = "song-2";
        searchAutomatically(f);
        f.item("musicLyricsResult-0").activate();
        toasted(f, 1);
        compare(f.controller.lyricsModel.reloads, 0);
    }

    function test_a_search_needs_two_characters_and_can_be_repeated() {
        const f = openSearch({ [search]: ok([]) });
        const field = f.item("musicLyricsQuery");
        const button = f.item("musicLyricsSearchButton");
        field.text = " a ";
        verify(!button.enabled);
        field.text = " Waterloo ";
        button.activate();
        button.activate();
        tryCompare(f.item("musicLyricsSearchHint"), "text", "No results found for “Waterloo”.");
        compare(f.api.sent(search).map(request => request.query.q), ["Waterloo", "Waterloo"]);
    }

    function test_an_earlier_search_that_answers_late_is_dropped() {
        const f = openSearch({ [search]: (body, query) => ok([Object.assign(result(), { trackName: query.q })]) });
        f.api.holding = [search];
        const field = f.item("musicLyricsQuery");
        field.text = "First";
        f.item("musicLyricsSearchButton").activate();
        field.text = "Second";
        f.item("musicLyricsSearchButton").activate();
        tryVerify(() => f.api.held.length === 2);
        f.api.held[1]();
        f.api.held[0]();
        tryVerify(() => f.item("musicLyricsResult-0") !== null);
        wait(50);
        compare(f.item("musicLyricsResult-0").title, "Second");
    }

    function test_refusals_name_their_reason_data() {
        return [
            { tag: "has lyrics", status: 409, reason: "song_has_lyrics", text: "This song already has lyrics. They were left unchanged." },
            { tag: "no artist", status: 409, reason: "song_has_no_artist", text: "This song has no artist, which LRCLIB needs to look up its lyrics." },
            { tag: "no length", status: 409, reason: "song_has_no_length", text: "This song has no length, which LRCLIB needs to look up its lyrics." },
            { tag: "rejected", status: 409, reason: "lrclib_rejected", text: "LRCLIB rejected the request." },
            { tag: "LRCLIB down", status: 503, reason: "", text: "LRCLIB is unavailable. Try again later." },
            { tag: "member", status: 403, reason: "", text: "Administrators only." }
        ];
    }

    function test_refusals_name_their_reason(data) {
        const refused = failure(data.status, "Administrators only.", data.reason);
        const f = openSearch({ [apply]: refused, [fetch]: refused });
        searchAutomatically(f);
        f.item("musicLyricsResult-0").activate();
        compare(toasted(f, 1), [["error", data.text]]);
        verify(f.item("musicLyricsSearch").visible);
        verify(f.item("musicLyricsResult-0").enabled);

        f.item("musicLyricsTabs").select("lyrics");
        f.item("musicLyricsFetch").activate();
        compare(toasted(f, 2)[1], ["error", data.text]);
        compare(f.dialog.state, "empty");
    }

    function test_a_failed_search_says_so() {
        const f = openSearch({ [search]: failure(500, "") });
        f.item("musicLyricsAuto").activate();
        tryCompare(f.item("musicLyricsSearchHint"), "text", "The search failed. Try again.");
    }

    function test_fetching_reports_what_it_found() {
        const f = openDialog({ [fetch]: ok([]) });
        f.item("musicLyricsFetch").activate();
        compare(toasted(f, 1), [["info", "No lyrics found on LRCLIB"]]);
        f.api.routes = Object.assign({}, f.api.routes, { [fetch]: () => ok(f.stored = { plainLyrics: "Found", source: "lrclib" }) });
        f.item("musicLyricsFetch").activate();
        compare(toasted(f, 2)[1], ["success", "Lyrics fetched"]);
        tryCompare(f.dialog.plainText, "text", "Found");
        compare(f.controller.lyricsModel.reloads, 1);
    }

    function test_timestamps_can_be_hidden() {
        const f = openDialog({ [read]: ok({ plainLyrics: "", syncedLyrics: "[00:12.30]You can dance\n[01:05.00]You can jive", source: "lrclib" }) });
        const texts = () => f.dialog.lyricsColumn.children.filter(child => child.text !== undefined).map(child => child.text);
        const button = f.item("musicLyricsTimestamps");
        compare(button.text, "Hide timestamps");
        compare(texts(), ["00:12  You can dance", "01:05  You can jive"]);
        button.activate();
        compare(button.text, "Show timestamps");
        compare(texts(), ["You can dance", "You can jive"]);
    }

    function test_a_member_only_reads() {
        const f = openDialog({ [read]: ok({ plainLyrics: "Hello", source: "lrclib" }) }, false);
        verify(!f.item("musicLyricsTabs").visible);
        verify(!f.item("musicLyricsFetch").visible);
        verify(!f.item("musicLyricsTimestamps").visible);
        compare(f.dialog.plainText.text, "Hello");
    }
}
