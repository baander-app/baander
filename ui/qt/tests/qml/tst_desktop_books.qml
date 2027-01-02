import QtQuick
import QtQuick.Window
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** The pages of books and the reader, over the client core, a server of the test and an engine that the test plays. */
TestCase {
    id: testCase
    name: "DesktopBooks"
    when: windowShown
    width: 1440
    height: 900

    ScreenReader { id: screenReader }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: serverComponent; FakeServer {} }
    Component { id: engineComponent; ScriptedBookView {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: booksComponent; BooksPage {} }
    Component { id: groupsComponent; BookGroupsPage {} }
    Component { id: groupComponent; BookGroupPage {} }
    Component { id: bookComponent; BookPage {} }
    Component { id: readerComponent; BookReaderPage {} }
    Component { id: homeComponent; ReadingHomePage {} }
    Component { id: marksComponent; ReadingMarksPage {} }
    Component { id: searchComponent; SearchPage {} }
    Component { id: spotlightComponent; DesktopSpotlight {} }
    Component { id: detailsComponent; BookDetails { width: 336; height: 900 } }
    Component { id: reviewComponent; BookReviewSection { width: 560 } }
    Component { id: hostComponent; Item { width: 1440; height: 900 } }
    SignalSpy { id: spy }

    /** The client that pages find under its name in the application. */
    property var desktopClient: null
    property var engine: null
    /** How many bookmarks the server has made. */
    property int made: 0

    function create(component, properties) { return createTemporaryObject(component, testCase.Window.window.contentItem, properties); }

    /** The notices that the shell would have shown. */
    property var notices: []

    function init() {
        testCase.engine = createTemporaryObject(engineComponent, testCase);
        testCase.notices = [];
        testCase.made = 0;
        DesktopToasts.host = {
            notify: (text, kind, actionText, action) => testCase.notices.push({ text: text, kind: kind, actionText: actionText, action: action }),
            toasts: { dismiss: () => {} }
        };
    }

    function cleanup() {
        PageMarks.client = null;
        BookDownloads.client = null;
        DesktopTheme.reducedMotion = false;
        DesktopToasts.host = null;
    }

    // ---- What the server says ----

    readonly property var fyr: ({
        publicId: "fyr", title: "Fyrmesteren", authors: ["Ghita Nørby"], series: "Havnen", seriesNumber: "2.5", year: 2019, publisher: "Strandforlaget",
        language: "da", coverUrl: null, state: "readable", loved: false, libraryPublicId: "books",
        reading: { progress: 0.34, readAt: null, updatedAt: "2026-12-31T17:20:11+00:00" }
    })
    /** Sections of 1000, 2000 and 1000 characters, with a heading that leads nowhere before the two chapters. */
    readonly property var opened: Object.assign({}, testCase.fyr, {
        description: "Om et fyr.\nOg en mand.", rightToLeft: false, revision: "5f0c", characterCount: 4000, canDownload: true, backMatter: null,
        reading: { progress: 0.3, readAt: null, updatedAt: "2026-12-31T17:20:11+00:00", place: { section: 2, character: 200 } },
        sections: [{ length: 1000, linear: true, size: null, side: null }, { length: 2000, linear: true, size: null, side: null },
                   { length: 1000, linear: true, size: null, side: null }],
        chapters: [{ title: "Del et", depth: 0, place: null }, { title: "Nordvejen", depth: 1, place: { section: 2, character: 0 } },
                   { title: "Broen", depth: 2, place: { section: 2, character: 1000 } }]
    })
    readonly property var files: ({ url: "/api/books/files/fyr/first/", expiresAt: "2099-01-01T12:00:00+00:00", revision: "5f0c" })
    readonly property var highlight: ({
        publicId: "h1", kind: "highlight", section: 2, start: 1100, end: 1115, text: "Fyret blinkede", color: "yellow", note: "Ove", chapter: "Broen", progress: 0.525
    })
    readonly property var found: ({
        section: 2, words: [[1110, 1118]], chapter: "Broen", progress: 0.5275,
        line: [{ text: "Fyret ", match: false }, { text: "blinkede", match: true }, { text: " to gange", match: false }]
    })
    readonly property var harbour: ({
        publicId: "winter", publication: { publicId: "harbour", title: "Harbour Weekly", rightToLeft: false }, kind: "magazine",
        designation: { date: "2026-12-31", week: null, number: 53, year: 2026, name: null }, pageCount: 7, coverUrl: null, state: "readable",
        reading: { page: 3, readAt: null, updatedAt: "2026-12-31T18:00:00+00:00" }, libraryPublicId: "press"
    })

    function book(over) { return Object.assign({}, testCase.fyr, over || {}); }

    function paged(rows, over) {
        const meta = Object.assign({ current_page: 1, last_page: 1, per_page: 50, total: rows.length }, over || {});
        return { ok: true, status: 200, data: { data: rows, meta: meta }, error: "" };
    }

    function libraries(types) { return paged(types.map(type => ({ publicId: type, type: type, name: type }))); }

    /** A server and a client over it. */
    function connect(routes) {
        const server = createTemporaryObject(serverComponent, testCase, { routes: Object.assign({ "GET /api/libraries": libraries(["publication", "book"]) }, routes) });
        const client = createTemporaryObject(clientComponent, testCase, { server: server });
        tryCompare(client, "current", true);
        testCase.desktopClient = client;
        PageMarks.client = client;
        BookDownloads.client = client;
        return { server: server, client: client };
    }

    function at(path) {
        const router = createTemporaryObject(routerComponent, testCase);
        router.navigate(path);
        return router;
    }

    /** Clicks an item that has just come, once it has its place. */
    function click(item) {
        waitForPolish(testCase.Window.window);
        mouseClick(item);
    }

    function type(words) { for (const letter of words) keyClick(letter); }

    // ---- The engine ----

    /** The commands of this type that the engine got. */
    function commands(type) { return testCase.engine.pages.commands.filter(command => command.type === type); }

    /** Shows these characters of a section on one page, or on two of the same size. */
    function see(by, section, start, end, pages) {
        const before = [0, 0, 1000, 3000][section];
        const place = character => ({ section: section, character: character });
        const middle = Math.round((start + end) / 2);
        const sheets = pages === 2 ? [[start, middle, 100], [middle, end, 600]] : [[start, end, 350]];
        testCase.engine.pages.tell({
            type: "place", by: by, start: place(start), end: place(end), share: { start: (before + start) / 4000, end: (before + end) / 4000 },
            chapter: section === 2 ? (start < 1000 ? 1 : 2) : null, around: { before: "", after: "" },
            pages: sheets.map(([from, to, left]) => ({ start: place(from), end: place(to), box: { left: left, top: 0, width: 500, height: 800 }, text: "Ord fra " + from }))
        });
    }

    function readerRoutes(over) {
        return Object.assign({
            "GET /api/books/fyr": testCase.opened, "GET /api/books/fyr/files": testCase.files, "GET /api/books/fyr/marks": [],
            "PUT /api/books/fyr/position": { progress: 0.4, readAt: null, updatedAt: null, place: null }
        }, over || {});
    }

    /** The reader with the book in sight at the place of the member, on a stage of this width. */
    function openReader(over, size, query, pages) {
        const place = create(hostComponent, size || { width: 1200, height: 800 });
        const f = connect(readerRoutes(over));
        const router = at("/reading/books/fyr");
        router.navigate("/reading/books/fyr/read" + (query || ""));
        const reader = createTemporaryObject(readerComponent, place, { client: f.client, router: router, params: { publicId: "fyr" } });
        tryVerify(() => testCase.engine.pages !== null);
        testCase.engine.pages.tell({ type: "ready" });
        tryVerify(() => commands("open").length === 1);
        see("open", 2, 200, 700, pages);
        tryCompare(reader, "reading", true);
        reader.focusInitial();
        return Object.assign(f, { router: router, page: reader });
    }

    // ---- Pages ----

    function test_the_page_of_books_has_shelves_and_all_titles() {
        const f = connect({
            "GET /api/user/continue-reading/books": paged([book({ reading: { progress: 0.34, readAt: "2026-12-01T10:00:00Z", updatedAt: null } })]),
            "GET /api/books/authors": paged([{ name: "Ghita Nørby", bookCount: 2, coverUrl: null, authors: [] }], { total: 13 }),
            "GET /api/books/series": paged([]),
            "GET /api/books": paged([book(), book({ publicId: "havn", title: "Havnen", state: "protected", reading: { progress: null, readAt: null } }),
                book({ publicId: "bro", title: "Broen", reading: { progress: null, readAt: "2026-12-01T10:00:00Z" } })])
        });
        const router = at("/reading/books");
        const page = create(booksComponent, { client: f.client, router: router });
        tryCompare(page.cards, "count", 3);
        verify(page.unfinished.visible && page.authors.visible && !page.series.visible);
        compare(page.authors.linkText, "All authors");
        compare(screenReader.read(page.cards.itemAt(0)).name, "Fyrmesteren, Ghita Nørby, 34\u00a0% read");
        compare(screenReader.read(page.cards.itemAt(1)).name, "Havnen, Ghita Nørby, " + page.cards.itemAt(1).book.problemText);
        verify(page.cards.itemAt(1).book.problemText.length > 0);
        compare(screenReader.read(page.cards.itemAt(2)).name, "Broen, Ghita Nørby, Read");

        tryVerify(() => page.unfinished.cards.list.itemAtIndex(0) !== null);
        const begun = page.unfinished.cards.list.itemAtIndex(0);
        // One that is read for the second time goes on like any other.
        compare(screenReader.read(begun).name, "Fyrmesteren, Ghita Nørby, 34\u00a0% read");
        compare(screenReader.read(begun).description, "Continue");
        click(begun.cover);
        compare(router.path, "/reading/books/fyr/read");
        page.cards.itemAt(1).forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(router.path, "/reading/books/havn");
        // One that cannot be opened offers its page alone.
        page.cards.itemAt(1).actions.openMenu(page.cards.itemAt(1), 0, 0);
        compare(page.cards.itemAt(1).actions.menu.model.map(entry => entry.label), ["About this book", "Add to Favorites"]);
        page.cards.itemAt(1).actions.menu.close();
    }

    function test_the_titles_are_searched_ordered_and_narrowed_to_favorites() {
        const f = connect({
            "GET /api/user/continue-reading/books": paged([]), "GET /api/books/authors": paged([]), "GET /api/books/series": paged([]),
            "GET /api/books": query => paged(query.q || query.loved ? [] : [book()])
        });
        const router = at("/reading/books?sort=author_asc");
        const page = create(booksComponent, { client: f.client, router: router });
        tryCompare(page.cards, "count", 1);
        compare(f.server.last("GET", "/api/books").query.sort, "author_asc");
        page.favoritesButton.activate();
        tryVerify(() => f.server.last("GET", "/api/books").query.loved === true);
        compare(router.route, "/reading/books?loved=true&sort=author_asc");
        tryCompare(page.stateView, "emptyTitle", "You have no favorite books yet.");
        verify(!page.showsShelves);
        page.favoritesButton.activate();
        page.searchField.focusInput();
        type("fyr");
        keyClick(Qt.Key_Return);
        compare(router.route, "/reading/books?q=fyr&sort=author_asc");
        tryCompare(page.stateView, "emptyTitle", "No book has these words in its title, its series or the names of its authors.");
        router.back();
        compare(page.queryText, "");
    }

    function test_authors_and_series_lead_to_their_books() {
        const f = connect({
            "GET /api/books/series": paged([{ name: "Havnen", bookCount: 2, coverUrl: null, authors: ["Ghita Nørby"] }]),
            "GET /api/books": paged([book()])
        });
        const router = at("/reading/books/series");
        const groups = create(groupsComponent, { client: f.client, router: router, route: "/reading/books/series" });
        tryCompare(groups.cards, "count", 1);
        compare(screenReader.read(groups.cards.itemAt(0)).name, "Havnen, Ghita Nørby, 2 books");
        click(groups.cards.itemAt(0).cover);
        compare(router.path, "/reading/books/series/Havnen");

        const group = create(groupComponent, { client: f.client, router: router, route: "/reading/books/series/Havnen", params: { name: "Havnen" } });
        tryCompare(group.cards, "count", 1);
        compare(f.server.last("GET", "/api/books").query.series, "Havnen");
        compare(group.header.subtitle, "Ghita Nørby · 1 book");
        compare(group.cards.itemAt(0).shownLines[0], "Book 2.5");
    }

    function test_a_chapter_opens_the_book_there() {
        const f = connect({ "GET /api/books/fyr": testCase.opened, "PUT /api/user/books/loved/fyr": { bookPublicId: "fyr", favorited: true } });
        const router = at("/reading/books/fyr");
        const page = create(bookComponent, { client: f.client, router: router, params: { publicId: "fyr" } });
        tryCompare(page.contents.list, "count", 3);
        compare(page.header.subtitle, "30\u00a0% read");
        compare(page.readButton.text, "Continue");
        const row = index => page.contents.list.itemAtIndex(index);
        tryVerify(() => row(2) !== null);
        compare(screenReader.read(row(1)).name, "Nordvejen, 25\u00a0%");
        verify(row(1).current && !row(2).current);
        const heading = page.contents.heading;
        verify(heading.visible);
        compare(heading.text, "Begins at");
        verify(page.mapFromItem(heading, 0, heading.height).y <= page.mapFromItem(row(0), 0, 0).y);
        // A heading that leads nowhere takes no press.
        click(row(0));
        compare(router.path, "/reading/books/fyr");
        click(row(2));
        compare(router.route, "/reading/books/fyr/read?section=2&character=1000");
        compare(screenReader.read(page.favoriteButton).name, "Favorite");
        verify(!page.favoriteButton.checked);
        page.favoriteButton.activate();
        tryCompare(page.favoriteButton, "checked", true);
    }

    function test_a_book_that_is_gone_leads_to_all_books() {
        const f = connect({ "GET /api/books/fyr": { ok: false, status: 404, data: null, error: "" } });
        const router = at("/reading/books/fyr");
        const page = create(bookComponent, { client: f.client, router: router, params: { publicId: "fyr" } });
        tryCompare(page.bookRead, "notFound", true);
        verify(!page.header.visible);
        findChild(page, "bookGoneLink").clicked();
        compare(router.path, "/reading/books");
    }

    // ---- Details and corrections ----

    function test_the_details_mark_a_book_and_lead_to_its_author() {
        const f = connect({ "GET /api/books/fyr": testCase.opened, "PUT /api/books/fyr/read": { progress: null, readAt: "2026-12-31T12:00:00Z", place: null } });
        const details = create(detailsComponent, { client: f.client, bookId: "fyr" });
        tryVerify(() => details.book !== null);
        compare(details.seriesLink.label, "Book 2.5 of");
        compare(findChild(details, "bookFacts").text, "2019 · Strandforlaget · 30\u00a0% read");
        verify(!findChild(details, "detailsAdministration").visible);
        const paths = [];
        details.navigateRequested.connect(path => paths.push(path));
        details.authorLinks.links.itemAt(0).clicked();
        details.readButton.activate();
        details.chaptersLink.clicked();
        compare(paths, ["/reading/books/authors/Ghita%20N%C3%B8rby", "/reading/books/fyr/read", "/reading/books/fyr"]);
        compare(details.markRepeater.itemAt(0).text, "Mark as read");
        details.markRepeater.itemAt(0).activate();
        tryVerify(() => f.server.last("PUT", "/api/books/fyr/read") !== null);
        compare(f.server.last("PUT", "/api/books/fyr/read").body.read, true);
    }

    function test_an_administrator_separates_a_file_and_corrects_the_details() {
        const files = [{ publicId: "one", path: "Fyr/fyr.epub", size: 1200000, state: "readable", characterCount: 4000, available: true },
                       { publicId: "two", path: "Fyr/fyr-2.epub", size: 900000, state: "damaged", characterCount: 0, available: true }];
        const f = connect({
            "GET /api/books/fyr": testCase.opened, "GET /api/admin/books/fyr": Object.assign({}, testCase.opened, { files: files }),
            "POST /api/admin/books/fyr/separate": testCase.opened, "PATCH /api/admin/books/fyr": testCase.opened
        });
        const details = create(detailsComponent, { client: f.client, bookId: "fyr", isAdmin: true });
        tryCompare(details.files, "count", 2);
        const corrections = details.corrections;
        details.files.itemAt(1).separateButton.activate();
        tryCompare(corrections.dialog, "opened", true);
        verify(corrections.dialog.text.includes("beside “Fyrmesteren”"));
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        verify(f.server.requests.some(request => request.method === "POST" && JSON.stringify(request.body).includes("two")));

        details.correctionButtons.buttons.itemAt(0).activate();
        tryCompare(corrections.dialog, "opened", true);
        verify(!corrections.saveButton.enabled);
        const number = findChild(corrections.form, "correctionField-seriesNumber");
        compare(number.text, "2.5");
        number.focusInput();
        number.input.selectAll();
        type("3");
        tryCompare(corrections.saveButton, "enabled", true);
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
    }

    function test_two_books_of_one_edition_are_joined_or_kept() {
        const other = book({ publicId: "fyr2", title: "Fyrmesteren, 2. udgave" });
        const f = connect({
            "GET /api/admin/books/review": paged([{ book: testCase.fyr, reason: "same_edition", other: other,
                file: { publicId: "one", path: "Fyr/fyr.epub", size: 1, state: "readable", characterCount: 4000, available: true } }]),
            "GET /api/books": paged([other, book()])
        });
        const section = create(reviewComponent, { client: f.client });
        tryCompare(section.rows, "count", 1);
        const entry = section.entries[0];
        compare(entry.choices.map(choice => choice.label), ["Join both books", "Keep both books", "Correct details"]);
        section.correctionRequested("join", entry.review);
        const corrections = section.corrections;
        tryCompare(corrections.dialog, "opened", true);
        // The likely one is chosen already, and the second step says what stays.
        tryCompare(corrections.saveButton, "enabled", true);
        corrections.saveButton.activate();
        compare(corrections.step, "confirm");
        verify(corrections.dialog.text.startsWith("The files of “Fyrmesteren, 2. udgave”, and the places, bookmarks and highlights"));
        corrections.saveButton.activate();
        tryVerify(() => f.server.requests.some(request => request.method === "POST" && JSON.stringify(request.body).includes("fyr2")));
    }

    // ---- The reader ----

    function test_a_book_opens_where_the_member_stopped() {
        const f = openReader();
        const page = f.page, open = commands("open")[0];
        compare(open.at, { section: 2, character: 200 });
        verify(String(open.files).startsWith("baander-book://view/book/"));
        verify(testCase.engine.pages.fontRules().includes("\"Geist\""));
        compare(page.view.width, 1200);
        compare(page.placeSlider.chapterText.text, "Nordvejen");
        compare(page.placeSlider.shareText.text, "42\u00a0%");
        compare(page.placeSlider.timeText.text, "Less than a minute left in this chapter");
        compare(screenReader.read(page.texts.itemAt(0)).name, "Ord fra 200");
        compare(page.title, "Fyrmesteren");
        // The engine never takes the keys: a press on the pages gives them back at once.
        testCase.engine.pages.press();
        compare(testCase.Window.window.activeFocusItem, page);
        keyClick(Qt.Key_Right);
        tryVerify(() => commands("key").length + commands("turn").length === 1);
        compare(commands("focus").length, 0);
    }

    function test_the_place_of_a_result_leaves_the_route_with_the_first_turn() {
        const f = openReader({ "GET /api/books/fyr/search": paged([testCase.found]) }, null, "?section=2&character=1110&list=finds&q=blinkede");
        const page = f.page;
        compare(commands("open")[0].at, { section: 2, character: 1110 });
        // The list of the finds stands beside the pages at once.
        compare(page.panelTab, "search");
        tryCompare(page.panel.content.list, "count", 1);
        compare(page.panel.content.message.text, "1 find");
        compare(page.panel.content.field.text, "blinkede");
        tryVerify(() => page.panel.content.list.itemAtIndex(0) !== null);
        const find = page.panel.content.list.itemAtIndex(0);
        compare(screenReader.read(find).name, "Broen, 52\u00a0%, Fyret blinkede to gange");
        compare(f.router.query.q, "blinkede");
        see("turn", 2, 1500, 1900);
        compare(f.router.route, "/reading/books/fyr/read?q=blinkede");
        compare(commands("open").length, 1);
        click(find);
        tryVerify(() => commands("go").length === 1);
        compare(commands("go")[0].to, { section: 2, character: 1110 });
    }

    function test_reduced_motion_holds_from_the_first_page_on() {
        DesktopTheme.reducedMotion = true;
        const f = openReader();
        compare(commands("open")[0].look.still, true);
        // Another place opens another reader in the core.
        f.router.navigate("/reading/books/fyr/read?section=3&character=40");
        tryVerify(() => commands("open").length === 2);
        compare(commands("open")[1].look.still, true);
        DesktopTheme.reducedMotion = false;
        tryVerify(() => commands("look").length > 0 && commands("look")[0].look.still === false);
    }

    function test_another_place_of_the_open_book_reaches_the_same_engine() {
        const f = openReader(), pages = testCase.engine.pages;
        f.router.navigate("/reading/books/fyr/read?section=3&character=40");
        tryVerify(() => commands("open").length === 2);
        compare(commands("open")[1].at, { section: 3, character: 40 });
        verify(testCase.engine.pages === pages);
    }

    function test_a_book_that_has_changed_is_opened_again_and_says_so() {
        const f = openReader({ "PUT /api/books/fyr/position": { ok: false, status: 409, data: null, error: "Open the book again.", errorReason: "book_changed" } });
        f.server.routes = Object.assign({}, f.server.routes, {
            "GET /api/books/fyr": Object.assign({}, testCase.opened, { revision: "77aa", reading: { progress: 0, readAt: null, updatedAt: null, place: { section: 1, character: 7 } } }),
            "GET /api/books/fyr/files": Object.assign({}, testCase.files, { revision: "77aa" })
        });
        see("turn", 2, 700, 900);
        tryVerify(() => commands("open").length === 2, 8000);
        compare(commands("open")[1].at, { section: 1, character: 7 });
        verify(testCase.notices.some(notice => notice.text === "This book has changed, so it was loaded again."));
        see("open", 1, 7, 300);
        tryCompare(f.page, "reading", true);
    }

    function test_a_finger_on_the_pages_brings_the_controls_with_its_tap_and_not_with_its_press() {
        const page = openReader().page;
        page.resting = true;
        const touch = touchEvent(page.pagesArea);
        touch.press(1, page.pagesArea, 600, 400).commit();
        wait(50);
        verify(page.resting);
        touch.release(1, page.pagesArea, 600, 400).commit();
        testCase.engine.pages.tell({ type: "tap", zone: "middle", hand: "finger" });
        tryCompare(page, "resting", false);
    }

    function test_the_slider_names_the_place_and_goes_there_when_it_is_let_go() {
        const page = openReader().page, bar = page.placeSlider, slider = bar.slider;
        verify(!bar.label.visible);
        // It stands at the share that is named beside it.
        compare(slider.valueText, "Nordvejen, " + bar.shareText.text);
        fuzzyCompare(slider.value, 0.425, 0.001);
        mousePress(slider, slider.width / 2, slider.height / 2);
        mouseMove(slider, slider.width * 0.75, slider.height / 2);
        verify(bar.label.visible);
        verify(/^Broen, 7\d\u00a0%$/.test(bar.label.text), bar.label.text);
        compare(commands("go").length, 0);
        mouseRelease(slider, slider.width * 0.75, slider.height / 2);
        verify(!bar.label.visible);
        tryVerify(() => commands("go").length === 1);
        const share = commands("go")[0].to.share;
        verify(share > 0.7 && share < 0.8, share);
        verify(page.activeFocus);

        // A key passes the pages in sight.
        see("jump", 2, 1900, 2000);
        slider.control.forceActiveFocus();
        keyClick(Qt.Key_Right);
        tryVerify(() => commands("go").length === 2);
        verify(commands("go")[1].to.share >= 0.75);
    }

    function test_the_panel_leads_to_chapters_and_marks() {
        const page = openReader({ "GET /api/books/fyr/marks": [testCase.highlight] }).page;
        keyClick(Qt.Key_O);
        compare(page.panelTab, "contents");
        compare(screenReader.read(page.panel).name, "Contents, bookmarks and search");
        const contents = page.panel.content;
        tryCompare(contents.list, "count", 3);
        tryVerify(() => contents.list.itemAtIndex(2) !== null);
        verify(contents.list.itemAtIndex(1).current);
        compare(contents.heading.text, "Begins at");
        see("turn", 2, 1100, 1300);
        tryVerify(() => contents.list.itemAtIndex(2).current);
        click(contents.list.itemAtIndex(2));
        tryVerify(() => commands("go").length === 1);
        compare(commands("go")[0].to, { section: 2, character: 1000 });
        page.panel.tabChosen("bookmarks");
        tryCompare(page.panel.content.list, "count", 1);
        tryVerify(() => page.panel.content.list.itemAtIndex(0) !== null);
        const row = page.panel.content.list.itemAtIndex(0);
        compare(row.mark.title, "Broen, 52\u00a0%");
        verify(row.selected);
        click(row);
        tryVerify(() => commands("go").length === 2);
        compare(commands("go")[1].to, { section: 2, character: 1100 });
    }

    function test_a_book_of_pictures_has_no_search_and_no_heading_without_shares() {
        const pictures = Object.assign({}, testCase.opened, {
            characterCount: 2, sections: [{ length: 1, linear: true, size: null, side: null }, { length: 1, linear: true, size: null, side: null }],
            chapters: [{ title: "Omslag", depth: 0, place: { section: 1, character: 0 } }],
            reading: { progress: null, readAt: null, updatedAt: null, place: null }
        });
        const page = openReader({ "GET /api/books/fyr": pictures, "GET /api/books/fyr/search": paged([]) }, null, "?list=finds&q=blinkede").page;
        compare(page.panelTab, "");
        verify(!page.offersSearch && !page.searchButton.visible);
        verify(!page.takesSearch());
        keyClick(Qt.Key_O);
        compare(screenReader.read(page.panel).name, "Contents and bookmarks");
        tryCompare(page.panel.content.list, "count", 1);
        verify(!page.panel.content.heading.visible);
        page.panel.tabChosen("bookmarks");
        tryVerify(() => page.panel.content.message.text === "No bookmarks yet. While you read, press the ribbon in the upper bar or the key B.");
    }

    function test_a_bookmark_hangs_on_its_page_and_comes_back() {
        const f = openReader({
            // Each request makes another one.
            "PUT /api/books/fyr/bookmarks/2/200": () => Object.assign({}, testCase.highlight, { publicId: "b" + ++testCase.made, kind: "bookmark", start: 200, end: null, text: null, color: null, note: null, chapter: "Nordvejen", progress: 0.3 }),
            "DELETE /api/books/marks/b1": { ok: true, status: 204, data: null, error: "" }
        }, null, "", 2);
        const page = f.page;
        compare(page.bookmarkButton.tooltip, "Bookmark this page");
        keyClick(Qt.Key_B);
        tryCompare(page.ribbons, "count", 1);
        // At the outer corner of the left one of two pages, below the bar while that is there.
        compare(page.ribbons.itemAt(0).x, 112);
        compare(page.ribbons.itemAt(0).y, page.topBar.height);
        page.resting = true;
        compare(page.ribbons.itemAt(0).y, 0);
        compare(page.bookmarkButton.tooltip, "Remove the bookmark");
        keyClick(Qt.Key_B);
        tryCompare(page.ribbons, "count", 0);
        // A new bookmark has no notice, because its note is offered beside it.
        tryVerify(() => testCase.notices.length === 1);
        compare(testCase.notices[0].actionText, "Undo");
        compare(f.server.calls("PUT", "/api/books/fyr/bookmarks/2/200").length, 1);
        testCase.notices[0].action();
        tryCompare(page.ribbons, "count", 1);
    }

    function test_selected_words_are_highlighted_from_the_bar() {
        const f = openReader({ "POST /api/books/fyr/highlights": Object.assign({}, testCase.highlight, { start: 210, end: 225, note: null, color: "green" }) });
        const page = f.page;
        testCase.engine.pages.tell({ type: "selection", selected: { section: 2, start: 210, end: 225, text: "Fyret blinkede", box: { left: 400, top: 300, width: 90, height: 24 },
            hand: "mouse", settled: true, asked: false } });
        tryCompare(page.highlightBar, "visible", true);
        compare(page.selectionPlace, Qt.rect(400, 300, 90, 24));
        compare(page.highlightBar.y, 300 - 12 - page.highlightBar.height);
        page.highlightBar.colorChosen("green");
        tryVerify(() => f.server.last("POST", "/api/books/fyr/highlights") !== null);
        const sent = f.server.last("POST", "/api/books/fyr/highlights").body;
        compare([sent.section, sent.start, sent.end, sent.color], [2, 210, 225, "green"]);
        tryCompare(page.highlightBar, "visible", false);
    }

    readonly property var numberedNote: ({
        type: "note", label: "12", to: { section: 3, element: "n12" }, box: { left: 500, top: 400, width: 10, height: 12 }, hand: "mouse",
        content: [[{ text: "Se <kortet> i ", bold: false, italic: false, raised: false }, { text: "Havnen", bold: false, italic: true, raised: false },
            { text: ", som Ove Sprogøe tegnede efter hukommelsen den vinter, da fyret var lukket.", bold: false, italic: false, raised: false }]]
    })

    function test_a_note_opens_beside_its_number_and_leads_to_its_place() {
        const page = openReader().page, note = page.note;
        testCase.engine.pages.tell(testCase.numberedNote);
        tryCompare(note, "visible", true);
        verify(note.activeFocus);
        compare(screenReader.read(note).name, "Note 12");
        const paragraph = note.paragraphs.children[0];
        verify(paragraph.text.startsWith("Se &lt;kortet&gt; i <i>Havnen</i>, som"));
        compare(note.width, 360);
        verify(paragraph.height > 40 && paragraph.contentWidth <= note.width - 32, paragraph.height + " " + paragraph.contentWidth);
        compare(note.y + note.height, 400 - 12);
        keyClick(Qt.Key_Escape);
        tryCompare(note, "visible", false);
        verify(page.activeFocus);

        testCase.engine.pages.tell(testCase.numberedNote);
        tryCompare(note, "visible", true);
        // A press on a bar is a press elsewhere.
        mouseClick(page.topBar, 300, 20);
        tryCompare(note, "visible", false);
        testCase.engine.pages.tell(testCase.numberedNote);
        tryCompare(note, "visible", true);
        note.goButton.activate();
        tryVerify(() => commands("go").length === 1);
        compare(commands("go")[0].to, { section: 3, element: "n12" });
    }

    function test_a_screen_reader_hears_each_turn_also_when_the_place_sounds_the_same() {
        const page = openReader().page;
        const heard = () => {
            let said = [];
            tryVerify(() => (said = said.concat(screenReader.spoken())).length > 0);
            return said.concat(screenReader.spoken());
        };
        heard();
        see("turn", 2, 1500, 1504);
        compare(heard(), [page.reader.shownText]);
        const before = page.reader.shownText;
        see("turn", 2, 1504, 1508);
        compare(heard(), [before]);
        compare(page.reader.shownText, before);
        // New pages of the same place, after the window has another size for example, are no turn.
        see("layout", 2, 1504, 1507);
        wait(50);
        compare(screenReader.spoken(), []);
    }

    function test_a_screen_reader_hears_a_note_and_tab_leads_to_its_button() {
        const page = openReader().page, note = page.note;
        screenReader.spoken();
        testCase.engine.pages.tell(testCase.numberedNote);
        tryCompare(note, "visible", true);
        let said = [];
        tryVerify(() => {
            said = said.concat(screenReader.spoken());
            return said.some(text => text.startsWith("Note 12. Se <kortet> i Havnen, som Ove Sprogøe"));
        });
        keyClick(Qt.Key_Tab);
        verify(note.goButton.activeFocus);
    }

    function test_a_long_note_scrolls_with_the_keys() {
        const page = openReader().page, note = page.note;
        const lines = Array.from({ length: 40 }, (_, index) => [{ text: "Linje " + index, bold: false, italic: false, raised: false }]);
        testCase.engine.pages.tell(Object.assign({}, testCase.numberedNote, { content: lines }));
        tryCompare(note, "visible", true);
        tryCompare(note, "height", page.pagesArea.height / 2);
        const flickable = note.area.contentItem;
        tryVerify(() => flickable.contentHeight > flickable.height);
        keyClick(Qt.Key_Down);
        compare(flickable.contentY, 40);
        for (let count = 0; count < 9; ++count) keyClick(Qt.Key_PageDown);
        compare(flickable.contentY, flickable.contentHeight - flickable.height);
        compare(commands("key").length, 0);
        // The other keys mean the pages.
        keyClick(Qt.Key_Right);
        verify(commands("key").length + commands("turn").length === 1);
    }

    function test_in_a_narrow_window_the_note_is_a_sheet_and_the_slider_stands_above_the_words() {
        const page = openReader({}, { width: 700, height: 800 }).page, bar = page.placeSlider;
        verify(page.narrow);
        verify(page.bottomBar.height > page.topBar.height);
        verify(bar.slider.y + bar.slider.height <= bar.chapterText.y);
        compare(bar.slider.width, bar.width);
        testCase.engine.pages.tell(testCase.numberedNote);
        tryCompare(page.note, "visible", true);
        compare([page.note.x, page.note.width, page.note.y + page.note.height], [0, 700, 800]);
    }

    function test_the_way_back_stands_in_the_bar_and_never_loses_its_share() {
        const page = openReader().page, bar = page.placeSlider, back = page.returnButton;
        const length = bar.slider.width;
        verify(!back.visible);
        see("jump", 2, 1500, 1900);
        tryCompare(back, "visible", true);
        compare(screenReader.read(back.button).name, "Back to Nordvejen, 42\u00a0%");
        const at = page.mapFromItem(back, 0, 0);
        compare(at.x, 16);
        verify(at.y > page.bottomBar.y);
        // The chapter stands behind it, and the slider keeps its length.
        verify(bar.chapterText.visible && bar.chapterText.x >= back.width);
        compare(bar.slider.width, length);
        page.parent.width = 720;
        waitForPolish(testCase.Window.window);
        verify(back.startText.width < back.startText.implicitWidth, "the name of the chapter is cut");
        compare(back.endingText.text, " 42\u00a0%");
        verify(back.endingText.width >= back.endingText.implicitWidth);
        verify(back.mapFromItem(back.endingText, back.endingText.width, 0).x <= back.width);
        // It follows the last letter that is there, and both stand in the middle of the button, on whole pixels.
        verify(Math.abs(back.endingText.x - back.startText.contentWidth) <= 1, back.endingText.x + " behind " + back.startText.contentWidth);
        const left = back.mapFromItem(back.startText, 0, 0).x, right = back.width - back.mapFromItem(back.endingText, back.endingText.width, 0).x;
        verify(Math.abs(left - right) < 2, left + " and " + right);

        // In narrow pages it takes the place of the chapter and the minutes.
        page.parent.width = 390;
        waitForPolish(testCase.Window.window);
        verify(back.visible && !bar.chapterText.visible && !bar.timeText.visible);
        verify(bar.shareText.visible);
        verify(page.mapFromItem(back, 0, 0).y > page.mapFromItem(bar.slider, 0, bar.slider.height).y - 1, "below the slider");
        click(back);
        tryVerify(() => commands("go").length === 1);
        compare(commands("go")[0].to, { section: 2, character: 200 });
        see("jump", 2, 200, 700);
        tryCompare(back, "visible", false);
        verify(bar.chapterText.visible && bar.timeText.visible);
    }

    function test_the_words_of_a_page_end_above_the_bar() {
        const page = openReader({}, { width: 700, height: 800 }).page;
        const narrow = page.bottomBar.height;
        compare(commands("open")[0].look.roomBelow, narrow + 8);
        page.parent.width = 900;
        tryVerify(() => commands("look").length > 0);
        verify(page.bottomBar.height < narrow);
        compare(commands("look")[commands("look").length - 1].look.roomBelow, page.bottomBar.height + 8);
    }

    function test_the_finds_of_a_book_follow_each_other_in_the_place_of_the_minutes() {
        const second = Object.assign({}, testCase.found, { words: [[1610, 1618]] });
        const f = openReader({ "GET /api/books/fyr/search": paged([testCase.found, second]) }), page = f.page, strip = page.findStrip;
        page.takesSearch();
        type("blinkede");
        keyClick(Qt.Key_Return);
        tryCompare(strip, "visible", true);
        compare(strip.count.text, "2 finds");
        verify(!page.placeSlider.timeText.visible);
        keyClick(Qt.Key_F3);
        tryVerify(() => commands("go").length === 1);
        compare(commands("go")[0].to, { section: 2, character: 1110 });
        const marked = commands("finds")[commands("finds").length - 1].finds;
        compare(marked.map(find => find.chosen === true), [true, false]);
        see("jump", 2, 1100, 1500);
        compare(strip.count.text, "1 of 2");
        page.closePanel();
        // In narrow pages the strip has the lower row but for the share.
        page.parent.width = 390;
        waitForPolish(testCase.Window.window);
        verify(!page.returnButton.visible && !page.placeSlider.chapterText.visible && page.placeSlider.shareText.visible);
        verify(page.mapFromItem(strip, strip.width, 0).x <= page.mapFromItem(page.placeSlider.shareText, 0, 0).x);
        click(strip.endButton);
        tryCompare(strip, "visible", false);
        verify(page.returnButton.visible);
    }

    function test_the_selected_words_of_a_book_are_searched_from_their_bar() {
        const f = openReader({ "GET /api/books/fyr/search": paged([testCase.found]) }), page = f.page;
        testCase.engine.pages.tell({ type: "selection", selected: { section: 2, start: 1110, end: 1118, text: "blinkede", box: { left: 400, top: 300, width: 90, height: 24 },
            hand: "mouse", settled: true, asked: false, around: { before: "", after: "" } } });
        tryCompare(page.highlightBar, "visible", true);
        waitForPolish(testCase.Window.window);
        compare(screenReader.read(page.highlightBar.searchButton).name, "Search this book");
        mouseClick(page.highlightBar.searchButton);
        compare(page.panelTab, "search");
        tryCompare(page.panel.content.field, "text", "blinkede");
        tryCompare(page.findStrip, "visible", true);
        compare(f.router.query.q, "blinkede");
    }

    function test_the_end_of_a_book_leads_to_the_next_one_in_its_place() {
        const f = openReader({ "GET /api/books": paged([book(), book({ publicId: "ferry", title: "Færgen" })]), "GET /api/books/ferry": { ok: false, status: 404, data: null, error: "" } });
        const page = f.page, offer = page.placeSlider.wayOnButton;
        verify(!offer.visible);
        see("turn", 3, 500, 1000);
        tryCompare(offer, "visible", true);
        compare(offer.text, "Next book: Færgen");
        verify(!page.placeSlider.timeText.visible);
        const length = f.router.historyLength;
        click(offer);
        compare(f.router.path, "/reading/books/ferry/read");
        compare(f.router.historyLength, length);
    }

    function test_the_end_of_a_book_without_a_next_one_leads_to_all_books() {
        const f = openReader({ "GET /api/books": paged([book()]) }), page = f.page;
        see("turn", 3, 500, 1000);
        tryCompare(page.placeSlider.wayOnButton, "visible", true);
        compare(page.placeSlider.wayOnButton.text, "All books");
        click(page.placeSlider.wayOnButton);
        compare(f.router.path, "/reading/books");
    }

    function test_what_is_enlarged_has_a_way_back_and_no_bars() {
        const page = openReader().page;
        compare(commands("open")[0].enlarges, true);
        testCase.engine.pages.tell({ type: "enlarged", part: "picture" });
        tryCompare(page.shrinkButton, "visible", true);
        compare(page.shrinkButton.text, "Whole page");
        verify(!page.controls.visible);
        click(page.shrinkButton);
        tryVerify(() => commands("key").some(command => command.key === "Escape"));
        testCase.engine.pages.tell({ type: "enlarged", part: null });
        tryCompare(page.shrinkButton, "visible", false);
        verify(page.controls.visible);
        // Escape does the same, and leaves the book open.
        testCase.engine.pages.tell({ type: "enlarged", part: "table" });
        tryCompare(page.shrinkButton, "visible", true);
        const before = commands("key").length;
        keyClick(Qt.Key_Escape);
        tryVerify(() => commands("key").length === before + 1);
        verify(page.reading);
    }

    function test_each_of_two_pages_of_a_book_has_a_button_for_its_bookmark() {
        const made = { publicId: "b9", kind: "bookmark", section: 2, start: 450, end: null, text: null, color: null, note: null, chapter: "Nordvejen", progress: 0.36 };
        const f = openReader({ "PUT /api/books/fyr/bookmarks/2/450": made }, null, "", 2), page = f.page;
        compare(page.ribbonRow.count, 2);
        const [left, right] = [page.ribbonRow.itemAt(0), page.ribbonRow.itemAt(1)];
        compare(screenReader.read(right).name, "Bookmark the right page");
        verify(left.x < right.x);
        verify(!left.sign.visible && !right.sign.visible);
        mouseMove(page, 1100 - 60, page.topBar.height + 60);
        verify(right.sign.visible && !left.sign.visible);
        mouseMove(page, 100 + 60, page.topBar.height + 60);
        verify(left.sign.visible && !right.sign.visible);
        click(right);
        tryCompare(right, "label", "Remove the bookmark of the right page");
        tryCompare(page.noteOffer, "visible", true);
        // Towards the middle of its page.
        verify(page.noteOffer.x + page.noteOffer.width <= right.x + 12);
        see("turn", 2, 800, 1200);
        verify(!page.noteOffer.visible);
        compare(page.ribbonRow.count, 0);
    }

    function test_the_ribbon_of_a_noted_bookmark_in_a_book_opens_the_note() {
        const made = { publicId: "b9", kind: "bookmark", section: 2, start: 450, end: null, text: null, color: null, note: "Ove Sprogøe", chapter: "Nordvejen", progress: 0.36 };
        const f = openReader({ "GET /api/books/fyr/marks": [made], "DELETE /api/books/marks/b9": { ok: true, status: 204, data: null, error: "" } }, null, "", 2), page = f.page;
        const asked = [];
        const ask = mark => asked.push(mark);
        PageMarks.noteRequested.connect(ask);
        tryVerify(() => page.ribbonRow.count === 2 && page.ribbonRow.itemAt(1).label === "Edit the note of the right page");
        tryCompare(page.ribbons, "count", 1);
        verify(page.ribbons.itemAt(0).noted);
        click(page.ribbonRow.itemAt(1));
        compare(asked.length, 1);
        compare([asked[0].bookId, asked[0].markId, asked[0].note, asked[0].title], ["fyr", "b9", "Ove Sprogøe", "Nordvejen, 36\u00a0%"]);
        compare(f.server.calls("DELETE", "/api/books/marks/b9").length, 0);
        // A page alone has the button only for its note.
        see("turn", 2, 400, 700);
        compare(page.ribbonRow.count, 1);
        compare(screenReader.read(page.ribbonRow.itemAt(0)).name, "Edit the note of this page");
        see("turn", 2, 800, 1200);
        compare(page.ribbonRow.count, 0);
        PageMarks.noteRequested.disconnect(ask);
    }

    function test_a_book_has_four_typefaces_whose_files_the_book_view_gets() {
        const page = openReader().page, view = page.viewPanel;
        const rules = testCase.engine.pages.fontRules();
        verify(rules.includes("Literata Variable") && rules.includes("url(fonts/reading/literata-latin-wght-normal.woff2)"));
        openView(page);
        compare(view.typefaceOptions.model.map(choice => choice.label), ["As printed", "Sans-serif", "Serif", "Easy to read"]);
        verify(view.typefaceOptions.buttons.itemAt(0).checked);
        mouseClick(view.typefaceOptions.buttons.itemAt(3));
        const look = () => commands("look")[commands("look").length - 1].look;
        tryVerify(() => commands("look").length > 0 && look().simpleFont.startsWith("\"Atkinson Hyperlegible Next Variable\", \"Geist\""));
        compare(look().simpleSpacing, { letters: 0.05, words: 0.18 });
        verify(look().simple);
        view.typefaceOptions.chosen("sans");
        view.typefaceOptions.chosen("printed");
        tryVerify(() => !look().simple);
        view.panel.close();
    }

    function test_the_focus_goes_back_to_the_button_that_has_opened_a_book() {
        const f = connect({ "GET /api/books/fyr": testCase.opened }), router = at("/reading/books/fyr");
        const open = () => {
            const page = create(bookComponent, { client: f.client, router: router, params: { publicId: "fyr" } });
            page.focusInitial();
            tryCompare(page.contents.list, "count", 3);
            return page;
        };
        const first = open();
        keyClick(Qt.Key_Shift);
        first.readButton.forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Return);
        compare(router.path, "/reading/books/fyr/read");
        first.destroy();
        router.back();
        const second = open();
        tryCompare(second.readButton, "activeFocus", true);
        // After a chapter has opened it the button leaves the focus to the list.
        second.contents.chapterPressed(second.book.chapters[1]);
        second.destroy();
        router.back();
        const third = open();
        wait(50);
        verify(third.readButton.visible && !third.readButton.activeFocus);
    }

    function test_a_link_out_of_the_book_is_asked_about() {
        const page = openReader().page, dialog = page.linkDialog;
        testCase.engine.pages.tell({ type: "link", to: { address: "https://baander.app/fyr?side=2" }, hand: "mouse" });
        tryCompare(dialog, "opened", true);
        compare(dialog.title, "Open baander.app in the browser?");
        compare(dialog.message, "https://baander.app/fyr?side=2");
        compare(dialog.confirmText, "Open");
        dialog.reject();
        tryCompare(dialog, "visible", false);
        tryVerify(() => page.reader.link === null);
        verify(page.activeFocus);
    }

    function openView(page) {
        click(page.viewPanel.button);
        tryCompare(page.viewPanel.panel, "opened", true);
        waitForPolish(testCase.Window.window);
    }

    function test_the_panel_view_changes_the_look_and_stays_open() {
        const page = openReader(null, { width: 1200, height: 650 }).page, view = page.viewPanel;
        openView(page);
        compare(Array.from(view.groups.children).filter(item => item.visible).map(item => item.heading || item.text),
                ["Pages", "Text size, 100\u00a0%", "Typeface", "Margins", "Lines", "Paper"]);
        verify(view.scroller.contentItem.contentHeight <= view.panel.height, "a low window has all of it: " + view.scroller.contentItem.contentHeight);
        verify(view.panel.y + view.panel.height <= 650 - 8 && view.helpButton.visible, view.panel.y + view.panel.height);
        verify(view.helpButton.mapToItem(view.panel.contentItem, 0, view.helpButton.height).y <= view.panel.height);
        mouseClick(view.sizeSteps.buttons.itemAt(0));
        tryVerify(() => commands("look").length === 1);
        verify(Math.abs(commands("look")[0].look.size - 19.8) < 0.01, commands("look")[0].look.size);
        compare(view.sizeSteps.heading, "Text size, 110\u00a0%");
        verify(view.panel.opened);
        // The bar that it hangs on stays as long.
        wait(3300);
        verify(view.panel.opened && !page.resting);
        mouseClick(view.typefaceOptions.buttons.itemAt(1));
        tryVerify(() => view.typefaceOptions.value === "sans");
        const look = commands("look")[1].look;
        compare(look.simple, true);
        verify(look.simpleFont.startsWith("\"Geist\""));
        view.typefaceOptions.chosen("printed");
        view.panel.close();
        tryCompare(page, "resting", true, 6000);
    }

    function test_a_part_that_is_missing_is_asked_for_again() {
        const page = openReader().page;
        verify(!page.failure.visible);
        testCase.engine.pages.tell({ type: "section", section: 3, state: "failed" });
        tryCompare(page.failure, "visible", true, 10000);
        page.failureRetry.activate();
        tryVerify(() => commands("retry").length > 0);
    }

    function test_without_the_module_the_reader_says_what_to_install() {
        testCase.engine.installed = false;
        const f = connect(readerRoutes());
        const router = at("/reading/books/fyr/read");
        const page = create(readerComponent, { client: f.client, router: router, params: { publicId: "fyr" } });
        tryCompare(page.notice, "visible", true);
        // Only Linux has a package of its own for it.
        verify(page.reader.message.includes(Qt.platform.os === "linux" ? "baander-books" : "Install Bånder again"), page.reader.message);
        tryCompare(page, "noticeName", "Fyrmesteren");
        verify(!page.reading);
        // Installed meanwhile, the next try opens the book.
        testCase.engine.installed = true;
        page.retryButton.activate();
        tryVerify(() => testCase.engine.pages !== null);
        testCase.engine.pages.tell({ type: "ready" });
        tryVerify(() => commands("open").length === 1);
        see("open", 2, 200, 700);
        tryCompare(page, "reading", true);
    }

    function test_while_the_server_prepares_the_book_the_cover_stands_there() {
        const f = connect(readerRoutes({ "GET /api/books/fyr/files": { ok: false, status: 503, data: null, error: "", errorReason: "book_not_ready", retryAfterSeconds: 5 } }));
        const page = create(readerComponent, { client: f.client, router: at("/reading/books/fyr/read"), params: { publicId: "fyr" } });
        const opening = findChild(page, "bookOpening");
        tryVerify(() => page.reader.status === "preparing");
        verify(opening.visible && !page.notice.visible);
        verify(findChild(page, "bookOpeningText").text.length > 0);
        verify(!findChild(page, "readerControls").visible);
    }

    // ---- With magazines ----

    function test_the_start_page_goes_on_with_issues_and_books_in_one_row() {
        const f = connect({
            "GET /api/user/continue-reading": paged([testCase.harbour]),
            "GET /api/user/continue-reading/books": paged([book(), book({ publicId: "bro", title: "Broen", reading: { progress: 0.1, readAt: null, updatedAt: "2026-12-31T19:00:00+00:00" } })]),
            "GET /api/reading/publications": paged([]), "GET /api/books": paged([book()])
        });
        const router = at("/reading");
        const page = create(homeComponent, { client: f.client, router: router });
        tryCompare(page.unfinishedCards.list, "count", 3);
        const card = index => page.unfinishedCards.list.itemAtIndex(index);
        tryVerify(() => [0, 1, 2].every(index => card(index) !== null));
        compare([0, 1, 2].map(index => card(index).name), ["Broen", "Harbour Weekly", "Fyrmesteren"]);
        verify(page.lastBooks.visible);
        click(card(0).cover);
        compare(router.path, "/reading/books/bro/read");
    }

    function test_a_member_with_books_alone_sees_nothing_of_magazines() {
        const f = connect({ "GET /api/libraries": libraries(["book"]), "GET /api/user/continue-reading/books": paged([]), "GET /api/user/continue-reading": paged([]), "GET /api/books": paged([book()]) });
        const page = create(homeComponent, { client: f.client, router: at("/reading") });
        tryCompare(page.lastBooks.cards, "count", 1);
        verify(!page.titleCards.parent.visible);
        verify(page.nothingBegun.visible);
    }

    function test_words_are_found_in_the_text_of_books() {
        const f = connect({
            "GET /api/books/search": paged([{ book: testCase.fyr, passageCount: 9, finds: [testCase.found] }]),
            "GET /api/reading/search": { total: 0, issues: [] }
        });
        const router = at("/reading?q=blinkede");
        const page = create(homeComponent, { client: f.client, router: router });
        tryCompare(page.passages.cards, "count", 1);
        verify(page.results.visible);
        const card = page.passages.cards.itemAt(0);
        compare(screenReader.read(card.rows.itemAt(0)).name, "Broen, 52\u00a0%, Fyret blinkede to gange");
        click(card.rows.itemAt(0));
        compare(router.route, "/reading/books/fyr/read?section=2&character=1110&q=blinkede");
        card.allLink.clicked();
        compare(router.route, "/reading/books/fyr/read?section=2&character=1110&list=finds&q=blinkede");
    }

    function test_a_bookmark_without_a_note_shows_the_words_that_stand_there() {
        const mark = (id, words, note) => Object.assign({}, testCase.highlight, {
            publicId: id, kind: "bookmark", start: 1100 + Number(id.slice(1)), end: null, text: null, color: null, words: words, note: note
        });
        const marks = [mark("b1", "Bådene lå tæt ved molen…", null), mark("b2", "Ingen så det…", "Spørg Ove"), mark("b3", null, null)];
        const page = openReader({ "GET /api/books/fyr/marks": marks }).page;
        page.openPanel("bookmarks");
        const row = index => page.panel.content.list.itemAtIndex(index);
        tryCompare(page.panel.content.list, "count", 3);
        tryVerify(() => row(2) !== null);
        compare([0, 1, 2].map(index => row(index).noteText.text), ["Bådene lå tæt ved molen…", "Spørg Ove", ""]);
        verify(!row(2).noteText.visible);
        verify(screenReader.read(row(0)).name.endsWith("Bådene lå tæt ved molen…"));

        const f = connect({ "GET /api/user/reading-marks": paged([]), "GET /api/user/book-marks": paged(marks.map(one => Object.assign({ book: testCase.fyr }, one))) });
        const all = create(marksComponent, { client: f.client, router: at("/reading/bookmarks?in=books") });
        tryCompare(all.rows, "count", 3);
        compare([0, 1, 2].map(index => all.rows.itemAt(index).noteText.text), ["Bådene lå tæt ved molen…", "Spørg Ove", ""]);
    }

    Component { id: placeComponent; PlaceName {} }

    function test_the_share_of_a_long_chapter_follows_its_last_letter() {
        const place = create(placeComponent, { title: "The Long Road to the Northern Harbour, 38\u00a0%", chapter: "The Long Road to the Northern Harbour", width: 160 });
        const [chapter, share] = Array.from(place.children);
        for (let width = 140; width <= 200; width += 3) {
            place.width = width;
            verify(place.cut);
            verify(Math.abs(share.x - chapter.contentWidth) <= 1, share.x + " behind " + chapter.contentWidth);
            verify(share.x + share.width <= width);
            // The comma goes with the name.
            compare(share.text, " 38\u00a0%");
        }
        place.width = 600;
        verify(!place.cut);
        compare(share.x, chapter.width);
    }

    function test_the_bookmarks_in_books_have_a_tab() {
        const mark = Object.assign({}, testCase.highlight, { book: testCase.fyr });
        const f = connect({ "GET /api/user/reading-marks": paged([]), "GET /api/user/book-marks": paged([mark]) });
        const router = at("/reading/bookmarks?in=books");
        const page = create(marksComponent, { client: f.client, router: router });
        tryCompare(page.rows, "count", 1);
        verify(page.tabs.visible);
        compare(page.tabs.currentKey, "books");
        compare(screenReader.read(page.rows.itemAt(0)).name, "Fyrmesteren by Ghita Nørby, Yellow highlight, Broen, 52\u00a0%, Fyret blinkede, Ove");
        click(page.rows.itemAt(0));
        compare(router.route, "/reading/books/fyr/read?section=2&character=1100");
        page.tabs.select("issues");
        compare(router.route, "/reading/bookmarks");
        tryCompare(page.rows, "count", 0);
    }

    function test_a_bookmark_in_the_list_of_all_books_gets_a_note_and_is_removed() {
        const mark = Object.assign({}, testCase.highlight, { publicId: "b1", kind: "bookmark", end: null, text: null, color: null, note: null, book: testCase.fyr });
        const f = connect({ "GET /api/user/reading-marks": paged([]), "GET /api/user/book-marks": paged([mark]),
            "PUT /api/books/marks/b1": Object.assign({}, mark, { note: "Ove Sprogøe" }), "DELETE /api/books/marks/b1": { ok: true, status: 204, data: null, error: "" } });
        const page = create(marksComponent, { client: f.client, router: at("/reading/bookmarks?in=books") });
        tryCompare(page.rows, "count", 1);
        const shown = page.rows.itemAt(0).mark;
        const problems = [];
        PageMarks.saveNote(shown, "Ove Sprogøe", problem => problems.push(problem));
        tryCompare(problems, "length", 1);
        compare(problems[0], "");
        compare(f.server.last("PUT", "/api/books/marks/b1").body.note, "Ove Sprogøe");
        PageMarks.remove(shown);
        tryCompare(page.rows, "count", 0);
        tryVerify(() => f.server.last("DELETE", "/api/books/marks/b1") !== null);
        compare(testCase.notices.filter(notice => notice.kind === "error"), []);
    }

    function test_the_general_search_finds_books() {
        const f = connect({
            "GET /api/books": paged([book()]), "GET /api/books/authors": paged([]), "GET /api/books/series": paged([]),
            "GET /api/reading/publications": paged([]), "GET /api/reading/issues": paged([])
        });
        const router = at("/search?q=fyr&scope=ebooks");
        const page = create(searchComponent, { client: f.client, router: router });
        tryCompare(page.bookResults.bookCards, "count", 1);
        // One read of the libraries tells the page all that it needs of them.
        compare(f.server.reads("/api/libraries"), 1);
        verify(page.readingResults.visible);
        page.bookResults.insideLink.clicked();
        compare(router.route, "/reading?q=fyr");

        const spotlight = create(spotlightComponent, { client: f.client, offersReading: true, offersBooks: true });
        spotlight.open();
        tryCompare(spotlight, "opened", true);
        spotlight.input.text = "fyr";
        tryVerify(() => spotlight.rows.some(row => row.kind === "book"));
        const index = spotlight.rows.findIndex(row => row.kind === "book");
        compare(spotlight.rows[index - 1].label, "Books");
        spy.clear();
        spy.target = spotlight;
        spy.signalName = "navigateRequested";
        spotlight.choose(index);
        compare(spy.count, 1);
        compare(spy.signalArguments[0][0], "/reading/books/fyr");
        spy.target = null;
    }
}
