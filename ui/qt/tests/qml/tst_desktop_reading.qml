import QtQuick
import QtQuick.Window
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** The pages of magazines and newspapers, the reader and the corrections, over the client core and a server of the test. */
TestCase {
    id: testCase
    name: "DesktopReading"
    when: windowShown
    width: 1440
    height: 900

    ScreenReader { id: screenReader }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: serverComponent; FakeServer {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: homeComponent; ReadingHomePage {} }
    Component { id: titlesComponent; ReadingTitlesPage {} }
    Component { id: titleComponent; ReadingTitlePage {} }
    Component { id: readerComponent; IssueReaderPage {} }
    Component { id: detailsComponent; IssueDetails { width: 336; height: 900 } }
    Component { id: reviewComponent; ReadingReviewSection { width: 560 } }
    Component { id: searchComponent; SearchPage {} }
    Component { id: hostComponent; Item { width: 1440; height: 900 } }
    Component { id: shellComponent; DesktopShell {} }

    /** Takes the selections of the cards, as the shell does. */
    Component {
        id: panelComponent
        QtObject {
            id: panel
            property var router: null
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
    }

    // ---- What the server says ----

    readonly property var harbour: ({ publicId: "harbour", title: "Harbour Weekly" })

    function issue(id, over) {
        return Object.assign({
            publicId: id, publication: testCase.harbour, designation: { date: "2026-12-31", week: null, number: 53, year: 2026 },
            pageCount: 7, coverUrl: null, state: "readable", reading: { page: null, readAt: null, updatedAt: null }, libraryPublicId: "press"
        }, over || {});
    }

    function detail(id, over) {
        return Object.assign(issue(id), { pageSizes: [], hasText: false, canDownload: true }, over || {});
    }

    function paged(rows) {
        return { ok: true, status: 200, data: { data: rows, meta: { current_page: 1, last_page: 1, per_page: 50, total: rows.length } }, error: "" };
    }

    function picture() { return { ok: true, status: 200, file: Qt.resolvedUrl("cover.png") }; }

    /** A server and a client over it. */
    function connect(routes) {
        const server = createTemporaryObject(serverComponent, testCase, { routes: routes });
        const client = createTemporaryObject(clientComponent, testCase, { server: server });
        tryCompare(client, "current", true);
        testCase.desktopClient = client;
        return { server: server, client: client };
    }

    function at(path) {
        const router = createTemporaryObject(routerComponent, testCase);
        router.navigate(path);
        return router;
    }

    function readerRoutes(over) {
        const routes = { "GET /api/reading/issues/winter": detail("winter"), "PUT /api/reading/issues/winter/position": { page: 2, readAt: null } };
        for (let page = 1; page <= 7; ++page) {
            routes["GET /api/reading/issues/winter/pages/" + page] = picture();
            routes["GET /api/reading/issues/winter/pages/" + page + "/text"] = { page: page, text: "Words of page " + page };
        }
        return Object.assign(routes, over || {});
    }

    /** The reader with an issue of seven pages on a stage of this width, at the `page` of a search result if one is given. */
    function openReader(over, size, page) {
        const place = create(hostComponent, size || { width: 1200, height: 800 });
        const f = connect(readerRoutes(over));
        const router = at("/reading/publications/harbour");
        router.navigate("/reading/issues/winter" + (page ? "?page=" + page : ""));
        const reader = createTemporaryObject(readerComponent, place, { client: f.client, router: router, params: { publicId: "winter" } });
        tryVerify(() => reader.reader.status !== "opening");
        reader.focusInitial();
        return Object.assign(f, { router: router, page: reader });
    }

    /** Clicks an item that has just come, once it has its place. */
    function click(item) {
        waitForPolish(testCase.Window.window);
        mouseClick(item);
    }

    function sheet(page, key) { return findChild(page, "readerSheet-" + key); }

    // ---- Dates ----

    function test_an_issue_is_named_in_the_words_of_the_locale_data() {
        return [
            { tag: "en_GB", day: "d MMMM yyyy", month: "LLLL yyyy" },
            { tag: "en_US", day: "MMMM d, yyyy", month: "LLLL yyyy" },
            { tag: "da_DK", day: "d. MMMM yyyy", month: "LLLL yyyy" },
            { tag: "de_DE", day: "d. MMMM yyyy", month: "LLLL yyyy" },
            { tag: "es_ES", day: "d 'de' MMMM 'de' yyyy", month: "LLLL 'de' yyyy" },
            { tag: "ja_JP", day: "yyyy年M月d日", month: "yyyy年M月" },
            { tag: "hu_HU", day: "yyyy. MMMM d.", month: "yyyy. LLLL" }
        ];
    }

    function test_an_issue_is_named_in_the_words_of_the_locale(data) {
        const words = SystemDates.wordsOf(Qt.locale(data.tag));
        compare(words.day, data.day);
        compare(words.month, data.month);
        compare(words.months.length, 12);
        compare(words.monthsAlone.length, 12);
    }

    // ---- Pages ----

    function test_the_home_page_goes_on_with_issues_and_previews_titles() {
        const f = connect({
            "GET /api/user/continue-reading": paged([issue("winter", { reading: { page: 3, readAt: null } })]),
            "GET /api/reading/publications": paged([
                { publicId: "harbour", title: "Harbour Weekly", issueCount: 2, unreadCount: 2, latestIssue: issue("winter") },
                { publicId: "garden", title: "Garden Almanac", issueCount: 1, unreadCount: 0,
                  latestIssue: issue("almanac", { publication: { publicId: "garden", title: "Garden Almanac" }, designation: { date: null, week: null, number: null, year: null } }) }
            ])
        });
        const router = at("/reading");
        const panel = createTemporaryObject(panelComponent, testCase, { router: router });
        DesktopSelection.host = panel;
        const page = create(homeComponent, { client: f.client, router: router });
        tryCompare(page.titleCards, "count", 2);
        tryCompare(page.unfinishedCards.list, "count", 1);

        waitForPolish(testCase.Window.window);
        const begun = page.unfinishedCards.list.itemAtIndex(0);
        compare(screenReader.read(begun).name, "Harbour Weekly, 31 December 2026, Page 3 of 7");
        const harbour = page.titleCards.itemAt(0);
        compare(screenReader.read(harbour).name, "Harbour Weekly, 31 December 2026, 2 unread");
        compare(screenReader.read(page.titleCards.itemAt(1)).name, "Garden Almanac, Read");

        mouseClick(harbour.cover);
        compare(panel.contextPanel.details.publicId, "winter");
        verify(harbour.selected);
        verify(!begun.selected);
        compare(router.path, "/reading");
        keyClick(Qt.Key_Return);
        compare(router.path, "/reading/publications/harbour");

        // A title with one issue opens that one.
        router.back();
        mouseClick(page.titleCards.itemAt(1).nameText);
        compare(router.path, "/reading/issues/almanac");
        router.back();
        mouseClick(begun.cover);
        compare(router.path, "/reading/issues/winter");
    }

    function test_the_home_page_says_that_there_is_nothing() {
        const f = connect({ "GET /api/user/continue-reading": paged([]), "GET /api/reading/publications": paged([]) });
        const page = create(homeComponent, { client: f.client, router: at("/reading") });
        tryCompare(page.titlesState.emptyState, "visible", true);
        compare(page.titlesState.emptyTitle, "No magazines or newspapers yet");
        verify(page.nothingBegun.visible);
    }

    function test_a_list_that_did_not_come_says_so_and_can_be_asked_for_again() {
        const f = connect({ "GET /api/user/continue-reading": paged([]) });
        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/publications": f.server.refusal(500, "") });
        const page = create(homeComponent, { client: f.client, router: at("/reading") });
        tryCompare(page.titlesState, "errorMessage", "Titles could not be loaded.");
        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/publications": paged([
            { publicId: "harbour", title: "Harbour Weekly", issueCount: 2, unreadCount: 2, latestIssue: issue("winter") }]) });
        page.titlesState.retryButton.activate();
        tryCompare(page.titleCards, "count", 1);
    }

    function test_the_titles_are_searched_and_paged_by_the_route() {
        const asked = query => ({
            ok: true, status: 200, error: "",
            data: { data: [{ publicId: "t" + query.page, title: "Title " + query.page, issueCount: 2, unreadCount: 1, latestIssue: null }],
                meta: { current_page: query.page, last_page: 3, per_page: 1, total: 3 } }
        });
        const f = connect({ "GET /api/reading/publications": asked });
        const router = at("/reading/publications?page=2");
        const page = create(titlesComponent, { client: f.client, router: router });
        tryCompare(page.titles, "page", 2);
        tryVerify(() => page.cards.count === 1 && page.cards.itemAt(0).name === "Title 2");
        click(page.pager.nextButton);
        compare(router.route, "/reading/publications?page=3");
        tryVerify(() => page.cards.count === 1 && page.cards.itemAt(0).name === "Title 3");
        verify(!page.pager.nextButton.enabled);

        page.searchField.focusInput();
        keyClick("h");
        keyClick("a");
        keyClick(Qt.Key_Return);
        compare(router.route, "/reading/publications?q=ha");
        tryVerify(() => f.server.last("GET", "/api/reading/publications").query.q === "ha");
        compare(f.server.last("GET", "/api/reading/publications").query.page, 1);
        router.back();
        tryCompare(page.titles, "page", 3);
        compare(page.searchField.text, "");
    }

    function test_the_issues_of_a_title_stand_under_their_years() {
        const f = connect({
            "GET /api/reading/publications/harbour": { publicId: "harbour", title: "Harbour Weekly", issueCount: 3, unreadCount: 2, latestIssue: null },
            "GET /api/reading/publications/harbour/issues": paged([
                issue("new", { designation: { date: "2027-01-07", week: null, number: 1, year: 2027 } }),
                issue("winter", { reading: { page: 3, readAt: null } }),
                issue("autumn", { designation: { date: null, week: 40, number: null, year: 2026 }, state: "damaged", reading: { page: null, readAt: "2026-10-01T00:00:00Z" } })
            ])
        });
        const page = create(titleComponent, { client: f.client, router: at("/reading/publications/harbour"), params: { publicId: "harbour" } });
        tryCompare(page.years, "count", 2);
        compare(page.header.title, "Harbour Weekly");
        compare(page.header.subtitle, "3 issues, 2 unread");
        compare(page.years.itemAt(0).group.label, "2027");
        compare(page.years.itemAt(1).cards.count, 2);
        compare(screenReader.read(page.years.itemAt(1).cards.itemAt(0)).name, "31 December 2026, No. 53, Page 3 of 7");
        compare(screenReader.read(page.years.itemAt(1).cards.itemAt(1)).name, "Week 40, 2026, Damaged file, Read");
    }

    function test_a_title_that_is_gone_says_so() {
        const f = connect({});
        const gone = f.server.refusal(404, "Not found");
        f.server.routes = { "GET /api/reading/publications/harbour": gone, "GET /api/reading/publications/harbour/issues": gone };
        const page = create(titleComponent, { client: f.client, router: at("/reading/publications/harbour"), params: { publicId: "harbour" } });
        tryCompare(page.stateView, "errorMessage", "This title is no longer in your libraries.");
        verify(!page.stateView.retryButton.visible);
    }

    // ---- Details and corrections ----

    readonly property var copies: [
        { publicId: "first", path: "Harbour Weekly/2026/harbour 31 december.pdf", size: 48234496, available: true, hasText: true, pageCount: 7 },
        { publicId: "second", path: "Harbour Weekly/2026/harbour week 53.pdf", size: 91331000, available: false, hasText: true, pageCount: 7 }
    ]

    function openDetails(over, routes) {
        const f = connect(Object.assign({ "GET /api/reading/issues/winter": detail("winter", over) }, routes || {}));
        const view = create(detailsComponent, { client: f.client, issueId: "winter" });
        tryVerify(() => view.issue !== null);
        const paths = [];
        view.navigateRequested.connect(path => paths.push(path));
        return Object.assign(f, { view: view, paths: paths });
    }

    function test_the_details_offer_what_the_member_can_do() {
        const f = openDetails({ reading: { page: 3, readAt: null }, canDownload: false }, {
            "PUT /api/reading/issues/winter/read": { page: null, readAt: "2026-12-31T00:00:00Z" }
        });
        compare(f.view.openButton.text, "Continue");
        compare(f.view.markRepeater.count, 2);
        verify(!f.view.downloadButton.visible);
        verify(!findChild(f.view, "issueDetailsAdministration").visible);

        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/issues/winter": detail("winter", { reading: { page: null, readAt: "2026-12-31T00:00:00Z" } }) });
        f.view.markRepeater.itemAt(0).activate();
        tryVerify(() => f.server.calls("PUT", "/api/reading/issues/winter/read").length === 1);
        compare(f.server.last("PUT", "/api/reading/issues/winter/read").body.read, true);
        tryCompare(f.view.markRepeater, "count", 1);
        compare(f.view.markRepeater.itemAt(0).text, "Mark as unread");
        tryCompare(f.view.openButton, "text", "Open");
        verify(f.view.downloadButton.visible);

        f.view.openButton.activate();
        compare(f.paths, ["/reading/issues/winter"]);
    }

    function test_an_administrator_sees_the_files_and_the_corrections() {
        const f = openDetails({ copies: testCase.copies });
        verify(findChild(f.view, "issueDetailsAdministration").visible);
        compare(f.view.copiesRepeater.count, 2);
        compare(f.view.copiesRepeater.itemAt(0).copy.factsText, "46.0 MB");
        compare(f.view.copiesRepeater.itemAt(1).copy.factsText, "87.1 MB, not available");
        const labels = [];
        for (let i = 0; i < f.view.correctionRepeater.count; ++i) labels.push(f.view.correctionRepeater.itemAt(i).text);
        compare(labels, ["Correct issue", "Rename title", "Move to another title", "Join with another issue"]);
    }

    function test_a_corrected_date_moves_the_issue_to_its_place() {
        const rows = [issue("winter"), issue("older", { designation: { date: "2026-12-24", week: null, number: 52, year: 2026 } })];
        const f = openDetails({ copies: testCase.copies }, {
            "GET /api/reading/publications/harbour": { publicId: "harbour", title: "Harbour Weekly", issueCount: 2, unreadCount: 2, latestIssue: null },
            "GET /api/reading/publications/harbour/issues": paged(rows)
        });
        const page = create(titleComponent, { client: f.client, router: at("/reading/publications/harbour"), params: { publicId: "harbour" } });
        tryCompare(page.years, "count", 1);

        f.view.correctionRepeater.itemAt(0).activate();
        const corrections = f.view.corrections;
        tryCompare(corrections.dialog, "opened", true);
        tryVerify(() => corrections.form !== null);
        const fields = corrections.form.fields;
        compare(fields.itemAt(0).text, "2026-12-31");
        verify(!corrections.saveButton.enabled);

        fields.itemAt(0).focusInput();
        for (const letter of "2027") keyClick(letter);
        compare(fields.itemAt(0).errorText, "Write the day as 2026-12-17, or the month as 2026-12.");
        verify(!corrections.saveButton.enabled);
        for (const letter of "-01-07") keyClick(letter);
        compare(fields.itemAt(0).errorText, "");
        fields.itemAt(3).focusInput();
        for (const letter of "2027") keyClick(letter);
        verify(corrections.saveButton.enabled);

        f.server.routes = Object.assign({}, f.server.routes, {
            "PATCH /api/admin/reading/issues/winter": f.server.refusal(422, "The issue is in another library.")
        });
        keyClick(Qt.Key_Return);
        tryCompare(corrections, "refusal", "The issue is in another library.");
        verify(corrections.dialog.opened);
        compare(fields.itemAt(0).text, "2027-01-07");

        const moved = issue("winter", { designation: { date: "2027-01-07", week: null, number: 53, year: 2027 } });
        f.server.routes = Object.assign({}, f.server.routes, {
            "PATCH /api/admin/reading/issues/winter": moved,
            "GET /api/reading/publications/harbour/issues": paged([moved, rows[1]])
        });
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        compare(f.server.last("PATCH", "/api/admin/reading/issues/winter").body, { date: "2027-01-07", year: 2027 });
        tryCompare(page.years, "count", 2);
        compare(page.years.itemAt(0).group.label, "2027");
        compare(page.years.itemAt(0).cards.itemAt(0).name, "7 January 2027");
    }

    function test_an_issue_moves_to_a_title_of_its_library_or_to_a_new_one() {
        const f = openDetails({ copies: testCase.copies }, {
            "GET /api/reading/publications": paged([
                { publicId: "harbour", title: "Harbour Weekly", issueCount: 2, unreadCount: 2, latestIssue: null },
                { publicId: "hall", title: "Hall Notes", issueCount: 1, unreadCount: 1, latestIssue: null }]),
            "PATCH /api/admin/reading/issues/winter": issue("winter")
        });
        const corrections = f.view.corrections;
        corrections.start("move", f.view.issue);
        tryCompare(corrections.dialog, "opened", true);
        // Its own title is not among them.
        tryVerify(() => findChild(corrections.form, "issueCorrectionChoice-hall") !== null);
        compare(findChild(corrections.form, "issueCorrectionChoice-harbour"), null);
        compare(f.server.last("GET", "/api/reading/publications").query.library, "press");
        verify(!corrections.saveButton.enabled);
        const hall = findChild(corrections.form, "issueCorrectionChoice-hall");
        click(hall);
        verify(screenReader.read(hall).states.indexOf("checked") >= 0);
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        compare(f.server.last("PATCH", "/api/admin/reading/issues/winter").body, { publication: "hall" });

        corrections.start("move", f.view.issue);
        tryCompare(corrections.dialog, "opened", true);
        const chosen = findChild(corrections.form, "issueCorrectionChoice-new");
        verify(!chosen.visible);
        corrections.form.searchField.focusInput();
        for (const letter of "Quay") keyClick(letter);
        tryVerify(() => f.server.last("GET", "/api/reading/publications").query.q === "Quay");
        verify(!corrections.saveButton.enabled);
        click(chosen);
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        compare(f.server.last("PATCH", "/api/admin/reading/issues/winter").body, { newPublicationTitle: "Quay" });
    }

    function test_the_other_corrections() {
        const f = openDetails({ copies: testCase.copies }, {
            "GET /api/reading/publications/harbour/issues": paged([issue("winter"), issue("double", { designation: { date: null, week: 53, number: 53, year: 2026 } })]),
            "PATCH /api/admin/reading/publications/harbour": {}, "POST /api/admin/reading/issues/winter/join": {},
            "POST /api/admin/reading/issues/winter/separate": detail("second")
        });
        const corrections = f.view.corrections;
        const send = () => {
            verify(corrections.saveButton.enabled);
            corrections.saveButton.activate();
            tryCompare(corrections.dialog, "visible", false);
        };

        corrections.start("rename", f.view.issue);
        tryCompare(corrections.dialog, "opened", true);
        verify(!corrections.saveButton.enabled);
        corrections.form.text = "Harbour News";
        send();
        compare(f.server.last("PATCH", "/api/admin/reading/publications/harbour").body, { title: "Harbour News" });

        corrections.start("join", f.view.issue);
        tryVerify(() => corrections.form && findChild(corrections.form, "issueCorrectionChoice-double") !== null);
        compare(findChild(corrections.form, "issueCorrectionChoice-winter"), null);
        findChild(corrections.form, "issueCorrectionChoice-double").activate();
        send();
        compare(f.server.last("POST", "/api/admin/reading/issues/winter/join").body, { issue: "double" });

        f.view.copiesRepeater.itemAt(1).separateButton.activate();
        tryCompare(corrections.dialog, "opened", true);
        compare(corrections.form.text, testCase.copies[1].path);
        send();
        compare(f.server.last("POST", "/api/admin/reading/issues/winter/separate").body, { copy: "second" });
    }

    function test_the_review_list_names_the_reason_and_opens_the_corrections() {
        const f = connect({ "GET /api/admin/reading/review": paged([
            { issue: issue("almanac", { publication: { publicId: "garden", title: "Garden Almanac" }, designation: {} }),
              copy: { publicId: "c1", path: "Garden Almanac.pdf" }, reason: "no_issue_in_name" }]) });
        const section = create(reviewComponent, { client: f.client });
        tryCompare(section.rows, "count", 1);
        const row = section.rows.itemAt(0);
        compare(row.review.reasonText, "No issue in the file name");
        compare(screenReader.read(row.correctButton).name, "Correct Garden Almanac.pdf");
        row.correctButton.activate();
        const menu = findChild(section, "readingReviewMenu") || section.menu;
        tryCompare(menu, "opened", true);
        keyClick(Qt.Key_Return);
        tryCompare(section.corrections.dialog, "opened", true);
        compare(section.corrections.kind, "correct");
        section.corrections.dialog.close();

        f.server.routes = { "GET /api/admin/reading/review": paged([]) };
        f.client.change(["catalog"]);
        tryCompare(section.rows, "count", 0);
        compare(findChild(section, "readingReviewMessage").text, "No magazine or newspaper needs review.");
    }

    // ---- The reader ----

    function test_the_reader_shows_two_pages_side_by_side_and_the_cover_alone() {
        const f = openReader();
        const page = f.page;
        compare(page.reader.shownText, "Page 1 of 7");
        compare(page.previousButton.enabled, false);
        tryVerify(() => findChild(sheet(page, "1"), "readerPage-1").picture.status === Image.Ready);

        page.nextButton.button.activate();
        compare(page.reader.shownText, "Pages 2 and 3 of 7");
        tryCompare(sheet(page, "2-3"), "x", 0);
        const left = findChild(sheet(page, "2-3"), "readerPage-2");
        const right = findChild(sheet(page, "2-3"), "readerPage-3");
        compare(left.x + left.width, right.x);
        tryCompare(left, "height", 800);

        page.shiftButton.activate();
        compare(page.reader.shownText, "Pages 1 and 2 of 7");
        verify(page.shiftButton.checked);
        page.parent.width = 700;
        tryCompare(page.reader, "shownText", "Page 2 of 7");
        verify(!page.shiftButton.visible);
    }

    function test_the_keys_turn_move_and_zoom() {
        const page = openReader({}, { width: 700, height: 800 }).page;
        const shown = () => page.reader.page;
        keyClick(Qt.Key_Right);
        compare(shown(), 2);
        keyClick(Qt.Key_Space);
        compare(shown(), 3);
        keyClick(Qt.Key_Left);
        compare(shown(), 2);
        keyClick(Qt.Key_End);
        compare(shown(), 7);
        keyClick(Qt.Key_Home);
        compare(shown(), 1);

        verify(!page.stage.movable);
        keyClick(Qt.Key_Plus, Qt.ShiftModifier);
        keyClick(Qt.Key_Equal);
        verify(page.stage.movable);
        const zoomed = page.reader.zoom;
        verify(Math.abs(zoomed - 1.5625) < 0.001);
        keyClick(Qt.Key_Down);
        compare(shown(), 1);
        keyClick(Qt.Key_Minus);
        verify(page.reader.zoom < zoomed);
        keyClick(Qt.Key_0);
        compare(page.reader.zoom, 1);
        // Those with a modifier belong to the player.
        keyClick(Qt.Key_Right, Qt.ControlModifier);
        compare(shown(), 1);
    }

    function test_a_mouse_moves_a_zoomed_page_and_the_wheel_zooms() {
        const page = openReader({}, { width: 700, height: 800 }).page;
        const paper = () => findChild(sheet(page, "1"), "readerPaper");
        mouseDoubleClickSequence(page.stage, 350, 400);
        compare(page.reader.zoom, 2.5);
        tryVerify(() => Math.abs(paper().height - 2000) < 1);
        const top = paper().y;
        mousePress(page.stage, 350, 400);
        mouseMove(page.stage, 350, 340);
        mouseMove(page.stage, 350, 300);
        mouseRelease(page.stage, 350, 300);
        compare(paper().y, top - 100);
        compare(page.reader.page, 1);
        mouseWheel(page.stage, 350, 400, 0, -120, Qt.NoButton, Qt.ControlModifier);
        verify(page.reader.zoom < 2.5);
    }

    function test_a_finger_turns_the_page_and_a_tap_shows_the_controls() {
        const page = openReader({}, { width: 700, height: 800 }).page;
        const touch = touchEvent(page.stage);
        touch.press(0, page.stage, 500, 400).commit();
        for (const x of [450, 380, 300, 250]) touch.move(0, page.stage, x, 400).commit();
        tryCompare(sheet(page, "1"), "x", -250);
        touch.release(0, page.stage, 250, 400).commit();
        compare(page.reader.page, 2);

        verify(!page.resting);
        touch.press(1, page.stage, 350, 400).commit();
        touch.release(1, page.stage, 350, 400).commit();
        tryCompare(page, "resting", true);
        tryCompare(findChild(page, "readerControls"), "opacity", 0);
        // A finger on a hidden button means the page.
        touch.press(2, page.nextButton, 10, 10).commit();
        touch.release(2, page.nextButton, 10, 10).commit();
        tryCompare(page, "resting", false);
        compare(page.reader.page, 2);
    }

    function test_the_slider_and_the_field_go_to_a_page() {
        const page = openReader().page;
        page.chooser.slider.control.forceActiveFocus();
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 2);
        compare(page.chooser.field.text, "2");

        page.chooser.field.focusInput();
        keyClick("6");
        compare(page.reader.page, 2);
        keyClick(Qt.Key_Return);
        compare(page.reader.shownText, "Pages 6 and 7 of 7");
        compare(page.chooser.field.text, "6");
        verify(page.activeFocus && !page.chooser.field.activeFocus);

        page.chooser.field.focusInput();
        keyClick("3");
        keyClick(Qt.Key_Escape);
        compare(page.reader.page, 6);
        compare(page.chooser.field.text, "6");
    }

    function test_the_controls_rest_and_come_back_with_the_pointer_or_the_focus() {
        const page = openReader({}, { width: 1200, height: 800 }).page;
        mouseMove(page.stage, 600, 300);
        verify(!page.resting);
        tryCompare(page, "resting", true, 5000);
        mouseMove(page.stage, 620, 300);
        verify(!page.resting);
        tryCompare(page, "resting", true, 5000);
        keyClick(Qt.Key_Tab);
        verify(page.backButton.activeFocus);
        verify(!page.resting);
        wait(3200);
        verify(!page.resting);
    }

    function test_every_control_has_a_name_and_says_what_is_on() {
        const page = openReader().page;
        const named = [
            [page.backButton, "Back"], [page.shiftButton, "Shift pairs"], [page.fitButton, "Fit width"], [page.searchButton, "Search this issue"], [page.downloadButton, "Download the PDF"],
            [page.fullButton, "Full screen"], [page.previousButton.button, "Previous page"], [page.nextButton.button, "Next page"],
            [page.chooser.slider.control, "Page"], [page.chooser.field.input, "Page number"]
        ];
        for (const [control, name] of named) compare(screenReader.read(control).name, name);
        page.fitButton.activate();
        verify(screenReader.read(page.fitButton).states.indexOf("checked") >= 0);
        compare(screenReader.read(page.chooser.slider.control).description, "Page 1 of 7");
    }

    Component {
        id: playerComponent
        QtObject {
            property var nowPlaying: ({})
            function togglePlaying() { nowPlaying = Object.assign({}, nowPlaying, { playing: !nowPlaying.playing }); }
        }
    }

    function test_what_plays_is_paused_from_the_reader() {
        const f = openReader(), button = f.page.playbackButton;
        const player = createTemporaryObject(playerComponent, testCase);
        f.page.controller = player;
        verify(!button.visible, "nothing plays");
        player.nowPlaying = { kind: "song", title: "Low Tide", playing: true };
        verify(button.visible);
        compare(button.tooltip, "Pause Low Tide");
        click(button);
        compare(player.nowPlaying.playing, false);
        compare(button.tooltip, "Play Low Tide");
        keyClick(Qt.Key_Right);
        verify(f.page.reader.page > 1, "the keys go on reading");
    }

    function test_a_screen_reader_hears_the_page_and_gets_its_words() {
        const f = openReader({ "GET /api/reading/issues/winter": detail("winter", { hasText: true }) }, { width: 700, height: 800 });
        wait(0);
        screenReader.spoken();
        keyClick(Qt.Key_Right);
        let said = [];
        tryVerify(() => {
            said = said.concat(screenReader.spoken());
            return said.includes("Page 2 of 7");
        });
        const picture = findChild(sheet(f.page, "2"), "readerPage-2");
        compare(screenReader.read(picture).role, "Graphic");
        compare(screenReader.read(picture).name, "Page 2");
        tryVerify(() => screenReader.read(findChild(picture, "readerPageText")).name === "Words of page 2");
        // The page that stands ready beside it is not among what a reader finds.
        verify(sheet(f.page, "3") !== null);
        compare(screenReader.children(f.page.stage), ["Page 2"]);
    }

    function test_leaving_reports_the_page_and_goes_back() {
        const f = openReader();
        keyClick(Qt.Key_Right);
        keyClick(Qt.Key_Escape);
        compare(f.router.path, "/reading/publications/harbour");
        compare(f.server.calls("PUT", "/api/reading/issues/winter/position").length, 0);
        f.page.destroy();
        tryVerify(() => f.server.calls("PUT", "/api/reading/issues/winter/position").length === 1);
        compare(f.server.last("PUT", "/api/reading/issues/winter/position").body.page, 2);
    }

    function test_an_issue_that_cannot_be_opened_has_its_reason_in_place_of_the_pages() {
        const f = openReader({ "GET /api/reading/issues/winter": detail("winter", { state: "unavailable" }) });
        verify(f.page.notice.visible);
        verify(!f.page.stage.visible);
        compare(findChild(f.page, "readerReason").text, "File not available");
        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/issues/winter": detail("winter", { state: "damaged", canDownload: false }) });
        f.page.retryButton.activate();
        tryCompare(findChild(f.page, "readerReason"), "text", "Damaged file");
        verify(!f.page.retryButton.visible);
        verify(!findChild(f.page, "readerNoticeDownload").visible);
        findChild(f.page, "readerNoticeBack").activate();
        compare(f.router.path, "/reading/publications/harbour");
    }

    function test_a_page_that_did_not_come_can_be_asked_for_again() {
        const f = openReader({ "GET /api/reading/issues/winter/pages/1": { ok: false, status: 500, data: null, error: "" } });
        const picture = findChild(sheet(f.page, "1"), "readerPage-1");
        tryCompare(picture, "problemText", "This page could not be loaded.");
        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/issues/winter/pages/1": testCase.picture() });
        compare(screenReader.read(picture.retryButton).name, "Retry page 1");
        click(picture.retryButton);
        tryVerify(() => picture.picture.status === Image.Ready);
        compare(picture.problemText, "");
    }

    // ---- Search ----

    function matching(page, before, found, after) {
        return { page: page, line: [{ text: before, match: false }, { text: found, match: true }, { text: after, match: false }] };
    }

    readonly property var foundInWinter: ({ total: 3, pages: [
        matching(1, "…the old ", "harbour", " library…"), matching(5, "…at the ", "harbours", " of the coast…"), matching(6, "", "Harbour", " news…")
    ] })

    function type(text) { for (const letter of text) keyClick(letter); }

    function test_words_on_the_pages_are_found_from_the_start_page() {
        const f = connect({
            "GET /api/user/continue-reading": paged([]), "GET /api/reading/publications": paged([]),
            "GET /api/reading/search": query => query.q === "ferry" ? { total: 0, issues: [] } : { total: 312, issues: [
                { issue: issue("winter"), pages: [matching(3, "<b>1 & 2</b> old ", "harbour", " <img src=\"https://baander.app/x\">"), matching(5, "", "harbours", "")] },
                { issue: issue("autumn", { designation: { date: null, week: 40, number: null, year: 2026 } }), pages: [matching(2, "", "Harbour", "")] }
            ] }
        });
        const router = at("/reading");
        const page = create(homeComponent, { client: f.client, router: router });
        tryCompare(page.titles, "loading", false);
        verify(!page.results.visible);
        page.searchField.focusInput();
        type("harbour");
        compare(f.server.reads("/api/reading/search"), 0);
        keyClick(Qt.Key_Return);
        compare(router.route, "/reading?q=harbour");
        tryCompare(page.results.cards, "count", 2);
        compare(page.results.message.text, "The best 3 of 312 pages. Add a word to find fewer.");
        verify(!page.titleCards.parent.visible);

        const card = page.results.cards.itemAt(0);
        compare(card.titleLink.text, "Harbour Weekly");
        // What the file says is text, whatever it looks like.
        const row = card.rows.itemAt(0);
        compare(screenReader.read(row).name, "Page 3, <b>1 & 2</b> old harbour <img src=\"https://baander.app/x\">");
        verify(row.text.text.startsWith("&lt;b&gt;1 &amp; 2&lt;/b&gt; old <b>"));
        verify(row.text.text.endsWith(" &lt;img src=\"https://baander.app/x\"&gt;"));

        row.forceActiveFocus();
        keyClick(Qt.Key_Down);
        verify(card.rows.itemAt(1).activeFocus);
        keyClick(Qt.Key_Return);
        compare(router.route, "/reading/issues/winter?page=5");
        router.back();
        tryCompare(page.results.cards, "count", 2);
        compare(page.searchField.text, "harbour");
        card.titleLink.activate();
        compare(router.route, "/reading/issues/winter");
        router.back();

        page.searchField.focusInput();
        type("ferry");
        keyClick(Qt.Key_Return);
        tryCompare(page.results.message, "text", "No page has these words. Issues without searchable text are never found.");
        page.searchField.text = "";
        page.search();
        compare(router.route, "/reading");
        verify(!page.results.visible);
        tryCompare(page.nothingBegun, "visible", true);
    }

    function test_a_search_that_failed_can_be_made_again() {
        const f = connect({});
        f.server.routes = { "GET /api/reading/search": f.server.refusal(500, "") };
        const page = create(homeComponent, { client: f.client, router: at("/reading?q=harbour") });
        tryCompare(page.results.stateView, "errorMessage", "The pages could not be searched.");
        f.server.routes = { "GET /api/reading/search": { total: 1, issues: [{ issue: issue("winter"), pages: [matching(3, "", "harbour", "")] }] } };
        page.results.stateView.retryButton.activate();
        tryCompare(page.results.message, "text", "1 page in 1 issue");
        // The shelves behind the results are not read.
        compare(f.server.reads("/api/reading/publications"), 0);
    }

    function test_the_open_issue_is_searched_beside_its_pages() {
        const f = openReader({
            "GET /api/reading/issues/winter": detail("winter", { hasText: true }), "GET /api/reading/issues/winter/search": testCase.foundInWinter
        });
        const page = f.page;
        mouseClick(page.searchButton);
        verify(page.searchPanel !== null);
        compare(page.searchPanel.width, 320);
        compare(page.stage.width, 880);
        compare(screenReader.read(page.searchPanel).name, "Search this issue");
        verify(page.searchPanel.field.activeFocus);
        verify(screenReader.read(page.searchButton).states.indexOf("checked") >= 0);
        type(" harbour");
        compare(f.server.reads("/api/reading/issues/winter/search"), 0);
        keyClick(Qt.Key_Return);
        tryCompare(page.searchPanel.rows, "count", 3);
        compare(f.server.last("GET", "/api/reading/issues/winter/search").query.q, "harbour");
        compare(page.searchPanel.message.text, "3 pages");

        const rows = page.searchPanel.rows;
        compare(screenReader.read(rows.itemAt(1)).name, "Page 5, …at the harbours of the coast…");
        verify(rows.itemAt(0).selected);
        click(rows.itemAt(1));
        compare(page.reader.page, 5);
        tryVerify(() => rows.itemAt(1).selected && !rows.itemAt(0).selected);
        verify(page.searchPanel !== null);
        // The keys of the reader rest while the focus is in the list.
        for (const key of [Qt.Key_Right, Qt.Key_End, Qt.Key_F]) keyClick(key);
        compare(page.reader.page, 5);
        verify(!page.fillsWindow);

        // Escape closes the list first, and the words are there when it opens again.
        keyClick(Qt.Key_Escape);
        compare(page.searchPanel, null);
        compare(page.stage.width, 1200);
        compare(f.router.path, "/reading/issues/winter");
        keyClick(Qt.Key_Right);
        verify(page.reader.page > 5);
        mouseClick(page.searchButton);
        compare(page.searchPanel.field.text, "harbour");
        compare(page.searchPanel.rows.count, 3);
        compare(f.server.reads("/api/reading/issues/winter/search"), 1);
        page.focusInitial();
        keyClick(Qt.Key_Escape);
        compare(page.searchPanel, null);
        compare(f.router.path, "/reading/issues/winter");
        keyClick(Qt.Key_Escape);
        compare(f.router.path, "/reading/publications/harbour");
    }

    function test_in_a_narrow_window_the_search_covers_the_pages_until_one_is_chosen() {
        const page = openReader({
            "GET /api/reading/issues/winter": detail("winter", { hasText: true }), "GET /api/reading/issues/winter/search": testCase.foundInWinter
        }, { width: 700, height: 800 }).page;
        mouseClick(page.searchButton);
        compare(page.searchPanel.width, 700);
        verify(!page.stage.visible);
        type("harbour");
        keyClick(Qt.Key_Return);
        tryCompare(page.searchPanel.rows, "count", 3);
        click(page.searchPanel.rows.itemAt(2));
        compare(page.searchPanel, null);
        compare(page.reader.page, 6);
        verify(page.stage.visible);
        keyClick(Qt.Key_Left);
        compare(page.reader.page, 5);
    }

    function test_an_issue_without_text_says_that_it_cannot_be_searched() {
        const page = openReader().page;
        mouseClick(page.searchButton);
        compare(page.searchPanel.message.text, "This issue has no searchable text.");
        verify(!page.searchPanel.field.visible && !page.searchPanel.submitButton.visible);
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 1);
        keyClick(Qt.Key_Escape);
        compare(page.searchPanel, null);
    }

    function test_a_search_in_the_issue_that_failed_can_be_made_again() {
        const f = openReader({
            "GET /api/reading/issues/winter": detail("winter", { hasText: true }), "GET /api/reading/issues/winter/search": { ok: false, status: 500, data: null, error: "" }
        });
        mouseClick(f.page.searchButton);
        type("harbour");
        f.page.searchPanel.submitButton.activate();
        tryCompare(f.page.searchPanel.message, "text", "The pages could not be searched.");
        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/issues/winter/search": testCase.foundInWinter });
        f.page.searchPanel.retryButton.activate();
        tryCompare(f.page.searchPanel.message, "text", "3 pages");
        verify(!f.page.searchPanel.retryButton.visible);
    }

    function test_an_issue_opened_at_a_found_page_keeps_its_position_until_the_member_turns_on() {
        // The last page, which would mark the issue as read.
        const f = openReader({}, { width: 700, height: 800 }, 7);
        const positions = () => f.server.calls("PUT", "/api/reading/issues/winter/position");
        compare(f.page.reader.page, 7);
        wait(1200);
        compare(positions().length, 0);
        compare(f.router.route, "/reading/issues/winter?page=7");

        const opened = f.server.reads("/api/reading/issues/winter");
        keyClick(Qt.Key_Left);
        compare(f.page.reader.page, 6);
        // The issue opens where the member stopped when they come back to it.
        compare(f.router.route, "/reading/issues/winter");
        tryVerify(() => positions().length === 1, 3000);
        compare(f.server.last("PUT", "/api/reading/issues/winter/position").body.page, 6);
        compare(f.server.reads("/api/reading/issues/winter"), opened);
        compare(f.page.reader.page, 6);
    }

    function test_the_open_issue_goes_to_the_page_of_another_result() {
        const f = openReader({ "GET /api/reading/issues/winter": detail("winter", { hasText: true }) }, { width: 700, height: 800 }, 7);
        mouseClick(f.page.searchButton);
        verify(f.page.searchPanel !== null);
        f.router.navigate("/reading/issues/winter?page=3");
        tryVerify(() => f.page.reader.page === 3);
        compare(f.page.searchPanel, null);
        verify(f.page.stage.visible);
        keyClick(Qt.Key_Right);
        compare(f.page.reader.page, 4);
    }

    function openSearch(libraries, route, over) {
        const f = connect(Object.assign({
            "GET /api/libraries": libraries.map((kind, index) => ({ publicId: "l" + index, name: kind, type: kind })),
            "GET /api/albums/": [], "GET /api/artists/": [], "GET /api/songs/": [],
            "GET /api/reading/publications": paged([{ publicId: "harbour", title: "Harbour Weekly", issueCount: 2, unreadCount: 2, latestIssue: issue("winter") }]),
            "GET /api/reading/issues": paged([])
        }, over || {}));
        const router = at(route);
        return Object.assign(f, { router: router, page: create(searchComponent, { client: f.client, router: router }) });
    }

    function test_the_general_search_finds_titles_and_issues_by_name() {
        const f = openSearch(["music", "publication"], "/search?q=harbour&scope=all");
        const results = f.page.readingResults;
        tryCompare(results.titleCards, "count", 1);
        compare(results.issueCards.count, 0);
        compare(results.message.text, "Add a date, a week or a number to find an issue.");
        findChild(results, "searchAllTitlesLink").activate();
        compare(f.router.route, "/reading/publications?q=harbour");
        f.router.back();
        findChild(results, "searchPagesLink").activate();
        compare(f.router.route, "/reading?q=harbour");
        f.router.back();

        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/issues": paged([issue("winter", { reading: { page: 3, readAt: null } })]) });
        f.client.change(["activity"]);
        tryCompare(results.issueCards, "count", 1);
        compare(results.message.text, "");
        const card = results.issueCards.itemAt(0);
        compare(screenReader.read(card).name, "Harbour Weekly, 31 December 2026, No. 53, Page 3 of 7");
        card.forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(f.router.route, "/reading/issues/winter");
    }

    function test_the_general_search_asks_for_titles_only_beside_a_library_of_them() {
        const f = openSearch(["music"], "/search?q=harbour&scope=all");
        tryCompare(f.page.musicStateView.emptyState, "visible", true);
        verify(!f.page.readingResults.visible);
        compare(f.server.reads("/api/reading/publications"), 0);
    }

    function test_the_search_of_reading_leaves_the_music_out() {
        const f = openSearch(["music", "publication"], "/search?q=ferry&scope=ebooks", { "GET /api/reading/publications": paged([]) });
        tryCompare(f.page.readingResults.message, "text", "No titles or issues for “ferry”.");
        compare(f.server.reads("/api/songs/"), 0);
        compare(f.page.scopeButton.text, "Reading · Switch to all");
        findChild(f.page, "searchPagesInstead").activate();
        compare(f.router.route, "/reading?q=ferry");
    }

    function test_the_quick_search_opens_titles_and_issues() {
        const f = openShell(["music", "publication"], "", {
            "GET /api/albums/": [], "GET /api/artists/": [], "GET /api/songs/": [], "GET /api/reading/issues": paged([issue("winter")]),
            "GET /api/reading/publications": paged([{ publicId: "harbour", title: "Harbour Weekly", issueCount: 2, unreadCount: 2, latestIssue: null }])
        });
        const spotlight = f.shell.spotlight;
        tryCompare(spotlight, "offersReading", true);
        keyClick(Qt.Key_K, Qt.ControlModifier);
        tryCompare(spotlight, "opened", true);
        tryCompare(spotlight.input.input, "activeFocus", true);
        type("harbour");
        tryVerify(() => spotlight.rows.length > 0);
        compare(spotlight.rows.map(row => [row.label, row.meta].filter(part => part).join(", ")), ["Titles", "Harbour Weekly", "Issues", "Harbour Weekly, 31 December 2026"]);
        const asked = f.server.last("GET", "/api/reading/issues").query;
        compare([asked.q, asked.limit], ["harbour", 5]);
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Return);
        compare(f.shell.router.route, "/reading/issues/winter");
        tryCompare(spotlight, "visible", false);
    }

    // ---- The shell ----

    function openShell(libraries, path, over) {
        const f = connect(readerRoutes(Object.assign({
            "GET /api/libraries": libraries.map((type, index) => ({ publicId: "l" + index, name: type, type: type })),
            "GET /api/user/continue-reading": paged([]), "GET /api/reading/publications": paged([]),
            "GET /api/user/sidebar-config/music": { sections: [] }, "GET /api/user/sidebar-config/ebooks": { sections: [] }
        }, over || {})));
        const shell = createTemporaryObject(shellComponent, create(hostComponent), { client: f.client });
        tryVerify(() => shell.routeView.currentScreen !== null);
        if (path) {
            shell.navigate(path);
            tryVerify(() => shell.routeView.currentScreen !== null && shell.routeView.currentMatch.path === path);
        }
        return Object.assign(f, { shell: shell });
    }

    function test_reading_is_offered_beside_a_library_of_its_kind_only() {
        const f = openShell(["music", "publication"]);
        const types = f.shell.sidebar.mediaRepeater;
        tryCompare(types, "count", 4);
        compare(types.itemAt(3).accessibleName, "Reading");
        mouseClick(types.itemAt(3));
        compare(f.shell.router.path, "/reading");
        tryCompare(f.shell.routeView.currentScreen, "routeName", "reading.home");
        const labels = f.shell.sidebar.model.sectionsFor("ebooks").map(section => section.items.map(item => item.label).join());
        compare(labels, ["Home", "All Titles", "Party rooms,Downloads"]);

        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/libraries": [{ publicId: "l0", name: "music", type: "music" }] });
        f.client.change(["libraries"]);
        tryCompare(types, "count", 3);
    }

    function test_the_reader_takes_the_main_area_and_full_screen_the_window() {
        const f = openShell(["publication"], "/reading/issues/winter");
        const page = f.shell.routeView.currentScreen;
        tryCompare(page, "reading", true);
        verify(f.shell.sidebar.visible && !f.shell.nowPlayingBar.visible);
        compare(page.mapToItem(f.shell, 0, page.height).y, f.shell.height);
        // The details follow the open issue.
        compare(f.shell.contextPanel.details.kind, "issue");
        page.forceActiveFocus();
        keyClick(Qt.Key_F);
        verify(f.shell.pageFillsWindow);
        compare(f.shell.Window.window.visibility, Window.FullScreen);
        verify(!f.shell.sidebar.visible && !f.shell.nowPlayingBar.visible && !f.shell.contextPanel.visible);
        compare(page.width, f.shell.width);
        compare(page.height, f.shell.height);
        keyClick(Qt.Key_Escape);
        verify(!f.shell.pageFillsWindow);
        compare(f.shell.Window.window.visibility, Window.Windowed);
        verify(f.shell.sidebar.visible && !f.shell.nowPlayingBar.visible);
        compare(f.shell.router.path, "/reading/issues/winter");
        f.shell.navigate("/reading");
        tryVerify(() => f.shell.nowPlayingBar.visible);
    }

    function test_leaving_the_page_in_full_screen_gives_the_window_back() {
        const f = openShell(["publication"], "/reading/issues/winter");
        tryCompare(f.shell.routeView.currentScreen, "reading", true);
        f.shell.routeView.currentScreen.fillsWindow = true;
        verify(!f.shell.sidebar.visible);
        f.shell.navigate("/reading");
        tryCompare(f.shell, "pageFillsWindow", false);
        verify(f.shell.sidebar.visible);
        compare(f.shell.Window.window.visibility, Window.Windowed);
    }

    function test_the_reader_keeps_its_keys_when_the_sidebar_has_the_focus() {
        const f = openShell(["publication"], "/reading/issues/winter");
        const page = f.shell.routeView.currentScreen;
        tryCompare(page, "reading", true);
        f.shell.sidebar.collapseButton.forceActiveFocus();
        keyClick(Qt.Key_Right);
        verify(page.reader.page > 1);
        const before = page.reader.page;
        f.shell.sidebar.searchInput.focusInput();
        keyClick(Qt.Key_End);
        compare(page.reader.page, before);
    }
}
