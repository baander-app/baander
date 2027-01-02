import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopContextMenus"
    when: windowShown
    width: 1200
    height: 800

    readonly property var uuidPattern: /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/

    function ok(data, status) {
        return {
            ok: true, status: status || 200, data: data, error: "", errorCode: "",
            errorReason: "", retryAfterSeconds: 0, networkError: 0
        };
    }

    function failure(status, message) {
        return {
            ok: false, status: status || 500, data: null, error: message || "Request failed.",
            errorCode: String(status || 500), errorReason: "", retryAfterSeconds: 0, networkError: 0
        };
    }

    function envelope(data, meta) {
        return { data: data, meta: meta || undefined };
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var routes: ({})
            property var requests: []
            /** While true, answers wait in `held` until the test calls them. */
            property bool holding: false
            property var held: []

            function respond(method, path, body, query, callback) {
                requests = requests.concat([{ method: method, path: path, body: body || ({}), query: query || ({}) }]);
                const key = method + " " + path;
                let handler = routes[key];
                if (handler === undefined) handler = routes["*"];
                let response;
                if (typeof handler === "function") response = handler(body, query, path, method);
                else if (handler !== undefined) response = handler;
                else response = failure(404, "Unexpected request " + key);
                if (holding) held = held.concat([function() { callback(response); }]);
                else if (typeof callback === "function") callback(response);
            }

            function get(path, callback) { respond("GET", path, null, {}, callback); }
            function getWithQuery(path, query, callback) { respond("GET", path, null, query, callback); }
            function post(path, body, callback) { respond("POST", path, body, {}, callback); }
            function put(path, body, callback) { respond("PUT", path, body, {}, callback); }
            function patch(path, body, callback) { respond("PATCH", path, body, {}, callback); }
            function remove(path, body, callback) { respond("DELETE", path, body, {}, callback); }

            function requestsFor(method, path) {
                const out = [];
                for (let i = 0; i < requests.length; ++i) {
                    if (requests[i].method === method && requests[i].path === path) out.push(requests[i]);
                }
                return out;
            }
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
                property var calls: []

                function startPlaylist(id, name, tracks, startIndex) {
                    calls = calls.concat([{ fn: "startPlaylist", id: id, name: name, tracks: tracks, index: startIndex }]);
                    queue = tracks.slice();
                    currentIndex = 0;
                    currentTrack = tracks.length > 0 ? tracks[0] : ({});
                    currentTitle = currentTrack.title || "";
                    currentSubtitle = currentTrack.artistName || "";
                    sourceTitle = name;
                    playing = tracks.length > 0;
                    hasQueue = tracks.length > 0;
                    return tracks.length > 0;
                }
                function playAt(index) { calls = calls.concat([{ fn: "playAt", index: index }]); currentIndex = index; }
                function previous() {}
                function next() {}
                function togglePlaying() {}
                function clear() {}
            }
            property QtObject musicEngine: QtObject {
                property var inserted: []
                property var appended: []
                function insertAfterCurrent(tracks) { inserted = inserted.concat([tracks]); return true; }
                function addToQueue(tracks) { appended = appended.concat([tracks]); return tracks.length; }
            }
            property QtObject party: QtObject {
                property var entered: []
                function enter(id) { entered = entered.concat([id]); }
            }
        }
    }

    Component {
        id: fakeRouterComponent
        QtObject {
            property var navigations: []
            function navigate(path) { navigations = navigations.concat([String(path)]); }
        }
    }

    Component {
        id: fakeAuthComponent
        QtObject {
            property string publicId: ""
            property bool isAdmin: false
            property bool guest: false
        }
    }

    Component {
        id: toastHostComponent
        QtObject {
            property var shown: []
            function notify(text, kind) { shown = shown.concat([{ text: String(text), kind: String(kind) }]); }
        }
    }

    /** Stands in for the shell, which hosts the toasts in the application. */
    function toastHost() {
        const host = createTemporaryObject(toastHostComponent, testCase);
        DesktopToasts.host = host;
        return host;
    }

    function cleanup() { DesktopToasts.host = null; }

    function openMenu(kind, item, routes, extra) {
        const parent = testCase.Window.window.contentItem;
        const setup = {
            api: createApi(routes),
            controller: createTemporaryObject(fakeControllerComponent, parent),
            router: createTemporaryObject(fakeRouterComponent, parent),
            auth: createTemporaryObject(fakeAuthComponent, parent, extra || {})
        };
        const host = createTemporaryObject(contextMenuHostComponent, parent, {
            client: createClient(setup.api, extra), controller: setup.controller, router: setup.router, auth: setup.auth
        });
        setup.menuRoot = host.menu;
        setup.menuRoot.openFor(10, 10, kind, item);
        tryVerify(() => setup.menuRoot.favoriteKnown || setup.menuRoot.favoriteError);
        tryCompare(setup.menuRoot.party, "loaded", true);
        return setup;
    }

    Component { id: clientComponent; ScriptedClient {} }

    /** The client core over the same routes, for an account with these facts. */
    function createClient(api, account) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api, account: account || {} });
        tryCompare(client, "current", true);
        tryVerify(() => client.accountReads > 0);
        return client;
    }

    function createApi(routes) {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        api.routes = routes || ({});
        return api;
    }

    function songRoutes(extra) {
        const routes = {
            "GET /api/user/songs/loved/state": ok(envelope({ song1: false })),
            "GET /api/playlists/": ok(envelope([{ publicId: "pl1", name: "Chill" }], { total: 1, limit: 100, offset: 0 })),
            "GET /api/playlists/pl1": ok(envelope({ publicId: "pl1", name: "Chill", songs: [] })),
            "POST /api/playlists/pl1/songs": ok(envelope({}), 201),
            "PUT /api/user/songs/loved/song1": ok(envelope({ favorited: true })),
            "DELETE /api/user/songs/loved/song1": ok(envelope({ favorited: false })),
            "GET /api/songs/song1/lyrics": ok(envelope({
                plainLyrics: "Hello\nWorld", syncedLyrics: "", isInstrumental: false, source: "lrclib"
            }))
        };
        if (extra) for (const key in extra) routes[key] = extra[key];
        return routes;
    }

    function sampleSong() {
        return {
            publicId: "song1", title: "Song One", artistName: "Artist One", albumName: "Album One",
            albumId: "album1", artistId: "artist1", available: true, length: 200,
            artworkUrl: "http://baander.app/cover.jpg"
        };
    }

    function entryIndex(menuRoot, id) {
        const model = menuRoot.menuModel || [];
        for (let i = 0; i < model.length; ++i) {
            if (model[i] && String(model[i].id || "") === id) return i;
        }
        return -1;
    }

    function triggerMenuId(menuRoot, id) {
        const index = entryIndex(menuRoot, id);
        verify(index >= 0);
        menuRoot.menu.triggerIndex(index);
    }

    Component { id: menuComponent; DesktopMenu {} }

    Component {
        id: selectionHostComponent
        QtObject {
            property var selected: []
            function selectItem(kind, publicId) { selected = [kind, publicId]; }
        }
    }

    function test_a_submenu_opens_under_the_pointer_and_closes_beside_it() {
        const menu = createTemporaryObject(menuComponent, testCase.Window.window.contentItem, {
            model: [{ id: "play", label: "Play" }, { id: "add", label: "Add to Playlist", submenu: [{ id: "p1", label: "Chill" }] }]
        });
        menu.showAt(20, 20);
        tryCompare(menu, "opened", true);
        const entryAt = index => menu.listView.itemAtIndex(index);
        tryVerify(() => entryAt(1) !== null);
        mouseMove(entryAt(1), 20, 8);
        tryCompare(menu, "submenuOpen", true);
        compare(menu.listView.currentIndex, 1);
        tryVerify(() => menu.submenuListView.itemAtIndex(0) !== null);
        // The submenu has its place from the next frame on. Hidden items wait for ever.
        waitForPolish(testCase.Window.window, 50);
        // Across another entry into the submenu, which stays.
        mouseMove(entryAt(0), 200, 8);
        mouseMove(menu.submenuListView.itemAtIndex(0), 20, 8);
        wait(200);
        compare(menu.submenuOpen, true);
        compare(menu.listView.currentIndex, 1);
        mouseMove(entryAt(0), 20, 8);
        tryCompare(menu, "submenuOpen", false);
        compare(menu.listView.currentIndex, 0);
        menu.close();
    }

    function test_desktop_menu_submenu_opens_and_triggers_leaf() {
        const menu = createTemporaryObject(menuComponent, testCase.Window.window.contentItem, {
            model: [
                { id: "add", label: "Add to Playlist", submenu: [
                    { id: "playlist:pl1", label: "Chill" },
                    { separator: true },
                    { id: "choosePlaylist", label: "Choose Playlist…" }
                ] },
                { id: "info", label: "Get Info" }
            ]
        });
        let triggered = "";
        menu.triggered.connect(function(id) { triggered = id; });
        menu.showAt(20, 20);
        wait(0);
        compare(menu.opened, true);
        menu.triggerIndex(0);
        wait(0);
        compare(triggered, "");
        compare(menu.opened, true);
        compare(menu.submenuOpen, true);
        compare(menu.submenuIndex, 0);
        compare(menu.submenuListView.count, 3);
        verify(menu.width > 220);
        menu.triggerSubmenuIndex(0);
        wait(0);
        compare(triggered, "playlist:pl1");
        compare(menu.opened, false);
        compare(menu.width, 220);
        menu.showAt(20, 20);
        wait(0);
        compare(menu.width, 220);
        menu.close();
    }

    function test_desktop_menu_grows_for_entries_that_arrive_while_it_is_open() {
        const menu = createTemporaryObject(menuComponent, testCase.Window.window.contentItem, {
            model: [{ id: "a", label: "A" }, { id: "b", label: "B" }]
        });
        menu.showAt(20, 700);
        wait(0);
        const entries = [];
        for (let i = 0; i < 8; ++i) entries.push({ id: "entry" + i, label: "Entry " + i });
        menu.model = entries;
        waitForRendering(menu.contentItem);
        verify(menu.listView.height >= menu.listView.contentHeight);
        const bottom = menu.contentItem.mapToItem(testCase.Window.window.contentItem, 0, menu.contentItem.height).y;
        verify(bottom <= testCase.Window.window.contentItem.height);
        menu.close();
    }

    function test_desktop_menu_shows_where_more_entries_are() {
        const entries = [];
        for (let i = 0; i < 40; ++i) entries.push({ id: "entry" + i, label: "Entry " + i });
        const menu = createTemporaryObject(menuComponent, testCase.Window.window.contentItem, { model: entries });
        menu.showAt(20, 20);
        const window = testCase.Window.window.contentItem;
        compare(menu.height, window.height - 16);
        const above = findChild(menu.contentItem, "menuMoreAbove");
        const below = findChild(menu.contentItem, "menuMoreBelow");
        tryCompare(below, "visible", true);
        compare(above.visible, false);
        verify(!findChild(menu.contentItem, "submenuMoreBelow").visible);

        // The arrow keys never leave the current entry under an arrow.
        for (let i = 0; i < 30; ++i) menu.moveActive(1);
        compare(menu.listView.currentIndex, 30);
        const entry = menu.listView.itemAtIndex(30);
        verify(entry.mapToItem(menu.contentItem, 0, entry.height).y <= below.y);
        compare(above.visible, true);
        menu.moveActive(-1);
        menu.listView.positionViewAtEnd();
        compare(below.visible, false);
        menu.close();

        menu.model = entries.slice(0, 5);
        menu.showAt(20, 20);
        compare(menu.height, 5 * 32 + 4 * 2 + 8);
        compare(above.visible || below.visible, false);
        menu.close();
    }

    Component {
        id: contextMenuHostComponent
        Item {
            width: 600
            height: 500
            property var client: null
            property var controller: null
            property var router: null
            property var auth: null
            property alias menu: menu
            DesktopItemContextMenu {
                id: menu
                anchors.fill: parent
                client: parent.client
                controller: parent.controller
                router: parent.router
                auth: parent.auth
            }
        }
    }

    function test_song_context_menu_actions_playlists_favorite_lyrics_and_info() {
        const api = createApi(songRoutes());
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const host = createTemporaryObject(contextMenuHostComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: router, auth: auth
        });
        const menuRoot = host.menu;
        menuRoot.openFor(10, 10, "song", sampleSong());
        wait(0);
        compare(menuRoot.menu.opened, true);
        tryCompare(menuRoot, "favoriteKnown", true);
        tryCompare(menuRoot, "playlistsLoading", false);
        compare(menuRoot.favorite, false);
        verify(entryIndex(menuRoot, "play") >= 0);
        verify(entryIndex(menuRoot, "goToAlbum") >= 0);
        verify(entryIndex(menuRoot, "goToArtist") >= 0);
        verify(entryIndex(menuRoot, "lyrics") >= 0);
        compare(menuRoot.playlists.length, 1);
        const keysOf = id => menuRoot.menuModel[entryIndex(menuRoot, id)].shortcut;
        compare(["play", "lyrics", "info"].map(keysOf), ["Space", "L", "I"]);

        menuRoot.menu.close();
        triggerMenuId(menuRoot, "playNext");
        compare(controller.musicEngine.inserted.length, 1);
        compare(controller.musicEngine.inserted[0][0].publicId, "song1");

        triggerMenuId(menuRoot, "playLast");
        compare(controller.musicEngine.appended.length, 1);
        compare(controller.musicEngine.appended[0][0].publicId, "song1");

        triggerMenuId(menuRoot, "play");
        compare(controller.playbackQueue.calls.length, 1);
        compare(controller.playbackQueue.calls[0].fn, "startPlaylist");
        compare(controller.playbackQueue.calls[0].tracks[0].publicId, "song1");

        for (const id of ["goToSong", "goToAlbum", "goToArtist"]) triggerMenuId(menuRoot, id);
        compare(router.navigations, ["/music/songs/song1", "/music/albums/album1", "/music/artists/artist1"]);

        const addIndex = entryIndex(menuRoot, "addToPlaylist");
        verify(addIndex >= 0);
        menuRoot.menu.triggerIndex(addIndex);
        wait(0);
        compare(menuRoot.menu.submenuOpen, true);
        const submenu = menuRoot.menu.submenuModel;
        compare(submenu[0].id, "playlist:pl1");
        compare(submenu[0].label, "Chill");
        menuRoot.menu.triggerSubmenuIndex(0);
        tryVerify(() => api.requestsFor("POST", "/api/playlists/pl1/songs").length === 1);
        const addRequest = api.requestsFor("POST", "/api/playlists/pl1/songs")[0];
        verify(addRequest !== undefined);
        compare(addRequest.body.songId, "song1");

        const addAgainIndex = entryIndex(menuRoot, "addToPlaylist");
        menuRoot.menu.triggerIndex(addAgainIndex);
        wait(0);
        let chooseIndex = -1;
        for (let i = 0; i < menuRoot.menu.submenuModel.length; ++i) {
            if (menuRoot.menu.submenuModel[i].id === "choosePlaylist") chooseIndex = i;
        }
        verify(chooseIndex >= 0);
        menuRoot.menu.triggerSubmenuIndex(chooseIndex);
        wait(0);
        compare(menuRoot.addDialog.opened, true);
        compare(menuRoot.addDialog.songIds, ["song1"]);
        menuRoot.addDialog.close();

        triggerMenuId(menuRoot, "favorite");
        tryCompare(menuRoot, "favorite", true);
        compare(api.requestsFor("PUT", "/api/user/songs/loved/song1").length, 1);
        compare(menuRoot.favoriteLabel(), "Remove from Favorites");
        triggerMenuId(menuRoot, "favorite");
        tryCompare(menuRoot, "favorite", false);
        compare(api.requestsFor("DELETE", "/api/user/songs/loved/song1").length, 1);

        triggerMenuId(menuRoot, "lyrics");
        wait(0);
        compare(menuRoot.lyricsDialog.opened, true);
        tryCompare(menuRoot.lyricsDialog, "state", "ready");
        compare(menuRoot.lyricsDialog.plainText.text, "Hello\nWorld");
        menuRoot.lyricsDialog.close();

        const shell = createTemporaryObject(selectionHostComponent, testCase);
        DesktopSelection.host = shell;
        triggerMenuId(menuRoot, "info");
        DesktopSelection.host = null;
        compare(shell.selected, ["song", "song1"]);
    }

    function test_album_and_artist_context_menu_actions() {
        const api = createApi({
            "GET /api/user/albums/loved/state": ok(envelope({ album1: true })),
            "DELETE /api/user/albums/loved/album1": ok(envelope({ favorited: false })),
            "GET /api/user/artists/loved/state": ok(envelope({ artist1: false })),
            "PUT /api/user/artists/loved/artist1": ok(envelope({ favorited: true })),
            "GET /api/albums/album1": ok(envelope({
                publicId: "album1", title: "Album One", artists: [{ publicId: "artist1", name: "Artist One" }],
                songs: [
                    { publicId: "song1", title: "Song One", albumId: "album1", artistName: "Artist One", albumName: "Album One", available: true, length: 200 },
                    { publicId: "song2", title: "Song Two", albumId: "album1", artistName: "Artist One", albumName: "Album One", available: true, length: 180 }
                ]
            })),
            "GET /api/playlists/": ok(envelope([])),
            "GET /api/songs/": ok(envelope([
                { publicId: "song3", title: "Song Three", albumId: "album2", artistName: "Artist One", albumName: "Other", available: true, length: 160 }
            ], { next_cursor: null, has_next_page: false, total: 1 }))
        });
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const host = createTemporaryObject(contextMenuHostComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: router, auth: auth
        });
        const menuRoot = host.menu;
        const album = {
            publicId: "album1", title: "Album One", year: 2020,
            artists: [{ publicId: "artist1", name: "Artist One" }]
        };
        menuRoot.openFor(10, 10, "album", album);
        wait(0);
        verify(entryIndex(menuRoot, "playAll") >= 0);
        verify(entryIndex(menuRoot, "shuffleAll") >= 0);
        verify(entryIndex(menuRoot, "addToPlaylist") >= 0);
        tryCompare(menuRoot, "favorite", true);
        compare(menuRoot.favoriteLabel(), "Remove from Favorites");
        menuRoot.menu.close();

        triggerMenuId(menuRoot, "playNext");
        tryVerify(() => controller.musicEngine.inserted.length === 1);
        compare(controller.musicEngine.inserted[0].length, 2);
        compare(controller.musicEngine.inserted[0][0].publicId, "song1");

        triggerMenuId(menuRoot, "playLast");
        tryVerify(() => controller.musicEngine.appended.length === 1);
        compare(controller.musicEngine.appended[0].length, 2);

        triggerMenuId(menuRoot, "playAll");
        tryVerify(() => controller.playbackQueue.calls.length === 1);
        compare(controller.playbackQueue.calls[0].id, "album1");
        compare(controller.playbackQueue.calls[0].tracks.length, 2);

        triggerMenuId(menuRoot, "goToArtist");
        compare(router.navigations[0], "/music/artists/artist1");

        triggerMenuId(menuRoot, "favorite");
        tryCompare(menuRoot, "favorite", false);
        compare(api.requestsFor("DELETE", "/api/user/albums/loved/album1").length, 1);

        menuRoot.openFor(10, 10, "artist", { publicId: "artist1", name: "Artist One" });
        tryCompare(menuRoot, "favoriteKnown", true);
        menuRoot.menu.close();
        triggerMenuId(menuRoot, "shuffleAll");
        tryVerify(() => controller.playbackQueue.calls.length === 2);
        compare(controller.playbackQueue.calls[1].tracks[0].publicId, "song3");
        triggerMenuId(menuRoot, "playAll");
        tryVerify(() => controller.playbackQueue.calls.length === 3);
        compare(controller.playbackQueue.calls[2].id, "artist1");
        triggerMenuId(menuRoot, "favorite");
        tryVerify(() => api.requestsFor("PUT", "/api/user/artists/loved/artist1").length === 1);
    }

    function test_party_entries_start_in_room_and_add_to_active_party() {
        let activeSessions = [];
        const api = createApi(songRoutes({
            "GET /api/user/settings": ok(envelope([{ key: "party.may_host", value: true }])),
            "GET /api/party/rooms": ok(envelope([{ publicId: "room1", name: "Friday" }])),
            "GET /api/party/sessions/": function() { return ok(envelope(activeSessions.slice())); },
            "POST /api/party/sessions/": ok(envelope({ publicId: "party-new" }), 201),
            "POST /api/party/sessions/party-active/queue": ok(envelope({}))
        }));
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const host = createTemporaryObject(contextMenuHostComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: router, auth: auth
        });
        const menuRoot = host.menu;
        menuRoot.openFor(10, 10, "song", sampleSong());
        tryCompare(menuRoot.party, "mayHost", true);
        compare(menuRoot.party.rooms.length, 1);
        verify(entryIndex(menuRoot, "partyStart") >= 0);
        verify(entryIndex(menuRoot, "partyStartInRoom") >= 0);
        compare(entryIndex(menuRoot, "partyAdd"), -1);

        triggerMenuId(menuRoot, "partyStart");
        tryVerify(() => router.navigations.length === 1);
        let startRequests = api.requestsFor("POST", "/api/party/sessions/");
        compare(startRequests.length, 1);
        compare(startRequests[0].body.kind, "jam");
        compare(startRequests[0].body.item.type, "song");
        compare(startRequests[0].body.item.id, "song1");
        compare(router.navigations, ["/party/party-new"]);
        compare(controller.party.entered, ["party-new"]);

        menuRoot.openFor(10, 10, "song", sampleSong());
        tryCompare(menuRoot.party, "loaded", true);
        const roomIndex = entryIndex(menuRoot, "partyStartInRoom");
        verify(roomIndex >= 0);
        menuRoot.menu.triggerIndex(roomIndex);
        wait(0);
        compare(menuRoot.menu.submenuOpen, true);
        compare(menuRoot.menu.submenuModel[0].id, "partyRoom:room1");
        menuRoot.menu.triggerSubmenuIndex(0);
        tryVerify(() => api.requestsFor("POST", "/api/party/sessions/").length === 2);
        startRequests = api.requestsFor("POST", "/api/party/sessions/");
        compare(startRequests[1].body.roomId, "room1");

        activeSessions = [{ publicId: "party-active", kind: "jam" }];
        menuRoot.openFor(10, 10, "song", sampleSong());
        tryCompare(menuRoot.party, "followedPartyId", "party-active");
        verify(entryIndex(menuRoot, "partyAdd") >= 0);
        triggerMenuId(menuRoot, "partyAdd");
        tryVerify(() => api.requestsFor("POST", "/api/party/sessions/party-active/queue").length === 1);
        const addRequests = api.requestsFor("POST", "/api/party/sessions/party-active/queue");
        compare(addRequests[0].body.item.type, "song");
        compare(addRequests[0].body.item.id, "song1");
        verify(uuidPattern.test(addRequests[0].body.requestId));
        triggerMenuId(menuRoot, "partyAdd");
        tryVerify(() => api.requestsFor("POST", "/api/party/sessions/party-active/queue").length === 2);
        const repeated = api.requestsFor("POST", "/api/party/sessions/party-active/queue")[1];
        verify(uuidPattern.test(repeated.body.requestId));
        verify(repeated.body.requestId !== addRequests[0].body.requestId);
    }

    function test_guest_adds_to_the_party_they_follow_but_cannot_start_one() {
        const toasts = toastHost();
        const setup = openMenu("song", sampleSong(), songRoutes({
            "GET /api/party/sessions/": ok(envelope([{ publicId: "party-active", kind: "jam" }])),
            "POST /api/party/sessions/party-active/queue": ok(envelope({}))
        }), { guest: true });
        compare(entryIndex(setup.menuRoot, "partyStart"), -1);
        compare(entryIndex(setup.menuRoot, "partyStartInRoom"), -1);
        triggerMenuId(setup.menuRoot, "partyAdd");
        tryVerify(() => toasts.shown.length === 1);
        compare(setup.api.requestsFor("POST", "/api/party/sessions/party-active/queue").length, 1);
        compare(toasts.shown[0].text, "Added to the party.");
        compare(toasts.shown[0].kind, "success");
    }

    function test_failed_menu_actions_show_one_toast_with_the_server_message_data() {
        const album = { publicId: "album1", title: "Album One", artists: [{ publicId: "artist1", name: "Artist One" }] };
        const artist = { publicId: "artist1", name: "Artist One" };
        const jam = { "GET /api/party/sessions/": ok(envelope([{ publicId: "party-active", kind: "jam" }])) };
        const host = { "GET /api/user/settings": ok(envelope([{ key: "party.may_host", value: true }])) };
        const albumState = { "GET /api/user/albums/loved/state": ok(envelope({ album1: false })) };
        const artistState = { "GET /api/user/artists/loved/state": ok(envelope({ artist1: false })) };
        return [
            { tag: "favorite", kind: "song", item: sampleSong(), entry: "favorite",
              path: "PUT /api/user/songs/loved/song1", state: {} },
            { tag: "playlist", kind: "song", item: sampleSong(), entry: "playlist:pl1",
              path: "POST /api/playlists/pl1/songs", state: {} },
            { tag: "party queue", kind: "song", item: sampleSong(), entry: "partyAdd",
              path: "POST /api/party/sessions/party-active/queue", state: jam },
            { tag: "party start", kind: "song", item: sampleSong(), entry: "partyStart",
              path: "POST /api/party/sessions/", state: host },
            { tag: "album songs", kind: "album", item: album, entry: "playAll",
              path: "GET /api/albums/album1", state: albumState },
            { tag: "album to playlist", kind: "album", item: album, entry: "playlist:pl1",
              path: "GET /api/albums/album1", state: albumState },
            { tag: "artist songs", kind: "artist", item: artist, entry: "shuffleAll",
              path: "GET /api/songs/", state: artistState }
        ];
    }

    function test_failed_menu_actions_show_one_toast_with_the_server_message(row) {
        const toasts = toastHost();
        const routes = songRoutes(row.state);
        routes[row.path] = failure(409, "The server says no to " + row.tag + ".");
        const setup = openMenu(row.kind, row.item, routes);
        setup.menuRoot.trigger(row.entry);
        tryVerify(() => toasts.shown.length === 1);
        compare(toasts.shown[0].text, "The server says no to " + row.tag + ".");
        compare(toasts.shown[0].kind, "error");
        compare(setup.controller.playbackQueue.calls.length, 0);
    }

    function test_favorite_failure_shows_after_the_menu_moved_to_another_item() {
        const toasts = toastHost();
        const setup = openMenu("song", sampleSong(), songRoutes({
            "PUT /api/user/songs/loved/song1": failure(503, "Favorites are offline.")
        }));
        setup.api.holding = true;
        setup.menuRoot.trigger("favorite");
        tryVerify(() => setup.api.held.length === 1);
        setup.api.holding = false;
        const other = sampleSong();
        other.publicId = "song2";
        setup.menuRoot.openFor(10, 10, "song", other);
        setup.api.held[0]();
        tryVerify(() => toasts.shown.length === 1);
        compare(toasts.shown[0].text, "Favorites are offline.");
        compare(setup.menuRoot.favoriteBusy, false);
    }

    function test_only_playlists_that_take_songs_are_offered() {
        const setup = openMenu("song", sampleSong(), songRoutes({ "GET /api/playlists/": ok(envelope([
            { publicId: "pl1", name: "Chill", ownerPublicId: "viewer1" },
            { publicId: "pl2", name: "Newest", ownerPublicId: "viewer1", isSmart: true },
            { publicId: "pl3", name: "Theirs", ownerPublicId: "viewer2", collaboratorPublicIds: ["viewer1"] },
            { publicId: "pl4", name: "Ours", ownerPublicId: "viewer2", collaboratorPublicIds: ["viewer1"], isCollaborative: true }
        ], { total: 4 })) }), { publicId: "viewer1" });
        tryCompare(setup.menuRoot, "playlistsLoading", false);
        const submenu = setup.menuRoot.menuModel[entryIndex(setup.menuRoot, "addToPlaylist")].submenu;
        compare(submenu.filter(entry => entry.label).map(entry => entry.label), ["Chill", "Ours", "Choose Playlist…"]);
    }

    function test_choosing_a_playlist_for_an_album_adds_all_its_songs() {
        const setup = openMenu("album", { publicId: "album1", title: "Album One" }, songRoutes({
            "GET /api/user/albums/loved/state": ok(envelope({ album1: false })),
            "GET /api/albums/album1": ok(envelope({
                publicId: "album1", songs: [{ publicId: "song1" }, { publicId: "song2" }, { publicId: "song3" }]
            })),
            "POST /api/playlists/pl1/songs": ok(envelope({}), 201)
        }));
        const dialog = setup.menuRoot.addDialog;
        setup.menuRoot.trigger("choosePlaylist");
        tryCompare(dialog, "opened", true);
        compare(dialog.songTitle, "Album One");
        dialog.addToPlaylist("pl1", "Chill");
        tryCompare(dialog, "opened", false);
        const added = setup.api.requestsFor("POST", "/api/playlists/pl1/songs");
        compare(added.map(function(request) { return request.body.songId; }), ["song1", "song2", "song3"]);
    }

    function test_empty_album_shows_one_toast_data() {
        return ["playAll", "playNext", "playlist:pl1", "choosePlaylist"].map(function(entry) {
            return { tag: entry, entry: entry };
        });
    }

    function test_empty_album_shows_one_toast(row) {
        const toasts = toastHost();
        const setup = openMenu("album", { publicId: "album1", title: "Album One" }, songRoutes({
            "GET /api/user/albums/loved/state": ok(envelope({ album1: false })),
            "GET /api/albums/album1": ok(envelope({ publicId: "album1", songs: [] }))
        }));
        setup.menuRoot.trigger(row.entry);
        tryVerify(() => toasts.shown.length === 1);
        compare(toasts.shown[0].text, "This album has no songs.");
        compare(setup.menuRoot.addDialog.opened, false);
    }

    function test_song_that_cannot_join_the_queue_shows_a_toast() {
        const toasts = toastHost();
        const setup = openMenu("song", sampleSong(), songRoutes());
        setup.controller.musicEngine = null;
        setup.menuRoot.trigger("playNext");
        compare(toasts.shown.length, 1);
        compare(toasts.shown[0].kind, "error");
    }

    Component {
        id: rowHostComponent
        Item {
            width: 800
            height: 600
            property var client: null
            property var controller: null
            property var router: null
            property var auth: null
            property alias row: row
            property alias cover: cover
            MusicTrackRow {
                id: row
                x: 0
                y: 0
                width: 700
                height: 52
                numberText: "1"
                title: "Song One"
                subtitle: "Artist One · Album One"
                durationText: "3:20"
                songData: ({ publicId: "song1", title: "Song One", artistName: "Artist One", albumName: "Album One", albumId: "album1", available: true, length: 200 })
                client: parent.client
                controller: parent.controller
                router: parent.router
                auth: parent.auth
            }
            MusicCoverCard {
                id: cover
                x: 0
                y: 100
                width: 168
                height: 216
                title: "Album One"
                contextKind: "album"
                contextItem: ({ publicId: "album1", title: "Album One", artists: [{ publicId: "artist1", name: "Artist One" }] })
                client: parent.client
                controller: parent.controller
                router: parent.router
                auth: parent.auth
            }
        }
    }

    Component { id: signalSpyComponent; SignalSpy {} }

    function test_a_double_click_starts_a_track_once() {
        const host = createTemporaryObject(rowHostComponent, testCase.Window.window.contentItem);
        const activated = createTemporaryObject(signalSpyComponent, testCase, { target: host.row, signalName: "activated" });
        mouseDoubleClickSequence(host.row, host.row.width / 2, 20);
        compare(activated.count, 1);
    }

    PointerShape { id: pointer }

    /** What the window shows with the pointer over the middle of `item`. */
    function pointerOver(item) {
        mouseMove(item, item.width / 2 - 1, item.height / 2);
        mouseMove(item, item.width / 2, item.height / 2);
        return pointer.over(item);
    }

    function test_track_row_and_cover_card_open_menus_on_right_click() {
        const api = createApi({
            "GET /api/user/songs/loved/state": ok(envelope({ song1: false })),
            "GET /api/playlists/": ok(envelope([])),
            "GET /api/user/albums/loved/state": ok(envelope({ album1: false })),
            "GET /api/albums/album1": ok(envelope({ publicId: "album1", title: "Album One", songs: [] }))
        });
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const host = createTemporaryObject(rowHostComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: router, auth: auth
        });
        wait(0);
        compare(host.row.contextMenu.item, null, "a long list would make a menu for every row");
        tryVerify(() => pointerOver(host.row) === Qt.PointingHandCursor);
        tryVerify(() => pointerOver(host.cover) === Qt.PointingHandCursor);
        compare(host.cover.contextMenu.item, null);

        mouseClick(host.row, host.row.width / 2, 20, Qt.RightButton);
        wait(0);
        compare(host.row.contextMenu.item.menu.opened, true);
        const entries = host.row.contextMenu.item.menu.listView;
        tryVerify(() => entries.itemAtIndex(0) !== null && pointerOver(entries.itemAtIndex(0)) === Qt.PointingHandCursor);
        host.row.contextMenu.item.menu.close();
        wait(0);

        mouseClick(host.cover, 60, 60, Qt.RightButton);
        wait(0);
        compare(host.cover.contextMenu.item.menu.opened, true);
        compare(host.cover.contextMenu.item.kind, "album");
        host.cover.contextMenu.item.menu.close();
    }

    Component {
        id: videoClientComponent
        ScriptedClient { connects: false }
    }

    /** Over the same routes as the fake server. */
    function videoClient(api) { return createTemporaryObject(videoClientComponent, testCase, { server: api }); }

    Component {
        id: movieCardHostComponent
        Item {
            width: 800
            height: 600
            property alias client: movieRead.client
            property var controller: null
            property var router: null
            property alias card: card
            ClientRead {
                id: movieRead
                name: "movies.movie"
                parameters: ({ movieId: "movie1" })
            }
            DesktopMovieCard {
                id: card
                x: 0
                y: 0
                width: 168
                height: 336
                movie: movieRead.value || {}
                client: parent.client
                controller: parent.controller
                router: parent.router
            }
        }
    }

    function test_movie_card_opens_its_action_menu_on_right_click() {
        const api = createApi({
            "GET /api/movies/movie1": ok(envelope({
                publicId: "movie1", title: "Night Signal", year: 2024, rating: 7.5,
                videos: [{ publicId: "video1", positionSeconds: 0 }],
                defaultVideoPublicId: "video1", watched: false, progress: 0
            })),
            "GET /api/user/movies/loved/state": ok(envelope({ movie1: false })),
            "GET /api/user/settings": ok(envelope([{ key: "party.may_host", value: true }])),
            "GET /api/party/rooms": ok(envelope([])),
            "GET /api/party/sessions/": ok(envelope([])),
            "POST /api/party/sessions/": ok(envelope({ publicId: "party-movie" }), 201)
        });
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
        const host = createTemporaryObject(movieCardHostComponent, testCase.Window.window.contentItem, {
            client: videoClient(api), controller: controller, router: router
        });
        tryCompare(host.card, "movieTitle", "Night Signal");
        mouseClick(host.card, 40, 40, Qt.RightButton);
        wait(0);
        compare(host.card.menu.menu.opened, true);
        tryCompare(host.card.menu.party, "mayHost", true);
        let partyIndex = -1;
        for (let i = 0; i < host.card.menu.entries.length; ++i) {
            if (host.card.menu.entries[i].id === "partyStart") partyIndex = i;
        }
        verify(partyIndex >= 0);
        host.card.menu.menu.triggerIndex(partyIndex);
        tryVerify(() => router.navigations.length === 1);
        const startRequests = api.requestsFor("POST", "/api/party/sessions/");
        compare(startRequests.length, 1);
        compare(startRequests[0].body.kind, "watch_party");
        compare(startRequests[0].body.item.type, "video");
        compare(startRequests[0].body.item.id, "video1");
        compare(router.navigations[router.navigations.length - 1], "/party/party-movie");
    }

    Component {
        id: videoMenuHostComponent
        Item {
            id: videoMenuHost
            width: 600
            height: 500
            property var controller: null
            property var router: null
            property string kind: "movie"
            property alias client: itemRead.client
            property alias name: itemRead.name
            property alias parameters: itemRead.parameters
            property alias menu: videoMenu
            ClientRead { id: itemRead }
            DesktopVideoMenu {
                id: videoMenu
                client: videoMenuHost.client
                controller: videoMenuHost.controller
                router: videoMenuHost.router
                kind: videoMenuHost.kind
                item: itemRead.rows.length > 0 ? itemRead.rows[0] : itemRead.value || {}
            }
        }
    }

    Component {
        id: videoControllerComponent
        QtObject {
            property var played: []
            function playViewingItem(item) { played = played.concat([item]); }
        }
    }

    function videoRoutes(extra) {
        const routes = {
            "GET /api/user/movies/loved/state": ok(envelope({ movie1: false })),
            "GET /api/user/settings": ok(envelope([])),
            "GET /api/party/rooms": ok(envelope([])),
            "GET /api/party/sessions/": ok(envelope([{ publicId: "party-active", kind: "watch_party" }]))
        };
        if (extra) for (const key in extra) routes[key] = extra[key];
        return routes;
    }

    function openVideoMenu(kind, item, routes) {
        const parent = testCase.Window.window.contentItem;
        const id = item.publicId || item.titleId;
        const read = item.titleId ? ["viewing.continueWatching", { kind: kind }, "/api/user/continue-watching", { items: [item] }]
            : kind === "movie" ? ["movies.movie", { movieId: id }, "/api/movies/" + id, item]
            : ["series.episode", { episodeId: id }, "/api/tv/episodes/" + id, item];
        const api = createApi(videoRoutes(Object.assign({ ["GET " + read[2]]: ok(envelope(read[3])) }, routes || {})));
        const host = createTemporaryObject(videoMenuHostComponent, parent, {
            kind: kind, name: read[0], parameters: read[1], client: videoClient(api),
            controller: createTemporaryObject(videoControllerComponent, parent),
            router: createTemporaryObject(fakeRouterComponent, parent),
        });
        tryCompare(host.menu, "titleId", id);
        host.menu.openAt(host, 20, 30);
        if (kind === "movie") tryCompare(host.menu, "favoriteKnown", true);
        tryCompare(host.menu.party, "loaded", true);
        return host;
    }

    function menuIds(menu) {
        const ids = [];
        for (let i = 0; i < menu.entries.length; ++i) {
            if (menu.entries[i].separator !== true) ids.push(String(menu.entries[i].id));
        }
        return ids;
    }

    function sampleEpisode() {
        return {
            publicId: "episode150", name: "The Long One", watched: true, progress: 0.4,
            videos: [{ publicId: "file1", positionSeconds: 0 }, { publicId: "file2", positionSeconds: 90 }],
            defaultVideoPublicId: "file2"
        };
    }

    function test_episode_menu_plays_opens_queues_and_marks_the_episode() {
        toastHost();
        const host = openVideoMenu("episode", sampleEpisode(), {
            "PUT /api/activity/watched/episode/episode150": ok(envelope({ watched: false })),
            "POST /api/party/sessions/party-active/queue": ok(envelope({}))
        });
        compare(host.menu.menu.opened, true);
        compare(menuIds(host.menu), ["play", "startOver", "open", "partyAdd", "unwatched", "copyTitle"]);
        compare(host.menu.entries[0].label, "Resume");
        compare(host.client.server.requestsFor("GET", "/api/user/movies/loved/state").length, 0);

        host.menu.trigger("play");
        compare(host.controller.played.length, 1);
        compare(host.controller.played[0].titleKind, "episode");
        compare(host.controller.played[0].titleId, "episode150");
        compare(host.controller.played[0].videoId, "file2");
        compare(host.controller.played[0].title, "The Long One");
        compare(host.controller.played[0].positionSeconds, 90);

        host.menu.trigger("open");
        compare(host.router.navigations, ["/tv/episodes/episode150"]);

        host.menu.trigger("partyAdd");
        tryVerify(() => host.client.server.requestsFor("POST", "/api/party/sessions/party-active/queue").length === 1);
        const added = host.client.server.requestsFor("POST", "/api/party/sessions/party-active/queue")[0].body.item;
        compare(added.type, "episode");
        compare(added.id, "episode150");
        compare(added.videoId, "file2");

        host.menu.trigger("unwatched");
        tryCompare(host.menu, "isWatched", false);
        compare(host.client.server.requestsFor("PUT", "/api/activity/watched/episode/episode150")[0].body.watched, false);
        verify(menuIds(host.menu).indexOf("watched") >= 0);
    }

    function test_video_menu_takes_a_viewing_item_and_the_caller_entries() {
        toastHost();
        const host = openVideoMenu("movie", {
            titleKind: "movie", titleId: "movie1", videoId: "video1", title: "Night Signal", positionSeconds: 45
        });
        // A viewing item does not say whether its title is watched, so both marks are offered.
        compare(menuIds(host.menu),
                ["play", "startOver", "open", "partyAdd", "watched", "unwatched", "favorite", "addToCollection", "copyTitle"]);
        compare(host.menu.entries[0].label, "Resume");
        host.menu.trigger("play");
        compare(host.controller.played[0].titleId, "movie1");
        compare(host.controller.played[0].videoId, "video1");
        compare(host.controller.played[0].positionSeconds, 45);

        host.menu.extraEntries = [
            { id: "report", label: "Report" },
            { id: "lists", label: "Lists", submenu: [{ id: "list:small", label: "Small" }] }
        ];
        host.menu.showOpenDetails = false;
        compare(menuIds(host.menu), ["play", "startOver", "partyAdd", "watched", "unwatched", "report", "lists",
                                     "favorite", "addToCollection", "copyTitle"]);
        const chosen = [];
        host.menu.extraTriggered.connect(function(id) { chosen.push(id); });
        host.menu.trigger("report");
        host.menu.trigger("list:small");
        compare(chosen, ["report", "list:small"]);
    }

    Component {
        id: fakeDownloadsComponent
        QtObject {
            property string deviceId: "device-uuid"
            property double freeBytes: -1
            function deviceCapabilities() { return {}; }
        }
    }

    function test_video_menu_downloads_the_title_data() {
        const viewing = {
            titleKind: "episode", titleId: "episode150", videoId: "file2", title: "The Long One", seriesTitle: "Harbour",
            seasonNumber: 1, episodeNumber: 12
        };
        return [
            { tag: "movie", kind: "movie", target: { videoId: "video1", title: "Night Signal", titleKind: "movie", titleId: "movie1" },
              item: { publicId: "movie1", title: "Night Signal", videos: [{ publicId: "video1" }], defaultVideoPublicId: "video1" } },
            { tag: "episode", kind: "episode", item: Object.assign(sampleEpisode(), {
                  seriesName: "Harbour", seasonNumber: 2, episodeNumber: 3
              }), target: { videoId: "file2", title: "Harbour · S02 E03 · The Long One", titleKind: "episode", titleId: "episode150" } },
            { tag: "viewing item", kind: "episode", item: viewing,
              target: { videoId: "file2", title: "Harbour · S01 E12 · The Long One", titleKind: "episode", titleId: "episode150" } }
        ];
    }

    function test_video_menu_downloads_the_title(row) {
        const host = openVideoMenu(row.kind, row.item);
        // Arrays in an initial property would arrive as QVariant lists.
        host.client.server.routes = videoRoutes({
            "GET /api/devices": ok(envelope([{ publicId: "dev-1", deviceId: "device-uuid", name: "Desk" }])),
            "GET /api/devices/dev-1/download-presets": ok(envelope([{ id: "p-1", name: "Travel", isDefault: true }]))
        });
        verify(menuIds(host.menu).indexOf("download") < 0);
        const service = createTemporaryObject(fakeDownloadsComponent, testCase);
        host.menu.client.downloads = service;
        host.menu.downloads = service;
        host.menu.menu.close();
        tryCompare(host.menu.menu, "visible", false);
        host.menu.openAt(host, 20, 30);
        tryVerify(() => menuIds(host.menu).indexOf("downloadPreset") >= 0);
        const ids = menuIds(host.menu);
        compare(ids.slice(ids.indexOf("download"), ids.indexOf("download") + 2), ["download", "downloadPreset"]);
        compare(host.menu.download.target(), row.target);
        host.menu.trigger("download");
        tryCompare(host.menu.download.dialog, "opened", true);
        tryVerify(() => host.client.server.requestsFor("POST", "/api/downloads/choices").length === 1);
        compare(host.client.server.requestsFor("POST", "/api/downloads/choices")[0].body.video, row.target.videoId);
        host.menu.download.dialog.close();
    }

    function test_failed_movie_actions_show_one_toast_and_keep_the_state_data() {
        return [
            { tag: "watched", entry: "watched", path: "PUT /api/activity/watched/movie/movie1" },
            { tag: "favorite", entry: "favorite", path: "PUT /api/user/movies/loved/movie1" },
            { tag: "collection", entry: "removeFromCollection",
              path: "DELETE /api/movies/collections/col1/movies/movie1" }
        ];
    }

    function test_failed_movie_actions_show_one_toast_and_keep_the_state(row) {
        const toasts = toastHost();
        const routes = {};
        routes[row.path] = failure(503, "No " + row.tag + " today.");
        const host = openVideoMenu("movie", {
            publicId: "movie1", title: "Night Signal", videos: [], defaultVideoPublicId: null, watched: false
        }, routes);
        host.menu.collectionId = "col1";
        let changes = 0;
        host.menu.changed.connect(function() { changes += 1; });
        host.menu.trigger(row.entry);
        tryVerify(() => toasts.shown.length === 1);
        compare(toasts.shown[0].text, "No " + row.tag + " today.");
        compare(changes, 0);
        compare(host.menu.isWatched, false);
        compare(host.menu.favorite, false);
        compare(host.menu.busy, false);
    }

    function test_video_menu_without_a_file_offers_no_playback() {
        const toasts = toastHost();
        const host = openVideoMenu("movie", { publicId: "movie1", title: "Night Signal", videos: [], watched: false });
        compare(host.menu.entries[0].id, "play");
        compare(host.menu.entries[0].enabled, false);
        host.menu.play();
        compare(host.controller.played.length, 0);
        compare(toasts.shown[0].text, "This movie is unavailable for playback.");
    }
}
