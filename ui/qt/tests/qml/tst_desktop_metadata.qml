import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Desktop.Shell
import Baander.Test

/** Editing an album, artist or song in the Details tab: autosave, conflicts, locks, artwork and MusicBrainz. */
TestCase {
    id: testCase
    name: "DesktopMetadata"
    when: windowShown
    width: 1440
    height: 900

    Component {
        id: controllerComponent
        QtObject {
            property var playbackQueue: QtObject {
                property var queue: []
                property int currentIndex: -1
                property var currentTrack: ({})
                property string sourceTitle: ""
            }
            property var musicEngine: QtObject {
                property var currentTrack: ({})
                property int currentIndex: -1
                property real position: 0
                property real duration: 0
                property real volume: 1
                property string state: "stopped"
            }
            property bool playerOpen: false
        }
    }

    Component {
        id: apiComponent
        QtObject {
            id: api
            property var routes: ({})
            property var requests: []
            /** Requests whose answers wait in `held` until the test calls them. */
            property var holding: []
            property var held: []

            function send(method, path, body, query, callback) {
                const key = method + " " + path;
                api.requests = api.requests.concat([{ key: key, method: method, path: path, body: body, query: query }]);
                const route = api.routes[key];
                const response = typeof route === "function" ? route(body, query)
                    : (route || testCase.failure(404, "No route for " + key));
                if (api.holding.indexOf(key) >= 0) api.held = api.held.concat([() => callback(response)]);
                else callback(response);
            }
            function sent(key) { return api.requests.filter(request => request.key === key); }
            function get(path, callback) { api.send("GET", path, null, {}, callback); }
            function getWithQuery(path, query, callback) { api.send("GET", path, null, query, callback); }
            function post(path, body, callback) { api.send("POST", path, body, {}, callback); }
            function put(path, body, callback) { api.send("PUT", path, body, {}, callback); }
            function patch(path, body, callback) { api.send("PATCH", path, body, {}, callback); }
            function remove(path, body, callback) { api.send("DELETE", path, body, {}, callback); }
        }
    }

    Component {
        id: liveComponent
        QtObject {
            property bool ready: true
            property var families: ["catalog"]
            property string state: "current"
            signal changed(var families)
            function isFamily(name) { return true; }
        }
    }

    Component { id: authComponent; QtObject { property bool authenticated: true; property bool isAdmin: true } }
    Component { id: hostComponent; Item { width: 1440; height: 900 } }
    Component { id: shellComponent; DesktopShell {} }
    Component { id: clientComponent; ScriptedClient {} }
    Component { id: menuComponent; DesktopItemContextMenu { width: 100; height: 100 } }

    function ok(data) { return { ok: true, status: 200, data: data, error: "", errorCode: "" }; }
    function failure(status, error) { return { ok: false, status: status, data: null, error: error, errorCode: "" }; }

    /** The server: one album, artist and song, changed by PATCH as the API does. */
    function catalog() {
        return {
            album: { publicId: "album-9", title: "Arrival", type: "album", year: 1976, label: "Polar", barcode: null,
                     country: "SE", language: "eng", mbid: "mb-9", lockedFields: [], artists: [{ publicId: "artist-9", name: "ABBA" }],
                     coverImage: { url: testCase.oldCover },
                     songs: [{ publicId: "song-91", title: "Dancing Queen", artistName: "ABBA", length: 230, available: true, track: 1 }] },
            artist: { publicId: "artist-9", name: "ABBA", type: "group", country: "SE", disambiguation: null, sortName: "ABBA",
                      mbid: null, lockedFields: [], coverImage: null },
            song: { publicId: "song-91", title: "Dancing Queen", artistName: "ABBA", albumName: "Arrival", albumId: "album-9", year: 1976,
                    track: 1, disc: 1, length: 230, bitrate: 320000, explicit: false, available: true, path: "/music/dancing-queen.flac",
                    mbid: null, lockedFields: [] }
        };
    }

    function patchRoute(items, kind) {
        // An answer carries neither the cover nor the relations of the item.
        return body => {
            items[kind] = Object.assign({}, items[kind], body);
            const answer = Object.assign({}, items[kind]);
            for (const relation of ["coverImage", "artists", "songs"]) delete answer[relation];
            return ok({ data: answer });
        };
    }

    function createShell(options) {
        const extra = options || ({});
        const items = catalog();
        const read = kind => () => ok({ data: JSON.parse(JSON.stringify(items[kind])) });
        const host = createTemporaryObject(hostComponent, testCase.Window.window.contentItem, { width: extra.width || 1440, height: 900 });
        const api = createTemporaryObject(apiComponent, testCase);
        api.routes = Object.assign({
            "GET /api/albums/album-9": read("album"),
            "GET /api/artists/artist-9": read("artist"),
            "GET /api/songs/song-91": read("song"),
            "GET /api/albums/": () => ok({ data: [Object.assign({}, items.album)], meta: { total: 1 } }),
            "GET /api/songs/": ok({ data: [] }),
            "GET /api/genres/": ok({ data: [] }),
            "GET /api/albums/album-9/duplicates": ok({ data: [] }),
            "GET /api/user/albums/loved/state": ok({ data: { "album-9": false } }),
            "GET /api/user/artists/loved/state": ok({ data: { "artist-9": false } }),
            "GET /api/user/songs/loved/state": ok({ data: { "song-91": false } }),
            "PATCH /api/albums/album-9": patchRoute(items, "album"),
            "PATCH /api/artists/artist-9": patchRoute(items, "artist"),
            "PATCH /api/songs/song-91": body => {
                const answer = patchRoute(items, "song")(body);
                items.album.songs[0].title = items.song.title;
                return answer;
            }
        }, extra.routes || {});
        const client = createTemporaryObject(clientComponent, testCase, { server: api });
        tryCompare(client, "current", true);
        const live = createTemporaryObject(liveComponent, testCase);
        const auth = createTemporaryObject(authComponent, testCase, { isAdmin: extra.isAdmin !== false });
        const shell = createTemporaryObject(shellComponent, host, {
            controller: createTemporaryObject(controllerComponent, testCase), client: client, live: live, auth: auth, isAdmin: auth.isAdmin
        });
        verify(shell !== null);
        tryVerify(() => shell.routeView.currentScreen !== null);
        // The new screen takes the focus from the event loop.
        wait(0);
        const details = shell.contextPanel.details;
        details.client = client;
        tryVerify(() => details.draft.fields.has("album"));
        return { host: host, items: items, api: api, client: client, live: live, auth: auth, shell: shell, panel: shell.contextPanel };
    }

    /** Pages read the application's client and account, which a test does not have. */
    function openPage(f, path, name) {
        f.shell.navigate(path);
        tryCompare(f.shell.routeView.currentMatch, "name", name);
        wait(0);
        const page = f.shell.routeView.currentScreen;
        page.auth = f.auth;
        if (page.api !== undefined) page.api = f.api;
        if (page.client !== undefined) page.client = f.client;
        return page;
    }

    function openEditor(options, kind, publicId) {
        const f = createShell(options);
        DesktopSelection.edit(kind || "album", publicId || "album-9");
        tryVerify(() => findChild(f.panel, "metadataEditor") !== null);
        f.draft = f.panel.details.draft;
        return f;
    }

    function field(f, key) {
        const row = findChild(f.panel, "metadataField-" + key);
        verify(row !== null, "field " + key);
        return row;
    }

    function type(f, key, text) {
        const input = field(f, key).input;
        input.focusInput();
        input.selectAll();
        if (text.length === 0) keyClick(Qt.Key_Backspace);
        for (const letter of text) keyClick(letter);
        compare(input.text, text);
    }

    function toasts(f) {
        const model = f.shell.toasts.toastModel;
        return Array.from({ length: model.count }, (_, i) => model.get(i).toastText);
    }

    readonly property string oldCover: "data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGMocJgAAAJkAUE1bq+lAAAAAElFTkSuQmCC"
    readonly property string newCover: "data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGMwaEgAAAH0ARGiJiD9AAAAAElFTkSuQmCC"
    readonly property string patchAlbum: "PATCH /api/albums/album-9"

    // ---- saving ----

    function test_an_edited_title_is_saved_alone_and_shows_in_details_and_on_the_page() {
        const f = createShell();
        const page = openPage(f, "/music/albums/album-9", "music.album");
        tryCompare(page, "albumTitle", "Arrival");
        page.headerMenu.openFor(0, 0, "album", page.album);
        page.headerMenu.trigger("edit");
        compare(f.shell.activeContextTab, "details");
        tryVerify(() => findChild(f.panel, "metadataEditor") !== null);

        type(f, "title", "Arrivals");
        compare(f.api.sent(patchAlbum).length, 0);
        tryVerify(() => f.api.sent(patchAlbum).length === 1);
        compare(f.api.sent(patchAlbum)[0].body, { title: "Arrivals" });
        tryVerify(() => toasts(f).length > 0);
        compare(toasts(f), ["Album updated"]);
        tryCompare(page, "albumTitle", "Arrivals");
        compare(page.artworkUrl, testCase.oldCover);
        compare(page.songs.length, 1);

        findChild(f.panel, "contextSelectionEdit").activate();
        tryVerify(() => findChild(f.panel, "metadataEditor") === null);
        tryCompare(findChild(f.panel, "contextSelectionTitle"), "text", "Arrivals");
        compare(findChild(f.panel, "contextSelectionTrack-0").title, "Dancing Queen");
        wait(900);
        compare(f.api.sent(patchAlbum).length, 1);

        // Escape closes the form and not the panel around it.
        const edit = findChild(f.panel, "contextSelectionEdit");
        edit.forceActiveFocus();
        keyClick(Qt.Key_Return);
        tryVerify(() => findChild(f.panel, "metadataEditor") !== null);
        findChild(f.panel, "metadataField-title").input.focusInput();
        keyClick(Qt.Key_Escape);
        tryVerify(() => findChild(f.panel, "metadataEditor") === null);
        compare(edit.activeFocus, true);
        compare(f.shell.contextPanelOpen, true);
    }

    function test_lists_and_track_rows_show_the_saved_item() {
        const f = createShell();
        const page = openPage(f, "/music/albums", "music.albums");
        tryVerify(() => page.rows.length === 1 && page.rows[0].title === "Arrival");
        DesktopSelection.edit("album", "album-9");
        tryVerify(() => findChild(f.panel, "metadataEditor") !== null);
        type(f, "title", "Arrivals");
        tryVerify(() => page.rows[0].title === "Arrivals");
        compare(page.rows[0].artists[0].name, "ABBA");

        const album = openPage(f, "/music/albums/album-9", "music.album");
        tryVerify(() => album.songs.length === 1);
        DesktopSelection.edit("song", "song-91");
        tryVerify(() => findChild(f.panel, "metadataField-track") !== null);
        type(f, "title", "Dancing King");
        tryVerify(() => album.songs[0].title === "Dancing King");
    }

    function test_a_long_song_list_stays_where_it_is_scrolled_data() {
        return [{ tag: "column browser", path: "/music/songs", name: "music.songs", list: "columnBrowserSongs", open: () => {} },
                { tag: "browse list", path: "/music/browse", name: "music.browse", list: "musicBrowseSongList",
                  open: page => page.setViewMode("list") }];
    }

    function test_a_long_song_list_stays_where_it_is_scrolled(data) {
        const songs = Array.from({ length: 200 }, (_, i) => ({ publicId: "song-" + i, title: "Song " + i, artistName: "ABBA", length: 200, available: true }));
        const f = createShell({ routes: { "GET /api/songs/": () => ok({ data: songs, meta: { total: 200 } }), "GET /api/artists/": ok({ data: [] }) } });
        const page = openPage(f, data.path, data.name);
        data.open(page);
        const list = findChild(page, data.list);
        verify(list !== null);
        tryVerify(() => list.count >= 200);
        list.contentY = 1600;
        songs[60] = Object.assign({}, songs[60], { title: "Waterloo" });
        DesktopSelection.saved("song");
        const saved = () => JSON.parse(list.model.get(60).json);
        tryVerify(() => saved().title === "Waterloo");
        compare(saved().artistName, "ABBA");
        wait(50);
        compare(list.contentY, 1600);
    }

    function test_numbers_choices_and_switches_send_their_own_types() {
        const f = openEditor({}, "song", "song-91");
        type(f, "year", "1977");
        field(f, "explicit").input.toggle();
        tryVerify(() => f.api.sent("PATCH /api/songs/song-91").length === 1);
        compare(f.api.sent("PATCH /api/songs/song-91")[0].body, { year: 1977, explicit: true });

        DesktopSelection.edit("artist", "artist-9");
        tryVerify(() => findChild(f.panel, "metadataField-sortName") !== null);
        const kinds = field(f, "type").input;
        compare(kinds.currentLabel, "Group");
        kinds.selectIndex(kinds.indexOfValue("person"));
        tryVerify(() => f.api.sent("PATCH /api/artists/artist-9").length === 1);
        compare(f.api.sent("PATCH /api/artists/artist-9")[0].body, { type: "person" });
        tryVerify(() => toasts(f).slice(-1)[0] === "Artist updated");
    }

    function test_text_typed_while_a_save_runs_is_saved_after_it() {
        const f = openEditor();
        f.api.holding = [patchAlbum];
        type(f, "title", "One");
        tryVerify(() => f.api.held.length === 1);
        type(f, "title", "Two");
        wait(900);
        compare(f.api.sent(patchAlbum).length, 1);
        f.api.holding = [];
        f.api.held[0]();
        compare(field(f, "title").input.text, "Two");
        tryVerify(() => f.api.sent(patchAlbum).length === 2);
        compare(f.api.sent(patchAlbum)[1].body, { title: "Two" });
        compare(f.items.album.title, "Two");
    }

    function test_selecting_another_item_saves_the_edits_first() {
        const f = openEditor();
        f.api.holding = [patchAlbum];
        type(f, "title", "One");
        tryVerify(() => f.api.held.length === 1);
        type(f, "title", "Two");
        DesktopSelection.follow("artist", "artist-9");
        tryVerify(() => findChild(f.panel, "metadataField-name") !== null);
        compare(field(f, "name").input.text, "ABBA");
        // The two saves of the album stay in order.
        compare(f.api.sent(patchAlbum).length, 1);
        f.api.holding = [];
        f.api.held[0]();
        tryVerify(() => f.api.sent(patchAlbum).length === 2);
        compare(f.api.sent(patchAlbum)[1].body, { title: "Two" });
        compare(field(f, "name").input.text, "ABBA");

        type(f, "name", "Abba");
        findChild(f.panel, "contextSelectionEdit").activate();
        tryVerify(() => f.api.sent("PATCH /api/artists/artist-9").length === 1);
    }

    function test_a_value_the_server_cannot_take_is_not_sent() {
        const f = openEditor();
        type(f, "title", "");
        compare(field(f, "title").input.errorText, "Enter a title.");
        type(f, "year", "");
        compare(field(f, "year").input.errorText, "A saved number can be changed, not removed.");
        type(f, "label", "Polydor");
        tryVerify(() => f.api.sent(patchAlbum).length === 1);
        compare(f.api.sent(patchAlbum)[0].body, { label: "Polydor" });
        type(f, "title", "Arrival");
        compare(field(f, "title").input.errorText, "");
        wait(900);
        compare(f.api.sent(patchAlbum).length, 1);
    }

    function test_a_refused_save_says_why_and_keeps_the_edits() {
        const f = openEditor({ routes: { "PATCH /api/albums/album-9": failure(403, "Administrators only.") } });
        type(f, "title", "Arrivals");
        const notice = findChild(f.panel, "metadataSaveError");
        tryCompare(notice, "visible", true);
        compare(findChild(notice, "metadataSaveErrorText").text, "Administrators only.");
        compare(toasts(f), ["Administrators only."]);
        compare(field(f, "title").input.text, "Arrivals");

        f.api.routes = Object.assign({}, f.api.routes, { "PATCH /api/albums/album-9": patchRoute(f.items, "album") });
        findChild(notice, "metadataRetry").activate();
        tryVerify(() => f.items.album.title === "Arrivals");
        compare(notice.visible, false);
    }

    function test_fields_the_answer_leaves_out_say_so() {
        const f = openEditor();
        compare(field(f, "catalogNumber").input.placeholderText, "Saved value not shown");
        compare(field(f, "barcode").input.placeholderText, "Barcode");
        type(f, "catalogNumber", "POLS 272");
        tryVerify(() => f.api.sent(patchAlbum).length === 1);
        compare(f.api.sent(patchAlbum)[0].body, { catalogNumber: "POLS 272" });
        compare(findChild(f.panel, "metadataFact-mbid").value, "mb-9");
        verify(findChild(f.panel, "metadataFact-path") === null);
    }

    // ---- conflicts ----

    function test_a_conflict_offers_both_values_data() {
        return [
            { tag: "keep", button: "metadataKeepEdits", shown: "Mine", sent: [{ title: "Mine" }] },
            { tag: "server", button: "metadataUseServer", shown: "Theirs", sent: [] }
        ];
    }

    function test_a_conflict_offers_both_values(data) {
        const f = openEditor();
        type(f, "title", "Mine");
        f.items.album.title = "Theirs";
        f.items.album.label = "Polydor";
        f.client.change(["catalog"]);
        const notice = findChild(f.panel, "metadataConflict");
        tryCompare(notice, "visible", true);
        const row = findChild(notice, "metadataConflictField-title");
        compare(row.mine, "Mine");
        compare(row.theirs, "Theirs");
        // A field without an edit follows the server.
        compare(field(f, "label").input.text, "Polydor");
        wait(900);
        compare(f.api.sent(patchAlbum).length, 0);

        findChild(notice, data.button).activate();
        compare(notice.visible, false);
        compare(field(f, "title").input.text, data.shown);
        wait(900);
        compare(f.api.sent(patchAlbum).map(request => request.body), data.sent);
    }

    function test_leaving_an_open_conflict_says_that_the_edits_are_gone() {
        const f = openEditor();
        type(f, "title", "Mine");
        f.items.album.title = "Theirs";
        f.client.change(["catalog"]);
        tryCompare(findChild(f.panel, "metadataConflict"), "visible", true);
        DesktopSelection.follow("artist", "artist-9");
        compare(toasts(f), ["Your unsaved edits were dropped, because the album changed on the server."]);
        wait(900);
        compare(f.api.sent(patchAlbum).length, 0);
    }

    function test_a_read_that_began_before_a_save_does_not_bring_the_old_value_back() {
        const f = openEditor();
        type(f, "title", "Mine");
        f.api.holding = ["GET /api/albums/album-9"];
        f.client.change(["catalog"]);
        tryVerify(() => f.api.held.length === 1);
        tryVerify(() => f.api.sent(patchAlbum).length === 1);
        f.api.held[0]();
        wait(20);
        compare(field(f, "title").input.text, "Mine");
        verify(!findChild(f.panel, "metadataConflict").visible);
        // It is read again after the save.
        tryVerify(() => f.api.held.length === 2);
        f.api.held[1]();
        tryCompare(f.panel.details, "title", "Mine");
        compare(field(f, "title").input.text, "Mine");
    }

    function test_a_match_shows_on_the_album_page() {
        const f = createShell();
        const page = openPage(f, "/music/albums/album-9", "music.album");
        tryVerify(() => page.songs.length === 1);
        DesktopSelection.edit("album", "album-9");
        tryVerify(() => f.panel.details.matchDialog !== null);
        f.items.album.label = "Epic";
        f.items.album.songs[0].title = "Dancing King";
        f.panel.details.matchDialog.applied({ fields: ["label"] });
        tryVerify(() => page.album.label === "Epic");
        compare(page.songs[0].title, "Dancing King");
        tryVerify(() => field(f, "label").input.text === "Epic");
    }

    function test_an_item_that_is_gone_leaves_the_form() {
        const f = openEditor();
        f.api.routes = Object.assign({}, f.api.routes, { "GET /api/albums/album-9": failure(404, "This album no longer exists.") });
        f.client.change(["catalog"]);
        tryCompare(f.panel.details, "status", "error");
        compare(f.panel.details.errorMessage, "This album no longer exists.");
        tryVerify(() => findChild(f.panel, "metadataEditor") === null);
    }

    // ---- locks ----

    function test_locking_a_field_sends_the_locked_fields() {
        const f = openEditor();
        const lock = findChild(f.panel, "metadataLock-title");
        compare(lock.checked, false);
        lock.toggle();
        tryVerify(() => f.api.sent(patchAlbum).length > 0);
        compare(f.api.sent(patchAlbum).map(request => request.body), [{ lockedFields: ["title"] }]);
        verify(!field(f, "title").editable);
        compare(field(f, "title").input.readOnly, true);
        verify(field(f, "label").editable);

        lock.toggle();
        tryVerify(() => f.api.sent(patchAlbum).length > 1);
        compare(f.api.sent(patchAlbum)[1].body, { lockedFields: [] });
        verify(field(f, "title").editable);
        type(f, "title", "Arrivals");
        tryVerify(() => f.api.sent(patchAlbum).length > 2);
        tryVerify(() => toasts(f).length > 0);
        verify(findChild(f.panel, "metadataLock-title") === lock);
    }

    function test_a_lock_set_elsewhere_can_be_removed() {
        const f = createShell();
        f.items.album.lockedFields = ["title", "label"];
        DesktopSelection.edit("album", "album-9");
        tryVerify(() => findChild(f.panel, "metadataLock-label") !== null);
        verify(!field(f, "label").editable);
        verify(findChild(f.panel, "metadataLock-country") === null);
        findChild(f.panel, "metadataLock-label").toggle();
        tryVerify(() => f.api.sent(patchAlbum).length > 0);
        compare(f.api.sent(patchAlbum)[0].body, { lockedFields: ["title"] });
        verify(field(f, "label").editable);
    }

    // ---- artwork and MusicBrainz ----

    readonly property string uploadCover: "POST /api/albums/album-9/cover"
    readonly property url picture: Qt.resolvedUrl("cover.png")

    function test_a_refused_image_leaves_the_cover() {
        const f = openEditor({ routes: { [uploadCover]: failure(422, "This image is damaged.") } });
        f.draft.uploadImage(testCase.picture);
        tryVerify(() => toasts(f).length > 0);
        compare(toasts(f), ["This image is damaged."]);
        compare(f.panel.details.artworkSource, testCase.oldCover);
        compare(f.draft.imageBusy, false);
    }

    function test_an_uploaded_and_a_removed_cover_show_in_details_and_on_the_page() {
        const f = createShell({ routes: {
            [uploadCover]: () => {
                f.items.album.coverImage = { url: testCase.newCover };
                return ok({ publicId: "new", url: testCase.newCover });
            },
            "DELETE /api/albums/album-9/cover": () => {
                f.items.album.coverImage = null;
                return { ok: true, status: 204, data: null, error: "" };
            }
        } });
        const page = openPage(f, "/music/albums/album-9", "music.album");
        tryCompare(page, "artworkUrl", testCase.oldCover);
        DesktopSelection.edit("album", "album-9");
        tryVerify(() => findChild(f.panel, "metadataArtworkRemove") !== null);
        f.panel.details.draft.uploadImage(testCase.picture);
        tryVerify(() => toasts(f).length > 0);
        compare(f.api.sent(uploadCover).length, 1);
        compare(toasts(f), ["Image uploaded"]);
        tryCompare(f.panel.details, "artworkSource", testCase.newCover);
        tryCompare(page, "artworkUrl", testCase.newCover);

        findChild(f.panel, "metadataArtworkRemove").activate();
        tryVerify(() => toasts(f).slice(-1)[0] === "Image removed");
        tryCompare(f.panel.details, "artworkSource", "");
        tryCompare(page, "artworkUrl", "");
        verify(!findChild(f.panel, "metadataArtworkRemove").visible);
    }

    function test_a_song_has_no_artwork_to_edit() {
        const f = openEditor({}, "song", "song-91");
        verify(findChild(f.panel, "metadataArtworkUpload") === null || !findChild(f.panel, "metadataArtworkUpload").visible);
        compare(findChild(f.panel, "metadataFact-bitrate").value, "320 kbps");
        compare(findChild(f.panel, "metadataFact-path").value, "/music/dancing-queen.flac");
    }

    function test_musicbrainz_opens_for_a_song_and_an_artist_and_its_result_shows() {
        const f = openEditor({ routes: {
            "GET /api/admin/metadata/match/song/song-91/candidates": ok({ data: { type: "song", title: "Dancing Queen", artist: "ABBA", candidates: [] } }),
            "GET /api/admin/metadata/match/artist/artist-9/candidates": ok({ data: { type: "artist", title: "ABBA", artist: null, candidates: [] } })
        } }, "song", "song-91");
        findChild(f.panel, "metadataMusicBrainz").activate();
        const dialog = f.panel.details.matchDialog;
        tryCompare(dialog, "opened", true);
        compare([dialog.itemType, dialog.publicId, dialog.itemTitle, dialog.itemArtist], ["song", "song-91", "Dancing Queen", "ABBA"]);
        f.items.song.year = 1974;
        dialog.close();
        dialog.applied({ fields: ["year"] });
        tryVerify(() => field(f, "year").input.text === "1974");

        DesktopSelection.edit("artist", "artist-9");
        tryVerify(() => findChild(f.panel, "metadataField-sortName") !== null);
        findChild(f.panel, "metadataMusicBrainz").activate();
        const other = f.panel.details.matchDialog;
        compare([other.opened, other.itemType, other.itemTitle], [true, "artist", "ABBA"]);
        other.close();
    }

    // ---- who may edit ----

    function test_a_member_sees_no_edit_entry() {
        const f = createShell({ isAdmin: false });
        const page = openPage(f, "/music/albums/album-9", "music.album");
        DesktopSelection.edit("album", "album-9");
        tryCompare(findChild(f.panel, "contextSelectionTitle"), "text", "Arrival");
        verify(!findChild(f.panel, "contextSelectionEdit").visible);
        verify(findChild(f.panel, "metadataEditor") === null);
        page.headerMenu.openFor(0, 0, "album", page.album);
        compare(page.headerMenu.buildModel().some(entry => entry.id === "edit"), false);
        compare(f.api.sent("GET /api/albums/album-9/duplicates").length, 0);
    }

    function test_the_item_menu_offers_the_edit_to_administrators_data() {
        return ["song", "album", "artist"].map(kind => ({ tag: kind, publicId: kind + "-1" }));
    }

    function test_the_item_menu_offers_the_edit_to_administrators(data) {
        const f = createShell();
        const menu = createTemporaryObject(menuComponent, f.host, { auth: f.auth });
        const ids = () => menu.buildModel().map(entry => entry.id);
        menu.kind = data.tag;
        menu.contextItem = { publicId: data.publicId };
        verify(ids().join().indexOf("info,edit") > 0);
        menu.trigger("edit");
        compare(f.panel.details.editing, true);
        compare([f.panel.details.kind, f.panel.details.publicId], [data.tag, data.publicId]);
        menu.trigger("info");
        compare(f.panel.details.editing, false);
        f.auth.isAdmin = false;
        compare(ids().indexOf("edit"), -1);
    }

    function test_the_tab_strip_shows_that_details_opened() {
        const f = createShell();
        f.panel.tabs.select("queue");
        DesktopSelection.edit("album", "album-9");
        compare(f.shell.activeContextTab, "details");
        compare(f.panel.tabs.currentKey, "details");
    }

    function test_a_movie_is_not_edited_here() {
        const f = createShell({ routes: { "GET /api/movies/movie-1": ok({ data: { publicId: "movie-1", title: "Mamma Mia!" } }) } });
        DesktopSelection.edit("album", "album-9");
        DesktopSelection.follow("movie", "movie-1");
        tryCompare(findChild(f.panel, "contextSelectionTitle"), "text", "Mamma Mia!");
        tryVerify(() => findChild(f.panel, "metadataEditor") === null);
        verify(!findChild(f.panel, "contextSelectionEdit").visible);
    }
}
