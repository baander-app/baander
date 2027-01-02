import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Shell
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopRoot"
    when: windowShown
    width: 1440
    height: 900

    ScreenReader { id: screenReader }

    /** The client that pages find under its name in the application. */
    property var desktopClient: null

    Component {
        id: fakeAuthComponent
        QtObject {
            property bool authenticated: false
            property bool isAdmin: false
            property string mode: "desktop"
            property bool isDesktop: mode === "desktop"
            property bool awaitsVerification: false
            property string email: "member@baander.app"
            property int refreshProfileCalls: 0
            property int switchDesktopCalls: 0
            property int switchTvCalls: 0
            property bool explained: false
            function tvModeExplained() { return explained; }
            function setTvModeExplained() { explained = true; }
            function refreshProfile() { refreshProfileCalls += 1; }
            function switchToTv() { switchTvCalls += 1; mode = "tv"; }
            function switchToDesktop() { switchDesktopCalls += 1; mode = "desktop"; }
        }
    }

    Component {
        id: fakeAuthScreenComponent
        Rectangle {
            objectName: "fakeDesktopAuthScreen"
            color: "black"
            property alias input: input
            TextInput { id: input }
            signal changeEmailRequested()
        }
    }

    Component {
        id: fakeApiComponent
        QtObject {
            id: api
            property var calls: []
            property var routes: ({})
            property bool hold: false
            property var held: []

            function dispatch(method, path, body, callback) {
                api.calls.push({ method: method, path: path, body: JSON.parse(JSON.stringify(body)) });
                const route = api.routes[method + " " + path];
                const response = route === undefined ? testCase.fail(404, "Not found")
                    : (typeof route === "function" ? route(body) : route);
                if (api.hold) api.held.push(() => callback(response));
                else callback(response);
            }
            function release() {
                const answers = api.held;
                api.held = [];
                for (const answer of answers) answer();
            }
            function bodies(method, path) {
                return api.calls.filter(call => call.method === method && call.path === path).map(call => call.body);
            }
            function get(path, callback) { api.dispatch("GET", path, {}, callback); }
            function getWithQuery(path, query, callback) { api.dispatch("GET", path, {}, callback); }
            function put(path, body, callback) { api.dispatch("PUT", path, body, callback); }
            function patch(path, body, callback) { api.dispatch("PATCH", path, body, callback); }
        }
    }

    Component {
        id: fakeControllerComponent
        QtObject {
            property QtObject playbackQueue: QtObject {
                property var queue: []
                property int currentIndex: 0
                property var currentTrack: ({})
                property string currentTitle: ""
                property string currentSubtitle: ""
                property string sourceTitle: ""
                property bool playing: false
                property bool hasQueue: false
                function playAt(index) {}
                function previous() {}
                function next() {}
                function togglePlaying() {}
            }
            property QtObject musicEngine: QtObject {
                property var currentTrack: ({})
                property int currentIndex: 0
                property real position: 0
                property real duration: 0
                property bool paused: true
                property real volume: 1
                property string state: "idle"
                property string outputMode: ""
                function togglePause() {}
                function previous() {}
                function next() {}
                function seek(seconds) {}
                function setVolume(level) {}
            }
            property QtObject videoEngine: QtObject {
                property string title: ""
                property string state: "idle"
                property bool paused: true
                property real position: 0
                property real duration: 0
                property real volume: 1
                function togglePause() {}
                function seek(seconds) {}
                function setVolume(level) {}
            }
            property QtObject lyricsModel: QtObject {
                property string songId: ""
                property string state: "ready"
                property string errorMessage: ""
                property var lines: []
                property string plainLyrics: ""
                property bool instrumental: false
                property int currentLine: -1
                property int position: 0
                function load(id) { songId = id; }
                function setPosition(value) { position = value; }
                function lineIndexForPosition(value) { return currentLine; }
                function reload() {}
            }
            property bool playerOpen: false
        }
    }

    Component { id: clientComponent; ScriptedClient {} }

    Component {
        id: rootComponent
        DesktopRoot { anchors.fill: parent }
    }

    function test_auth_gate_placeholder_shell_and_auth_component() {
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const client = createTemporaryObject(clientComponent, testCase, { server: createTemporaryObject(fakeApiComponent, testCase) });
        const root = createTemporaryObject(rootComponent, testCase.Window.window.contentItem, {
            auth: auth, controller: controller, client: client
        });
        verify(root !== null);
        wait(0);
        verify(!root.authenticated);
        verify(root.authPlaceholder.visible);
        verify(!root.shell.visible);
        compare(root.authPlaceholder.objectName, "desktopAuthPlaceholder");

        auth.authenticated = true;
        wait(0);
        verify(root.authenticated);
        verify(root.shell.visible);
        verify(!root.authPlaceholder.visible);
        verify(!root.isAdmin);
        compare(root.shell.isAdmin, false);
        // The shortcuts work without a click into the shell first.
        keyClick(Qt.Key_L);
        compare(root.shell.activeContextTab, "lyrics");

        auth.isAdmin = true;
        wait(0);
        verify(root.isAdmin);
        compare(root.shell.isAdmin, true);
        compare(root.shell.sidebar.footerRepeater.count, 2);

        auth.authenticated = false;
        root.authComponent = fakeAuthScreenComponent;
        wait(0);
        verify(root.authLoader.active);
        verify(root.authLoader.item !== null);
        compare(root.authLoader.item.objectName, "fakeDesktopAuthScreen");
        verify(!root.shell.visible);
        verify(!root.authPlaceholder.visible);
        root.authLoader.item.input.forceActiveFocus();

        auth.authenticated = true;
        wait(0);
        verify(root.shell.visible);
        verify(!root.authLoader.active);
        keyClick(Qt.Key_Q);
        compare(root.shell.activeContextTab, "queue");
    }

    readonly property string layoutPath: "/api/user/layout-preferences/"

    function ok(data) {
        return { ok: true, status: 200, data: JSON.parse(JSON.stringify(data)), error: "", retryAfterSeconds: 0 };
    }

    function fail(status, error, details) {
        return { ok: false, status: status, error: error, retryAfterSeconds: 0,
                 data: { error: { message: error, code: status, details: details || {} } } };
    }

    /** A server that keeps one layout and refuses a save that names another version than its own. */
    function layoutServer(payload, version) {
        const server = { payload: payload, version: version };
        const entry = () => ok({ data: { payload: server.payload, version: server.version } });
        server.routes = {
            ["GET " + layoutPath]: entry,
            ["PUT " + layoutPath]: body => {
                if (body.version !== server.version) {
                    return fail(409, "The preferences changed.", { currentVersion: server.version });
                }
                server.payload = JSON.parse(JSON.stringify(body.payload));
                server.version += 1;
                return entry();
            }
        };
        return server;
    }

    function createRoot(routes, authChanges) {
        const host = testCase.Window.window.contentItem;
        const auth = createTemporaryObject(fakeAuthComponent, host, Object.assign({ authenticated: true }, authChanges || {}));
        const api = createTemporaryObject(fakeApiComponent, host);
        api.routes = routes || {};
        const client = createTemporaryObject(clientComponent, testCase, { server: api });
        tryCompare(client, "current", true);
        const root = createTemporaryObject(rootComponent, host, {
            auth: auth, client: client, controller: createTemporaryObject(fakeControllerComponent, host),
            authComponent: fakeAuthScreenComponent
        });
        // The layout is read as soon as the shell is there.
        const reads = () => api.bodies("GET", layoutPath).length === (root.shell.visible ? 1 : 0);
        tryVerify(reads);
        wait(20);
        return { root: root, auth: auth, api: api, client: client, shell: root.shell };
    }

    function test_an_unverified_account_gets_the_shell_once_verified() {
        const server = layoutServer({ mode: "compact", activeTab: "lyrics" }, 3);
        const f = createRoot(server.routes, { awaitsVerification: true });
        verify(!f.shell.visible);
        verify(f.root.authLoader.active);

        f.api.calls = [];
        f.auth.awaitsVerification = false;
        tryVerify(() => f.api.bodies("GET", layoutPath).length > 0);
        wait(20);
        verify(f.shell.visible);
        verify(!f.root.authLoader.active);
        // What the server refused before is read again.
        compare(f.api.bodies("GET", layoutPath).length, 1);
        compare(f.api.bodies("GET", "/api/user/sidebar-config/music").length, 1);
        compare(f.shell.contextPanelOpen, false);
    }

    function test_the_next_member_sees_nothing_of_a_note_that_was_not_saved() {
        const f = createRoot(layoutServer({ mode: "compact", activeTab: "lyrics" }, 3).routes), auth = f.auth;
        const note = f.shell.pageNote, mark = { kind: "bookmark", issueId: "winter", page: 4, note: "" };
        note.write(mark);
        tryCompare(note, "opened", true);
        note.formItem.text = "For Ghita Nørby";
        // The session ends while the note is open.
        auth.authenticated = false;
        tryCompare(note, "visible", false);
        auth.authenticated = true;
        note.write(mark);
        tryCompare(note, "opened", true);
        compare(note.formItem.text, "");
        verify(!note.unsaved);
        note.close();
    }

    function test_the_gate_opens_the_email_change() {
        const f = createRoot({
            "PUT /api/auth/me/email": ok({ data: { message: "Check the new address." } })
        }, { awaitsVerification: true });
        f.root.authLoader.item.changeEmailRequested();
        tryCompare(f.root.emailDialog, "opened", true);
        f.root.emailDialog.emailField.text = "new@baander.app";
        f.root.emailDialog.passwordField.text = "current-password";
        const accountReads = f.client.accountReads;
        f.root.emailDialog.submit();
        tryCompare(f.root.emailDialog, "visible", false);
        compare(f.api.bodies("PUT", "/api/auth/me/email")[0].email, "new@baander.app");
        tryCompare(f.client, "accountReads", accountReads + 1);
    }

    function test_a_layout_conflict_can_keep_the_local_side() {
        const server = layoutServer({ mode: "expanded", activeTab: "queue" }, 3);
        const f = createRoot(server.routes);
        server.version = 7;
        f.shell.showContextTab("lyrics");
        tryCompare(f.root.conflictDialog, "opened", true);
        verify(f.root.conflictDialog.message.indexOf("version 7") >= 0);
        f.root.conflictDialog.confirmButton.activate();
        tryCompare(f.root.conflictDialog, "visible", false);
        tryVerify(() => f.api.bodies("PUT", layoutPath).length === 2);
        const saves = f.api.bodies("PUT", layoutPath);
        compare(saves[1].version, 7);
        compare(server.payload.activeTab, "lyrics");
        compare(f.shell.activeContextTab, "lyrics");
    }

    function test_a_layout_conflict_can_take_the_server_side() {
        const server = layoutServer({ mode: "expanded", activeTab: "queue" }, 3);
        const f = createRoot(server.routes);
        server.version = 7;
        server.payload = { mode: "expanded", activeTab: "details" };
        f.shell.showContextTab("lyrics");
        tryCompare(f.root.conflictDialog, "opened", true);
        f.root.conflictDialog.cancelButton.activate();
        tryCompare(f.root.conflictDialog, "visible", false);
        tryCompare(f.shell, "activeContextTab", "details");
        compare(server.version, 7);

        f.shell.showContextTab("lyrics");
        tryVerify(() => server.version === 8);
        compare(server.payload.activeTab, "lyrics");
        verify(!f.root.conflictDialog.visible);
    }

    function test_quick_layout_changes_do_not_conflict_with_each_other() {
        const server = layoutServer({ mode: "expanded", activeTab: "queue" }, 3);
        const f = createRoot(server.routes);
        f.api.hold = true;
        f.shell.showContextTab("lyrics");
        f.shell.showContextTab("details");
        f.shell.showContextTab("queue");
        tryVerify(() => f.api.held.length === 1);
        f.api.hold = false;
        f.api.release();
        tryVerify(() => server.version === 5);
        compare(server.payload.activeTab, "queue");
        compare(server.version, 5);
        verify(!f.root.conflictDialog.visible);
    }

    function test_a_security_notification_opens_the_security_page() {
        let refuse = false;
        const notification = {
            publicId: "n1", category: "security", eventType: "security.new_login", title: "New sign-in",
            body: "", parameters: null, party: null, isRead: false, createdAt: "2026-12-19T08:00:00+00:00"
        };
        const f = createRoot({
            "GET /api/notifications/unread-count": ok({ count: 1 }),
            "GET /api/notifications/": () => ok({ data: [notification], nextCursor: null }),
            "PATCH /api/notifications/n1/read": () => {
                if (refuse) return fail(503, "Not now.");
                notification.isRead = true;
                return ok({});
            }
        }, { isAdmin: true });
        const panel = f.shell.notificationsPanel;
        const row = () => findChild(panel, "desktopNotification-n1");

        f.shell.notificationCenter.openPanel();
        // Laid out as well, since a click goes to nothing in a column that has no height yet.
        tryVerify(() => row() !== null && row().parent.height > 0);
        refuse = true;
        mouseClick(row(), row().width / 2, 12);
        tryVerify(() => f.shell.notificationCenter.actionError.length > 0);
        compare(f.shell.router.path, "/music");
        verify(f.shell.notificationCenter.panelOpen);

        refuse = false;
        mouseClick(row(), row().width / 2, 12);
        tryCompare(f.shell.router, "path", "/admin/security");
        compare(f.api.bodies("PATCH", "/api/notifications/n1/read").length, 2);
        compare(f.shell.router.query.tab, "users");
        verify(!f.shell.notificationCenter.panelOpen);
        compare(notification.isRead, true);
    }

    function podcastMessage(id, body, episode) {
        return { publicId: id, category: "podcasts", eventType: "podcast.new_episodes", title: "Harbour Talk", body: body, parameters: null, party: null,
            podcast: { show: "talk", episode: episode }, isRead: false, createdAt: "2026-12-19T08:00:00+00:00" };
    }

    function test_a_message_about_new_episodes_opens_the_episode_or_the_show() {
        const notifications = [podcastMessage("one", "The Old Pier", "pier"),
            podcastMessage("several", "3 new episodes, the newest: The Lighthouse", null), podcastMessage("gone", "The Fog", "fog")];
        const routes = {
            "GET /api/notifications/unread-count": () => ok({ count: notifications.filter(one => !one.isRead).length }),
            "GET /api/notifications/": () => ok({ data: notifications, nextCursor: null }),
            "GET /api/podcasts/episodes/pier": ok({ data: { publicId: "pier", title: "The Old Pier", show: { publicId: "talk", title: "Harbour Talk" }, chapters: [] } })
        };
        for (const one of notifications) routes["PATCH /api/notifications/" + one.publicId + "/read"] = () => {
            one.isRead = true;
            return ok({});
        };
        const f = createRoot(routes);
        testCase.desktopClient = f.client;
        const panel = f.shell.notificationsPanel, center = f.shell.notificationCenter;
        center.openPanel();
        const button = id => findChild(panel, "desktopNotificationOpen-" + id);
        const row = id => findChild(panel, "desktopNotification-" + id);
        tryVerify(() => row("one") !== null && row("one").parent.height > 0);
        compare(screenReader.read(row("several")).name.split(", ").slice(0, 4), ["Unread", "Harbour Talk", "3 new episodes", "the newest: The Lighthouse"]);
        compare(screenReader.read(button("one")).name, "Open: Harbour Talk");
        mouseClick(row("one"), row("one").width / 2, 12);
        tryCompare(f.shell.router, "path", "/podcasts/episodes/pier");
        verify(!center.panelOpen);
        verify(notifications[0].isRead);

        center.openPanel();
        button("several").forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryCompare(f.shell.router, "path", "/podcasts/shows/talk");
        verify(notifications[1].isRead);

        center.openPanel();
        button("gone").activate();
        tryCompare(f.shell.router, "path", "/podcasts/episodes/fog");
        tryVerify(() => f.shell.routeView.currentScreen !== null && f.shell.routeView.currentScreen.episodeId === "fog");
        tryCompare(f.shell.routeView.currentScreen.stateView, "errorMessage", "This episode is no longer in your libraries.");
    }

    function test_the_key_for_the_tv_mode_works_before_the_sign_in() {
        const host = testCase.Window.window.contentItem;
        const uiMode = createTemporaryObject(fakeAuthComponent, host);
        const root = createTemporaryObject(rootComponent, host, {
            auth: createTemporaryObject(fakeAuthComponent, host), controller: createTemporaryObject(fakeControllerComponent, host),
            uiMode: uiMode, authComponent: fakeAuthScreenComponent
        });
        verify(!root.shell.visible);
        root.authLoader.item.input.forceActiveFocus();
        keyClick(Qt.Key_M, Qt.ControlModifier | Qt.ShiftModifier);
        tryCompare(root.shell.tvModeDialog, "opened", true);
        keyClick(Qt.Key_Escape);
        tryCompare(root.shell.tvModeDialog, "visible", false);
        compare(uiMode.switchTvCalls, 0);
        keyClick(Qt.Key_M, Qt.ControlModifier | Qt.ShiftModifier);
        tryCompare(root.shell.tvModeDialog, "opened", true);
        keyClick(Qt.Key_Return);
        compare(uiMode.switchTvCalls, 1);
        verify(uiMode.explained);
    }

    function test_mode_hooks_forward_to_the_mode_controller() {
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const uiMode = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        auth.authenticated = true;
        const root = createTemporaryObject(rootComponent, testCase.Window.window.contentItem, {
            auth: auth, controller: controller, uiMode: uiMode
        });
        wait(0);
        root.switchToTv();
        compare(uiMode.switchTvCalls, 0);
        tryCompare(root.shell.tvModeDialog, "opened", true);
        root.shell.tvModeDialog.accept();
        compare(uiMode.switchTvCalls, 1);
        compare(uiMode.mode, "tv");
        root.switchToDesktop();
        compare(uiMode.switchDesktopCalls, 1);
        compare(uiMode.mode, "desktop");
        root.notify("Saved", "success");
        wait(0);
        compare(root.shell.toasts.count, 1);
    }
}
