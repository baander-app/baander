import QtQuick
import QtQuick.Window
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** The pages of podcasts and the corrections, over the client core and a server of the test. */
TestCase {
    id: testCase
    name: "DesktopPodcasts"
    when: windowShown
    width: 1440
    height: 900

    ScreenReader { id: screenReader }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: serverComponent; FakeServer {} }
    Component { id: routerComponent; DesktopRouter {} }
    Component { id: homeComponent; PodcastsHomePage {} }
    Component { id: showsComponent; PodcastShowsPage {} }
    Component { id: showComponent; PodcastShowPage {} }
    Component { id: episodeComponent; PodcastEpisodePage {} }
    Component { id: showDetailsComponent; PodcastShowDetails { width: 336; height: 1400 } }
    Component { id: episodeDetailsComponent; PodcastEpisodeDetails { width: 336; height: 1400 } }
    Component { id: reviewComponent; PodcastReviewSection { width: 560 } }
    Component { id: searchComponent; SearchPage {} }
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

    readonly property var fresh: ({ position: null, finishedAt: null, speed: null, updatedAt: null })
    readonly property var finished: ({ position: null, finishedAt: "2026-12-29T10:00:00Z", speed: null, updatedAt: null })
    function at(milliseconds) { return { position: { file: "pier", offsetMs: milliseconds, timeMs: milliseconds }, finishedAt: null, speed: null, updatedAt: "2026-12-29T10:00:00Z" }; }

    function episode(id, over) {
        return Object.assign({
            publicId: id, title: "The Old Pier", show: { publicId: "talk", title: "Harbour Talk" }, publishedOn: "2026-12-28", year: 2026, season: 2, number: 7,
            durationMs: 3480000, coverUrl: null, libraryPublicId: "shelf", listening: testCase.fresh
        }, over || {});
    }

    function detail(id, over) {
        return Object.assign(episode(id), {
            description: "A walk to the pier.\n\nMore at https://baander.app/pier <b>today</b>.",
            chapters: [{ title: "Welcome", startMs: 0, endMs: 600000 }, { title: null, startMs: 600000, endMs: 1800000 }, { title: "Goodbye", startMs: 1800000, endMs: 3480000 }]
        }, over || {});
    }

    function administered(id, over) {
        return Object.assign(detail(id), { dateSource: "tag", guid: null, path: "Harbour Talk/s02e07.mp3", size: 1048576, condition: "readable", available: true, corrected: [] }, over || {});
    }

    function show(id, over) {
        return Object.assign({ publicId: id, title: "Harbour Talk", author: "Coast Radio", episodeCount: 1234, latestOn: "2026-12-28", coverUrl: null, libraryPublicId: "shelf" }, over || {});
    }

    function shown(id, over) {
        return Object.assign(show(id), { description: "Every week from the harbour.", choice: { oldestFirst: false, speed: null } }, over || {});
    }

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
        f.router.navigate(path || "/podcasts");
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
    function click(item, x, y, button) {
        waitForPolish(testCase.Window.window);
        mouseClick(item, x, y, button);
    }

    function type(text) { for (const letter of text) keyClick(letter); }

    function labelsOf(menu) { return menu.model.filter(entry => !entry.separator).map(entry => entry.label); }

    function selected(f) { return [f.host.contextPanel.details.kind, f.host.contextPanel.details.publicId]; }

    // ---- The lists ----

    readonly property var home: ({
        "GET /api/user/continue-listening/episodes": paged([
            Object.assign(episode("pier", { listening: at(1080000) }), { isNext: false }),
            Object.assign(episode("next", { title: "The Ferry" }), { isNext: true })]),
        "GET /api/podcasts/episodes": paged([episode("pier", { listening: at(1080000) }), episode("bell", { title: "The Bell", publishedOn: null, listening: testCase.finished })]),
        "GET /api/podcasts/shows": paged([show("talk"), show("tales", { title: "Night Tales", author: null, episodeCount: 1 })])
    })

    function test_the_home_page_goes_on_with_episodes_and_lists_the_newest() {
        const f = open(homeComponent, testCase.home);
        const page = f.page;
        tryCompare(page.startedCards.list, "count", 2);
        tryCompare(page.newestList.rows, "count", 2);
        tryCompare(page.shows.cards, "count", 2);
        waitForPolish(testCase.Window.window);
        compare(f.server.last("GET", "/api/podcasts/shows").query.sort, "latest_desc");

        const next = page.startedCards.list.itemAtIndex(1);
        compare(screenReader.read(page.startedCards.list.itemAtIndex(0)).name, "The Old Pier, Harbour Talk, 40 min left");
        compare(screenReader.read(next).name, "The Ferry, Harbour Talk, Up next, 58 min");
        compare(screenReader.read(next).description, "Play");
        mouseClick(next.cover);
        tryVerify(() => f.started.length === 1);
        compare([f.started[0].item, f.started[0].position], ["next", undefined]);
        mouseClick(next.nameText);
        compare(f.router.path, "/podcasts/episodes/next");
        f.router.back();

        const row = page.newestList.rows.itemAt(0);
        compare(screenReader.read(row).name, "The Old Pier, Harbour Talk · 28 Dec 2026, 40 min left");
        compare(screenReader.read(page.newestList.rows.itemAt(1)).name, "The Bell, Harbour Talk · 2026, Finished");
        mouseClick(row, row.width / 2, 8);
        compare(selected(f), ["podcastEpisode", "pier"]);
        verify(row.selected);
        compare(f.router.path, "/podcasts");
        keyClick(Qt.Key_Return);
        compare(f.router.path, "/podcasts/episodes/pier");
        f.router.back();
        mouseClick(row.playButton);
        tryVerify(() => f.started.length === 2);
        compare(f.started[1].item, "pier");
        mouseClick(row, row.width / 2, 8, Qt.RightButton);
        tryCompare(row.actions.menu, "opened", true);
        compare(labelsOf(row.actions.menu), ["Continue", "Open", "Open show", "Mark as finished", "Mark as not started", "Correct episode"]);
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Return);
        compare(f.router.path, "/podcasts/shows/talk");
        f.router.back();

        const show = page.shows.cards.itemAt(0);
        compare(screenReader.read(show).name, "Harbour Talk, Coast Radio, 1,234 episodes");
        show.forceActiveFocus();
        keyClick(Qt.Key_Return);
        compare(f.router.path, "/podcasts/shows/talk");
        f.router.back();
        page.shows.heading.link.activate();
        compare(f.router.route, "/podcasts/shows");
    }

    function test_a_home_page_without_episodes_says_how_they_arrive() {
        const f = open(homeComponent, { "GET /api/user/continue-listening/episodes": paged([]), "GET /api/podcasts/episodes": paged([]), "GET /api/podcasts/shows": paged([]) });
        tryCompare(f.page.newestState.emptyState, "visible", true);
        compare(f.page.newestState.emptyTitle, "No podcasts yet");
        verify(f.page.newestState.emptyDescription.endsWith("Bånder does not subscribe to podcasts itself."));
        verify(f.page.nothingStarted.visible);
        verify(!f.page.shows.visible);
    }

    function test_the_shows_are_searched_and_ordered_by_the_route() {
        const f = open(showsComponent, { "GET /api/podcasts/shows": paged([show("talk")]) }, "/podcasts/shows?sort=latest_desc");
        tryCompare(f.page.cards, "count", 1);
        compare(f.page.orderBox.currentLabel, "Newest episode");
        click(f.page.cards.itemAt(0).cover);
        compare(selected(f), ["podcastShow", "talk"]);
        change(f, { "GET /api/podcasts/shows": paged([]) });
        f.page.searchField.focusInput();
        type("ferry");
        keyClick(Qt.Key_Return);
        compare(f.router.route, "/podcasts/shows?q=ferry&sort=latest_desc");
        tryCompare(f.page.stateView, "emptyDescription", "No show has these words in its title or the name of its author.");
    }

    // ---- A show ----

    function openShow(over, routes) {
        const f = open(showComponent, Object.assign({
            "GET /api/podcasts/shows/talk": shown("talk", over),
            "GET /api/podcasts/shows/talk/episodes": paged([episode("pier"), episode("bonus", { title: "A Bonus", season: null, number: null }), episode("fog", { title: "Fog", season: 1, number: 12 })], { last_page: 25, total: 1234 }),
            "GET /api/user/settings": [{ key: "spoken_audio.speed_percent", value: 125, choice: 125, default: 100 }]
        }, routes || {}), "/podcasts/shows/talk", { params: { publicId: "talk" } });
        tryCompare(f.page.seasons, "count", 2);
        return f;
    }

    function test_a_show_lists_its_episodes_under_their_seasons() {
        const f = openShow();
        const page = f.page;
        compare(page.header.title, "Harbour Talk");
        compare(page.header.subtitle, "Coast Radio · 1,234 episodes");
        compare(page.seasons.itemAt(0).group.label, "Season 2");
        compare(page.seasons.itemAt(0).list.rows.count, 2);
        compare(screenReader.read(page.seasons.itemAt(0).list.rows.itemAt(0)).name, "The Old Pier, 28 Dec 2026 · Episode 7, 58 min");
        compare(screenReader.read(page.seasons.itemAt(1).list.rows.itemAt(0)).name, "Fog, 28 Dec 2026 · Episode 12, 58 min");
        page.pager.nextButton.activate();
        compare(f.router.route, "/podcasts/shows/talk?page=2");
        tryVerify(() => f.server.last("GET", "/api/podcasts/shows/talk/episodes").query.page === 2);
        compare(f.server.last("GET", "/api/podcasts/shows/talk/episodes").query.limit, 50);

        change(f, { "GET /api/podcasts/shows/talk/episodes": paged([]) });
        page.searchField.focusInput();
        type("ferry");
        keyClick(Qt.Key_Return);
        compare(f.router.route, "/podcasts/shows/talk?q=ferry");
        tryCompare(page.stateView, "emptyDescription", "No episode of this show has these words in its title.");
        page.detailsButton.activate();
        compare(selected(f), ["podcastShow", "talk"]);
    }

    function test_a_member_turns_a_show_around() {
        const f = openShow({}, { "PUT /api/podcasts/shows/talk/order": { oldestFirst: true, speed: null } });
        f.router.navigate("/podcasts/shows/talk?page=3");
        tryCompare(f.page.episodes, "page", 3);
        compare(f.page.orderBox.currentLabel, "Newest first");
        change(f, { "GET /api/podcasts/shows/talk": shown("talk", { choice: { oldestFirst: true, speed: null } }) });
        f.page.orderBox.optionSelected("oldest");
        tryCompare(f.page.orderBox, "currentLabel", "Oldest first");
        compare(f.server.last("PUT", "/api/podcasts/shows/talk/order").body, { oldestFirst: true });
        // Another order begins at its first page.
        compare(f.router.route, "/podcasts/shows/talk");
        tryCompare(f.page.episodes, "page", 1);

        change(f, { "PUT /api/podcasts/shows/talk/order": f.server.refusal(500, "") });
        f.page.orderBox.optionSelected("newest");
        tryVerify(() => f.host.toasts.length === 1);
        compare(f.host.toasts[0], "Could not change the order of the show. Try again.");
    }

    function test_a_show_has_a_speed_of_its_own_or_the_default_one() {
        const f = openShow({}, { "PUT /api/podcasts/shows/talk/speed": { oldestFirst: false, speed: 1.5 } });
        const speed = f.page.speed;
        tryCompare(speed, "text", "Speed: 1.25×");
        speed.activate();
        tryCompare(speed.panel, "opened", true);
        verify(!speed.resetButton.visible);
        change(f, { "GET /api/podcasts/shows/talk": shown("talk", { choice: { oldestFirst: false, speed: 1.5 } }) });
        speed.control.chosen(1.5);
        tryVerify(() => f.page.choice.speed === 1.5);
        compare(speed.text, "Speed: 1.5×");
        compare(f.server.last("PUT", "/api/podcasts/shows/talk/speed").body, { speed: 1.5 });
        compare(speed.resetButton.text, "Use the default speed, 1.25×");
        change(f, { "GET /api/podcasts/shows/talk": shown("talk") });
        speed.resetButton.activate();
        tryVerify(() => f.page.choice.speed === null);
        compare(speed.text, "Speed: 1.25×");
        compare(f.server.last("PUT", "/api/podcasts/shows/talk/speed").body, { speed: null });
    }

    function test_each_step_of_the_speed_counts_before_the_server_has_answered() {
        const f = openShow({}, { "PUT /api/podcasts/shows/talk/speed": { oldestFirst: false, speed: 1.35 } });
        const speed = f.page.speed;
        tryCompare(speed, "text", "Speed: 1.25×");
        speed.activate();
        tryCompare(speed.panel, "opened", true);
        const faster = findChild(speed.control, "speedFaster");
        faster.activate();
        compare(speed.text, "Speed: 1.3×");
        faster.activate();
        compare(speed.text, "Speed: 1.35×");
        change(f, { "GET /api/podcasts/shows/talk": shown("talk", { choice: { oldestFirst: false, speed: 1.35 } }) });
        tryVerify(() => f.page.choice.speed === 1.35);
        compare(f.server.calls("PUT", "/api/podcasts/shows/talk/speed").map(call => call.body.speed), [1.3, 1.35]);

        // What the server refuses is not shown.
        change(f, { "PUT /api/podcasts/shows/talk/speed": f.server.refusal(500, "") });
        faster.activate();
        compare(speed.text, "Speed: 1.4×");
        tryCompare(speed, "text", "Speed: 1.35×");
        compare(f.host.toasts, ["Could not change the speed of the show. Try again."]);
    }

    function test_a_show_that_is_gone_says_so() {
        const f = connect({}, "/podcasts/shows/talk");
        const gone = f.server.refusal(404, "Not found");
        f.server.routes = { "GET /api/podcasts/shows/talk": gone, "GET /api/podcasts/shows/talk/episodes": gone };
        const page = create(showComponent, { client: f.client, router: f.router, params: { publicId: "talk" } });
        tryCompare(page.stateView, "errorMessage", "This show is no longer in your libraries.");
        verify(!page.stateView.retryButton.visible);
        findChild(page, "showGoneLink").activate();
        compare(f.router.path, "/podcasts/shows");
    }

    // ---- An episode ----

    function openEpisode(over, size) {
        const f = connect({ "GET /api/podcasts/episodes/pier": detail("pier", over) }, "/podcasts/episodes/pier");
        const place = create(hostComponent, size || {});
        f.page = createTemporaryObject(episodeComponent, place, { client: f.client, router: f.router, controller: f.controller, auth: f.server.admin, params: { publicId: "pier" } });
        tryVerify(() => f.page.episode !== null);
        waitForPolish(testCase.Window.window);
        return f;
    }

    function test_an_episode_has_its_chapters_beside_its_notes() {
        const f = openEpisode({ listening: at(700000) });
        const page = f.page;
        compare(page.header.link.text, "Harbour Talk");
        compare(page.header.subtitle, "28 December 2026 · 46 min left");
        compare(page.playButton.text, "Continue");
        compare(page.actions.chapter, 1);
        compare(page.chapterList.list.count, 3);
        compare(page.notesArea.mapToItem(page, 0, 0).y, page.chapterList.mapToItem(page, 0, 0).y);
        verify(page.notesArea.mapToItem(page, 0, 0).x > page.chapterList.mapToItem(page, 0, 0).x + page.chapterList.width);
        click(page.chapterList.list.itemAtIndex(2));
        tryVerify(() => f.started.length === 1);
        compare([f.started[0].item, f.started[0].position], ["pier", 1800]);
        f.controller.nowPlaying = { kind: "spoken", id: "pier", playing: true, chapterIndex: 2 };
        compare(page.actions.chapter, 2);
        compare(page.playButton.text, "Pause");
        page.header.link.activate();
        compare(f.router.path, "/podcasts/shows/talk");
        page.detailsButton.activate();
        compare(selected(f), ["podcastEpisode", "pier"]);
    }

    function test_on_a_narrow_page_the_notes_begin_in_sight() {
        const chapters = Array.from({ length: 40 }, (_, index) => ({ title: "Part " + (index + 1), startMs: index * 60000, endMs: (index + 1) * 60000 }));
        const f = openEpisode({ chapters: chapters }, { width: 744, height: 548 });
        const chapterBottom = f.page.chapterList.mapToItem(f.page, 0, f.page.chapterList.height).y;
        const notesTop = f.page.notesArea.mapToItem(f.page, 0, 0).y;
        verify(notesTop > chapterBottom);
        verify(notesTop < 548 - 40);
        // Without chapters the notes have the whole page.
        const plain = openEpisode({ chapters: [], description: null }, { width: 744, height: 548 });
        verify(!plain.page.chapterList.visible);
        verify(findChild(plain.page, "episodeWithoutNotes").visible);
    }

    function test_notes_are_text_in_which_only_web_addresses_are_links() {
        const f = openEpisode();
        const notes = f.page.notes;
        compare(notes.addresses, ["https://baander.app/pier"]);
        compare(notes.label.text, "A walk to the pier.<br><br>More at <a href=\"0\">https://baander.app/pier</a> &lt;b&gt;today&lt;/b&gt;.");
        compare(screenReader.read(notes).name, "A walk to the pier.\n\nMore at https://baander.app/pier <b>today</b>.");
        notes.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryCompare(notes.menu, "opened", true);
        compare(labelsOf(notes.menu), ["https://baander.app/pier", "Copy text"]);
        keyClick(Qt.Key_Escape);
    }

    function test_a_click_on_a_link_opens_its_whole_address() {
        const f = openEpisode({ description: "https://baander.app/one\nhttps://baander.app/walk?from=pier&to=light&day=2" });
        const notes = f.page.notes;
        const opened = [];
        notes.opener = address => { opened.push(address); return true; };
        const line = notes.label.height / 2;
        mouseClick(notes.label, 20, line * 1.5);
        mouseClick(notes.label, 20, line * 0.5);
        compare(opened, ["https://baander.app/walk?from=pier&to=light&day=2", "https://baander.app/one"]);
        notes.menu.triggered("link-1");
        compare(opened[2], "https://baander.app/walk?from=pier&to=light&day=2");
    }

    // ---- The details ----

    function openDetails(component, routes, properties) {
        const f = connect(routes);
        f.view = create(component, Object.assign({ client: f.client }, properties));
        tryVerify(() => f.view.read.value !== null);
        f.paths = [];
        f.view.navigateRequested.connect(path => f.paths.push(path));
        return f;
    }

    function test_the_details_of_an_episode() {
        const f = openDetails(episodeDetailsComponent, {
            "GET /api/podcasts/episodes/pier": detail("pier", { listening: at(1080000) }), "PUT /api/podcasts/episodes/pier/finished": testCase.finished
        }, { episodeId: "pier" });
        const view = f.view;
        compare(findChild(view, "episodeFacts").text, "28 December 2026 · Season 2, episode 7 · 58 min · 40 min left");
        verify(!findChild(view, "detailsAdministration").visible);
        compare(f.server.reads("/api/admin/podcasts/episodes/pier"), 0);
        verify(view.notes.visible);
        view.showLink.links.itemAt(0).activate();
        view.pageLink.activate();
        compare(f.paths, ["/podcasts/shows/talk", "/podcasts/episodes/pier"]);
        // The page has the notes itself.
        f.router.navigate("/podcasts/episodes/pier");
        verify(!view.notes.visible);
        verify(!view.pageLink.visible);
        change(f, { "GET /api/podcasts/episodes/pier": detail("pier", { listening: testCase.finished }) });
        view.buttons.markRepeater.itemAt(0).activate();
        tryCompare(view.buttons.markRepeater, "count", 1);
        compare(f.server.last("PUT", "/api/podcasts/episodes/pier/finished").body.finished, true);
        compare(view.buttons.markRepeater.itemAt(0).text, "Mark as not finished");
    }

    function test_an_administrator_reads_that_a_date_is_uncertain() {
        const f = openDetails(episodeDetailsComponent, {
            "GET /api/podcasts/episodes/pier": detail("pier", { publishedOn: null }), "GET /api/admin/podcasts/episodes/pier": administered("pier", { dateSource: "file", publishedOn: null })
        }, { episodeId: "pier", isAdmin: true });
        tryCompare(findChild(f.view, "episodePath"), "text", "Harbour Talk/s02e07.mp3");
        compare(f.view.file.dateDoubt, "Uncertain date: only the time of the file tells it, which a copy changes.");
        compare(f.view.correctionButtons.buttons.itemAt(0).text, "Correct episode");
    }

    function test_the_details_of_a_show() {
        const f = openDetails(showDetailsComponent, {
            "GET /api/podcasts/shows/talk": shown("talk"), "GET /api/admin/podcasts/shows/talk": Object.assign(shown("talk"), { folder: "Harbour Talk", feedUrl: null, corrected: [] })
        }, { showId: "talk", isAdmin: true });
        compare(findChild(f.view, "showAuthor").text, "By Coast Radio");
        tryCompare(findChild(f.view, "showFolder"), "text", "Harbour Talk");
        f.view.pageLink.activate();
        compare(f.paths, ["/podcasts/shows/talk"]);
        compare(f.view.correctionButtons.buttons.count, 2);
    }

    // ---- Corrections ----

    function test_a_corrected_date_settles_a_review() {
        const uncertain = administered("pier", { dateSource: "file", publishedOn: null });
        const f = connect({
            "GET /api/admin/podcasts/review": paged([{ episode: uncertain, reason: "uncertain_date" }, { episode: administered("bell", { title: "The Bell", condition: "damaged" }), reason: "damaged" }]),
            "GET /api/admin/podcasts/episodes/pier": uncertain
        });
        const section = create(reviewComponent, { client: f.client });
        tryCompare(section.rows, "count", 2);
        compare(section.rows.itemAt(0).entry.reasonText, "Only the time of the file tells the date");
        // A file that does not play needs another file, and no correction.
        verify(!section.rows.itemAt(1).correctButton.visible);
        section.rows.itemAt(0).correctButton.activate();
        const corrections = section.corrections;
        tryCompare(corrections.dialog, "opened", true);
        const field = name => findChild(corrections.form, "correctionField-" + name);
        tryVerify(() => field("date") !== null);
        compare(field("date").text, "");
        verify(findChild(corrections.form, "episodeDateDoubt").visible);
        verify(!corrections.saveButton.enabled);
        field("date").focusInput();
        type("2026-13");
        compare(field("date").errorText, "Write the day as 2026-12-17.");
        field("date").focusInput();
        type("2026-12-27");
        verify(!findChild(corrections.form, "episodeDateDoubt").visible);
        field("number").focusInput();
        type("8");

        change(f, { "PATCH /api/admin/podcasts/episodes/pier": f.server.refusal(422, "The date lies in the future.") });
        keyClick(Qt.Key_Return);
        tryCompare(corrections, "refusal", "The date lies in the future.");
        change(f, { "PATCH /api/admin/podcasts/episodes/pier": administered("pier"), "GET /api/admin/podcasts/review": paged([]) });
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        compare(JSON.stringify(f.server.last("PATCH", "/api/admin/podcasts/episodes/pier").body), JSON.stringify({ date: "2026-12-27", number: 8 }));
        tryCompare(section.message, "text", "No podcast episode needs review.");
    }

    function test_a_show_is_corrected_and_gets_a_cover() {
        const f = openDetails(showDetailsComponent, {
            "GET /api/podcasts/shows/talk": shown("talk"), "GET /api/admin/podcasts/shows/talk": Object.assign(shown("talk"), { folder: "Harbour Talk" }),
            "PATCH /api/admin/podcasts/shows/talk": shown("talk"), "POST /api/admin/podcasts/shows/talk/cover": shown("talk")
        }, { showId: "talk", isAdmin: true });
        const corrections = f.view.corrections;
        f.view.correctionButtons.buttons.itemAt(0).activate();
        tryCompare(corrections.dialog, "opened", true);
        const field = name => findChild(corrections.form, "correctionField-" + name);
        tryVerify(() => field("author") !== null);
        tryCompare(field("title").input, "activeFocus", true);
        field("author").focusInput();
        keyClick(Qt.Key_Delete);
        field("description").area.selectAll();
        field("description").focusInput();
        type("Weekly");
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        compare(f.server.last("PATCH", "/api/admin/podcasts/shows/talk").body, { author: null, description: "Weekly" });

        f.view.correctionButtons.buttons.itemAt(1).activate();
        tryCompare(corrections.dialog, "opened", true);
        corrections.picture = Qt.resolvedUrl("cover.png");
        tryCompare(corrections.form.preview, "hasImage", true);
        corrections.saveButton.activate();
        tryCompare(corrections.dialog, "visible", false);
        compare(f.server.calls("POST", "/api/admin/podcasts/shows/talk/cover").length, 1);
    }

    // ---- Search ----

    function openSearch(types, path, over) {
        const f = connect(Object.assign({
            "GET /api/libraries": types.map(type => ({ publicId: type, name: type, type: type })),
            "GET /api/movies/search": {}, "GET /api/albums/": [], "GET /api/artists/": [], "GET /api/songs/": [],
            "GET /api/podcasts/shows": paged([show("talk")]), "GET /api/podcasts/episodes": paged([episode("pier")], { total: 60 })
        }, over || {}), path);
        f.page = create(searchComponent, { client: f.client, router: f.router, controller: f.controller, auth: f.server.admin });
        return f;
    }

    function test_the_general_search_finds_shows_and_episodes() {
        const f = openSearch(["music", "podcast"], "/search?q=pier&scope=all");
        const results = f.page.podcastResults;
        tryCompare(results.showCards, "count", 1);
        compare(results.episodes.rows.count, 1);
        compare(results.message.text, "These are the newest 1 of 60 episodes. Add a word to find fewer.");
        findChild(results, "searchAllShowsLink").activate();
        compare(f.router.route, "/podcasts/shows?q=pier");
    }

    function test_the_search_of_podcasts_leaves_the_music_out() {
        const f = openSearch(["music", "podcast"], "/search?q=ferry&scope=podcasts", { "GET /api/podcasts/shows": paged([]), "GET /api/podcasts/episodes": paged([]) });
        tryCompare(f.page.podcastResults.stateView.emptyState, "visible", true);
        compare(f.page.podcastResults.stateView.emptyDescription, "No podcasts for “ferry”.");
        compare(f.server.reads("/api/songs/"), 0);
        compare(f.page.scopeButton.text, "Podcasts · Switch to all");
    }

    // ---- The shell ----

    function openShell(types, path, over) {
        const f = connect(Object.assign({
            "GET /api/libraries": types.map(type => ({ publicId: type, name: type, type: type })),
            "GET /api/user/sidebar-config/music": { sections: [] }, "GET /api/user/sidebar-config/podcasts": { sections: [] },
            "GET /api/podcasts/shows/talk": shown("talk"), "GET /api/podcasts/shows/talk/episodes": paged([episode("pier")]), "GET /api/podcasts/episodes/pier": detail("pier")
        }, testCase.home, over || {}));
        f.shell = createTemporaryObject(shellComponent, create(hostComponent), { client: f.client });
        tryVerify(() => f.shell.routeView.currentScreen !== null);
        if (path) {
            f.shell.navigate(path);
            tryVerify(() => f.shell.routeView.currentScreen !== null && f.shell.routeView.currentMatch.path === path);
        }
        return f;
    }

    function test_the_open_panel_follows_the_pages_of_podcasts() {
        const f = openShell(["podcast"], "/podcasts");
        tryCompare(f.shell.routeView.currentScreen, "routeName", "podcasts.home");
        const labels = f.shell.sidebar.model.sectionsFor("podcasts").map(section => section.items.map(item => item.label).join());
        compare(labels, ["Home", "All Shows", "Party rooms,Downloads"]);
        const details = f.shell.contextPanel.details;
        f.shell.navigate("/podcasts/shows/talk");
        tryCompare(details, "kind", "podcastShow");
        f.shell.showContextTab("details");
        tryVerify(() => details.spokenDetails !== null && details.spokenDetails.show !== null);
        f.shell.navigate("/podcasts/episodes/pier");
        tryVerify(() => details.kind === "podcastEpisode" && details.spokenDetails !== null && details.spokenDetails.episode !== null);
        details.spokenDetails.showLink.links.itemAt(0).activate();
        compare(f.shell.router.path, "/podcasts/shows/talk");
    }

    function test_the_quick_search_opens_shows_and_episodes() {
        const f = openShell(["music", "podcast"], "", { "GET /api/albums/": [], "GET /api/artists/": [], "GET /api/songs/": [] });
        const spotlight = f.shell.spotlight;
        tryCompare(spotlight, "offersPodcasts", true);
        change(f, { "GET /api/podcasts/shows": paged([show("talk")]), "GET /api/podcasts/episodes": paged([episode("pier")]) });
        keyClick(Qt.Key_K, Qt.ControlModifier);
        tryCompare(spotlight, "opened", true);
        tryCompare(spotlight.input.input, "activeFocus", true);
        type("harbour");
        tryVerify(() => spotlight.rows.length > 0);
        compare(spotlight.rows.map(row => [row.label, row.meta].filter(part => part).join(", ")), ["Podcasts", "Harbour Talk, Show", "The Old Pier, Harbour Talk"]);
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Return);
        compare(f.shell.router.route, "/podcasts/episodes/pier");
    }
}
