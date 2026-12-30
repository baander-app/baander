import QtQuick
import QtQuick.Window
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** The pages of audiobooks and the corrections, over the client core and a server of the test. */
TestCase {
    id: testCase
    name: "DesktopAudiobooks"
    when: windowShown
    width: 1440
    height: 900

    ScreenReader { id: screenReader }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: serverComponent; FakeServer {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: homeComponent; AudiobooksHomePage {} }
    Component { id: booksComponent; AudiobooksPage {} }
    Component { id: groupsComponent; AudiobookGroupsPage {} }
    Component { id: groupComponent; AudiobookGroupPage {} }
    Component { id: bookComponent; AudiobookPage {} }
    Component { id: detailsComponent; AudiobookDetails { width: 336; height: 1400 } }
    Component { id: reviewComponent; AudiobookReviewSection { width: 560 } }
    Component { id: searchComponent; SearchPage {} }
    Component { id: speedComponent; SettingsSpeechSpeed { width: 500 } }
    Component { id: storeComponent; SettingsController {} }
    Component { id: hostComponent; Item { width: 1440; height: 900 } }
    Component { id: shellComponent; DesktopShell {} }

    /** What the pages ask of the application. */
    Component {
        id: controllerComponent
        QtObject {
            property var nowPlaying: ({ kind: "", id: "", playing: false })
            property int toggled: 0
            function togglePlaying() { toggled += 1; }
        }
    }

    /** Takes the selections of the cards, as the shell does. */
    Component {
        id: panelComponent
        QtObject {
            id: panel
            property var router: null
            property var toasts: []
            property QtObject contextPanel: QtObject {
                property QtObject details: QtObject {
                    property string kind: ""
                    property string publicId: ""
                }
            }
            function selectItem(kind, publicId) {
                contextPanel.details.kind = kind;
                contextPanel.details.publicId = publicId;
            }
            function notify(text) { panel.toasts = panel.toasts.concat([text]); }
        }
    }

    /** The client that pages find under its name in the application. */
    property var desktopClient: null

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function cleanup() {
        DesktopSelection.host = null;
        DesktopSelection.clicked = null;
        DesktopToasts.host = null;
    }

    // ---- What the server says ----

    function book(id, over) {
        return Object.assign({
            publicId: id, title: "The Lighthouse Keeper", subtitle: null, authors: ["Ellen Winther"], narrators: ["Helle Virkner"], series: "Tides", seriesPlace: "2",
            year: 2019, durationMs: 36000000, coverUrl: null, available: true, libraryPublicId: "shelf",
            listening: { position: null, finishedAt: null, speed: null, updatedAt: null }
        }, over || {});
    }

    function at(milliseconds) {
        return { position: { file: "f1", offsetMs: 0, timeMs: milliseconds }, finishedAt: null, speed: null, updatedAt: "2026-12-29T10:00:00Z" };
    }

    readonly property var finished: ({ position: null, finishedAt: "2026-12-29T10:00:00Z", speed: null, updatedAt: null })

    /** A book of forty chapters of a quarter of an hour. */
    function detail(id, over) {
        return Object.assign(book(id), {
            publisher: "Harbour Press", description: "A keeper hears a bell.\n\nNobody rings it.", files: [{ publicId: "f1", startMs: 0, durationMs: 36000000 }],
            chapters: Array.from({ length: 40 }, (_, index) => ({ title: index === 1 ? null : "Part " + (index + 1), startMs: index * 900000, endMs: (index + 1) * 900000 }))
        }, over || {});
    }

    function file(id, over) {
        return Object.assign({ publicId: id, path: "Ellen Winther/The Lighthouse Keeper/" + id + ".mp3", size: 1048576, durationMs: 3600000, position: null,
            condition: "readable", available: true }, over || {});
    }

    function administered(id, files, over) {
        return Object.assign(detail(id), { asin: null, isbn: null, corrected: [], files: files || [file("01"), file("02"), file("03"), file("04")] }, over || {});
    }

    function group(name, count, authors) { return { name: name, bookCount: count, coverUrl: null, authors: authors || [] }; }

    function paged(rows, over) {
        return { ok: true, status: 200, error: "",
            data: { data: rows, meta: Object.assign({ current_page: 1, last_page: 1, per_page: 50, total: rows.length }, over || {}) } };
    }

    /** A server, a client over it, a router, a player and a shell that takes selections and toasts. `started` lists what was played. */
    function connect(routes, path) {
        const server = createTemporaryObject(serverComponent, testCase, { routes: routes });
        const client = createTemporaryObject(clientComponent, testCase, { server: server });
        const f = { server: server, client: client, started: [] };
        client.provide("spoken.start", given => { f.started.push(given); return {}; });
        tryCompare(client, "current", true);
        testCase.desktopClient = client;
        f.router = createTemporaryObject(routerComponent, testCase);
        f.router.navigate(path || "/audiobooks");
        f.controller = createTemporaryObject(controllerComponent, testCase);
        f.host = createTemporaryObject(panelComponent, testCase, { router: f.router });
        DesktopSelection.host = f.host;
        DesktopToasts.host = f.host;
        return f;
    }

    function open(component, routes, path, properties) {
        const f = connect(routes, path);
        f.page = create(component, Object.assign({ client: f.client, router: f.router, controller: f.controller, route: f.router.route, auth: f.server.admin }, properties || {}));
        return f;
    }

    function change(f, routes) { f.server.routes = Object.assign({}, f.server.routes, routes); }

    /** Clicks an item that has just come, once it has its place. */
    function click(item, x, y, button, modifiers) {
        waitForPolish(testCase.Window.window);
        mouseClick(item, x, y, button, modifiers);
    }

    function type(text) { for (const letter of text) keyClick(letter); }

    function labelsOf(menu) { return menu.model.filter(entry => !entry.separator).map(entry => entry.label); }

    // ---- The lists ----

    readonly property var home: ({
        "GET /api/user/continue-listening": paged([book("keeper", { listening: at(17820000) })]),
        "GET /api/audiobooks": paged([book("fog", { title: "Fog", series: null, seriesPlace: null }), book("keeper", { listening: at(17820000) }), book("bell", { title: "The Bell", listening: testCase.finished })]),
        "GET /api/audiobooks/series": paged([group("Tides", 3, ["Ellen Winther"])]),
        "GET /api/audiobooks/authors": paged([group("Ellen Winther", 1)])
    })

    function test_the_home_page_goes_on_with_a_book_and_previews_the_others() {
        const f = open(homeComponent, testCase.home);
        const page = f.page;
        tryCompare(page.added.cards, "count", 3);
        tryCompare(page.startedCards.list, "count", 1);
        waitForPolish(testCase.Window.window);

        const started = page.startedCards.list.itemAtIndex(0);
        compare(screenReader.read(started).name, "The Lighthouse Keeper, Ellen Winther, 5 h 3 min left");
        compare(screenReader.read(started).description, "Continue");
        compare(screenReader.read(page.added.cards.itemAt(0)).name, "Fog, Ellen Winther, 10 h");
        compare(screenReader.read(page.added.cards.itemAt(2)).name, "The Bell, Ellen Winther, Finished");
        compare(screenReader.read(page.series.cards.itemAt(0)).name, "Tides, Ellen Winther, 3 books");
        compare(screenReader.read(page.authors.cards.itemAt(0)).name, "Ellen Winther, 1 book");

        mouseClick(started.cover);
        tryVerify(() => f.started.length === 1);
        compare(f.started[0].item, "keeper");
        compare(f.started[0].position, undefined);
        compare(f.router.path, "/audiobooks");
        mouseClick(started.nameText);
        compare(f.router.path, "/audiobooks/books/keeper");
        f.router.back();

        const fog = page.added.cards.itemAt(0);
        mouseClick(fog.cover);
        compare([f.host.contextPanel.details.kind, f.host.contextPanel.details.publicId], ["audiobook", "fog"]);
        verify(fog.selected);
        keyClick(Qt.Key_Return);
        compare(f.router.path, "/audiobooks/books/fog");
        f.router.back();
        page.series.cards.itemAt(0).forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(f.router.path, "/audiobooks/series/Tides");
        f.router.back();
        page.authors.cards.itemAt(0).forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(f.router.path, "/audiobooks/authors/Ellen%20Winther");
        f.router.back();
        page.added.heading.link.activate();
        compare(f.router.route, "/audiobooks/books?sort=added_desc");
    }

    function test_a_card_pauses_the_book_that_plays() {
        const f = open(homeComponent, testCase.home);
        tryCompare(f.page.startedCards.list, "count", 1);
        waitForPolish(testCase.Window.window);
        const started = f.page.startedCards.list.itemAtIndex(0);
        f.controller.nowPlaying = { kind: "spoken", id: "keeper", playing: true, chapterIndex: 3 };
        compare(screenReader.read(started).description, "Pause");
        mouseClick(started.cover);
        compare(f.controller.toggled, 1);
        compare(f.started.length, 0);
        mouseClick(started.cover, 10, 10, Qt.RightButton);
        tryCompare(started.actions.menu, "opened", true);
        compare(labelsOf(started.actions.menu), ["Pause", "Open", "Mark as finished", "Mark as not started", "Correct details", "Choose cover", "Join with another book", "Split book"]);
        keyClick(Qt.Key_Escape);

        // It stands still in the player, which then goes on.
        f.controller.nowPlaying = { kind: "spoken", id: "keeper", playing: false, chapterIndex: 3 };
        compare(started.actions.playText, "Continue");
    }

    function test_a_book_that_does_not_start_says_why() {
        const f = open(homeComponent, testCase.home);
        f.client.provide("spoken.start", () => ({ refusal: "This audiobook could not be loaded." }));
        tryCompare(f.page.startedCards.list, "count", 1);
        waitForPolish(testCase.Window.window);
        mouseClick(f.page.startedCards.list.itemAtIndex(0).cover);
        tryVerify(() => f.host.toasts.length === 1);
        compare(f.host.toasts[0], "This audiobook could not be loaded.");
    }

    function test_a_start_that_something_else_overtakes_says_nothing() {
        const f = open(homeComponent, testCase.home);
        const answers = [{ code: "overtaken", refusal: "Something else was played." }, { refusal: "This audiobook could not be loaded." }];
        f.client.provide("spoken.start", () => answers.shift());
        tryCompare(f.page.startedCards.list, "count", 1);
        waitForPolish(testCase.Window.window);
        const cover = f.page.startedCards.list.itemAtIndex(0).cover;
        mouseClick(cover);
        tryVerify(() => answers.length === 1);
        mouseClick(cover);
        tryVerify(() => f.host.toasts.length > 0);
        compare(f.host.toasts, ["This audiobook could not be loaded."]);
    }

    function test_a_home_page_without_books_says_so_and_shows_no_empty_shelf() {
        const f = open(homeComponent, { "GET /api/user/continue-listening": paged([]), "GET /api/audiobooks": paged([]),
            "GET /api/audiobooks/series": paged([]), "GET /api/audiobooks/authors": paged([]) });
        tryCompare(f.page.added.stateView.emptyState, "visible", true);
        compare(f.page.added.stateView.emptyTitle, "No audiobooks yet");
        verify(f.page.nothingStarted.visible);
        verify(!f.page.series.visible);
        verify(!f.page.authors.visible);
    }

    function test_the_books_are_searched_ordered_and_paged_by_the_route() {
        const f = open(booksComponent, { "GET /api/audiobooks": query => paged([book("b" + query.page, { title: "Book " + query.page })], { last_page: 3, total: 3, per_page: 1 }) },
                       "/audiobooks/books?sort=added_desc&page=2");
        const page = f.page;
        tryCompare(page.read, "page", 2);
        tryVerify(() => page.cards.count === 1 && page.cards.itemAt(0).name === "Book 2");
        compare(f.server.last("GET", "/api/audiobooks").query.sort, "added_desc");
        compare(page.orderBox.currentLabel, "Recently added");
        page.pager.nextButton.activate();
        compare(f.router.route, "/audiobooks/books?sort=added_desc&page=3");

        page.orderBox.optionSelected("author_asc");
        compare(f.router.route, "/audiobooks/books?sort=author_asc");
        tryVerify(() => f.server.last("GET", "/api/audiobooks").query.sort === "author_asc");
        page.searchField.focusInput();
        type("ida");
        keyClick(Qt.Key_Return);
        compare(f.router.route, "/audiobooks/books?q=ida&sort=author_asc");
        change(f, { "GET /api/audiobooks": paged([]) });
        f.client.change(["catalog"]);
        tryCompare(page.stateView.emptyState, "visible", true);
        compare(page.stateView.emptyDescription, "No audiobook has these words in its title, its series or the names of its authors and narrators.");
        f.router.back();
        f.router.back();
        compare(page.searchField.text, "");
        compare(page.orderBox.value, "added_desc");
    }

    function test_authors_and_series_have_a_page_each() {
        const f = open(groupsComponent, { "GET /api/audiobooks/authors": paged([group("Ellen Winther", 2), group("Åse Lund", 1)]) }, "/audiobooks/authors");
        tryCompare(f.page.cards, "count", 2);
        compare(f.page.title, "Authors");
        click(f.page.cards.itemAt(1).cover);
        compare(f.router.path, "/audiobooks/authors/%C3%85se%20Lund");
        f.router.back();
        // Back gives the card the focus again with the next frames.
        let area = f.page.searchField;
        while (area.settled === undefined) area = area.parent;
        tryCompare(area, "settled", true);
        change(f, { "GET /api/audiobooks/authors": paged([]) });
        f.page.searchField.focusInput();
        type("nobody");
        keyClick(Qt.Key_Return);
        compare(f.router.route, "/audiobooks/authors?q=nobody");
        tryCompare(f.page.stateView, "emptyTitle", "No authors have this name");

        const series = open(groupsComponent, { "GET /api/audiobooks/series": paged([]) }, "/audiobooks/series");
        tryCompare(series.page.stateView.emptyState, "visible", true);
        compare(series.page.stateView.emptyTitle, "No series yet");
        compare(series.page.stateView.emptyDescription, "A book belongs to one when its files or folders name it.");
    }

    function test_the_books_of_a_series_and_an_author_stand_in_the_order_of_the_server() {
        const books = paged([book("one", { seriesPlace: "1" }), book("two", { seriesPlace: "2.5" })]);
        const f = open(groupComponent, { "GET /api/audiobooks": books }, "/audiobooks/series/Tides", { params: { name: "Tides" } });
        tryCompare(f.page.cards, "count", 2);
        compare(screenReader.read(f.page.cards.itemAt(1)).name, "The Lighthouse Keeper, Book 2.5, 10 h");
        compare(f.page.header.subtitle, "Ellen Winther · 2 books");
        const ofSeries = f.server.last("GET", "/api/audiobooks").query;
        compare([ofSeries.series, ofSeries.sort], ["Tides", undefined]);

        const of = open(groupComponent, { "GET /api/audiobooks": books }, "/audiobooks/authors/Ellen%20Winther", { params: { name: "Ellen Winther" } });
        tryCompare(of.page.cards, "count", 2);
        compare(screenReader.read(of.page.cards.itemAt(1)).name, "The Lighthouse Keeper, Tides, book 2.5, 10 h");
        compare(of.page.header.subtitle, "2 books");
        const ofAuthor = of.server.last("GET", "/api/audiobooks").query;
        compare([ofAuthor.author, ofAuthor.sort], ["Ellen Winther", "author_asc"]);
    }

    // ---- A book ----

    function openBook(over, routes) {
        const f = open(bookComponent, Object.assign({ "GET /api/audiobooks/keeper": detail("keeper", over) }, routes || {}), "/audiobooks/books/keeper", { params: { publicId: "keeper" } });
        tryVerify(() => f.page.book !== null);
        waitForPolish(testCase.Window.window);
        return f;
    }

    function test_a_book_opens_at_the_chapter_where_the_member_stopped() {
        const f = openBook({ listening: at(20 * 900000 + 5000) });
        const page = f.page;
        compare(page.header.title, "The Lighthouse Keeper");
        compare(page.header.subtitle, "5 h left");
        compare(page.playButton.text, "Continue");
        compare(page.actions.chapter, 20);
        tryVerify(() => page.chapterList.list.contentY > 0);
        const row = page.chapterList.list.itemAtIndex(20);
        verify(row !== null);
        compare(row.mapToItem(page, 0, 0).x, page.header.x);
        compare(screenReader.read(row).name, "21, Part 21, 5:00:00");
        verify(screenReader.read(row).states.indexOf("selected") >= 0);
        const place = row.mapToItem(page.chapterList.list, 0, 0).y;
        verify(place >= 0 && place + row.height <= page.chapterList.list.height);

        // Tab leads from the button into the list, at that chapter.
        page.playButton.forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Tab);
        verify(row.activeFocus);
        keyClick(Qt.Key_Down);
        verify(page.chapterList.list.itemAtIndex(21).activeFocus);
        keyClick(Qt.Key_Return);
        tryVerify(() => f.started.length === 1);
        compare([f.started[0].item, f.started[0].position], ["keeper", 21 * 900]);
        page.playButton.activate();
        tryVerify(() => f.started.length === 2);
        compare(f.started[1].position, undefined);

        page.header.link.activate();
        compare(f.router.path, "/audiobooks/authors/Ellen%20Winther");
    }

    function test_the_page_marks_the_chapter_that_plays() {
        const f = openBook({ listening: at(900000), authors: ["Ellen Winther", "Poul Bundgaard"] });
        const page = f.page;
        compare(page.actions.chapter, 1);
        compare(page.header.subtitle, "Ellen Winther, Poul Bundgaard · 9 h 45 min left");
        f.controller.nowPlaying = { kind: "spoken", id: "keeper", playing: true, chapterIndex: 5 };
        compare(page.actions.chapter, 5);
        compare(page.playButton.text, "Pause");
        page.playButton.activate();
        compare(f.controller.toggled, 1);
        f.controller.nowPlaying = { kind: "spoken", id: "other", playing: true, chapterIndex: 7 };
        compare(page.actions.chapter, 1);
        compare(page.playButton.text, "Continue");
        page.detailsButton.activate();
        compare([f.host.contextPanel.details.kind, f.host.contextPanel.details.publicId], ["audiobook", "keeper"]);
    }

    function test_a_book_that_has_only_just_begun_goes_on_in_the_player() {
        const f = openBook();
        compare(f.page.playButton.text, "Play");
        compare(f.page.actions.chapter, -1);
        f.controller.nowPlaying = { kind: "spoken", id: "keeper", playing: false, chapterIndex: 0 };
        compare(f.page.playButton.text, "Continue");
        compare(f.page.actions.chapter, 0);
    }

    function test_a_book_without_chapters_and_one_that_is_gone() {
        const f = openBook({ chapters: [] });
        verify(findChild(f.page, "audiobookNoChapters").visible);
        verify(f.page.playButton.visible);

        const gone = connect({}, "/audiobooks/books/keeper");
        gone.server.routes = { "GET /api/audiobooks/keeper": gone.server.refusal(404, "Not found") };
        const page = create(bookComponent, { client: gone.client, router: gone.router, params: { publicId: "keeper" } });
        tryCompare(page.stateView, "errorMessage", "This audiobook is no longer in your libraries.");
        verify(!page.stateView.retryButton.visible);
        findChild(page, "audiobookGoneLink").activate();
        compare(gone.router.path, "/audiobooks/books");
    }

    // ---- The details ----

    function openDetails(over, routes, properties) {
        const f = connect(Object.assign({ "GET /api/audiobooks/keeper": detail("keeper", over) }, routes || {}));
        f.view = create(detailsComponent, Object.assign({ client: f.client, controller: f.controller, bookId: "keeper" }, properties || {}));
        tryVerify(() => f.view.book !== null);
        f.paths = [];
        f.view.navigateRequested.connect(path => f.paths.push(path));
        return f;
    }

    function test_the_details_tell_of_a_book_and_offer_what_the_member_can_do() {
        const f = openDetails({ subtitle: "A Novel of the Coast", listening: at(17820000), authors: ["Ellen Winther", "Poul Bundgaard"] }, {
            "PUT /api/audiobooks/keeper/finished": testCase.finished });
        const view = f.view;
        compare(findChild(view, "audiobookFacts").text, "10 h · 2019 · Harbour Press · 5 h 3 min left");
        compare(findChild(view, "audiobookNarrators").text, "Read by Helle Virkner");
        compare(findChild(view, "audiobookDescription").text, "A keeper hears a bell.\n\nNobody rings it.");
        verify(!findChild(view, "detailsAdministration").visible);
        compare(f.server.reads("/api/admin/audiobooks/keeper"), 0);
        view.authorLinks.links.itemAt(1).activate();
        view.seriesLink.links.itemAt(0).activate();
        view.chaptersLink.activate();
        compare(f.paths, ["/audiobooks/authors/Poul%20Bundgaard", "/audiobooks/series/Tides", "/audiobooks/books/keeper"]);
        f.router.navigate("/audiobooks/books/keeper");
        verify(!view.chaptersLink.visible);

        compare(view.buttons.markRepeater.count, 2);
        change(f, { "GET /api/audiobooks/keeper": detail("keeper", { listening: testCase.finished }) });
        view.buttons.markRepeater.itemAt(0).activate();
        tryVerify(() => f.server.calls("PUT", "/api/audiobooks/keeper/finished").length === 1);
        compare(f.server.last("PUT", "/api/audiobooks/keeper/finished").body.finished, true);
        tryCompare(view.buttons.markRepeater, "count", 1);
        compare(view.buttons.markRepeater.itemAt(0).text, "Mark as not finished");
        compare(view.buttons.playButton.text, "Play");
        view.buttons.playButton.activate();
        tryVerify(() => f.started.length === 1);

        change(f, { "PUT /api/audiobooks/keeper/finished": f.server.refusal(500, "") });
        view.buttons.markRepeater.itemAt(0).activate();
        tryVerify(() => f.host.toasts.length === 1);
        compare(f.host.toasts[0], "Could not remove the mark. Try again.");
    }

    function test_an_administrator_sees_the_files_and_the_corrections() {
        const files = [file("01"), file("02", { condition: "damaged", durationMs: 0 }), file("03", { available: false })];
        const f = openDetails({}, { "GET /api/admin/audiobooks/keeper": administered("keeper", files) }, { isAdmin: true });
        tryCompare(f.view.fileList, "count", 3);
        verify(findChild(f.view, "detailsAdministration").visible);
        waitForPolish(testCase.Window.window);
        compare(screenReader.read(f.view.fileList.itemAtIndex(1)).name, "02.mp3, Damaged · 1.0 MB · Ellen Winther/The Lighthouse Keeper");
        compare(screenReader.read(f.view.fileList.itemAtIndex(2)).name, "03.mp3, Not available · 1.0 MB · Ellen Winther/The Lighthouse Keeper");
        const labels = [];
        for (let i = 0; i < f.view.correctionButtons.buttons.count; ++i) labels.push(f.view.correctionButtons.buttons.itemAt(i).text);
        compare(labels, ["Correct details", "Choose cover", "Join with another book", "Split book"]);
    }

    // ---- Corrections ----

    function openCorrection(kind, routes) {
        const f = openDetails({}, Object.assign({ "GET /api/admin/audiobooks/keeper": administered("keeper") }, routes || {}), { isAdmin: true });
        f.corrections = f.view.corrections;
        f.corrections.start(kind, f.view.book);
        tryCompare(f.corrections.dialog, "opened", true);
        return f;
    }

    function test_corrected_details_send_what_was_changed() {
        const f = openCorrection("correct");
        const corrections = f.corrections;
        tryVerify(() => findChild(corrections.form, "correctionField-title") !== null);
        const field = name => findChild(corrections.form, "correctionField-" + name);
        tryCompare(field("title").input, "activeFocus", true);
        compare(field("title").text, "The Lighthouse Keeper");
        compare(field("authors").text, "Ellen Winther");
        compare(field("description").text, "A keeper hears a bell.\n\nNobody rings it.");
        verify(!corrections.saveButton.enabled);

        field("title").focusInput();
        type("Fog");
        verify(corrections.saveButton.enabled);
        field("year").focusInput();
        type("19");
        compare(field("year").errorText, "Write the year in four digits.");
        verify(!corrections.saveButton.enabled);
        type("98");
        field("narrators").area.selectAll();
        field("narrators").focusInput();
        type("Per Pallesen");
        keyClick(Qt.Key_Return);
        type("Helle Virkner");
        field("series").focusInput();
        keyClick(Qt.Key_Delete);
        compare(field("seriesPlace").errorText, "A place needs a series.");
        field("seriesPlace").focusInput();
        keyClick(Qt.Key_Delete);
        verify(corrections.saveButton.enabled);

        change(f, { "PATCH /api/admin/audiobooks/keeper": f.server.refusal(422, "The title is too long.") });
        field("title").focusInput();
        keyClick(Qt.Key_Return);
        tryCompare(corrections, "refusal", "The title is too long.");
        verify(corrections.dialog.opened);
        compare(field("title").text, "Fog");
        change(f, { "PATCH /api/admin/audiobooks/keeper": administered("keeper", null, { title: "Fog" }), "GET /api/audiobooks/keeper": detail("keeper", { title: "Fog" }) });
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        compare(f.server.last("PATCH", "/api/admin/audiobooks/keeper").body, { title: "Fog", narrators: ["Per Pallesen", "Helle Virkner"], series: null, year: 1998 });
        tryVerify(() => f.view.book.title === "Fog");
    }

    function test_a_cover_is_chosen_and_saved() {
        const f = openCorrection("cover", { "POST /api/admin/audiobooks/keeper/cover": administered("keeper") });
        const corrections = f.corrections;
        verify(!corrections.saveButton.enabled);
        corrections.picture = Qt.resolvedUrl("cover.png");
        tryCompare(corrections.form.preview, "hasImage", true);
        const reads = f.server.reads("/api/audiobooks/keeper");
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        compare(f.server.calls("POST", "/api/admin/audiobooks/keeper/cover").length, 1);
        tryVerify(() => f.server.reads("/api/audiobooks/keeper") > reads);
    }

    function test_a_join_says_what_stays_before_it_is_done() {
        const f = openCorrection("join", { "GET /api/audiobooks": paged([book("keeper"), book("second", { title: "The Lighthouse Keeper, Part 2" })], { last_page: 2, total: 31 }) });
        const corrections = f.corrections;
        tryVerify(() => findChild(corrections.form, "audiobookJoinChoice-second") !== null);
        compare(findChild(corrections.form, "audiobookJoinChoice-keeper"), null);
        compare(f.server.last("GET", "/api/audiobooks").query.library, "shelf");
        compare(findChild(corrections.form, "audiobookJoinHint").text, "These are the first 20 of 31 audiobooks. Enter words to find another one.");
        verify(!corrections.saveButton.enabled);
        const choice = findChild(corrections.form, "audiobookJoinChoice-second");
        click(choice);
        verify(screenReader.read(choice).states.indexOf("checked") >= 0);
        corrections.saveButton.activate();
        compare(corrections.step, "confirm");
        tryCompare(corrections.cancelButton, "activeFocus", true);
        compare(corrections.cancelButton.text, "Back");
        compare(corrections.dialog.bodyText.text, "The files of “The Lighthouse Keeper, Part 2”, and where members stopped in them, move into the book below, which keeps its title and cover. "
            + "“The Lighthouse Keeper, Part 2” then leaves the list, and what was corrected in it is lost.");
        keyClick(Qt.Key_Return);
        compare(corrections.step, "form");
        compare(f.server.calls("POST", "/api/admin/audiobooks/keeper/join").length, 0);

        // Other words take the choice away with its row.
        tryCompare(corrections.form.searchField.input, "activeFocus", true);
        type("fog");
        tryVerify(() => f.server.last("GET", "/api/audiobooks").query.q === "fog");
        verify(!corrections.saveButton.enabled);
        tryVerify(() => findChild(corrections.form, "audiobookJoinChoice-second") !== null);
        click(findChild(corrections.form, "audiobookJoinChoice-second"));
        corrections.saveButton.activate();
        change(f, { "POST /api/admin/audiobooks/keeper/join": f.server.refusal(422, "The other book is in another library.") });
        corrections.saveButton.activate();
        tryCompare(corrections, "refusal", "The other book is in another library.");
        verify(corrections.dialog.opened);
        change(f, { "POST /api/admin/audiobooks/keeper/join": administered("keeper") });
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        compare(f.server.last("POST", "/api/admin/audiobooks/keeper/join").body, { audiobook: "second" });
    }

    function test_a_split_takes_several_files_and_names_the_new_book() {
        const f = openCorrection("split", { "POST /api/admin/audiobooks/keeper/split": administered("new", [file("02"), file("03"), file("04")]),
            "PATCH /api/admin/audiobooks/new": administered("new") });
        const corrections = f.corrections;
        tryVerify(() => corrections.form !== null && corrections.form.list.count === 4);
        waitForPolish(testCase.Window.window);
        const row = id => findChild(corrections.form, "audiobookSplitFile-" + id);
        tryVerify(() => row("01") !== null && row("01").activeFocus);
        click(row("02"));
        compare(findChild(corrections.form, "audiobookSplitHint").text, "1 file, 1 h");
        click(row("04"), 20, 20, Qt.LeftButton, Qt.ShiftModifier);
        compare(corrections.chosenFiles, ["02", "03", "04"]);
        verify(screenReader.read(row("03")).states.indexOf("checked") >= 0);
        row("01").forceActiveFocus();
        keyClick(Qt.Key_Space);
        verify(!corrections.saveButton.enabled);
        keyClick(Qt.Key_Space);
        verify(corrections.saveButton.enabled);

        corrections.saveButton.activate();
        tryCompare(corrections.cancelButton, "activeFocus", true);
        compare(corrections.dialog.bodyText.text, "The new book gets 3 files, 3 h. “The Lighthouse Keeper” keeps 1 file and its corrections. Where members stopped goes with the files.");
        corrections.saveButton.activate();
        tryCompare(corrections, "step", "name");
        compare(f.server.last("POST", "/api/admin/audiobooks/keeper/split").body, { files: ["02", "03", "04"] });
        compare(corrections.cancelButton.text, "Keep title");
        verify(!corrections.saveButton.enabled);
        tryCompare(corrections.form.input, "activeFocus", true);
        type("The Bell");
        keyClick(Qt.Key_Return);
        tryCompare(corrections.dialog, "visible", false);
        compare(f.server.last("PATCH", "/api/admin/audiobooks/new").body, { title: "The Bell" });
    }

    function test_the_buttons_of_a_split_stay_in_sight_in_the_lowest_window() {
        const window = testCase.Window.window;
        const height = window.height;
        window.height = 480;
        const f = openCorrection("split");
        tryVerify(() => f.corrections.form !== null && f.corrections.form.list.count === 4);
        waitForPolish(window);
        const button = f.corrections.saveButton;
        verify(button.mapToItem(window.contentItem, 0, button.height).y <= 480);
        verify(f.corrections.form.list.height >= 96);
        f.corrections.dialog.close();
        window.height = height;
    }

    function test_a_book_with_one_file_cannot_be_split() {
        const f = openCorrection("split", { "GET /api/admin/audiobooks/keeper": administered("keeper", [file("01")]) });
        tryVerify(() => f.corrections.files.length === 1);
        verify(!f.corrections.saveButton.enabled);
        verify(!f.corrections.form.list.visible);
    }

    function test_the_review_list_leaves_a_book_without_an_author() {
        const f = connect({
            "GET /api/admin/audiobooks/review": paged([
                { audiobook: book("tale", { title: "Old Tales", authors: [] }), filePublicId: null, path: "Old Tales", reason: "no_author" },
                { audiobook: book("keeper"), filePublicId: "f2", path: "Ellen Winther/The Lighthouse Keeper/02.mp3", reason: "damaged" }]),
            "PATCH /api/admin/audiobooks/tale": administered("tale")
        });
        const section = create(reviewComponent, { client: f.client });
        tryCompare(section.rows, "count", 2);
        compare(section.rows.itemAt(1).entry.reasonText, "File is damaged. Replace it and scan again");
        section.rows.itemAt(1).correctButton.activate();
        compare(labelsOf(section.menu), ["Correct details", "Choose cover", "Join with another book", "Split book"]);
        keyClick(Qt.Key_Escape);
        tryCompare(section.menu, "visible", false);
        section.rows.itemAt(0).correctButton.activate();
        compare(labelsOf(section.menu).pop(), "Leave without an author");
        tryCompare(section.menu, "opened", true);
        for (let i = 0; i < 4; ++i) keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Return);
        tryCompare(section.corrections.dialog, "opened", true);
        compare(section.corrections.dialog.bodyText.text, "“Old Tales” has no author that is known. It leaves this list, and no scan gives it one.");
        change(f, { "GET /api/admin/audiobooks/review": paged([]) });
        section.corrections.saveButton.activate();
        tryCompare(section.corrections.dialog, "visible", false);
        compare(f.server.last("PATCH", "/api/admin/audiobooks/tale").body, { authors: [] });
        tryCompare(section.message, "text", "No audiobook needs review.");
    }

    // ---- Search ----

    function openSearch(types, path, over) {
        const f = connect(Object.assign({
            "GET /api/libraries": types.map(type => ({ publicId: type, name: type, type: type })),
            "GET /api/movies/search": {}, "GET /api/albums/": [], "GET /api/artists/": [], "GET /api/songs/": [],
            "GET /api/audiobooks": paged([book("keeper")]), "GET /api/audiobooks/authors": paged([]), "GET /api/audiobooks/series": paged([group("Tides", 3, ["Ellen Winther"])])
        }, over || {}), path);
        f.page = create(searchComponent, { client: f.client, router: f.router, controller: f.controller, auth: f.server.admin });
        return f;
    }

    function test_the_general_search_finds_books_authors_and_series() {
        const f = openSearch(["music", "audiobook"], "/search?q=tides&scope=all");
        const results = f.page.audiobookResults;
        tryCompare(results.bookCards, "count", 1);
        verify(!results.authors.visible);
        compare(results.series.cards.count, 1);
        findChild(results, "searchAllAudiobooksLink").activate();
        compare(f.router.route, "/audiobooks/books?q=tides");
        f.router.back();
        results.series.cards.itemAt(0).forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(f.router.path, "/audiobooks/series/Tides");
    }

    function test_the_search_of_audiobooks_leaves_the_music_out() {
        const f = openSearch(["music", "audiobook"], "/search?q=ferry&scope=audiobooks", { "GET /api/audiobooks": paged([]), "GET /api/audiobooks/series": paged([]) });
        tryCompare(f.page.audiobookResults.stateView, "emptyDescription", "No audiobooks for “ferry”.");
        tryCompare(f.page.audiobookResults.stateView.emptyState, "visible", true);
        compare(f.server.reads("/api/songs/"), 0);
        compare(f.page.scopeButton.text, "Audiobooks · Switch to all");
    }

    function test_the_general_search_asks_for_books_only_beside_a_library_of_them() {
        const f = openSearch(["music"], "/search?q=tides&scope=all");
        tryCompare(f.page.musicStateView.emptyState, "visible", true);
        verify(!f.page.audiobookResults.visible);
        compare(f.server.reads("/api/audiobooks"), 0);
    }

    // ---- The shell ----

    function openShell(types, path, over) {
        const f = connect(Object.assign({
            "GET /api/libraries": types.map(type => ({ publicId: type, name: type, type: type })),
            "GET /api/user/sidebar-config/music": { sections: [] }, "GET /api/user/sidebar-config/audiobooks": { sections: [] },
            "GET /api/audiobooks/keeper": detail("keeper")
        }, testCase.home, over || {}));
        f.shell = createTemporaryObject(shellComponent, create(hostComponent), { client: f.client });
        tryVerify(() => f.shell.routeView.currentScreen !== null);
        if (path) {
            f.shell.navigate(path);
            tryVerify(() => f.shell.routeView.currentScreen !== null && f.shell.routeView.currentMatch.path === path);
        }
        return f;
    }

    function test_audiobooks_are_offered_beside_a_library_of_them_and_keep_their_number() {
        const f = openShell(["music", "publication", "audiobook"]);
        const types = f.shell.sidebar.mediaRepeater;
        tryCompare(types, "count", 5);
        compare(types.itemAt(3).accessibleName, "Audiobooks");
        mouseClick(types.itemAt(3));
        compare(f.shell.router.path, "/audiobooks");
        tryCompare(f.shell.routeView.currentScreen, "routeName", "audiobooks.home");
        const labels = f.shell.sidebar.model.sectionsFor("audiobooks").map(section => section.items.map(item => item.label).join());
        compare(labels, ["Home", "All Audiobooks,Authors,Series", "Party rooms,Downloads"]);
        compare(f.server.reads("/api/activity/recent"), f.server.calls("GET", "/api/activity/recent").filter(call => call.query.mediaType !== "audiobooks").length);

        f.shell.openShortcutsHelp();
        tryVerify(() => findChild(f.shell, "desktopShortcutsOverlay") !== null);
        const entries = findChild(f.shell, "desktopShortcutsOverlay").groups.find(group => group.title === "Media type").entries;
        f.shell.closeShortcutsHelp();
        compare(entries.map(entry => entry.keys[0] + " " + entry.label), ["Ctrl+1 Music", "Ctrl+2 Movies", "Ctrl+3 TV shows", "Ctrl+6 Reading", "Ctrl+7 Audiobooks"]);
        f.shell.navigate("/music");
        tryCompare(f.shell.routeView.currentScreen, "routeName", "music.home");
        f.shell.routeView.currentScreen.forceActiveFocus();
        keyClick(Qt.Key_7, Qt.ControlModifier);
        compare(f.shell.router.path, "/audiobooks");
        change(f, { "GET /api/libraries": [{ publicId: "l0", name: "music", type: "music" }] });
        f.client.change(["libraries"]);
        tryCompare(types, "count", 3);
    }

    function test_the_open_panel_follows_the_page_of_a_book() {
        const f = openShell(["audiobook"], "/audiobooks/books/keeper");
        const details = f.shell.contextPanel.details;
        compare([details.kind, details.publicId], ["audiobook", "keeper"]);
        f.shell.showContextTab("details");
        tryVerify(() => details.spokenDetails !== null && details.spokenDetails.book !== null);
        verify(!details.spokenDetails.chaptersLink.visible);
        details.spokenDetails.seriesLink.links.itemAt(0).activate();
        compare(f.shell.router.path, "/audiobooks/series/Tides");
    }

    function test_back_leads_to_the_place_in_the_chapters_that_was_left() {
        const f = openShell(["audiobook"], "/audiobooks/books/keeper", { "GET /api/audiobooks/keeper": detail("keeper", { listening: at(20 * 900000) }) });
        const page = () => f.shell.routeView.currentScreen;
        tryVerify(() => page().chapterList.list.contentY > 0);
        page().chapterList.list.positionViewAtIndex(5, ListView.Beginning);
        const left = page().chapterList.list.contentY;
        f.shell.navigate("/audiobooks");
        tryCompare(f.shell.routeView.currentScreen, "routeName", "audiobooks.home");
        f.shell.back();
        tryVerify(() => page().routeName === "audiobooks.book" && page().chapters.length > 0);
        tryCompare(page().chapterList.list, "contentY", left);
        wait(100);
        compare(page().chapterList.list.contentY, left);
    }

    function test_the_quick_search_opens_a_book() {
        const f = openShell(["music", "audiobook"], "", { "GET /api/albums/": [], "GET /api/artists/": [], "GET /api/songs/": [] });
        const spotlight = f.shell.spotlight;
        tryCompare(spotlight, "offersAudiobooks", true);
        change(f, { "GET /api/audiobooks": paged([book("keeper")]) });
        keyClick(Qt.Key_K, Qt.ControlModifier);
        tryCompare(spotlight, "opened", true);
        tryCompare(spotlight.input.input, "activeFocus", true);
        type("tides");
        tryVerify(() => spotlight.rows.length > 0);
        compare(spotlight.rows.map(row => [row.label, row.meta].filter(part => part).join(", ")), ["Audiobooks", "The Lighthouse Keeper, Ellen Winther"]);
        keyClick(Qt.Key_Return);
        compare(f.shell.router.route, "/audiobooks/books/keeper");
    }

    // ---- Settings ----

    function test_the_default_speed_is_chosen_and_reset() {
        const entry = (value, choice) => ({ key: "spoken_audio.speed_percent", value: value, choice: choice, default: 100 });
        const f = connect({ "GET /api/user/settings": [entry(100, null)], "PUT /api/user/settings/spoken_audio.speed_percent": entry(125, 125),
            "DELETE /api/user/settings/spoken_audio.speed_percent": entry(100, null) });
        const store = create(storeComponent, { client: f.client });
        const card = create(speedComponent, { store: store });
        tryCompare(card.control, "enabled", true);
        compare(card.control.value, 1);
        verify(!card.resetButton.visible);
        card.control.chosen(1.25);
        tryCompare(card.control, "value", 1.25);
        compare(f.server.last("PUT", "/api/user/settings/spoken_audio.speed_percent").body, { value: 125 });
        verify(card.resetButton.visible);
        change(f, { "DELETE /api/user/settings/spoken_audio.speed_percent": f.server.refusal(500, "") });
        card.resetButton.activate();
        tryCompare(card.errorLabel, "text", "Your change was not saved. Try again.");
        compare(card.control.value, 1.25);
        change(f, { "DELETE /api/user/settings/spoken_audio.speed_percent": entry(100, null) });
        card.resetButton.activate();
        tryCompare(card.control, "value", 1);
        compare(card.errorLabel.text, "");
    }
}
