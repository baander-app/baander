import QtQuick
import QtQuick.Window
import QtTest
import Baander.Components
import Baander.Screens
import Baander.Test

/** Radio, podcasts and audiobooks in the TV mode, with the keys of a remote, over the client core and a server of the test. */
TestCase {
    id: testCase
    name: "TvListening"
    when: windowShown
    width: 1920
    height: 1080

    ScreenReader { id: screenReader }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: serverComponent; FakeServer {} }
    Component { id: booksHomeComponent; AudiobooksHomeScreen {} }
    Component { id: podcastsHomeComponent; PodcastsHomeScreen {} }
    Component { id: radioComponent; RadioHomeScreen {} }
    Component { id: countriesComponent; RadioCountriesScreen {} }
    Component { id: gridComponent; SpokenGridScreen { name: "audiobooks.books"; tileOf: book => ListeningTiles.book(book) } }
    Component { id: bookComponent; AudiobookScreen { publicId: "keeper" } }
    Component { id: showComponent; PodcastScreen { publicId: "talk" } }
    Component { id: playingComponent; NowPlayingPage {} }
    Component { id: workspaceComponent; AppWorkspace {} }
    Component { id: spyComponent; SignalSpy {} }
    Component { id: engineComponent; QtObject { property real volume: 1; property bool muted: false } }

    /** Plays each station at once, but for one without streams. */
    Component {
        id: radioPlayerComponent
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
            property real playingPosition: 0
            property var playbackQueue: null
            property var lyricsModel: null
            property QtObject musicEngine: QtObject { property var radio: null }
            property var calls: []
            function togglePlaying() { calls = calls.concat(["toggle"]); }
            function playNext() { calls = calls.concat(["next"]); }
            function playPrevious() { calls = calls.concat(["previous"]); }
            function seekPlaying(seconds) { calls = calls.concat(["seek " + seconds]); }
        }
    }

    // ---- What the server says ----

    readonly property var fresh: ({ position: null, finishedAt: null, speed: null, updatedAt: null })

    function at(milliseconds) {
        return { position: { file: "f1", offsetMs: 0, timeMs: milliseconds }, finishedAt: null, speed: null, updatedAt: "2026-12-29T10:00:00Z" };
    }

    function book(id, over) {
        return Object.assign({
            publicId: id, title: "The Lighthouse Keeper", subtitle: null, authors: ["Ellen Winther"], narrators: ["Helle Virkner"], series: "Tides", seriesPlace: "2",
            year: 2019, durationMs: 36000000, coverUrl: null, available: true, libraryPublicId: "shelf", listening: testCase.fresh
        }, over || {});
    }

    /** A book of forty chapters of a quarter of an hour. */
    function detail(id, over) {
        return Object.assign(book(id), {
            publisher: "Harbour Press", description: "A keeper hears a bell.", files: [{ publicId: "f1", startMs: 0, durationMs: 36000000 }],
            chapters: Array.from({ length: 40 }, (_, index) => ({ title: index === 1 ? null : "Part " + (index + 1), startMs: index * 900000, endMs: (index + 1) * 900000 }))
        }, over || {});
    }

    function episode(id, over) {
        return Object.assign({
            publicId: id, title: "The Old Pier", show: { publicId: "talk", title: "Harbour Talk" }, publishedOn: "2026-12-28", year: 2026, season: null, number: 7,
            durationMs: 3480000, coverUrl: null, libraryPublicId: "shelf", listening: testCase.fresh
        }, over || {});
    }

    function show(over) {
        return Object.assign({ publicId: "talk", title: "Harbour Talk", author: "Coast Radio", episodeCount: 3, latestOn: "2026-12-28", coverUrl: null,
            libraryPublicId: "shelf", description: "Every week from the harbour.", choice: { oldestFirst: false, speed: null } }, over || {});
    }

    function station(id, name, over) {
        return Object.assign({ publicId: id, name: name, country: "Denmark", genres: ["Jazz"], streams: [{ url: "https://radio.baander.app/" + id, reliability: 1 }] }, over || {});
    }

    function paged(rows, over) {
        return { ok: true, status: 200, error: "",
            data: { data: rows, meta: Object.assign({ current_page: 1, last_page: 1, per_page: 50, total: rows.length }, over || {}) } };
    }

    // ---- Helpers ----

    /** A server and a client over it. `started` lists what was asked to play. */
    function connect(routes) {
        const server = createTemporaryObject(serverComponent, testCase, { routes: routes });
        const client = createTemporaryObject(clientComponent, testCase, { server: server });
        const f = { server: server, client: client, started: [], answer: {} };
        client.provide("spoken.start", given => { f.started.push(given); return f.answer; });
        tryCompare(client, "current", true);
        return f;
    }

    function open(component, routes, properties) {
        const f = connect(routes);
        f.page = createTemporaryObject(component, testCase.Window.window.contentItem, Object.assign({ client: f.client, width: 1412, height: 972 }, properties || {}));
        f.page.focusInitial();
        // The arrow keys go by the places of the buttons, which they have from the next frame on. Hidden ones wait for ever.
        waitForPolish(testCase.Window.window, 50);
        return f;
    }

    function change(f, routes) { f.server.routes = Object.assign({}, f.server.routes, routes); }
    function spy(target, signal) { return createTemporaryObject(spyComponent, testCase, { target: target, signalName: signal }); }
    function focused() { return testCase.Window.window.activeFocusItem; }
    function press(...keys) { for (const key of keys) keyClick(key); }
    function calls(f, method) { return f.server.requests.filter(request => request.method === method); }

    // ---- Audiobooks ----

    readonly property var books: ({
        "GET /api/user/continue-listening": paged([book("keeper", { listening: at(17820000) })]),
        "GET /api/audiobooks": paged([book("fog", { title: "Fog" }), book("bell", { title: "The Bell" })]),
        "GET /api/audiobooks/series": paged([{ name: "Tides", bookCount: 3, coverUrl: null, authors: ["Ellen Winther"] }]),
        "GET /api/audiobooks/authors": paged([{ name: "Ellen Winther", bookCount: 1, coverUrl: null, authors: [] }])
    })

    function test_the_start_page_of_the_books_goes_on_with_the_one_that_was_begun() {
        const f = open(booksHomeComponent, testCase.books);
        tryCompare(f.page.rowRepeater, "count", 4);
        tryVerify(() => f.page.rowAt(0).tileAt(0)?.activeFocus);
        compare(screenReader.read(focused()).name, "The Lighthouse Keeper, Ellen Winther, 5 h 3 min left");
        fuzzyCompare(focused().progress, 0.495, 0.0001);

        const playing = spy(f.page, "playingRequested");
        press(Qt.Key_Return);
        compare(f.started, [{ item: "keeper" }]);
        compare(playing.count, 1);

        const books = spy(f.page, "bookOpened"), series = spy(f.page, "seriesOpened"), authors = spy(f.page, "authorOpened"), ways = spy(f.page, "wayOpened");
        press(Qt.Key_Down, Qt.Key_Right, Qt.Key_Return);
        compare(books.signalArguments[0][0], "bell");
        press(Qt.Key_Down, Qt.Key_Return);
        compare(series.signalArguments[0][0], "Tides");
        press(Qt.Key_Down, Qt.Key_Return);
        compare(authors.signalArguments[0][0], "Ellen Winther");
        press(Qt.Key_Up, Qt.Key_Up, Qt.Key_Up, Qt.Key_Up, Qt.Key_Return);
        compare(ways.count, 1);
        compare(f.started.length, 1);
    }

    function test_a_book_that_cannot_be_played_says_why() {
        const f = open(booksHomeComponent, testCase.books);
        tryVerify(() => f.page.rowAt(0)?.tileAt(0)?.activeFocus);
        f.answer = { refusal: "The file of this book is missing." };
        press(Qt.Key_Return);
        compare(f.page.errorMessage, "The file of this book is missing.");
        verify(f.page.rowAt(0).tileAt(0).activeFocus);
        f.answer = {};
        press(Qt.Key_Up);
        verify(f.page.retryButton.activeFocus);
        press(Qt.Key_Return);
        compare(f.started.length, 2);
        compare(f.page.errorMessage, "");
    }

    function test_a_library_without_books_says_how_they_come() {
        const none = paged([]);
        const f = open(booksHomeComponent, { "GET /api/user/continue-listening": none, "GET /api/audiobooks": none, "GET /api/audiobooks/series": none, "GET /api/audiobooks/authors": none });
        tryCompare(f.page, "stateName", "emptyHome");
        compare(f.page.stateView.headingText.text, "There are no audiobooks yet");
        tryVerify(() => f.page.stateView.retryButton.activeFocus);
        change(f, testCase.books);
        press(Qt.Key_Return);
        tryVerify(() => f.page.rowAt(0)?.tileAt(0)?.activeFocus);
    }

    function test_a_part_that_cannot_be_read_leaves_the_others() {
        const f = open(booksHomeComponent, Object.assign({}, testCase.books, { "GET /api/audiobooks/series": { ok: false, status: 500, data: null, error: "" } }));
        tryCompare(f.page.rowRepeater, "count", 3);
        compare(f.page.errorMessage, "The series could not be loaded.");
        change(f, testCase.books);
        press(Qt.Key_Up, Qt.Key_Return);
        tryCompare(f.page.rowRepeater, "count", 4);
        compare(f.page.errorMessage, "");
    }

    function test_a_book_goes_on_and_plays_its_chapters() {
        const f = open(bookComponent, { "GET /api/audiobooks/keeper": detail("keeper", { listening: at(17820000) }) });
        const page = f.page;
        tryVerify(() => page.playButton.activeFocus);
        compare(screenReader.read(page.playButton).name, "Continue");
        compare(page.about.titleText.text, "The Lighthouse Keeper");
        const playing = spy(page, "playingRequested");
        press(Qt.Key_Return);
        compare(f.started, [{ item: "keeper" }]);
        compare(playing.count, 1);

        // Past the two marks, at the chapter that the member stopped in.
        press(Qt.Key_Right, Qt.Key_Right, Qt.Key_Right);
        compare(screenReader.read(focused()).name, "20, Part 20, 4:45:00");
        press(Qt.Key_Down, Qt.Key_Return);
        compare(f.started[1], { item: "keeper", position: 18000 });
        press(Qt.Key_Left);
        verify(page.playButton.activeFocus);

        const authors = spy(page, "authorOpened"), series = spy(page, "seriesOpened");
        press(Qt.Key_Up, Qt.Key_Return);
        compare(series.signalArguments[0][0], "Tides");
        press(Qt.Key_Up, Qt.Key_Return);
        compare(authors.signalArguments[0][0], "Ellen Winther");
    }

    function test_the_book_that_plays_pauses_and_marks_its_chapter() {
        const f = open(bookComponent, { "GET /api/audiobooks/keeper": detail("keeper") }, { nowPlaying: { kind: "spoken", id: "keeper", playing: true, chapterIndex: 3 } });
        tryVerify(() => f.page.playButton.activeFocus);
        compare(f.page.playButton.text, "Pause");
        const paused = spy(f.page, "pauseRequested");
        press(Qt.Key_Return);
        compare(paused.count, 1);
        compare(f.started.length, 0);
        tryVerify(() => f.page.chapterList.rowAt(3) !== null);
        compare(screenReader.read(f.page.chapterList.rowAt(3)).description, "Playing");
        compare(screenReader.read(f.page.chapterList.rowAt(2)).description, "");
    }

    function test_a_mark_keeps_the_focus_when_its_button_goes() {
        const f = open(bookComponent, { "GET /api/audiobooks/keeper": detail("keeper", { listening: at(17820000) }), "PUT /api/audiobooks/keeper/finished": {} });
        const page = f.page;
        tryVerify(() => page.playButton.activeFocus);
        press(Qt.Key_Right, Qt.Key_Right);
        compare(screenReader.read(focused()).name, "Mark as not started");
        change(f, { "GET /api/audiobooks/keeper": detail("keeper") });
        press(Qt.Key_Return);
        compare(calls(f, "PUT")[0].body, { finished: false });
        tryCompare(page.markRepeater, "count", 1);
        tryVerify(() => page.controls().some(control => control.activeFocus));
        compare(page.playButton.text, "Play");
    }

    function test_a_book_that_is_gone_can_be_tried_again() {
        const f = open(bookComponent, { "GET /api/audiobooks/keeper": { ok: false, status: 404, data: null, error: "" } });
        tryVerify(() => f.page.stateView.retryButton.visible);
        compare(f.page.stateView.messageText.text, "This audiobook is no longer in your libraries.");
        tryVerify(() => f.page.stateView.retryButton.activeFocus);
        change(f, { "GET /api/audiobooks/keeper": detail("keeper", { chapters: [] }) });
        press(Qt.Key_Return);
        tryVerify(() => f.page.playButton.activeFocus);
        verify(!f.page.chapterList.visible);
    }

    function test_all_books_are_read_and_keep_the_focus() {
        const part = (from, count) => Array.from({ length: count }, (_, index) => book("b" + (from + index), { title: "Book " + String(from + index).padStart(3, "0") }));
        const f = open(gridComponent, {
            "GET /api/audiobooks": query => query.page === 2 ? paged(part(100, 30), { current_page: 2, last_page: 2, total: 130 }) : paged(part(0, 100), { last_page: 2, total: 130 })
        }, { title: "All audiobooks" });
        tryVerify(() => f.page.grid.tileAt(0)?.activeFocus);
        press(Qt.Key_Right);
        tryCompare(f.page.grid, "count", 130);
        compare(focused().title, "Book 001");
        const activated = spy(f.page, "activated");
        press(Qt.Key_Return);
        compare(activated.signalArguments[0][0].publicId, "b1");
    }

    function test_books_that_break_off_can_be_asked_for_again() {
        const part = (from, count) => Array.from({ length: count }, (_, index) => book("b" + (from + index), { title: "Book " + String(from + index).padStart(3, "0") }));
        const first = paged(part(0, 100), { last_page: 2, total: 130 });
        const f = open(gridComponent, { "GET /api/audiobooks": query => query.page === 2 ? { ok: false, status: 500, error: "Try later.", data: null } : first },
            { title: "All audiobooks" });
        tryCompare(f.page.grid, "count", 100);
        tryVerify(() => f.page.rest.visible);
        f.page.grid.focusIndex(99);
        press(Qt.Key_Down);
        verify(f.page.rest.button.activeFocus);
        f.server.routes = { "GET /api/audiobooks": query => query.page === 2 ? paged(part(100, 30), { current_page: 2, last_page: 2, total: 130 }) : first };
        press(Qt.Key_Return);
        tryCompare(f.page.grid, "count", 130);
        tryVerify(() => !f.page.rest.visible && f.page.grid.tileAt(99)?.activeFocus);
    }

    // ---- Podcasts ----

    function test_the_start_page_of_the_podcasts_plays_what_follows() {
        const f = open(podcastsHomeComponent, {
            "GET /api/user/continue-listening/episodes": paged([episode("next", { isNext: true })]),
            "GET /api/podcasts/episodes": paged([episode("pier")]),
            "GET /api/podcasts/shows": paged([show()])
        });
        tryVerify(() => f.page.rowAt(0)?.tileAt(0)?.activeFocus);
        compare(screenReader.read(focused()).name, "The Old Pier, Harbour Talk, Up next, 58 min");
        press(Qt.Key_Down, Qt.Key_Return);
        compare(f.started, [{ item: "pier" }]);
        const shows = spy(f.page, "showOpened");
        press(Qt.Key_Down, Qt.Key_Return);
        compare(shows.signalArguments[0][0], "talk");
    }

    function test_a_show_plays_its_episodes_and_changes_their_order() {
        const f = open(showComponent, {
            "GET /api/podcasts/shows/talk": show(),
            "GET /api/podcasts/shows/talk/episodes": paged([episode("c", { season: 2, title: "Third", listening: at(1740000) }), episode("b", { season: 1, title: "Second" }),
                episode("a", { season: 1, title: "First", listening: { position: null, finishedAt: "2026-12-29T10:00:00Z", speed: null, updatedAt: null } })]),
            "PUT /api/podcasts/shows/talk/order": {}
        });
        const page = f.page;
        tryVerify(() => page.list.hasFocus);
        compare(screenReader.read(focused()).name, "Third, 28 Dec 2026 · Episode 7 · 29 min left");
        // The name of the season between the two takes no focus.
        press(Qt.Key_Down);
        compare(focused().title, "Second");
        press(Qt.Key_Down);
        compare(screenReader.read(focused()).name, "First, 28 Dec 2026 · Episode 7 · Finished");
        press(Qt.Key_Return);
        compare(f.started, [{ item: "a" }]);
        press(Qt.Key_Left);
        verify(page.orderButton.activeFocus);
        compare(screenReader.read(page.orderButton).name, "Order: Newest first");
        change(f, { "GET /api/podcasts/shows/talk": show({ choice: { oldestFirst: true, speed: null } }) });
        press(Qt.Key_Return);
        compare(calls(f, "PUT")[0].body, { oldestFirst: true });
        tryCompare(page.orderButton, "text", "Oldest first");
        verify(page.orderButton.activeFocus);
        press(Qt.Key_Right);
        compare(focused().title, "First");
    }

    function test_a_show_without_episodes_has_something_to_press() {
        const f = open(showComponent, { "GET /api/podcasts/shows/talk": show(), "GET /api/podcasts/shows/talk/episodes": paged([]) });
        tryVerify(() => f.page.orderButton.activeFocus);
        tryCompare(f.page.episodesState, "state", "emptyHome");
        compare(f.page.episodesState.headingText.text, "This podcast has no episodes");
        press(Qt.Key_Right);
        verify(f.page.episodesState.retryButton.activeFocus);
        press(Qt.Key_Left);
        verify(f.page.orderButton.activeFocus);
        press(Qt.Key_Right);
        change(f, { "GET /api/podcasts/shows/talk/episodes": paged([episode("one")]) });
        press(Qt.Key_Return);
        tryVerify(() => f.page.list.hasFocus);
    }

    readonly property var heard: ({ position: null, finishedAt: "2026-12-29T10:00:00Z", speed: null, updatedAt: null })

    /** The page of a show with these episodes, and the focus on the first. */
    function openShow(episodes, routes, properties) {
        const f = open(showComponent, Object.assign({ "GET /api/podcasts/shows/talk": show(), "GET /api/podcasts/shows/talk/episodes": paged(episodes) }, routes || {}), properties);
        tryVerify(() => f.page.list.hasFocus);
        return f;
    }

    function test_an_episode_is_marked_as_finished_and_as_not_finished() {
        const f = openShow([episode("b", { title: "Second", listening: at(1740000) }), episode("a", { title: "First" })], {
            "PUT /api/podcasts/episodes/b/finished": {}, "PUT /api/podcasts/episodes/a/finished": {}
        });
        const row = focused(), mark = f.page.list.rowAt(0).markButton;
        compare(row.title, "Second");
        // Whoever stands on the row sees that there is something beside it, and the other rows are quiet.
        verify(mark.visible && !f.page.list.rowAt(1).markButton.visible);
        press(Qt.Key_Right);
        verify(mark.activeFocus);
        compare(screenReader.read(mark).name, "Mark as finished");
        compare(screenReader.read(mark).description, "Second");
        change(f, { "GET /api/podcasts/shows/talk/episodes": paged([episode("b", { title: "Second", listening: testCase.heard }), episode("a", { title: "First" })]) });
        press(Qt.Key_Return);
        compare(calls(f, "PUT").map(call => [call.path, call.body]), [["/api/podcasts/episodes/b/finished", { finished: true }]]);
        tryCompare(row, "subtitle", "28 Dec 2026 · Episode 7 · Finished");
        verify(mark.activeFocus);
        compare(screenReader.read(mark).name, "Mark as not finished");
        press(Qt.Key_Return);
        compare(calls(f, "PUT")[1].body, { finished: false });

        // Down leads to the mark of the next episode, and Left back to the episode and out of the list.
        press(Qt.Key_Down);
        compare(screenReader.read(focused()).description, "First");
        press(Qt.Key_Down, Qt.Key_Right);
        compare(screenReader.read(focused()).description, "First");
        press(Qt.Key_Left);
        compare(focused().title, "First");
        press(Qt.Key_Up);
        compare(focused().title, "Second");
        press(Qt.Key_Left);
        verify(f.page.orderButton.activeFocus);
        compare(f.started, []);
    }

    function test_a_refused_mark_says_why_and_keeps_the_focus() {
        const f = openShow([episode("a", { title: "First" })], { "PUT /api/podcasts/episodes/a/finished": { ok: false, status: 500, data: null, error: "" } });
        press(Qt.Key_Right, Qt.Key_Return);
        tryCompare(f.page.refusalText, "text", "Could not mark the episode as finished. Try again.");
        verify(f.page.refusalText.visible && f.page.list.rowAt(0).markButton.activeFocus);
        change(f, { "PUT /api/podcasts/episodes/a/finished": {} });
        press(Qt.Key_Return);
        tryCompare(f.page.refusalText, "visible", false);
    }

    function test_a_marked_episode_that_goes_leaves_the_focus_on_its_neighbour() {
        const f = openShow([episode("b", { title: "Second" }), episode("a", { title: "First" })], { "PUT /api/podcasts/episodes/b/finished": {} });
        change(f, { "GET /api/podcasts/shows/talk/episodes": paged([episode("a", { title: "First" })]) });
        press(Qt.Key_Right, Qt.Key_Return);
        tryVerify(() => f.page.entries.length === 1);
        tryVerify(() => focused()?.title === "First");
    }

    function test_the_page_of_a_show_fits_the_screen_data() {
        return [{ tag: "16:9", width: 1412 }, { tag: "16:10", width: 1220 }, { tag: "4:3", width: 932 }];
    }

    function test_the_page_of_a_show_fits_the_screen(data) {
        const failing = query => query.page === 2 ? { ok: false, status: 500, data: null, error: "" } : paged([episode("a", { listening: testCase.heard })], { last_page: 2 });
        const f = openShow([], { "GET /api/podcasts/shows/talk/episodes": failing }, { width: data.width });
        const page = f.page, row = page.list.rowAt(0), title = focused().titleText;
        tryVerify(() => page.rest.visible);
        verify(!title.truncated);
        press(Qt.Key_Right);
        waitForRendering(page);
        const right = item => item.mapToItem(page, item.width, 0).x;
        verify(right(row.markButton.focusRing) <= page.width);
        verify(!page.orderButton.text.truncated && right(page.orderButton) < page.list.x);
        verify(!page.rest.label.truncated && right(page.rest.button) <= page.width);
        verify(page.rest.mapToItem(page, 0, page.rest.height).y <= page.height + 0.5);
    }

    function test_episodes_that_break_off_can_be_asked_for_again() {
        const part = (from, count) => Array.from({ length: count }, (_, index) => episode("e" + (from + index), { title: "Episode " + (from + index), season: 1 }));
        const first = paged(part(0, 50), { last_page: 2, total: 60 });
        const f = open(showComponent, {
            "GET /api/podcasts/shows/talk": show(),
            "GET /api/podcasts/shows/talk/episodes": query => query.page === 2 ? { ok: false, status: 500, error: "Try later.", data: null } : first
        });
        const page = f.page;
        tryVerify(() => page.list.hasFocus);
        verify(!page.rest.visible);
        // The name of the season is a row too.
        page.list.focusRow(50);
        tryVerify(() => page.rest.visible);
        compare(page.rest.label.text, "This is not all of it. Try later.");
        compare(focused().title, "Episode 49");
        tryVerify(() => focused().mapToItem(page, 0, focused().height).y <= page.rest.y);
        press(Qt.Key_Down);
        verify(page.rest.button.activeFocus);
        press(Qt.Key_Left);
        verify(page.orderButton.activeFocus);
        press(Qt.Key_Right);
        compare(focused().title, "Episode 49");
        press(Qt.Key_Down);
        change(f, { "GET /api/podcasts/shows/talk/episodes": query => query.page === 2 ? paged(part(50, 10), { current_page: 2, last_page: 2, total: 60 }) : first });
        press(Qt.Key_Return);
        tryCompare(page.entries, "length", 61);
        tryVerify(() => !page.rest.visible && focused()?.title === "Episode 49");
        press(Qt.Key_Down);
        compare(focused().title, "Episode 50");
    }

    // ---- Radio ----

    readonly property var countries: [{ code: "DK", name: "Denmark", station_count: 217 }, { code: "NO", name: "Norway", station_count: 186 }, { code: "DE", name: "Germany", station_count: 217 }]
    readonly property var danish: ({ countryCode: "DK", sourceId: "s", lastSyncedAt: "2026-12-29T10:00:00Z" })
    readonly property var norwegian: ({ countryCode: "NO", sourceId: "s", lastSyncedAt: null })

    function radio(subscriptions, starred, stations) {
        return {
            "GET /api/radio/countries": testCase.countries,
            "GET /api/radio/subscriptions": subscriptions,
            "GET /api/radio/starred": starred.map(id => ({ stationId: id })),
            "GET /api/radio/stations": query => {
                const known = [].concat(...Object.values(stations));
                const rows = query.publicIds ? known.filter(one => query.publicIds.split(",").includes(one.publicId)) : stations[query.country] || [];
                return { ok: true, status: 200, error: "", data: { data: rows.slice(query.offset, query.offset + query.limit), meta: { total: rows.length } } };
            }
        };
    }

    function test_the_radio_has_the_starred_stations_and_those_of_each_country() {
        const stations = { DK: [station("kysten", "Radio Kysten"), station("amager", "Station Amager", { streams: [] })] };
        const player = createTemporaryObject(radioPlayerComponent, testCase);
        const f = open(radioComponent, radio([testCase.danish, testCase.norwegian], ["kysten"], stations), { radio: player });
        const page = f.page;
        tryCompare(page.rowRepeater, "count", 2);
        tryVerify(() => page.rowAt(0).tileAt(0)?.activeFocus);
        compare(page.rows.map(row => row.title), ["Starred", "Denmark"]);
        compare(screenReader.read(focused()).name, "Radio Kysten, Denmark · Jazz");
        tryCompare(page, "note", "Your server is fetching the stations of Norway. They appear here when they are there.");

        press(Qt.Key_Return);
        compare(player.asked, ["kysten"]);
        compare(screenReader.read(page.rowAt(0).tileAt(0)).description, "Playing");
        verify(page.rowAt(0).tileAt(0).activeFocus);

        press(Qt.Key_Down, Qt.Key_Right, Qt.Key_Return);
        compare(page.errorMessage, "Station Amager has no streams.");
        player.state = "failed";
        compare(page.errorMessage, "Radio Kysten cannot be played now.");
        press(Qt.Key_Up, Qt.Key_Up);
        verify(page.retryButton.activeFocus);
        press(Qt.Key_Return);
        compare(player.asked, ["kysten", "amager", "kysten"]);
        compare(page.errorMessage, "");
    }

    function test_a_country_with_many_stations_is_read_in_parts() {
        const many = Array.from({ length: 450 }, (_, index) => station("s" + index, "Station " + index));
        const f = open(radioComponent, radio([testCase.danish], [], { DK: many }));
        tryVerify(() => f.page.rowAt(0)?.tileAt(0)?.activeFocus);
        compare(f.page.rowAt(0).count, 200);
        f.page.rowAt(0).focusItem(190);
        tryCompare(f.page.rowAt(0), "count", 400);
        compare(focused().title, "Station 190");
    }

    function test_stations_that_break_off_can_be_asked_for_again() {
        const many = Array.from({ length: 230 }, (_, index) => station("s" + index, "Station " + index));
        const routes = radio([testCase.danish], [], { DK: many }), whole = routes["GET /api/radio/stations"];
        const f = open(radioComponent, Object.assign({}, routes, {
            "GET /api/radio/stations": query => query.offset > 0 ? { ok: false, status: 500, error: "Try later.", data: null } : whole(query)
        }));
        tryVerify(() => f.page.rowAt(0)?.tileAt(0)?.activeFocus);
        const row = f.page.rowAt(0);
        compare(row.count, 200);
        verify(!row.hasRest);
        row.focusItem(199);
        tryVerify(() => row.hasRest);
        verify(!f.page.showsProblem, "the stations that are there stay without a word above them");
        press(Qt.Key_Right);
        verify(row.restTile.activeFocus);
        compare(screenReader.read(focused()).name, "Try again");
        compare(screenReader.read(focused()).description, "This is not all of it. Try later.");
        // It stands after the last station, whole and on the screen.
        const left = item => item.parent.mapToItem(f.page, item.x, 0).x;
        tryVerify(() => left(row.restTile) + row.restTile.width <= f.page.width);
        compare(left(row.restTile) - left(row.tileAt(199)), row.step);
        verify(!row.restTile.label.truncated);
        press(Qt.Key_Left);
        compare(focused().title, "Station 199");
        press(Qt.Key_Right, Qt.Key_Right);
        verify(row.restTile.activeFocus);

        // Another failure leaves it there, with the focus.
        f.server.hold = true;
        press(Qt.Key_Return);
        tryCompare(row, "rest", "Loading the rest…");
        verify(row.restTile.activeFocus);
        f.server.release();
        tryCompare(row, "rest", "This is not all of it. Try later.");
        verify(row.restTile.activeFocus);

        change(f, routes);
        press(Qt.Key_Return);
        tryCompare(row, "count", 230);
        tryVerify(() => !row.hasRest);
        compare(focused().title, "Station 200", "the first of those that were missing");
    }

    function test_stations_that_come_by_themselves_take_the_focus_from_nothing() {
        const many = Array.from({ length: 230 }, (_, index) => station("s" + index, "Station " + index));
        const routes = radio([testCase.danish], [], { DK: many }), whole = routes["GET /api/radio/stations"];
        const f = open(radioComponent, Object.assign({}, routes, {
            "GET /api/radio/stations": query => query.offset > 0 ? { ok: false, status: 503, error: "Try later.", data: null } : whole(query)
        }));
        tryVerify(() => f.page.rowAt(0)?.tileAt(0)?.activeFocus);
        const row = f.page.rowAt(0);
        row.focusItem(199);
        tryVerify(() => row.hasRest);
        change(f, routes);
        tryCompare(row, "count", 230, 15000);
        tryVerify(() => !row.hasRest);
        compare(focused().title, "Station 199");
    }

    function test_a_radio_without_countries_leads_to_them() {
        const f = open(radioComponent, radio([], [], {}));
        tryVerify(() => f.page.stateView.actionButton.activeFocus);
        compare(f.page.stateView.headingText.text, "Choose a country");
        const ways = spy(f.page, "wayOpened");
        press(Qt.Key_Return);
        compare(ways.signalArguments[0][0], "countries");
    }

    function test_a_country_is_chosen_and_stays_where_it_was() {
        const f = open(countriesComponent, Object.assign(radio([testCase.danish], [], {}), { "POST /api/radio/subscriptions": {}, "DELETE /api/radio/subscriptions/DK": {} }));
        const page = f.page;
        const names = () => page.shown.map(country => country.name);
        tryVerify(() => page.keyboard.activeFocus);
        compare(names(), ["Denmark", "Germany", "Norway"]);
        press(Qt.Key_Right, Qt.Key_Right, Qt.Key_Right, Qt.Key_Right, Qt.Key_Right, Qt.Key_Right);
        verify(page.list.hasFocus);
        page.list.focusRow(2);
        compare(screenReader.read(focused()).name, "Norway, 186 stations");
        change(f, { "GET /api/radio/subscriptions": [testCase.danish, testCase.norwegian] });
        press(Qt.Key_Return);
        compare(calls(f, "POST")[0].body, { countryCode: "NO" });
        tryVerify(() => page.list.rowAt(2).country.subscribed);
        compare(names(), ["Denmark", "Germany", "Norway"]);
        verify(page.list.rowAt(2).activeFocus);

        page.list.focusRow(0);
        press(Qt.Key_Return);
        compare(calls(f, "DELETE")[0].body, { sourceId: "s" });

        page.keyboard.text = "nor";
        compare(names(), ["Norway"]);
        page.keyboard.text = "xx";
        compare(names(), []);
    }

    // ---- What plays ----

    readonly property var spokenState: ({
        open: true, rate: 1.25, slowest: 0.5, fastest: 3, skipBack: 15, skipForward: 30, sleep: null, sleepMinutes: [15, 30, 45, 60], canReturnToMusic: false,
        chapters: Array.from({ length: 40 }, (_, index) => ({ name: "Part " + (index + 1), start: index * 900, length: 900 }))
    })
    readonly property var playingBook: ({
        kind: "spoken", id: "keeper", title: "The Lighthouse Keeper", subtitle: "Ellen Winther", episode: false, chapter: "Part 21", chapterIndex: 20, chapterStart: 18000,
        chapterLength: 900, duration: 36000, playing: true, canSkip: true, canSeek: true, message: "", artworkUrl: ""
    })

    function openPlaying(nowPlaying, state, routes) {
        const f = connect(routes || {});
        f.calls = [];
        for (const name of ["skipBack", "skipForward", "playChapter", "setRate", "sleepAfter", "sleepAtChapterEnd", "stayAwake", "returnToMusic"]) {
            f.client.provide("spoken." + name, given => { f.calls.push([name, ...Object.values(given)]); return {}; });
        }
        f.client.provideState("spoken", state || testCase.spokenState);
        f.controller = createTemporaryObject(controllerComponent, testCase, { memberClient: f.client, nowPlaying: nowPlaying, playingPosition: 18090 });
        f.page = createTemporaryObject(playingComponent, testCase.Window.window.contentItem, { controller: f.controller, width: 1412, height: 972 });
        f.page.nowPlaying = Qt.binding(() => f.controller.nowPlaying);
        f.page.focusInitial();
        f.screen = f.page.screen;
        waitForRendering(f.page);
        return f;
    }

    function test_a_book_shows_its_chapter_and_is_steered() {
        const f = openPlaying(testCase.playingBook);
        const screen = f.screen;
        verify(screen.playButton.activeFocus);
        compare([screen.titleText.text, screen.subtitleText.text, screen.chapterText.text], ["The Lighthouse Keeper", "Ellen Winther", "Part 21"]);
        compare([screen.seekBar.positionText, screen.seekBar.durationText], ["1:30", "15:00"]);
        compare(screen.wholeText.text, "5:01:30 of 10:00:00");
        tryCompare(screen, "rateText", "1.25×");
        press(Qt.Key_Return, Qt.Key_Left);
        compare(screenReader.read(focused()).name, "Back 15 seconds");
        press(Qt.Key_Return, Qt.Key_Left, Qt.Key_Return);
        press(Qt.Key_Right, Qt.Key_Right, Qt.Key_Right, Qt.Key_Return, Qt.Key_Right, Qt.Key_Return);
        compare(f.controller.calls, ["toggle", "previous", "next"]);
        compare(f.calls, [["skipBack"], ["skipForward"]]);

        press(Qt.Key_Up);
        verify(screen.seekBar.activeFocus);
        press(Qt.Key_Right);
        compare(f.controller.calls[3], "seek 18100");
        press(Qt.Key_Return);
        compare(f.controller.calls[4], "toggle");
    }

    function test_the_chapters_open_at_the_one_that_plays_and_back_closes_them() {
        const f = openPlaying(testCase.playingBook);
        const screen = f.screen;
        tryVerify(() => screen.chapterList.chapters.length === 40);
        press(Qt.Key_Down, Qt.Key_Left, Qt.Key_Left);
        verify(screen.chaptersButton.activeFocus);
        press(Qt.Key_Return);
        compare(screenReader.read(focused()).name, "21, Part 21, 5:00:00");
        press(Qt.Key_Down, Qt.Key_Return);
        compare(f.calls, [["playChapter", 21]]);
        press(Qt.Key_Escape);
        verify(screen.chaptersButton.activeFocus);
        verify(!screen.chapterList.visible);
    }

    function test_the_speed_and_the_sleep_timer_are_chosen() {
        const f = openPlaying(testCase.playingBook);
        const screen = f.screen;
        tryCompare(screen, "rateText", "1.25×");
        screen.speedButton.forceActiveFocus();
        compare(screenReader.read(screen.speedButton).name, "Speed: 1.25×");
        press(Qt.Key_Return);
        compare(focused().text, "1.25×");
        press(Qt.Key_Right, Qt.Key_Return);
        compare(f.calls, [["setRate", 1.5]]);
        screen.speeds.controls()[1].forceActiveFocus();
        press(Qt.Key_Return);
        fuzzyCompare(f.calls[1][1], 1.3, 0.001);
        press(Qt.Key_Escape);
        verify(screen.speedButton.activeFocus);

        press(Qt.Key_Right, Qt.Key_Return);
        compare(focused().text, "Off");
        // The arrow keys go by the places of the buttons, which they have from the next frame on.
        waitForPolish(screen.sleepTimes);
        press(Qt.Key_Right, Qt.Key_Return);
        compare(f.calls[2], ["sleepAfter", 15]);
        verify(screen.sleepButton.activeFocus);
        f.client.provideState("spoken", Object.assign({}, testCase.spokenState, { sleep: { minutes: 15, minutesLeft: 12 } }));
        tryCompare(screen.sleepButton, "text", "12 min");
        compare(screenReader.read(screen.sleepButton).name, "Sleep timer: 12 minutes left");
        press(Qt.Key_Return);
        compare(focused().text, "15 minutes");
    }

    function test_what_opens_below_the_buttons_is_seen_whole_data() {
        const long = "The Lighthouse Keeper and the Long Winter of the Northern Islands";
        const timers = { none: null, "end of chapter": { minutes: null, minutesLeft: 0 }, minutes: { minutes: 45, minutesLeft: 44 } };
        const rows = [];
        for (const width of [1412, 2052, 1220, 932]) {
            for (const title of ["The Lighthouse Keeper", long]) {
                for (const timer in timers) {
                    rows.push({ tag: [width, title === long ? "long" : "short", timer].join(", "), width: width, title: title, music: title === long || timer !== "none", sleep: timers[timer] });
                }
            }
        }
        return rows;
    }

    function test_what_opens_below_the_buttons_is_seen_whole(data) {
        const f = openPlaying(Object.assign({}, testCase.playingBook, { title: data.title }),
            Object.assign({}, testCase.spokenState, { canReturnToMusic: data.music, sleep: data.sleep }));
        f.page.width = data.width;
        f.page.engine = createTemporaryObject(engineComponent, testCase);
        const screen = f.screen;
        tryVerify(() => screen.volumeButton.visible && screen.musicButton.visible === data.music);
        waitForRendering(f.page);
        const boxOf = item => item.mapToItem(f.page, 0, 0, item.width, item.height);
        const isWhole = item => {
            const box = boxOf(item);
            return box.y >= 0 && box.y + box.height <= f.page.height + 0.5 && box.x >= 0 && box.x + box.width <= f.page.width + 0.5;
        };
        const buttons = screen.controls().filter(control => control.visible);
        compare(buttons.length, data.music ? 11 : 10);
        for (const button of buttons) verify(isWhole(button), button.objectName + " " + boxOf(button));

        for (const part of ["speed", "sleep"]) {
            const tool = screen.toolOf(part);
            tool.forceActiveFocus();
            press(Qt.Key_Return);
            const controls = (part === "speed" ? screen.speeds : screen.sleepTimes).controls();
            verify(controls.some(control => control.activeFocus));
            tryVerify(() => controls.every(isWhole), 1000, part + " " + controls.map(boxOf).join(" "));
            press(Qt.Key_Escape);
            verify(tool.activeFocus);
            tryVerify(() => isWhole(tool) && isWhole(screen.titleText));
        }
        screen.chaptersButton.forceActiveFocus();
        press(Qt.Key_Return);
        verify(screen.chapterList.hasFocus);
        tryVerify(() => isWhole(focused()) && boxOf(screen.chapterList).y + 5 * screen.chapterList.step <= f.page.height, 1000, "five chapters are seen");
        for (let i = 0; i < 19; ++i) press(Qt.Key_Down);
        tryVerify(() => isWhole(focused()));
        compare(focused().title, "Part 40");
    }

    function test_an_episode_without_chapters_has_the_place_in_the_whole_of_it() {
        const f = openPlaying(Object.assign({}, testCase.playingBook, { episode: true, chapter: "", chapterStart: 0, chapterLength: 3480, duration: 3480, canSkip: false }),
            Object.assign({}, testCase.spokenState, { chapters: [], canReturnToMusic: true }));
        f.controller.playingPosition = 62;
        const screen = f.screen;
        compare([screen.seekBar.positionText, screen.seekBar.durationText], ["1:02", "58:00"]);
        verify(!screen.wholeText.visible && !screen.chapterText.visible && !screen.chaptersButton.visible);
        tryVerify(() => screen.musicButton.visible);
        screen.musicButton.forceActiveFocus();
        press(Qt.Key_Return);
        compare(f.calls, [["returnToMusic"]]);
    }

    function test_a_station_is_starred_and_has_no_place() {
        const stations = { DK: [station("kysten", "Radio Kysten")] };
        const f = openPlaying({ kind: "station", id: "radio:kysten", title: "Radio Kysten", subtitle: "Denmark · Jazz", live: true, playing: true, message: "" }, {},
            Object.assign(radio([testCase.danish], [], stations), { "POST /api/radio/starred": {} }));
        const screen = f.screen;
        verify(screen.playButton.activeFocus);
        verify(!screen.seekBar.visible && !screen.speedButton.visible);
        compare([screen.subtitleText.text, screen.chapterText.text], ["Denmark · Jazz", "Live"]);
        press(Qt.Key_Down);
        compare(screenReader.read(focused()).name, "Add to starred");
        change(f, { "GET /api/radio/starred": [{ stationId: "kysten" }] });
        press(Qt.Key_Return);
        compare(calls(f, "POST")[0].body, { stationId: "kysten" });
        tryCompare(screen.starButton, "text", "Remove from starred");
    }

    function test_another_kind_takes_the_place_of_the_page_with_the_focus() {
        const f = openPlaying(testCase.playingBook);
        f.controller.nowPlaying = { kind: "song", id: "song-1", title: "One", subtitle: "ABBA", playing: true };
        compare(f.page.screen.objectName, "songPlayingScreen");
        tryVerify(() => f.page.screen.activeFocus);
        f.controller.nowPlaying = testCase.playingBook;
        tryVerify(() => f.page.screen.playButton.activeFocus);
    }

    // ---- An episode whose file the server gets ----

    readonly property var awaitedEpisode: ({
        kind: "spoken", id: "pier", title: "The Old Pier", subtitle: "Harbour Talk", episode: true, chapter: "", chapterIndex: 0, chapterStart: 0, chapterLength: 0,
        duration: 0, playing: true, preparing: true, canSkip: false, canSeek: false, message: "", artworkUrl: ""
    })

    function gettingState(over) {
        return Object.assign({}, testCase.spokenState, { open: false, chapters: [], getting: Object.assign({
            item: "pier", title: "The Old Pier", show: "Harbour Talk", coverUrl: "", percent: 42, failed: false,
            message: "Getting the episode…", text: "Getting the episode… 42\u00a0%"
        }, over || {}) });
    }

    function test_the_page_of_what_plays_shows_the_wait_for_an_episode() {
        screenReader.spoken();
        const f = openPlaying(testCase.awaitedEpisode, gettingState());
        const screen = f.screen;
        compare([screen.titleText.text, screen.subtitleText.text], ["The Old Pier", "Getting the episode… 42\u00a0%"]);
        verify(screen.playButton.activeFocus);
        verify(!screen.seekBar.visible && !screen.speedButton.visible && !screen.sleepButton.visible);
        wait(0);
        compare(screenReader.spoken(), ["Getting the episode…"]);
        // The percentage is not read out.
        f.client.provideState("spoken", gettingState({ percent: 60, text: "Getting the episode… 60\u00a0%" }));
        tryCompare(screen.subtitleText, "text", "Getting the episode… 60\u00a0%");
        compare(screenReader.spoken(), []);

        const sentence = "The publisher's server is too slow.";
        f.controller.nowPlaying = Object.assign({}, testCase.awaitedEpisode, { playing: false, preparing: false, message: sentence });
        f.client.provideState("spoken", gettingState({ failed: true, percent: null, message: sentence, text: sentence }));
        tryCompare(screen.problemText, "text", sentence);
        compare(screen.subtitleText.text, "Harbour Talk");
        compare(screenReader.read(focused()).name, "Try again");
        verify(screen.playButton.width >= screen.playButton.implicitWidth);
        press(Qt.Key_Return);
        compare(f.controller.calls, ["toggle"]);

        // Its file is there.
        f.controller.nowPlaying = Object.assign({}, testCase.awaitedEpisode, { preparing: false, duration: 3480, chapterLength: 3480, canSeek: true });
        f.client.provideState("spoken", Object.assign({}, testCase.spokenState, { chapters: [] }));
        tryVerify(() => screen.seekBar.visible && screen.speedButton.visible);
        verify(screen.playButton.activeFocus);
        compare(screen.playButton.text, "Pause");
    }

    function test_back_ends_the_wait_for_an_episode_with_the_page_data() {
        return [{ tag: "Back", key: Qt.Key_Back }, { tag: "Escape", key: Qt.Key_Escape }, { tag: "Backspace", key: Qt.Key_Backspace }];
    }

    function test_back_ends_the_wait_for_an_episode_with_the_page(data) {
        const f = connect({
            "GET /api/user/continue-listening/episodes": paged([episode("next", { isNext: true, hasFile: false })]),
            "GET /api/podcasts/episodes": paged([episode("pier", { hasFile: false })]), "GET /api/podcasts/shows": paged([show()])
        });
        let ended = 0;
        f.client.provide("spoken.stopGetting", () => { ++ended; return {}; });
        f.client.provideState("spoken", gettingState());
        f.controller = createTemporaryObject(controllerComponent, testCase, { memberClient: f.client });
        const workspace = createTemporaryObject(workspaceComponent, testCase.Window.window.contentItem, { controller: f.controller, width: 1412, height: 972 });
        verify(workspace.handleRailEntry("podcasts"));
        workspace.focusInitial();
        const stack = workspace.listeningStack;
        tryVerify(() => stack.currentScreen.rowAt(0)?.tileAt(0)?.activeFocus);
        const tile = focused();
        f.controller.nowPlaying = testCase.awaitedEpisode;
        // The next episode of a show: the start has its answer when the wait begins.
        press(Qt.Key_Return);
        compare(f.started, [{ item: "next" }]);
        tryVerify(() => workspace.nowPlayingOpen && stack.currentScreen.screen.activeFocus);
        press(data.key);
        compare(ended, 1);
        compare(stack.depth, 1);
        verify(tile.activeFocus);
        press(data.key);
        compare(ended, 1);
    }

    // ---- The way between the pages ----

    function test_backspace_leaves_the_page_of_what_plays_data() {
        return [
            { tag: "a book", playing: testCase.playingBook },
            { tag: "a station", playing: { kind: "station", id: "radio:kysten", title: "Radio Kysten", live: true, playing: true, message: "" } },
            { tag: "a song", playing: { kind: "song", id: "song-1", title: "One", subtitle: "Lily Broberg", playing: true, canSkip: true, canSeek: true, duration: 100 } }
        ];
    }

    function test_backspace_leaves_the_page_of_what_plays(data) {
        const f = connect(testCase.books);
        f.client.provideState("spoken", testCase.spokenState);
        f.controller = createTemporaryObject(controllerComponent, testCase, { memberClient: f.client, nowPlaying: data.playing });
        const workspace = createTemporaryObject(workspaceComponent, testCase.Window.window.contentItem, { controller: f.controller, width: 1412, height: 972 });
        verify(workspace.handleRailEntry("audiobooks"));
        workspace.focusInitial();
        const stack = workspace.listeningStack;
        tryVerify(() => stack.currentScreen.rowAt(0)?.tileAt(0)?.activeFocus);
        const tile = focused();
        workspace.showNowPlaying();
        tryVerify(() => workspace.nowPlayingOpen && stack.currentScreen.screen.activeFocus);
        if (data.playing.kind === "spoken") {
            const button = stack.currentScreen.screen.speedButton;
            button.forceActiveFocus();
            press(Qt.Key_Return, Qt.Key_Backspace);
            compare(stack.depth, 2, "first it closes what is open");
            verify(button.activeFocus);
        }
        press(Qt.Key_Backspace);
        compare(stack.depth, 1);
        verify(tile.activeFocus);
        press(Qt.Key_Backspace);
        compare(stack.depth, 1, "elsewhere it does nothing");
        verify(tile.activeFocus);
    }

    function test_back_leads_from_what_plays_to_the_page_and_its_focus() {
        const f = connect(Object.assign({}, testCase.books, { "GET /api/audiobooks/bell": detail("bell") }));
        f.client.provideState("spoken", testCase.spokenState);
        f.controller = createTemporaryObject(controllerComponent, testCase, { memberClient: f.client });
        const workspace = createTemporaryObject(workspaceComponent, testCase.Window.window.contentItem, { controller: f.controller, width: 1412, height: 972 });
        verify(workspace.handleRailEntry("audiobooks"));
        workspace.focusInitial();
        const stack = workspace.listeningStack;
        tryVerify(() => stack.currentScreen.rowAt(0)?.tileAt(0)?.activeFocus);
        verify(!workspace.canGoBack);
        press(Qt.Key_Down, Qt.Key_Right, Qt.Key_Return);
        compare(stack.currentScreen.objectName, "audiobookScreen");
        tryVerify(() => stack.currentScreen.playButton.activeFocus);
        verify(workspace.canGoBack);
        f.controller.nowPlaying = testCase.playingBook;
        press(Qt.Key_Return);
        tryVerify(() => workspace.nowPlayingOpen);
        verify(stack.currentScreen.screen.playButton.activeFocus);
        workspace.showNowPlaying();
        compare(stack.depth, 3);
        press(Qt.Key_Escape);
        verify(stack.currentScreen.playButton.activeFocus);
        press(Qt.Key_Escape);
        compare(focused().title, "The Bell");
        const left = spy(workspace, "backToRailRequested");
        press(Qt.Key_Escape);
        compare(left.count, 1);

        verify(workspace.handleRailEntry("radio"));
        compare(stack.currentScreen.objectName, "radioHomeScreen");
        verify(workspace.handleRailEntry("podcasts"));
        compare(stack.currentScreen.objectName, "podcastsHomeScreen");
        compare(stack.depth, 1);
    }
}
