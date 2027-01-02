import QtQuick
import QtQuick.Window
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** The pages of magazines, newspapers and comics, the reader and the corrections, over the client core and a server of the test. */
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
    Component { id: marksComponent; ReadingMarksPage {} }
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
        PageMarks.client = null;
        ReadingTitles.client = null;
    }

    // ---- What the server says ----

    readonly property var harbour: ({ publicId: "harbour", title: "Harbour Weekly", rightToLeft: false })

    function issue(id, over) {
        return Object.assign({
            publicId: id, publication: testCase.harbour, kind: "magazine",
            designation: { date: "2026-12-31", week: null, number: 53, year: 2026, name: null },
            pageCount: 7, coverUrl: null, state: "readable", reading: { page: null, readAt: null, updatedAt: null }, libraryPublicId: "press"
        }, over || {});
    }

    function detail(id, over) {
        return Object.assign(issue(id), { pageSizes: [], hasText: false, fileType: "pdf", canDownload: true, previous: null, next: null }, over || {});
    }

    readonly property var tales: ({ publicId: "tales", title: "Sample Tales", rightToLeft: false })
    /** What makes the issue of a detail or of a row a comic. */
    readonly property var comic: ({
        publication: testCase.tales, kind: "comic", fileType: "cbz", designation: { date: "2019-03-06", week: null, number: 12, year: 2019, name: "The Lighthouse" }
    })

    /** `over` replaces parts of what is said about the pages. */
    function paged(rows, over) {
        const meta = Object.assign({ current_page: 1, last_page: 1, per_page: 50, total: rows.length }, over || {});
        return { ok: true, status: 200, data: { data: rows, meta: meta }, error: "" };
    }

    function picture() { return { ok: true, status: 200, file: Qt.resolvedUrl("cover.png") }; }

    /** A server and a client over it. */
    function connect(routes) {
        const server = createTemporaryObject(serverComponent, testCase, { routes: routes });
        const client = createTemporaryObject(clientComponent, testCase, { server: server });
        tryCompare(client, "current", true);
        testCase.desktopClient = client;
        PageMarks.client = client;
        ReadingTitles.client = client;
        return { server: server, client: client };
    }

    function at(path) {
        const router = createTemporaryObject(routerComponent, testCase);
        router.navigate(path);
        return router;
    }

    function readerRoutes(over) {
        const routes = { "GET /api/reading/issues/winter": detail("winter"), "PUT /api/reading/issues/winter/position": { page: 2, readAt: null },
            "GET /api/reading/issues/winter/marks": [] };
        for (let page = 1; page <= 7; ++page) {
            for (const id of ["winter", "spring"]) routes["GET /api/reading/issues/" + id + "/pages/" + page] = picture();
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
        compare(page.titlesState.emptyTitle, "No magazines, newspapers or comics yet");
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

    // ---- Titles as a whole ----

    /** The titles and their issues on a server that keeps what is sent to it: `kept.issues` by title, and the loved ones in `kept.loved`. */
    function titleRoutes(kept) {
        const names = { harbour: "Harbour Weekly", garden: "Garden Almanac" };
        const unreadOf = id => kept.issues[id].filter(entry => entry.reading.readAt === null);
        const titleOf = id => ({
            publicId: id, title: names[id], issueCount: kept.issues[id].length, unreadCount: unreadOf(id).length,
            startedCount: unreadOf(id).filter(entry => entry.reading.page !== null).length, loved: kept.loved.includes(id),
            latestIssue: Object.assign({}, kept.issues[id][0], { publication: { publicId: id, title: names[id] } })
        });
        const routes = {
            "GET /api/user/continue-reading": paged([]),
            "GET /api/reading/publications": query => {
                const ids = Object.keys(kept.issues).sort((one, other) => names[one] < names[other] ? -1 : 1);
                const loved = id => query.sort === "loved_desc" && kept.loved.includes(id);
                return paged(ids.filter(loved).concat(ids.filter(id => !loved(id))).map(titleOf));
            }
        };
        for (const title of Object.keys(kept.issues)) {
            const id = title;
            routes["GET /api/reading/publications/" + id] = () => titleOf(id);
            routes["GET /api/reading/publications/" + id + "/issues"] = query => {
                const rows = query.unread ? unreadOf(id) : kept.issues[id].slice();
                return paged(query.sort === "date_asc" ? rows.reverse() : rows);
            };
            routes["PUT /api/reading/publications/" + id + "/read"] = () => {
                const marked = unreadOf(id);
                const places = marked.filter(entry => entry.reading.page !== null).map(entry => ({ issue: entry.publicId, page: entry.reading.page }));
                kept.issues[id] = kept.issues[id].map(entry => marked.includes(entry) ? Object.assign({}, entry, { reading: { page: null, readAt: "2026-12-31T10:00:00Z" } }) : entry);
                return { readAt: "2026-12-31T10:00:00Z", issues: marked.length, places: places };
            };
            routes["POST /api/reading/publications/" + id + "/read/undo"] = (query, body) => {
                const undone = kept.issues[id].filter(entry => entry.reading.readAt === body.readAt);
                kept.issues[id] = kept.issues[id].map(entry => undone.includes(entry)
                    ? Object.assign({}, entry, { reading: { page: body.places.filter(place => place.issue === entry.publicId).map(place => place.page)[0] || null, readAt: null } }) : entry);
                return { issues: undone.length };
            };
            routes["PUT /api/user/publications/loved/" + id] = () => {
                kept.loved = kept.loved.concat([id]);
                return { publicationPublicId: id, favorited: true };
            };
            routes["DELETE /api/user/publications/loved/" + id] = () => {
                kept.loved = kept.loved.filter(loved => loved !== id);
                return { publicationPublicId: id, favorited: false };
            };
        }
        return routes;
    }

    /** Two titles, one with three issues of two years, of which one is read and one is begun. */
    function twoTitles() {
        const reading = (page, readAt) => ({ page: page, readAt: readAt });
        return {
            loved: [],
            issues: {
                harbour: [
                    issue("new", { designation: { date: "2027-01-07", week: null, number: 1, year: 2027 }, reading: reading(null, null) }),
                    issue("winter", { reading: reading(3, null) }),
                    issue("autumn", { designation: { date: "2026-10-01", week: null, number: 40, year: 2026 }, reading: reading(null, "2026-10-02T00:00:00Z") })
                ],
                garden: [issue("almanac", { publication: { publicId: "garden", title: "Garden Almanac" }, designation: { date: null, week: null, number: null, year: 2026 },
                    reading: reading(null, null) })]
            }
        };
    }

    function openTitle(f, id, route) {
        const router = at("/reading/publications/" + id + (route || ""));
        const page = create(titleComponent, { client: f.client, router: router, params: { publicId: id } });
        tryVerify(() => page.view !== null && page.publication !== null && !page.issues.loading);
        waitForPolish(testCase.Window.window);
        return page;
    }

    function shownYears(page) {
        const years = [];
        for (let index = 0; index < page.years.count; ++index) years.push(page.years.itemAt(index).group.label);
        return years;
    }

    function shownIssues(page) {
        const issues = [];
        for (let index = 0; index < page.years.count; ++index) issues.push(...page.years.itemAt(index).group.issues.map(entry => entry.publicId));
        return issues.join();
    }

    function test_the_issues_of_a_title_have_an_order_and_a_filter() {
        const f = connect(titleRoutes(twoTitles())), page = openTitle(f, "harbour", "?page=2");
        const asked = () => f.server.last("GET", "/api/reading/publications/harbour/issues").query;
        compare(asked().page, 2);
        compare(page.orderBox.currentLabel, "Newest first");
        compare(screenReader.read(page.orderBox).name, "Order");
        page.orderBox.selectIndex(1);
        // Another order begins at the first page.
        tryVerify(() => asked().sort === "date_asc" && asked().page === 1);
        compare(page.router.route, "/reading/publications/harbour");
        tryVerify(() => shownIssues(page) === "autumn,winter,new");
        compare(shownYears(page), ["2026", "2027"]);

        compare(page.unreadButton.text, "Unread only");
        click(page.unreadButton);
        tryVerify(() => shownIssues(page) === "winter,new", 5000, "one that is begun is unread");
        verify(screenReader.read(page.unreadButton).states.indexOf("checked") >= 0);
        compare(page.header.subtitle, "3 issues, 2 unread");

        // Both are kept for the next title.
        f.server.routes = Object.assign({}, f.server.routes, titleRoutes({ loved: [], issues: { garden: twoTitles().issues.harbour } }));
        const other = openTitle(f, "garden");
        compare(other.orderBox.currentLabel, "Oldest first");
        verify(other.unreadButton.checked);
        tryVerify(() => shownIssues(other) === "winter,new");
    }

    function test_a_title_whose_issues_are_all_read_leads_back_to_them() {
        const kept = twoTitles();
        kept.issues.harbour = kept.issues.harbour.map(entry => Object.assign({}, entry, { reading: { page: null, readAt: "2026-10-02T00:00:00Z" } }));
        const page = openTitle(connect(titleRoutes(kept)), "harbour");
        compare(page.years.count, 2);
        verify(!page.showAllButton.visible);
        click(page.unreadButton);
        tryCompare(page.stateView.emptyState, "visible", true);
        compare(page.stateView.emptyTitle, "You have read all issues of this title.");
        tryCompare(page.showAllButton, "visible", true);
        click(page.showAllButton);
        tryCompare(page.years, "count", 2);
        verify(!page.showAllButton.visible && !page.unreadButton.checked);
        verify(page.activeFocus);
    }

    function test_a_title_with_one_issue_has_no_order() {
        const f = connect(titleRoutes(twoTitles())), page = openTitle(f, "garden");
        verify(!page.orderBox.visible && !page.unreadButton.visible);
        verify(page.favoriteButton.visible && page.moreButton.visible);
        // The filter that another title has switched on can be switched off here as well.
        const harbour = openTitle(f, "harbour");
        click(harbour.unreadButton);
        tryCompare(page.unreadButton, "visible", true);
    }

    /** The shell, which has the question and the notices, at the page of a title or at this path. */
    function openTitleShell(kept, path) {
        const f = openShell(["publication"], path || "/reading/publications/harbour", titleRoutes(kept));
        return Object.assign(f, { page: f.shell.routeView.currentScreen });
    }

    function test_all_issues_are_marked_as_read_after_a_question_and_can_be_unread_again() {
        const kept = twoTitles(), f = openTitleShell(kept), page = f.page, dialog = f.shell.readAllDialog;
        tryCompare(page.years, "count", 2);
        waitForPolish(testCase.Window.window);
        const before = JSON.stringify(kept.issues.harbour);
        page.moreButton.forceActiveFocus();
        keyClick(Qt.Key_Return);
        const menu = () => page.titleMenu.menu;
        tryVerify(() => menu() !== null && menu().opened);
        compare(menu().model.map(entry => entry.label), ["Add to Favorites", "Mark all as read", "Copy title"]);
        tryVerify(() => menu().listView.itemAtIndex(1) !== null && menu().listView.activeFocus);
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Return);
        tryCompare(dialog, "opened", true);
        compare(dialog.title, "Mark 2 issues as read?");
        compare(dialog.message, "You lose your place in 1 of them.");
        compare(dialog.confirmButton.text, "Mark as read");
        keyClick(Qt.Key_Escape);
        tryCompare(dialog, "visible", false);
        compare(f.server.calls("PUT", "/api/reading/publications/harbour/read").length, 0);

        menu().triggered("readAll");
        tryCompare(dialog, "opened", true);
        dialog.confirmButton.activate();
        tryVerify(() => lastNotice(f.shell).toastText === "2 issues were marked as read");
        tryCompare(page.header, "subtitle", "3 issues");
        tryVerify(() => page.years.count === 2 && page.years.itemAt(1).cards.itemAt(0).isRead);
        // With nothing left to mark, the menu does not offer it.
        compare(menu().model.map(entry => entry.label), ["Add to Favorites", "Copy title"]);

        // Undo works on another page as well, and brings the place back.
        f.shell.navigate("/reading/bookmarks");
        tryVerify(() => f.shell.routeView.currentMatch.path === "/reading/bookmarks");
        compare(lastNotice(f.shell).toastAction, "Undo");
        f.shell.toasts.act(f.shell.toasts.count - 1);
        tryVerify(() => lastNotice(f.shell).toastText === "2 issues are unread again");
        compare(JSON.stringify(kept.issues.harbour), before);
    }

    function test_a_title_is_loved_on_its_page() {
        const kept = twoTitles(), f = openTitleShell(kept), button = f.page.favoriteButton;
        tryCompare(button, "visible", true);
        compare(screenReader.read(button).name, "Favorite");
        verify(!button.checked && screenReader.read(button).states.indexOf("checked") < 0);
        click(button);
        tryCompare(button, "checked", true);
        compare(kept.loved, ["harbour"]);
        verify(screenReader.read(button).states.indexOf("checked") >= 0);
        tryVerify(() => lastNotice(f.shell).toastText === "Added to Favorites.");
        // A right click on the name has the same menu.
        mouseClick(f.page.header, 20, 20, Qt.RightButton);
        tryVerify(() => f.page.titleMenu.menu !== null && f.page.titleMenu.menu.opened);
        compare(f.page.titleMenu.menu.model[0].label, "Remove from Favorites");
        f.page.titleMenu.menu.triggerIndex(0);
        tryCompare(button, "checked", false);
        compare(kept.loved, []);
    }

    function test_loved_titles_stand_first_on_the_start_page() {
        const kept = twoTitles(), f = openTitleShell(kept, "/reading"), page = f.page;
        const names = shown => {
            const all = [];
            for (let index = 0; index < shown.count; ++index) all.push(shown.itemAt(index).name);
            return all.join();
        };
        tryVerify(() => names(page.titleCards) === "Garden Almanac,Harbour Weekly");
        waitForPolish(testCase.Window.window);
        const harbour = page.titleCards.itemAt(1);
        verify(!harbour.favoriteSign.visible);
        harbour.forceActiveFocus();
        keyClick(Qt.Key_F10, Qt.ShiftModifier);
        tryVerify(() => harbour.titleMenu.menu !== null && harbour.titleMenu.menu.opened);
        harbour.titleMenu.menu.triggerIndex(0);
        tryVerify(() => names(page.titleCards) === "Harbour Weekly,Garden Almanac");
        const first = page.titleCards.itemAt(0);
        verify(first.favoriteSign.visible, "it says why it stands there");
        verify(screenReader.read(first).name.endsWith(", Favorite"));
        compare(f.server.last("GET", "/api/reading/publications").query.sort, "loved_desc");

        // The page of all titles stays by name.
        f.shell.navigate("/reading/publications");
        const all = () => f.shell.routeView.currentScreen;
        tryVerify(() => all() !== null && all().routeName === "reading.publications" && all().cards.count === 2);
        compare(names(all().cards), "Garden Almanac,Harbour Weekly");
        verify(all().cards.itemAt(1).favoriteSign.visible);
    }

    function test_the_controls_of_a_title_keep_apart_at_every_width() {
        const place = create(hostComponent), f = connect(titleRoutes(twoTitles()));
        const page = createTemporaryObject(titleComponent, place, { client: f.client, router: at("/reading/publications/harbour"), params: { publicId: "harbour" } });
        tryVerify(() => page.view !== null && page.publication !== null);
        for (const width of [1440, 900, 700, 420]) {
            place.width = width;
            waitForPolish(testCase.Window.window);
            wait(20);
            const areas = [page.unreadButton, page.orderBox, page.favoriteButton, page.moreButton].map(control => {
                verify(control.visible);
                return page.mapFromItem(control, 0, 0, control.width, control.height);
            });
            for (let index = 0; index < areas.length; ++index) {
                verify(areas[index].left >= 0 && areas[index].right <= width, "inside at " + width);
                for (let other = 0; other < index; ++other) {
                    verify(areas[index].left >= areas[other].right || areas[other].left >= areas[index].right
                        || areas[index].top >= areas[other].bottom || areas[other].top >= areas[index].bottom, "apart at " + width);
                }
            }
        }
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
        tryCompare(f.view.openButton, "text", "Read again");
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
        compare(labels, ["Correct issue", "Correct title", "Move to another title", "Join with another issue"]);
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

        corrections.start("title", f.view.issue);
        tryCompare(corrections.dialog, "opened", true);
        verify(!corrections.saveButton.enabled);
        corrections.form.titleField.text = "Harbour News";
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
        compare(findChild(section, "readingReviewMessage").text, "No magazine, newspaper or comic needs review.");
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

        openView(page);
        const shift = page.viewPanel.shiftSwitch;
        verify(shift.visible && !shift.on);
        // The whole line takes a press.
        mouseClick(shift, 20, shift.height / 2);
        compare(page.reader.shownText, "Pages 1 and 2 of 7");
        verify(shift.on && shift.control.checked);
        page.parent.width = 700;
        tryCompare(page.reader, "shownText", "Page 2 of 7");
        verify(!shift.visible);
        closeView(page);
    }

    function openView(page) {
        click(page.viewPanel.button);
        tryCompare(page.viewPanel.panel, "opened", true);
        waitForPolish(testCase.Window.window);
    }

    function closeView(page) {
        keyClick(Qt.Key_Escape);
        tryCompare(page.viewPanel.panel, "visible", false);
        page.focusInitial();
    }

    /** The groups of choices side by side in the panel View. */
    function viewGroups(page) { return Array.from(page.viewPanel.groups.children).filter(item => item.buttons !== undefined && item.model?.length > 0); }

    /** The button of a choice in the panel View. */
    function viewButton(page, label) {
        for (const group of viewGroups(page)) {
            const index = group.model.findIndex(choice => choice.label === label);
            if (index >= 0) return group.buttons.itemAt(index);
        }
        return null;
    }

    /** Presses a choice of the panel View. */
    function chooseView(page, label) {
        openView(page);
        mouseClick(viewButton(page, label));
        // It stays open, so that the pages show the choice before the next one.
        verify(page.viewPanel.panel.opened);
        closeView(page);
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
        // The zoom has to have ended, whose last steps are less than a point.
        tryCompare(paper(), "y", -600);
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
        // A finger on a hidden button means the edge of the page, which turns and leaves the controls away.
        touch.press(2, page.nextButton, 10, 10).commit();
        touch.release(2, page.nextButton, 10, 10).commit();
        compare(page.reader.page, 3);
        verify(page.resting);
        touch.press(3, page.stage, 350, 300).commit();
        touch.release(3, page.stage, 350, 300).commit();
        tryCompare(page, "resting", false);
        compare(page.reader.page, 3);

        // A swipe below resting controls is not taken away by controls that come.
        page.resting = true;
        touch.press(5, page.stage, 500, 400).commit();
        for (const x of [450, 380, 300, 250]) touch.move(5, page.stage, x, 400).commit();
        touch.release(5, page.stage, 250, 400).commit();
        compare(page.reader.page, 4);
        page.wake();

        // Controls that are there stay for three seconds after the last finger.
        wait(1800);
        touch.press(6, page.stage, 250, 400).commit();
        for (const x of [300, 400, 500]) touch.move(6, page.stage, x, 400).commit();
        touch.release(6, page.stage, 500, 400).commit();
        compare(page.reader.page, 3);
        wait(1800);
        verify(!page.resting);
        tryCompare(page, "resting", true);
    }

    function test_a_mouse_at_the_edge_turns_nothing_and_a_notch_of_the_wheel_one_page() {
        const page = openReader({}, { width: 700, height: 800 }).page;
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 2);
        mouseClick(page.stage, 690, 200);
        compare(page.reader.page, 2);

        mouseWheel(page.stage, 350, 400, 0, -120);
        compare(page.reader.page, 3);
        mouseWheel(page.stage, 350, 400, 0, 120);
        compare(page.reader.page, 2);
        // A page that is larger than the stage moves, and never turns.
        keyClick(Qt.Key_Plus, Qt.ShiftModifier);
        keyClick(Qt.Key_Equal);
        const top = page.reader.sheets.find(one => one.side === 0).top;
        for (let notch = 0; notch < 12; ++notch) mouseWheel(page.stage, 350, 400, 0, -120);
        compare(page.reader.page, 2);
        verify(page.reader.sheets.find(one => one.side === 0).top < top);
    }

    function test_the_client_core_hears_when_the_panel_lies_over_the_pages() {
        const f = openMarked({}, { width: 700, height: 800 }), page = f.page;
        const told = [];
        f.client.provide("reading.cover", given => {
            told.push(given.covered);
            return {};
        });
        click(page.panelButton);
        compare(told, [true]);
        click(page.panel.tabs.itemAt(1));
        page.closePanel();
        compare(told, [true, false]);
        page.parent.width = 1200;
        click(page.panelButton);
        compare(told, [true, false]);
        page.parent.width = 800;
        compare(told, [true, false, true]);
    }

    function test_the_slider_and_the_field_go_to_a_page() {
        const page = openReader().page;
        page.chooser.slider.control.forceActiveFocus();
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 2);
        compare(page.chooser.field.text, "2–3");

        page.chooser.field.focusInput();
        keyClick("6");
        compare(page.reader.page, 2);
        keyClick(Qt.Key_Return);
        compare(page.reader.shownText, "Pages 6 and 7 of 7");
        compare(page.chooser.field.text, "6–7");
        verify(page.activeFocus && !page.chooser.field.activeFocus);

        page.chooser.field.focusInput();
        keyClick("3");
        keyClick(Qt.Key_Escape);
        compare(page.reader.page, 6);
        compare(page.chooser.field.text, "6–7");
    }

    function test_each_pair_is_one_step_of_the_slider() {
        const page = openReader().page, chooser = page.chooser, control = chooser.slider.control;
        compare([control.from, control.to], [1, 4]);
        control.forceActiveFocus();
        for (const pages of ["2–3", "4–5", "6–7"]) {
            keyClick(Qt.Key_Right);
            compare(chooser.field.text, pages);
        }
        compare(screenReader.read(control).description, "Pages 6 and 7 of 7");
        compare(screenReader.read(chooser.field.input).description, "Pages 6 and 7 of 7");
        // While it is dragged both name the pages that it would open.
        const at = step => 6 + (control.width - 12) * (step - 1) / 3;
        mousePress(control, at(4), control.height / 2);
        mouseMove(control, at(3), control.height / 2);
        mouseMove(control, at(2), control.height / 2);
        compare(chooser.field.text, "2–3");
        compare(chooser.slider.valueText, "Pages 2 and 3 of 7");
        compare(page.reader.page, 6);
        mouseRelease(control, at(2), control.height / 2);
        compare(page.reader.shownText, "Pages 2 and 3 of 7");
        // A typed number is that of one page.
        chooser.field.focusInput();
        keyClick("5");
        keyClick(Qt.Key_Return);
        compare(page.reader.page, 5);
        compare(chooser.field.text, "4–5");
        // Where pages stand alone each is a step.
        page.parent.width = 800;
        compare(control.to, 7);
        compare(control.value, 5);
    }

    function test_the_controls_rest_and_come_back_with_the_pointer_or_the_focus() {
        const page = openReader({}, { width: 1200, height: 800 }).page;
        mouseMove(page.stage, 600, 300);
        tryCompare(page, "resting", true, 5000);
        // A hand that rests on the mouse moves it a little.
        mouseMove(page.stage, 620, 300);
        mouseMove(page.stage, 612, 300);
        verify(page.resting);
        wait(1100);
        console.log("T", Date.now() % 100000, "to 640");
        mouseMove(page.stage, 640, 300);
        console.log("T", Date.now() % 100000, "resting", page.resting);
        verify(page.resting, "the movements of a second count");
        console.log("T", Date.now() % 100000, "to 660");
        mouseMove(page.stage, 660, 300);
        console.log("T", Date.now() % 100000, "resting", page.resting);
        tryCompare(page, "resting", false);
        tryCompare(page, "resting", true, 5000);
        // Near the place of a bar any movement brings it.
        mouseMove(page.stage, 660, 740);
        verify(!page.resting);
        mouseMove(page.stage, 660, 400);
        tryCompare(page, "resting", true, 5000);
        keyClick(Qt.Key_Tab);
        verify(page.backButton.activeFocus);
        verify(!page.resting);
        wait(3200);
        verify(!page.resting);
    }

    function test_the_controls_stay_below_a_mouse_that_rests_on_one_of_them() {
        const page = openReader({}, { width: 1200, height: 800 }).page;
        mouseMove(page.bookmarkButton, 16, 16);
        wait(3300);
        verify(!page.resting);
        // The time begins when the mouse leaves it.
        mouseMove(page.stage, 600, 400);
        wait(1500);
        verify(!page.resting);
        tryCompare(page, "resting", true, 3000);
    }

    function test_a_button_that_turns_the_page_shows_near_the_mouse_alone() {
        const page = openReader({}, { width: 1200, height: 800 }).page;
        mouseMove(page.stage, 600, 400);
        compare(page.leftButton.opacity, 0);
        compare(page.rightButton.opacity, 0);
        mouseMove(page.stage, 1055, 500);
        tryCompare(page.rightButton, "opacity", 1);
        compare(page.leftButton.opacity, 0);
        mouseClick(page.rightButton);
        compare(page.reader.page, 2);
        // At the end of its way back nothing turns any more.
        mouseMove(page.stage, 20, 500);
        tryCompare(page.leftButton, "opacity", 1);
        tryCompare(page.rightButton, "opacity", 0);
        mouseClick(page.leftButton);
        compare(page.reader.page, 1);
        tryCompare(page.leftButton, "opacity", 0);
        // The keyboard finds both without a mouse.
        mouseMove(page.stage, 600, 400);
        page.rightButton.button.forceActiveFocus();
        tryCompare(page.rightButton, "opacity", 1);
        compare(screenReader.read(page.leftButton.button).name, "Previous page");
    }

    function test_every_control_has_a_name_and_says_what_is_on() {
        const page = openReader().page;
        const named = [
            [page.backButton, "Back"], [page.bookmarkButton, "Bookmark page 1"], [page.searchButton, "Search this issue"], [page.panelButton, "Pages and bookmarks"],
            [page.viewPanel.button, "View"], [page.downloadButton, "Download the file"],
            [page.fullButton, "Full screen"], [page.previousButton.button, "Previous page"], [page.nextButton.button, "Next page"],
            [page.chooser.slider.control, "Page"], [page.chooser.field.input, "Page number"]
        ];
        for (const [control, name] of named) compare(screenReader.read(control).name, name);
        verify(screenReader.read(page.searchButton).states.indexOf("checked") < 0);
        page.searchButton.activate();
        verify(screenReader.read(page.searchButton).states.indexOf("checked") >= 0);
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
        tryCompare(picture.problem, "text", "This page could not be loaded.");
        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/issues/winter/pages/1": testCase.picture() });
        compare(screenReader.read(picture.problem.retryButton).name, "Retry page 1");
        click(picture.problem.retryButton);
        tryVerify(() => picture.picture.status === Image.Ready);
        compare(picture.problem.text, "");
    }

    readonly property var notLoaded: ({ ok: false, status: 500, data: null, error: "" })
    readonly property var notDrawn: ({ ok: false, status: 503, data: null, error: "" })

    function test_two_pages_that_did_not_come_say_so_once_and_have_one_retry() {
        const second = "GET /api/reading/issues/winter/pages/2", third = "GET /api/reading/issues/winter/pages/3";
        const f = openReader({
            "GET /api/reading/issues/winter": detail("winter", { reading: { page: 2, readAt: null } }), [second]: notLoaded, [third]: notLoaded
        });
        const pair = () => findChild(sheet(f.page, "2-3"), "readerSheetProblem");
        const page = number => findChild(sheet(f.page, "2-3"), "readerPage-" + number);
        tryVerify(() => pair() !== null && pair().text === "These pages could not be loaded.");
        compare(pair().width, page(2).width + page(3).width);
        for (const number of [2, 3]) verify(!page(number).problem.visible);
        compare(screenReader.read(pair().retryButton).name, "Retry pages 2 and 3");
        compare(pair().retryButton.text, "Retry");

        // One of them comes, and the other one stands alone with its failure.
        f.server.routes = Object.assign({}, f.server.routes, { [third]: testCase.picture() });
        const asked = f.server.requests.length;
        click(pair().retryButton);
        for (const path of [second, third]) {
            tryVerify(() => f.server.requests.slice(asked).some(request => "GET " + request.path === path && request.query.width === 1600), 5000, path);
        }
        tryVerify(() => page(3).picture.visible);
        verify(!pair().visible);
        compare(page(2).problem.text, "This page could not be loaded.");
        compare(screenReader.read(page(2).problem.retryButton).name, "Retry page 2");
        f.server.routes = Object.assign({}, f.server.routes, { [second]: testCase.picture() });
        click(page(2).problem.retryButton);
        tryVerify(() => page(2).picture.visible);
    }

    function test_the_small_picture_stands_in_the_place_of_the_page_until_the_usual_one_is_drawn() {
        const path = "GET /api/reading/issues/winter/pages/1";
        const f = openReader({ [path]: query => query.width === 240 ? testCase.picture() : testCase.notDrawn });
        const page = findChild(sheet(f.page, "1"), "readerPage-1");
        tryVerify(() => page.smallPicture.visible);
        verify(!page.picture.visible);
        const placeOf = picture => [picture.x, picture.y, picture.width, picture.height];
        const place = placeOf(page.smallPicture);
        compare(place, [0, 0, page.width, page.height]);
        // It is enlarged smoothly from what the server has drawn.
        compare(page.smallPicture.sourceSize.width, 240);
        wait(1100);
        compare(page.waiting.visible, false);

        const middle = () => grabImage(page).pixel(page.width / 2, page.height / 2);
        const printed = middle(), warmth = DesktopTheme.reader.paper.warm;
        f.page.act("setView", { paper: "warm" });
        tryVerify(() => Math.abs(middle().b - printed.b * warmth.b) < 0.02);

        let blank = false;
        page.smallPicture.drawnChanged.connect(() => { if (!page.smallPicture.drawn && !page.picture.drawn) blank = true; });
        f.server.routes = Object.assign({}, f.server.routes, { [path]: testCase.picture() });
        tryVerify(() => page.picture.visible);
        tryVerify(() => !page.smallPicture.visible);
        verify(!blank);
        compare(placeOf(page.picture), place);
    }

    function test_a_page_of_which_nothing_is_there_says_after_a_second_that_it_is_on_its_way() {
        const path = "GET /api/reading/issues/winter/pages/1";
        const f = openReader({ [path]: testCase.notDrawn });
        const page = findChild(sheet(f.page, "1"), "readerPage-1");
        verify(!page.waiting.visible);
        screenReader.spoken();
        tryCompare(page.waiting, "visible", true);
        compare(page.waiting.text, "Drawing page 1…");
        let said = [];
        tryVerify(() => {
            said = said.concat(screenReader.spoken());
            return said.includes("Drawing page 1…");
        });
        f.server.routes = Object.assign({}, f.server.routes, { [path]: testCase.picture() });
        tryVerify(() => page.picture.visible);
        verify(!page.waiting.visible);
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
        compare(router.route, "/reading/issues/winter?page=5&q=harbour");
        router.back();
        tryCompare(page.results.cards, "count", 2);
        compare(page.searchField.text, "harbour");
        card.titleLink.activate();
        compare(router.route, "/reading/issues/winter");
        router.back();

        page.searchField.focusInput();
        type("ferry");
        keyClick(Qt.Key_Return);
        tryCompare(page.results.message, "text", "No page has these words. Scanned pages are found once the server has read them, and comics are not searched.");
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
        verify(page.panel !== null);
        compare(page.panel.width, 320);
        compare(page.stage.width, 880);
        compare(screenReader.read(page.panel).name, "Pages, bookmarks and search");
        compare(page.panel.tabs.currentKey, "search");
        verify(page.panel.content.field.activeFocus);
        verify(screenReader.read(page.searchButton).states.indexOf("checked") >= 0);
        type(" harbour");
        compare(f.server.reads("/api/reading/issues/winter/search"), 0);
        keyClick(Qt.Key_Return);
        tryCompare(page.panel.content.list, "count", 3);
        compare(f.server.last("GET", "/api/reading/issues/winter/search").query.q, "harbour");
        compare(page.panel.content.message.text, "3 pages");

        const rows = page.panel.content.list;
        tryVerify(() => rows.itemAtIndex(2) !== null);
        compare(screenReader.read(rows.itemAtIndex(1)).name, "Page 5, …at the harbours of the coast…");
        verify(rows.itemAtIndex(0).selected);
        click(rows.itemAtIndex(1));
        compare(page.reader.page, 5);
        tryVerify(() => rows.itemAtIndex(1).selected && !rows.itemAtIndex(0).selected);
        verify(page.panel !== null);
        // A pointer leaves the keys to the pages, and a key leaves them in the list, where those of the reader rest.
        rows.itemAtIndex(1).forceActiveFocus();
        for (const key of [Qt.Key_Right, Qt.Key_End, Qt.Key_F]) keyClick(key);
        compare(page.reader.page, 5);
        verify(!page.fillsWindow);

        // Escape closes the list first, and the words are there when it opens again.
        keyClick(Qt.Key_Escape);
        compare(page.panel, null);
        compare(page.stage.width, 1200);
        compare(f.router.path, "/reading/issues/winter");
        keyClick(Qt.Key_Right);
        verify(page.reader.page > 5);
        mouseClick(page.searchButton);
        compare(page.panel.content.field.text, "harbour");
        compare(page.panel.content.list.count, 3);
        compare(f.server.reads("/api/reading/issues/winter/search"), 1);
        page.focusInitial();
        keyClick(Qt.Key_Escape);
        compare(page.panel, null);
        verify(page.findStrip.visible);
        keyClick(Qt.Key_Escape);
        verify(!page.findStrip.visible, "the finds are gone");
        compare(page.reader.findStrip, null);
        compare(f.router.route, "/reading/issues/winter");
        keyClick(Qt.Key_Escape);
        compare(f.router.path, "/reading/publications/harbour");
    }

    function test_the_finds_of_an_issue_follow_each_other_without_the_list() {
        const f = openReader({
            "GET /api/reading/issues/winter": detail("winter", { hasText: true }), "GET /api/reading/issues/winter/search": testCase.foundInWinter
        });
        const page = f.page, strip = page.findStrip;
        verify(!strip.visible);
        verify(page.takesSearch());
        verify(page.panel.content.field.activeFocus);
        type("harbour");
        keyClick(Qt.Key_Return);
        tryVerify(() => strip.visible);
        compare(strip.count.text, "3 pages");
        // At the end of the lower bar, behind the page field.
        tryVerify(() => page.mapFromItem(strip, 0, 0).x > page.mapFromItem(page.chooser.field, 0, 0).x);
        verify(page.mapFromItem(strip, 0, 0).y > page.bottomBar.y);

        const pages = page.search.pages.map(found => found.page).sort((one, other) => one - other);
        // The same words lead on from the field, and the list marks the find.
        keyClick(Qt.Key_Return);
        compare(page.reader.page, pages[0]);
        compare(strip.count.text, "1 of 3 pages");
        keyClick(Qt.Key_F3);
        compare(strip.count.text, "2 of 3 pages");
        compare(page.reader.page, pages[1]);
        keyClick(Qt.Key_F3, Qt.ShiftModifier);
        compare(strip.count.text, "1 of 3 pages");
        // Before the first one the last follows, and behind it the first.
        click(strip.previousButton);
        compare(strip.count.text, "3 of 3 pages");
        compare(page.reader.page, pages[2]);
        keyClick(Qt.Key_F3);
        compare(strip.count.text, "1 of 3 pages");
        click(strip.nextButton);
        click(strip.nextButton);
        compare(strip.count.text, "3 of 3 pages");
        // All steps are one jump.
        keyClick(Qt.Key_Backspace);
        compare(page.reader.page, 1);
        verify(!page.returnButton.visible);

        // In narrow pages the strip lies above the lower bar.
        page.closePanel();
        page.parent.width = 600;
        waitForPolish(testCase.Window.window);
        verify(strip.raised);
        verify(page.mapFromItem(strip, 0, strip.height).y <= page.bottomBar.y);
        verify(page.mapFromItem(strip, strip.width, 0).x <= 600);
        click(strip.endButton);
        verify(!strip.visible && page.activeFocus);
        compare(f.router.route, "/reading/issues/winter");
    }

    function test_the_last_searches_are_offered_with_an_empty_field() {
        const f = openReader({
            "GET /api/reading/issues/winter": detail("winter", { hasText: true }), "GET /api/reading/issues/winter/search": testCase.foundInWinter
        });
        const page = f.page;
        PageMarks.actions.call("reader.forgetSearches", {});
        page.takesSearch();
        const search = page.panel.content;
        compare(search.lastSearches.count, 0);
        for (const words of ["harbour", "library"]) {
            search.field.text = "";
            type(words);
            keyClick(Qt.Key_Return);
        }
        tryCompare(search.list, "count", 3);
        compare(search.lastSearches.itemAt(0)?.visible ?? false, false);
        click(page.findStrip.endButton);
        tryVerify(() => search.lastSearches.count === 2 && search.lastSearches.itemAt(0).visible);
        compare(search.field.text, "");
        compare([search.lastSearches.itemAt(0).text, search.lastSearches.itemAt(1).text], ["library", "harbour"]);
        click(search.lastSearches.itemAt(1));
        tryCompare(search.field, "text", "harbour");
        tryVerify(() => page.findStrip.visible);
        page.find("");
        click(search.forgetButton);
        tryCompare(search.lastSearches, "count", 0);
    }

    function test_the_search_key_of_the_shell_opens_that_of_the_issue_and_not_in_a_comic() {
        const f = openWordsShell();
        keyClick(Qt.Key_F, Qt.ControlModifier);
        compare(f.page.panelTab, "search");
        verify(f.page.panel.content.field.activeFocus);
        f.page.closePanel();
        f.page.offersSearch = false;
        keyClick(Qt.Key_F, Qt.ControlModifier);
        compare(f.page.panelTab, "");
        verify(!f.page.activeFocus, "the search of the sidebar has the keys");
    }

    function test_in_a_narrow_window_the_search_covers_the_pages_until_one_is_chosen() {
        const page = openReader({
            "GET /api/reading/issues/winter": detail("winter", { hasText: true }), "GET /api/reading/issues/winter/search": testCase.foundInWinter
        }, { width: 700, height: 800 }).page;
        mouseClick(page.searchButton);
        compare(page.panel.width, 700);
        verify(!page.stage.visible);
        type("harbour");
        keyClick(Qt.Key_Return);
        tryCompare(page.panel.content.list, "count", 3);
        tryVerify(() => page.panel.content.list.itemAtIndex(2) !== null);
        click(page.panel.content.list.itemAtIndex(2));
        compare(page.panel, null);
        compare(page.reader.page, 6);
        verify(page.stage.visible);
        keyClick(Qt.Key_Left);
        compare(page.reader.page, 5);
    }

    function test_an_issue_without_text_says_that_it_cannot_be_searched() {
        const page = openReader().page;
        mouseClick(page.searchButton);
        compare(page.panel.content.message.text, "No words of this issue can be searched so far.");
        verify(!page.panel.content.field.visible && !page.panel.content.submitButton.visible);
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 1);
        keyClick(Qt.Key_Escape);
        compare(page.panel, null);
    }

    function test_a_search_in_the_issue_that_failed_can_be_made_again() {
        const f = openReader({
            "GET /api/reading/issues/winter": detail("winter", { hasText: true }), "GET /api/reading/issues/winter/search": { ok: false, status: 500, data: null, error: "" }
        });
        mouseClick(f.page.searchButton);
        type("harbour");
        f.page.panel.content.submitButton.activate();
        tryCompare(f.page.panel.content.message, "text", "The pages could not be searched.");
        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/issues/winter/search": testCase.foundInWinter });
        f.page.panel.content.retryButton.activate();
        tryCompare(f.page.panel.content.message, "text", "3 pages");
        verify(!f.page.panel.content.retryButton.visible);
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
        verify(f.page.panel !== null);
        f.router.navigate("/reading/issues/winter?page=3");
        tryVerify(() => f.page.reader.page === 3);
        compare(f.page.panel, null);
        verify(f.page.stage.visible);
        keyClick(Qt.Key_Right);
        compare(f.page.reader.page, 4);
    }

    // ---- Bookmarks, pages and the view ----

    /** A bookmark as the server has it. */
    function mark(page, note) {
        return { publicId: "mark-" + page, kind: "bookmark", page: page, note: note || null, createdAt: "2026-12-30T20:00:00Z", updatedAt: "2026-12-30T20:00:00Z" };
    }

    /** The bookmarks of the issue on a server that keeps what is sent to it. `kept.marks` has their notes by page. */
    function markRoutes(kept) {
        const routes = {
            "GET /api/reading/issues/winter/marks": () => Object.keys(kept.marks).map(page => testCase.mark(Number(page), kept.marks[page]))
        };
        for (let page = 1; page <= 7; ++page) {
            const at = page;
            routes["PUT /api/reading/issues/winter/bookmarks/" + at] = (query, body) => {
                kept.marks = Object.assign({}, kept.marks, { [at]: body.note !== undefined ? body.note : kept.marks[at] || "" });
                return testCase.mark(at, kept.marks[at]);
            };
            routes["DELETE /api/reading/issues/winter/bookmarks/" + at] = () => {
                const others = Object.assign({}, kept.marks);
                delete others[at];
                kept.marks = others;
                ++kept.removals;
                return { ok: true, status: 204, data: null, error: "" };
            };
        }
        return routes;
    }

    /** The reader with these bookmarks, whose notes stand by their page. */
    function openMarked(marks, size, over, page) {
        const kept = { marks: marks };
        const f = openReader(Object.assign(markRoutes(kept), over || {}), size, page);
        tryVerify(() => f.server.reads("/api/reading/issues/winter/marks") > 0);
        return Object.assign(f, { kept: kept });
    }

    /** A row of a list, which the list makes with its next frame. */
    function rowOf(list, index) {
        tryVerify(() => list.itemAtIndex(index) !== null);
        return list.itemAtIndex(index);
    }

    function sign(page, number) { return findChild(page.stage, "readerBookmark-" + number); }

    function test_a_page_is_bookmarked_with_its_button_and_with_b() {
        const f = openMarked({}), page = f.page;
        page.nextButton.button.activate();
        compare(page.reader.shownText, "Pages 2 and 3 of 7");
        compare(page.bookmarkButton.text, "Bookmark page 2");
        click(page.bookmarkButton);
        // It shows before the server has answered.
        compare(page.bookmarkButton.text, "Remove the bookmark of page 2");
        verify(page.bookmarkButton.checked && page.bookmarkButton.icon.filled);
        verify(screenReader.read(page.bookmarkButton).states.indexOf("checked") < 0, "the name says it");
        tryVerify(() => f.kept.marks[2] !== undefined);
        compare(f.server.last("PUT", "/api/reading/issues/winter/bookmarks/2").body, {});
        const left = findChild(sheet(page, "2-3"), "readerPage-2");
        compare(screenReader.read(left).name, "Page 2, bookmarked");
        compare(screenReader.read(findChild(sheet(page, "2-3"), "readerPage-3")).name, "Page 3");
        // It is in sight once the pages have slid in.
        tryVerify(() => sign(page, 2) !== null && sign(page, 2).visible);
        compare(sign(page, 3), null);

        // The click has left the keys to the pages.
        keyClick(Qt.Key_B);
        compare(page.bookmarkButton.text, "Bookmark page 2");
        tryVerify(() => f.kept.marks[2] === undefined);
        compare(f.server.calls("DELETE", "/api/reading/issues/winter/bookmarks/2").length, 1);
        tryVerify(() => sign(page, 2) === null);
    }

    function test_with_two_pages_the_bookmark_is_about_the_first_after_a_turn() {
        const f = openMarked({ 3: "" }), page = f.page;
        keyClick(Qt.Key_Right);
        compare(page.chooser.field.text, "2–3");
        tryVerify(() => sign(page, 3) !== null);
        keyClick(Qt.Key_B);
        tryVerify(() => f.kept.marks[2] !== undefined);
        verify(f.kept.marks[3] !== undefined);
        // Each at the outer corner of its page.
        const paper = findChild(sheet(page, "2-3"), "readerPaper");
        tryCompare(sheet(page, "2-3"), "x", 0);
        compare(sign(page, 2).x, paper.x + 12);
        compare(sign(page, 3).x + sign(page, 3).width, paper.x + paper.width - 12);
    }

    function test_the_sign_of_a_bookmark_stays_in_sight() {
        const page = openMarked({ 1: "" }, { width: 700, height: 800 }).page;
        tryVerify(() => sign(page, 1) !== null);
        tryCompare(sign(page, 1), "y", page.topBar.height);
        page.resting = true;
        const paper = () => findChild(sheet(page, "1"), "readerPaper");
        tryVerify(() => sign(page, 1).y === Math.max(0, paper().y));
        const size = sign(page, 1).width;
        mouseDoubleClickSequence(page.stage, 350, 400);
        tryVerify(() => Math.abs(paper().height - 2000) < 1);
        verify(paper().x + paper().width > 700 && paper().y < 0);
        compare(sign(page, 1).x + sign(page, 1).width, 700 - 12);
        compare(sign(page, 1).width, size);
        // It takes no press. The edge of the page below it does, and moves the enlarged page.
        const touch = touchEvent(page.stage), left = paper().x;
        touch.press(1, sign(page, 1), 5, 5).commit();
        touch.release(1, sign(page, 1), 5, 5).commit();
        tryVerify(() => paper().x < left);
        compare(page.reader.page, 1);
        compare(page.reader.bookmark.set, true);
    }

    function test_a_bookmark_that_the_server_refuses_goes_back() {
        const f = openMarked({}, null, { "PUT /api/reading/issues/winter/bookmarks/1": { ok: false, status: 500, data: null, error: "" } });
        const said = [];
        DesktopToasts.host = { notify: (text, kind) => said.push([text, kind]) };
        f.server.slow = ["/api/reading/issues/winter/bookmarks/1"];
        keyClick(Qt.Key_B);
        tryCompare(f.page.bookmarkButton, "text", "Remove the bookmark of page 1");
        tryVerify(() => f.server.held.length === 1);
        f.server.release();
        tryCompare(f.page.bookmarkButton, "text", "Bookmark page 1");
        DesktopToasts.host = null;
        compare(said, [["Page 1 could not be bookmarked. Try again.", "error"]]);
    }

    function test_a_screen_reader_hears_a_turn_and_not_a_mark() {
        const f = openMarked({ 2: "" }, { width: 700, height: 800 });
        wait(0);
        screenReader.spoken();
        keyClick(Qt.Key_Right);
        let said = [];
        tryVerify(() => {
            said = said.concat(screenReader.spoken());
            return said.includes("Page 2 of 7, bookmarked");
        });
        keyClick(Qt.Key_B);
        tryVerify(() => f.kept.marks[2] === undefined);
        wait(0);
        compare(screenReader.spoken(), []);
    }

    function test_the_panel_opens_at_the_tab_that_was_shown_last() {
        const f = openMarked({ 2: "Ghita Nørby on the ferry", 5: "" }), page = f.page;
        compare(page.panel, null);
        click(page.panelButton);
        compare(page.panel.tabs.currentKey, "pages");
        compare(page.panel.width, 320);
        compare(page.stage.width, 880);
        verify(page.panelButton.checked && !page.searchButton.checked);
        // After a click the keys go on reading.
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 2);

        click(page.panel.tabs.itemAt(1));
        compare(page.panelTab, "bookmarks");
        tryCompare(page.panel.content.list, "count", 2);
        verify(page.panelButton.checked);
        // The other button changes the tab, and the one that is on closes the panel.
        click(page.searchButton);
        compare(page.panelTab, "search");
        verify(!page.panelButton.checked && page.searchButton.checked);
        click(page.panelButton);
        compare(page.panelTab, "bookmarks");
        click(page.panelButton);
        compare(page.panel, null);
        compare(page.stage.width, 1200);

        const second = createTemporaryObject(readerComponent, create(hostComponent, { width: 1200, height: 800 }),
                                             { client: f.client, router: f.router, params: { publicId: "winter" } });
        tryCompare(second, "reading", true);
        click(second.panelButton);
        compare(second.panelTab, "bookmarks");
    }

    function test_the_panel_by_keyboard() {
        const f = openMarked({ 5: "Ove Sprogøe" }), page = f.page;
        keyClick(Qt.Key_O);
        const overview = page.panel.content;
        tryVerify(() => overview.grid.shownCell !== null && overview.grid.shownCell.activeFocus);
        compare(screenReader.read(overview.grid.shownCell).name, "Page 1");
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Left);
        const fourth = overview.grid.itemAtIndex(overview.indexOf(4));
        verify(fourth.activeFocus);
        // The keys that turn the pages rest meanwhile, and the bookmark is that of the open page.
        compare(page.reader.page, 1);
        keyClick(Qt.Key_B);
        tryVerify(() => f.kept.marks[1] !== undefined);
        tryVerify(() => overview.grid.itemAtIndex(overview.indexOf(1)).row.bookmarked);
        keyClick(Qt.Key_Return);
        compare(page.reader.page, 4);
        compare(page.reader.shownText, "Pages 4 and 5 of 7, page 5 bookmarked");
        verify(fourth.activeFocus);

        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        verify(page.panel.closeButton.activeFocus);
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        verify(page.panel.tabs.activeFocus);
        keyClick(Qt.Key_Home);
        verify(page.panel.tabs.itemAt(0).activeFocus);
        keyClick(Qt.Key_Right);
        keyClick(Qt.Key_Return);
        compare(page.panelTab, "bookmarks");
        verify(page.panel.tabs.itemAt(1).activeFocus);
        tryCompare(page.panel.content.list, "count", 2);
        compare(screenReader.read(rowOf(page.panel.content.list, 1)).name, "Bookmark, page 5, Ove Sprogøe");
        keyClick(Qt.Key_Escape);
        compare(page.panel, null);
        verify(page.activeFocus);
        keyClick(Qt.Key_Right);
        verify(page.reader.page > 4);

        // It opens at the first bookmark, and the same key closes it.
        keyClick(Qt.Key_O);
        tryVerify(() => page.panel.content.list.itemAtIndex(0) !== null && page.panel.content.list.itemAtIndex(0).activeFocus);
        keyClick(Qt.Key_Return);
        compare(page.reader.page, 1);
        keyClick(Qt.Key_O);
        compare(page.panel, null);
        compare(f.router.path, "/reading/issues/winter");
    }

    function test_the_letters_of_the_reader_are_letters_in_its_search() {
        const f = openMarked({}, null, { "GET /api/reading/issues/winter": detail("winter", { hasText: true }) });
        mouseClick(f.page.searchButton);
        type("bob");
        compare(f.page.panel.content.field.text, "bob");
        for (let count = 0; count < 4; ++count) keyClick(Qt.Key_Backspace);
        compare(f.page.panel.content.field.text, "");
        compare(f.page.reader.bookmark.set, false);
        compare(f.page.panelTab, "search");
    }

    /** The reader with an issue of many pages. */
    function openLong(count, marks, size, over, page) {
        const routes = { "GET /api/reading/issues/winter": detail("winter", { pageCount: count }) };
        for (let number = 1; number <= count; ++number) routes["GET /api/reading/issues/winter/pages/" + number] = picture();
        return openMarked(marks || {}, size, Object.assign(routes, over || {}), page);
    }

    /** The pages whose small pictures were asked for. */
    function smallPages(server) {
        return server.requests.filter(request => request.query.width === 240).map(request => Number(request.path.split("/").pop())).sort((one, other) => one - other);
    }

    function test_the_overview_opens_at_the_shown_page_and_loads_what_is_near() {
        const f = openLong(100, {}, null, {}, 60), page = f.page;
        click(page.panelButton);
        const overview = page.panel.content, grid = overview.grid;
        // The cover and the last page stand alone, each beside an empty place.
        tryCompare(grid, "count", 102);
        tryVerify(() => overview.placed);
        const cell = grid.shownCell;
        compare(cell.row.page, 60);
        const middle = cell.mapToItem(grid, 0, cell.height / 2).y;
        verify(Math.abs(middle - grid.height / 2) < cell.height, "in the middle");
        verify(cell.selected);
        verify(screenReader.read(cell).states.indexOf("selected") >= 0);
        tryVerify(() => cell.picture.status === Image.Ready);
        wait(300);
        const asked = smallPages(f.server);
        verify(asked.includes(60));
        verify(asked.length < 50, asked.length + " pictures");
        verify(asked[0] > 30 && asked[asked.length - 1] < 90);
    }

    function test_the_overview_follows_a_turn_until_it_is_scrolled() {
        const f = openLong(100), page = f.page;
        click(page.panelButton);
        const overview = page.panel.content, grid = overview.grid;
        tryVerify(() => overview.placed);
        const inSight = number => {
            const cell = grid.itemAtIndex(overview.indexOf(number));
            return cell !== null && cell.mapToItem(grid, 0, 0).y >= 0 && cell.mapToItem(grid, 0, cell.height).y <= grid.height;
        };
        verify(inSight(1) && !inSight(30));
        page.act("goTo", { page: 30 });
        tryVerify(() => inSight(30));
        verify(!overview.scrolled);
        mouseWheel(grid, 100, 100, 0, -240);
        tryCompare(overview, "scrolled", true);
        tryCompare(grid, "moving", false);
        const place = grid.contentY;
        page.act("goTo", { page: 90 });
        tryCompare(page.reader, "page", 90);
        wait(50);
        compare(grid.contentY, place);

        // A bookmark from another device leaves it where it is.
        const kept = grid.itemAt(10, place + 200), number = kept.row.page;
        f.kept.marks = { [number]: "" };
        f.client.change(["marks"]);
        tryVerify(() => kept.row.bookmarked);
        compare(grid.contentY, place);
        compare(grid.itemAt(10, place + 200), kept);
        compare(screenReader.read(kept).name, "Page " + number + ", bookmarked");

        // From a page that is chosen there it follows again, and a pointer leaves the keys to the pages.
        click(kept);
        compare(page.reader.page, number);
        verify(page.activeFocus && !page.panel.activeFocus);
        page.act("goTo", { page: 70 });
        tryVerify(() => inSight(70));
    }

    function test_the_overview_has_the_two_of_a_pair_beside_each_other() {
        // The fourth page is a wide one.
        const sizes = [1, 2, 3, 4, 5, 6, 7].map(number => [number === 4 ? 1200 : 600, 800]);
        const f = openMarked({ 2: "Ghita Nørby", 3: "" }, { width: 1400, height: 900 }, { "GET /api/reading/issues/winter": detail("winter", { pageSizes: sizes }) });
        const page = f.page;
        keyClick(Qt.Key_O);
        const overview = page.panel.content, grid = overview.grid;
        const cells = () => overview.overview.pages.map(row => row.page);
        const cellOf = number => grid.itemAtIndex(overview.indexOf(number));
        const placeOf = number => cellOf(number).mapToItem(grid, 0, 0);
        tryVerify(() => cells().length === 10 && cellOf(7) !== null);
        compare(cells(), [0, 1, 2, 3, 4, 0, 5, 6, 7, 0]);
        compare(grid.columns, 2);
        compare(placeOf(2).y, placeOf(3).y);
        verify(placeOf(2).x < placeOf(3).x);
        compare(placeOf(1).x, placeOf(3).x);
        compare(placeOf(4).x, placeOf(2).x);
        verify(!grid.itemAtIndex(0).visible, "nothing stands before the cover");
        // The ribbon of a bookmark with a note has writing here, too.
        tryVerify(() => cellOf(2).sign.visible && cellOf(3).sign.visible);
        verify(cellOf(2).sign.noted && !cellOf(3).sign.noted);

        // The arrows pass an empty place.
        tryVerify(() => cellOf(1).activeFocus);
        const go = (key, number) => {
            keyClick(key);
            tryVerify(() => cellOf(number).activeFocus, 1000, "to page " + number);
        };
        go(Qt.Key_Down, 3);
        go(Qt.Key_Down, 4);
        go(Qt.Key_Down, 5);
        go(Qt.Key_Up, 4);
        go(Qt.Key_Up, 2);
        go(Qt.Key_Up, 1);

        page.act("shiftPairs");
        tryVerify(() => cells()[0] === 1);
        compare(cells(), [1, 2, 3, 0, 4, 0, 5, 6, 7, 0]);
        // A narrow reader shows single pages, and so does the overview.
        page.act("setView", { layout: "one" });
        tryVerify(() => cells().length === 7);
    }

    function test_the_overview_keeps_its_page_in_sight_when_the_pairs_shift() {
        // An odd number of pages has as many rows after the shift.
        const f = openLong(101, {}, null, {}, 60), page = f.page;
        click(page.panelButton);
        const overview = page.panel.content, grid = overview.grid;
        tryVerify(() => overview.placed);
        // The first of a pair at the upper edge goes to the row above when it becomes the second one.
        const top = Math.floor(overview.indexOf(60) / 2) * grid.cellHeight;
        grid.placing = true;
        grid.contentY = top;
        grid.placing = false;
        page.act("shiftPairs");
        tryVerify(() => overview.indexOf(60) === 59);
        tryVerify(() => grid.contentY < top);
        const cell = grid.itemAtIndex(59);
        verify(cell.mapToItem(grid, 0, 0).y >= 0 && cell.mapToItem(grid, 0, cell.height).y <= grid.height);
    }

    function test_every_page_of_the_overview_has_its_own_proportions() {
        // Upright, a wide one and a strip that is far taller than a magazine.
        const sizes = [[600, 800], [1200, 800], [600, 800], [200, 800], [600, 800], [600, 800], [600, 800]];
        const f = openMarked({}, { width: 1200, height: 1200 }, { "GET /api/reading/issues/winter": detail("winter", { pageSizes: sizes }) });
        click(f.page.panelButton);
        const grid = f.page.panel.content.grid;
        const cellOf = number => grid.itemAtIndex(f.page.panel.content.indexOf(number));
        tryVerify(() => cellOf(4) !== null && cellOf(4).picture.status === Image.Ready);
        const pictures = [1, 2, 4].map(number => cellOf(number).picture);
        for (const [index, aspect] of [0.75, 1.5, 0.25].entries()) {
            verify(Math.abs(pictures[index].width / pictures[index].height - aspect) < 0.02, pictures[index].width + " by " + pictures[index].height);
        }
        compare(pictures[0].width, pictures[1].width);
        verify(pictures[2].width < pictures[0].width && pictures[2].height < 1.7 * pictures[0].width);
        // All stand on one line above their numbers.
        compare(pictures[0].mapToItem(cellOf(1), 0, pictures[0].height).y, pictures[1].mapToItem(cellOf(2), 0, pictures[1].height).y);
    }

    function test_a_small_picture_that_failed_keeps_its_place_and_opens_its_page() {
        const gone = { ok: false, status: 500, data: null, error: "" };
        const f = openMarked({}, null, { "GET /api/reading/issues/winter/pages/6": query => query.width === 240 ? gone : testCase.picture() });
        click(f.page.panelButton);
        const grid = f.page.panel.content.grid;
        const cellOf = number => grid.itemAtIndex(f.page.panel.content.indexOf(number));
        tryVerify(() => cellOf(6) !== null && cellOf(6).row.failed === true);
        const cell = cellOf(6);
        compare(cell.height, cellOf(1).height);
        verify(!cell.picture.visible);
        grid.positionViewAtEnd();
        click(cell);
        compare(f.page.reader.page, 6);
    }

    function test_a_jump_can_be_taken_back() {
        const f = openMarked({}, { width: 1200, height: 800 }, { "GET /api/reading/issues/winter": detail("winter", { reading: { page: 2, readAt: null } }) });
        const page = f.page;
        compare(page.reader.page, 2);
        verify(!page.returnButton.visible);
        const length = page.chooser.slider.width;
        keyClick(Qt.Key_End);
        compare(page.reader.shownText, "Pages 6 and 7 of 7");
        verify(page.returnButton.visible);
        compare(page.returnButton.text, "Back to page 2");
        compare(screenReader.read(page.returnButton.button).name, "Back to page 2");
        // Its place at the start of the lower bar is kept free.
        compare(page.mapFromItem(page.returnButton, 0, 0).x, 16);
        verify(page.mapFromItem(page.returnButton, 0, 0).y > page.bottomBar.y);
        compare(page.chooser.slider.width, length);
        verify(page.mapFromItem(page.returnButton, page.returnButton.width, 0).x < page.mapFromItem(page.chooser.slider, 0, 0).x);
        // A turn does not take it away.
        keyClick(Qt.Key_Left);
        verify(page.returnButton.visible);
        click(page.returnButton);
        compare(page.reader.page, 2);
        verify(!page.returnButton.visible);

        // From a page of the overview, and with nothing left it does nothing.
        keyClick(Qt.Key_O);
        const grid = page.panel.content.grid;
        tryVerify(() => grid.shownCell !== null && grid.shownCell.activeFocus);
        keyClick(Qt.Key_End);
        keyClick(Qt.Key_Return);
        compare(page.reader.page, 7);
        compare(page.returnButton.text, "Back to page 2");
        keyClick(Qt.Key_Backspace);
        compare(page.reader.page, 2);
        keyClick(Qt.Key_Backspace);
        compare(page.reader.page, 2);
        compare(f.router.path, "/reading/issues/winter");
        verify(page.panel !== null);
        // Nobody has read the last page.
        compare(f.server.calls("PUT", "/api/reading/issues/winter/position").filter(call => call.body.page === 7).length, 0);
    }

    function test_the_way_back_goes_with_the_fifth_turn_and_stands_above_the_bar_of_narrow_pages() {
        const page = openMarked({}, { width: 700, height: 800 }).page;
        keyClick(Qt.Key_End);
        verify(page.returnButton.visible);
        compare(page.returnButton.x, 16);
        verify(page.returnButton.y + page.returnButton.height < page.bottomBar.y);
        for (let turn = 1; turn <= 4; ++turn) keyClick(Qt.Key_Left);
        verify(page.returnButton.visible);
        keyClick(Qt.Key_Left);
        verify(!page.returnButton.visible);
    }

    function test_the_return_button_that_goes_leaves_the_keys_to_the_pages() {
        const page = openMarked({}).page;
        keyClick(Qt.Key_End);
        page.returnButton.button.forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(page.reader.page, 1);
        verify(!page.returnButton.visible);
        verify(page.activeFocus && !page.returnButton.button.activeFocus);
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 2);
    }

    function test_the_last_page_of_the_newest_issue_says_so_and_leads_to_all_issues() {
        const f = openMarked({}), page = f.page;
        verify(!page.allIssuesButton.visible);
        keyClick(Qt.Key_End);
        verify(page.allIssuesButton.visible);
        compare(page.titleEndText.text, "This is the newest issue.");
        click(page.allIssuesButton);
        compare(f.router.path, "/reading/publications/harbour");
    }

    function test_a_title_goes_on_with_the_issue_that_was_read_last() {
        const kept = twoTitles();
        const routes = titleRoutes(kept);
        const begun = kept.issues.harbour.find(entry => entry.reading.page !== null && entry.reading.readAt === null);
        routes["GET /api/user/continue-reading"] = paged([begun]);
        const f = connect(routes), page = openTitle(f, "harbour");
        tryCompare(page.continueButton, "visible", true);
        verify(page.continueButton.text.startsWith("Continue ") && page.continueButton.text.endsWith(", page " + begun.reading.page), page.continueButton.text);
        click(page.continueButton);
        compare(page.router.path, "/reading/issues/" + begun.publicId);
        const other = openTitle(f, "garden");
        verify(!other.continueButton.visible);
    }

    readonly property var newer: ({ publicId: "spring", designation: { date: "2027-01-07", week: null, number: 1, year: 2027 } })

    function test_the_last_page_offers_the_next_issue_in_its_place() {
        const f = openShell(["publication"], "/reading/issues/winter", {
            "GET /api/reading/issues/winter": detail("winter", { next: testCase.newer }),
            "GET /api/reading/issues/spring": detail("spring", { designation: testCase.newer.designation, reading: { page: 3, readAt: null },
                previous: { publicId: "winter", designation: issue("winter").designation } }),
            "GET /api/reading/issues/spring/marks": []
        });
        const page = f.shell.routeView.currentScreen, router = f.shell.router;
        tryCompare(page, "reading", true);
        page.forceActiveFocus();
        verify(!page.nextIssueButton.visible && !page.previousIssueButton.visible);
        keyClick(Qt.Key_F);
        verify(f.shell.pageFillsWindow);
        page.resting = true;
        keyClick(Qt.Key_End);
        verify(!page.resting, "the controls are in sight at the end");
        verify(page.nextIssueButton.visible);
        compare(page.nextIssueButton.text, "Next issue: 7 January 2027");
        waitForPolish(testCase.Window.window);
        compare(page.nextIssueButton.mapToItem(page, page.nextIssueButton.width, 0).x, page.width - 16);
        // The keys still end here.
        const last = page.reader.page;
        keyClick(Qt.Key_Right);
        compare(page.reader.page, last);

        const length = router.historyLength;
        click(page.nextIssueButton);
        compare(router.route, "/reading/issues/spring");
        compare(router.historyLength, length);
        tryVerify(() => page.reading && page.issue.publicId === "spring");
        compare(f.shell.routeView.currentScreen, page);
        verify(f.shell.pageFillsWindow);
        tryCompare(page.reader, "shownText", "Pages 2 and 3 of 7");
        compare(page.reader.returnPage, 0);
        compare(f.shell.contextPanel.details.publicId, "spring");
        keyClick(Qt.Key_Home);
        verify(page.previousIssueButton.visible);
        compare(page.previousIssueButton.text, "Previous issue: 31 December 2026");
        page.fillsWindow = false;
    }

    function test_the_labels_above_the_lower_bar_never_lie_on_each_other() {
        const f = openMarked({}, { width: 390, height: 800 }, { "GET /api/reading/issues/winter": detail("winter", { next: testCase.newer }) }), page = f.page;
        keyClick(Qt.Key_End);
        const area = item => page.mapFromItem(item, 0, 0, item.width, item.height);
        for (const width of [390, 340, 700, 1200]) {
            page.parent.width = width;
            tryVerify(() => page.returnButton.visible && page.nextIssueButton.visible);
            waitForPolish(testCase.Window.window);
            const back = area(page.returnButton), next = area(page.nextIssueButton);
            verify(back.right <= next.left || next.bottom <= back.top, "apart at " + width);
            verify(back.left >= 0 && next.right <= width && next.left >= 0);
        }
    }

    function test_the_toolbar_is_one_row_at_every_width() {
        const page = openMarked({}, { width: 390, height: 800 }).page;
        const player = createTemporaryObject(playerComponent, testCase, { nowPlaying: { kind: "song", title: "Low Tide", playing: true } });
        page.controller = player;
        for (const width of [390, 500, 640, 767, 768, 820, 900, 1200]) {
            page.parent.width = width;
            waitForPolish(testCase.Window.window);
            const tools = [page.playbackButton, page.bookmarkButton, page.searchButton, page.panelButton, page.viewPanel.button, page.downloadButton, page.fullButton]
                .filter(tool => tool.visible);
            compare(tools.length, width < 768 ? 5 : 7);
            const areas = tools.map(tool => page.mapFromItem(tool, 0, 0, tool.width, tool.height));
            const title = findChild(page, "readerTitle"), names = page.mapFromItem(title, 0, 0, title.width, title.height);
            verify(names.width >= 100 && names.right <= areas[0].left, "room for the names at " + width);
            for (let index = 0; index < areas.length; ++index) {
                compare(areas[index].top, areas[0].top);
                if (index > 0) verify(areas[index].left >= areas[index - 1].right);
            }
            verify(areas[areas.length - 1].right <= width);
            // What the toolbar has no room for is in the panel.
            openView(page);
            compare(page.viewPanel.fullButton.visible, width < 768);
            compare(page.viewPanel.downloadButton.visible, width < 768);
            closeView(page);
        }
    }

    function test_the_upper_bar_has_words_where_there_is_room_for_them() {
        const page = openMarked({}, { width: 879, height: 800 }).page;
        const shown = () => [page.searchButton, page.panelButton, page.viewPanel.button, page.downloadButton, page.fullButton]
            .filter(tool => tool.visible).map(tool => tool.label.visible ? tool.label.text : "");
        compare(shown(), ["", "", "", "", ""]);
        page.parent.width = 880;
        compare(shown(), ["Search", "Pages", "View", "Download", "Full screen"]);
        compare(page.backButton.label.visible, false);
        compare(page.bookmarkButton.label.visible, false);
        // The whole name stays, with the key in the tooltip.
        compare(screenReader.read(page.panelButton).name, "Pages and bookmarks");
        compare(page.panelButton.tooltip, "Pages and bookmarks");
        compare(page.panelButton.shortcut, "O");
        compare(page.viewPanel.button.tooltip, "");
        // The panel takes the room of the last two, which go to the panel View.
        keyClick(Qt.Key_O);
        tryVerify(() => page.panel !== null);
        compare(shown(), ["Search", "Pages", "View"]);
        openView(page);
        verify(page.viewPanel.fullButton.visible && page.viewPanel.downloadButton.visible);
        click(page.viewPanel.fullButton);
        tryCompare(page.viewPanel.panel, "visible", false);
        verify(page.fillsWindow);
        page.fillsWindow = false;
    }

    /** The choices of the panel View that are on. */
    function chosenView(page) { return viewGroups(page).filter(group => group.current >= 0).map(group => group.model[group.current].label); }

    function test_the_view_is_kept_for_all_issues() {
        const f = openMarked({}, null, { "GET /api/reading/issues/spring": detail("spring"), "GET /api/reading/issues/spring/marks": [] }), page = f.page;
        compare(viewGroups(page).map(group => group.heading), ["Pages", "Size", "Paper"]);
        compare(chosenView(page), ["Two where they fit", "Fit page", "As printed"]);
        keyClick(Qt.Key_Right);
        compare(page.reader.twoPages, true);
        chooseView(page, "One page");
        tryCompare(page.reader, "twoPages", false);
        chooseView(page, "Fit width");
        compare(page.reader.fitsWidth, true);
        chooseView(page, "Warm");
        compare(chosenView(page), ["One page", "Fit width", "Warm"]);
        // The keys are with the pages again.
        keyClick(Qt.Key_End);
        compare(page.reader.page, 7);

        const other = createTemporaryObject(readerComponent, create(hostComponent, { width: 1200, height: 800 }),
                                            { client: f.client, router: f.router, params: { publicId: "spring" } });
        tryCompare(other, "reading", true);
        compare(chosenView(other), ["One page", "Fit width", "Warm"]);
    }

    function test_the_panel_view_by_keyboard_and_screen_reader() {
        const page = openMarked({}).page, panel = page.viewPanel.panel;
        const one = label => viewButton(page, label);
        page.viewPanel.button.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryCompare(panel, "opened", true);
        tryVerify(() => one("Two where they fit").activeFocus);
        const first = screenReader.read(one("Two where they fit"));
        verify(first.states.indexOf("checked") >= 0);
        compare(first.description, "Pages");
        // The controls do not go away below it.
        wait(3200);
        verify(!page.resting);
        // What else the reader reports leaves the focus alone.
        page.act("zoom", { factor: 1.5, x: 100, y: 100 });
        wait(50);
        verify(one("Two where they fit").activeFocus);
        // A group is one stop, and the arrows choose and go round.
        keyClick(Qt.Key_Right);
        compare(page.reader.layout, "one");
        verify(one("One page").activeFocus);
        keyClick(Qt.Key_Left);
        keyClick(Qt.Key_Left);
        compare(page.reader.layout, "scroll");
        keyClick(Qt.Key_Left);
        compare(page.reader.layout, "two");
        keyClick(Qt.Key_Tab);
        verify(page.viewPanel.shiftSwitch.control.activeFocus);
        keyClick(Qt.Key_Tab);
        verify(one("Fit page").activeFocus);
        keyClick(Qt.Key_Tab);
        verify(one("As printed").activeFocus);
        keyClick(Qt.Key_Up);
        compare(page.reader.paper, "inverted");
        compare(screenReader.read(one("Inverted, photos too")).description, "Paper");
        keyClick(Qt.Key_Escape);
        tryCompare(panel, "visible", false);
        tryVerify(() => page.viewPanel.button.activeFocus);
        verify(page.reading, "Escape has closed the panel alone");
    }

    function test_an_enlarged_page_has_its_size_in_the_panel_and_each_choice_leads_back() {
        const page = openMarked({}, { width: 700, height: 800 }).page;
        keyClick(Qt.Key_Equal);
        keyClick(Qt.Key_Equal);
        openView(page);
        compare(page.viewPanel.fitOptions.heading, "Size, 156\u00a0%");
        compare(chosenView(page), ["Two where they fit", "As printed"]);
        mouseClick(viewButton(page, "Fit page"));
        compare(page.reader.zoom, 1);
        compare(page.viewPanel.fitOptions.heading, "Size");
        closeView(page);
    }

    function test_a_press_beside_the_panel_view_closes_it_and_turns_nothing() {
        const page = openMarked({}, { width: 1200, height: 650 }).page, panel = page.viewPanel.panel;
        openView(page);
        compare(panel.width, 360);
        compare(panel.x + panel.width, 1200 - 8);
        verify(panel.y + panel.height <= 650 - 8);
        verify(page.viewPanel.scroller.contentItem.contentHeight <= panel.height, "nothing is out of sight");
        mouseClick(page, 200, 300);
        tryCompare(panel, "visible", false);
        compare(page.reader.page, 1);
        // In a narrow window it is a sheet from below that leaves the page in sight.
        page.parent.width = 390;
        openView(page);
        compare(panel.width, 390);
        compare(panel.y + panel.height, 650);
        verify(panel.height <= 650 * 0.7 + 1);
        closeView(page);
    }

    function test_the_paper_colours_the_page_and_moves_nothing() {
        const page = openMarked({}, { width: 700, height: 800 }).page;
        const picture = () => findChild(sheet(page, "1"), "readerPage-1").picture;
        tryVerify(() => picture().status === Image.Ready);
        const paper = findChild(sheet(page, "1"), "readerPaper");
        const place = [paper.x, paper.y, paper.width, paper.height];
        const seen = () => {
            const at = page.stage.mapFromItem(paper, paper.width / 2, paper.height / 2);
            return grabImage(page.stage).pixel(at.x, at.y);
        };
        const near = (one, other) => Math.abs(one - other) < 0.02;
        const show = name => {
            page.act("setView", { paper: name });
            // The page before stays until the other one is made.
            verify(picture().visible);
            tryVerify(() => picture().status === Image.Ready);
            return seen();
        };
        const printed = seen();
        const warm = show("warm"), warmth = DesktopTheme.reader.paper.warm;
        verify(near(warm.r, printed.r * warmth.r) && near(warm.g, printed.g * warmth.g) && near(warm.b, printed.b * warmth.b), printed + " became " + warm);
        const dimmed = show("dimmed"), dimming = DesktopTheme.reader.paper.dimmed;
        verify(near(dimmed.r, printed.r * dimming.r) && near(dimmed.b, printed.b * dimming.b), printed + " became " + dimmed);
        const inverted = show("inverted"), matrix = DesktopTheme.reader.paper.inverted;
        const red = Math.max(0, Math.min(1, matrix[0] * printed.r + matrix[1] * printed.g + matrix[2] * printed.b + matrix[3]));
        verify(near(inverted.r, red), printed + " became " + inverted);
        compare([paper.x, paper.y, paper.width, paper.height], place);
        compare(String(show("printed")), String(printed));
    }

    function test_in_a_narrow_reader_the_panel_covers_the_pages_until_one_is_chosen() {
        const f = openMarked({ 6: "" }, { width: 879, height: 800 }), page = f.page;
        click(page.panelButton);
        compare(page.panel.width, 879);
        verify(!page.stage.visible);
        const grid = page.panel.content.grid;
        verify(grid.columns > 2);
        // Without pages in sight the keys belong to the panel.
        tryVerify(() => page.panel.activeFocus);
        tryVerify(() => grid.itemAtIndex(3) !== null);
        click(grid.itemAtIndex(3));
        compare(page.panel, null);
        compare(page.reader.page, 4);
        verify(page.stage.visible);
        click(page.panelButton);
        click(page.panel.tabs.itemAt(1));
        tryVerify(() => page.panel.content.list.itemAtIndex(0) !== null);
        click(page.panel.content.list.itemAtIndex(0));
        compare(page.panel, null);
        compare(page.reader.page, 6);
        page.parent.width = 880;
        click(page.panelButton);
        verify(page.stage.visible);
        compare(page.stage.width, 560);
    }

    function test_the_panel_leaves_the_pages_their_room_beside_the_navigation() {
        const f = openMarkedShell({}, { "GET /api/reading/issues/winter": detail("winter", { reading: { page: 2, readAt: null } }) });
        const page = f.page;
        f.shell.setContextPanelOpen(false);
        tryCompare(page.reader, "shownText", "Pages 2 and 3 of 7");
        click(page.panelButton);
        verify(page.stage.visible);
        verify(page.stage.width >= 880, page.stage.width + " points");
        compare(page.reader.shownText, "Pages 2 and 3 of 7");
        click(page.panelButton);

        f.shell.parent.width = 1100;
        tryVerify(() => page.width < 880);
        click(page.panelButton);
        compare(page.panel.width, page.width);
        verify(!page.stage.visible);
        // The bars have room for all of their buttons there.
        verify(!page.narrow);
    }

    function test_the_bookmarks_of_an_issue_that_has_none() {
        const f = openMarked({});
        click(f.page.panelButton);
        click(f.page.panel.tabs.itemAt(1));
        const list = f.page.panel.content;
        tryCompare(list.message, "text", "No bookmarks yet. While you read, press the ribbon in the upper bar or the key B, or select words to highlight them.");
        // One from another device comes while the panel is open.
        f.kept.marks = { 4: "Kirsten Walther, back page" };
        f.client.change(["marks"]);
        tryCompare(list.list, "count", 1);
        verify(!list.message.visible);
        compare(rowOf(list.list, 0).noteText.text, "Kirsten Walther, back page");
    }

    function test_bookmarks_that_did_not_come_can_be_asked_for_again() {
        const f = openReader({ "GET /api/reading/issues/winter/marks": { ok: false, status: 500, data: null, error: "" } });
        click(f.page.panelButton);
        click(f.page.panel.tabs.itemAt(1));
        const list = f.page.panel.content;
        tryCompare(list.stateView, "errorMessage", "The bookmarks could not be loaded.");
        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/issues/winter/marks": [testCase.mark(3)] });
        list.stateView.retryButton.activate();
        tryCompare(list.list, "count", 1);
    }

    /** The shell, which has the notices and the dialog of a note, at this route with these bookmarks. */
    function openMarkedShell(marks, over, route) {
        const kept = { marks: marks };
        const f = openShell(["publication"], route || "/reading/issues/winter", Object.assign(markRoutes(kept), over || {}));
        const page = f.shell.routeView.currentScreen;
        if (!route) tryCompare(page, "reading", true);
        page.focusInitial();
        return Object.assign(f, { kept: kept, page: page, note: f.shell.pageNote });
    }

    function lastNotice(shell) { return shell.toasts.count > 0 ? shell.toasts.toastModel.get(shell.toasts.count - 1) : { toastText: "", toastAction: "" }; }

    function test_a_new_bookmark_offers_its_note_beside_its_ribbon() {
        const f = openMarkedShell({}), note = f.note, offer = f.page.noteOffer;
        keyClick(Qt.Key_B);
        tryCompare(offer, "visible", true);
        compare(offer.button.text, "Add a note");
        compare(f.shell.toasts.count, 0);
        // It hangs below the upper bar, beside the ribbon, and stays there when the bars go.
        waitForPolish(testCase.Window.window);
        const ribbon = f.page.mapFromItem(sign(f.page, 1), 0, 0), at = f.page.mapFromItem(offer, 0, 0);
        verify(at.y >= f.page.topBar.height);
        verify(at.x + offer.width <= ribbon.x && at.x + offer.width >= ribbon.x - 16);
        f.page.resting = true;
        verify(offer.visible);
        compare(f.page.mapFromItem(offer, 0, 0).y, at.y);
        // The Tab key finds it behind the button that has set the bookmark.
        f.page.bookmarkButton.forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Tab);
        verify(offer.button.activeFocus);
        click(offer.button);
        verify(!offer.visible);
        tryCompare(note, "opened", true);
        verify(!note.formItem.passageText.visible);
        compare(note.title, "Page 1");
        tryCompare(note.formItem.area, "activeFocus", true);
        type("Bodil Udsen, page one");
        compare(note.formItem.text, "Bodil Udsen, page one");
        keyClick(Qt.Key_Escape);
        tryCompare(note, "visible", false);
        compare(f.kept.marks[1], "", "Escape keeps the note as it was");

        // What was typed is there the next time, for this page alone.
        PageMarks.noteRequested({ issueId: "winter", page: 2, note: "" });
        tryCompare(note, "opened", true);
        compare(note.formItem.text, "");
        note.cancelButton.activate();
        tryCompare(note, "visible", false);
        PageMarks.noteRequested({ issueId: "winter", page: 1, note: "" });
        tryCompare(note, "opened", true);
        tryCompare(note.formItem.area, "activeFocus", true);
        compare(note.formItem.text, "Bodil Udsen, page one");
        keyClick(Qt.Key_A, Qt.ControlModifier);
        type("Bodil Udsen");
        keyClick(Qt.Key_Return);
        type("second line");
        keyClick(Qt.Key_Return, Qt.ControlModifier);
        tryCompare(note, "visible", false);
        compare(f.kept.marks[1], "Bodil Udsen\nsecond line");
        tryVerify(() => f.page.reader.bookmark.note === "Bodil Udsen\nsecond line");
        compare(lastNotice(f.shell).toastText, "The note was saved");

        // The next notice takes the place of the one before, whose button is about something that has changed.
        f.page.focusInitial();
        keyClick(Qt.Key_B);
        tryVerify(() => lastNotice(f.shell).toastText === "The bookmark of page 1 was removed");
        compare(f.shell.toasts.count, 1);
        // The notice leaves the lower bar free.
        const toast = findChild(f.shell, "desktopToast");
        waitForPolish(testCase.Window.window);
        verify(toast.mapToItem(f.page, 0, toast.height).y <= f.page.bottomBar.y);
    }

    function test_the_offer_of_a_note_goes_after_its_time_or_with_its_page() {
        const page = openMarked({}).page, offer = page.noteOffer;
        keyClick(Qt.Key_B);
        tryCompare(offer, "visible", true);
        keyClick(Qt.Key_Right);
        verify(!offer.visible);
        keyClick(Qt.Key_Left);
        verify(!offer.visible);
        keyClick(Qt.Key_Right);
        keyClick(Qt.Key_B);
        tryCompare(offer, "visible", true);
        wait(7000);
        verify(offer.visible);
        tryCompare(offer, "visible", false, 3000);
    }

    Component {
        id: offerComponent
        NoteOffer {
            property int endings: 0
            onEnded: ++endings
        }
    }

    function test_the_offer_for_another_page_has_all_of_its_time() {
        const offer = createTemporaryObject(offerComponent, testCase, { offer: { page: 2, label: "Add a note", rest: 1000 } });
        wait(700);
        offer.offer = { page: 3, label: "Add a note", rest: 1000 };
        wait(700);
        compare(offer.endings, 0);
        // The same offer in a later state does not begin again.
        offer.offer = { page: 3, label: "Add a note", rest: 1000 };
        tryCompare(offer, "endings", 1, 600);
    }

    function test_each_of_two_pages_has_a_button_for_its_bookmark_at_its_corner() {
        const f = openMarked({}, { width: 1200, height: 800 }), page = f.page;
        compare(page.ribbonRow.count, 0);
        keyClick(Qt.Key_Right);
        tryCompare(page.ribbonRow, "count", 2);
        waitForPolish(testCase.Window.window);
        const [left, right] = [page.ribbonRow.itemAt(0), page.ribbonRow.itemAt(1)];
        compare(screenReader.read(right).name, "Bookmark page 3");
        verify(findChild(right, "focusRing").onPaper);
        verify(left.x < 60 && right.x > 1100 && left.y >= page.topBar.height);
        click(right);
        tryVerify(() => f.kept.marks[3] !== undefined);
        compare(f.kept.marks[2], undefined);
        compare(right.label, "Remove the bookmark of page 3");
        tryVerify(() => sign(page, 3) !== null);
        click(right);
        tryVerify(() => f.kept.marks[3] === undefined);
        // At rest the corner belongs to the tap that turns.
        const corner = page.mapFromItem(right, right.width / 2, right.height / 2);
        page.resting = true;
        const touch = touchEvent(page.stage);
        touch.press(0, page.stage, corner.x, corner.y).commit();
        touch.release(0, page.stage, corner.x, corner.y).commit();
        compare(page.reader.shownText, "Pages 4 and 5 of 7");
        verify(page.placedPages.every(placed => !placed.page.bookmarked));
        // A mouse that has not moved since does nothing there either.
        mouseMove(page, corner.x, corner.y);
        page.resting = true;
        mouseClick(page, corner.x, corner.y);
        verify(page.placedPages.every(placed => !placed.page.bookmarked));
        page.wake();
        mouseClick(page, corner.x, corner.y);
        tryVerify(() => page.placedPages[1].page.bookmarked === true);
    }

    function test_the_outline_for_a_new_bookmark_shows_near_its_corner_and_for_the_focus() {
        const f = openMarked({}, { width: 1200, height: 800 }), page = f.page;
        keyClick(Qt.Key_Right);
        tryCompare(page.ribbonRow, "count", 2);
        waitForPolish(testCase.Window.window);
        const [left, right] = [page.ribbonRow.itemAt(0), page.ribbonRow.itemAt(1)];
        verify(!left.sign.visible && !right.sign.visible, "nothing lies over the page");
        const corner = page.corners[1];
        compare([corner.page, corner.y], [3, page.topBar.height]);
        mouseMove(page.stage, corner.x - 90, corner.y + 5);
        verify(right.sign.visible && !left.sign.visible);
        mouseMove(page.stage, corner.x - 110, corner.y + 5);
        verify(!right.sign.visible);
        mouseMove(page.stage, page.corners[0].x + 20, corner.y + 80);
        verify(left.sign.visible && !right.sign.visible);

        // The focus shows it without a mouse, and not the one that a press has left behind.
        mouseMove(page.stage, 600, 400);
        right.forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Shift);
        tryVerify(() => right.sign.visible);
        verify(!left.sign.visible);
        page.focusInitial();
        verify(!right.sign.visible);

        // A finger sets the bookmark of that page and sees no outline.
        page.wake();
        const at = page.mapFromItem(right, right.width / 2, right.height / 2), touch = touchEvent(page);
        touch.press(0, page, at.x, at.y).commit();
        verify(!right.sign.visible);
        touch.release(0, page, at.x, at.y).commit();
        tryVerify(() => f.kept.marks[3] !== undefined);
        compare(f.kept.marks[2], undefined);
        // A ribbon that is set stays without a mouse.
        mouseMove(page.stage, 600, 400);
        tryVerify(() => sign(page, 3) !== null && sign(page, 3).visible);
    }

    function test_a_finger_takes_the_outline_of_the_mouse_away() {
        const page = openMarked({}, { width: 1200, height: 800 }).page;
        keyClick(Qt.Key_Right);
        tryCompare(page.ribbonRow, "count", 2);
        waitForPolish(testCase.Window.window);
        const right = page.ribbonRow.itemAt(1), corner = page.corners[1];
        mouseMove(page.stage, corner.x - 60, corner.y + 20);
        verify(right.sign.visible);
        const touch = touchEvent(page.stage);
        touch.press(0, page.stage, 600, 400).commit();
        verify(!right.sign.visible);
        touch.release(0, page.stage, 600, 400).commit();

        mouseMove(page.stage, corner.x - 50, corner.y + 20);
        verify(right.sign.visible);
        page.loseMouse();
        verify(!right.sign.visible);
    }

    function test_the_ribbon_of_a_bookmark_with_a_note_opens_the_note() {
        // The cover stands alone.
        const f = openMarkedShell({ 1: "Ghita Nørby", 3: "" }), page = f.page, note = f.note;
        compare(page.reader.shownText, "Page 1 of 7, bookmarked");
        tryCompare(page.ribbonRow, "count", 1);
        tryVerify(() => sign(page, 1) !== null && sign(page, 1).noted);
        const ribbon = () => page.ribbonRow.itemAt(0);
        compare(screenReader.read(ribbon()).name, "Edit the note of page 1");
        verify(ribbon().activeFocusOnTab, "the button in the upper bar does something else");
        compare(page.bookmarkButton.text, "Remove the bookmark of page 1");
        click(ribbon());
        tryCompare(note, "opened", true);
        compare(note.formItem.text, "Ghita Nørby");
        compare(f.kept.marks[1], "Ghita Nørby", "the press removes nothing");
        // The button that removes both stands apart from those that close the dialog, and behind them for the Tab key.
        compare(note.asideButton.text, "Remove the bookmark");
        verify(note.asideButton.mapToItem(null, note.asideButton.width, 0).x + 16 <= note.cancelButton.mapToItem(null, 0, 0).x);
        compare(note.asideButton.mapToItem(null, 0, 0).y, note.saveButton.mapToItem(null, 0, 0).y);
        tryCompare(note.formItem.area, "activeFocus", true);
        for (const button of [note.cancelButton, note.saveButton, note.asideButton]) {
            keyClick(Qt.Key_Tab);
            verify(button.activeFocus);
        }
        keyClick(Qt.Key_Escape);
        tryCompare(note, "visible", false);

        // A key that opened it gets the focus back to the ribbon.
        ribbon().forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Return);
        tryCompare(note, "opened", true);
        keyClick(Qt.Key_Escape);
        tryCompare(note, "visible", false);
        verify(ribbon().activeFocus);
        keyClick(Qt.Key_Return);
        tryCompare(note, "opened", true);
        note.formItem.text = "For Ove Sprogøe";
        note.asideButton.forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Return);
        tryCompare(note, "visible", false);
        tryVerify(() => f.kept.marks[1] === undefined);
        compare(page.ribbonRow.count, 0);
        // The ribbon has gone, so the pages have the keys.
        tryVerify(() => page.activeFocus && !page.controls.activeFocus);
        tryVerify(() => lastNotice(f.shell).toastText === "The bookmark of page 1 was removed");
        f.shell.toasts.act(f.shell.toasts.count - 1);
        tryVerify(() => f.kept.marks[1] === "Ghita Nørby");
        // What was typed went with the bookmark.
        tryCompare(page.ribbonRow, "count", 1);
        click(ribbon());
        tryCompare(note, "opened", true);
        compare(note.formItem.text, "Ghita Nørby");
        note.cancelButton.activate();
        tryCompare(note, "visible", false);

        // Of a pair each page has its own button, and one without a note removes the bookmark.
        f.shell.setContextPanelOpen(false);
        tryCompare(page.reader, "twoPages", true);
        keyClick(Qt.Key_Right);
        compare(page.reader.shownText, "Pages 2 and 3 of 7, page 3 bookmarked");
        tryCompare(page.ribbonRow, "count", 2);
        tryVerify(() => sign(page, 3) !== null && !sign(page, 3).noted);
        click(page.ribbonRow.itemAt(1));
        tryVerify(() => f.kept.marks[3] === undefined);
        verify(!note.visible);
        // That of a highlight has no such button.
        PageMarks.noteRequested({ kind: "highlight", issueId: "winter", page: 1, markId: "h1", note: "", text: "Viby" });
        tryCompare(note, "opened", true);
        verify(!note.asideButton.visible);
        note.cancelButton.activate();
        tryCompare(note, "visible", false);
    }

    function test_the_buttons_of_a_note_have_two_rows_where_the_letters_are_large() {
        const note = openMarkedShell({ 1: "Ghita Nørby" }).note;
        DesktopTheme.textScale = 2;
        PageMarks.noteRequested({ kind: "bookmark", issueId: "winter", page: 1, note: "Ghita Nørby" });
        tryCompare(note, "opened", true);
        waitForPolish(testCase.Window.window);
        const top = button => button.mapToItem(note.contentItem, 0, 0).y;
        verify(top(note.asideButton) >= top(note.saveButton) + note.saveButton.height);
        note.cancelButton.activate();
        tryCompare(note, "visible", false);
        DesktopTheme.textScale = 1;
    }

    function test_a_page_alone_without_a_note_has_no_button_at_its_corner() {
        const page = openMarked({ 1: "" }, { width: 700, height: 800 }).page;
        tryVerify(() => sign(page, 1) !== null);
        verify(!sign(page, 1).noted);
        compare(page.ribbonRow.count, 0);
        page.act("setView", { layout: "scroll" });
        compare(page.ribbonRow.count, 0);
    }

    function test_words_that_are_not_saved_say_so_and_can_be_discarded() {
        const f = openMarkedShell({ 1: "Dirch Passer" }), note = f.note;
        const open = () => {
            PageMarks.noteRequested(f.page.placedPages[0].page.noted);
            tryCompare(note, "opened", true);
        };
        open();
        verify(!note.formItem.draftRow.visible);
        note.formItem.text = "Dirch Passer, page one";
        keyClick(Qt.Key_Escape);
        tryCompare(note, "visible", false);
        open();
        compare(note.formItem.text, "Dirch Passer, page one");
        verify(note.formItem.draftRow.visible);
        compare(screenReader.read(note.formItem.area).description, "These words are not saved yet.");
        click(note.formItem.discardButton);
        compare(note.formItem.text, "Dirch Passer");
        verify(!note.formItem.draftRow.visible);
        tryCompare(note.formItem.area, "activeFocus", true);
        keyClick(Qt.Key_Escape);
        tryCompare(note, "visible", false);
        open();
        compare(note.formItem.text, "Dirch Passer");
        verify(!note.formItem.draftRow.visible);
        note.cancelButton.activate();
        tryCompare(note, "visible", false);

        // What was typed after the offer of a new bookmark is there from the list, too.
        PageMarks.noteRequested({ kind: "bookmark", issueId: "winter", page: 4, note: "" });
        tryCompare(note, "opened", true);
        note.formItem.text = "Judy Gringer";
        keyClick(Qt.Key_Escape);
        tryCompare(note, "visible", false);
        PageMarks.noteRequested({ kind: "bookmark", issueId: "winter", key: "winter/bookmark-4", markId: "m4", page: 4, note: "" });
        tryCompare(note, "opened", true);
        compare(note.formItem.text, "Judy Gringer");
        note.cancelButton.activate();
        tryCompare(note, "visible", false);
    }

    function test_a_bookmark_without_a_note_shows_its_page_in_the_list() {
        const marks = {};
        for (let page = 10; page <= 90; page += 2) marks[page] = page === 12 ? "A recipe" : "";
        const kept = { marks: marks };
        const f = openLong(100, {}, null, Object.assign({ "GET /api/reading/issues/winter/marks": () => Object.keys(kept.marks).map(page => testCase.mark(Number(page), kept.marks[page])) }));
        const page = f.page;
        page.openPanel("bookmarks");
        const list = page.panel.content;
        tryCompare(list.list, "count", 41);
        const first = rowOf(list.list, 0), second = rowOf(list.list, 1);
        compare(first.picture, first.smallPage);
        compare(first.smallPage.width, 32);
        verify(first.height >= first.smallPage.height + 16);
        compare(second.picture, null);
        tryVerify(() => first.smallPage.picture.status === Image.Ready);
        // Only those in sight and near it are asked for, and no page with a note.
        wait(300);
        const shown = Math.ceil(list.list.height / first.height);
        const asked = smallPages(f.server).filter(number => number >= 10);
        verify(asked.includes(10) && !asked.includes(12) && !asked.includes(90), asked.join());
        verify(asked.length <= shown + 6, asked.length + " pictures for " + shown + " rows");
        list.list.positionViewAtEnd();
        tryVerify(() => smallPages(f.server).includes(90));
        // Chosen, it opens its page.
        list.list.positionViewAtBeginning();
        click(rowOf(list.list, 0));
        compare(page.reader.page, 10);
    }

    function test_all_marks_are_copied_as_one_text() {
        const f = openMarkedShell({ 2: "", 4: "A recipe" }), page = f.page;
        page.openPanel("bookmarks");
        tryCompare(page.panel.content.list, "count", 2);
        compare(page.panel.content.copyButton.text, "Copy all");
        click(page.panel.content.copyButton);
        compare(clipboard(), "Harbour Weekly, 31 December 2026\n\nPage 2, bookmark\n\nPage 4, bookmark\nNote: A recipe");
        compare(lastNotice(f.shell).toastText, "Copied");
    }

    function test_a_place_that_was_not_saved_is_told_at_the_edge_of_the_bar() {
        const page = openMarked({}).page, problem = page.placeProblem;
        verify(!problem.visible);
        page.reader = Object.assign({}, page.reader, { placeProblem: "Your place could not be saved yet." });
        verify(problem.visible);
        compare(problem.text, "Your place could not be saved yet.");
        compare(problem.x, 0);
        verify(Math.abs(problem.y + problem.height - page.bottomBar.y) <= 1);
    }

    function test_a_note_that_was_not_saved_stays_with_its_mark_and_never_hides_a_newer_one() {
        const note = openMarkedShell({ 1: "short" }).note;
        const open = (issueId, text) => {
            PageMarks.noteRequested({ kind: "bookmark", issueId: issueId, page: 1, note: text });
            tryCompare(note, "opened", true);
            return note.formItem.text;
        };
        const leave = typed => {
            note.formItem.text = typed;
            note.cancelButton.activate();
            tryCompare(note, "visible", false);
        };
        open("winter", "short");
        leave("longer");
        compare(open("winter", "from the telephone"), "from the telephone");
        leave("longer");
        // The same page with the same note of another issue.
        compare(open("spring", "from the telephone"), "from the telephone");
        leave("another one");
        compare(open("winter", "from the telephone"), "longer");
        note.cancelButton.activate();
        tryCompare(note, "visible", false);
    }

    function test_a_note_that_is_refused_stays_in_its_dialog() {
        const f = openMarkedShell({ 1: "short" }), note = f.note;
        PageMarks.noteRequested({ issueId: "winter", page: 1, note: "short" });
        tryCompare(note, "opened", true);
        note.formItem.text = "x".repeat(2001);
        note.saveButton.activate();
        tryCompare(note, "refusal", "A note has at most 2,000 characters.");
        verify(note.opened);
        compare(note.formItem.text.length, 2001);
        compare(f.kept.marks[1], "short");
        note.cancelButton.activate();
        tryCompare(note, "visible", false);
    }

    function test_the_menu_of_a_bookmark_edits_and_removes_it() {
        const f = openMarkedShell({ 1: "Dirch Passer", 4: "" }), note = f.note;
        click(f.page.panelButton);
        click(f.page.panel.tabs.itemAt(1));
        const list = f.page.panel.content;
        tryCompare(list.list, "count", 2);
        const first = rowOf(list.list, 0);
        verify(first.selected && !rowOf(list.list, 1).selected, "the shown page");
        compare(screenReader.read(first.menuButton).name, "Options for Page 1");
        click(first.menuButton);
        tryCompare(list.menu, "opened", true);
        compare(list.menu.model.map(entry => entry.label), ["Open the page", "Edit the note", "Remove the bookmark"]);
        list.menu.triggerIndex(1);
        tryCompare(note, "opened", true);
        compare(note.formItem.text, "Dirch Passer");
        note.formItem.text = "";
        note.saveButton.activate();
        tryCompare(note, "visible", false);
        compare(f.kept.marks[1], "");

        // One with a note can be brought back, also after the issue has closed.
        f.kept.marks = { 1: "", 4: "Judy Gringer" };
        f.client.change(["marks"]);
        tryVerify(() => list.list.itemAtIndex(1).noteText.text === "Judy Gringer");
        list.list.itemAtIndex(1).forceActiveFocus();
        keyClick(Qt.Key_F10, Qt.ShiftModifier);
        tryCompare(list.menu, "opened", true);
        list.menu.triggerIndex(2);
        tryCompare(list.list, "count", 1);
        tryVerify(() => lastNotice(f.shell).toastText === "The bookmark of page 4 was removed");
        compare(lastNotice(f.shell).toastAction, "Undo");
        f.shell.navigate("/reading");
        tryVerify(() => f.shell.routeView.currentMatch.path === "/reading");
        f.shell.toasts.act(f.shell.toasts.count - 1);
        tryVerify(() => f.kept.marks[4] === "Judy Gringer");
    }

    function test_the_reader_has_its_letters_before_the_shell_wherever_the_focus_is() {
        const f = openMarkedShell({}), page = f.page, router = f.shell.router;
        f.shell.setContextPanelOpen(true);
        for (const place of [f.shell.sidebar.collapseButton, f.shell.contextPanel.closeButton]) {
            place.forceActiveFocus();
            verify(place.activeFocus);
            const before = page.reader.bookmark.set;
            keyClick(Qt.Key_B);
            tryVerify(() => page.reader.bookmark.set !== before);
            keyClick(Qt.Key_Backspace);
            compare(router.path, "/reading/issues/winter");
            keyClick(Qt.Key_O);
            verify(page.panel !== null);
            keyClick(Qt.Key_O);
            compare(page.panel, null);
        }
        // The arrows belong to the details while these have the focus.
        const at = page.reader.page;
        f.shell.contextPanel.closeButton.forceActiveFocus();
        keyClick(Qt.Key_Right);
        compare(page.reader.page, at);
        f.shell.sidebar.searchInput.focusInput();
        keyClick(Qt.Key_B);
        compare(page.reader.bookmark.set, false);
    }

    function test_the_help_names_the_keys_of_an_open_issue_or_book() {
        const f = openShell(["music", "publication"]);
        tryCompare(f.shell.sidebar.mediaRepeater, "count", 4);
        f.shell.toggleShortcutsHelp();
        tryVerify(() => f.shell.shortcutsOverlay !== null);
        const group = f.shell.shortcutsOverlay.groups.find(entry => entry.title === "An open issue or book");
        compare(group.entries.map(entry => entry.keys[0]), ["B", "O", "+", "Ctrl+F", "F3", "Backspace", "Enter", "Shift+Arrow keys", "Ctrl+Enter", "Ctrl+C", "F"]);
        f.shell.toggleShortcutsHelp();
    }

    Component {
        id: shortcutsComponent
        DesktopShortcuts {}
    }

    function test_the_help_over_a_comic_has_no_keys_for_words() {
        const shortcuts = createTemporaryObject(shortcutsComponent, testCase, { shell: openShell(["publication"]).shell });
        const keys = offersSearch => [].concat(...shortcuts.groupsOver({ offersSearch: offersSearch })[0].entries.map(entry => entry.keys));
        for (const key of ["Ctrl+F", "F3", "Enter", "Ctrl+C"]) {
            verify(keys(true).includes(key), key);
            verify(!keys(false).includes(key), key);
        }
        verify(keys(false).includes("B"));
    }

    function test_the_help_over_an_open_issue_begins_with_its_keys_and_leaves_out_what_they_replace() {
        const f = openShell(["music", "publication"], "/reading/issues/winter"), page = f.shell.routeView.currentScreen;
        tryCompare(page, "reading", true);
        page.focusInitial();
        keyClick(Qt.Key_Question, Qt.ShiftModifier);
        if (!f.shell.shortcutsOpen) f.shell.toggleShortcutsHelp();
        tryVerify(() => f.shell.shortcutsOverlay !== null);
        const groups = f.shell.shortcutsOverlay.groups;
        compare(groups.map(group => group.title), ["Reading", "Transport", "Volume", "Navigation", "Search", "Media type", "Queue and panel", "General"]);
        compare(groups[0].entries.map(entry => entry.keys.join(" ")).slice(0, 7), ["Left Right", "Up Down", "Space", "Page Up Page Down", "Home End", "Esc", "B"]);
        const keys = [].concat(...groups.slice(1).map(group => [].concat(...group.entries.map(entry => entry.keys))));
        for (const key of ["Space", "Backspace", "Esc", "F", "/", "1", "Up", "Home", "Shift+Right"]) verify(!keys.includes(key), key);
        for (const key of ["Alt+Left", "Ctrl+Right", "M", "Ctrl+Shift+L", "Ctrl+K"]) verify(keys.includes(key), key);
        // The plus key is a cap of its own.
        const caps = [];
        const visit = item => {
            if (item.combination === "+") caps.push(...Array.from(item.children).filter(cap => cap.width > 0));
            Array.from(item.children).forEach(visit);
        };
        visit(f.shell.shortcutsOverlay);
        compare(caps.length, 1);
        // What runs is still found in the whole list.
        verify(f.shell.shortcutsOverlay.groups[1].entries.every(entry => typeof entry.run === "function"));
        keyClick(Qt.Key_Escape);
        tryCompare(f.shell, "shortcutsOpen", false);
        // The pages have the keys again.
        const before = page.reader.page;
        keyClick(Qt.Key_Right);
        tryVerify(() => page.reader.page !== before);
        f.shell.navigate("/reading");
        tryVerify(() => f.shell.routeView.currentMatch.name === "reading.home");
        f.shell.toggleShortcutsHelp();
        compare(f.shell.shortcutsOverlay.groups[0].title, "Transport");
        f.shell.toggleShortcutsHelp();
    }

    function test_the_panel_view_ends_with_the_help_of_the_keys() {
        const f = openMarkedShell({}), page = f.page, view = page.viewPanel;
        openView(page);
        verify(view.helpButton.visible && !view.downloadButton.visible && !view.fullButton.visible);
        compare(view.helpButton.text, "Help");
        mouseClick(view.helpButton);
        tryCompare(f.shell, "shortcutsOpen", true);
        tryCompare(view.panel, "visible", false);
        compare(f.shell.shortcutsOverlay.groups[0].title, "Reading");
        tryVerify(() => f.shell.shortcutsOverlay.activeFocus);
        keyClick(Qt.Key_Escape);
        tryCompare(f.shell, "shortcutsOpen", false);
        verify(page.activeFocus && !page.controls.activeFocus, "a pointer leaves the keys to the pages");

        // Opened by keys alone, the focus goes back to the button View.
        view.button.forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Return);
        tryCompare(view.panel, "opened", true);
        view.helpButton.forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Return);
        tryCompare(f.shell, "shortcutsOpen", true);
        tryVerify(() => f.shell.shortcutsOverlay.activeFocus);
        keyClick(Qt.Key_Escape);
        tryCompare(f.shell, "shortcutsOpen", false);
        verify(view.button.activeFocus);
        // Closed otherwise, the panel opens no help.
        keyClick(Qt.Key_Return);
        tryCompare(view.panel, "opened", true);
        keyClick(Qt.Key_Escape);
        tryCompare(view.panel, "visible", false);
        wait(50);
        verify(!f.shell.shortcutsOpen);
    }

    /** Where the buttons of a group stand: how many in each row, and whether all columns are as wide. */
    function rowsOf(buttons) {
        const rows = {};
        for (let index = 0; index < buttons.count; ++index) {
            const button = buttons.itemAt(index);
            rows[button.y] = (rows[button.y] || []).concat([button.width]);
        }
        return Object.keys(rows).map(Number).sort((one, other) => one - other).map(y => rows[y]);
    }

    function test_the_choices_of_the_view_stand_in_even_columns() {
        const page = openMarked({}, { width: 1200, height: 800 }, { "GET /api/reading/issues/winter": detail("winter", { hasText: true }) }).page, view = page.viewPanel;
        openView(page);
        compare(rowsOf(view.layoutOptions.buttons), [[160, 160], [160, 160]]);
        compare(rowsOf(view.fitOptions.buttons), [[160, 160]]);
        // The samples of the papers stand below each other.
        compare(rowsOf(view.paperOptions.buttons).map(row => row.length), [2, 2]);
        const swatchAt = index => view.paperOptions.buttons.itemAt(index).label.mapToItem(view.paperOptions, 0, 0).x;
        compare(swatchAt(0), swatchAt(2));
        for (let index = 0; index < 4; ++index) {
            const button = view.paperOptions.buttons.itemAt(index);
            verify(button.label.width >= button.label.implicitWidth, button.text);
        }
        // Three stand in one row, where the longest words take a little from the others.
        mouseClick(view.textSwitch);
        tryCompare(view.textSizeSteps, "visible", true);
        waitForPolish(testCase.Window.window);
        const steps = rowsOf(view.textSizeSteps.buttons);
        compare(steps.length, 1);
        compare(steps[0].length, 3);
        for (let index = 0; index < 3; ++index) {
            const button = view.textSizeSteps.buttons.itemAt(index);
            verify(button.label.width >= button.label.implicitWidth, button.text);
        }
        verify(steps[0][0] + steps[0][1] + steps[0][2] + 16 <= view.textSizeSteps.width);
        closeView(page);
    }

    function test_an_open_issue_marks_all_titles_and_names_the_window() {
        const f = openShell(["music", "publication"], "/reading/issues/winter");
        const page = f.shell.routeView.currentScreen;
        tryCompare(page, "reading", true);
        compare(f.shell.sidebar.activeNavRoute, "/reading/publications");
        compare(f.shell.openItem, page.reader.issue.fullName);
        verify(f.shell.openItem.length > 0);
        f.shell.navigate("/reading");
        tryCompare(f.shell, "openItem", "");
        compare(f.shell.sidebar.activeNavRoute, "/reading");
    }

    function test_the_pages_show_the_focus_after_the_tab_key_alone() {
        const f = openMarkedShell({}), page = f.page;
        keyClick(Qt.Key_Right);
        verify(page.activeFocus && !page.pagesRing.visible, "none when the issue opens, nor for a key that turns");
        for (let stop = 0; stop < 30 && !page.pagesStop.activeFocus; ++stop) keyClick(Qt.Key_Tab);
        verify(page.pagesStop.activeFocus);
        verify(page.pagesRing.visible);
        compare(screenReader.read(page.pagesStop).name, "Pages");
        // What lies on a page has a ring that shows on white and on black paper, and what stands in a bar has the plain one.
        verify(page.nextButton.button.onPaper && page.noteOffer.button.onPaper && !page.backButton.onPaper);
        compare(page.returnButton.button.onPaper, !page.returnButton.inBar);
        // It stays when the bars rest.
        page.resting = true;
        verify(page.pagesRing.visible);
        keyClick(Qt.Key_B);
        verify(page.pagesRing.visible, "a bookmark is no reading");
        // The keys of the pages work from there, and the first of them that reads takes it away.
        const before = page.reader.page;
        keyClick(Qt.Key_Right);
        verify(page.reader.page !== before);
        verify(page.pagesStop.activeFocus && !page.pagesRing.visible);
        // Who comes again sees it again, until a press.
        keyClick(Qt.Key_Tab);
        keyClick(Qt.Key_Tab, Qt.ShiftModifier);
        verify(page.pagesStop.activeFocus && page.pagesRing.visible);
        mouseClick(page.stage, page.stage.width / 2, page.stage.height / 2);
        verify(!page.pagesRing.visible);
    }

    function test_the_focus_goes_back_to_the_button_whose_panel_a_key_has_opened() {
        const page = openMarkedShell({}).page;
        for (const button of [page.searchButton, page.panelButton]) {
            button.forceActiveFocus(Qt.TabFocusReason);
            keyClick(Qt.Key_Return);
            verify(page.panel !== null && !button.activeFocus);
            keyClick(Qt.Key_Escape);
            compare(page.panel, null);
            verify(button.activeFocus, button.objectName);
        }
        // From the pages it goes back to the pages, where the arrows turn and Space reads on.
        page.focusInitial();
        keyClick(Qt.Key_O);
        verify(page.panel !== null);
        keyClick(Qt.Key_Escape);
        verify(page.activeFocus && !page.panelButton.activeFocus);
    }

    function test_the_focus_goes_back_to_what_has_opened_an_issue() {
        const f = openShell(["publication"], "/reading/publications/harbour", {
            "GET /api/reading/publications/harbour": { publicId: "harbour", title: "Harbour Weekly", issueCount: 2, unreadCount: 2, startedCount: 1, latestIssue: null },
            "GET /api/reading/publications/harbour/issues": paged([issue("spring"), issue("winter")]),
            "GET /api/user/continue-reading": paged([issue("winter", { reading: { page: 3, readAt: null, updatedAt: "2027-01-01T12:00:00+00:00" } })])
        });
        const shell = f.shell, title = () => shell.routeView.currentScreen;
        const openers = { card: page => page.years.itemAt(0)?.cards.itemAt(1), button: page => page.continueButton };
        for (const name of Object.keys(openers)) {
            const opener = openers[name];
            tryVerify(() => shell.routeView.currentMatch.name === "reading.publication" && !!opener(title()) && opener(title()).visible, 5000, name);
            opener(title()).forceActiveFocus(Qt.TabFocusReason);
            keyClick(Qt.Key_Return);
            tryVerify(() => shell.routeView.currentMatch.name === "reading.issue", 5000, name);
            tryCompare(title(), "reading", true);
            keyClick(Qt.Key_Escape);
            tryVerify(() => shell.routeView.currentMatch.name === "reading.publication", 5000, name);
            tryVerify(() => !!opener(title()) && opener(title()).activeFocus, 5000, name);
            // The page gives the focus back once more with its second frame.
            wait(100);
        }
    }

    function test_the_focus_goes_back_into_the_row_of_what_was_begun() {
        const begun = ["spring", "summer", "autumn", "winter"].map(id => issue(id, { reading: { page: 3, readAt: null, updatedAt: "2027-01-01T12:00:00+00:00" } }));
        const f = openShell(["publication"], "/reading", { "GET /api/user/continue-reading": paged(begun) }), shell = f.shell;
        // Too narrow for all of them, so the last card is made once the row shows it.
        shell.parent.width = 800;
        const row = () => findChild(shell.routeView.currentScreen, "unfinishedCards");
        tryVerify(() => row() !== null && row().list.count === 4);
        const card = () => row().cardOf("continue:winter");
        tryVerify(() => card() !== null);
        card().forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Return);
        tryVerify(() => shell.routeView.currentMatch.name === "reading.issue");
        tryCompare(shell.routeView.currentScreen, "reading", true);
        keyClick(Qt.Key_Escape);
        tryVerify(() => row() !== null && row().list.count === 4);
        tryVerify(() => shell.Window.window.activeFocusItem?.positionKey === "continue:winter");
    }

    function test_a_cancelled_note_gives_the_focus_back_to_its_button() {
        const f = openWordsShell(), page = f.page, note = f.note;
        mousePress(page.stage, wordPoint(page, 0).x, wordPoint(page, 0).y);
        mouseMove(page.stage, wordPoint(page, 1).x, wordPoint(page, 1).y);
        mouseRelease(page.stage, wordPoint(page, 1).x, wordPoint(page, 1).y);
        tryCompare(page.highlightBar, "visible", true);
        const button = page.highlightBar.noteButton;
        keyClick(Qt.Key_Shift);
        button.forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Return);
        tryCompare(note, "opened", true);
        keyClick(Qt.Key_Escape);
        tryCompare(note, "visible", false);
        verify(page.highlightBar.visible && button.activeFocus);
    }

    // ---- Words and highlights ----

    PointerShape { id: pointer }
    Component { id: pasteComponent; TextEdit {} }

    /** What the clipboard has. */
    function clipboard() {
        const target = createTemporaryObject(pasteComponent, testCase);
        target.paste();
        return target.text;
    }

    /** Two lines of three words on each page, the second line in a paragraph of its own. `found` are the finds by the index of their words. */
    function wordsOf(page, found) {
        const words = ["Marguerite", "Viby", "sang", "in", "the", "harbour"].map((text, index) => {
            const left = 1000 + 2500 * (index % 3), top = index < 3 ? 3000 : 3600;
            return { text: text, box: [left, top, left + 2000, top + 300], line: Math.floor(index / 3), block: Math.floor(index / 3), continues: false, match: null };
        });
        (found || []).forEach((find, at) => { for (const index of find) words[index].match = at + 1; });
        return { page: page, matches: (found || []).length, words: words };
    }

    /** The bookmarks and highlights on a server that keeps what is sent to it, in `kept.all`. */
    function highlightRoutes(kept) {
        const routes = { "GET /api/reading/issues/winter/marks": () => kept.all };
        for (let page = 1; page <= 7; ++page) {
            const at = page;
            // White, with a black and a grey word in the first line.
            routes["GET /api/reading/issues/winter/pages/" + at] = { ok: true, status: 200, file: Qt.resolvedUrl("page.png") };
            routes["GET /api/reading/issues/winter/pages/" + at + "/words"] = query => testCase.wordsOf(at, query.q ? kept.found : []);
        }
        routes["POST /api/reading/issues/winter/highlights"] = (query, body) => {
            const made = testCase.highlight("new" + (++kept.made), body.page, body.color, body.text, body.note || null, body.lines);
            kept.all = kept.all.concat([made]);
            return { ok: true, status: 201, data: { data: made }, error: "" };
        };
        for (const id of ["h1", "h2", "new1", "new2", "new3"]) {
            const path = " /api/reading/marks/" + id;
            routes["PUT" + path] = (query, body) => {
                const changed = Object.assign({}, kept.all.find(mark => mark.publicId === id), body);
                kept.all = kept.all.map(mark => mark.publicId === id ? changed : mark);
                return changed;
            };
            routes["DELETE" + path] = () => {
                kept.all = kept.all.filter(mark => mark.publicId !== id);
                return { ok: true, status: 204, data: null, error: "" };
            };
        }
        return routes;
    }

    function highlight(id, page, color, text, note, lines) {
        return { publicId: id, kind: "highlight", page: page, note: note || null, text: text, color: color, lines: lines || [[1000, 3000, 5500, 3300]],
            createdAt: "2026-12-31T00:00:00Z", updatedAt: "2026-12-31T00:00:00Z" };
    }

    /** The reader over pages with words, and these marks. */
    function openWords(marks, size, route, over) {
        const kept = { all: marks || [], found: [[5]], made: 0 };
        const place = create(hostComponent, size || { width: 700, height: 800 });
        const f = connect(readerRoutes(Object.assign({ "GET /api/reading/issues/winter": detail("winter", { hasText: true }) }, highlightRoutes(kept), over || {})));
        const router = at("/reading/publications/harbour");
        router.navigate("/reading/issues/winter" + (route || ""));
        const page = createTemporaryObject(readerComponent, place, { client: f.client, router: router, params: { publicId: "winter" } });
        tryCompare(page, "reading", true);
        page.focusInitial();
        awaitWords(page);
        return Object.assign(f, { kept: kept, router: router, page: page });
    }

    /** The shell with an issue whose pages have words, and no marks. */
    function openWordsShell() {
        const kept = { all: [], found: [], made: 0 };
        const f = openShell(["publication"], "/reading/issues/winter", Object.assign({ "GET /api/reading/issues/winter": detail("winter", { hasText: true }) }, highlightRoutes(kept)));
        const page = f.shell.routeView.currentScreen;
        tryCompare(page, "reading", true);
        page.focusInitial();
        awaitWords(page);
        return Object.assign(f, { kept: kept, page: page, note: f.shell.pageNote });
    }

    /** Waits until the client core knows where the words of the shown page are. */
    function awaitWords(page) {
        tryVerify(() => wordPoint(page, 0) !== null && ["word", "highlight"].includes(page.ask("pointAt", wordPoint(page, 0)).over));
        waitForPolish(testCase.Window.window);
    }

    /** The picture of the page that the reader stands at. */
    function shownPicture(page) {
        const shown = (page.reader.sheets || []).find(sheet => sheet.side === 0);
        return shown ? findChild(sheet(page, shown.key), "readerPage-" + page.reader.page) : null;
    }

    /** The middle of a word on the stage. */
    function wordPoint(page, index) {
        const picture = shownPicture(page);
        if (picture === null) return null;
        const box = wordsOf(1).words[index].box;
        const point = page.stage.mapFromItem(picture, (box[0] + box[2]) / 20000 * picture.width, (box[1] + box[3]) / 20000 * picture.height);
        return { x: point.x, y: point.y };
    }

    function dragOver(page, from, to) {
        const start = wordPoint(page, from), end = wordPoint(page, to);
        mouseMove(page.stage, start.x, start.y);
        mousePress(page.stage, start.x, start.y);
        mouseMove(page.stage, (start.x + end.x) / 2, (start.y + end.y) / 2);
        mouseMove(page.stage, end.x, end.y);
    }

    /** Drags over the words, and ends beside the middle of the last one, so that a single word is a drag too. */
    function selectWords(page, from, to) {
        dragOver(page, from, to);
        const end = wordPoint(page, to);
        mouseMove(page.stage, end.x + 20, end.y);
        mouseRelease(page.stage, end.x + 20, end.y);
        tryCompare(page.highlightBar, "visible", true);
        waitForPolish(testCase.Window.window);
    }

    function colourButton(page, color) { return findChild(page.highlightBar, "highlight-" + color); }

    function near(one, other) { return Math.abs(one - other) < 1; }

    function test_a_double_click_fits_the_column_and_the_next_one_leads_back() {
        const page = openWords().page;
        const at = wordPoint(page, 1);
        mouseDoubleClickSequence(page.stage, at.x, at.y);
        // The words reach from a tenth to eight tenths of the page.
        const width = page.reader.sheets.find(sheet => sheet.side === 0).width;
        verify(Math.abs(width * 0.7 - 700 * 0.92) < 1, width);
        wait(400);
        mouseDoubleClickSequence(page.stage, 350, 400);
        compare(page.reader.zoom, 1);
    }

    function test_the_words_of_a_page_are_read_as_text_in_its_place() {
        const f = openWords([], { width: 700, height: 400 }), page = f.page, text = page.pageText;
        verify(!text.visible);
        openView(page);
        mouseClick(page.viewPanel.textSwitch, 20, 10);
        closeView(page);
        tryCompare(text, "visible", true);
        tryVerify(() => text.pages.count === 1 && text.pages.itemAt(0).paragraphs.count === 1);
        // The sentence goes on in the next paragraph of the page.
        compare(text.pages.itemAt(0).paragraphs.itemAt(0).read.words.text, "Marguerite Viby sang in the harbour");
        verify(!page.rightButton.visible);
        compare(Qt.colorEqual(text.color, "white"), true);
        // Each page begins at its top, and the keys move the text before they turn.
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 2);
        tryCompare(text.flickable, "contentY", 0);
        for (let press = 0; press < 20 && page.reader.page === 2; ++press) {
            keyClick(Qt.Key_Space);
            wait(150);
        }
        compare(page.reader.page, 3);
        tryVerify(() => text.nextButton.visible);
        click(text.nextButton);
        compare(page.reader.page, 4);
        verify(!page.resting, "a press on a button is none on the text");
        text.previousButton.activate();
        compare(page.reader.page, 3);
        // A press on the text brings the controls or sends them away.
        page.resting = false;
        mouseClick(text, 350, 200);
        verify(page.resting);
        openView(page);
        mouseClick(page.viewPanel.textSwitch, 20, 10);
        closeView(page);
        verify(!text.visible);
        compare(page.reader.page, 3);
    }

    /** The words of a page whose lines are so high, with one line for each paragraph. Those between underscores are a find. */
    function textOf(page, paragraphs) {
        const words = [];
        let top = 1500, matches = 0;
        paragraphs.forEach((paragraph, block) => {
            paragraph.text.split(" ").forEach((text, index) => {
                const found = text.startsWith("_");
                if (found) ++matches;
                words.push({ text: text.replace(/_/g, ""), box: [1000 + index * 90, top, 1080 + index * 90, top + paragraph.height], line: block, block: block, continues: false, match: found ? matches : null });
            });
            top += 2 * paragraph.height;
        });
        return { page: page, matches: matches, words: words };
    }

    function test_the_text_of_a_page_has_headlines_and_outlines_its_finds() {
        const long = "The harbour library was closed for a long winter of repairs and now every shelf stands at its place again while _Ghita_ reads the first page aloud";
        const words = query => testCase.textOf(3, [{ text: "A winter of repairs", height: 300 }].concat(Array.from({ length: 12 }, (_, index) => ({ text: index === 9 && query.q ? long : long.replace(/_/g, ""), height: 90 }))));
        const f = openWords([], { width: 700, height: 500 }, "", {
            "GET /api/reading/issues/winter/search": { total: 1, pages: [{ page: 3, line: [{ text: "Ghita", match: true }] }] },
            "GET /api/reading/issues/winter/pages/3/words": words
        }), page = f.page, text = page.pageText;
        page.act("readAsText", { on: true });
        tryCompare(text, "visible", true);
        page.find("Ghita");
        tryVerify(() => !!page.reader.findStrip);
        compare(text.chosen, 0);
        page.act("stepFind", { step: 1 });
        tryCompare(page.reader, "page", 3);
        tryVerify(() => text.pages.count === 1 && text.pages.itemAt(0).paragraphs.count === 13);
        const readOf = index => text.pages.itemAt(0).paragraphs.itemAt(index).read;
        const headline = readOf(0), ordinary = readOf(1);
        compare(headline.words.text, "A winter of repairs");
        verify(headline.headline && !ordinary.headline);
        compare([ordinary.words.font.pixelSize, headline.words.font.pixelSize], [18, 23]);
        compare(headline.words.font.weight, DesktopTheme.font.weightSemiBold);
        compare(screenReader.read(headline.words).role, screenReader.read(text.pages.itemAt(0).children[0]).role, "a heading");
        verify(text.pages.itemAt(0).paragraphs.itemAt(3).topPadding === 0);

        // The outline lies on the found word, in its line, and the step has brought it to the middle.
        const found = readOf(10);
        tryCompare(found.finds, "count", 1);
        compare(ordinary.finds.count, 0);
        const find = found.finds.itemAt(0);
        wait(300);
        compare([text.chosen, Math.round(find.mapToItem(text, 0, find.height / 2).y)], [3, Math.round(text.height / 2)], text.flickable.contentY + " of " + text.flickable.contentHeight);
        const metrics = createTemporaryObject(metricsComponent, testCase, { font: found.words.font, text: "Ghita" });
        verify(Math.abs(find.width - 2 * find.line - metrics.advanceWidth) <= 2, find.width + " around " + metrics.advanceWidth);
        verify(find.y >= -3 && (find.y + find.line) % found.words.lineHeight < 1, "it stands at a line");
        verify(find.y + find.height <= found.words.height + 3);
        // In other letters it is in another place.
        const before = [find.x, find.y];
        page.chooseTextSize(150);
        tryVerify(() => readOf(10).finds.count === 1 && (readOf(10).finds.itemAt(0).x !== before[0] || readOf(10).finds.itemAt(0).y !== before[1]));
        page.chooseTextSize(100);
    }

    Component { id: metricsComponent; TextMetrics {} }
    Component { id: paragraphComponent; ReadParagraph { size: 18 } }

    function test_a_find_over_two_lines_has_an_outline_in_each() {
        const words = "The harbour library opens its reading room again after a winter of repairs";
        const paragraph = create(paragraphComponent, { width: 260, paragraph: { headline: false, pieces: [{ text: "", match: false }, { text: words, match: true }] } });
        verify(paragraph.words.lineCount >= 3);
        tryVerify(() => paragraph.finds.count === paragraph.words.lineCount);
        for (let index = 0; index < paragraph.finds.count; ++index) {
            const line = paragraph.finds.itemAt(index);
            compare(Math.round(line.y + line.line), Math.round(index * paragraph.words.lineHeight));
            verify(line.x >= -3 && line.x + line.width <= 260 + 3 && line.width > 40);
        }
        // Each is as wide as the letters of its line.
        const widest = Math.max(...Array.from({ length: paragraph.finds.count }, (_, index) => paragraph.finds.itemAt(index).width - 4));
        verify(Math.abs(widest - paragraph.words.contentWidth) <= 4, widest + " and " + paragraph.words.contentWidth);
    }

    function test_the_way_back_shows_the_page_as_large_as_it_was() {
        const page = openMarked({}, { width: 700, height: 800 }).page;
        keyClick(Qt.Key_Equal);
        keyClick(Qt.Key_Equal);
        const zoom = page.reader.zoom;
        verify(zoom > 1.5);
        page.act("goTo", { page: 5 });
        keyClick(Qt.Key_0);
        compare(page.reader.zoom, 1);
        mouseMove(page.stage, 350, 790);
        click(page.returnButton);
        compare(page.reader.page, 1);
        compare(page.reader.zoom, zoom);
    }

    /** In a frame of its own, as a finger moves. The window takes the movements of one frame for a single one. */
    function moveFinger(touch, item, x, y) {
        console.log("T", Date.now() % 100000, "finger", y);
        touch.move(0, item, x, y).commit();
        const drawn = waitForRendering(item, 50);
        console.log("T", Date.now() % 100000, "finger", y, "drawn", drawn, "contentY", item.flickable?.contentY, "dragging", item.flickable?.dragging);
    }

    function test_a_finger_turns_the_text_at_its_edges_and_scrolls_it_elsewhere() {
        const f = openWords([], { width: 700, height: 360 }), page = f.page, text = page.pageText;
        page.act("readAsText", { on: true });
        tryCompare(text, "visible", true);
        const touch = touchEvent(text);
        const tap = (x, y) => {
            touch.press(0, text, x, y).commit();
            touch.release(0, text, x, y).commit();
        };
        page.wake();
        const start = page.reader.page;
        tap(690, 180);
        compare(page.reader.page, start + 1);
        tap(10, 180);
        compare(page.reader.page, start);
        verify(!page.resting, "a tap that turns leaves the controls");
        tap(350, 180);
        verify(page.resting);
        // Also where a bar would be.
        tap(690, 20);
        compare(page.reader.page, start + 1);
        verify(page.resting);
        tap(350, 350);
        verify(!page.resting);

        touch.press(0, text, 500, 180).commit();
        for (const x of [470, 420, 350, 250]) moveFinger(touch, text, x, 180);
        compare(page.reader.page, start + 1);
        wait(16);
        touch.release(0, text, 250, 180).commit();
        compare(page.reader.page, start + 2);

        // Large letters, so that there is something to scroll.
        page.chooseTextSize(300);
        tryVerify(() => text.flickable.contentHeight > text.height + 60);
        // The text goes back to its place once the letters have their new size.
        waitForRendering(text, 500);
        touch.press(0, text, 600, 300).commit();
        for (const way of [20, 50, 90, 130]) moveFinger(touch, text, 600 - way, 300 - 2 * way);
        tryVerify(() => text.flickable.contentY > 20);
        touch.release(0, text, 470, 40).commit();
        wait(50);
        compare(page.reader.page, start + 2);
        page.chooseTextSize(100);
    }

    function test_the_text_of_a_page_has_the_size_of_the_books_in_the_panel() {
        const page = openWords([], { width: 700, height: 800 }).page, panel = page.viewPanel;
        page.act("readAsText", { on: true });
        openView(page);
        verify(!panel.fitOptions.visible);
        compare(panel.textSizeSteps.heading, "Text size, 100\u00a0%");
        const [larger, smaller, ordinary] = [0, 1, 2].map(index => panel.textSizeSteps.buttons.itemAt(index));
        verify(!ordinary.enabled);
        click(larger);
        compare(panel.textSizeSteps.heading, "Text size, 110\u00a0%");
        compare(page.reader.text.size, 19.8);
        verify(ordinary.enabled && smaller.enabled);
        closeView(page);
        keyClick(Qt.Key_Minus);
        compare(page.reader.text.size, 18);
        // Escape leads back to the page before it leaves the issue.
        keyClick(Qt.Key_Escape);
        compare(page.reader.text, null);
        openView(page);
        verify(panel.fitOptions.visible && !panel.textSizeSteps.visible);
    }

    function test_escape_ends_the_zoom_before_it_leaves_the_issue() {
        const f = openWords([], { width: 700, height: 800 }), page = f.page, route = f.router.route;
        keyClick(Qt.Key_Equal);
        verify(page.reader.zoom > 1);
        keyClick(Qt.Key_Escape);
        compare(page.reader.zoom, 1);
        compare(f.router.route, route);
        keyClick(Qt.Key_Escape);
        verify(f.router.route !== route);
    }

    function test_the_page_field_has_both_numbers_of_a_pair_and_takes_one() {
        const f = openReader({ "GET /api/reading/issues/winter": detail("winter") }, { width: 1200, height: 800 }), page = f.page, field = page.chooser.field;
        const alone = field.width;
        keyClick(Qt.Key_Right);
        compare(field.text, "2–3");
        compare(field.width, alone);
        verify(field.input.contentWidth <= field.input.width - field.input.leftPadding - field.input.rightPadding, "both are in sight");
        field.focusInput();
        type("6");
        keyClick(Qt.Key_Return);
        compare(page.reader.shownText, "Pages 6 and 7 of 7");
        compare(field.text, "6–7");
    }

    /** The reader with its pages one below the other. */
    function openStrip(marks, size) {
        const f = openWords(marks || [], size || { width: 700, height: 800 });
        f.page.act("setView", { layout: "scroll" });
        tryCompare(f.page.strip, "visible", true);
        waitForPolish(testCase.Window.window);
        return f;
    }

    function test_the_pages_scroll_under_the_wheel_and_the_core_follows() {
        const page = openStrip().page, strip = page.strip, flick = strip.flickable;
        compare(flick.contentWidth, 700);
        const height = Math.round(700 * 297 / 210);
        tryVerify(() => strip.sheets.count === 5);
        compare(strip.sheets.itemAt(1).y, height + 8);
        compare(page.stage.sheets.count, 0);
        mouseMove(strip, 350, 400);
        for (let notch = 0; notch < 8; ++notch) {
            mouseWheel(strip, 350, 400, 0, -120);
            wait(120);
        }
        tryVerify(() => flick.contentY > 400);
        tryVerify(() => page.reader.scroll.top > 400 && Math.abs(page.reader.scroll.top - flick.contentY) < 1);
        // The page in the middle is the one in the field.
        tryVerify(() => page.reader.page === Math.floor((flick.contentY + 400) / (height + 8)) + 1);
        compare(page.chooser.field.text, String(page.reader.page));
        verify(page.reader.turned);
    }

    function test_a_key_and_a_jump_lead_the_strip() {
        const page = openStrip().page, flick = page.strip.flickable;
        const height = Math.round(700 * 297 / 210);
        keyClick(Qt.Key_Space);
        tryCompare(flick, "contentY", 680);
        keyClick(Qt.Key_Down);
        tryCompare(flick, "contentY", 880);
        page.act("goTo", { page: 5 });
        tryCompare(flick, "contentY", 4 * (height + 8));
        verify(page.returnButton.visible || !!page.reader.returnLabel);
        keyClick(Qt.Key_Equal);
        tryCompare(flick, "contentWidth", 875);
        keyClick(Qt.Key_0);
        tryCompare(flick, "contentWidth", 700);
    }

    function test_a_finger_scrolls_the_strip_and_its_tap_is_one_for_the_controls() {
        const page = openStrip().page, strip = page.strip, flick = strip.flickable;
        const touch = touchEvent(strip);
        console.log("T drag distance", Qt.styleHints.startDragDistance, "hold", Qt.styleHints.mousePressAndHoldInterval, "interactive", flick.interactive, "height", flick.height, flick.contentHeight);
        touch.press(0, strip, 350, 600).commit();
        for (const y of [590, 560, 500, 400, 300]) moveFinger(touch, strip, 350, y);
        tryVerify(() => flick.contentY > 150);
        touch.release(0, strip, 350, 300).commit();
        tryVerify(() => !flick.moving, 5000);
        tryVerify(() => Math.abs(page.reader.scroll.top - flick.contentY) < 1);
        // It selects nothing and is no swipe either.
        compare(page.reader.selection, null);
        page.wake();
        wait(400);
        touch.press(1, strip, 690, 400).commit();
        touch.release(1, strip, 690, 400).commit();
        tryCompare(page, "resting", true);
        // A finger on a bar out of sight brings the bars, and presses none of their buttons.
        const pressed = page.viewPanel.button;
        touch.press(2, pressed, 10, 10).commit();
        touch.release(2, pressed, 10, 10).commit();
        tryCompare(page, "resting", false);
        verify(!page.viewPanel.panel.visible);
    }

    function test_two_fingers_enlarge_the_strip() {
        const page = openStrip().page, strip = page.strip;
        const touch = touchEvent(strip);
        // Up and down, which is the way that one finger scrolls.
        touch.press(0, strip, 350, 350).commit();
        wait(30);
        touch.stationary(0).press(1, strip, 350, 450).commit();
        for (const way of [25, 50, 75, 100]) {
            wait(16);
            touch.move(0, strip, 350, 350 - way).move(1, strip, 350, 450 + way).commit();
        }
        wait(16);
        touch.release(0, strip, 350, 250).release(1, strip, 350, 550).commit();
        tryVerify(() => page.reader.zoom > 2);
        tryVerify(() => strip.flickable.contentWidth > 1400);
    }

    function test_words_are_selected_where_the_strip_stands() {
        const page = openStrip([highlight("h1", 2, "green", "in the harbour", null, [[1000, 3600, 8000, 3900]])]).page, flick = page.strip.flickable;
        flick.contentY = 200;
        tryVerify(() => page.reader.scroll.top === 200);
        const height = Math.round(700 * 297 / 210);
        // The first word of the first page.
        const y = 0.315 * height - 200;
        tryVerify(() => page.ask("pointAt", { x: 140, y: y }).over === "word");
        mouseMove(page.strip, 140, y);
        mousePress(page.strip, 140, y);
        mouseMove(page.strip, 250, y);
        mouseMove(page.strip, 320, y);
        mouseRelease(page.strip, 320, y);
        tryCompare(page.highlightBar, "visible", true);
        compare(page.ask("selectedText").text, "Marguerite Viby");
        // The bar stands at the words.
        verify(Math.abs(page.selectionPlace.y - (0.3 * height - 200)) < 2);
    }

    function test_the_passage_stands_above_the_field_of_its_note() {
        const f = openWordsShell(), page = f.page;
        selectWords(page, 0, 1);
        mouseClick(page.highlightBar.noteButton);
        tryCompare(f.note, "opened", true);
        compare(f.note.formItem.passageText.text, "Marguerite Viby");
        verify(f.note.formItem.passageText.visible);
        verify(!f.note.dim, "the pages behind stay as they are");
        f.note.cancelButton.activate();
        tryCompare(f.note, "visible", false);
    }

    function test_the_bar_of_the_words_has_words_where_the_pages_have_room() {
        const page = openWords([highlight("h1", 1, "blue", "Marguerite Viby", "")], { width: 480, height: 800 }).page, bar = page.highlightBar;
        const click = wordPoint(page, 0);
        mouseClick(page.stage, click.x, click.y);
        tryCompare(bar, "visible", true);
        waitForPolish(testCase.Window.window);
        const buttons = [bar.copyButton, bar.searchButton, bar.noteButton, bar.removeButton];
        compare(buttons.map(button => button.text), ["Copy", "Search", "Note", "Remove"]);
        verify(buttons.every(button => button.iconName.length === 0 && button.label.visible));
        const names = ["Copy", "Search this issue", "Add a note", "Remove the highlight"];
        compare(buttons.map(button => screenReader.read(button).name), names);
        verify(bar.x >= 8 && bar.x + bar.width <= 480 - 8, bar.width + " wide");
        // The colours stand between the two that leave the words as they are and the two that change them.
        verify(bar.searchButton.x < bar.colorButtons.itemAt(0).x && bar.colorButtons.itemAt(3).x < bar.noteButton.x);
        page.parent.width = 479;
        verify(buttons.every(button => button.iconName.length > 0 && !button.label.visible));
        compare(buttons.map(button => screenReader.read(button).name), names);
    }

    function test_the_selected_words_are_searched_from_their_bar() {
        const f = openWords([], { width: 1200, height: 800 }, "", { "GET /api/reading/issues/winter/search": testCase.foundInWinter }), page = f.page;
        selectWords(page, 0, 1);
        compare(screenReader.read(page.highlightBar.searchButton).name, "Search this issue");
        mouseClick(page.highlightBar.searchButton);
        verify(!page.highlightBar.visible);
        compare(page.panelTab, "search");
        tryCompare(page.panel.content.field, "text", "Marguerite Viby");
        compare(f.router.query.q, "Marguerite Viby");
        compare(f.server.last("GET", "/api/reading/issues/winter/search").query.q, "Marguerite Viby");
        // The chosen finds are filled and have a thicker line.
        keyClick(Qt.Key_F3);
        tryVerify(() => { const shown = shownPicture(page); return shown !== null && shown.words.finds.count === 1; });
        const find = shownPicture(page).words.finds.itemAt(0);
        tryVerify(() => find.fill.areas.length === 1);
        compare(find.lines.itemAt(0).border.width, 3);
    }

    function test_a_mouse_selects_words_and_copies_them() {
        const f = openWords(), page = f.page, words = shownPicture(page).words;
        dragOver(page, 1, 4);
        compare(words.selection.areas.length, 2);
        verify(!page.highlightBar.visible, "the bar waits for the end of the drag");
        // Each line where its words are.
        const first = words.selection.areas[0];
        verify(near(first.x, 0.35 * words.width) && near(first.y, 0.3 * words.height));
        verify(near(first.width, 0.45 * words.width) && near(first.height, 0.03 * words.height));
        const end = wordPoint(page, 4);
        mouseRelease(page.stage, end.x, end.y);
        tryCompare(page.highlightBar, "visible", true);
        verify(!page.startHandle.visible, "a mouse needs no handles");
        waitForPolish(testCase.Window.window);
        mouseClick(page.highlightBar.copyButton);
        compare(clipboard(), "Viby sang\nin the");
        // The keys are with the pages, where one copies too.
        DesktopClipboard.put("other");
        keyClick(Qt.Key_C, Qt.ControlModifier);
        compare(clipboard(), "Viby sang\nin the");
        // A press elsewhere ends the selection and does nothing else.
        const resting = page.resting;
        mouseClick(page.stage, 350, 600);
        compare(page.selection, null);
        verify(!page.highlightBar.visible);
        compare(page.resting, resting);
        compare(words.selection.areas.length, 0);
    }

    function test_selected_words_become_a_highlight() {
        const f = openWords(), page = f.page, words = shownPicture(page).words;
        selectWords(page, 0, 1);
        const labels = [];
        for (let index = 0; index < page.highlightBar.colorButtons.count; ++index) labels.push(screenReader.read(page.highlightBar.colorButtons.itemAt(index)).name);
        compare(labels, ["Yellow highlight", "Green highlight", "Blue highlight", "Pink highlight"]);
        verify(!page.highlightBar.removeButton.visible);
        f.server.slow = ["/api/reading/issues/winter/highlights"];
        mouseClick(colourButton(page, "green"));
        // It shows before the server has answered.
        tryCompare(words.highlights, "count", 1);
        compare(page.selection, null);
        verify(!page.highlightBar.visible);
        tryVerify(() => f.server.held.length === 1);
        f.server.release();
        const sent = f.server.last("POST", "/api/reading/issues/winter/highlights").body;
        compare([sent.page, sent.text, sent.color], [1, "Marguerite Viby", "green"]);
        compare(sent.lines, [[1000, 3000, 5500, 3300]]);
        const line = words.highlights.itemAt(0).lines.itemAt(0);
        verify(near(line.x, 0.1 * words.width) && near(line.width, 0.45 * words.width) && near(line.y + line.height, 0.33 * words.height));
        compare(String(line.color), DesktopTheme.reader.marks.light.green.line);
        const button = screenReader.read(words.highlights.itemAt(0));
        compare(button.role, "Button");
        compare(button.name, "Green highlight, page 1, Marguerite Viby");
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 2);
    }

    function test_a_highlight_is_changed_and_removed_in_its_bar() {
        const f = openWords([highlight("h1", 1, "blue", "Marguerite Viby", "Ask Ghita Nørby")]), page = f.page, bar = page.highlightBar;
        const words = shownPicture(page).words;
        tryCompare(words.highlights, "count", 1);
        const point = wordPoint(page, 0), resting = page.resting;
        mouseClick(page.stage, point.x, point.y);
        tryCompare(bar, "visible", true);
        compare(page.resting, resting, "ahead of the controls");
        compare(screenReader.read(bar.noteButton).name, "Edit the note");
        verify(words.highlights.itemAt(0).mark.chosen);
        verify(screenReader.read(colourButton(page, "blue")).states.indexOf("checked") >= 0);
        waitForPolish(testCase.Window.window);
        mouseClick(colourButton(page, "pink"));
        tryVerify(() => f.kept.all[0].color === "pink");
        compare(f.server.last("PUT", "/api/reading/marks/h1").body, { color: "pink" });
        tryVerify(() => colourButton(page, "pink").checked && !colourButton(page, "blue").checked);
        verify(bar.visible, "it stays for the next choice");
        mouseClick(bar.removeButton);
        tryCompare(words.highlights, "count", 0);
        verify(!bar.visible);
        tryVerify(() => f.kept.all.length === 0);
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 2);
    }

    function test_a_highlight_gets_a_note_and_comes_back_after_its_removal() {
        const f = openWordsShell(), page = f.page, note = f.note, kept = f.kept;
        selectWords(page, 3, 5);
        mouseClick(page.highlightBar.noteButton);
        tryCompare(note, "opened", true);
        compare(note.title, "Page 1");
        tryCompare(note.formItem.area, "activeFocus", true);
        type("Poul Reichhardt");
        note.saveButton.activate();
        tryCompare(note, "visible", false);
        compare([kept.all[0].color, kept.all[0].text, kept.all[0].note], ["yellow", "in the harbour", "Poul Reichhardt"]);
        tryVerify(() => page.activeFocus && !page.highlightBar.activeFocus);

        page.openPanel("bookmarks");
        const list = page.panel.content.list;
        tryCompare(list, "count", 1);
        const row = rowOf(list, 0);
        compare(row.passageText.text, "in the harbour");
        compare(row.noteText.text, "Poul Reichhardt");
        verify(row.colorSign.visible);
        compare(screenReader.read(row).name, "Yellow highlight, page 1, in the harbour, Poul Reichhardt");
        row.menuRequested(row, 10, 10);
        const menu = page.panel.content.menu;
        tryCompare(menu, "opened", true);
        compare(menu.model.map(entry => entry.label), ["Open the page", "Edit the note", "Remove the highlight"]);
        menu.triggerIndex(2);
        tryCompare(list, "count", 0);
        tryVerify(() => lastNotice(f.shell).toastText === "The highlight on page 1 was removed");
        compare(kept.all, []);
        f.shell.toasts.act(f.shell.toasts.count - 1);
        tryCompare(list, "count", 1);
        tryVerify(() => kept.all.length === 1);
        compare([kept.all[0].color, kept.all[0].text, kept.all[0].note], ["yellow", "in the harbour", "Poul Reichhardt"]);
    }

    function test_words_are_highlighted_by_keyboard_alone() {
        const f = openWordsShell(), page = f.page, bar = page.highlightBar, words = shownPicture(page).words;
        wait(0);
        screenReader.spoken();
        keyClick(Qt.Key_Return);
        compare(page.reader.wordCursor, true);
        verify(words.cursorFrame.visible);
        verify(page.resting, "the bars of the reader do not cover it");
        verify(near(words.cursorFrame.x + 2, 0.1 * words.width));
        const heard = screenReader.spoken();
        verify(heard.some(text => text.includes("Marguerite")), "the word is said");
        // The arrows belong to the words now, also with Shift, which the shell seeks with.
        keyClick(Qt.Key_Right);
        verify(near(words.cursorFrame.x + 2, 0.35 * words.width));
        keyClick(Qt.Key_Right, Qt.ShiftModifier);
        compare(page.selection.kind, "words");
        compare(page.reader.page, 1);
        keyClick(Qt.Key_C, Qt.ControlModifier);
        compare(clipboard(), "Viby sang");

        keyClick(Qt.Key_Return);
        tryCompare(bar.copyButton, "activeFocus", true);
        keyClick(Qt.Key_Right);
        verify(bar.searchButton.activeFocus);
        keyClick(Qt.Key_Right);
        keyClick(Qt.Key_Right);
        verify(colourButton(page, "green").activeFocus);
        compare(page.selection.count, 2, "in the bar they go from button to button");
        keyClick(Qt.Key_Return);
        tryVerify(() => f.kept.all.length === 1);
        compare([f.kept.all[0].color, f.kept.all[0].text], ["green", "Viby sang"]);
        verify(!bar.visible && page.activeFocus);

        // Escape ends the selection, then the cursor, and only then leaves the issue.
        verify(page.reader.wordCursor);
        keyClick(Qt.Key_Left, Qt.ShiftModifier);
        verify(page.selection !== null);
        keyClick(Qt.Key_Escape);
        compare(page.selection, null);
        verify(page.reader.wordCursor);
        keyClick(Qt.Key_Escape);
        compare(page.reader.wordCursor, false);
        compare(f.shell.router.path, "/reading/issues/winter");
        const before = page.reader.page;
        keyClick(Qt.Key_Right);
        verify(page.reader.page > before);
        keyClick(Qt.Key_Escape);
        verify(f.shell.router.path !== "/reading/issues/winter");
    }

    function test_escape_in_the_bar_ends_the_selection() {
        const page = openWords().page;
        keyClick(Qt.Key_Return);
        keyClick(Qt.Key_Return);
        tryCompare(page.highlightBar.copyButton, "activeFocus", true);
        keyClick(Qt.Key_Escape);
        compare(page.selection, null);
        verify(!page.highlightBar.visible && page.activeFocus);
        compare(page.reader.wordCursor, true);
    }

    function test_a_page_without_words_says_so() {
        const said = [];
        const f = openMarked({}, { width: 700, height: 800 });
        DesktopToasts.host = { notify: (text, kind) => said.push(text) };
        keyClick(Qt.Key_Return);
        tryVerify(() => said.length > 0);
        DesktopToasts.host = null;
        compare(said, ["No words on this page can be selected so far."]);
        verify(!f.page.reader.wordCursor);
    }

    function test_the_mouse_pointer_says_what_a_press_does() {
        const page = openWords([highlight("h1", 1, "blue", "Marguerite Viby")]).page;
        tryCompare(shownPicture(page).words.highlights, "count", 1);
        const over = (x, y) => {
            mouseMove(page.stage, x, y);
            // The window sees another shape with the next motion here, because the pointer of the system has not moved.
            mouseMove(page.stage, x + 1, y);
            return pointer.over(page);
        };
        const marked = wordPoint(page, 0), plain = wordPoint(page, 4);
        compare(over(plain.x, plain.y), Qt.IBeamCursor);
        compare(over(marked.x, marked.y), Qt.PointingHandCursor);
        compare(over(350, 600), Qt.ArrowCursor);
        // An enlarged page moves everywhere beside its words.
        page.act("zoom", { factor: 2, x: 350, y: 400 });
        tryVerify(() => over(352, 640) === Qt.OpenHandCursor);
        const paper = findChild(sheet(page, "1"), "readerPaper");
        tryVerify(() => near(paper.height, 1600));
        const top = paper.y;
        mousePress(page.stage, 352, 640);
        compare(pointer.over(page), Qt.ClosedHandCursor);
        mouseMove(page.stage, 352, 600);
        mouseMove(page.stage, 352, 560);
        mouseRelease(page.stage, 352, 560);
        verify(paper.y < top);
        compare(page.selection, null);
    }

    function test_marks_stay_on_their_words_in_every_size() {
        const f = openWords([highlight("h1", 1, "yellow", "Marguerite Viby")]), page = f.page;
        tryCompare(shownPicture(page).words.highlights, "count", 1);
        const onWords = () => {
            const words = shownPicture(page).words, area = words.highlights.itemAt(0).areas[0];
            return near(area.x, 0.1 * words.width) && near(area.y, 0.3 * words.height) && near(area.width, 0.45 * words.width) && near(area.height, 0.03 * words.height);
        };
        verify(onWords());
        page.act("zoom", { factor: 3, x: 350, y: 400 });
        tryVerify(() => shownPicture(page).height > 2000);
        verify(onWords());
        page.act("press", { key: "zoomReset" });
        page.act("setView", { fit: "width" });
        verify(onWords());
        page.act("setView", { paper: "inverted" });
        tryVerify(() => shownPicture(page).words.highlights.itemAt(0).ink.fill === DesktopTheme.reader.marks.inverted.yellow.fill);
        page.parent.width = 1300;
        tryVerify(() => shownPicture(page) !== null);
        verify(onWords());
    }

    function test_lines_that_overlap_are_one_colour() {
        // Tight lines, whose boxes reach into each other.
        const lines = [[1000, 3000, 9000, 4000], [1000, 3800, 9000, 5000]];
        const page = openWords([highlight("h1", 1, "blue", "Marguerite Viby sang", "", lines)]).page;
        const words = shownPicture(page).words;
        tryCompare(words.highlights, "count", 1);
        tryVerify(() => shownPicture(page).picture.status === Image.Ready);
        const colourAt = share => {
            const point = page.stage.mapFromItem(words, 0.95 * words.width, share * words.height), beside = page.stage.mapFromItem(words, 0.85 * words.width, share * words.height);
            const picture = grabImage(page.stage);
            return { printed: picture.pixel(point.x, point.y), marked: picture.pixel(beside.x, beside.y) };
        };
        tryVerify(() => shownPicture(page).words.inked.length === 1);
        const single = colourAt(0.35).marked, both = colourAt(0.385).marked;
        verify(Math.abs(single.r - both.r) < 0.02 && Math.abs(single.g - both.g) < 0.02 && Math.abs(single.b - both.b) < 0.02, single + " and " + both);
        verify(String(single) !== String(colourAt(0.35).printed));
    }

    function test_a_highlight_is_ink_on_the_page() {
        const f = openWords(), page = f.page, words = shownPicture(page).words, picture = shownPicture(page).picture;
        tryVerify(() => picture.status === Image.Ready);
        // The paper, the black word and the grey one.
        const seen = () => {
            const grabbed = grabImage(page.stage);
            return [0.15, 0.225, 0.325].map(share => {
                const at = page.stage.mapFromItem(words, share * words.width, 0.315 * words.height);
                return grabbed.pixel(at.x, at.y);
            });
        };
        /** Whether each colour is that of the page times the colour of a highlight. */
        const isInk = (marked, printed, color) => {
            const fill = Qt.color(DesktopTheme.reader.marks.light[color].fill);
            return marked.every((one, at) => ["r", "g", "b"].every(channel => Math.abs(one[channel] - printed[at][channel] * (1 - fill.a + fill.a * fill[channel])) < 0.02));
        };
        const printed = seen();
        compare(printed.map(String), ["#ffffff", "#000000", "#6e6e6e"]);
        selectWords(page, 0, 1);
        mouseClick(colourButton(page, "yellow"));
        tryCompare(words.highlights, "count", 1);
        // It shows at once, over the picture before, which stays until the one with the ink is there.
        verify(picture.visible);
        compare(words.highlights.itemAt(0).color.a > 0, words.inked.length === 0);
        tryVerify(() => words.inked.length === 1 && picture.status === Image.Ready);
        compare(words.highlights.itemAt(0).color.a, 0);
        verify(isInk(seen(), printed, "yellow"), printed + " became " + seen());

        // Another colour, another size and another page keep it.
        page.act("openHighlight", { key: words.highlights.itemAt(0).mark.key });
        tryCompare(page.highlightBar, "visible", true);
        waitForPolish(testCase.Window.window);
        mouseClick(colourButton(page, "blue"));
        tryVerify(() => picture.source.toString().includes(DesktopTheme.reader.marks.light.blue.fill.slice(1)) && picture.status === Image.Ready);
        page.act("clearSelection");
        tryVerify(() => isInk(seen(), printed, "blue"));
        page.act("zoom", { factor: 1.5, x: 100, y: 200 });
        tryVerify(() => picture.status === Image.Ready && isInk(seen(), printed, "blue"));
        compare(words.highlights.itemAt(0).color.a, 0);
        page.act("press", { key: "zoomReset" });

        // On an inverted page ink would vanish, so the colour lies over it.
        page.act("setView", { paper: "inverted" });
        tryVerify(() => words.inked.length === 0);
        verify(words.highlights.itemAt(0).color.a > 0);
        verify(!picture.source.toString().includes(DesktopTheme.reader.marks.light.blue.fill.slice(1)));
        page.act("setView", { paper: "printed" });
        tryVerify(() => words.inked.length === 1 && isInk(seen(), printed, "blue"));

        // A removed one leaves the picture.
        page.act("removeMark", { issueId: "winter", markId: words.highlights.itemAt(0).mark.markId });
        tryCompare(words.highlights, "count", 0);
        tryVerify(() => picture.status === Image.Ready && String(seen()) === String(printed));
    }

    function test_the_bar_stays_in_sight() {
        const page = openWords().page, bar = page.highlightBar;
        const inRoom = () => bar.x >= 8 && bar.x + bar.width <= page.stage.width - 8 && bar.y >= page.topBar.height && bar.y + bar.height <= page.height - page.bottomBar.height;
        selectWords(page, 0, 0);
        verify(inRoom());
        verify(bar.y + bar.height < wordPoint(page, 0).y, "above the words");
        // Where there is no room above, below them.
        mouseClick(page.stage, 350, 700);
        compare(page.selection, null);
        page.act("zoom", { factor: 2, x: 0, y: 0 });
        page.act("wheel", { x: 350, y: 400, right: 0, down: 400, zooms: false });
        tryVerify(() => near(shownPicture(page).height, 1600));
        verify(wordPoint(page, 0).y > page.topBar.height && wordPoint(page, 0).y < 130, "at " + wordPoint(page, 0).y);
        selectWords(page, 0, 0);
        verify(inRoom());
        verify(bar.y > wordPoint(page, 0).y, "below the words");
        page.parent.width = 390;
        waitForPolish(testCase.Window.window);
        if (bar.visible) verify(inRoom());
    }

    function test_a_finger_selects_after_a_rest_and_drags_the_handles() {
        const page = openWords().page, touch = touchEvent(page.stage);
        const word = wordPoint(page, 1), last = wordPoint(page, 2);
        touch.press(0, page.stage, word.x, word.y).commit();
        tryVerify(() => page.selection !== null);
        compare(page.selection.count, 1);
        touch.release(0, page.stage, word.x, word.y).commit();
        tryCompare(page.highlightBar, "visible", true);
        verify(page.startHandle.visible && page.endHandle.visible);
        const words = shownPicture(page).words, left = page.stage.mapFromItem(words, 0.35 * words.width, 0.33 * words.height);
        verify(near(page.startHandle.x + page.startHandle.width / 2, left.x) && near(page.startHandle.y, left.y));

        touch.press(1, page.endHandle, 22, 10).commit();
        for (const share of [0.3, 0.6, 1]) touch.move(1, page.stage, word.x + (last.x - word.x) * share + 40, last.y + 30).commit();
        tryVerify(() => page.selection.count === 2);
        verify(!page.highlightBar.visible, "a handle is on its way");
        compare(page.reader.page, 1);
        touch.release(1, page.stage, last.x + 40, last.y + 30).commit();
        tryCompare(page.highlightBar, "visible", true);
        compare(page.ask("selectedText").text, "Viby sang");
    }

    function test_too_many_words_can_only_be_copied() {
        const long = { page: 1, matches: 0, words: Array.from({ length: 40 }, (_, index) => ({
            text: "x".repeat(150), box: [1000 + 2000 * (index % 4), 3000 + 300 * Math.floor(index / 4), 2900 + 2000 * (index % 4), 3200 + 300 * Math.floor(index / 4)],
            line: Math.floor(index / 4), block: 0, continues: false, match: null })) };
        const f = openWords([], null, "", { "GET /api/reading/issues/winter/pages/1/words": long }), page = f.page, bar = page.highlightBar;
        keyClick(Qt.Key_Return);
        for (let line = 0; line < 12; ++line) keyClick(Qt.Key_Down, Qt.ShiftModifier);
        keyClick(Qt.Key_End, Qt.ShiftModifier);
        compare(page.selection.problemText, "A highlight has at most 4,000 characters. Select less.");
        verify(bar.visible && bar.problem.visible);
        compare(bar.problem.text, page.selection.problemText);
        verify(!colourButton(page, "yellow").enabled && !bar.noteButton.enabled && bar.copyButton.enabled);
    }

    function test_a_result_of_the_search_marks_the_finds() {
        const results = { total: 1, pages: [matching(5, "in the ", "harbour", "")] };
        const f = openWords([], null, "?page=5&q=harbour", { "GET /api/reading/issues/winter/search": results }), page = f.page;
        compare(page.reader.page, 5);
        const words = shownPicture(page).words;
        tryCompare(words.finds, "count", 1);
        const outline = words.finds.itemAt(0).lines.itemAt(0);
        verify(near(outline.x + 2, 0.6 * words.width) && near(outline.y + 2, 0.36 * words.height));
        compare(outline.color.a, 0);
        compare(String(outline.border.color), DesktopTheme.reader.marks.light.find);
        let said = [];
        tryVerify(() => {
            said = said.concat(screenReader.spoken());
            return said.some(text => text.includes("1 find on page 5"));
        });
        // The search of the panel goes on with the words.
        mouseClick(page.searchButton);
        const search = page.panel.content;
        compare(search.field.text, "harbour");
        tryCompare(search.list, "count", 1);
        // Another search there is in the route as well, and an empty field ends the finds.
        search.field.text = "";
        type("the");
        keyClick(Qt.Key_Return);
        compare(f.router.route, "/reading/issues/winter?page=5&q=the");
        tryVerify(() => f.server.last("GET", "/api/reading/issues/winter/search").query.q === "the");
        compare(page.reader.page, 5);
        for (let count = 0; count < 3; ++count) keyClick(Qt.Key_Backspace);
        tryVerify(() => shownPicture(page).words.finds.count === 0);
        compare(f.router.route, "/reading/issues/winter?page=5");
        type("harbour");
        keyClick(Qt.Key_Return);
        page.closePanel();
        // A turn takes the page out of the route, and leaves the words.
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 6);
        compare(f.router.route, "/reading/issues/winter?q=harbour");
        tryVerify(() => shownPicture(page).words.finds.count === 1);
    }

    function test_the_results_of_all_issues_open_with_their_words() {
        const f = connect({ "GET /api/reading/search": { total: 1, issues: [{ issue: issue("winter"), pages: [matching(3, "", "climate change", "")] }] } });
        const router = at("/reading?q=" + encodeURIComponent("\"climate change\""));
        const page = create(homeComponent, { client: f.client, router: router });
        tryCompare(page.results.cards, "count", 1);
        waitForPolish(testCase.Window.window);
        mouseClick(page.results.cards.itemAt(0).rows.itemAt(0));
        compare(router.path, "/reading/issues/winter");
        compare([router.query.page, router.query.q], ["3", "\"climate change\""]);
    }

    function test_the_list_of_all_marks_has_passages_with_their_colour() {
        const f = connect({ "GET /api/user/reading-marks": paged([
            Object.assign(highlight("h1", 4, "pink", "Marguerite Viby sang in the harbour", "For Kirsten Walther"), { issue: issue("winter") }), listed(2, "Osvald Helmuth")]) });
        const page = create(marksComponent, { client: f.client, router: at("/reading/bookmarks") });
        tryCompare(page.rows, "count", 2);
        const row = page.rows.itemAt(0), bookmark = page.rows.itemAt(1);
        compare([row.passageText.text, row.noteText.text], ["Marguerite Viby sang in the harbour", "For Kirsten Walther"]);
        verify(row.colorSign.visible);
        verify(screenReader.read(row).name.startsWith("Harbour Weekly, 31 December 2026, "));
        verify(!bookmark.colorSign.visible && !bookmark.passageText.visible);
        compare(bookmark.noteText.text, "Osvald Helmuth");
    }

    // ---- The bookmarks of all issues ----

    function listed(page, note, over) { return Object.assign(mark(page, note), { publicId: "mark-" + (over ? over.publicId : "winter") + page, issue: issue("winter", over) }); }

    function test_the_bookmarks_of_all_issues_open_their_pages() {
        const almanac = { publicId: "almanac", publication: { publicId: "garden", title: "Garden Almanac" }, designation: { date: null, week: null, number: null, year: 2026 } };
        const f = connect({ "GET /api/user/reading-marks": query => query.q === "ferry" ? paged([]) : paged([listed(5, "Ask Lise Ringheim about the harbour"), listed(2, "", almanac)]) });
        const router = at("/reading/bookmarks");
        const page = create(marksComponent, { client: f.client, router: router });
        tryCompare(page.rows, "count", 2);
        verify(!page.message.visible);
        const first = page.rows.itemAt(0);
        compare(screenReader.read(first).name, "Harbour Weekly, 31 December 2026, page 5, Ask Lise Ringheim about the harbour");
        compare(first.noteText.text, "Ask Lise Ringheim about the harbour");
        // One without a note has its page in the place of the cover.
        compare(first.cover.picture, "");
        compare(page.rows.itemAt(1).cover.picture, "/api/reading/issues/almanac/pages/2?width=240");
        verify(page.rows.itemAt(1).cover.visible && !page.rows.itemAt(1).smallPage.visible);
        waitForPolish(testCase.Window.window);
        first.forceActiveFocus();
        keyClick(Qt.Key_Down);
        verify(page.rows.itemAt(1).activeFocus);
        keyClick(Qt.Key_Return);
        compare(router.route, "/reading/issues/almanac?page=2");
        router.back();
        // The first frames after that give the focus back to the row.
        let area = page.rows.itemAt(0).parent;
        while (area.settled === undefined) area = area.parent;
        tryCompare(area, "settled", true);

        page.filterField.focusInput();
        type("ferry");
        keyClick(Qt.Key_Return);
        compare(router.route, "/reading/bookmarks?q=ferry");
        tryCompare(page.message, "text", "No bookmark or highlight has these words.");
        router.back();
        tryCompare(page.rows, "count", 2);
        compare(page.filterField.text, "");
        click(page.rows.itemAt(0));
        compare(router.route, "/reading/issues/winter?page=5");
    }

    function test_a_bookmark_that_was_removed_from_the_list_of_all_comes_back_with_its_note() {
        const kept = { marks: { 2: "", 5: "Preben Kaas" }, removals: 0 };
        const f = openShell(["publication"], "/reading/bookmarks", Object.assign(markRoutes(kept), {
            // One that comes back is another bookmark to the server.
            "GET /api/user/reading-marks": () => paged(Object.keys(kept.marks).map(page =>
                Object.assign(listed(Number(page), kept.marks[page]), { publicId: page + "-" + kept.removals })))
        }));
        const page = f.shell.routeView.currentScreen;
        tryCompare(page.rows, "count", 2);
        waitForPolish(testCase.Window.window);
        mouseClick(page.rows.itemAt(1), 100, 20, Qt.RightButton);
        tryCompare(page.menu, "opened", true);
        page.menu.triggerIndex(2);
        tryCompare(page.rows, "count", 1);
        tryVerify(() => Object.keys(kept.marks).length === 1);
        tryVerify(() => lastNotice(f.shell).toastAction === "Undo");
        f.shell.toasts.act(f.shell.toasts.count - 1);
        tryCompare(page.rows, "count", 2);
        compare(kept.marks[5], "Preben Kaas");
        compare(page.rows.itemAt(1).noteText.text, "Preben Kaas");
    }

    function test_the_list_of_bookmarks_says_why_it_is_empty() {
        const f = connect({ "GET /api/user/reading-marks": paged([]) });
        const page = create(marksComponent, { client: f.client, router: at("/reading/bookmarks") });
        tryCompare(page.message, "text", "No bookmarks yet. While you read, press the ribbon in the upper bar or the key B, or select words to highlight them.");
        verify(page.message.visible);
        const failing = connect({ "GET /api/user/reading-marks": f.server.refusal(500, "") });
        const failed = create(marksComponent, { client: failing.client, router: at("/reading/bookmarks") });
        tryCompare(failed.stateView, "errorMessage", "The bookmarks could not be loaded.");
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
        compare(results.message.text, "Add a date, a week, a number or the name of a story to find an issue.");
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

    // ---- Comics, and titles from right to left ----

    /** The reader with a comic of seven pages, from right to left if it is asked for. */
    function openComic(rightToLeft, marks, size, over, page) {
        const publication = Object.assign({}, testCase.tales, { rightToLeft: rightToLeft === true });
        return openMarked(marks || {}, size, { "GET /api/reading/issues/winter": detail("winter", Object.assign({}, testCase.comic, { publication: publication }, over || {})) }, page);
    }

    /** Brings a button that turns the page into sight with the mouse, and presses it. */
    function pressTurn(button) {
        waitForPolish(testCase.Window.window);
        mouseMove(button, 20, 20);
        tryCompare(button, "opacity", 1);
        mouseClick(button, 20, 20);
    }

    /** The item below `item` that draws these words. */
    function textIn(item, words) {
        for (const child of item.children) {
            const found = child.text === words && child.truncated !== undefined ? child : textIn(child, words);
            if (found) return found;
        }
        return null;
    }

    function test_from_right_to_left_the_buttons_keep_their_places_and_change_what_they_do() {
        const page = openComic(true).page;
        compare(page.nextButton, page.leftButton);
        verify(page.leftButton.x < page.rightButton.x);
        compare(page.leftButton.button.iconName, "chevron-left");
        compare(screenReader.read(page.leftButton.button).name, "Next page");
        compare(screenReader.read(page.rightButton.button).name, "Previous page");
        verify(page.leftButton.enabled && !page.rightButton.enabled);
        pressTurn(page.leftButton);
        compare(page.reader.shownText, "Pages 2 and 3 of 7");
        pressTurn(page.rightButton);
        compare(page.reader.shownText, "Page 1 of 7");

        const usual = openComic(false).page;
        compare(screenReader.read(usual.leftButton.button).name, "Previous page");
        verify(!usual.leftButton.enabled && usual.rightButton.enabled);
    }

    function test_from_right_to_left_the_first_page_of_a_pair_stands_at_the_right() {
        const page = openComic(true, { 2: "", 3: "" }).page;
        keyClick(Qt.Key_Left);
        compare(page.reader.page, 2);
        tryCompare(sheet(page, "2-3"), "x", 0);
        const second = findChild(sheet(page, "2-3"), "readerPage-2"), third = findChild(sheet(page, "2-3"), "readerPage-3");
        compare(third.x, 0);
        compare(third.x + third.width, second.x);
        verify(sheet(page, "4-5").x < 0, "the next pages wait at the left");
        verify(sheet(page, "1").x > 0);
        // Each ribbon at the outer corner of its page.
        const paper = findChild(sheet(page, "2-3"), "readerPaper");
        tryVerify(() => sign(page, 2) !== null && sign(page, 2).visible && sign(page, 3) !== null);
        compare(sign(page, 3).x, paper.x + 12);
        compare(sign(page, 2).x + sign(page, 2).width, paper.x + paper.width - 12);

        keyClick(Qt.Key_Space);
        compare(page.reader.shownText, "Pages 4 and 5 of 7");
        // Those of the pages beside the shown ones are not drawn.
        tryCompare(sign(page, 2), "visible", false);
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 2);
        keyClick(Qt.Key_End);
        compare(page.reader.shownText, "Pages 6 and 7 of 7");
        keyClick(Qt.Key_Home);
        compare(page.reader.shownText, "Page 1 of 7");
    }

    function test_from_right_to_left_a_finger_pulls_the_next_page_in_from_the_left() {
        const page = openComic(true, {}, { width: 700, height: 800 }).page;
        const touch = touchEvent(page.stage);
        touch.press(0, page.stage, 200, 400).commit();
        for (const x of [250, 320, 400, 450]) touch.move(0, page.stage, x, 400).commit();
        tryCompare(sheet(page, "1"), "x", 250);
        touch.release(0, page.stage, 450, 400).commit();
        compare(page.reader.page, 2);
    }

    function test_from_right_to_left_the_slider_begins_at_the_right() {
        const page = openComic(true).page, control = page.chooser.slider.control;
        compare(control.visualPosition, 1);
        control.forceActiveFocus();
        keyClick(Qt.Key_Left);
        compare(page.reader.page, 2);
        keyClick(Qt.Key_Right);
        compare(page.reader.page, 1);
        compare(screenReader.read(control).description, "Page 1 of 7");
        mouseClick(control, 12, control.height / 2);
        compare(page.reader.shownText, "Pages 6 and 7 of 7");
        mouseClick(control, control.width - 4, control.height / 2);
        compare(page.reader.page, 1);
    }

    function test_from_right_to_left_the_overview_runs_from_the_right() {
        const page = openComic(true).page;
        keyClick(Qt.Key_O);
        const grid = page.panel.content.grid;
        tryVerify(() => grid.shownCell !== null && grid.shownCell.activeFocus);
        compare(grid.columns, 2);
        const placeOf = number => grid.itemAtIndex(page.panel.content.indexOf(number)).mapToItem(grid, 0, 0);
        // The cover is the second page of its sheet, which lies at the left here.
        verify(placeOf(2).x > placeOf(3).x && placeOf(2).y === placeOf(3).y);
        verify(placeOf(1).x === placeOf(3).x && placeOf(1).y < placeOf(3).y);
        const focused = () => page.panel.content.grid.contentItem.children.find(cell => cell.activeFocus)?.row.page;
        // The arrows go the way that they point.
        keyClick(Qt.Key_Down);
        compare(focused(), 3);
        keyClick(Qt.Key_Right);
        compare(focused(), 2);
        keyClick(Qt.Key_Down);
        compare(focused(), 4);
        keyClick(Qt.Key_Left);
        compare(focused(), 5);
        keyClick(Qt.Key_End);
        compare(focused(), 7);
        keyClick(Qt.Key_Home);
        compare(focused(), 1);
    }

    function test_a_comic_offers_its_direction_in_the_view_for_its_title_alone() {
        const f = openComic(false), page = f.page;
        compare(viewGroups(page).map(group => group.heading), ["Pages", "Reading direction of this title", "Size", "Paper"]);
        verify(viewButton(page, "Left to right").checked);
        keyClick(Qt.Key_Right);
        tryCompare(sheet(page, "2-3"), "x", 0);
        chooseView(page, "Right to left");
        compare(page.reader.shownText, "Pages 2 and 3 of 7");
        // The pages stand turned at once.
        const standsTurned = turned => {
            compare(sheet(page, "2-3").x, 0);
            compare(sheet(page, "4-5").x, turned ? -1216 : 1216);
            compare(findChild(sheet(page, "2-3"), turned ? "readerPage-3" : "readerPage-2").x, 0);
        };
        standsTurned(true);
        page.act("setDirection", { direction: "leftToRight" });
        standsTurned(false);
        page.act("setDirection", { direction: "rightToLeft" });
        standsTurned(true);
        verify(viewButton(page, "Right to left").checked && !viewButton(page, "Left to right").checked);
        keyClick(Qt.Key_Left);
        compare(page.reader.shownText, "Pages 4 and 5 of 7");

        // A magazine has no such choice, and what was chosen does not reach it.
        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/issues/spring": detail("spring"), "GET /api/reading/issues/spring/marks": [] });
        const other = createTemporaryObject(readerComponent, create(hostComponent, { width: 1200, height: 800 }),
                                            { client: f.client, router: f.router, params: { publicId: "spring" } });
        tryCompare(other, "reading", true);
        compare(viewButton(other, "Right to left"), null);
        compare(other.reader.rightToLeft, false);
    }

    function test_a_comic_has_nothing_of_words() {
        const said = [];
        const f = openComic(false, {}, { width: 700, height: 800 }), page = f.page;
        DesktopToasts.host = { notify: (text, kind) => said.push(text) };
        verify(!page.searchButton.visible);
        // Neither Return nor a finger that rests asks for words, and the finger still turns the page.
        keyClick(Qt.Key_Return);
        const touch = touchEvent(page.stage);
        touch.press(0, page.stage, 500, 400).commit();
        wait(700);
        for (const x of [450, 380, 300, 250]) touch.move(0, page.stage, x, 400).commit();
        touch.release(0, page.stage, 250, 400).commit();
        compare(page.reader.page, 2);
        mousePress(page.stage, 350, 400);
        mouseMove(page.stage, 400, 420);
        mouseRelease(page.stage, 400, 420);
        verify(page.reader.selection === null && page.reader.wordCursor === false);
        DesktopToasts.host = null;
        compare(said, []);

        page.parent.width = 1200;
        click(page.panelButton);
        compare(page.panel.tabs.count, 2);
        compare(screenReader.read(page.panel).name, "Pages and bookmarks");
        click(page.panel.tabs.itemAt(1));
        tryCompare(page.panel.content.message, "text", "No bookmarks yet. While you read, press the ribbon in the upper bar or the key B.");
        compare(f.server.requests.filter(request => /words|text|search/.test(request.path)).length, 0);
    }

    function test_the_bar_of_a_comic_has_its_number_and_its_story() {
        const newer = { publicId: "spring", kind: "comic", designation: { date: "2019-04-03", week: null, number: 13, year: 2019, name: "The Ferry" } };
        const f = openComic(false, {}, null, { next: newer }), page = f.page;
        compare(findChild(page, "readerTitle").text, "Sample Tales");
        compare(findChild(page, "readerIssue").text, "No. 12, 2019 · The Lighthouse");
        compare(page.title, "Sample Tales, No. 12, 2019");
        keyClick(Qt.Key_End);
        compare(page.nextIssueButton.text, "Next issue: No. 13, 2019");
    }

    function test_the_original_file_is_saved_under_its_own_kind() {
        const f = openComic(false);
        for (const [issue, name, filter] of [[f.page.issue, "Sample Tales, No. 12, 2019.cbz", "CBZ (*.cbz)"],
                                             [Object.assign({}, f.page.issue, { fileType: "pdf", fileName: "Harbour.pdf" }), "Harbour.pdf", "PDF (*.pdf)"]]) {
            IssueDownloads.ask(issue);
            compare(IssueDownloads.dialog.title, "Download the file");
            compare(IssueDownloads.dialog.nameFilters, [filter]);
            compare(IssueDownloads.dialog.defaultSuffix, issue.fileType);
            compare(decodeURIComponent(String(IssueDownloads.dialog.selectedFile)).split("/").pop(), name);
            IssueDownloads.dialog.close();
        }
    }

    /** Two chapters of a comic, the first one read. */
    function chapters() {
        const chapter = (id, number, reading) => issue(id, {
            publication: testCase.tales, kind: "comic", reading: reading, designation: { date: null, week: null, number: number, year: 2019, name: "Chapter " + number }
        });
        return [chapter("two", 2, { page: null, readAt: null }), chapter("one", 1, { page: null, readAt: "2026-10-02T00:00:00Z" })];
    }

    function test_the_issues_of_a_comic_begin_with_the_first_and_have_an_order_of_their_own() {
        const kept = twoTitles();
        kept.issues.garden = chapters();
        const f = connect(titleRoutes(kept)), page = openTitle(f, "garden");
        tryVerify(() => shownIssues(page) === "one,two");
        compare(page.orderBox.currentLabel, "Oldest first");
        const card = page.years.itemAt(0).cards.itemAt(0);
        compare([card.name, card.shownLines.join()], ["No. 1, 2019", "Chapter 1"]);
        page.orderBox.selectIndex(0);
        tryVerify(() => shownIssues(page) === "two,one");

        const magazine = openTitle(f, "harbour");
        compare(magazine.orderBox.currentLabel, "Newest first");
        magazine.orderBox.selectIndex(1);
        tryVerify(() => shownIssues(magazine) === "autumn,winter,new");
        compare(page.orderBox.currentLabel, "Newest first");
    }

    function test_the_number_and_the_story_of_a_comic_are_corrected() {
        const f = openDetails(Object.assign({ copies: testCase.copies }, testCase.comic), { "PATCH /api/admin/reading/issues/winter": issue("winter", testCase.comic) });
        compare(findChild(f.view, "issueDetailsIssue").text, "No. 12, 2019");
        const corrections = f.view.corrections;
        corrections.start("correct", f.view.issue);
        tryCompare(corrections.dialog, "opened", true);
        const fields = corrections.form.fields, labels = [];
        for (let index = 0; index < fields.count; ++index) labels.push(fields.itemAt(index).label);
        compare(labels, ["Name", "Number", "Year", "Date"]);
        const name = fields.itemAt(0), number = fields.itemAt(1), year = fields.itemAt(2);
        waitForPolish(testCase.Window.window);
        compare(name.width, corrections.form.width);
        verify(number.y > name.y && number.y === year.y && year.x > number.x);
        compare([name.text, number.text], ["The Lighthouse", "12"]);

        name.focusInput();
        type("The old Lighthouse ");
        compare(name.text, "The old Lighthouse ", "a space is not taken away while somebody types");
        compare(fields.itemAt(0), name);
        verify(name.input.activeFocus);
        number.focusInput();
        type("13");
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        compare(f.server.last("PATCH", "/api/admin/reading/issues/winter").body, { name: "The old Lighthouse", number: 13 });
    }

    function test_an_administrator_turns_a_title() {
        const f = openDetails(Object.assign({ copies: testCase.copies }, testCase.comic), { "PATCH /api/admin/reading/publications/tales": {} });
        const corrections = f.view.corrections;
        corrections.start("title", f.view.issue);
        tryCompare(corrections.dialog, "opened", true);
        const direction = value => findChild(corrections.form, "issueCorrectionDirection-" + value);
        tryVerify(() => direction("rightToLeft") !== null);
        verify(direction("leftToRight").selected && !corrections.saveButton.enabled);
        const right = screenReader.read(direction("rightToLeft"));
        compare([right.name, right.description], ["Right to left", "Reading direction"]);
        click(direction("rightToLeft"));
        verify(direction("rightToLeft").selected && !direction("leftToRight").selected);
        corrections.form.titleField.text = "";
        verify(!corrections.saveButton.enabled, "a title has a name");
        corrections.form.titleField.text = "Sample Tales";
        verify(corrections.saveButton.enabled);
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        compare(f.server.last("PATCH", "/api/admin/reading/publications/tales").body, { rightToLeft: true });

        corrections.start("title", f.view.issue);
        tryCompare(corrections.dialog, "opened", true);
        verify(direction("leftToRight").selected, "what was not saved is forgotten");
        corrections.form.titleField.text = "Tales";
        click(direction("rightToLeft"));
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        compare(f.server.last("PATCH", "/api/admin/reading/publications/tales").body, { title: "Tales", rightToLeft: true });
    }

    function test_a_comic_is_joined_with_comics_only() {
        const rows = [issue("winter", testCase.comic)].concat(chapters(), [issue("paper", { publication: testCase.tales })]);
        const f = openDetails(Object.assign({ copies: testCase.copies }, testCase.comic), { "GET /api/reading/publications/tales/issues": paged(rows) });
        const corrections = f.view.corrections;
        corrections.start("join", f.view.issue);
        tryVerify(() => corrections.form && findChild(corrections.form, "issueCorrectionChoice-two") !== null);
        compare(screenReader.read(findChild(corrections.form, "issueCorrectionChoice-two")).name, "No. 2, 2019, Chapter 2");
        compare(findChild(corrections.form, "issueCorrectionChoice-paper"), null);
        corrections.dialog.close();
        tryCompare(corrections.dialog, "visible", false);

        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/publications/tales/issues": paged([rows[0], rows[3]]) });
        corrections.start("join", f.view.issue);
        const message = "A comic and a magazine cannot be one issue, and this title has no other issue of the same kind.";
        tryVerify(() => corrections.form !== null && findChild(corrections.form, "issueCorrectionMessage")?.text === message);
        corrections.dialog.close();
        tryCompare(corrections.dialog, "visible", false);

        f.server.routes = Object.assign({}, f.server.routes, { "GET /api/reading/publications/tales/issues": paged([rows[0], rows[3]], { last_page: 2, total: 70 }) });
        corrections.start("join", f.view.issue);
        tryVerify(() => corrections.form !== null && findChild(corrections.form, "issueCorrectionMessage")?.text
            === "A comic and a magazine cannot be one issue, and this page has no issue of the same kind.");
    }

    function test_the_quick_search_and_the_review_show_the_story_of_a_comic() {
        const f = openShell(["publication"], "", { "GET /api/reading/issues": paged([issue("winter", testCase.comic)]),
            "GET /api/admin/reading/review": paged([{ issue: issue("winter", testCase.comic), copy: { publicId: "c1", path: "Sample Tales 012.cbz" }, reason: "incomplete" }]) });
        const spotlight = f.shell.spotlight;
        tryCompare(spotlight, "offersReading", true);
        keyClick(Qt.Key_K, Qt.ControlModifier);
        tryCompare(spotlight.input.input, "activeFocus", true);
        compare(spotlight.input.placeholderText, "Search albums, artists, songs, magazines, comics…");
        type("lighthouse");
        tryVerify(() => spotlight.rows.length > 0);
        compare(spotlight.rows[1].meta, "No. 12, 2019 · The Lighthouse");

        const section = create(reviewComponent, { client: f.client });
        tryCompare(section.rows, "count", 1);
        compare(section.entries[0].lines, ["Sample Tales", "No. 12, 2019 · The Lighthouse"]);
        compare(section.entries[0].reasonText, "Some of the file could not be read");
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
        compare(labels, ["Home", "All Titles,Books,Bookmarks", "Party rooms,Downloads"]);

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
