import QtQuick
import QtTest
import Baander.Theme
import Baander.Components
import Baander.Screens
import Baander.Test

/** The search of the TV mode, with the keys of a remote and of a keyboard, over the client core and a server of the test. */
TestCase {
    id: testCase
    name: "Search"
    when: windowShown
    width: 1920
    height: 1080

    ScreenReader { id: screenReader }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: serverComponent; FakeServer {} }
    Component { id: spyComponent; SignalSpy {} }

    Component {
        id: searchComponent
        FocusScope {
            property alias screen: screen
            property alias client: screen.client
            property var opened: []

            /** The page beside the rail of a canvas of 1920 by 1080. */
            SearchScreen {
                id: screen
                x: 412
                y: 54
                width: parent.width - 412 - 96
                height: parent.height - 108
                searchDelay: 0
                onItemActivated: (kind, publicId, item) => opened = opened.concat([[kind, publicId, item]])
            }
        }
    }

    /** Plays each station at once, but for one without streams. */
    Component {
        id: radioComponent
        QtObject {
            property var station: null
            property string state: ""
            property var asked: []
            function play(wanted) {
                asked = asked.concat([wanted.publicId]);
                if (wanted.streams.length === 0) return wanted.name + " has no streams.";
                station = wanted;
                state = "playing";
                return "";
            }
        }
    }

    Component {
        id: controllerComponent
        QtObject {
            property var memberClient: null
            property var nowPlaying: ({ kind: "" })
            property var playbackQueue: null
            property var lyricsModel: null
            property QtObject musicEngine: QtObject { property var radio: null }
        }
    }

    Component { id: workspaceComponent; AppWorkspace {} }

    // ---- What the server has ----

    readonly property var allLibraries: ["music", "movie", "tv_show", "podcast", "audiobook"].map(type => ({ publicId: type, name: type, type: type }))
    readonly property var allLists: ["albums/", "artists/", "songs/", "movies/", "tv/series", "podcasts/shows", "podcasts/episodes", "audiobooks", "audiobooks/authors",
        "audiobooks/series", "radio/stations"].map(list => "/api/" + list)
    readonly property var allKinds: ["albums", "artists", "songs", "movies", "series", "shows", "episodes", "books", "authors", "bookSeries", "stations"]

    function rows(name, count, over) {
        return Array.from({ length: count }, (_, i) => Object.assign({ publicId: name.toLowerCase() + "-" + i, title: name + " " + i, name: name + " " + i }, over || {}));
    }

    function station(id, name, over) {
        return Object.assign({ publicId: id, name: name, country: "Denmark", genres: ["Jazz"], streams: [{ url: "https://radio.baander.app/" + id, reliability: 1 }] }, over || {});
    }

    readonly property var episode: ({ publicId: "pier", title: "The Old Pier", show: { publicId: "talk", title: "Harbour Talk" }, durationMs: 3480000, listening: { position: null, finishedAt: null } })
    readonly property var book: ({ publicId: "keeper", title: "The Lighthouse Keeper", authors: ["Lily Broberg"], durationMs: 36000000, listening: { position: null, finishedAt: null } })
    readonly property var refused: ({ ok: false, status: 500, data: null, error: "" })

    /** A server that has these rows at each address, without regard to the words. */
    function lists(found) {
        const routes = { "GET /api/libraries": testCase.allLibraries };
        for (const list of testCase.allLists) routes["GET " + list] = found[list.slice(5).replace(/\/$/, "")] ?? [];
        return routes;
    }

    // ---- Helpers ----

    function connect(routes) {
        const server = createTemporaryObject(serverComponent, testCase, { routes: routes });
        const client = createTemporaryObject(clientComponent, testCase, { server: server });
        tryCompare(client, "current", true);
        return { server: server, client: client };
    }

    function open(found, properties) {
        const size = properties?.size ?? [1920, 1080];
        const f = connect(Object.assign(lists(found), properties?.routes ?? {}));
        f.page = createTemporaryObject(searchComponent, testCase.Window.window.contentItem, { width: size[0], height: size[1], client: f.client });
        f.screen = f.page.screen;
        f.screen.recent = properties?.recent ?? [];
        f.screen.focusInitial();
        waitForRendering(f.page);
        return f;
    }

    function type(text) { for (const sign of text) keyClick(sign); }
    function press(...keys) { for (const key of keys) keyClick(key); }
    function focused() { return testCase.Window.window.activeFocusItem; }
    function change(f, routes) { f.server.routes = Object.assign({}, f.server.routes, routes); }
    /** The ids of the rows on the page, from above. */
    function shown(f) { return f.screen.shownRows().map(row => row.kind?.id ?? "recent"); }
    /** The words of every search at one address. */
    function words(f, path) { return f.server.requests.filter(request => request.path === path).map(request => request.query.q); }
    function tile(f, kind, index) { return f.screen.rowOf(kind)?.tiles.tileAt(index) ?? null; }
    /** From the keys to what stands beside them. */
    function toResults(f) { for (let i = 0; i < 6 && f.screen.keyboard.activeFocus; ++i) press(Qt.Key_Right); }

    /** The focused element with its ring is on the page. */
    function verifySeen(page, item) {
        verify(item.activeFocus);
        tryVerify(() => {
            const ring = item.focusRing.mapToItem(page, 0, 0, item.focusRing.width, item.focusRing.height);
            return ring.x >= 0 && ring.right <= page.width + 0.5 && ring.y >= 0 && ring.bottom <= page.height + 0.5;
        });
    }

    // ---- What is found ----

    function test_every_kind_has_its_row_and_opens_what_it_is() {
        const f = open({
            albums: rows("Album", 1), artists: rows("Artist", 1), songs: rows("Song", 1), movies: rows("Movie", 1), "tv/series": rows("Series", 1),
            "podcasts/shows": rows("Show", 1, { author: "Buster Larsen", episodeCount: 3 }), "podcasts/episodes": [testCase.episode], audiobooks: [testCase.book],
            "audiobooks/authors": [{ name: "Lily Broberg", bookCount: 2 }], "audiobooks/series": [{ name: "Tides", bookCount: 2, authors: ["Lily Broberg"] }],
            "radio/stations": [station("kysten", "Radio Kysten")]
        });
        type("a");
        tryCompare(f.screen, "pending", false);
        compare(shown(f), testCase.allKinds);
        compare(f.screen.kinds.map(row => row.tiles.title), ["Albums", "Artists", "Songs", "Movies", "Series", "Podcasts", "Podcast episodes", "Audiobooks", "Authors",
            "Audiobook series", "Radio stations"]);
        toResults(f);
        const names = [];
        f.screen.focusRow(f.screen.rowOf("albums"));
        for (const kind of testCase.allKinds) {
            verifySeen(f.page, tile(f, kind, 0));
            names.push(screenReader.read(focused()).name);
            press(Qt.Key_Return, Qt.Key_Down);
        }
        compare(names.slice(5), ["Show 0, Buster Larsen, 3 episodes", "The Old Pier, Harbour Talk, 58 min", "The Lighthouse Keeper, Lily Broberg, 10 h", "Lily Broberg, 2 books",
            "Tides, Lily Broberg, 2 books", "Radio Kysten, Denmark · Jazz"]);
        compare(f.page.opened.map(one => one[0]), ["album", "artist", "song", "movie", "series", "show", "episode", "book", "author", "bookSeries", "station"]);
        compare(f.page.opened.map(one => one[1]), ["album-0", "artist-0", "song-0", "movie-0", "series-0", "show-0", "pier", "keeper", "", "", "kysten"]);
        compare(f.page.opened[8][2].name, "Lily Broberg");
        compare(f.page.opened[10][2].streams.length, 1, "a station with all that its player needs");
    }

    function test_only_the_libraries_of_the_member_are_searched() {
        const f = open({ "radio/stations": [station("kysten", "Radio Kysten")] }, { routes: { "GET /api/libraries": [{ publicId: "m", type: "music" }, { publicId: "p", type: "podcast" }] } });
        type("a");
        tryCompare(f.screen, "pending", false);
        const asked = testCase.allLists.filter(list => words(f, list).length > 0);
        compare(asked, ["/api/albums/", "/api/artists/", "/api/songs/", "/api/podcasts/shows", "/api/podcasts/episodes", "/api/radio/stations"]);
        compare(shown(f), ["stations"]);
    }

    function test_nothing_waits_for_a_slow_kind_and_what_comes_late_moves_no_focus() {
        const f = open({ albums: rows("Album", 3), songs: rows("Song", 3), "tv/series": rows("Series", 9), audiobooks: [testCase.book], "podcasts/shows": rows("Show", 3) });
        f.server.slow = ["/api/songs/", "/api/movies/"];
        type("a");
        tryVerify(() => shown(f).length === 4);
        compare(shown(f), ["albums", "series", "shows", "books"]);
        verify(f.screen.pending && !f.screen.loadingState.visible && !f.screen.nothingText.visible);
        f.screen.focusRow(f.screen.rowOf("series"));
        press(Qt.Key_Right);
        const focusedTile = tile(f, "series", 1);
        verify(focusedTile.activeFocus);
        // The way there takes a moment.
        wait(2 * Motion.move);
        const place = () => focusedTile.mapToItem(f.page, 0, 0).y;
        const before = place();
        f.server.release();
        tryVerify(() => shown(f).length === 5);
        compare(shown(f), ["albums", "songs", "series", "shows", "books"]);
        waitForRendering(f.page);
        verify(focusedTile.activeFocus);
        fuzzyCompare(place(), before, 0.5);
        tryCompare(f.screen, "pending", false);
    }

    function test_the_rows_stay_until_there_is_an_answer_for_the_next_words() {
        const f = open({}, { routes: {
            "GET /api/albums/": query => rows("Album " + query.q, 9), "GET /api/artists/": query => query.q === "a" ? rows("Artist", 2) : []
        } });
        type("a");
        tryCompare(f.screen, "pending", false);
        toResults(f);
        for (let i = 0; i < 7; ++i) press(Qt.Key_Right);
        compare(focused().title, "Album a 7");
        f.server.hold = true;
        type("b");
        verify(f.screen.keyboard.activeFocus);
        wait(30);
        compare(shown(f), ["albums", "artists"]);
        verify(f.screen.pending && !f.screen.loadingState.visible);
        compare(tile(f, "albums", 0).title, "Album a 0", "at the first tile again");
        f.server.release();
        tryVerify(() => tile(f, "albums", 0).title === "Album ab 0");
        tryVerify(() => shown(f).length === 1);
        toResults(f);
        compare(focused().title, "Album ab 0");
    }

    function test_a_row_that_is_read_again_keeps_the_focus() {
        const f = open({ albums: rows("Album", 3), "radio/stations": rows("Station", 3, { streams: [] }) });
        type("a");
        tryCompare(f.screen, "pending", false);
        f.screen.focusRow(f.screen.rowOf("albums"));
        press(Qt.Key_Right);
        compare(focused().title, "Album 1");
        change(f, { "GET /api/albums/": rows("New", 1).concat(rows("Album", 3)) });
        f.client.change(["catalog"]);
        tryVerify(() => f.screen.rowOf("albums").tiles.count === 4);
        compare(focused().title, "Album 1");
        // What had the focus is gone, and the row below it is the nearest.
        change(f, { "GET /api/albums/": [] });
        f.client.change(["catalog"]);
        tryVerify(() => shown(f).length === 1);
        tryVerify(() => tile(f, "stations", 0)?.activeFocus);
        change(f, { "GET /api/radio/stations": [] });
        f.client.change(["radio"]);
        tryVerify(() => f.screen.keyboard.activeFocus);
        compare(f.screen.nothingText.text, "Nothing matches “a”.");
    }

    // ---- What cannot be searched ----

    function test_a_kind_that_fails_says_so_in_its_place_and_is_tried_again() {
        const f = open({ albums: rows("Album", 3), "podcasts/shows": rows("Show", 2), "radio/stations": rows("Station", 3, { streams: [] }) },
            { routes: { "GET /api/podcasts/shows": testCase.refused } });
        type("a");
        tryCompare(f.screen, "pending", false);
        compare(shown(f), ["albums", "shows", "stations"]);
        verify(!f.screen.failureState.visible && !f.screen.nothingText.visible);
        const row = f.screen.rowOf("shows");
        compare(row.line.label.text, "Shows could not be loaded.");
        toResults(f);
        f.screen.focusRow(f.screen.rowOf("albums"));
        press(Qt.Key_Down);
        verifySeen(f.page, row.line.button);
        compare(screenReader.read(focused()).name, "Try again");

        // Another failure leaves the line with the focus.
        f.server.hold = true;
        press(Qt.Key_Return);
        tryVerify(() => f.server.held.length > 0);
        compare(row.line.label.text, "Searching…");
        verify(row.line.button.activeFocus);
        f.server.release();
        tryCompare(row.line.label, "text", "Shows could not be loaded.");
        verify(row.line.button.activeFocus);

        change(f, { "GET /api/podcasts/shows": rows("Show", 2) });
        press(Qt.Key_Return);
        tryVerify(() => tile(f, "shows", 0)?.activeFocus);
        compare(shown(f), ["albums", "shows", "stations"]);
    }

    function test_a_kind_that_finds_nothing_after_all_gives_the_focus_to_its_neighbour() {
        const f = open({ albums: rows("Album", 3) }, { routes: { "GET /api/podcasts/shows": testCase.refused } });
        type("a");
        tryCompare(f.screen, "pending", false);
        toResults(f);
        f.screen.focusRow(f.screen.rowOf("shows"));
        change(f, { "GET /api/podcasts/shows": [] });
        press(Qt.Key_Return);
        tryVerify(() => tile(f, "albums", 0)?.activeFocus);
        compare(shown(f), ["albums"]);
    }

    function test_a_failure_stays_while_somebody_types() {
        const f = open({ albums: rows("Album", 3) }, { routes: { "GET /api/podcasts/shows": testCase.refused } });
        type("a");
        tryCompare(f.screen, "pending", false);
        f.server.hold = true;
        type("b");
        wait(30);
        verify(f.screen.pending);
        compare(shown(f), ["albums", "shows"]);
        compare(f.screen.rowOf("shows").line.label.text, "Shows could not be loaded.");
    }

    function test_a_search_that_fails_altogether_says_so_once() {
        const routes = {};
        for (const list of testCase.allLists) routes["GET " + list] = { ok: false, status: 0, data: null, error: "Connection refused" };
        const f = open({}, { routes: routes });
        const state = f.screen.failureState;
        type("a");
        tryVerify(() => state.visible);
        compare(shown(f), []);
        compare(state.messageText.text, "The server cannot be reached: Connection refused");
        verify(f.screen.keyboard.activeFocus);
        toResults(f);
        verify(state.retryButton.activeFocus);
        f.server.hold = true;
        press(Qt.Key_Return);
        tryCompare(state.messageText, "text", "Searching…");
        verify(state.retryButton.activeFocus);
        press(Qt.Key_Left);
        verify(f.screen.keyboard.activeFocus);
        toResults(f);
        f.server.routes = lists({ songs: rows("Song", 2) });
        // The answers that wait were made of the routes before.
        f.server.release();
        tryVerify(() => state.messageText.text !== "Searching…");
        verify(state.retryButton.activeFocus);
        press(Qt.Key_Return);
        tryVerify(() => tile(f, "songs", 0)?.activeFocus);
        verify(!state.visible);
    }

    // ---- The keys ----

    function test_the_words_of_a_real_keyboard_search_wherever_the_focus_is() {
        const f = open({ albums: rows("Album", 3) }), screen = f.screen;
        verify(screen.keyboard.keyRepeater.itemAt(0).activeFocus);
        for (const sign of "abba") {
            type(sign);
            tryCompare(screen, "pending", false);
        }
        compare(screen.query, "abba");
        compare(words(f, "/api/albums/"), ["a", "ab", "abb", "abba"]);
        compare(screen.typedText.label.text, "abba");

        toResults(f);
        verify(tile(f, "albums", 0).activeFocus);
        press(Qt.Key_Space);
        compare(f.page.opened, [], "a space belongs to the words");
        type("g");
        compare(screen.query, "abba g");
        verify(screen.keyboard.activeFocus);
        press(Qt.Key_Backspace, Qt.Key_Backspace);
        compare(screen.query, "abba");
    }

    function test_a_remote_finds_a_year_and_opens_what_it_found() {
        const f = open({ movies: rows("Movie", 4) }), keyboard = f.screen.keyboard;
        for (const sign of "1999") {
            keyboard.focusKey(keyboard.keys.indexOf(sign));
            press(Qt.Key_Return);
        }
        compare(f.screen.query, "1999");
        tryVerify(() => tile(f, "movies", 0) !== null);
        toResults(f);
        verify(tile(f, "movies", 0).activeFocus);
        press(Qt.Key_Right, Qt.Key_Return);
        compare(f.page.opened.map(one => one[1]), ["movie-1"]);
    }

    function test_the_arrows_go_between_the_keys_and_the_results() {
        const f = open({ albums: rows("Album", 9), artists: rows("Artist", 9), songs: rows("Song", 9) }), keyboard = f.screen.keyboard;
        type("n");
        tryCompare(f.screen, "pending", false);
        keyboard.focusKey(keyboard.keys.indexOf("f"));
        press(Qt.Key_Right);
        verifySeen(f.page, tile(f, "albums", 0));
        press(Qt.Key_Right, Qt.Key_Left);
        verify(tile(f, "albums", 0).activeFocus);
        press(Qt.Key_Left);
        compare(keyboard.keys[keyboard.activeKeyIndex], "f", "back at the key that had the focus");

        // The row that lies beside the key is the one that gets it.
        keyboard.focusKey(keyboard.keys.indexOf("7"));
        press(Qt.Key_Right);
        verify(tile(f, "artists", 0).activeFocus);
        press(Qt.Key_Down);
        verifySeen(f.page, tile(f, "songs", 0));
        press(Qt.Key_Down);
        verify(tile(f, "songs", 0).activeFocus);
        press(Qt.Key_Up, Qt.Key_Up, Qt.Key_Up);
        verify(tile(f, "albums", 0).activeFocus);
        compare(f.screen.resultsFlickable.contentY, 0);
    }

    function test_before_the_first_word_stands_what_was_played_last() {
        const f = open({}, { recent: rows("Album", 2, { kind: "album" }) }), screen = f.screen;
        compare(shown(f), ["recent"]);
        compare(screen.recentRow.title, "Recently played");
        toResults(f);
        press(Qt.Key_Return);
        compare(f.page.opened.map(one => one.slice(0, 2)), [["album", "album-0"]]);
        press(Qt.Key_Left);
        type("q");
        tryVerify(() => screen.nothingText.visible);
        compare(shown(f), []);
        compare(screen.nothingText.text, "Nothing matches “q”.");
        press(Qt.Key_Right);
        verify(screen.keyboard.activeFocus);
        press(Qt.Key_Backspace);
        compare(shown(f), ["recent"]);
        verify(!screen.nothingText.visible);
        compare(words(f, "/api/radio/stations"), ["q"]);
    }

    function test_an_empty_page_has_no_title_over_nothing() {
        const f = open({}), screen = f.screen;
        verify(shown(f).length === 0 && !screen.nothingText.visible && !screen.loadingState.visible && !screen.failureState.visible);
        f.server.hold = true;
        type("a");
        verify(screen.loadingState.visible);
        f.server.release();
        tryVerify(() => screen.nothingText.visible && !screen.loadingState.visible);
        // Nothing for other words either: what is there stays until that is known.
        f.server.hold = true;
        type("b");
        wait(30);
        verify(!screen.loadingState.visible);
        compare(screen.nothingText.text, "Nothing matches “a”.");
        f.server.release();
        tryCompare(screen.nothingText, "text", "Nothing matches “ab”.");
    }

    function test_long_words_and_many_results_stay_on_the_canvas_data() {
        return [{ tag: "16:9", size: [1920, 1080] }, { tag: "21:9", size: [2560, 1080] }, { tag: "16:10", size: [1920, 1200] }, { tag: "4:3", size: [1440, 1080] }];
    }

    function test_long_words_and_many_results_stay_on_the_canvas(data) {
        const f = open({ albums: rows("Album", 20), "radio/stations": rows("Station", 20, { streams: [] }) }, { size: data.size, routes: { "GET /api/podcasts/shows": testCase.refused } });
        const keyboard = f.screen.keyboard;
        keyboard.text = "all of the words that somebody can type before the field is full ".repeat(3).slice(0, keyboard.maxLength);
        tryCompare(f.screen, "pending", false);
        const last = keyboard.keyRepeater.itemAt(keyboard.keyCount - 1);
        verify(last.mapToItem(f.page, 0, last.height).y <= f.page.height - Theme.safeArea.vertical);
        for (const kind of ["albums", "stations"]) {
            f.screen.focusRow(f.screen.rowOf(kind));
            for (let i = 0; i < 19; ++i) press(Qt.Key_Right);
            verifySeen(f.page, tile(f, kind, 19));
        }
        press(Qt.Key_Up);
        const line = f.screen.rowOf("shows").line;
        verifySeen(f.page, line.button);
        verify(!line.label.truncated);
    }

    // ---- The way to a page and back ----

    function openWorkspace(found, routes) {
        const f = connect(Object.assign(lists(found), routes || {}));
        f.started = [];
        f.answer = {};
        f.client.provide("spoken.start", given => { f.started.push(given); return f.answer; });
        f.controller = createTemporaryObject(controllerComponent, testCase, { memberClient: f.client });
        f.radio = createTemporaryObject(radioComponent, testCase);
        f.controller.musicEngine.radio = f.radio;
        f.workspace = createTemporaryObject(workspaceComponent, testCase.Window.window.contentItem, { controller: f.controller, width: 1412, height: 972 });
        verify(f.workspace.handleRailEntry("search"));
        f.screen = f.workspace.stack.currentScreen;
        f.workspace.focusInitial();
        type("k");
        tryVerify(() => !f.screen.pending && shown(f).length > 0);
        return f;
    }

    function test_back_from_a_result_leads_to_it_and_to_the_words_data() {
        const books = { ok: true, status: 200, error: "", data: { data: [testCase.book], meta: { total: 1 } } };
        return [
            { tag: "a book", kind: "books", name: "audiobookScreen", found: { audiobooks: [testCase.book, Object.assign({}, testCase.book, { publicId: "bell", title: "The Bell" })] },
                routes: { "GET /api/audiobooks/bell": Object.assign({}, testCase.book, { publicId: "bell", chapters: [] }) } },
            { tag: "a show", kind: "shows", name: "podcastScreen", found: { "podcasts/shows": rows("Show", 2) },
                routes: { "GET /api/podcasts/shows/show-1": { publicId: "show-1", title: "Show 1", choice: { oldestFirst: false } }, "GET /api/podcasts/shows/show-1/episodes": [testCase.episode] } },
            { tag: "an author", kind: "authors", name: "spokenGridScreen", found: { "audiobooks/authors": [{ name: "Kaj Mortensen" }, { name: "Lily Broberg" }] },
                routes: { "GET /api/audiobooks": query => query.author === "Lily Broberg" ? books : [] } },
            { tag: "a series", kind: "bookSeries", name: "spokenGridScreen", found: { "audiobooks/series": [{ name: "Coasts" }, { name: "Tides" }] },
                routes: { "GET /api/audiobooks": query => query.series === "Tides" ? books : [] } },
            { tag: "an album", kind: "albums", name: "catalogDetailScreen", found: { albums: rows("Album", 2) }, routes: { "GET /api/albums/album-1": { publicId: "album-1", title: "Album 1", songs: [] } } }
        ];
    }

    function test_back_from_a_result_leads_to_it_and_to_the_words(data) {
        // Stations stand below, so that the page is scrolled.
        const f = openWorkspace(Object.assign({ songs: rows("Song", 2), movies: rows("Movie", 2), "radio/stations": rows("Station", 2, { streams: [] }) }, data.found), data.routes);
        const stack = f.workspace.stack;
        f.screen.focusRow(f.screen.rowOf(data.kind));
        press(Qt.Key_Right);
        const place = f.screen.resultsFlickable.contentY, from = tile(f, data.kind, 1);
        verify(from.activeFocus);
        press(Qt.Key_Return);
        compare(stack.currentScreen.objectName, data.name);
        verify(f.workspace.canGoBack && !f.screen.visible);
        tryVerify(() => focused().focusRing?.visible === true && stack.currentScreen.activeFocus);
        press(Qt.Key_Escape);
        compare(stack.currentScreen, f.screen);
        compare(f.workspace.section, "library");
        verify(tile(f, data.kind, 1).activeFocus);
        compare(f.screen.resultsFlickable.contentY, place);
        compare(f.screen.query, "k");
    }

    function test_back_leads_to_a_result_that_was_read_again_meanwhile() {
        const f = openWorkspace({ albums: rows("Album", 3) }, { "GET /api/albums/album-1": { publicId: "album-1", title: "Album 1", songs: [] } });
        f.screen.focusRow(f.screen.rowOf("albums"));
        press(Qt.Key_Right);
        f.server.slow = ["/api/albums/"];
        change(f, { "GET /api/albums/": rows("New", 1).concat(rows("Album", 3)) });
        f.client.change(["catalog"]);
        tryVerify(() => f.server.held.length > 0);
        press(Qt.Key_Return);
        tryVerify(() => f.workspace.stack.depth === 2);
        f.server.release();
        tryVerify(() => f.screen.rowOf("albums").tiles.count === 4);
        press(Qt.Key_Escape);
        tryVerify(() => tile(f, "albums", 2)?.activeFocus);
        compare(focused().title, "Album 1");
    }

    function test_a_station_plays_on_the_page_and_says_why_it_does_not() {
        const f = openWorkspace({ "radio/stations": [station("kysten", "Radio Kysten"), station("amager", "Station Amager", { streams: [] })] });
        const notice = f.workspace.libraryRoot.notice;
        toResults(f);
        press(Qt.Key_Return);
        compare(f.radio.asked, ["kysten"]);
        compare(f.workspace.stack.currentScreen, f.screen);
        compare(screenReader.read(focused()).description, "Playing");
        verify(!notice.visible);
        press(Qt.Key_Right, Qt.Key_Return);
        compare(notice.shownText, "Station Amager has no streams.");
        verify(focused().title === "Station Amager" && notice.visible);
        f.radio.state = "failed";
        compare(notice.shownText, "Radio Kysten cannot be played now.");
    }

    function test_an_episode_plays_and_says_why_it_does_not() {
        const f = openWorkspace({ "podcasts/episodes": [testCase.episode] });
        toResults(f);
        f.answer = { refusal: "The file of this episode is missing." };
        press(Qt.Key_Return);
        compare(f.workspace.libraryRoot.notice.shownText, "The file of this episode is missing.");
        verify(!f.workspace.nowPlayingOpen && focused().title === "The Old Pier");
        f.answer = {};
        press(Qt.Key_Return);
        compare(f.started, [{ item: "pier" }, { item: "pier" }]);
        verify(f.workspace.nowPlayingOpen);
        press(Qt.Key_Escape);
        compare(focused().title, "The Old Pier");
    }
}
