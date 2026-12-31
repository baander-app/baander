import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Shell
import Baander.Test
import "fake_now_playing.js" as FakeNowPlaying

/** Several songs of a list at once: selecting them, the bar and the menu for them, and dragging them to other places. */
TestCase {
    id: testCase
    name: "DesktopSongSelection"
    when: windowShown
    width: 1440
    height: 900

    Component {
        id: controllerComponent
        QtObject {
            id: fake
            property var playbackQueue: QtObject {
                property var queue: ["One", "Two", "Three"].map((name, i) => ({ publicId: "track-" + i, title: "Track " + name, length: 200 }))
                property int currentIndex: 0
                readonly property var currentTrack: queue[currentIndex] || ({})
                property string sourceTitle: ""
                property var started: null
                function startPlaylist(id, name, tracks, index) { started = { name: name, tracks: tracks, index: index }; return true; }
            }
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
                function setVolume(level) { volume = level; }
                function insertIntoQueue(tracks, index) {
                    const queue = fake.playbackQueue.queue.slice();
                    queue.splice(index, 0, ...tracks);
                    fake.playbackQueue.queue = queue;
                    return true;
                }
                function insertAfterCurrent(tracks) { return insertIntoQueue(tracks, currentIndex + 1); }
                function addToQueue(tracks) {
                    const missing = tracks.filter(track => !fake.playbackQueue.queue.some(queued => queued.publicId === track.publicId));
                    insertIntoQueue(missing, fake.playbackQueue.queue.length);
                    return missing.length;
                }
            }
            property var lyricsModel: null
            readonly property var nowPlaying: FakeNowPlaying.of({ playbackQueue: playbackQueue, musicEngine: musicEngine })
            property bool playerOpen: false
            readonly property bool canUndoClearQueue: false
        }
    }

    Component {
        id: liveComponent
        QtObject {
            property bool ready: true
            property var families: []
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

    Component { id: authComponent; QtObject { property bool authenticated: true; property string publicId: "me" } }
    HeldKey { id: heldKey }
    Component { id: hostComponent; Item { height: 900 } }
    Component { id: shellComponent; DesktopShell {} }
    Component { id: clientComponent; ScriptedClient {} }

    /** Keeps the playlists as the server does. */
    Component {
        id: serverComponent
        QtObject {
            id: server
            property var requests: []
            /** The songs by the playlist's ID. */
            property var songs: ({ mine: ["a", "b", "c", "d", "e", "f"], trip: ["b"] })
            property var refused: null
            /** Changes wait in `held` for the test. */
            property bool holding: false
            property var held: []
            property var extra: []
            property int revision: 1

            function song(id) {
                return { publicId: id, title: "Song " + id.toUpperCase(), artistName: "ABBA", albumName: "Gold", length: 180, available: true };
            }
            function playlist(id) {
                return { publicId: id, name: id === "mine" ? "Mine" : "Road trip", ownerPublicId: "me", songCount: server.songs[id].length,
                         revision: "r" + server.revision, songs: server.songs[id].map((id, i) => Object.assign(server.song(id), { position: i })) };
            }
            function answer(method, path, body) {
                const parts = path.split("/");
                if (path === "/api/playlists/") return { data: ["mine", "trip"].map(server.playlist).concat(server.extra) };
                if (path.startsWith("/api/playlists/")) {
                    const id = parts[3];
                    const now = server.songs[id];
                    if (method === "GET") return { data: server.playlist(id) };
                    if (method === "POST" && parts[4] === "songs") server.keep(id, now.concat([body.songId]));
                    else if (method === "POST" && parts[4] === "reorder") server.keep(id, body.songIds);
                    else if (method === "DELETE") server.keep(id, now.filter(song => song !== parts[5]));
                    return { data: { revision: "r" + server.revision } };
                }
                return { data: [] };
            }
            function keep(id, songs) {
                server.songs = Object.assign({}, server.songs, { [id]: songs });
                server.revision += 1;
            }
            function request(method, path, body, query, callback) {
                if (method !== "GET") server.requests = server.requests.concat([method + " " + path]);
                if (server.refused !== null && method !== "GET" && path.includes(server.refused)) {
                    callback({ ok: false, status: 409, data: null, error: "The playlist is full.", errorCode: "" });
                } else {
                    const answer = () => callback({ ok: true, status: 200, data: server.answer(method, path, body), error: "" });
                    if (server.holding && method !== "GET") server.held = server.held.concat([answer]);
                    else answer();
                }
            }
        }
    }

    property var desktopClient: null
    property var desktopAuth: null

    /** A shell of this width with the member's own playlist of the songs A to F. */
    function open(width, server) {
        const host = createTemporaryObject(hostComponent, testCase.Window.window.contentItem, { width: width || 1440 });
        const controller = createTemporaryObject(controllerComponent, testCase);
        if (!server) server = createTemporaryObject(serverComponent, testCase);
        const client = createTemporaryObject(clientComponent, testCase, { server: server });
        tryCompare(client, "current", true);
        testCase.desktopClient = client;
        testCase.desktopAuth = createTemporaryObject(authComponent, testCase);
        const shell = createTemporaryObject(shellComponent, host, {
            controller: controller, client: client, live: createTemporaryObject(liveComponent, testCase),
            auth: testCase.desktopAuth, localSettings: createTemporaryObject(settingsComponent, testCase)
        });
        tryVerify(() => shell.routeView.currentScreen !== null);
        shell.navigate("/music/playlists/mine");
        tryVerify(() => shell.routeView.currentScreen.objectName === "musicPlaylistDetailPage" && shell.routeView.currentScreen.songs.length === 6);
        const page = shell.routeView.currentScreen;
        waitForItemPolished(page.tracks);
        tryVerify(() => page.tracks.itemAtIndex(5) !== null && page.tracks.itemAtIndex(5).y > 0);
        return { shell: shell, page: page, server: server, engine: controller.musicEngine, queue: controller.playbackQueue };
    }

    function click(f, index, modifiers) {
        const row = f.page.tracks.itemAtIndex(index);
        mouseClick(row, 200, row.height / 2, Qt.LeftButton, modifiers || Qt.NoModifier);
    }

    function chosen(f) { return f.page.selection.rows.chosen.map(song => song.publicId).join(""); }
    function order(f) { return f.page.songs.map(song => song.publicId).join(""); }

    /** The texts of the toasts from now on, and `act` for the button of the last one. */
    function toasts() {
        const heard = { texts: [], kind: "", act: null };
        DesktopToasts.host = { notify: (text, kind, actionText, action) => { heard.texts.push(text); heard.kind = kind; heard.act = action || null; } };
        return heard;
    }

    function cleanup() {
        DesktopToasts.host = null;
        DesktopTheme.textScale = 1;
    }

    /** Presses the row at `index` and carries it to the middle of `item`, or to `y` in it. */
    function carry(f, index, item, y) {
        const row = f.page.tracks.itemAtIndex(index);
        const middle = Qt.point(200, row.height / 2);
        mousePress(row, middle.x, middle.y);
        mouseMove(row, middle.x + 6, middle.y + 6);
        mouseMove(row, middle.x + 20, middle.y + 20);
        verify(DesktopSongDrag.active);
        // What appears for the drag is laid out before the pointer is there.
        wait(50);
        const place = item.mapToItem(row, item.width / 2, y === undefined ? item.height / 2 : y);
        mouseMove(row, place.x, place.y - 1);
        mouseMove(row, place.x, place.y);
        wait(50);
        return () => mouseRelease(row, place.x, place.y);
    }

    function test_the_mouse_selects_and_a_bar_offers_what_can_be_done() {
        const f = open();
        const bar = findChild(f.page, "musicSelectionBar");
        const height = f.page.contentScroll.height;
        click(f, 1);
        compare(chosen(f), "b");
        verify(!bar.visible, "one song has its menu");
        click(f, 2, Qt.ControlModifier);
        tryCompare(findChild(bar, "musicSelectionText"), "text", "2 songs · 6 min");
        click(f, 1);
        click(f, 3, Qt.ShiftModifier);
        click(f, 5, Qt.ControlModifier);
        click(f, 2, Qt.ControlModifier);
        compare(chosen(f), "bdf");
        verify(bar.visible);
        tryCompare(findChild(bar, "musicSelectionText"), "text", "3 songs · 9 min");
        verify(!findChild(bar, "musicSelectionText").truncated && !bar.compact);
        tryVerify(() => f.page.contentScroll.height < height, 1000, "the last song stays in sight above the bar");
        const row = f.page.tracks.itemAtIndex(3);
        verify(row.marked && row.Accessible.selected && findChild(row, "musicSelectedMark").visible);
        verify(!f.page.tracks.itemAtIndex(2).marked);
        // Its details are shown, which is not to be heard as selected.
        const shown = f.page.tracks.itemAtIndex(1);
        verify(shown.selected);
        click(f, 1, Qt.ControlModifier);
        verify(!shown.Accessible.selected);
        click(f, 1, Qt.ControlModifier);
        compare(f.queue.started, null);

        waitForItemPolished(bar.parent);
        mouseClick(findChild(bar, "musicSelectionQueue"));
        tryVerify(() => f.queue.queue.map(track => track.publicId).slice(3).join("") === "bdf");
        mouseClick(findChild(bar, "musicSelectionPlay"));
        tryVerify(() => f.queue.started !== null);
        compare(f.queue.started.tracks.map(track => track.publicId), ["b", "d", "f"]);
        mouseClick(findChild(bar, "musicSelectionClear"));
        compare(chosen(f), "");
        verify(!bar.visible);
    }

    function test_nothing_lies_over_the_bar_in_a_narrow_window() {
        const f = open(780);
        verify(f.shell.narrow);
        click(f, 1);
        f.shell.showContextTab("details");
        verify(f.shell.contextPanelOpen);
        // The panel lies over the right half of the page.
        mouseClick(f.page.tracks.itemAtIndex(3), 120, 10, Qt.LeftButton, Qt.ControlModifier);
        verify(!f.shell.contextPanelOpen);
        const bar = findChild(f.page, "musicSelectionBar");
        waitForItemPolished(bar.parent);
        const toasts = findChild(f.shell, "desktopToasts");
        f.shell.toasts.notify("Something happened.", "info");
        const toast = findChild(toasts, "desktopToast");
        tryVerify(() => toast.mapToItem(f.shell, 0, toast.height).y <= bar.mapToItem(f.shell, 0, 0).y);
    }

    function test_the_bar_has_words_where_they_fit_and_icons_elsewhere() {
        const f = open(DesktopTheme.layout.windowMinWidth);
        click(f, 0);
        click(f, 1, Qt.ControlModifier);
        const bar = findChild(f.page, "musicSelectionBar");
        const actions = ["Play", "Queue", "Playlist", "Favorite", "Remove"].map(name => findChild(bar, "musicSelection" + name));
        const names = () => actions.map(action => action.Accessible.name);
        const words = names();
        waitForItemPolished(actions[0].parent);
        compare(actions.map(action => [action.visible, action.label.visible, action.icon.visible, action.label.truncated].join()), actions.map(() => "true,true,false,false"), "a bar of " + bar.width);
        const text = findChild(bar, "musicSelectionText");
        verify(!text.truncated && text.mapToItem(bar, text.width, 0).x <= actions[0].mapToItem(bar, 0, 0).x);

        DesktopTheme.textScale = 1.5;
        waitForItemPolished(actions[0].parent);
        verify(actions.every(action => !action.label.visible && action.icon.visible));
        compare(names(), words);
        compare(new Set(actions.map(action => action.icon.path)).size, actions.length, "no two of them look the same");
    }

    function test_the_buttons_of_the_bar() {
        const f = open();
        const heard = toasts();
        click(f, 0);
        click(f, 1, Qt.ControlModifier);
        const bar = findChild(f.page, "musicSelectionBar");
        waitForItemPolished(bar.parent);
        mouseClick(findChild(bar, "musicSelectionQueue"));
        mouseClick(findChild(bar, "musicSelectionQueue"));
        compare(heard.texts, ["2 songs added to the queue.", "All 2 songs are already in the queue."]);
        compare(f.queue.queue.length, 5);
        mouseClick(findChild(bar, "musicSelectionFavorite"));
        tryCompare(f.server, "requests", ["PUT /api/user/songs/loved/a", "PUT /api/user/songs/loved/b"]);
        mouseClick(findChild(bar, "musicSelectionPlaylist"));
        const dialog = f.page.selection.addDialog;
        tryVerify(() => dialog.opened);
        compare(dialog.songTitle, "2 songs");
        dialog.close();
        tryVerify(() => !dialog.visible);

        // The bar goes with the songs, and the focus of its button to what is left.
        const remove = findChild(bar, "musicSelectionRemove");
        remove.forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Return);
        tryVerify(() => order(f) === "cdef");
        verify(!bar.visible);
        const focused = testCase.Window.window.activeFocusItem;
        verify(focused !== null && focused.visible && !DesktopKeys.holds(bar, focused));

        click(f, 0);
        click(f, 1, Qt.ControlModifier);
        remove.forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Escape);
        compare(chosen(f), "");
        verify(testCase.Window.window.activeFocusItem.visible);
    }

    function test_a_held_delete_key_and_a_slow_server_remove_songs_once() {
        const f = open();
        const heard = toasts();
        click(f, 0);
        click(f, 1, Qt.ControlModifier);
        f.server.holding = true;
        for (let i = 0; i < 3; ++i) keyClick(Qt.Key_Delete);
        tryVerify(() => f.server.held.length === 1);
        f.server.held[0]();
        tryVerify(() => f.server.held.length === 2);
        f.server.held[1]();
        tryVerify(() => order(f) === "cdef");
        compare(f.server.requests, ["DELETE /api/playlists/mine/songs/a", "DELETE /api/playlists/mine/songs/b"]);
        compare(heard.texts, ["2 songs removed."]);
        // The key is still down, and the focus has gone on to the next song.
        f.page.tracks.itemAtIndex(0).forceActiveFocus();
        for (let i = 0; i < 3; ++i) heldKey.repeat(f.page, Qt.Key_Delete);
        wait(50);
        compare(f.server.requests.length, 2);
    }

    function test_undo_works_from_another_page() {
        const f = open();
        const heard = toasts();
        click(f, 0);
        click(f, 3, Qt.ControlModifier);
        keyClick(Qt.Key_Delete);
        tryVerify(() => order(f) === "bcef");
        f.shell.navigate("/music/playlists");
        tryVerify(() => f.shell.routeView.currentScreen.objectName !== "musicPlaylistDetailPage");
        wait(50);
        heard.act();
        tryVerify(() => f.server.songs.mine.join("") === "abcdef");
        compare(heard.texts, ["2 songs removed.", "2 songs are back in the playlist."]);
    }

    function test_a_removal_that_stops_offers_undo_for_what_is_gone() {
        const f = open();
        const heard = toasts();
        click(f, 0);
        click(f, 2, Qt.ShiftModifier);
        f.server.refused = "songs/c";
        keyClick(Qt.Key_Delete);
        tryVerify(() => order(f) === "cdef");
        compare(heard.texts, ["2 of 3 songs were removed. The playlist is full."]);
        compare(heard.kind, "error");
        heard.act();
        tryVerify(() => order(f) === "abcdef");
    }

    function test_the_keyboard_selects() {
        const f = open();
        f.page.tracks.itemAtIndex(1).forceActiveFocus();
        const volume = f.engine.volume;
        keyClick(Qt.Key_Down, Qt.ShiftModifier);
        keyClick(Qt.Key_Down, Qt.ShiftModifier);
        compare(chosen(f), "bcd");
        verify(f.page.tracks.itemAtIndex(3).activeFocus);
        keyClick(Qt.Key_Up, Qt.ShiftModifier);
        compare(chosen(f), "bc");
        compare(f.engine.volume, volume);
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Down);
        keyClick(Qt.Key_Space, Qt.ControlModifier);
        compare(chosen(f), "bce");
        keyClick(Qt.Key_A, Qt.ControlModifier);
        compare(chosen(f), "abcdef");
        keyClick(Qt.Key_Escape);
        compare(chosen(f), "");
        verify(f.page.tracks.itemAtIndex(4).activeFocus);
    }

    function test_delete_removes_and_undo_brings_the_songs_back_to_their_places() {
        const f = open();
        click(f, 1);
        click(f, 3, Qt.ControlModifier);
        keyClick(Qt.Key_Delete);
        tryVerify(() => order(f) === "acef");
        tryVerify(() => findChild(f.shell, "desktopToastAction") !== null);
        compare(chosen(f), "");
        mouseClick(findChild(f.shell, "desktopToastAction"));
        tryVerify(() => order(f) === "abcdef");
    }

    function test_the_menu_is_about_all_selected_songs_or_the_one_beside_them() {
        const f = open();
        click(f, 0);
        click(f, 1, Qt.ControlModifier);
        const labels = function(index) {
            const row = f.page.tracks.itemAtIndex(index);
            mouseClick(row, 200, row.height / 2, Qt.RightButton);
            const menu = row.contextMenu.item;
            const kind = menu.kind;
            if (kind === "songs") menu.triggerForSelection("playlist:trip");
            menu.menu.close();
            return kind;
        };
        compare(labels(3), "song");
        compare(chosen(f), "ab");
        compare(labels(0), "songs");
        tryCompare(f.server, "requests", ["POST /api/playlists/trip/songs"]);
        compare(f.server.songs.trip, ["b", "a"]);
    }

    function test_songs_are_dragged_to_another_place_in_the_playlist() {
        const f = open();
        click(f, 0);
        click(f, 2, Qt.ControlModifier);
        const target = f.page.tracks.itemAtIndex(4);
        const drop = carry(f, 2, target, target.height - 4);
        compare(DesktopSongDrag.text, "2 songs");
        verify(findChild(f.page, "dropLine").visible);
        drop();
        verify(!DesktopSongDrag.active);
        tryVerify(() => order(f) === "bdeacf");
        compare(chosen(f), "ac");
        compare(f.queue.started, null);
    }

    function test_an_unselected_song_goes_alone_to_a_playlist_beside_the_icon_rail() {
        const f = open();
        f.shell.sidebar.collapsed = true;
        waitForItemPolished(f.page.tracks);
        click(f, 0);
        click(f, 1, Qt.ControlModifier);
        const row = f.page.tracks.itemAtIndex(3);
        // The places show once the drag has begun.
        const panel = findChild(f.shell, "desktopSongDropPanel");
        verify(!panel.visible);
        mousePress(row, 200, 10);
        mouseMove(row, 220, 20);
        mouseMove(row, 230, 30);
        compare(chosen(f), "d");
        compare(DesktopSongDrag.text, "Song D");
        verify(panel.visible && panel.width > f.shell.sidebar.width);
        tryVerify(() => findChild(panel, "dropPlaylist-trip") !== null);
        verify(findChild(panel, "dropPlaylist-mine") === null, "the songs are in this one");
        wait(50);
        const place = findChild(panel, "dropPlaylist-trip");
        const middle = place.mapToItem(row, place.width / 2, place.height / 2);
        mouseMove(row, middle.x, middle.y - 1);
        mouseMove(row, middle.x, middle.y);
        tryVerify(() => place.containsDrag);
        verify(!findChild(f.page, "dropLine").visible, "the page lies under the panel");
        mouseRelease(row, middle.x, middle.y);
        tryCompare(f.server, "requests", ["POST /api/playlists/trip/songs"]);
        compare(f.server.songs.trip, ["b", "d"]);
        verify(!panel.visible);
        compare(order(f), "abcdef");
    }

    /** A server with this many playlists beside the two. */
    function serverWith(count) {
        const server = createTemporaryObject(serverComponent, testCase);
        server.extra = Array.from({ length: count }, (_, i) => ({ publicId: "p" + i, name: "List " + i, ownerPublicId: "me", songCount: 0 }));
        server.songs = server.extra.reduce((songs, list) => Object.assign(songs, { [list.publicId]: [] }), Object.assign({}, server.songs));
        return server;
    }

    function test_a_short_drag_beside_the_icon_rail_drops_nothing() {
        const f = open(1440, serverWith(20));
        f.shell.sidebar.collapsed = true;
        waitForItemPolished(f.page.tracks);
        const list = findChild(f.shell, "dropPlaylists");
        // The first drag reads the playlists, so their places are there at once from then on.
        const release = carry(f, 0, f.page.header);
        tryVerify(() => list.count === 21);
        release();
        const panel = findChild(f.shell, "desktopSongDropPanel");
        let over = 0;
        for (let i = 0; i < 6; ++i) {
            const row = f.page.tracks.itemAtIndex(i);
            const x = 140 - row.mapToItem(null, 0, 0).x;
            mousePress(row, x, 20);
            mouseMove(row, x + 7, 24);
            mouseMove(row, x + 14, 24);
            verify(panel.visible);
            wait(20);
            const place = list.mapFromItem(row, x + 14, 24);
            if (place.y >= 0 && list.itemAt(place.x, place.y + list.contentY) !== null) ++over;
            mouseRelease(row, x + 14, 24);
        }
        verify(over > 2, "the pointer was over a playlist " + over + " times");
        compare(f.server.requests, []);
        // Further on it is meant.
        const row = f.page.tracks.itemAtIndex(1);
        mousePress(row, 200, 20);
        mouseMove(row, 180, 24);
        wait(50);
        const place = list.itemAt(20, list.contentY + 140);
        const middle = place.mapToItem(row, 100, place.height / 2);
        mouseMove(row, middle.x + 4, middle.y);
        mouseMove(row, middle.x, middle.y);
        tryVerify(() => place.containsDrag);
        mouseRelease(row, middle.x, middle.y);
        tryCompare(f.server, "requests", ["POST /api/playlists/" + place.modelData.publicId + "/songs"]);
    }

    function test_the_places_beside_the_playlists() {
        const f = open();
        const panel = findChild(f.shell, "desktopSongDropPanel");
        carry(f, 0, findChild(panel, "dropPlayNext"))();
        carry(f, 1, findChild(panel, "dropQueue"))();
        compare(f.queue.queue.map(track => track.title), ["Track One", "Song A", "Track Two", "Track Three", "Song B"]);
        carry(f, 2, findChild(panel, "dropNewPlaylist"))();
        const dialog = findChild(panel, "dropNewPlaylistDialog");
        tryVerify(() => dialog.opened);
        compare(dialog.songTitle, "Song C");
        dialog.close();
        tryVerify(() => !dialog.visible);
    }

    function test_a_drop_goes_to_the_playlist_that_has_scrolled_under_the_pointer() {
        const server = serverWith(40);
        const f = open(1440, server);
        const list = findChild(f.shell, "dropPlaylists");
        const release = carry(f, 0, f.page.header);
        tryVerify(() => list.count === 41);
        release();
        const drop = carry(f, 0, list, list.height - 10);
        tryVerify(() => list.contentY > 300);
        // The one that is lit is the one under the pointer, which has not moved.
        const lit = () => Array.from(list.contentItem.children).find(place => place.containsDrag === true);
        tryVerify(() => lit() !== undefined);
        const y = lit().mapFromItem(null, DesktopSongDrag.position.x, DesktopSongDrag.position.y).y;
        verify(y > -12 && y < lit().height + 12, y);
        const names = [lit().modelData.publicId];
        drop();
        tryVerify(() => server.requests.length === 1);
        const taken = server.requests[0].split("/")[3];
        verify(Math.abs(Number(taken.slice(1)) - Number(names[0].slice(1))) <= 1, taken + " is not " + names[0]);
    }

    function test_a_second_button_ends_the_drag_and_starts_nothing_data() {
        return [{ tag: "over another song", over: 4 }, { tag: "over the song itself", over: 0 }];
    }

    function test_a_second_button_ends_the_drag_and_starts_nothing(data) {
        const f = open();
        const row = f.page.tracks.itemAtIndex(0);
        const other = f.page.tracks.itemAtIndex(data.over);
        mousePress(row, 200, 10);
        mouseMove(row, 215, 20);
        mouseMove(row, 230, 30);
        verify(DesktopSongDrag.active);
        const place = other.mapToItem(row, 220, 20);
        mouseMove(row, place.x, place.y);
        heldKey.secondButton(other, 220, 20, true);
        verify(!DesktopSongDrag.active);
        verify(other.contextMenu.item === null, "no menu under a held button");
        const below = f.page.tracks.itemAtIndex(5).mapToItem(row, 240, 40);
        mouseMove(row, below.x, below.y - 4);
        mouseMove(row, below.x, below.y);
        verify(!DesktopSongDrag.active);
        heldKey.secondButton(row, below.x, below.y, false);
        mouseRelease(row, below.x, below.y);
        wait(50);
        compare(f.server.requests, []);
        compare(order(f), "abcdef");
    }

    function test_a_long_queue_stays_where_it_is_scrolled_to() {
        const f = open();
        f.queue.queue = Array.from({ length: 60 }, (_, i) => ({ publicId: "q" + i, title: "Track " + i, length: 100 }));
        f.shell.showContextTab("queue");
        const list = f.shell.contextPanel.queueList.listView;
        tryVerify(() => list.count === 60);
        waitForItemPolished(f.page.tracks);
        list.contentY = 900;
        waitForItemPolished(list);
        carry(f, 0, findChild(f.shell.contextPanel, "contextQueueDrop"))();
        tryVerify(() => f.queue.queue.length === 61);
        verify(Math.abs(list.contentY - 900) < 20, list.contentY);
    }

    function test_the_page_stays_as_it_is_under_a_drag() {
        const f = open();
        f.shell.setContextPanelOpen(false);
        waitForItemPolished(f.page.tracks);
        click(f, 0);
        const release = carry(f, 2, f.page.header);
        wait(Application.styleHints.mouseDoubleClickInterval + 100);
        verify(!f.shell.contextPanelOpen);
        release();
    }

    function test_the_queue_takes_songs_where_they_are_dropped() {
        const f = open();
        f.shell.showContextTab("queue");
        tryVerify(() => findChild(f.shell.contextPanel, "contextQueueRow-2") !== null);
        waitForItemPolished(f.page.tracks);
        const second = findChild(f.shell.contextPanel, "contextQueueRow-1");
        // The click on a song has opened its details.
        f.shell.showContextTab("details");
        wait(0);
        carry(f, 4, f.shell.contextPanel);
        compare(f.shell.contextPanel.activeTab, "queue");
        const row = f.page.tracks.itemAtIndex(4);
        const place = second.mapToItem(row, second.width / 2, 4);
        mouseMove(row, place.x, place.y);
        tryVerify(() => findChild(f.shell.contextPanel, "dropLine").visible);
        mouseRelease(row, place.x, place.y);
        tryVerify(() => f.queue.queue.length === 4);
        compare(f.queue.queue.map(track => track.title), ["Track One", "Song E", "Track Two", "Track Three"]);
    }

    function test_escape_and_a_place_that_takes_nothing_leave_everything_as_it_was() {
        const f = open();
        const target = f.page.tracks.itemAtIndex(4);
        const release = carry(f, 0, target);
        keyClick(Qt.Key_Escape);
        verify(!DesktopSongDrag.active);
        release();
        carry(f, 0, f.page.header)();
        verify(!DesktopSongDrag.active);
        compare(f.server.requests, []);
        compare(order(f), "abcdef");
        compare(f.queue.started, null);
    }

    function test_a_playlist_refuses_songs_or_has_some_of_them() {
        const f = open();
        click(f, 0);
        click(f, 2, Qt.ShiftModifier);
        f.server.refused = "trip/songs";
        const texts = [];
        const host = { notify: (text, kind) => texts.push([text, kind]) };
        const shell = DesktopToasts.host;
        DesktopToasts.host = host;
        const row = f.page.tracks.itemAtIndex(0);
        mouseClick(row, 200, row.height / 2, Qt.RightButton);
        row.contextMenu.item.triggerForSelection("playlist:trip");
        tryVerify(() => texts.length === 1);
        compare(texts[0], ["The playlist is full.", "error"]);
        f.server.refused = null;
        row.contextMenu.item.triggerForSelection("playlist:trip");
        tryVerify(() => texts.length === 2);
        compare(texts[1], ["2 songs added to Road trip. 1 was already in it.", "success"]);
        DesktopToasts.host = shell;
    }
}
