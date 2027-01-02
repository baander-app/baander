import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Shell
import Baander.Test
import "fake_now_playing.js" as FakeNowPlaying

/** The shell's shortcuts, quick search, queue, lyrics, details, panel size and recent items. */
TestCase {
    id: testCase
    name: "DesktopShellControls"
    when: windowShown
    width: 1440
    height: 900

    function cleanup() { DesktopTheme.textScale = 1; }

    Component {
        id: controllerComponent
        QtObject {
            id: fake
            property var playbackQueue: QtObject {
                property var queue: [
                    { publicId: "song-1", title: "Track One", artistName: "ABBA", albumName: "Gold", albumPublicId: "album-1", length: 200 },
                    { publicId: "song-2", title: "Track Two", artistName: "ABBA", albumName: "Gold", albumPublicId: "album-1", length: 180 },
                    { publicId: "song-3", title: "Track Three", artistName: "ABBA", albumName: "Gold", albumPublicId: "album-1", length: 160 }
                ]
                property int currentIndex: 0
                readonly property var currentTrack: queue[currentIndex] || ({})
                property string sourceTitle: "Gold"
                property var started: null
                function startPlaylist(id, name, tracks, index) {
                    started = { id: id, name: name, tracks: tracks, index: index };
                    queue = tracks;
                    currentIndex = index;
                    return true;
                }
            }
            /** Edits the queue as MusicEngine does; tst_music_local_playback covers the engine itself. */
            property var musicEngine: QtObject {
                readonly property var currentTrack: fake.playbackQueue.currentTrack
                readonly property int currentIndex: fake.playbackQueue.currentIndex
                property real position: 30
                property real duration: 200
                property real volume: 0.5
                property bool muted: false
                property bool shuffle: false
                property string repeat: "off"
                property string state: "playing"
                property string outputMode: "processed"
                property int nextCount: 0
                property int previousCount: 0
                function togglePause() { state = state === "playing" ? "paused" : "playing"; }
                function toggleMute() { muted = !muted; }
                function toggleShuffle() { shuffle = !shuffle; }
                function toggleRepeat() { repeat = repeat === "off" ? "all" : (repeat === "all" ? "one" : "off"); }
                function next() { nextCount += 1; }
                function previous() { previousCount += 1; }
                function seek(seconds) { position = seconds; }
                function setVolume(level) { volume = level; }
                function removeFromQueue(index) {
                    const tracks = fake.playbackQueue.queue.slice();
                    const current = fake.playbackQueue.currentIndex;
                    tracks.splice(index, 1);
                    fake.playbackQueue.queue = tracks;
                    if (index < current) fake.playbackQueue.currentIndex = current - 1;
                    return true;
                }
                function moveInQueue(from, to) {
                    const tracks = fake.playbackQueue.queue.slice();
                    const playing = tracks[fake.playbackQueue.currentIndex];
                    if (to < 0 || to >= tracks.length || from === to) return false;
                    tracks.splice(to, 0, tracks.splice(from, 1)[0]);
                    fake.playbackQueue.queue = tracks;
                    fake.playbackQueue.currentIndex = tracks.indexOf(playing);
                    return true;
                }
            }
            property var lyricsModel: QtObject {
                property string songId: "song-1"
                property string state: "ready"
                property var lines: Array.from({ length: 40 }, (_, i) => ({ timestamp: i * 5, content: "Line " + i }))
                property string plainLyrics: ""
                property bool instrumental: false
                property int currentLine: 6
                function load(id) { songId = id; }
                function setPosition(value) {}
            }
            /** What plays beside the queue, or null. */
            property var beside: null
            readonly property var nowPlaying: beside || FakeNowPlaying.of({ playbackQueue: playbackQueue, musicEngine: musicEngine })
            property bool playerOpen: false
            /** What AppController keeps of a cleared queue; the client core's tests cover when it does. */
            property var clearedQueue: null
            readonly property bool canUndoClearQueue: clearedQueue !== null
            function clearQueue() {
                clearedQueue = playbackQueue.queue;
                playbackQueue.queue = [];
                playbackQueue.currentIndex = -1;
            }
            function undoClearQueue() {
                if (clearedQueue === null) return false;
                playbackQueue.queue = clearedQueue;
                playbackQueue.currentIndex = 0;
                clearedQueue = null;
                return true;
            }
        }
    }

    Component {
        id: apiComponent
        QtObject {
            id: api
            property var routes: ({})
            property var requests: []
            /** Paths whose answers wait in `held` until the test calls them. */
            property var holding: []
            property var held: []

            function send(method, path, body, query, callback) {
                api.requests = api.requests.concat([{ method: method, path: path, body: body, query: query }]);
                const route = api.routes[method + " " + path];
                const response = typeof route === "function" ? route(query, body)
                    : (route || testCase.failure(404, "No route for " + path));
                if (api.holding.indexOf(path) >= 0) api.held = api.held.concat([() => callback(response)]);
                else callback(response);
            }
            function sent(path) { return api.requests.filter(request => request.path === path); }
            function get(path, callback) { api.send("GET", path, null, {}, callback); }
            function getWithQuery(path, query, callback) { api.send("GET", path, null, query, callback); }
            function put(path, body, callback) { api.send("PUT", path, body, {}, callback); }
        }
    }

    Component {
        id: liveComponent
        QtObject {
            property bool ready: true
            property var families: ["activity"]
            property string state: "current"
            signal changed(var families)
            function isFamily(name) { return true; }
        }
    }

    Component {
        id: settingsComponent
        QtObject {
            property int contextPanelWidth: 0
            function setContextPanelWidth(width) { contextPanelWidth = width; return true; }
        }
    }

    Component { id: authComponent; QtObject { property bool authenticated: true; property bool guest: false } }
    Component { id: hostComponent; Item { width: 1440; height: 900 } }
    Component { id: shellComponent; DesktopShell {} }
    Component { id: clientComponent; ScriptedClient {} }

    function ok(data) { return { ok: true, status: 200, data: data, error: "" }; }
    function failure(status, error) { return { ok: false, status: status, data: null, error: error, errorCode: "" }; }

    readonly property var album: ({
        publicId: "album-9", title: "Arrival", year: 1976, label: "Polar", artists: [{ publicId: "artist-9", name: "ABBA" }],
        coverImage: { url: "" }, songs: [
            { publicId: "song-91", title: "When I Kissed the Teacher", artistName: "ABBA", length: 180, available: true, track: 1 },
            { publicId: "song-92", title: "Dancing Queen", artistName: "ABBA", length: 230, available: true, track: 2 },
            { publicId: "song-93", title: "My Love, My Life", artistName: "ABBA", length: 231, available: false, track: 3 }
        ]
    })

    function baseRoutes() {
        return {
            "GET /api/user/sidebar-config/music": ok({ data: { sections: [] } }),
            "GET /api/user/sidebar-config/movies": ok({ data: { sections: [] } }),
            "GET /api/user/recent": ok({ data: [] }),
            "GET /api/user/movies/recent": ok({ data: [] }),
            "GET /api/activity/history": ok({ data: [] }),
            "GET /api/playlists/": ok({ data: [] }),
            "GET /api/recommendations/for-you": ok({ data: [] }),
            "GET /api/albums/": ok({ data: [testCase.album] }),
            "GET /api/albums/album-9": ok({ data: testCase.album })
        };
    }

    /** The application's clients, which pages find under these names. */
    property var desktopClient: null

    function createShell(options) {
        const extra = options || ({});
        const host = createTemporaryObject(hostComponent, testCase.Window.window.contentItem, {
            width: extra.width || 1440, height: 900
        });
        const controller = createTemporaryObject(controllerComponent, testCase);
        const api = createTemporaryObject(apiComponent, testCase);
        api.routes = Object.assign(baseRoutes(), extra.routes || {});
        const client = createTemporaryObject(clientComponent, testCase, { server: api });
        tryCompare(client, "current", true);
        testCase.desktopClient = client;
        const live = createTemporaryObject(liveComponent, testCase);
        const settings = createTemporaryObject(settingsComponent, testCase);
        const auth = createTemporaryObject(authComponent, testCase);
        const shell = createTemporaryObject(shellComponent, host, {
            controller: controller, client: client, live: live, auth: auth, localSettings: settings
        });
        verify(shell !== null);
        tryVerify(() => shell.routeView.currentScreen !== null);
        tryCompare(shell, "layoutReady", true);
        wait(0);
        shell.focusInitial();
        return { host: host, controller: controller, engine: controller.musicEngine, queue: controller.playbackQueue,
                 api: api, client: client, live: live, settings: settings, auth: auth, shell: shell };
    }

    function titles(queue) { return queue.queue.map(track => track.title); }

    // ---- shortcuts ----

    function test_space_toggles_playback_and_types_a_space_in_a_search_field() {
        const f = createShell();
        keyClick(Qt.Key_Space);
        compare(f.engine.state, "paused");
        keyClick(Qt.Key_Space);
        compare(f.engine.state, "playing");

        f.shell.focusSearch();
        const input = f.shell.sidebar.searchInput;
        tryCompare(input.input, "activeFocus", true);
        keyClick("a");
        keyClick(Qt.Key_Space);
        keyClick("s");
        compare(input.text, "a s");
        compare(f.engine.state, "playing");
        compare(f.engine.shuffle, false);
        keyClick(Qt.Key_Up);
        compare(f.engine.volume, 0.5);
    }

    function test_shortcut_keys_data() {
        return [
            { tag: "S", key: Qt.Key_S, read: f => f.engine.shuffle, value: true },
            { tag: "R", key: Qt.Key_R, read: f => f.engine.repeat, value: "all" },
            { tag: "M", key: Qt.Key_M, read: f => f.engine.muted, value: true },
            { tag: "Ctrl+Right", key: Qt.Key_Right, modifiers: Qt.ControlModifier, read: f => f.engine.nextCount, value: 1 },
            { tag: "Ctrl+Left", key: Qt.Key_Left, modifiers: Qt.ControlModifier, read: f => f.engine.previousCount, value: 1 },
            { tag: "Shift+Right", key: Qt.Key_Right, modifiers: Qt.ShiftModifier, read: f => f.engine.position, value: 40 },
            { tag: "Shift+Left", key: Qt.Key_Left, modifiers: Qt.ShiftModifier, read: f => f.engine.position, value: 20 },
            { tag: "Ctrl+Up", key: Qt.Key_Up, modifiers: Qt.ControlModifier, read: f => Math.round(f.engine.volume * 100), value: 55 },
            { tag: "Ctrl+Down", key: Qt.Key_Down, modifiers: Qt.ControlModifier, read: f => Math.round(f.engine.volume * 100), value: 45 },
            { tag: "Shift+Up", key: Qt.Key_Up, modifiers: Qt.ShiftModifier, read: f => Math.round(f.engine.volume * 100), value: 60 },
            { tag: "Shift+Down", key: Qt.Key_Down, modifiers: Qt.ShiftModifier, read: f => Math.round(f.engine.volume * 100), value: 40 },
            { tag: "Q", key: Qt.Key_Q, read: f => f.shell.activeContextTab, value: "queue" },
            { tag: "L", key: Qt.Key_L, read: f => f.shell.activeContextTab, value: "lyrics" },
            { tag: "I", key: Qt.Key_I, read: f => f.shell.activeContextTab, value: "details" },
            { tag: "F", key: Qt.Key_F, read: f => f.shell.lyricsFullscreenOpen, value: true },
            { tag: "?", key: "?", read: f => f.shell.shortcutsOpen, value: true },
            { tag: "Ctrl+K", key: Qt.Key_K, modifiers: Qt.ControlModifier, read: f => f.shell.spotlight.opened, value: true },
            { tag: "Ctrl+2", key: Qt.Key_2, modifiers: Qt.ControlModifier, read: f => f.shell.router.path, value: "/movies" }
        ];
    }

    function test_shortcut_keys(data) {
        const f = createShell();
        keyClick(data.key, data.modifiers || Qt.NoModifier);
        tryVerify(() => data.read(f) === data.value, 1000, data.tag + " gave " + data.read(f));
    }

    function test_navigation_and_view_shortcuts() {
        const f = createShell();
        f.shell.navigate("/music/browse");
        tryCompare(f.shell.routeView.currentMatch, "name", "music.browse");
        tryVerify(() => f.shell.routeView.currentScreen.routeName === "music.browse");
        f.shell.focusInitial();
        keyClick(Qt.Key_3);
        compare(f.shell.routeView.currentScreen.viewMode, "columns");
        // The current media type keeps its page.
        keyClick(Qt.Key_1, Qt.ControlModifier);
        compare(f.shell.router.path, "/music/browse");
        keyClick(Qt.Key_Backspace);
        compare(f.shell.router.path, "/music");
        keyClick(Qt.Key_1);
        compare(f.shell.router.path, "/music");

        keyClick("/");
        tryCompare(f.shell.sidebar.searchInput.input, "activeFocus", true);
    }

    function test_back_and_forward_keys_and_mouse_buttons() {
        const f = createShell();
        const router = f.shell.router;
        f.shell.navigate("/music/albums");
        f.shell.navigate("/music/artists");
        keyClick(Qt.Key_Left, Qt.AltModifier);
        compare(router.path, "/music/albums");
        keyClick(Qt.Key_Right, Qt.AltModifier);
        compare(router.path, "/music/artists");
        // Also over the panel, which takes every other button.
        mouseClick(f.shell, 1300, 400, Qt.BackButton);
        compare(router.path, "/music/albums");
        mouseClick(f.shell, 100, 400, Qt.ForwardButton);
        compare(router.path, "/music/artists");
        // The page behind the help stays.
        f.shell.openShortcutsHelp();
        keyClick(Qt.Key_Left, Qt.AltModifier);
        mouseClick(f.shell, 700, 400, Qt.BackButton);
        compare(router.path, "/music/artists");
        f.shell.closeShortcutsHelp();

        // Neither Back nor the settings wait until the user has left a field.
        f.shell.focusSearch();
        tryVerify(() => f.shell.sidebar.searchInput.input.activeFocus);
        keyClick(Qt.Key_Left, Qt.AltModifier);
        compare(router.path, "/music/albums");
        f.shell.focusSearch();
        tryVerify(() => f.shell.sidebar.searchInput.input.activeFocus);
        keyClick(Qt.Key_Comma, Qt.ControlModifier);
        compare(router.path, "/settings");
        compare(f.shell.sidebar.searchInput.input.text, "");
    }

    PointerShape { id: pointer }

    /** What the window shows with the pointer over the middle of `item`. */
    function pointerOver(item) {
        mouseMove(item, item.width / 2 - 1, item.height / 2);
        mouseMove(item, item.width / 2, item.height / 2);
        return pointer.over(item);
    }

    function test_what_can_be_clicked_shows_a_hand() {
        const f = createShell();
        const shell = f.shell;
        waitForRendering(shell);
        const bar = shell.nowPlayingBar;
        shell.notify("The server is away.", "error");
        const toast = findChild(shell.toasts, "desktopToast");
        waitForItemPolished(toast.parent);
        const items = [findChild(shell.sidebar, "desktopFooter-settings"), bar.volumeButton, bar.volumeSlider, toast.closeButton];
        for (const item of items) tryVerify(() => pointerOver(item) === Qt.PointingHandCursor, 1000, String(item));
        tryVerify(() => pointerOver(bar.titleText) === Qt.ArrowCursor, 1000, "a text is no link");
    }

    function test_f6_goes_round_the_parts_of_the_window_and_comes_back() {
        const f = createShell();
        const shell = f.shell;
        const has = area => DesktopKeys.holds(area, testCase.Window.window.activeFocusItem);
        shell.focusInitial();
        for (const area of [shell.contextPanel, shell.nowPlayingBar, shell.sidebar, shell.routeView]) {
            keyClick(Qt.Key_F6);
            verify(has(area), area + " has not the focus");
            verify(testCase.Window.window.activeFocusItem.activeFocusOnTab, area + " has it on " + testCase.Window.window.activeFocusItem);
        }
        shell.nowPlayingBar.nextButton.forceActiveFocus();
        mouseClick(shell.nowPlayingBar, 2, 2);
        verify(!DesktopKeys.keyboard);
        shell.nowPlayingBar.nextButton.forceActiveFocus();
        keyClick(Qt.Key_F6);
        verify(has(shell.sidebar));
        verify(DesktopKeys.keyboard, "a shortcut is a key too");
        keyClick(Qt.Key_F6, Qt.ShiftModifier);
        verify(shell.nowPlayingBar.nextButton.activeFocus);
        // From none of the parts, back starts at the last one.
        Qt.createQmlObject("import QtQuick; Item {}", shell.parent).forceActiveFocus();
        keyClick(Qt.Key_F6, Qt.ShiftModifier);
        verify(has(shell.nowPlayingBar));
        // A closed panel is no part of the window.
        shell.setContextPanelOpen(false);
        keyClick(Qt.Key_F6, Qt.ShiftModifier);
        verify(has(shell.routeView));
    }

    function test_a_focused_button_keeps_space_and_the_arrows() {
        const f = createShell();
        const next = f.shell.nowPlayingBar.nextButton;
        next.forceActiveFocus();
        keyClick(Qt.Key_Space);
        compare(f.engine.nextCount, 1);
        compare(f.engine.state, "playing");
        keyClick(Qt.Key_Up);
        compare(f.engine.volume, 0.5);

        // Hidden, it still has focus.
        next.visible = false;
        keyClick(Qt.Key_Space);
        compare(f.engine.nextCount, 1);
        compare(f.engine.state, "paused");
    }

    Component {
        id: longContent
        Flickable {
            anchors.fill: parent
            contentHeight: 5000
        }
    }

    Component {
        id: areaWithButton
        DesktopScrollArea {
            property alias button: button
            anchors.fill: parent
            Column {
                DesktopButton { id: button; text: "On the page" }
                Item { width: 1; height: 5000 }
            }
        }
    }

    function test_a_scroll_area_leaves_the_shell_its_arrow_keys() {
        const f = createShell();
        const routeView = findChild(f.shell, "desktopRouteView");
        tryVerify(() => routeView.currentScreen !== null);
        const area = createTemporaryObject(areaWithButton, routeView.currentScreen);
        area.button.forceActiveFocus();
        keyClick(Qt.Key_Right, Qt.ControlModifier);
        compare(f.engine.nextCount, 1);
        keyClick(Qt.Key_Up, Qt.ControlModifier);
        compare(Math.round(f.engine.volume * 100), 55);
        keyClick(Qt.Key_Down, Qt.ShiftModifier);
        compare(Math.round(f.engine.volume * 100), 45);
        compare(area.flickableItem.contentY, 0);
        keyClick(Qt.Key_Down);
        compare(area.flickableItem.contentY, DesktopTheme.scaled(48));
        compare(Math.round(f.engine.volume * 100), 45);
    }

    function test_up_and_down_scroll_the_page_and_leave_the_volume() {
        const f = createShell();
        const routeView = findChild(f.shell, "desktopRouteView");
        tryVerify(() => routeView.currentScreen !== null);
        // In place of the page's own area, which may be too short.
        for (const child of routeView.currentScreen.children) child.visible = false;
        const page = createTemporaryObject(longContent, routeView.currentScreen);
        f.shell.focusInitial();
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Down);
        const line = page.contentY / 2;
        verify(line > 0);
        keyClick(Qt.Key_Up);
        compare(page.contentY, line);
        // From a button outside the page too, such as the one that was clicked last.
        f.shell.nowPlayingBar.nextButton.forceActiveFocus();
        keyClick(Qt.Key_Down);
        compare(page.contentY, 2 * line);
        compare(f.engine.volume, 0.5);

        // A text field keeps them, and what lies over the page takes them.
        f.shell.focusSearch();
        tryCompare(f.shell.sidebar.searchInput.input, "activeFocus", true);
        keyClick(Qt.Key_Down);
        compare(page.contentY, 2 * line);
        f.shell.openShortcutsHelp();
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_PageDown);
        compare(page.contentY, 2 * line);
    }

    function test_g_shows_the_album_of_the_playing_track() {
        const f = createShell({ routes: { "GET /api/albums/album-1": ok({ data: { publicId: "album-1", title: "Gold", songs: [] } }) } });
        keyClick(Qt.Key_G);
        compare(f.shell.activeContextTab, "details");
        tryCompare(findChild(f.shell.contextPanel, "contextSelectionTitle"), "text", "Gold");
    }

    function test_a_song_that_waits_behind_a_book_is_not_the_one_that_plays() {
        const f = createShell();
        const panel = openQueue(f);
        const playing = () => [0, 1, 2].map(index => findChild(panel, "contextQueueRow-" + index).trailingText);
        compare(playing(), ["Playing", "2", "3"]);
        f.controller.beside = { kind: "spoken", id: "keeper", episode: false, title: "The Lighthouse Keeper", playing: true, duration: 3600 };
        compare(playing(), ["1", "2", "3"]);
        keyClick(Qt.Key_G);
        compare([f.shell.contextPanel.details.kind, f.shell.contextPanel.details.publicId], ["audiobook", "keeper"]);
        f.controller.beside = { kind: "spoken", id: "pier", episode: true, title: "The Old Pier", playing: true, duration: 3600 };
        keyClick(Qt.Key_G);
        compare([f.shell.contextPanel.details.kind, f.shell.contextPanel.details.publicId], ["podcastEpisode", "pier"]);
        f.controller.beside = { kind: "station", id: "radio:1", title: "Radio Eins", playing: true, live: true };
        compare(playing(), ["1", "2", "3"]);
        f.controller.beside = null;
        compare(playing(), ["Playing", "2", "3"]);
    }

    function test_the_help_lists_every_shortcut_group_and_question_mark_closes_it() {
        const f = createShell();
        keyClick("?");
        compare(f.shell.shortcutsOpen, true);
        const overlay = f.shell.shortcutsOverlay;
        tryCompare(overlay, "activeFocus", true);
        const names = overlay.groups.map(group => group.title);
        for (const name of ["Transport", "Volume", "Navigation", "Search", "Media type", "View mode", "Queue and panel", "General"]) {
            verify(names.indexOf(name) >= 0, name);
        }
        // The page behind the help does not react.
        keyClick(Qt.Key_Space);
        compare(f.engine.state, "playing");
        keyClick("?");
        compare(f.shell.shortcutsOpen, false);
        keyClick(Qt.Key_Space);
        compare(f.engine.state, "paused");
    }

    // ---- queue ----

    function openQueue(f) {
        f.shell.showContextTab("queue");
        tryVerify(() => findChild(f.shell.contextPanel, "contextQueueRow-0") !== null);
        verify(waitForPolish(testCase.Window.window));
        return f.shell.contextPanel;
    }

    function test_removing_the_playing_row_starts_the_next_one() {
        const f = createShell();
        const panel = openQueue(f);
        compare(f.engine.currentTrack.publicId, "song-1");
        mouseClick(findChild(panel, "contextQueueRemove-0"));
        compare(titles(f.queue), ["Track Two", "Track Three"]);
        compare(f.engine.currentTrack.publicId, "song-2");
        tryVerify(() => findChild(panel, "contextQueueRow-0").title === "Track Two");
        compare(findChild(panel, "contextQueueRow-0").selected, true);
    }

    function test_reordering_keeps_the_playing_track() {
        const f = createShell();
        const panel = openQueue(f);
        const handle = findChild(panel, "contextQueueHandle-0");
        const last = findChild(panel, "contextQueueRow-2");
        const distance = last.mapToItem(handle, 0, last.height - 4).y;
        mousePress(handle, handle.width / 2, handle.height / 2);
        mouseMove(handle, handle.width / 2, distance / 2);
        mouseMove(handle, handle.width / 2, distance);
        mouseRelease(handle, handle.width / 2, distance);
        compare(titles(f.queue), ["Track Two", "Track Three", "Track One"]);
        compare(f.engine.currentTrack.publicId, "song-1");
        tryVerify(() => findChild(panel, "contextQueueRow-2").selected);

        // The handle also moves its row with the arrow keys and stays focused on it.
        const keyboard = findChild(panel, "contextQueueHandle-2");
        keyboard.forceActiveFocus();
        keyClick(Qt.Key_Up);
        compare(titles(f.queue), ["Track Two", "Track One", "Track Three"]);
        compare(f.engine.currentTrack.publicId, "song-1");
        tryVerify(() => findChild(panel, "contextQueueHandle-1").activeFocus);
        keyClick(Qt.Key_Up);
        compare(titles(f.queue), ["Track One", "Track Two", "Track Three"]);
        compare(f.engine.volume, 0.5);
    }

    function test_an_edit_keeps_the_scroll_position() {
        const f = createShell();
        f.queue.queue = Array.from({ length: 80 }, (_, i) => ({ publicId: "s" + i, title: "Track " + i, artistName: "ABBA", length: 100 }));
        const panel = openQueue(f);
        const list = panel.queueList.listView;
        list.positionViewAtIndex(40, ListView.Beginning);
        verify(waitForPolish(testCase.Window.window));
        const before = list.contentY;
        verify(before > 0);
        const row = findChild(panel, "contextQueueRemove-42");
        mouseClick(row);
        compare(f.queue.queue.length, 79);
        tryVerify(() => Math.abs(list.contentY - before) < 1);
    }

    function test_a_queue_cleared_from_the_panel_comes_back_from_the_message() {
        const f = createShell();
        const panel = openQueue(f);
        findChild(panel, "contextQueueClear").activate();
        compare(f.queue.queue.length, 0);
        verify(!findChild(panel, "contextQueueClear").visible);
        compare(f.shell.toasts.count, 1);
        compare(f.shell.toasts.toastModel.get(0).toastText, "Queue cleared");
        const undo = findChild(f.shell.toasts, "desktopToastAction");
        compare(undo.text, "Undo");
        mouseClick(undo);
        compare(f.queue.queue.length, 3);
        compare(f.shell.toasts.count, 0);
    }

    function test_the_queue_clears_and_comes_back_with_key_combinations() {
        const f = createShell();
        keyClick(Qt.Key_C);
        keyClick(Qt.Key_Z, Qt.ControlModifier);
        compare(f.queue.queue.length, 3);
        compare(f.shell.toasts.count, 0);
        keyClick(Qt.Key_Backspace, Qt.ControlModifier);
        compare(f.queue.queue.length, 0);
        compare(f.shell.toasts.count, 1);
        // An empty queue has nothing to clear, so the first one can still come back.
        keyClick(Qt.Key_Backspace, Qt.ControlModifier);
        keyClick(Qt.Key_Z, Qt.ControlModifier);
        compare(f.queue.queue.length, 3);
        compare(f.shell.toasts.count, 0);
    }

    function test_the_message_goes_when_another_queue_begins() {
        const f = createShell();
        keyClick(Qt.Key_Backspace, Qt.ControlModifier);
        compare(f.shell.toasts.count, 1);
        f.controller.clearedQueue = null;
        compare(f.shell.toasts.count, 0);
    }

    // ---- quick search ----

    function searchRoutes(answers) {
        const none = () => ok({ data: [] });
        return {
            "GET /api/albums/": query => ok({ data: (answers[query.q] || {}).albums || [] }),
            "GET /api/artists/": query => ok({ data: (answers[query.q] || {}).artists || [] }),
            "GET /api/songs/": query => ok({ data: (answers[query.q] || {}).songs || [] })
        };
    }

    function labels(spotlight) { return spotlight.rows.map(row => row.label); }

    function openSpotlight(f) {
        keyClick(Qt.Key_K, Qt.ControlModifier);
        tryCompare(f.shell.spotlight, "opened", true);
        tryCompare(f.shell.spotlight.input.input, "activeFocus", true);
        return f.shell.spotlight;
    }

    function type(text) { for (const letter of text) keyClick(letter); }

    function test_quick_search_ignores_an_answer_older_than_the_latest_query() {
        const f = createShell({ routes: searchRoutes({
            old: { albums: [{ publicId: "a-old", title: "Old Album" }] },
            newer: { albums: [{ publicId: "a-new", title: "New Album" }] }
        }) });
        const spotlight = openSpotlight(f);
        f.api.holding = ["/api/albums/"];
        type("old");
        tryVerify(() => f.api.held.length === 1);
        const late = f.api.held[0];
        spotlight.input.text = "newer";
        tryVerify(() => f.api.held.length === 2);
        f.api.held[1]();
        tryCompare(spotlight, "loading", false);
        compare(labels(spotlight), ["Albums", "New Album"]);
        late();
        wait(20);
        compare(labels(spotlight), ["Albums", "New Album"]);

        // Also while the next query is still being typed.
        spotlight.input.text = "old";
        tryVerify(() => f.api.held.length === 3);
        spotlight.input.text = "oldest";
        f.api.held[2]();
        wait(20);
        compare(labels(spotlight).indexOf("Old Album"), -1);

        // Until the words are those of that answer again.
        spotlight.input.text = "old";
        tryVerify(() => labels(spotlight).indexOf("Old Album") > 0);
    }

    function test_quick_search_plays_a_song_and_selects_an_album() {
        const f = createShell({ routes: searchRoutes({ abba: {
            artists: [{ publicId: "artist-9", name: "ABBA" }],
            albums: [{ publicId: "album-9", title: "Arrival", artists: [{ name: "ABBA" }] }],
            songs: [{ publicId: "song-91", title: "First", artistName: "ABBA", available: true, length: 60 },
                    { publicId: "song-93", title: "Gone", artistName: "ABBA", available: false, length: 60 },
                    { publicId: "song-92", title: "Second", artistName: "ABBA", available: true, length: 60 }]
        } }) });
        let spotlight = openSpotlight(f);
        type("abba");
        tryVerify(() => spotlight.rows.length > 0);
        compare(labels(spotlight), ["Artists", "ABBA", "Albums", "Arrival", "Songs", "First", "Gone", "Second"]);
        compare(f.api.sent("/api/albums/").slice(-1)[0].query, { q: "abba", limit: 8 });
        compare(f.api.sent("/api/artists/").slice(-1)[0].query, { q: "abba", limit: 5 });

        // From the artist down to the last song: the arrows pass over the headings.
        for (let i = 0; i < 4; ++i) keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Return);
        tryCompare(spotlight, "opened", false);
        compare(f.queue.started.tracks.map(track => track.publicId), ["song-91", "song-92"]);
        compare(f.queue.started.index, 1);

        spotlight = openSpotlight(f);
        compare(spotlight.input.text, "");
        compare(labels(spotlight), []);
        type("abba");
        tryVerify(() => spotlight.rows.length > 0);
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Return);
        tryCompare(spotlight, "opened", false);
        compare(f.shell.activeContextTab, "details");
        tryCompare(findChild(f.shell.contextPanel, "contextSelectionTitle"), "text", "Arrival");

        // The same keys close it.
        openSpotlight(f);
        keyClick(Qt.Key_K, Qt.ControlModifier);
        tryCompare(f.shell.spotlight, "visible", false);
        keyClick(Qt.Key_S);
        compare(f.engine.shuffle, true);
    }

    function test_quick_search_tells_nothing_found_from_a_failed_search() {
        const f = createShell({ routes: searchRoutes({}) });
        const spotlight = openSpotlight(f);
        compare(spotlight.message, "Start typing to search…");
        type("zzz");
        tryCompare(spotlight, "message", "No results for “zzz”.");
        f.api.routes = {
            "GET /api/albums/": failure(503, "Search is being rebuilt."),
            "GET /api/artists/": failure(503, "Search is being rebuilt."),
            "GET /api/songs/": failure(503, "Search is being rebuilt.")
        };
        spotlight.input.text = "zz";
        tryCompare(spotlight, "message", "Search is being rebuilt.");
    }

    // ---- details and lyrics ----

    function test_selecting_an_album_shows_its_tracks() {
        const f = createShell({ width: 1440 });
        const panel = f.shell.contextPanel;
        DesktopSelection.select("album", "album-9");
        compare(f.shell.activeContextTab, "details");
        tryCompare(findChild(panel, "contextSelectionTitle"), "text", "Arrival");
        compare(findChild(panel, "contextSelectionTrack-0").title, "When I Kissed the Teacher");
        compare(findChild(panel, "contextSelectionTrack-1").title, "Dancing Queen");
        compare(panel.detailsTitle.visible, false);

        findChild(panel, "contextSelectionTrack-1").activate();
        compare(f.queue.started.index, 1);
        compare(f.queue.started.tracks[1].publicId, "song-92");
        compare(f.queue.started.tracks[1].albumName, "Arrival");

        // Without a selection the tab describes the playing track.
        findChild(panel, "contextSelectionClear").activate();
        compare(panel.detailsTitle.visible, true);
        compare(panel.detailsTitle.text, "Dancing Queen");
    }

    function test_details_of_an_artist_a_song_and_a_movie() {
        const f = createShell({ routes: {
            "GET /api/artists/artist-9": ok({ data: { publicId: "artist-9", name: "ABBA", disambiguation: "Swedish pop group" } }),
            "GET /api/albums/": ok({ data: [], meta: { total: 14 } }),
            "GET /api/songs/": ok({ data: testCase.album.songs, meta: { has_next_page: false } }),
            "GET /api/songs/song-92": ok({ data: { publicId: "song-92", title: "Dancing Queen", artistName: "ABBA",
                albumName: "Arrival", albumId: "album-9", length: 230, bitrate: 320000, year: 1976, available: true } }),
            "GET /api/movies/movie-1": ok({ data: { publicId: "movie-1", title: "Mamma Mia!", year: 2008, runtime: 108, overview: "A wedding on an island." } })
        } });
        const panel = f.shell.contextPanel;
        const title = () => findChild(panel, "contextSelectionTitle").text;
        DesktopSelection.select("artist", "artist-9");
        tryVerify(() => title() === "ABBA");
        tryCompare(findChild(panel, "contextSelectionFact-Albums"), "value", "14");
        findChild(panel, "contextSelectionPlay").activate();
        tryVerify(() => f.queue.started && f.queue.started.tracks.length === 2);

        DesktopSelection.select("song", "song-92");
        tryVerify(() => title() === "Dancing Queen");
        compare(findChild(panel, "contextSelectionFact-Bitrate").value, "320 kbps");
        findChild(panel, "contextSelectionOpen").activate();
        compare(f.shell.router.path, "/music/albums/album-9");

        DesktopSelection.select("movie", "movie-1");
        tryVerify(() => title() === "Mamma Mia!");
        compare(findChild(panel, "contextSelectionOverview").text, "A wedding on an island.");
        verify(!findChild(panel, "contextSelectionPlay").visible);
        findChild(panel, "contextSelectionOpen").activate();
        compare(f.shell.router.path, "/movies/movie-1");
    }

    function test_the_selection_tells_which_item_the_details_show() {
        const f = createShell();
        verify(!DesktopSelection.shows("movie", "movie-1"));
        verify(!DesktopSelection.shows("", ""));
        DesktopSelection.follow("movie", "movie-1");
        verify(DesktopSelection.shows("movie", "movie-1"));
        verify(!DesktopSelection.shows("movie", "movie-2"));
        verify(!DesktopSelection.shows("album", "movie-1"));
        f.shell.contextPanel.details.clear();
        verify(!DesktopSelection.shows("movie", "movie-1"));
    }

    function test_a_visited_page_is_selected_and_a_late_answer_is_dropped() {
        const f = createShell({ routes: { "GET /api/albums/album-8": ok({ data: { publicId: "album-8", title: "Ring Ring", songs: [] } }) } });
        const panel = f.shell.contextPanel;
        f.shell.showContextTab("lyrics");
        f.shell.navigate("/music/albums/album-9");
        tryCompare(f.shell.routeView.currentMatch, "name", "music.album");
        compare(f.shell.activeContextTab, "lyrics");
        f.shell.showContextTab("details");
        tryCompare(findChild(panel, "contextSelectionTitle"), "text", "Arrival");
        f.shell.toggleContextPanel();
        DesktopSelection.follow("album", "album-8");
        compare(f.shell.contextPanelOpen, false);
        f.shell.toggleContextPanel();
        tryCompare(findChild(panel, "contextSelectionTitle"), "text", "Ring Ring");

        f.api.holding = ["/api/albums/album-8", "/api/albums/album-9"];
        f.api.held = [];
        DesktopSelection.select("album", "album-9");
        tryVerify(() => f.api.held.length === 1);
        DesktopSelection.select("album", "album-8");
        tryVerify(() => f.api.held.length === 2);
        f.api.held[1]();
        tryCompare(findChild(panel, "contextSelectionTitle"), "text", "Ring Ring");
        f.api.held[0]();
        wait(20);
        compare(findChild(panel, "contextSelectionTitle").text, "Ring Ring");
    }

    function test_failed_details_offer_a_retry() {
        const f = createShell({ routes: { "GET /api/albums/album-7": failure(500, "The server failed.") } });
        const panel = f.shell.contextPanel;
        DesktopSelection.select("album", "album-7");
        const error = findChild(panel, "contextSelectionError");
        tryCompare(error, "visible", true);
        compare(error.message, "The server failed.");
        f.api.routes = Object.assign({}, f.api.routes, { "GET /api/albums/album-7": ok({ data: { publicId: "album-7", title: "Waterloo", songs: [] } }) });
        error.retryButton.activate();
        tryCompare(findChild(panel, "contextSelectionTitle"), "text", "Waterloo");
    }

    function lineOffset(panel, index) {
        const line = findChild(panel, "contextLyricLine-" + index);
        return line.mapToItem(panel.lyricsList, 0, line.height / 2).y - panel.lyricsList.height / 2;
    }

    function test_clicking_a_lyric_line_seeks_and_the_active_line_is_centred() {
        const f = createShell();
        const panel = f.shell.contextPanel;
        f.shell.showContextTab("lyrics");
        tryVerify(() => findChild(panel, "contextLyricLine-6") !== null);
        tryVerify(() => Math.abs(lineOffset(panel, 6)) < 2);
        mouseClick(findChild(panel, "contextLyricLine-8"));
        compare(f.engine.position, 40);

        f.controller.lyricsModel.currentLine = 20;
        tryVerify(() => findChild(panel, "contextLyricLine-20") !== null && Math.abs(lineOffset(panel, 20)) < 2);
    }

    function test_the_arrow_keys_choose_a_lyric_line_and_return_seeks_to_it_data() {
        return [{ tag: "panel", open: f => f.shell.showContextTab("lyrics"), list: f => f.shell.contextPanel.lyricsList },
                { tag: "full screen", open: f => f.shell.openFullscreenLyrics(), list: f => f.shell.lyricsOverlay.lyricsList }];
    }

    function test_the_arrow_keys_choose_a_lyric_line_and_return_seeks_to_it(data) {
        const f = createShell();
        data.open(f);
        const list = data.list(f);
        // The list has centred the active line.
        tryVerify(() => list.visible && list.itemAtIndex(6) !== null && list.contentY > list.originY);
        wait(50);
        list.forceActiveFocus();
        const start = list.currentIndex;
        compare(start, f.controller.lyricsModel.currentLine);
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Down);
        compare(list.currentIndex, start + 2);
        const line = list.itemAtIndex(start + 2);
        verify(line.activeFocus);
        compare(reader.read(line).role, "ListItem");
        const shown = list.contentY;
        f.controller.lyricsModel.currentLine = 30;
        wait(20);
        compare(list.contentY, shown);
        keyClick(Qt.Key_Return);
        compare(f.engine.position, line.timestamp);
    }

    function test_scrolling_the_lyrics_pauses_the_centring() {
        const f = createShell();
        const panel = f.shell.contextPanel;
        f.shell.showContextTab("lyrics");
        const list = panel.lyricsList;
        tryVerify(() => findChild(panel, "contextLyricLine-6") !== null && Math.abs(lineOffset(panel, 6)) < 2);
        const status = findChild(panel, "contextLyricsStatus");
        compare(status.text, "40 lines synced");
        mouseWheel(list, list.width / 2, list.height / 2, 0, -240);
        tryCompare(status, "text", "Scrolling paused");
        tryVerify(() => !list.moving);
        const scrolled = list.contentY;
        f.controller.lyricsModel.currentLine = 7;
        wait(50);
        compare(list.contentY, scrolled);
        tryVerify(() => status.text === "40 lines synced" && Math.abs(lineOffset(panel, 7)) < 2, 6000);
    }

    // ---- screen reader ----

    ScreenReader { id: reader }

    function test_a_message_is_spoken() {
        const f = createShell();
        reader.spoken();
        DesktopToasts.error("The song could not be loaded.");
        verify(reader.spoken().indexOf("The song could not be loaded.") >= 0);
        f.shell.clearQueue();
        verify(reader.spoken().some(text => text.endsWith(", Undo")));
    }

    function test_quick_search_speaks_the_chosen_result() {
        const f = createShell({ routes: searchRoutes({
            a: { albums: [{ publicId: "a-1", title: "First Album" }, { publicId: "a-2", title: "Second Album" }] }
        }) });
        const spotlight = openSpotlight(f);
        reader.spoken();
        type("a");
        tryCompare(spotlight, "loading", false);
        tryVerify(() => labels(spotlight).length > 1);
        verify(reader.spoken().some(text => text.startsWith("First Album")));
        keyClick(Qt.Key_Down);
        verify(reader.spoken().some(text => text.startsWith("Second Album")));
    }

    function test_tab_stays_in_what_covers_the_page_data() {
        return [{ tag: "shortcuts help", open: f => f.shell.openShortcutsHelp(), layer: f => f.shell.shortcutsOverlay, name: "Keyboard shortcuts" },
                { tag: "lyrics", open: f => f.shell.openFullscreenLyrics(), layer: f => f.shell.lyricsOverlay, name: "Full-screen lyrics" },
                { tag: "notifications", open: f => f.shell.sidebar.notificationsButton.activate(), layer: f => f.shell.notificationsPanel,
                  name: "Notifications" }];
    }

    function test_tab_stays_in_what_covers_the_page(data) {
        const f = createShell();
        data.open(f);
        const layer = data.layer(f);
        tryVerify(() => layer.visible && layer.activeFocus);
        compare(reader.read(layer).role, "Dialog");
        compare(reader.read(layer).name, data.name);
        for (const modifier of [Qt.NoModifier, Qt.ShiftModifier]) {
            for (let i = 0; i < 30; ++i) {
                keyClick(Qt.Key_Tab, modifier);
                verify(layer.activeFocus, "stop " + i + " is " + testCase.Window.window.activeFocusItem);
            }
        }
    }

    // ---- panel ----

    function test_the_panel_resizes_within_its_limits_and_keeps_its_width() {
        const f = createShell();
        const panel = f.shell.contextPanel;
        const handle = findChild(panel, "contextPanelResize");
        compare(panel.width, 360);
        mousePress(handle, 2, 200);
        mouseMove(handle, -38, 200);
        mouseRelease(handle, 2, 200);
        verify(panel.width > 360, "width " + panel.width);
        compare(f.settings.contextPanelWidth, panel.width);
        const kept = panel.width;

        mousePress(handle, 2, 200);
        mouseMove(handle, -900, 200);
        mouseRelease(handle, 2, 200);
        compare(panel.width, DesktopTheme.layout.contextPanelMaxWidth);
        mousePress(handle, 2, 200);
        mouseMove(handle, 900, 200);
        mouseRelease(handle, 2, 200);
        compare(panel.width, DesktopTheme.layout.contextPanelMinWidth);

        f.settings.contextPanelWidth = kept;
        const next = createTemporaryObject(shellComponent, f.host, {
            controller: f.controller, client: f.client, localSettings: f.settings
        });
        compare(next.contextPanel.width, kept);
    }

    function test_the_panel_resizes_with_the_arrow_keys() {
        const f = createShell();
        const panel = f.shell.contextPanel;
        findChild(panel, "contextPanelResize").forceActiveFocus();
        const before = panel.width;
        keyClick(Qt.Key_Left);
        compare(panel.width, before + 24);
        compare(f.settings.contextPanelWidth, panel.width);
        keyClick(Qt.Key_Right);
        compare(panel.width, before);
    }

    function test_escape_closes_the_panel_that_has_focus() {
        const f = createShell();
        keyClick(Qt.Key_Escape);
        compare(f.shell.contextPanelOpen, true);
        f.shell.contextPanel.closeButton.forceActiveFocus();
        keyClick(Qt.Key_Escape);
        compare(f.shell.contextPanelOpen, false);
        // Focus is back on the page, so the shortcuts go on working.
        keyClick(Qt.Key_Space);
        compare(f.engine.state, "paused");
    }

    function test_a_narrow_window_closes_the_panel_and_shows_it_over_the_page() {
        const layout = { version: 4, payload: { mode: "expanded", activeTab: "queue" } };
        const f = createShell({ routes: {
            "GET /api/user/layout-preferences/": ok({ data: layout }),
            "PUT /api/user/layout-preferences/": ok({ data: { version: 5 } })
        } });
        const shell = f.shell;
        const page = shell.routeView.parent;
        compare(shell.contextPanelOpen, true);
        verify(page.width < shell.width - shell.sidebar.width);
        f.host.width = 1024;
        compare(shell.contextPanelOpen, false);
        compare(page.width, 1024 - shell.sidebar.width);

        shell.nowPlayingBar.contextButton.activate();
        compare(shell.contextPanelOpen, true);
        compare(page.width, 1024 - shell.sidebar.width);
        verify(shell.contextPanel.closeButton.activeFocus);
        keyClick(Qt.Key_Escape);
        compare(shell.contextPanelOpen, false);
        // Opening the item's page shows it, so the panel goes out of the way.
        DesktopSelection.select("album", "album-9");
        compare(shell.contextPanelOpen, true);
        findChild(shell.contextPanel, "contextSelectionOpen").activate();
        compare(shell.router.path, "/music/albums/album-9");
        compare(shell.contextPanelOpen, false);
        // Neither the window's width nor the panel over the page changes the saved layout.
        const saves = f.api.sent("/api/user/layout-preferences/");
        verify(saves.length > 0 && saves.every(request => request.method === "GET" || request.body.payload.mode === "expanded"));

        f.host.width = 1440;
        compare(shell.contextPanelOpen, true);
    }

    function test_the_player_bar_fits_the_smallest_window_data() {
        return [{ tag: "normal text", scale: 1 }, { tag: "larger text", scale: 1.3 }];
    }

    function test_the_player_bar_fits_the_smallest_window(row) {
        DesktopTheme.textScale = row.scale;
        const f = createShell({});
        f.host.width = DesktopTheme.layout.windowMinWidth;
        const bar = f.shell.nowPlayingBar;
        verify(!bar.queueButton.visible && !bar.lyricsButton.visible);
        for (const control of [bar.previousButton, bar.titleText, bar.durationLabel, bar.volumeButton, bar.contextButton, bar.fullscreenButton]) {
            const place = () => control.mapToItem(bar, 0, 0);
            tryVerify(() => control.visible && control.width >= 20 && place().x >= 0 && place().x + control.width <= bar.width, 1000, control.objectName);
        }
        verify(bar.progressSlider.width >= 60);
        // The button for the panel stands for the hidden ones.
        f.shell.contextPanel.activeTab = "queue";
        bar.contextButton.activate();
        compare(f.shell.contextPanelOpen, true);
        verify(bar.contextButton.checked);
    }

    function test_the_rail_leaves_no_keys_to_the_hidden_search_field_data() {
        return [{ tag: "Ctrl+B", narrow: false }, { tag: "a narrower window", narrow: true }];
    }

    function test_the_rail_leaves_no_keys_to_the_hidden_search_field(row) {
        const f = createShell({});
        const input = f.shell.sidebar.searchInput;
        f.shell.focusSearch();
        tryVerify(() => input.input.activeFocus);
        if (row.narrow) f.host.width = 1024;
        else keyClick(Qt.Key_B, Qt.ControlModifier);
        compare(f.shell.sidebar.collapsed, true);
        tryVerify(() => !input.input.activeFocus);
        keyClick(Qt.Key_S);
        compare(input.text, "");

        // A control that stays in sight keeps the focus.
        f.shell.toggleSidebar();
        f.shell.nowPlayingBar.nextButton.forceActiveFocus();
        f.shell.toggleSidebar();
        verify(f.shell.nowPlayingBar.nextButton.activeFocus);
    }

    function test_a_narrow_window_starts_with_the_sidebar_as_an_icon_rail() {
        const f = createShell({});
        const sidebar = f.shell.sidebar;
        compare(sidebar.collapsed, false);
        f.host.width = 1024;
        compare(sidebar.collapsed, true);
        // It still opens, and the choice lasts only as long as the window is narrow.
        f.shell.toggleSidebar();
        compare(sidebar.collapsed, false);
        f.host.width = 1440;
        compare(sidebar.collapsed, false);

        f.shell.toggleSidebar();
        f.host.width = 1024;
        f.shell.toggleSidebar();
        compare(sidebar.collapsed, false);
        f.host.width = 1440;
        compare(sidebar.collapsed, true);
    }

    function test_a_window_that_opens_narrow_has_the_icon_rail_until_it_is_wide() {
        const f = createShell({ width: 1024 });
        compare(f.shell.sidebar.collapsed, true);
        f.host.width = 1440;
        compare(f.shell.sidebar.collapsed, false);
    }

    // ---- sidebar ----

    function test_the_sidebar_lists_recent_items_per_media_type() {
        const minutes = count => new Date(Date.now() - count * 60000).toISOString();
        let songs = [{ publicId: "r1", activityType: "play", songTitle: "Waterloo", songPublicId: "s1", albumPublicId: "album-9",
                       albumTitle: "Waterloo", artistName: "ABBA", songAvailable: true, lastPlayedAt: minutes(5) }];
        const f = createShell({ routes: {
            "GET /api/user/recent": query => ok({ data: query.mediaType === "music" ? songs : [] }),
            "GET /api/user/movies/recent": ok({ data: [{ publicId: "movie-1", title: "Mamma Mia!", year: 2008 }] })
        } });
        const sidebar = f.shell.sidebar;
        tryVerify(() => findChild(sidebar, "sidebarRecent-0") !== null);
        const row = findChild(sidebar, "sidebarRecent-0");
        compare(row.title, "Waterloo");
        compare(row.subtitle, "ABBA");
        compare(row.time, "5m ago");
        compare(f.api.sent("/api/user/recent")[0].query, { limit: 5, mediaType: "music" });

        songs = [{ publicId: "r2", songTitle: "SOS", songPublicId: "s2", albumPublicId: "album-9", artistName: "ABBA", lastPlayedAt: minutes(0) }].concat(songs);
        f.client.change(["activity"]);
        tryVerify(() => findChild(sidebar, "sidebarRecent-0").title === "SOS");
        compare(findChild(sidebar, "sidebarRecent-1").title, "Waterloo");

        findChild(sidebar, "sidebarRecent-0").activate();
        compare(f.shell.router.path, "/music/albums/album-9");

        f.shell.router.switchMedia("movies");
        tryVerify(() => findChild(sidebar, "sidebarRecent-0") !== null && findChild(sidebar, "sidebarRecent-0").title === "Mamma Mia!");
        findChild(sidebar, "sidebarRecent-0").activate();
        compare(f.shell.router.path, "/movies/movie-1");

        f.shell.router.switchMedia("podcasts");
        tryCompare(findChild(sidebar, "sidebarRecentMessage"), "text", "Nothing played yet");
        sidebar.toggleCollapsed();
        verify(!findChild(sidebar, "sidebarRecentMessage").visible);
    }

    function test_podcasts_show_beside_a_library_of_them() {
        const f = createShell({ routes: { "GET /api/libraries": ok({ data: [{ publicId: "p1", name: "Podcasts", type: "podcast" }] }) } });
        const sidebar = f.shell.sidebar;
        tryCompare(sidebar.mediaRepeater, "count", 4);
        compare([0, 1, 2, 3].map(i => sidebar.mediaRepeater.itemAt(i).media), ["music", "movies", "tv", "podcasts"]);
        tryVerify(() => f.shell.routeView.currentScreen !== null);
        f.shell.routeView.currentScreen.forceActiveFocus();
        keyClick(Qt.Key_4, Qt.ControlModifier);
        compare(f.shell.router.path, "/podcasts");
        // The number of Reading, which this member is not offered.
        keyClick(Qt.Key_6, Qt.ControlModifier);
        compare(f.shell.router.path, "/podcasts");
        f.shell.openShortcutsHelp();
        const chords = f.shell.shortcutsOverlay.groups.find(group => group.title === "Media type").entries;
        f.shell.closeShortcutsHelp();
        compare(chords.map(entry => entry.label), ["Music", "Movies", "TV shows", "Podcasts"]);
    }

    /** Settings, Admin and the bell, as far as they are shown. */
    function footerEntries(sidebar) {
        const names = ["desktopFooter-settings", "desktopFooter-admin", "desktopNotificationsButton"];
        return names.map(name => findChild(sidebar, name)).filter(entry => entry !== null && entry.visible);
    }

    function test_a_low_rail_drops_the_logo_and_keeps_every_entry() {
        const f = createShell({ width: 900 });
        const sidebar = f.shell.sidebar;
        f.shell.isAdmin = true;
        tryCompare(sidebar, "collapsed", true);
        verify(!sidebar.low);
        verify(sidebar.logo.visible);
        f.host.height = DesktopTheme.layout.windowMinHeight - 32;
        tryCompare(sidebar, "low", true);
        verify(!sidebar.logo.visible);
        compare(sidebar.footerRepeater.count, 2);
        tryVerify(() => sidebar.navScroll.height >= 2 * 36);
        const buttons = ["desktopSidebarCollapse", "desktopSearchCollapsed"].map(name => findChild(sidebar, name)).concat(footerEntries(sidebar));
        compare(buttons.length, 5);
        const tops = buttons.map(button => button.mapToItem(sidebar, 0, 0).y);
        for (let i = 0; i < buttons.length; ++i) {
            const next = i + 1 < buttons.length ? tops[i + 1] : sidebar.height;
            verify(tops[i] >= 0 && tops[i] + buttons[i].height <= next, tops.join(" "));
        }

        // With larger text and one more media type, an entry still has room.
        f.api.routes = Object.assign({}, f.api.routes, { "GET /api/libraries": ok({ data: [{ publicId: "p1", name: "Podcasts", type: "podcast" }] }) });
        sidebar.model.restart();
        tryCompare(sidebar.mediaRepeater, "count", 4);
        DesktopTheme.textScale = 1.3;
        tryCompare(sidebar, "lowest", true);
        verify(!sidebar.searchArea.visible);
        tryVerify(() => sidebar.navScroll.height >= 32 + 6, 1000, "the navigation has " + sidebar.navScroll.height);
        DesktopTheme.textScale = 1;

        // Open, it has the footer in one row.
        f.shell.toggleSidebar();
        tryCompare(sidebar, "collapsed", false);
        verify(sidebar.logo.visible);
        compare(sidebar.footerRow.height, 34);
        const middles = footerEntries(sidebar).map(entry => entry.mapToItem(sidebar, 0, entry.height / 2).y);
        compare(middles, [middles[0], middles[0], middles[0]]);
    }

    function test_the_note_stands_for_a_missing_cover_and_not_for_silence() {
        const f = createShell({});
        const artwork = findChild(f.shell.nowPlayingBar, "nowPlayingArtwork");
        const note = () => Array.from(artwork.children).some(child => child.path !== undefined && child.visible);
        verify(!artwork.hasImage && note());
        f.queue.queue = [];
        compare(f.shell.nowPlayingBar.titleText.text, "Nothing playing");
        verify(!note());
    }

    function test_the_open_sidebar_has_words_and_the_rail_icons() {
        const f = createShell({});
        const sidebar = f.shell.sidebar;
        f.shell.isAdmin = true;
        const entries = () => {
            const found = [];
            for (let s = 0; s < sidebar.sectionsRepeater.count; ++s) {
                const items = sidebar.sectionsRepeater.itemAt(s).itemsRepeater;
                for (let i = 0; i < items.count; ++i) found.push(items.itemAt(i));
            }
            return found.concat(footerEntries(sidebar));
        };
        const left = item => item.mapToItem(sidebar, 0, 0).x;
        const heading = sidebar.sectionsRepeater.itemAt(0).children[0].children[0];
        verify(heading.text.length > 0);
        verify(entries().length > 8);
        for (const entry of entries().slice(0, -1)) {
            verify(entry.label.visible && !entry.icon.visible, entry.objectName);
            // Admin stands beside Settings.
            if (entry.objectName !== "desktopFooter-admin") compare(left(entry.label), left(heading), entry.objectName);
        }

        sidebar.toggleCollapsed();
        for (const entry of entries()) verify(!entry.label.visible && entry.icon.visible && entry.icon.known, entry.objectName);
    }

    function test_the_collapsed_sidebar_keeps_its_destinations() {
        const f = createShell({});
        const sidebar = f.shell.sidebar;
        f.shell.isAdmin = true;
        const settings = findChild(sidebar, "desktopFooter-settings");
        verify(!settings.iconOnly && !settings.checked);
        sidebar.toggleCollapsed();
        tryCompare(sidebar, "width", DesktopTheme.layout.sidebarCollapsedWidth);
        const entries = footerEntries(sidebar);
        compare(entries.length, 3);
        for (const entry of entries) {
            verify(entry.iconName.length > 0 && !entry.label.visible, entry.objectName);
            tryVerify(() => {
                const place = entry.mapToItem(sidebar, 0, 0);
                return place.x >= 0 && place.x + entry.width <= sidebar.width && place.y + entry.height <= sidebar.height;
            }, 1000, entry.objectName);
        }
        settings.activate();
        compare(f.shell.router.path, "/settings");
        verify(settings.checked);
    }

    /** The labels that the window shows. */
    function shownLabels(shell) {
        return Array.from(findChild(shell, "desktopTooltipHost").children).filter(child => child.label !== undefined && child.visible)
            .map(child => child.label.text);
    }

    function test_the_rail_names_the_entry_that_has_the_keyboard_focus() {
        const f = createShell({ routes: { "GET /api/notifications/unread-count": ok({ count: 1 }) } });
        const shell = f.shell;
        const sidebar = shell.sidebar;
        mouseMove(shell, 700, 400);
        tryCompare(sidebar, "unreadCount", 1);
        sidebar.sectionsRepeater.itemAt(0).itemsRepeater.itemAt(0).forceActiveFocus();
        keyClick(Qt.Key_F20);
        compare(shownLabels(shell), [], "the open sidebar has the words");
        sidebar.notificationsButton.forceActiveFocus();
        compare(shownLabels(shell), ["1 unread notification"]);

        sidebar.toggleCollapsed();
        sidebar.mediaRepeater.itemAt(1).forceActiveFocus();
        compare(shownLabels(shell), ["Movies"]);
        const items = sidebar.sectionsRepeater.itemAt(0).itemsRepeater;
        items.itemAt(0).forceActiveFocus();
        compare(shownLabels(shell), ["Home"]);
        keyClick(Qt.Key_Down);
        compare(shownLabels(shell), ["Browse"]);
        const label = findChild(shell, "desktopTooltipHost").children[0];
        verify(label.mapToItem(sidebar, 0, 0).x >= items.itemAt(1).x + items.itemAt(1).width, "it covers no other entry");
        f.host.height = 480;
        const list = sidebar.navScroll.flickableItem;
        tryVerify(() => list.contentHeight > list.height + 40);
        const distance = () => label.mapToItem(sidebar, 0, label.height / 2).y - items.itemAt(1).mapToItem(sidebar, 0, items.itemAt(1).height / 2).y;
        list.contentY = 10;
        verify(Math.abs(distance()) <= 1, "the label goes with its entry: " + distance());
        list.contentY = list.contentHeight - list.height;
        verify(!label.visible, "and leaves with it");
        list.contentY = 0;
        verify(label.visible);
        sidebar.footerRepeater.itemAt(0).forceActiveFocus();
        compare(shownLabels(shell), ["Settings"]);
        keyClick(Qt.Key_Down);
        compare(shownLabels(shell), ["1 unread notification"]);
        shell.nowPlayingBar.nextButton.forceActiveFocus();
        compare(shownLabels(shell), []);
        // A click leaves the focus, and no label.
        const home = items.itemAt(0);
        mouseMove(home, 20, 10);
        mouseClick(home, 20, 10);
        verify(home.activeFocus);
        mouseMove(shell, 700, 400);
        compare(shownLabels(shell), []);
    }

    function yoursOf(sidebar) {
        const section = sidebar.sections.find(entry => String(entry.id).endsWith("-yours"));
        return section ? section.items.map(item => item.label + " " + item.config.route) : null;
    }

    readonly property var rooms: ["Party rooms /party/rooms", "Downloads /downloads"]
    readonly property var invitations: ["Party invitations /party/invitations", "Downloads /downloads"]

    function test_party_rooms_and_downloads_end_the_sidebar_of_each_media_type() {
        const f = createShell({ routes: { "GET /api/libraries": ok({ data: [
            { publicId: "orbit", name: "Orbit", type: "tv_show" }, { publicId: "casts", name: "Casts", type: "podcast" }] }) } });
        const sidebar = f.shell.sidebar;
        tryCompare(sidebar.mediaRepeater, "count", 4);
        for (const media of ["music", "movies", "tv", "podcasts"]) {
            f.shell.router.switchMedia(media);
            compare(yoursOf(sidebar), testCase.rooms, media);
            verify(sidebar.sections[sidebar.sections.length - 1].id.endsWith("-yours"), media);
        }
        f.shell.router.switchMedia("tv");
        tryVerify(() => sidebar.sections.some(section => section.label === "TV libraries"));
        compare(sidebar.sections.slice(-2).map(section => section.label), ["TV libraries", "Yours"]);
        findChild(sidebar, "desktopNavItem-/downloads").activate();
        compare(f.shell.router.path, "/downloads");
        verify(findChild(sidebar, "desktopNavItem-/downloads").current);
    }

    function test_a_guest_finds_the_invitations_whatever_the_read_says() {
        const f = createShell({});
        const sidebar = f.shell.sidebar;
        compare(yoursOf(sidebar), testCase.rooms);
        f.auth.guest = true;
        compare(yoursOf(sidebar), testCase.invitations);
        findChild(sidebar, "desktopNavItem-/party/invitations").activate();
        compare(f.shell.router.path, "/party/invitations");

        f.api.holding = ["/api/user/sidebar-config/movies"];
        f.api.routes = Object.assign({}, f.api.routes, { "GET /api/user/sidebar-config/movies": failure(500, "The server failed.") });
        f.shell.router.switchMedia("movies");
        tryVerify(() => f.api.held.length === 1);
        compare(yoursOf(sidebar), testCase.invitations);
        f.api.held[0]();
        tryVerify(() => sidebar.configError.length > 0);
        compare(yoursOf(sidebar), testCase.invitations);
        // The next account of this window is no guest.
        f.auth.guest = false;
        compare(yoursOf(sidebar), testCase.rooms);
    }

    function test_the_rail_draws_a_known_entry_as_now_whatever_was_saved() {
        const link = (id, icon, route) => ({ id: id, type: "page_link", label: id, icon: icon, config: { route: route } });
        const saved = [{ id: "music-library", label: "Library", type: "navigation", items: [
            link("music-browse", "_disc", "/music/browse"), link("music-songs", "music", "/music/songs"),
            link("page_link-custom-1", "tag", "/music/genres"), link("page_link-custom-2", "", "/music/artists")] }];
        const f = createShell({ routes: { "GET /api/user/sidebar-config/music": ok({ data: { sections: saved } }) } });
        const sidebar = f.shell.sidebar;
        tryCompare(sidebar.sectionsRepeater, "count", 1);
        sidebar.toggleCollapsed();
        const entries = sidebar.sectionsRepeater.itemAt(0).itemsRepeater;
        compare([0, 1, 2, 3].map(i => entries.itemAt(i).iconName), ["compass", "audio-lines", "tag", "disc"]);
    }

    function test_an_emptied_section_stays_away() {
        const saved = [{ id: "music-library", label: "Library", type: "navigation", items: [
            { id: "music-albums", type: "page_link", label: "Albums", icon: "albums", config: { route: "/music/albums" } }] },
            { id: "music-yours", label: "Yours", type: "navigation", items: [] }];
        const f = createShell({ routes: { "GET /api/user/sidebar-config/music": ok({ data: { sections: saved } }) } });
        const sections = f.shell.sidebar.sectionsRepeater;
        tryCompare(sections, "count", 2);
        verify(sections.itemAt(0).visible && !sections.itemAt(1).visible);
        compare(findChild(f.shell.sidebar, "desktopNavItem-/party/rooms"), null);
    }

    function test_the_bell_says_how_many_are_unread_data() {
        return [{ tag: "none", count: 0, name: "Notifications", shown: "" }, { tag: "one", count: 1, name: "1 unread notification", shown: "1" },
                { tag: "twelve", count: 12, name: "12 unread notifications", shown: "12" },
                { tag: "a hundred and twenty", count: 120, name: "120 unread notifications", shown: "99+" }];
    }

    function test_the_bell_says_how_many_are_unread(row) {
        const f = createShell({ routes: { "GET /api/notifications/unread-count": ok({ count: row.count }) } });
        const sidebar = f.shell.sidebar;
        const bell = sidebar.notificationsButton;
        const badge = sidebar.unreadBadge;
        const dot = sidebar.unreadDot;
        f.shell.isAdmin = true;
        const place = bell.icon.mapToItem(sidebar, 0, 0).x;
        tryCompare(sidebar, "unreadCount", row.count);
        const heard = reader.read(bell);
        compare([heard.role, heard.name], ["Button", row.name]);
        compare(reader.children(bell), []);
        mouseMove(bell, bell.width - 8, 8);
        tryVerify(() => shownLabels(f.shell).length > 0);
        compare(shownLabels(f.shell), [row.name]);

        const parts = item => item.mapToItem(bell, 0, 0, item.width, item.height);
        const apart = (a, b) => a.right <= b.left || b.right <= a.left || a.bottom <= b.top || b.bottom <= a.top;
        verify(!dot.visible);
        compare(badge.visible, row.count > 0);
        if (badge.visible) {
            compare(findChild(badge, "desktopNotificationsCount").text, row.shown);
            verify(apart(parts(badge), parts(bell.icon)));
            verify(parts(badge).left >= 0, "it lies in the button");
        }
        compare(bell.icon.mapToItem(sidebar, 0, 0).x, place);
        const admin = findChild(sidebar, "desktopFooter-admin");
        verify(admin.mapToItem(bell, admin.width, 0).x <= 0);

        sidebar.toggleCollapsed();
        verify(!badge.visible);
        compare(dot.visible, row.count > 0);
        if (dot.visible) verify(apart(parts(dot), parts(bell.icon)));
    }

    function test_large_text_leaves_the_bell_a_dot() {
        const f = createShell({ routes: { "GET /api/notifications/unread-count": ok({ count: 120 }) } });
        const sidebar = f.shell.sidebar;
        f.shell.isAdmin = true;
        tryCompare(sidebar, "unreadCount", 120);
        verify(sidebar.unreadBadge.visible);
        DesktopTheme.textScale = 1.3;
        verify(!sidebar.unreadBadge.visible && sidebar.unreadDot.visible);
        const admin = findChild(sidebar, "desktopFooter-admin");
        verify(admin.mapToItem(sidebar.notificationsButton, admin.width, 0).x <= 0);
    }

    function test_the_notifications_open_above_the_bell_data() {
        return [{ tag: "open", width: 1440, height: 868 }, { tag: "rail", width: 1440, height: 868, rail: true },
                { tag: "smallest window", width: 800, height: 448 }, { tag: "smallest window, open", width: 800, height: 448, open: true },
                { tag: "administration", width: 1440, height: 868, path: "/admin" }];
    }

    function test_the_notifications_open_above_the_bell(row) {
        const f = createShell({ width: row.width, routes: { "GET /api/notifications/": ok({ data: [] }) } });
        const shell = f.shell;
        const bell = shell.sidebar.notificationsButton;
        f.host.height = row.height;
        if (row.rail || row.open) shell.toggleSidebar();
        if (row.path) shell.navigate(row.path);
        wait(0);
        bell.forceActiveFocus();
        keyClick(Qt.Key_Return);
        const panel = shell.notificationsPanel.panel;
        tryVerify(() => shell.notificationsPanel.activeFocus);
        const below = bell.mapToItem(shell, 0, 0, bell.width, bell.height);
        const checkPlace = () => {
            const area = panel.mapToItem(shell, 0, 0, panel.width, panel.height);
            verify(area.left >= 0 && area.top >= 0 && area.right <= shell.width, "It leaves the window: " + area);
            verify(area.bottom <= below.top && below.top - area.bottom <= 8, area + " is not above " + below);
            const middle = below.left + below.width / 2;
            verify(area.left < middle && area.right > middle);
        };
        tryVerify(() => shell.notificationsPanel.emptyLabel.visible);
        tryVerify(() => panel.height < 140, 1000, "one line has a panel of " + panel.height);
        checkPlace();

        const rows = [1, 2, 3, 4, 5, 6].map(n => ({ publicId: "n" + n, eventType: "security.sign_in", title: "New sign-in " + n,
                                                    body: "From Kitchen", isRead: false, createdAt: "2026-12-20T10:00:00Z" }));
        f.api.routes = Object.assign({}, f.api.routes, { "GET /api/notifications/": ok({ data: rows }) });
        shell.notificationsPanel.center.refresh();
        tryVerify(() => panel.height >= 280);
        checkPlace();
        keyClick(Qt.Key_Escape);
        verify(bell.activeFocus);
    }

    function test_the_sidebar_shows_why_its_configuration_did_not_load() {
        const f = createShell({ routes: { "GET /api/user/sidebar-config/music": failure(500, "The server failed.") } });
        const notice = findChild(f.shell.sidebar, "sidebarConfigError");
        tryCompare(notice, "visible", true);
        compare(findChild(notice, "sidebarConfigErrorText").text, "The server failed.");
        f.api.routes = Object.assign({}, f.api.routes, baseRoutes());
        findChild(notice, "sidebarConfigRetry").activate();
        tryCompare(notice, "visible", false);
    }

    function test_another_account_gets_its_own_sidebar_and_layout() {
        const f = createShell({ routes: { "GET /api/user/recent": ok({ data: [{ publicId: "r1", songTitle: "Waterloo", albumPublicId: "a1" }] }) } });
        const sidebar = f.shell.sidebar;
        tryVerify(() => findChild(sidebar, "sidebarRecent-0") !== null);
        const configs = f.api.sent("/api/user/sidebar-config/music").length;
        compare(f.shell.contextPanelOpen, true);
        DesktopSelection.follow("album", "album-9");
        f.api.routes = Object.assign({}, f.api.routes, {
            "GET /api/user/recent": ok({ data: [{ publicId: "r2", songTitle: "SOS", albumPublicId: "a2" }] }),
            "GET /api/user/layout-preferences/": ok({ data: { version: 2, payload: { mode: "compact", activeTab: "queue" } } })
        });
        f.api.holding = ["/api/user/recent"];
        f.shell.loadAccount();
        // The client core begins the documents of an account anew.
        f.client.change(["preferences"]);
        compare(f.shell.contextPanel.details.kind, "");
        verify(findChild(sidebar, "sidebarRecent-0") === null);
        tryVerify(() => f.api.held.length === 1);
        f.api.held.forEach(answer => answer());
        tryVerify(() => findChild(sidebar, "sidebarRecent-0") !== null && findChild(sidebar, "sidebarRecent-0").title === "SOS");
        tryVerify(() => f.api.sent("/api/user/sidebar-config/music").length === configs + 1);
        tryCompare(f.shell, "contextPanelOpen", false);
    }

    function layoutAnswer(version, mode) {
        return ok({ data: { version: version, payload: { mode: mode, activeTab: "queue" } } });
    }

    function test_a_theme_and_layout_changed_by_another_client_arrive_on_any_page() {
        const mood = DesktopTheme.mood;
        const accent = DesktopTheme.accentName;
        const f = createShell({ routes: { "GET /api/user/layout-preferences/": layoutAnswer(1, "expanded") } });
        compare(f.shell.contextPanelOpen, true);
        f.api.routes = Object.assign({}, f.api.routes, {
            "GET /api/user/theme-mood/": ok({ mood: "cool" }),
            "GET /api/user/accent-color/": ok({ color: "rose" }),
            "GET /api/user/layout-preferences/": layoutAnswer(2, "compact")
        });
        f.client.change(["preferences"]);
        tryCompare(DesktopTheme, "mood", "cool");
        tryCompare(DesktopTheme, "accentName", "rose");
        tryCompare(f.shell, "contextPanelOpen", false);

        // The panel opens for a while without a save; the version that is applied already must not close it.
        f.shell.setContextPanelOpen(true);
        const reads = f.api.sent("/api/user/layout-preferences/").length;
        f.client.change(["preferences"]);
        tryVerify(() => f.api.sent("/api/user/layout-preferences/").length > reads);
        wait(20);
        compare(f.shell.contextPanelOpen, true);
        DesktopTheme.applyMood(mood);
        DesktopTheme.applyAccent(accent);
    }

    function test_a_layout_the_user_is_saving_is_not_replaced_by_a_live_read() {
        const f = createShell({ routes: { "GET /api/user/layout-preferences/": layoutAnswer(1, "expanded") } });
        f.api.holding = ["/api/user/layout-preferences/"];
        f.client.change(["preferences"]);
        tryVerify(() => f.api.held.length === 1);
        f.shell.toggleContextPanel();
        compare(f.shell.contextPanelOpen, false);
        f.api.held[0]();
        wait(20);
        compare(f.shell.contextPanelOpen, false);
    }
}
