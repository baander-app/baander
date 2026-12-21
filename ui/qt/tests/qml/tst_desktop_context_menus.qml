import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

TestCase {
    id: testCase
    name: "DesktopContextMenus"
    when: windowShown
    width: 1200
    height: 800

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

            function respond(method, path, body, query, callback) {
                requests = requests.concat([{ method: method, path: path, body: body || ({}), query: query || ({}) }]);
                const key = method + " " + path;
                let handler = routes[key];
                if (handler === undefined) handler = routes["*"];
                let response;
                if (typeof handler === "function") response = handler(body, query, path, method);
                else if (handler !== undefined) response = handler;
                else response = failure(404, "Unexpected request " + key);
                if (typeof callback === "function") callback(response);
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

                function startPlaylist(id, name, tracks) {
                    calls = calls.concat([{ fn: "startPlaylist", id: id, name: name, tracks: tracks }]);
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
                function addToQueue(tracks) { appended = appended.concat([tracks]); return true; }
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
            property bool isAdmin: false
        }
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
            "POST /api/playlists/pl1/songs": ok(envelope({}), 201),
            "PUT /api/user/songs/loved/song1": ok(envelope({ favorited: true })),
            "DELETE /api/user/songs/loved/song1": ok(envelope({ favorited: false })),
            "POST /api/activity/play": ok(envelope({}), 201),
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

    Component {
        id: contextMenuHostComponent
        Item {
            width: 600
            height: 500
            property var api: null
            property var controller: null
            property var router: null
            property var auth: null
            property alias menu: menu
            DesktopItemContextMenu {
                id: menu
                anchors.fill: parent
                api: parent.api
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
            api: api, controller: controller, router: router, auth: auth
        });
        const menuRoot = host.menu;
        menuRoot.openFor(10, 10, "song", sampleSong());
        wait(0);
        compare(menuRoot.menu.opened, true);
        compare(menuRoot.favoriteKnown, true);
        compare(menuRoot.favorite, false);
        verify(entryIndex(menuRoot, "play") >= 0);
        verify(entryIndex(menuRoot, "goToAlbum") >= 0);
        verify(entryIndex(menuRoot, "goToArtist") >= 0);
        verify(entryIndex(menuRoot, "lyrics") >= 0);
        compare(menuRoot.playlists.length, 1);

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
        compare(api.requestsFor("POST", "/api/activity/play").length, 1);

        triggerMenuId(menuRoot, "goToAlbum");
        triggerMenuId(menuRoot, "goToArtist");
        compare(router.navigations[0], "/music/albums/album1");
        compare(router.navigations[1], "/music/artists/artist1");

        const addIndex = entryIndex(menuRoot, "addToPlaylist");
        verify(addIndex >= 0);
        menuRoot.menu.triggerIndex(addIndex);
        wait(0);
        compare(menuRoot.menu.submenuOpen, true);
        const submenu = menuRoot.menu.submenuModel;
        compare(submenu[0].id, "playlist:pl1");
        compare(submenu[0].label, "Chill");
        menuRoot.menu.triggerSubmenuIndex(0);
        wait(0);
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
        compare(menuRoot.addDialog.songId, "song1");
        menuRoot.addDialog.close();

        triggerMenuId(menuRoot, "favorite");
        wait(0);
        compare(api.requestsFor("PUT", "/api/user/songs/loved/song1").length, 1);
        compare(menuRoot.favorite, true);
        compare(menuRoot.favoriteLabel(), "Remove from Favorites");
        triggerMenuId(menuRoot, "favorite");
        wait(0);
        compare(api.requestsFor("DELETE", "/api/user/songs/loved/song1").length, 1);
        compare(menuRoot.favorite, false);

        triggerMenuId(menuRoot, "lyrics");
        wait(0);
        compare(menuRoot.lyricsDialog.opened, true);
        compare(menuRoot.lyricsDialog.state, "ready");
        compare(menuRoot.lyricsDialog.plainText.text, "Hello\nWorld");
        menuRoot.lyricsDialog.close();

        triggerMenuId(menuRoot, "info");
        wait(0);
        compare(menuRoot.infoDialog.opened, true);
        verify(menuRoot.infoMessage.indexOf("Song One") >= 0);
        menuRoot.infoDialog.reject();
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
            ], { next_cursor: null, has_next_page: false, total: 1 })),
            "POST /api/activity/play": ok(envelope({}), 201)
        });
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const host = createTemporaryObject(contextMenuHostComponent, testCase.Window.window.contentItem, {
            api: api, controller: controller, router: router, auth: auth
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
        compare(menuRoot.favorite, true);
        compare(menuRoot.favoriteLabel(), "Remove from Favorites");
        menuRoot.menu.close();

        triggerMenuId(menuRoot, "playNext");
        wait(0);
        compare(controller.musicEngine.inserted.length, 1);
        compare(controller.musicEngine.inserted[0].length, 2);
        compare(controller.musicEngine.inserted[0][0].publicId, "song1");

        triggerMenuId(menuRoot, "playLast");
        wait(0);
        compare(controller.musicEngine.appended.length, 1);
        compare(controller.musicEngine.appended[0].length, 2);

        triggerMenuId(menuRoot, "playAll");
        wait(0);
        compare(controller.playbackQueue.calls.length, 1);
        compare(controller.playbackQueue.calls[0].id, "album1");
        compare(controller.playbackQueue.calls[0].tracks.length, 2);

        triggerMenuId(menuRoot, "goToArtist");
        compare(router.navigations[0], "/music/artists/artist1");

        triggerMenuId(menuRoot, "favorite");
        wait(0);
        compare(api.requestsFor("DELETE", "/api/user/albums/loved/album1").length, 1);
        compare(menuRoot.favorite, false);

        menuRoot.openFor(10, 10, "artist", { publicId: "artist1", name: "Artist One" });
        wait(0);
        compare(menuRoot.favoriteKnown, true);
        menuRoot.menu.close();
        triggerMenuId(menuRoot, "shuffleAll");
        wait(0);
        compare(controller.playbackQueue.calls.length, 2);
        compare(controller.playbackQueue.calls[1].tracks[0].publicId, "song3");
        triggerMenuId(menuRoot, "playAll");
        wait(0);
        compare(controller.playbackQueue.calls.length, 3);
        compare(controller.playbackQueue.calls[2].id, "artist1");
        triggerMenuId(menuRoot, "favorite");
        wait(0);
        compare(api.requestsFor("PUT", "/api/user/artists/loved/artist1").length, 1);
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
            api: api, controller: controller, router: router, auth: auth
        });
        const menuRoot = host.menu;
        menuRoot.openFor(10, 10, "song", sampleSong());
        wait(0);
        compare(menuRoot.party.mayHost, true);
        compare(menuRoot.party.rooms.length, 1);
        verify(entryIndex(menuRoot, "partyStart") >= 0);
        verify(entryIndex(menuRoot, "partyStartInRoom") >= 0);
        compare(entryIndex(menuRoot, "partyAdd"), -1);

        triggerMenuId(menuRoot, "partyStart");
        wait(0);
        let startRequests = api.requestsFor("POST", "/api/party/sessions/");
        compare(startRequests.length, 1);
        compare(startRequests[0].body.kind, "jam");
        compare(startRequests[0].body.item.type, "song");
        compare(startRequests[0].body.item.id, "song1");
        compare(router.navigations[router.navigations.length - 1], "/party/party-new");

        menuRoot.openFor(10, 10, "song", sampleSong());
        wait(0);
        const roomIndex = entryIndex(menuRoot, "partyStartInRoom");
        verify(roomIndex >= 0);
        menuRoot.menu.triggerIndex(roomIndex);
        wait(0);
        compare(menuRoot.menu.submenuOpen, true);
        compare(menuRoot.menu.submenuModel[0].id, "partyRoom:room1");
        menuRoot.menu.triggerSubmenuIndex(0);
        wait(0);
        startRequests = api.requestsFor("POST", "/api/party/sessions/");
        compare(startRequests.length, 2);
        compare(startRequests[1].body.roomId, "room1");

        activeSessions = [{ publicId: "party-active", kind: "jam" }];
        menuRoot.openFor(10, 10, "song", sampleSong());
        wait(0);
        compare(menuRoot.party.followedPartyId, "party-active");
        verify(entryIndex(menuRoot, "partyAdd") >= 0);
        triggerMenuId(menuRoot, "partyAdd");
        wait(0);
        const addRequests = api.requestsFor("POST", "/api/party/sessions/party-active/queue");
        compare(addRequests.length, 1);
        compare(addRequests[0].body.item.type, "song");
        compare(addRequests[0].body.item.id, "song1");
        verify(String(addRequests[0].body.requestId).length > 0);
    }

    Component {
        id: rowHostComponent
        Item {
            width: 800
            height: 600
            property var api: null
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
                api: parent.api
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
                api: parent.api
                controller: parent.controller
                router: parent.router
                auth: parent.auth
            }
        }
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
            api: api, controller: controller, router: router, auth: auth
        });
        wait(0);

        mouseClick(host.row, host.row.width / 2, 20, Qt.RightButton);
        wait(0);
        compare(host.row.contextMenu.menu.opened, true);
        host.row.contextMenu.menu.close();
        wait(0);

        mouseClick(host.cover, 60, 60, Qt.RightButton);
        wait(0);
        compare(host.cover.contextMenu.menu.opened, true);
        compare(host.cover.contextMenu.kind, "album");
        host.cover.contextMenu.menu.close();
    }

    Component {
        id: movieCardHostComponent
        Item {
            width: 800
            height: 600
            property var api: null
            property var controller: null
            property var router: null
            property alias card: card
            DesktopMovieCard {
                id: card
                x: 0
                y: 0
                width: 168
                height: 336
                movie: ({
                    publicId: "movie1", title: "Night Signal", year: 2024, rating: 7.5,
                    videos: [{ publicId: "video1", positionSeconds: 0 }],
                    defaultVideoPublicId: "video1", watched: false, progress: 0
                })
                api: parent.api
                controller: parent.controller
                router: parent.router
            }
        }
    }

    function test_movie_card_opens_its_action_menu_on_right_click() {
        const api = createApi({
            "GET /api/user/movies/loved/state": ok(envelope({ movie1: false })),
            "GET /api/user/settings": ok(envelope([{ key: "party.may_host", value: true }])),
            "GET /api/party/rooms": ok(envelope([])),
            "GET /api/party/sessions/": ok(envelope([])),
            "POST /api/party/sessions/": ok(envelope({ publicId: "party-movie" }), 201)
        });
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
        const host = createTemporaryObject(movieCardHostComponent, testCase.Window.window.contentItem, {
            api: api, controller: controller, router: router
        });
        wait(0);
        mouseClick(host.card, 40, 40, Qt.RightButton);
        wait(0);
        compare(host.card.menu.opened, true);
        compare(host.card.party.mayHost, true);
        let partyIndex = -1;
        for (let i = 0; i < host.card.menu.model.length; ++i) {
            if (host.card.menu.model[i].id === "partyStart") partyIndex = i;
        }
        verify(partyIndex >= 0);
        host.card.menu.triggerIndex(partyIndex);
        wait(0);
        const startRequests = api.requestsFor("POST", "/api/party/sessions/");
        compare(startRequests.length, 1);
        compare(startRequests[0].body.kind, "watch_party");
        compare(startRequests[0].body.item.type, "video");
        compare(startRequests[0].body.item.id, "video1");
        compare(router.navigations[router.navigations.length - 1], "/party/party-movie");
    }
}
