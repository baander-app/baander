import QtQuick
import QtTest
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopMusicPlaylists"
    when: windowShown
    width: 1440
    height: 900

    function ok(data, status) {
        return {
            ok: true, status: status || 200, data: data, error: "", errorCode: "",
            errorReason: "", retryAfterSeconds: 0, networkError: 0
        };
    }

    function failure(status, message, reason) {
        return {
            ok: false, status: status || 500, data: null, error: message || "Request failed.",
            errorCode: String(status || 500), errorReason: reason || "", retryAfterSeconds: 0, networkError: 0
        };
    }

    function envelope(data, meta) {
        return { data: data, meta: meta || undefined };
    }

    function clone(value) {
        return value === undefined || value === null ? value : JSON.parse(JSON.stringify(value));
    }

    ScreenReader { id: reader }

    property var toasts: null
    /** Whether a toast has said so. */
    function said(text) { return testCase.toasts.shown.some(toast => toast.text === text); }

    function init() {
        testCase.toasts = createTemporaryObject(toastHostComponent, testCase);
        DesktopToasts.host = testCase.toasts;
    }

    function cleanup() { DesktopToasts.host = null; }

    Component { id: clientComponent; ScriptedClient {} }

    /** The client core over the routes of the test. */
    function createClient(api) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api });
        tryCompare(client, "current", true);
        return client;
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var routes: ({})
            property var requests: []
            /** The answer to a change waits in `held`. */
            property bool holding: false
            property var held: null

            function record(method, path, body, query) {
                requests.push({ method: method, path: path, body: body || ({}), query: query || ({}) });
            }

            function respond(method, path, body, query, callback) {
                const key = method + " " + path;
                let handler = routes[key];
                if (handler === undefined) handler = routes["*"];
                let response;
                if (typeof handler === "function") response = handler(body, query, path, method);
                else if (handler !== undefined) response = handler;
                else response = failure(404, "Unexpected request " + key);
                if (typeof callback !== "function") return;
                if (holding && method !== "GET") held = () => callback(response);
                else callback(response);
            }

            function get(path, callback) { record("GET", path, null, {}); respond("GET", path, null, {}, callback); }
            function getWithQuery(path, query, callback) { record("GET", path, null, query); respond("GET", path, null, query, callback); }
            function post(path, body, callback) { record("POST", path, body, {}); respond("POST", path, body, {}, callback); }
            function postWithQuery(path, body, query, callback) { record("POST", path, body, query); respond("POST", path, body, query, callback); }
            function put(path, body, callback) { record("PUT", path, body, {}); respond("PUT", path, body, {}, callback); }
            function putWithQuery(path, body, query, callback) { record("PUT", path, body, query); respond("PUT", path, body, query, callback); }
            function patch(path, body, callback) { record("PATCH", path, body, {}); respond("PATCH", path, body, {}, callback); }
            function patchWithQuery(path, body, query, callback) { record("PATCH", path, body, query); respond("PATCH", path, body, query, callback); }
            function remove(path, body, callback) { record("DELETE", path, body, {}); respond("DELETE", path, body, {}, callback); }
            function removeWithQuery(path, body, query, callback) { record("DELETE", path, body, query); respond("DELETE", path, body, query, callback); }

            function lastRequest(method, path) {
                for (let i = requests.length - 1; i >= 0; --i) {
                    if (requests[i].method === method && requests[i].path === path) return requests[i];
                }
                return null;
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
                    calls.push({ fn: "startPlaylist", id: id, name: name, tracks: tracks, index: startIndex });
                    queue = tracks.slice();
                    currentIndex = 0;
                    currentTrack = tracks.length > 0 ? tracks[0] : ({});
                    currentTitle = currentTrack.title || "";
                    sourceTitle = name;
                    playing = tracks.length > 0;
                    hasQueue = tracks.length > 0;
                    return tracks.length > 0;
                }
                function playAt(index) { calls.push({ fn: "playAt", index: index }); currentIndex = index; if (index < queue.length) currentTrack = queue[index]; playing = true; }
                function previous() {}
                function next() {}
                function togglePlaying() {}
                function clear() {}
            }
        }
    }

    Component {
        id: fakeAuthComponent
        QtObject {
            property bool authenticated: true
            property string publicId: "viewer1"
            property bool isAdmin: false
        }
    }

    Component {
        id: fakeRouterComponent
        QtObject {
            property string path: "/music/playlists"
            property var query: ({})
            property var navigations: []
            property bool canGoBack: false
            function navigate(target) { navigations.push(String(target)); path = String(target); }
            function back() { return false; }
        }
    }

    Component { id: playlistsComponent; MusicPlaylistsPage { anchors.fill: parent } }
    Component { id: playlistDetailComponent; MusicPlaylistDetailPage { anchors.fill: parent } }
    Component { id: addDialogComponent; MusicAddToPlaylistDialog { } }

    function createApi(routes) {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        api.routes = routes;
        return api;
    }

    function createController() {
        return createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
    }

    function createAuth(publicId) {
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        auth.publicId = publicId || "viewer1";
        return auth;
    }

    function createRouter() {
        return createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
    }

    function test_playlists_list_create_validation_smart_rules_edit_and_delete() {
        let playlists = [
            { publicId: "pl1", ownerPublicId: "viewer1", collaboratorPublicIds: [], name: "Road Trip", description: "Driving songs", isPublic: false, isCollaborative: false, isSmart: false, songCount: 2, createdAt: "2026-01-01T00:00:00Z" },
            { publicId: "pl2", ownerPublicId: "other1", collaboratorPublicIds: ["viewer1"], name: "Shared Mix", description: null, isPublic: false, isCollaborative: false, isSmart: false, songCount: 1, createdAt: "2026-01-02T00:00:00Z" }
        ];
        let nextId = 1;
        let createFailure = false;
        const routes = {};
        routes["GET /api/playlists/"] = function(body, query) {
            return ok(envelope(clone(playlists), { total: playlists.length, limit: 100, offset: query.offset || 0 }));
        };
        routes["POST /api/playlists/"] = function(body) {
            if (createFailure) return failure(409, "Playlist limit reached", "playlist_limit");
            if (!body.name || !String(body.name).trim()) return failure(422, "Validation failed");
            const created = {
                publicId: "pl" + (nextId++) + "new",
                ownerPublicId: "viewer1", collaboratorPublicIds: [], name: body.name,
                description: body.description !== undefined ? body.description : null,
                isPublic: body.isPublic === true, isCollaborative: body.isCollaborative === true,
                isSmart: body.isSmart === true, songCount: 0, createdAt: "2026-01-03T00:00:00Z"
            };
            playlists = playlists.concat([created]);
            return ok(clone(created), 201);
        };
        routes["PATCH /api/playlists/pl1"] = function(body) {
            const index = playlists.findIndex(function(item) { return item.publicId === "pl1"; });
            if (index < 0) return failure(404, "Not found");
            const target = playlists[index];
            playlists[index] = Object.assign({}, target, {
                name: body.name !== undefined && body.name !== null ? body.name : target.name,
                description: body.description !== undefined ? body.description : target.description,
                isPublic: body.isPublic !== undefined && body.isPublic !== null ? body.isPublic : target.isPublic,
                isCollaborative: body.isCollaborative !== undefined && body.isCollaborative !== null ? body.isCollaborative : target.isCollaborative
            });
            return ok(envelope(clone(playlists[index])));
        };
        routes["DELETE /api/playlists/pl1"] = function() {
            playlists = playlists.filter(function(item) { return item.publicId !== "pl1"; });
            return ok(null, 204);
        };

        const api = createApi(routes);
        const page = createTemporaryObject(playlistsComponent, testCase.Window.window.contentItem, {
            client: createClient(api), router: createRouter(), controller: createController(), auth: createAuth("viewer1")
        });
        tryCompare(page, "state", "ready");
        compare(page.playlists.length, 2);
        verify(page.playlists[0].isOwned);
        verify(!page.playlists[1].isOwned);
        verify(page.playlists[1].isShared);

        page.openCreateForm();
        wait(0);
        compare(page.showCreate, true);
        verify(page.createPanel.visible);
        page.createPlaylist();
        tryCompare(page, "createError", "Playlist name is required.");
        page.newName = "New List";
        page.newDescription = "Desc";
        page.isSmart = true;
        page.smartCheck.checked = true;
        wait(0);
        page.smartEditor.addRule();
        wait(0);
        compare(page.smartRules.length, 1);
        page.smartEditor.updateField(0, "year");
        wait(0);
        page.smartEditor.updateOperator(0, "greater_than");
        wait(0);
        page.smartEditor.updateValue(0, "2000");
        wait(0);
        compare(page.smartRules[0].field, "year");
        compare(page.smartRules[0].operator, "greater_than");
        compare(page.smartRules[0].value, "2000");
        page.createSubmitButton.activate();
        tryVerify(() => testCase.said("Smart playlist created."));
        const createRequest = api.lastRequest("POST", "/api/playlists/");
        compare(createRequest.body.name, "New List");
        compare(createRequest.body.description, "Desc");
        compare(createRequest.body.isSmart, true);
        compare(createRequest.body.isPublic, false);
        compare(createRequest.body.isCollaborative, false);
        compare(createRequest.body.smartRules.length, 1);
        compare(createRequest.body.smartRules[0].field, "year");
        compare(createRequest.body.smartRules[0].operator, "greater_than");
        compare(createRequest.body.smartRules[0].value, "2000");
        compare(page.showCreate, false);
        tryVerify(() => page.playlists.length === 3);

        createFailure = true;
        page.openCreateForm();
        page.newName = "Blocked";
        page.createPlaylist();
        tryCompare(page, "createError", "Playlist limit reached");
        compare(page.showCreate, true);
        page.closeCreateForm();
        createFailure = false;

        page.openEdit(page.playlists[0]);
        wait(0);
        verify(page.editDialog.opened);
        page.editDialog.name = "Renamed Trip";
        page.editDialog.description = "New description";
        page.editDialog.isPublic = true;
        page.editDialog.errorMessage = "";
        page.editDialog.save();
        tryVerify(() => testCase.said("Playlist updated."));
        const patchRequest = api.lastRequest("PATCH", "/api/playlists/pl1");
        compare(patchRequest.body.name, "Renamed Trip");
        compare(patchRequest.body.description, "New description");
        compare(patchRequest.body.isPublic, true);
        tryVerify(() => page.playlists[0].name === "Renamed Trip");

        page.requestDelete(page.playlists[0]);
        wait(0);
        verify(page.deleteDialog.opened);
        page.deleteDialog.confirmButton.activate();
        tryVerify(() => testCase.said("Playlist deleted."));
        verify(api.lastRequest("DELETE", "/api/playlists/pl1") !== null);
        tryVerify(() => page.playlists.length === 2);
    }

    function test_the_rule_editor_offers_the_rules_of_the_core_and_stops_at_the_most() {
        const page = createTemporaryObject(playlistsComponent, testCase.Window.window.contentItem, {
            client: createClient(createApi({ "GET /api/playlists/": ok(envelope([], { total: 0 })) })), auth: createAuth("viewer1")
        });
        tryCompare(page, "state", "empty");
        page.openCreateForm();
        page.smartCheck.toggle();
        const editor = page.smartEditor;
        tryVerify(() => editor.choices.fields.length > 0);
        compare(editor.choices.operators.map(choice => choice.label).includes("Is empty"), true);
        editor.addRule();
        editor.updateValue(0, "Disco");
        editor.updateOperator(0, "is_empty");
        compare(page.smartRules[0].value, "");
        page.smartRules = Array.from({ length: 49 }, () => ({ field: "genre", operator: "equals", value: "Pop" }));
        verify(editor.addButton.enabled);
        editor.addRule();
        compare(page.smartRules.length, 50);
        verify(!editor.addButton.enabled);
        editor.addRule();
        compare(page.smartRules.length, 50);
    }

    function test_playlist_detail_playback_edit_share_add_remove_reorder_and_smart() {
        let playlist = {
            publicId: "pl1", ownerPublicId: "viewer1", collaboratorPublicIds: ["user2"], collaborators: [{ publicId: "user2", name: "Ada" }],
            name: "Road Trip", description: "Drive", isPublic: false, isCollaborative: false,
            isSmart: false, songCount: 3, revision: "rev0000000000001",
            songs: [
                { publicId: "s1", albumId: "album1", position: 0, available: true, title: "One", artistName: "Artist", albumName: "Album", length: 120 },
                { publicId: "s2", albumId: "album1", position: 1, available: true, title: "Two", artistName: "Artist", albumName: "Album", length: 180 },
                { publicId: "s3", albumId: "album2", position: 2, available: true, title: "Three", artistName: "Artist", albumName: "Album 2", length: 200 }
            ]
        };
        let revision = "rev0000000000001";
        let revisionCounter = 2;
        let failCollaborator = false;
        let failReorder = false;
        const routes = {};
        routes["GET /api/playlists/pl1"] = function() {
            playlist.revision = revision;
            playlist.songCount = playlist.songs.length;
            return ok(envelope(clone(playlist)));
        };
        routes["PATCH /api/playlists/pl1"] = function(body) {
            if (body.name !== undefined && body.name !== null) playlist.name = body.name;
            if (body.description !== undefined) playlist.description = body.description;
            if (body.isPublic !== undefined && body.isPublic !== null) playlist.isPublic = body.isPublic;
            if (body.isCollaborative !== undefined && body.isCollaborative !== null) playlist.isCollaborative = body.isCollaborative;
            return ok(envelope(clone(playlist)));
        };
        routes["PUT /api/playlists/pl1/collaborators/user3"] = function() {
            if (failCollaborator) return failure(403, "Only the owner may manage the collaborators of this playlist.");
            playlist.collaborators.push({ publicId: "user3", name: "Grace" });
            return ok(null, 204);
        };
        routes["PUT /api/playlists/pl1/collaborators/user4"] = function() {
            return failure(403, "Only the owner may manage the collaborators of this playlist.");
        };
        routes["DELETE /api/playlists/pl1/collaborators/user2"] = function() {
            playlist.collaborators = playlist.collaborators.filter(function(collaborator) { return collaborator.publicId !== "user2"; });
            return ok(null, 204);
        };
        routes["DELETE /api/playlists/pl1/collaborators/viewer1"] = function() {
            return ok(null, 204);
        };
        routes["POST /api/playlists/pl1/reorder"] = function(body) {
            if (failReorder || body.expectedRevision !== revision) return failure(409, "The playlist changed; refresh it before reordering.");
            if (!Array.isArray(body.songIds)) return failure(422, "Validation failed");
            const byId = {};
            for (let i = 0; i < playlist.songs.length; ++i) byId[playlist.songs[i].publicId] = playlist.songs[i];
            const reordered = [];
            for (let i = 0; i < body.songIds.length; ++i) {
                if (!byId[body.songIds[i]]) return failure(422, "Unknown song");
                const copy = clone(byId[body.songIds[i]]);
                copy.position = i;
                reordered.push(copy);
            }
            playlist.songs = reordered;
            revision = "rev000000000000" + String(revisionCounter++);
            return ok(envelope({ revision: revision, message: "Songs reordered successfully." }));
        };
        routes["DELETE /api/playlists/pl1/songs/s1"] = function() {
            playlist.songs = playlist.songs.filter(function(song) { return song.publicId !== "s1"; });
            playlist.songs.forEach(function(song, index) { song.position = index; });
            revision = "rev000000000000" + String(revisionCounter++);
            return ok(null, 204);
        };
        routes["POST /api/playlists/pl1/songs"] = function(body) {
            if (!body.songId) return failure(422, "Validation failed");
            if (!playlist.songs.some(function(song) { return song.publicId === body.songId; })) {
                playlist.songs.push({
                    publicId: body.songId, albumId: "album3", position: playlist.songs.length,
                    available: true, title: "Added Song", artistName: "Artist", albumName: "Album 3", length: 150
                });
            }
            return ok({ songId: body.songId, position: playlist.songs.length - 1 }, 201);
        };
        routes["GET /api/songs/"] = ok(envelope([
            { publicId: "s4", albumId: "album3", title: "Fresh Song", available: true, length: 150 }
        ], { next_cursor: null, prev_cursor: null, has_next_page: false, has_previous_page: false, total: 1, per_page: 25, stale_cursor: false }));

        const api = createApi(routes);
        const controller = createController();
        const router = createRouter();
        const page = createTemporaryObject(playlistDetailComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: controller, router: router, auth: createAuth("viewer1"),
            params: { publicId: "pl1" }
        });
        tryCompare(page, "state", "ready");
        compare(page.header.subtitle, "Drive · 3 songs · 8 min");
        compare(page.playlistName, "Road Trip");
        compare(page.songs.length, 3);
        compare(page.revision, "rev0000000000001");
        verify(page.isOwner);
        verify(page.canEditSongs);
        verify(page.addSongButton.visible);
        verify(page.shareButton.visible);
        verify(!page.menu.entries().some(entry => entry.id === "leave"));

        page.playButton.activate();
        tryVerify(() => controller.playbackQueue.calls.length === 1);
        compare(controller.playbackQueue.calls[0].id, "pl1");
        compare(controller.playbackQueue.calls[0].name, "Road Trip");
        compare(controller.playbackQueue.calls[0].tracks.length, 3);
        page.playFrom(1);
        tryVerify(() => controller.playbackQueue.calls.length === 2);
        compare(controller.playbackQueue.calls[1].fn, "startPlaylist");
        compare(controller.playbackQueue.calls[1].index, 1);
        compare(controller.playbackQueue.calls[1].tracks.length, 3);

        page.openEdit();
        wait(0);
        verify(page.editDialog.opened);
        page.editDialog.name = "Road Trip 2";
        page.editDialog.description = "Driving";
        page.editDialog.save();
        tryCompare(page, "playlistName", "Road Trip 2");
        verify(testCase.said("Playlist updated."));

        page.openShare();
        wait(0);
        verify(page.shareDialog.opened);
        compare(page.shareDialog.ownerPublicId, "viewer1");
        testCase.toasts.shown = [];
        compare(page.shareDialog.collaborators.length, 1);
        compare(page.shareDialog.collaboratorRepeater.itemAt(0).name, "Ada");
        verify(!page.shareDialog.collaborativeSwitch.checked);
        page.shareDialog.collaborativeSwitch.toggle();
        tryVerify(() => page.playlist.isCollaborative === true);
        const sharePatch = api.lastRequest("PATCH", "/api/playlists/pl1");
        compare(sharePatch.body.isCollaborative, true);
        compare(page.playlist.isCollaborative, true);
        verify(page.shareDialog.collaborativeSwitch.checked);

        page.shareDialog.newCollaborator = "";
        page.shareDialog.addCollaborator();
        tryCompare(page.shareDialog, "errorMessage", "Enter a collaborator public id.");
        page.shareDialog.newCollaborator = "user3";
        page.shareDialog.addCollaborator();
        tryVerify(() => page.shareDialog.collaborators.length === 2);
        verify(api.lastRequest("PUT", "/api/playlists/pl1/collaborators/user3") !== null);
        page.shareDialog.removeCollaborator("user2");
        tryVerify(() => page.shareDialog.collaborators.length === 1);
        verify(api.lastRequest("DELETE", "/api/playlists/pl1/collaborators/user2") !== null);
        failCollaborator = true;
        page.shareDialog.newCollaborator = "user4";
        page.shareDialog.addCollaborator();
        tryCompare(page.shareDialog, "errorMessage", "Only the owner may manage the collaborators of this playlist.");
        failCollaborator = false;
        page.shareDialog.errorMessage = "";
        compare(testCase.toasts.shown, []);
        page.shareDialog.close();
        // It lay over the toasts until now.
        tryVerify(() => testCase.said("Playlist updated."));

        reader.spoken();
        page.reorderSong(0, 1);
        tryVerify(() => page.revision === "rev0000000000002");
        // The list shows it, so only a screen reader is told.
        verify(reader.spoken().includes("Songs reordered."));
        verify(!testCase.said("Songs reordered."));
        const reorderRequest = api.lastRequest("POST", "/api/playlists/pl1/reorder");
        compare(reorderRequest.body.expectedRevision, "rev0000000000001");
        compare(reorderRequest.body.songIds[0], "s2");
        compare(reorderRequest.body.songIds[1], "s1");
        compare(reorderRequest.body.songIds[2], "s3");
        compare(page.revision, "rev0000000000002");
        compare(page.songs[0].publicId, "s2");
        failReorder = true;
        page.reorderSong(0, 1);
        tryVerify(() => testCase.said("The playlist changed and was read again. Move the song once more."));
        failReorder = false;

        const toasts = testCase.toasts;
        toasts.shown = [];
        page.removeSong(1);
        tryVerify(() => page.songs.length === 2);
        verify(api.lastRequest("DELETE", "/api/playlists/pl1/songs/s1") !== null);
        compare(toasts.shown.map(toast => [toast.text, toast.actionText]), [["Song removed.", "Undo"]]);
        compare(page.revision, "rev0000000000003");

        page.openAddSong();
        wait(0);
        verify(page.addSongDialog.opened);
        page.addSongDialog.query = "fresh";
        page.addSongDialog.search();
        tryVerify(() => page.addSongDialog.songs.length === 1);
        page.addSongDialog.addSong(page.addSongDialog.songs[0]);
        tryVerify(() => page.songs.length === 3);
        const addRequest = api.lastRequest("POST", "/api/playlists/pl1/songs");
        compare(addRequest.body.songId, "s4");
        verify(testCase.said("Added to Road Trip 2."));

        playlist.isSmart = true;
        page.read.refresh();
        tryCompare(page, "isSmart", true);
        verify(!page.canEditSongs);
        verify(!page.addSongButton.visible);
        page.playButton.activate();
        tryVerify(() => controller.playbackQueue.calls.length === 3);
    }

    function test_a_refused_change_of_collaboration_leaves_the_switch_as_the_playlist_is() {
        const api = createApi({
            "GET /api/playlists/pl1": ok(envelope({ publicId: "pl1", name: "Trip", ownerPublicId: "viewer1", isCollaborative: false, songs: [] })),
            "PATCH /api/playlists/pl1": failure(503, "Busy")
        });
        const page = createTemporaryObject(playlistDetailComponent, testCase.Window.window.contentItem, {
            client: createClient(api), auth: createAuth("viewer1"), params: { publicId: "pl1" }
        });
        tryCompare(page, "state", "ready");
        page.openShare();
        const dialog = page.shareDialog;
        tryCompare(dialog, "opened", true);
        dialog.collaborativeSwitch.toggle();
        verify(dialog.collaborativeSwitch.checked);
        tryCompare(dialog, "errorMessage", "Busy");
        verify(!dialog.collaborativeSwitch.checked);
        dialog.close();
    }

    Component {
        id: selectionHostComponent
        QtObject {
            property var opened: []
            function selectItem(kind, publicId) { opened = opened.concat([kind + " " + publicId]); }
            function followItem(kind, publicId) {}
        }
    }

    function test_a_click_on_a_playlist_song_selects_it_and_a_double_click_plays_from_there() {
        const songs = [1, 2, 3].map(n => ({ publicId: "s" + n, title: "Song " + n, available: n !== 2, length: 100 }));
        const controller = createController();
        const page = createTemporaryObject(playlistDetailComponent, testCase.Window.window.contentItem, {
            client: createClient(createApi({ "GET /api/playlists/pl1": ok(envelope({ publicId: "pl1", name: "Trip", ownerPublicId: "viewer2", songs: songs })) })),
            controller: controller, router: createRouter(), auth: createAuth("viewer1"), params: { publicId: "pl1" }
        });
        tryCompare(page, "state", "ready");
        const host = createTemporaryObject(selectionHostComponent, testCase);
        DesktopSelection.host = host;
        const click = function(index) {
            const row = page.tracks.itemAtIndex(index);
            waitForItemPolished(row.parent);
            mouseClick(row, 200, row.height / 2);
        };
        const play = function(index) {
            const row = page.tracks.itemAtIndex(index);
            mouseDoubleClickSequence(row, 200, row.height / 2);
        };
        waitForItemPolished(page.tracks);
        compare(page.tracks.itemAtIndex(0).subtitle, "Unknown artist");
        const end = page.contentScroll.mapToItem(page, 0, page.contentScroll.height).y;
        fuzzyCompare(end, page.height - 24, 1, "the songs take the height that is left");
        click(2);
        compare(controller.playbackQueue.calls.length, 0);
        click(1);
        compare(page.selection.rows.chosen.map(song => song.publicId), ["s2"]);
        tryVerify(() => host.opened.length > 0);
        DesktopSelection.host = null;
        play(2);
        tryVerify(() => controller.playbackQueue.calls.length === 1);
        play(1);
        const calls = controller.playbackQueue.calls;
        compare(calls[0].tracks.map(track => track.publicId), ["s1", "s3"]);
        compare(calls[0].index, 1);
        verify(testCase.said("This song is unavailable."));
    }

    function test_the_menu_of_a_playlist_edits_and_deletes_it() {
        const playlist = { publicId: "pl1", name: "Trip", ownerPublicId: "viewer1", description: "For the car", songCount: 0, songs: [] };
        const routes = { "GET /api/playlists/": ok(envelope([playlist], { total: 1 })), "GET /api/playlists/pl1": ok(envelope(playlist)) };
        const list = createTemporaryObject(playlistsComponent, testCase.Window.window.contentItem, {
            client: createClient(createApi(routes)), router: createRouter(), auth: createAuth("viewer1")
        });
        tryCompare(list, "state", "ready");
        tryVerify(() => findChild(list, "musicPlaylistRow-0") !== null);
        const row = findChild(list, "musicPlaylistRow-0");
        waitForItemPolished(row.parent);
        const button = findChild(list, "musicPlaylistMenu-0");
        mouseClick(button);
        const menu = findChild(row, "playlistMenu");
        tryVerify(() => menu.opened);
        compare(menu.model.filter(entry => entry.id).map(entry => entry.id), ["edit", "copy", "delete"]);
        menu.triggerIndex(menu.model.findIndex(entry => entry.id === "edit"));
        tryVerify(() => list.editDialog.opened);
        compare(list.editDialog.name, "Trip");
        list.editDialog.close();
        mouseClick(row, 100, 20, Qt.RightButton);
        tryVerify(() => menu.opened);
        menu.triggerIndex(menu.model.findIndex(entry => entry.id === "delete"));
        tryVerify(() => list.deleteDialog.opened);
        list.deleteDialog.close();
        compare(list.router.navigations, []);
        list.visible = false;

        const page = createTemporaryObject(playlistDetailComponent, testCase.Window.window.contentItem, {
            client: createClient(createApi(routes)), router: createRouter(), controller: createController(),
            auth: createAuth("viewer1"), params: { publicId: "pl1" }
        });
        tryCompare(page, "state", "ready");
        verify(findChild(page, "musicPlaylistDetailEmpty").visible);
        waitForItemPolished(page.header);
        mouseClick(page.menuButton);
        const own = findChild(page.header, "playlistMenu");
        tryVerify(() => own.opened);
        own.triggerIndex(own.model.findIndex(entry => entry.id === "delete"));
        tryVerify(() => page.deleteDialog.opened);
        page.deleteDialog.close();
    }

    function test_the_buttons_of_a_song_show_on_the_row_in_use() {
        const songs = [1, 2].map(n => ({ publicId: "s" + n, title: "Song " + n, available: true, length: 100, albumId: "album" + n }));
        const page = createTemporaryObject(playlistDetailComponent, testCase.Window.window.contentItem, {
            client: createClient(createApi({ "GET /api/playlists/pl1": ok(envelope({ publicId: "pl1", name: "Trip", ownerPublicId: "viewer1", songs: songs })) })),
            controller: createController(), router: createRouter(), auth: createAuth("viewer1"), params: { publicId: "pl1" }
        });
        tryCompare(page, "state", "ready");
        waitForItemPolished(page.tracks);
        const [first, second] = [0, 1].map(index => page.tracks.itemAtIndex(index));
        verify(first.artworkSource.indexOf("album1") >= 0, first.artworkSource);
        mouseMove(first, 100, 20);
        const shown = row => row.removeButton.parent.opacity === 1;
        tryVerify(() => shown(first) && !shown(second));
        mouseMove(page.header, 5, 5);
        tryVerify(() => !shown(first));
        second.forceActiveFocus(Qt.TabFocusReason);
        verify(shown(second));
        second.moveUpButton.forceActiveFocus(Qt.TabFocusReason);
        verify(shown(second));

        // A finger that touches them unseen means the row, and shows them for the next time.
        page.forceActiveFocus();
        first.forceActiveFocus();
        verify(!shown(second));
        const server = page.client.server;
        const tap = function() {
            const touch = touchEvent(second.removeButton);
            touch.press(0, second.removeButton, 12, 12).commit();
            touch.release(0, second.removeButton, 12, 12).commit();
        };
        tap();
        wait(50);
        verify(shown(second) && second.marked);
        verify(!server.requests.some(request => request.method === "DELETE"));
        tryVerify(() => !findChild(second, "musicUnseenButtons").visible, 2000);
        tap();
        tryVerify(() => server.requests.some(request => request.method === "DELETE"));
    }

    /** Pictures that load, which no server has to send, or that do not. */
    function covers(count, missing) {
        const picture = "data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='8' height='8'><rect width='8' height='8'/></svg>#";
        return Array.from({ length: count }, (_, i) => ({ url: (missing ? "data:image/png;base64,none" : picture) + i, blurhash: null }));
    }

    function test_a_playlist_shows_the_covers_of_its_albums() {
        const playlist = (id, images, isSmart) => ({ publicId: id, name: id, ownerPublicId: "viewer1", songCount: 0, songs: [],
                                                    isSmart: isSmart === true, coverImages: images });
        const list = createTemporaryObject(playlistsComponent, testCase.Window.window.contentItem, {
            client: createClient(createApi({ "GET /api/playlists/": ok(envelope([playlist("four", covers(4)), playlist("two", covers(2)),
                playlist("none", []), playlist("smart", [], true), playlist("lost", covers(4, true))], { total: 5 })) })),
            router: createRouter(), auth: createAuth("viewer1")
        });
        tryCompare(list, "state", "ready");
        tryVerify(() => list.list.itemAtIndex(4) !== null);
        const [four, two, none, smart, lost] = [0, 1, 2, 3, 4].map(index => findChild(list.list.itemAtIndex(index), "musicPlaylistSymbol"));
        const quarters = [0, 1, 2, 3].map(index => four.quarters.itemAt(index));
        compare(quarters.map(quarter => quarter.source), covers(4).map(cover => cover.url));
        tryCompare(four, "loaded", 4);
        verify(!four.single.visible && quarters.every(quarter => quarter.visible));
        compare(quarters.map(quarter => [quarter.x, quarter.y, quarter.width, quarter.height]),
                [[0, 0, 18, 18], [18, 0, 18, 18], [0, 18, 18, 18], [18, 18, 18, 18]]);
        // Only the corners of the whole are round.
        compare(quarters.map(quarter => [quarter.topLeftRadius, quarter.topRightRadius, quarter.bottomLeftRadius, quarter.bottomRightRadius]
                .map(radius => radius > 0)), [[true, false, false, false], [false, true, false, false], [false, false, true, false], [false, false, false, true]]);
        verify(quarters.every(quarter => quarter.hasRoundCorner));

        compare([two, none, smart].map(symbol => [symbol.parted, symbol.single.visible, symbol.single.source, symbol.single.iconName]),
                [[false, true, covers(1)[0].url, "playlists"], [false, true, "", "playlists"], [false, true, "", "sparkles"]]);
        // None of its pictures can be loaded.
        verify(lost.parted && lost.single.visible && !lost.quarters.itemAt(0).visible);
        compare(lost.single.iconName, "playlists");
        list.visible = false;

        const page = createTemporaryObject(playlistDetailComponent, testCase.Window.window.contentItem, {
            client: createClient(createApi({ "GET /api/playlists/four": ok(envelope(playlist("four", covers(4)))),
                                             "GET /api/playlists/none": ok(envelope(playlist("none", []))) })), router: createRouter(),
            controller: createController(), auth: createAuth("viewer1"), params: { publicId: "four" }
        });
        tryCompare(page.header.artwork, "loaded", 4);
        page.params = { publicId: "none" };
        tryVerify(() => !page.header.artwork.parted && page.header.artwork.single.visible);
        compare([page.header.artwork.loaded, page.header.artwork.single.iconName], [0, "playlists"]);
    }

    function test_a_long_list_of_playlists_makes_the_rows_in_sight_only() {
        const rows = Array.from({ length: 300 }, (_, i) => ({ publicId: "p" + i, name: "List " + i, ownerPublicId: "viewer1", songCount: 1, coverImages: covers(4) }));
        const list = createTemporaryObject(playlistsComponent, testCase.Window.window.contentItem, {
            client: createClient(createApi({ "GET /api/playlists/": (body, query) => {
                const offset = Number(query.offset || 0);
                return ok(envelope(rows.slice(offset, offset + Number(query.limit || 100)), { total: 300 }));
            } })), router: createRouter(), auth: createAuth("viewer1")
        });
        tryVerify(() => list.list.count === 300 && list.list.itemAtIndex(0) !== null);
        compare(list.list.itemAtIndex(150), null);
        list.list.itemAtIndex(0).forceActiveFocus(Qt.TabFocusReason);
        for (let i = 0; i < 40; ++i) keyClick(Qt.Key_Down);
        const row = list.list.itemAtIndex(40);
        verify(row !== null && row.activeFocus);
        const y = row.mapToItem(list, 0, 0).y;
        verify(y > 0 && y + row.height <= list.height, "the keys scroll to the row");
    }

    function test_the_menu_waits_for_a_change_that_is_on_its_way() {
        const answers = [];
        const songs = [1, 2].map(n => ({ publicId: "s" + n, title: "Song " + n, available: true, length: 100 }));
        const api = createApi({ "GET /api/playlists/pl1": ok(envelope({ publicId: "pl1", name: "Trip", ownerPublicId: "viewer1", revision: "r1", songs: songs })) });
        const page = createTemporaryObject(playlistDetailComponent, testCase.Window.window.contentItem, {
            client: createClient(api), controller: createController(), router: createRouter(), auth: createAuth("viewer1"), params: { publicId: "pl1" }
        });
        tryCompare(page, "state", "ready");
        const usable = () => page.menu.entries().filter(entry => entry.id && entry.enabled !== false).map(entry => entry.id);
        compare(usable(), ["edit", "copy", "delete"]);
        api.routes["POST /api/playlists/pl1/reorder"] = ok(envelope({ revision: "r2" }));
        api.holding = true;
        page.reorderSong(0, 1);
        tryVerify(() => api.held !== null);
        compare(usable(), ["copy"]);
        api.held();
        tryVerify(() => usable().length === 3);
    }

    function test_playlist_detail_leave_and_error_retry() {
        let playlist = {
            publicId: "pl2", ownerPublicId: "owner1", collaboratorPublicIds: ["viewer1"],
            name: "Shared", description: null, isPublic: false, isCollaborative: true,
            isSmart: false, songCount: 0, revision: "rev0000000000009", songs: []
        };
        let leaveFailure = false;
        const routes = {};
        routes["GET /api/playlists/pl2"] = function() {
            if (routes.failGet) return failure(404, "Playlist not found");
            return ok(envelope(clone(playlist)));
        };
        routes["DELETE /api/playlists/pl2/collaborators/viewer1"] = function() {
            if (leaveFailure) return failure(403, "You cannot leave this playlist.");
            return ok(null, 204);
        };
        const api = createApi(routes);
        const router = createRouter();
        const page = createTemporaryObject(playlistDetailComponent, testCase.Window.window.contentItem, {
            client: createClient(api), router: router, controller: createController(), auth: createAuth("viewer1"),
            params: { publicId: "pl2" }
        });
        tryCompare(page, "state", "ready");
        verify(!page.isOwner);
        verify(page.isCollaborator);
        verify(page.canEditSongs);
        // Someone else's playlist can only be left.
        compare(page.menu.entries().filter(entry => entry.id).map(entry => entry.id), ["copy", "leave"]);
        verify(!page.shareButton.visible);
        compare(page.songs.length, 0);

        leaveFailure = true;
        page.leavePlaylist();
        tryVerify(() => testCase.said("You cannot leave this playlist."));
        leaveFailure = false;
        page.leavePlaylist();
        tryVerify(() => router.navigations.length > 0);
        compare(router.navigations[router.navigations.length - 1], "/music/playlists");

        routes.failGet = true;
        page.read.refresh();
        tryCompare(page, "state", "error");
        compare(page.errorMessage, "Playlist not found");
        verify(page.stateView.errorState.visible);
        routes.failGet = false;
        page.stateView.errorState.retryButton.activate();
        tryCompare(page, "state", "ready");
    }

    Component {
        id: toastHostComponent
        QtObject {
            property var shown: []
            function notify(text, kind, actionText, action) {
                shown = shown.concat([{ text: text, kind: kind, actionText: actionText, action: action }]);
            }
        }
    }

    function test_add_to_playlist_dialog_search_add_create_and_error() {
        let playlists = [
            { publicId: "smart1", name: "Smart Mix", isSmart: true, songCount: 3, ownerPublicId: "viewer1" },
            { publicId: "pl1", name: "Road Trip", isSmart: false, songCount: 2, ownerPublicId: "viewer1" }
        ];
        let failAdd = false;
        const routes = { "GET /api/playlists/pl1": ok(envelope({ publicId: "pl1", name: "Road Trip", songs: [] })) };
        routes["GET /api/playlists/"] = function(body, query) {
            return ok(envelope(clone(playlists), { total: playlists.length, limit: 100, offset: query.offset || 0 }));
        };
        routes["POST /api/playlists/pl1/songs"] = function(body) {
            if (failAdd) return failure(409, "The playlist already holds the most songs a playlist may hold.");
            return ok({ songId: body.songId, position: 2 }, 201);
        };
        routes["POST /api/playlists/"] = function(body) {
            if (!body.name) return failure(422, "Validation failed");
            const created = { publicId: "plnew", name: body.name, isSmart: body.isSmart === true, songCount: 0, ownerPublicId: "viewer1" };
            playlists = playlists.concat([created]);
            return ok(clone(created), 201);
        };
        routes["POST /api/playlists/plnew/songs"] = function(body) {
            return ok({ songId: body.songId, position: 0 }, 201);
        };
        const api = createApi(routes);
        const dialog = createTemporaryObject(addDialogComponent, testCase.Window.window.contentItem, { client: createClient(api) });
        const added = [];
        dialog.added.connect(function(id, name) { added.push({ id: id, name: name }); });
        dialog.openFor("song1", "Song One");
        tryCompare(dialog, "state", "ready");
        verify(dialog.opened);
        compare(dialog.playlists.length, 2);
        compare(dialog.filteredPlaylists.length, 1);
        compare(dialog.filteredPlaylists[0].publicId, "pl1");
        compare(dialog.songTitle, "Song One");

        dialog.searchText = "road";
        compare(dialog.filteredPlaylists.length, 1);
        dialog.searchText = "nope";
        compare(dialog.filteredPlaylists.length, 0);
        dialog.searchText = "";

        failAdd = true;
        dialog.addToPlaylist("pl1", "Road Trip");
        tryCompare(dialog, "errorMessage", "The playlist already holds the most songs a playlist may hold.");
        verify(dialog.errorText.visible);
        failAdd = false;
        dialog.addToPlaylist("pl1", "Road Trip");
        tryVerify(() => added.length === 1);
        compare(api.lastRequest("POST", "/api/playlists/pl1/songs").body.songId, "song1");
        compare(added[0].id, "pl1");
        verify(!dialog.opened);

        dialog.openFor("song2", "Song Two");
        wait(0);
        dialog.newName = "   ";
        dialog.createAndAdd();
        tryCompare(dialog, "errorMessage", "Playlist name is required.");
        dialog.newName = "New Playlist";
        dialog.createAndAdd();
        tryVerify(() => added.length === 2);
        const createRequest = api.lastRequest("POST", "/api/playlists/");
        compare(createRequest.body.name, "New Playlist");
        compare(createRequest.body.isSmart, false);
        compare(createRequest.body.isPublic, false);
        compare(createRequest.body.isCollaborative, false);
        const addRequest = api.lastRequest("POST", "/api/playlists/plnew/songs");
        compare(addRequest.body.songId, "song2");
        compare(added[1].id, "plnew");
        verify(!dialog.opened);

        // The playlist is there, and the song is not in it.
        routes["POST /api/playlists/plnew/songs"] = failure(503, "Busy");
        dialog.openFor("song3", "Song Three");
        dialog.newName = "Another";
        dialog.createAndAdd();
        tryCompare(dialog, "errorMessage", "Busy");
        verify(dialog.opened);
        compare(added.length, 2);
        dialog.close();
    }
}
