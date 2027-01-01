import QtCore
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
    DesktopFiles { id: desktopFiles }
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
        DesktopTheme.textScale = 1;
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
        return Object.assign(show(id), { description: "Every week from the harbour.", choice: { oldestFirst: false, speed: null, notify: false } }, over || {});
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

    // ---- Subscriptions ----

    readonly property var nothing: ({
        "GET /api/user/continue-listening/episodes": paged([]), "GET /api/podcasts/episodes": paged([]), "GET /api/podcasts/shows": paged([])
    })
    readonly property var kept: ({ publicId: "shelf", name: "Podcasts" })

    function subscriptions(maySubscribe, libraries) {
        return { "GET /api/podcasts/subscriptions": { maySubscribe: maySubscribe, libraries: libraries, subscriptions: [] } };
    }

    function test_a_home_page_without_episodes_says_how_they_come_data() {
        return [
            { tag: "to whom may subscribe", may: true, libraries: [testCase.kept], administers: false, text: "Subscribe to a podcast with its address.", button: "Subscribe" },
            { tag: "to a guest", may: false, libraries: [testCase.kept], administers: false, text: "Your account may not subscribe to podcasts.", button: "" },
            { tag: "to an administrator without a library", may: true, libraries: [], administers: true, text: "Subscribing needs a podcast library that Bånder keeps itself.", button: "Create a library" },
            { tag: "to others without a library", may: true, libraries: [], administers: false, text: "An administrator can create a podcast library that Bånder keeps itself.", button: "" }
        ];
    }

    function test_a_home_page_without_episodes_says_how_they_come(data) {
        const f = open(homeComponent, Object.assign({}, testCase.nothing, subscriptions(data.may, data.libraries)), "/podcasts", data.administers ? {} : { auth: null });
        tryCompare(f.page.newestState.emptyState, "visible", true);
        compare(f.page.newestState.emptyTitle, "No podcasts yet");
        tryCompare(f.page.newestState, "emptyDescription", data.text);
        compare(f.page.subscribeButton.visible, data.button === "Subscribe");
        compare(f.page.newestState.emptyState.actionText, data.button);
        compare(f.page.newestState.emptyState.actionButton.visible, data.button.length > 0);
        verify(f.page.nothingStarted.visible);
        verify(!f.page.shows.visible);
        if (data.button.length === 0) return;
        f.page.newestState.emptyState.actionButton.forceActiveFocus();
        keyClick(Qt.Key_Return);
        if (data.button !== "Subscribe") return compare(f.router.route, "/admin/library");
        tryCompare(f.page.subscribing.dialog, "opened", true);
        keyClick(Qt.Key_Escape);
        tryCompare(f.page.subscribing.dialog, "visible", false);
        // The focus is back at the button that opened it.
        tryCompare(f.page.newestState.emptyState.actionButton, "activeFocus", true);
    }

    function test_a_member_subscribes_with_an_address() {
        const f = open(homeComponent, Object.assign({}, testCase.home, subscriptions(true, [testCase.kept])), "/podcasts", { auth: null });
        const button = f.page.subscribeButton, subscribing = f.page.subscribing, dialog = subscribing.dialog;
        tryCompare(button, "visible", true);
        compare([screenReader.read(button).name, button.iconName], ["Subscribe", ""]);
        button.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryCompare(dialog, "opened", true);
        compare(screenReader.read(dialog.frame).name, "Subscribe to a podcast");
        compare(dialog.bodyText.text, "Everybody who can open Podcasts will see this podcast.");
        const field = subscribing.addressField;
        tryCompare(field.input, "activeFocus", true);
        compare(screenReader.read(field.input).name, "Address of the podcast");
        verify(!subscribing.libraryBox.visible);
        verify(!dialog.saveButton.enabled);

        // Escape leads back to the button, and the next time the field is empty.
        type("x");
        keyClick(Qt.Key_Escape);
        tryCompare(dialog, "visible", false);
        tryCompare(button, "activeFocus", true);
        keyClick(Qt.Key_Return);
        tryCompare(dialog, "opened", true);
        tryVerify(() => subscribing.addressField !== null && subscribing.addressField.input.activeFocus);
        compare(subscribing.addressField.text, "");

        // A refusal stands at the field, which keeps what was typed.
        const path = "/api/podcasts/subscriptions";
        change(f, { ["POST " + path]: f.server.refusal(422, "There is no podcast at this address. Look for a link named RSS on its page.") });
        f.server.slow = [path];
        type("https://baander.app");
        screenReader.spoken();
        keyClick(Qt.Key_Return);
        tryCompare(subscribing, "saving", true);
        compare(dialog.saveButton.text, "Subscribing…");
        // A second press asks nothing more.
        keyClick(Qt.Key_Return);
        f.server.release();
        tryCompare(subscribing.addressField, "errorText", "There is no podcast at this address. Look for a link named RSS on its page.");
        compare(f.server.calls("POST", path).length, 1);
        compare(subscribing.addressField.text, "https://baander.app");
        wait(0);
        verify(screenReader.spoken().includes("There is no podcast at this address. Look for a link named RSS on its page."));
        verify(subscribing.addressField.input.activeFocus);
        verify(dialog.opened);

        change(f, { ["POST " + path]: { show: "harbour" } });
        const reads = f.server.reads("/api/podcasts/shows");
        type("https://podcasts.baander.app/harbour.xml");
        dialog.saveButton.activate();
        tryCompare(dialog, "visible", false);
        compare(f.server.last("POST", path).body, { address: "https://podcasts.baander.app/harbour.xml", library: "shelf" });
        compare(f.router.route, "/podcasts/shows/harbour");
        verify(f.server.reads("/api/podcasts/shows") > reads);
    }

    function test_a_member_with_several_libraries_chooses_one() {
        const f = open(showsComponent, Object.assign({}, testCase.home, subscriptions(true, [testCase.kept, { publicId: "kids", name: "Children" }]), {
            "POST /api/podcasts/subscriptions": { show: "harbour" }
        }), "/podcasts/shows");
        tryCompare(f.page.actionButton, "visible", true);
        compare(f.page.actionButton.text, "Subscribe");
        f.page.actionButton.activate();
        const subscribing = f.page.subscribing;
        tryCompare(subscribing.dialog, "opened", true);
        tryVerify(() => subscribing.libraryBox.visible);
        compare(screenReader.read(subscribing.libraryBox).name, "Library");
        compare(subscribing.libraryBox.currentLabel, "Podcasts");
        subscribing.libraryBox.optionSelected("kids");
        compare(subscribing.dialog.bodyText.text, "Everybody who can open Children will see this podcast.");
        subscribing.addressField.focusInput();
        type("https://podcasts.baander.app/tales.xml");
        keyClick(Qt.Key_Return);
        tryCompare(subscribing.dialog, "visible", false);
        compare(f.server.last("POST", "/api/podcasts/subscriptions").body.library, "kids");
    }

    // ---- Lists from other apps ----

    readonly property string listPath: "/api/podcasts/subscriptions/list"
    /** Any file will do, because only the server reads it. */
    readonly property url listFile: Qt.resolvedUrl("FakeServer.qml")

    /** The member's subscriptions with what is left of a list; the names in `refused` could not be added. */
    function following(waiting, refused, over) {
        return { "GET /api/podcasts/subscriptions": Object.assign({
            maySubscribe: true, libraries: [testCase.kept], subscriptions: [],
            list: { waiting: waiting, refused: refused.map(name => ({ name: name, address: "https://key@baander.app/" + name, message: "Nothing answered at this address." })) }
        }, over || {}) };
    }

    function openFollowing(component, waiting, refused, over) {
        const f = open(component, Object.assign({}, testCase.home, following(waiting, refused, over)), component === showsComponent ? "/podcasts/shows" : "/podcasts",
            { auth: null });
        tryCompare(f.page.subscribing, "offered", true);
        return f;
    }

    /** The server has come further, and tells of it. */
    function goOn(f, waiting, refused, over) {
        change(f, following(waiting, refused, over));
        f.client.change(["catalog"]);
    }

    /** The platform of the tests has no window manager, which would give the focus back to the window. */
    function cancel(chooser) {
        chooser.close();
        testCase.Window.window.requestActivate();
        tryCompare(testCase.Window.window, "active", true);
    }

    function choose(dialog, file) {
        dialog.selectedFile = file;
        dialog.accepted();
    }

    function test_a_member_brings_the_list_of_another_app() {
        const f = openFollowing(homeComponent, 0, [], { libraries: [testCase.kept, { publicId: "kids", name: "Children" }] });
        const button = f.page.subscribeButton, subscribing = f.page.subscribing, dialog = subscribing.dialog;
        tryCompare(f.page.listLines, "height", 0);
        button.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryVerify(() => subscribing.addressField !== null && subscribing.addressField.input.activeFocus);
        type("https://baander.app");
        subscribing.libraryBox.optionSelected("kids");
        keyClick(Qt.Key_Tab);
        keyClick(Qt.Key_Tab);
        const bring = subscribing.bringButton;
        verify(bring.activeFocus);
        compare(screenReader.read(bring).name, "Bring a list");
        keyClick(Qt.Key_Return);
        tryCompare(subscribing.listDialog, "visible", true);
        compare(subscribing.listDialog.nameFilters[0], "Podcast lists (*.opml *.xml)");
        cancel(subscribing.listDialog);

        // While the file is on its way nothing else is sent, and the dialog stays.
        change(f, { ["POST " + testCase.listPath]: f.server.refusal(422, "This is no list of podcasts. Look for an export as OPML in the other app.") });
        f.server.slow = [testCase.listPath];
        screenReader.spoken();
        choose(subscribing.listDialog, testCase.listFile);
        choose(subscribing.listDialog, testCase.listFile);
        tryCompare(bring, "text", "Bringing…");
        tryVerify(() => f.server.calls("POST", testCase.listPath).length === 1);
        compare([bring.enabled, dialog.saveButton.enabled, dialog.cancelButton.enabled, subscribing.libraryBox.enabled], [false, false, false, false]);
        compare(dialog.saveButton.text, "Subscribe");
        keyClick(Qt.Key_Escape);
        subscribing.addressField.focusInput();
        keyClick(Qt.Key_Return);
        keyClick(Qt.Key_Escape);
        mouseClick(testCase.Window.window.contentItem, 4, 4);
        verify(dialog.opened);
        verify(screenReader.spoken().includes("Bringing…"));
        const sent = f.server.last("POST", testCase.listPath);
        compare(sent.query.library, "kids");
        compare(sent.body.text, desktopFiles.readText(testCase.listFile, 1048576).text);

        f.server.release();
        tryCompare(subscribing.listRefusalText, "text", "This is no list of podcasts. Look for an export as OPML in the other app.");
        verify(subscribing.listRefusalText.visible);
        tryVerify(() => subscribing.listRefusalText.y > bring.y);
        compare(subscribing.addressField.errorText, "");
        tryCompare(bring, "activeFocus", true);
        compare(bring.text, "Bring a list");
        wait(0);
        verify(screenReader.spoken().includes(subscribing.listRefusalText.text));
        compare(f.server.calls("POST", testCase.listPath).length, 1);
        compare(f.server.calls("POST", "/api/podcasts/subscriptions").length, 0);

        change(f, Object.assign({ ["POST " + testCase.listPath]: { found: 32, known: 0, added: 32 } }, following(32, [])));
        choose(subscribing.listDialog, testCase.listFile);
        tryCompare(dialog, "visible", false);
        compare(f.host.toasts, ["Bånder adds 32 podcasts, which takes about 4 minutes. You need not wait here."]);
        compare(f.router.route, "/podcasts");
        tryCompare(button, "activeFocus", true);
        tryCompare(f.page.listLines.waitingLine, "text", "32 podcasts of your list are still to come.");

        // The next time nothing is left of the refusal.
        keyClick(Qt.Key_Return);
        tryCompare(dialog, "opened", true);
        compare(subscribing.listRefusalText.text, "");
        keyClick(Qt.Key_Escape);
        tryCompare(dialog, "visible", false);
    }

    function test_a_file_that_cannot_be_read_is_not_sent() {
        const f = openFollowing(homeComponent, 0, []);
        f.page.subscribing.start();
        tryCompare(f.page.subscribing.dialog, "opened", true);
        f.page.subscribing.bring("file:///nowhere/podcasts.opml");
        tryCompare(f.page.subscribing.listRefusalText, "text", "This file is empty or cannot be read.");
        verify(f.page.subscribing.bringButton.enabled);
        compare(f.server.calls("POST", testCase.listPath).length, 0);
        keyClick(Qt.Key_Escape);
        tryCompare(f.page.subscribing.dialog, "visible", false);
    }

    function test_the_pages_say_how_far_a_list_is_data() {
        return [{ tag: "home", component: homeComponent }, { tag: "all shows", component: showsComponent }];
    }

    function test_the_pages_say_how_far_a_list_is(data) {
        const f = openFollowing(data.component, 32, []);
        const lines = f.page.listLines, stop = lines.waitingLine.button, show = lines.refusedLine.button;
        const subscribe = f.page.subscribeButton || f.page.actionButton;
        tryCompare(lines.waitingLine.label, "text", "32 podcasts of your list are still to come.");
        verify(!lines.refusedLine.button.visible);
        compare([screenReader.read(stop).name, screenReader.read(stop).description], ["Stop", "Ends what is still to come of your list"]);
        // A reader hears the numbers when a line comes or goes, and not with each podcast.
        wait(0);
        verify(screenReader.spoken().includes("32 podcasts of your list are still to come."));
        goOn(f, 31, []);
        tryCompare(lines.waitingLine, "text", "31 podcasts of your list are still to come.");
        wait(0);
        compare(screenReader.spoken(), []);
        goOn(f, 30, ["Night Tales"]);
        tryCompare(lines.refusedLine, "text", "1 podcast of your list could not be added.");
        wait(0);
        compare(screenReader.spoken(), ["30 podcasts of your list are still to come. 1 podcast of your list could not be added."]);
        compare(show.text, "Show it");
        goOn(f, 29, ["Night Tales", "The Bell"]);
        tryCompare(show, "text", "Show them");
        wait(0);
        compare(screenReader.spoken(), []);

        // Each button is a stop of its own.
        subscribe.forceActiveFocus();
        keyClick(Qt.Key_Tab);
        verify(stop.activeFocus);
        keyClick(Qt.Key_Tab);
        verify(show.activeFocus);
        keyClick(Qt.Key_Backtab);

        // Two presses ask once. A refusal is told, and leaves the button as it was.
        const path = testCase.listPath + "/waiting";
        change(f, { ["DELETE " + path]: f.server.refusal(500, "") });
        f.server.slow = [path];
        keyClick(Qt.Key_Return);
        keyClick(Qt.Key_Return);
        tryVerify(() => f.server.calls("DELETE", path).length === 1);
        f.server.release();
        tryVerify(() => f.host.toasts.length === 1);
        compare(f.host.toasts[0], "The rest of the list could not be stopped. Try again.");
        compare(f.server.calls("DELETE", path).length, 1);
        change(f, Object.assign({ ["DELETE " + path]: null }, following(0, ["Night Tales", "The Bell"])));
        keyClick(Qt.Key_Return);
        tryCompare(stop, "visible", false);
        compare(f.server.calls("DELETE", path).length, 2);
        tryCompare(subscribe, "activeFocus", true);
        wait(0);
        compare(screenReader.spoken(), ["2 podcasts of your list could not be added."]);
    }

    function test_the_podcasts_that_could_not_be_added_are_listed_until_the_note_is_removed() {
        const f = openFollowing(homeComponent, 2, ["Night Tales", "The Bell"]);
        const lines = f.page.listLines, show = lines.refusedLine.button, dialog = lines.dialog;
        tryCompare(show, "visible", true);
        show.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryCompare(dialog, "opened", true);
        compare(screenReader.read(dialog.frame).name, "Podcasts that could not be added");
        const list = findChild(dialog.contentItem, "refusedPodcasts");
        compare(list.count, 2);
        tryCompare(list, "height", list.contentHeight);
        compare(screenReader.read(list).name, "Podcasts that could not be added");
        tryVerify(() => list.itemAtIndex(0).activeFocus);
        // The address can hold the key of the member.
        compare(screenReader.read(list.itemAtIndex(0)).name, "Night Tales. Nothing answered at this address.");
        keyClick(Qt.Key_Down);
        verify(list.itemAtIndex(1).activeFocus);
        // Return is for the buttons.
        keyClick(Qt.Key_Return);
        verify(dialog.opened);

        // One more comes while the list is read, which stays at its place.
        goOn(f, 1, ["Night Tales", "The Bell", "Fog"]);
        tryCompare(list, "count", 3);
        verify(list.itemAtIndex(1).activeFocus);
        keyClick(Qt.Key_Tab);
        compare(dialog.alternativeButton.text, "Remove this note");
        verify(dialog.alternativeButton.activeFocus);
        keyClick(Qt.Key_Tab);
        compare(dialog.confirmButton.text, "Close");
        keyClick(Qt.Key_Return);
        tryCompare(dialog, "visible", false);
        tryCompare(show, "activeFocus", true);
        const path = testCase.listPath + "/refused";
        compare(f.server.calls("DELETE", path).length, 0);

        keyClick(Qt.Key_Return);
        tryCompare(dialog, "opened", true);
        change(f, following(0, []));
        dialog.alternativeButton.activate();
        tryCompare(dialog, "visible", false);
        tryVerify(() => f.server.calls("DELETE", path).length === 1);
        tryCompare(show, "visible", false);
        tryCompare(f.page.subscribeButton, "activeFocus", true);
        tryCompare(lines, "height", 0);
    }

    function test_the_list_of_those_not_added_closes_when_another_device_removes_the_note() {
        const f = openFollowing(showsComponent, 0, ["Night Tales"]);
        const lines = f.page.listLines;
        tryCompare(lines.refusedLine.button, "visible", true);
        lines.refusedLine.button.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryCompare(lines.dialog, "opened", true);
        goOn(f, 0, []);
        tryCompare(lines.dialog, "visible", false);
        tryCompare(f.page.actionButton, "activeFocus", true);
    }

    function test_many_that_could_not_be_added_fit_in_a_low_window() {
        const window = testCase.Window.window, before = [window.width, window.height];
        window.width = 480;
        window.height = 420;
        const names = Array.from({ length: 300 }, (_, i) => i % 3 === 0 ? "A name that is longer than one line of this narrow dialog, number " + i : "Podcast " + i);
        const f = openFollowing(homeComponent, 0, names);
        tryCompare(f.page.listLines.refusedLine, "text", "300 podcasts of your list could not be added.");
        f.page.listLines.refusedLine.button.activate();
        const dialog = f.page.listLines.dialog;
        tryCompare(dialog, "opened", true);
        const list = findChild(dialog.contentItem, "refusedPodcasts");
        tryVerify(() => list.itemAtIndex(0) !== null && list.itemAtIndex(0).activeFocus);
        verify(dialog.bodyColumn.height <= dialog.contentItem.height, "the buttons are in sight");
        verify(list.itemAtIndex(0).height > list.itemAtIndex(1).height);
        keyClick(Qt.Key_End);
        tryVerify(() => list.itemAtIndex(299) !== null && list.itemAtIndex(299).activeFocus);
        keyClick(Qt.Key_Escape);
        tryCompare(dialog, "visible", false);
        [window.width, window.height] = before;
    }

    function test_an_empty_page_keeps_its_button_beside_the_line_until_a_podcast_comes_data() {
        return [{ tag: "after the dialog", during: false }, { tag: "during the dialog", during: true }];
    }

    function test_an_empty_page_keeps_its_button_beside_the_line_until_a_podcast_comes(data) {
        const f = open(homeComponent, Object.assign({}, testCase.nothing, following(3, [])), "/podcasts", { auth: null });
        const button = f.page.newestState.emptyState.actionButton;
        tryCompare(f.page.listLines.waitingLine, "text", "3 podcasts of your list are still to come.");
        tryCompare(button, "visible", true);
        compare(f.page.newestState.emptyState.description, "Subscribe to a podcast with its address.");
        button.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryCompare(f.page.subscribing.dialog, "opened", true);
        const comes = () => {
            change(f, testCase.home);
            goOn(f, 2, []);
            f.client.change(["activity"]);
            tryCompare(button, "visible", false);
        };
        if (data.during) comes();
        keyClick(Qt.Key_Escape);
        tryCompare(f.page.subscribing.dialog, "visible", false);
        if (!data.during) {
            tryCompare(button, "activeFocus", true);
            comes();
        }
        tryCompare(f.page.subscribeButton, "activeFocus", true);
    }

    function test_a_member_saves_their_subscriptions_for_another_app() {
        const f = openFollowing(showsComponent, 0, [], { subscriptions: [{ show: "talk" }] });
        const page = f.page, button = page.sideActionButton, text = "<opml version=\"2.0\"><body><outline text=\"Blæst &amp; bølger\"/></body></opml>\n";
        page.files = desktopFiles;
        tryCompare(button, "text", "Save my subscriptions");
        compare([button.visible, button.variant, button.iconName], [true, "secondary", ""]);
        change(f, { ["GET " + testCase.listPath]: f.server.refusal(500, "") });
        button.activate();
        tryVerify(() => f.host.toasts.length === 1);
        compare(f.host.toasts[0], "Your subscriptions could not be saved. Try again.");
        verify(!page.exportDialog.visible);

        change(f, { ["GET " + testCase.listPath]: { ok: true, status: 200, text: text } });
        button.activate();
        button.activate();
        tryCompare(page.exportDialog, "visible", true);
        button.activate();
        compare(f.server.reads(testCase.listPath), 2);
        compare(String(page.exportDialog.selectedFile).split("/").pop(), "podcasts.opml");
        cancel(page.exportDialog);
        const file = StandardPaths.writableLocation(StandardPaths.TempLocation) + "/baander-podcasts-test.opml";
        choose(page.exportDialog, file);
        compare(f.host.toasts[1], "Saved baander-podcasts-test.opml.");
        compare(desktopFiles.readText(file, 1024).text, text);
        page.saveList("file:///nowhere/podcasts.opml");
        compare(f.host.toasts[2], "Your subscriptions could not be saved. Try again.");

        // Without a subscription there is nothing to save.
        goOn(f, 0, []);
        tryCompare(button, "visible", false);
    }

    function test_the_page_of_a_show_ends_its_subscription_after_a_question() {
        const since = new Date().getFullYear() + "-01-01T12:00:00+00:00";
        const f = openShow({ feed: { isOwn: true, unansweredSince: since } }, subscriptions(true, [testCase.kept]), { auth: null });
        const page = f.page;
        verify(page.unansweredText.visible);
        // The words for the day are those of this computer.
        verify(/^Not reached since \D*1\D*$/.test(page.unansweredText.text), page.unansweredText.text);
        page.menuButton.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryCompare(page.menu, "opened", true);
        compare(labelsOf(page.menu), ["End subscription"]);
        keyClick(Qt.Key_Return);
        const dialog = page.ending.dialog;
        tryCompare(dialog, "opened", true);
        compare(dialog.title, "End the subscription to Harbour Talk?");
        compare(dialog.message, "The podcast goes for everybody who can open Podcasts, with its episodes, their files and everybody's places in them.");
        compare([dialog.cancelButton.text, dialog.confirmButton.text], ["Keep it", "End subscription"]);
        // The safe answer has the focus.
        tryCompare(dialog.cancelButton, "activeFocus", true);
        keyClick(Qt.Key_Return);
        tryCompare(dialog, "visible", false);
        tryCompare(page.menuButton, "activeFocus", true);
        const path = "/api/podcasts/shows/talk/subscription";
        compare(f.server.calls("DELETE", path).length, 0);

        change(f, { ["DELETE " + path]: f.server.refusal(422, "Somebody else subscribed to this podcast. They or an administrator can end it.") });
        page.ending.start(page.podcast);
        tryCompare(dialog, "opened", true);
        dialog.confirmButton.activate();
        tryVerify(() => f.host.toasts.length === 1);
        compare(f.host.toasts[0], "Somebody else subscribed to this podcast. They or an administrator can end it.");
        compare(f.router.path, "/podcasts/shows/talk");

        change(f, { ["DELETE " + path]: null });
        page.ending.start(page.podcast);
        tryCompare(dialog, "opened", true);
        dialog.confirmButton.activate();
        tryCompare(f.router, "path", "/podcasts");
    }

    function test_only_who_subscribed_and_administrators_may_end_a_subscription() {
        const others = { feed: { isOwn: false, unansweredSince: null } };
        const member = openShow(others, {}, { auth: null });
        verify(!member.page.menuButton.visible);
        verify(!member.page.unansweredText.visible);
        member.page.destroy();
        const administrator = openShow(others);
        verify(administrator.page.menuButton.visible);
        compare(labelsOf(administrator.page.menu), ["Correct details", "Choose cover", "End subscription"]);
        administrator.page.destroy();
        // A show from a folder has no subscription.
        compare(labelsOf(openShow({ feed: null }).page.menu), ["Correct details", "Choose cover"]);
    }

    function test_an_episode_without_a_known_length_shows_none() {
        const f = open(homeComponent, Object.assign({}, testCase.home, {
            "GET /api/podcasts/episodes": paged([episode("pier", { durationMs: null, hasFile: false })])
        }));
        tryCompare(f.page.newestList.rows, "count", 1);
        compare(screenReader.read(f.page.newestList.rows.itemAt(0)).name, "The Old Pier, Harbour Talk · 28 Dec 2026");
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

    function openShow(over, routes, properties) {
        const f = open(showComponent, Object.assign({
            "GET /api/podcasts/shows/talk": shown("talk", over),
            "GET /api/podcasts/shows/talk/episodes": paged([episode("pier"), episode("bonus", { title: "A Bonus", season: null, number: null }), episode("fog", { title: "Fog", season: 1, number: 12 })], { last_page: 25, total: 1234 }),
            "GET /api/user/settings": [{ key: "spoken_audio.speed_percent", value: 125, choice: 125, default: 100 }]
        }, routes || {}), "/podcasts/shows/talk", Object.assign({ params: { publicId: "talk" } }, properties || {}));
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

    // ---- Messages about new episodes ----

    readonly property string messagesPath: "/api/podcasts/shows/talk/messages"

    /** What the server answers once it has this choice. */
    function notifying(notify) {
        const choice = { oldestFirst: false, speed: null, notify: notify };
        return { "GET /api/podcasts/shows/talk": shown("talk", { choice: choice }), ["PUT " + testCase.messagesPath]: choice };
    }

    function isOn(toggle) { return screenReader.read(toggle).states.includes("checked"); }

    function test_a_member_asks_to_be_told_of_new_episodes() {
        const f = openShow();
        const toggle = f.page.messagesSwitch;
        compare([screenReader.read(toggle).role, screenReader.read(toggle).name], ["Switch", "Tell me about new episodes"]);
        verify(!isOn(toggle));
        f.page.speed.forceActiveFocus();
        keyClick(Qt.Key_Tab);
        verify(toggle.activeFocus);
        change(f, notifying(true));
        f.server.slow = [testCase.messagesPath];
        keyClick(Qt.Key_Space);
        // It does not wait for the server.
        verify(isOn(toggle));
        tryVerify(() => f.server.last("PUT", testCase.messagesPath) !== null);
        compare(f.server.last("PUT", testCase.messagesPath).body, { notify: true });
        f.server.release();
        tryVerify(() => f.page.choice.notify === true);
        verify(isOn(toggle));
        verify(toggle.activeFocus);
        compare(f.host.toasts, []);

        // Another device turns it off.
        change(f, notifying(false));
        f.client.change(["activity"]);
        tryVerify(() => !isOn(toggle));

        click(toggle.label);
        verify(isOn(toggle));
    }

    function test_two_quick_presses_leave_the_messages_as_they_were() {
        const f = openShow({}, notifying(false));
        const toggle = f.page.messagesSwitch;
        f.server.slow = [testCase.messagesPath];
        toggle.forceActiveFocus();
        keyClick(Qt.Key_Return);
        keyClick(Qt.Key_Return);
        verify(!isOn(toggle));
        const reads = f.server.reads("/api/podcasts/shows/talk");
        tryVerify(() => f.server.last("PUT", testCase.messagesPath) !== null);
        f.server.release();
        tryVerify(() => f.server.reads("/api/podcasts/shows/talk") > reads);
        tryCompare(f.page, "settled", true);
        compare(f.server.calls("PUT", testCase.messagesPath).map(call => call.body.notify), [true, false]);
        verify(!isOn(toggle));
        compare(f.host.toasts, []);
    }

    function test_the_switch_goes_back_when_the_messages_cannot_be_saved() {
        const f = openShow();
        change(f, { ["PUT " + testCase.messagesPath]: f.server.refusal(500, "") });
        const toggle = f.page.messagesSwitch;
        f.server.slow = [testCase.messagesPath];
        click(toggle);
        verify(isOn(toggle));
        tryVerify(() => f.server.last("PUT", testCase.messagesPath) !== null);
        f.server.release();
        tryVerify(() => !isOn(toggle));
        tryCompare(f.host, "toasts", ["Could not change the notifications of the show. Try again."]);
    }

    function test_the_switch_shows_what_the_server_has_after_a_change_elsewhere() {
        const f = openShow({}, { ["PUT " + testCase.messagesPath]: { oldestFirst: false, speed: null, notify: true } });
        const toggle = f.page.messagesSwitch;
        const reads = f.server.reads("/api/podcasts/shows/talk");
        // Another device turns the messages off again before the show is read.
        click(toggle);
        tryVerify(() => f.server.reads("/api/podcasts/shows/talk") > reads);
        tryCompare(f.page, "settled", true);
        verify(!isOn(toggle));
    }

    function test_the_switch_keeps_its_label_in_a_narrow_window_data() {
        return [{ tag: "text as it is", scale: 1 }, { tag: "the largest text", scale: 1.3 }];
    }

    function test_the_switch_keeps_its_label_in_a_narrow_window(data) {
        DesktopTheme.textScale = data.scale;
        const f = openShow();
        const place = create(hostComponent, { width: 600, height: 480 });
        f.page.parent = place;
        waitForPolish(testCase.Window.window);
        const toggle = f.page.messagesSwitch;
        verify(!toggle.label.truncated);
        const end = toggle.mapToItem(f.page, toggle.width, 0);
        verify(end.x <= f.page.width - DesktopTheme.layout.pageMargin, "ends at " + end.x);
        const speedEnd = f.page.speed.mapToItem(f.page, f.page.speed.width, f.page.speed.height);
        const start = toggle.mapToItem(f.page, 0, 0);
        verify(start.x >= speedEnd.x || start.y >= speedEnd.y);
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

    function test_an_administrator_reads_how_the_feed_of_a_show_is_doing() {
        const feed = { show: "talk", title: "Harbour Talk", library: "shelf", address: "https://podcasts.baander.app/harbour.xml?key=ove",
            readAt: "2027-01-01T10:00:00+00:00", nextReadAt: "2027-01-01T11:00:00+00:00", failingSince: null, failure: null };
        const moment = time => new Date(time).toLocaleString(Qt.locale(), Locale.ShortFormat);
        const f = openDetails(showDetailsComponent, {
            "GET /api/podcasts/shows/talk": shown("talk"), "GET /api/admin/podcasts/shows/talk": Object.assign(shown("talk"), { folder: null, feedUrl: null, feed: feed, corrected: [] })
        }, { showId: "talk", isAdmin: true });
        const box = findChild(f.view, "showFeed");
        tryCompare(box, "visible", true);
        compare(findChild(box, "showFeedAddress").text, "https://podcasts.baander.app/harbour.xml?key=ove");
        const lines = () => [...box.children].filter(line => line.modelData !== undefined).map(line => line.text);
        compare(lines(), ["Read last on " + moment(feed.readAt) + ".", "Read next on " + moment(feed.nextReadAt) + "."]);
        verify(!findChild(box, "showFeedFailure").visible);
        verify(!findChild(f.view, "showFolder").visible);

        change(f, { "GET /api/admin/podcasts/shows/talk": Object.assign(shown("talk"), { folder: null, feed: Object.assign({}, feed, { nextReadAt: null, failure: "gone" }), corrected: [] }) });
        f.client.change(["catalog"]);
        tryCompare(findChild(box, "showFeedFailure"), "text", "The publisher took this podcast away.");
        compare(lines()[1], "Not read any more, unless somebody scans the library.");
    }

    function test_an_administrator_reads_that_a_file_has_yet_to_come() {
        const f = openDetails(episodeDetailsComponent, {
            "GET /api/podcasts/episodes/pier": detail("pier", { hasFile: false }),
            "GET /api/admin/podcasts/episodes/pier": administered("pier", { hasFile: false, path: "", size: 0, condition: "awaited", available: false, dateSource: "feed" })
        }, { episodeId: "pier", isAdmin: true });
        tryCompare(f.view.administered, "loading", false);
        const file = findChild(f.view, "episodePath");
        verify(!file.visible);
        compare([...file.parent.children].filter(line => line.modelData !== undefined).map(line => line.text), ["Not on the server yet"]);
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
