import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopAdminLibrary"
    when: windowShown
    width: 1200
    height: 800

    Component {
        id: fakeAuthComponent
        QtObject {
            property bool isAdmin: true
            property bool isSuperAdmin: true
        }
    }

    Component {
        id: fakeRouterComponent
        QtObject {
            property string route: "/admin/library"
            property var query: ({})
            property string lastPath: ""
            property string lastReplacement: ""
            function navigate(path) { lastPath = String(path); route = String(path); }
            function replace(path) { lastReplacement = String(path); route = String(path); }
        }
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var handler: null
            property var calls: []

            function wrap(okValue, status, data, error, errorCode, errorReason) {
                return {
                    ok: okValue,
                    status: status,
                    data: data,
                    error: error || "",
                    errorCode: errorCode || "",
                    errorReason: errorReason || "",
                    retryAfterSeconds: 0,
                    networkError: false
                };
            }

            function perform(method, path, body, query, callback) {
                const next = calls.slice();
                next.push({ method: method, path: path, body: body || {}, query: query || {} });
                calls = next;
                let response;
                if (handler) response = handler(method, path, body || {}, query || {});
                else response = wrap(false, 404, null, "No handler", "", "");
                if (!response) response = wrap(false, 404, null, "No response", "", "");
                if (typeof callback === "function") callback(response);
                return calls.length;
            }

            function get(path, callback) { return perform("GET", path, {}, {}, callback); }
            function getWithQuery(path, query, callback) { return perform("GET", path, {}, query, callback); }
            function post(path, body, callback) { return perform("POST", path, body, {}, callback); }
            function postWithQuery(path, body, query, callback) { return perform("POST", path, body, query, callback); }
            function put(path, body, callback) { return perform("PUT", path, body, {}, callback); }
            function putWithQuery(path, body, query, callback) { return perform("PUT", path, body, query, callback); }
            function patch(path, body, callback) { return perform("PATCH", path, body, {}, callback); }
            function patchWithQuery(path, body, query, callback) { return perform("PATCH", path, body, query, callback); }
            function remove(path, body, callback) { return perform("DELETE", path, body, {}, callback); }
            function del(path, body, callback) { return perform("DELETE", path, body, {}, callback); }
            function removeWithQuery(path, body, query, callback) { return perform("DELETE", path, body, query, callback); }
            function request(method, path, body, query, callback) { return perform(String(method).toUpperCase(), path, body, query, callback); }
        }
    }

    Component { id: clientComponent; ScriptedClient {} }
    Component {
        id: pageComponent
        AdminLibraryPage {}
    }


    function ok(data) {
        return { ok: true, status: 200, data: data, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: false };
    }

    function fail(status, message, reason) {
        return { ok: false, status: status, data: null, error: message || "Request failed",
            errorCode: "", errorReason: reason || "", retryAfterSeconds: 0, networkError: false };
    }

    function createFakeAuth(superAdmin) {
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        auth.isSuperAdmin = superAdmin;
        return auth;
    }

    function createPage(api, auth, router) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api });
        tryCompare(client, "current", true);
        const properties = { api: api, client: client, auth: auth };
        if (router !== undefined) properties.router = router;
        const page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem, properties);
        verify(page !== null);
        wait(0);
        return page;
    }

    function findCall(api, method, path) {
        for (let i = api.calls.length - 1; i >= 0; --i) {
            if (api.calls[i].method === method && api.calls[i].path === path) return api.calls[i];
        }
        return null;
    }

    function countCalls(api, method, path) {
        let count = 0;
        for (let i = 0; i < api.calls.length; ++i) {
            if (api.calls[i].method === method && (path === undefined || api.calls[i].path === path)) count += 1;
        }
        return count;
    }

    function test_route_gate_and_missing_api_states() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const nonAdmin = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        nonAdmin.isAdmin = false;
        nonAdmin.isSuperAdmin = false;
        const page = createPage(api, nonAdmin);
        compare(page.routeName, "admin.library");
        compare(page.title, "Library");
        verify(page.accessDeniedState.visible);
        compare(page.contentLoader.active, false);
        compare(api.calls.length, 0);

        const admin = createFakeAuth(true);
        const unavailablePage = createTemporaryObject(pageComponent, testCase.Window.window.contentItem, {
            client: null, auth: admin
        });
        wait(0);
        verify(unavailablePage.unavailableState.visible);
        compare(unavailablePage.contentLoader.active, false);
    }

    function test_a_podcast_library_that_the_server_keeps_has_no_path() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        let libraries = [];
        api.handler = function(method, path, body) {
            if (method === "GET" && path === "/api/libraries") return ok({ data: libraries });
            if (method === "POST" && path === "/api/libraries") {
                libraries = [{ publicId: "pod", name: body.name, slug: "pod", path: "/var/lib/baander/podcasts/pod", type: "podcast", kept: body.kept === true,
                    sortOrder: 0, lastScan: null, scanStatus: null, createdAt: "2026-12-19T10:00:00Z", updatedAt: "2026-12-19T10:00:00Z" }];
                return ok({ data: libraries[0] });
            }
            return fail(404, "Unhandled " + method + " " + path);
        };
        const tab = createPage(api, createFakeAuth(true)).contentLoader.item;
        tryCompare(tab, "loading", false);
        tab.addButton.activate();
        const dialog = tab.createDialog;
        tryCompare(dialog, "opened", true);
        const field = name => findChild(dialog.contentItem, "createLibrary" + name + "Field");
        verify(!field("Source").visible);
        verify(field("Path").visible);
        field("Name").text = "Podcasts";
        field("Type").optionSelected("podcast");
        tryCompare(field("Source"), "visible", true);
        compare(field("Source").options.map(option => option.label), ["From a folder on the server", "Bånder gets them from their feeds"]);
        compare(field("Source").currentLabel, "From a folder on the server");
        verify(field("Path").visible);
        verify(!dialog.confirmButton.enabled);

        field("Source").optionSelected("feeds");
        tryCompare(field("Path"), "visible", false);
        verify(!findChild(dialog.contentItem, "libraryValidatePathButton").visible);
        verify(dialog.confirmButton.enabled);
        // Another type comes from a folder in any case.
        field("Type").optionSelected("music");
        tryCompare(field("Path"), "visible", true);
        verify(!dialog.confirmButton.enabled);
        field("Type").optionSelected("podcast");
        dialog.confirmButton.activate();
        tryCompare(tab, "noticeText", "Library created.");
        compare(findCall(api, "POST", "/api/libraries").body, { kept: true, name: "Podcasts", type: "podcast" });
        tryVerify(() => tab.libraries.length === 1);
        compare(tab.libraries[0].placeText, "Bånder gets the podcasts from their feeds");
        tab.openDelete(tab.libraries[0]);
        verify(tab.deleteDialog.message.endsWith("? Its podcasts go with their episodes, their files and everybody's places in them. This action cannot be undone."));
        tab.deleteDialog.close();
        tab.openScan(tab.libraries[0]);
        tryCompare(tab.scanDialog, "opened", true);
        compare(tab.scanDialog.message, "Start a scan for Podcasts. Bånder looks for new episodes of all its podcasts.");
        verify(!findChild(tab.scanDialog.contentItem, "scanRescanCheck").visible);
    }

    function test_libraries_list_create_validate_scan_edit_delete_and_scan_all() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createFakeAuth(true);
        let libraries = [
            { publicId: "lib1", name: "Music", slug: "music", path: "/srv/music", type: "music",
              sortOrder: 1, lastScan: null, scanStatus: "completed", createdAt: "2026-12-01T10:00:00Z",
              updatedAt: "2026-12-01T10:00:00Z" }
        ];
        let validateResponse = { valid: true, error: null, resolvedPath: "/srv/media/music", exists: true, readable: true };
        let createStatus = 201;
        let deleteStatus = 200;
        api.handler = function(method, path, body, query) {
            if (method === "GET" && path === "/api/libraries") return ok({ data: libraries });
            if (method === "GET" && path === "/api/libraries/lib1") return ok({ data: libraries[0] });
            if (method === "POST" && path === "/api/libraries/validate-path") {
                return ok({ data: validateResponse });
            }
            if (method === "POST" && path === "/api/libraries") {
                if (createStatus !== 201) return fail(createStatus, "Slug already exists");
                const created = { publicId: "lib-new", name: body.name, slug: body.slug || "new", path: body.path,
                    type: body.type, sortOrder: 0, lastScan: null, scanStatus: null,
                    createdAt: "2026-12-19T10:00:00Z", updatedAt: "2026-12-19T10:00:00Z" };
                libraries = libraries.concat([created]);
                return ok({ data: created });
            }
            if (method === "PATCH" && path === "/api/libraries/lib1") {
                libraries = [Object.assign({}, libraries[0], body)];
                return ok({ data: libraries[0] });
            }
            if (method === "POST" && path === "/api/libraries/lib1/scan") return ok({ data: libraries[0] });
            if (method === "POST" && path === "/api/libraries/scan-all") return ok({ data: { dispatched: 2, skipped: 1 } });
            if (method === "DELETE" && path === "/api/libraries/lib1") {
                if (deleteStatus !== 200) return fail(deleteStatus, "Cannot delete");
                libraries = [];
                return ok({ data: null });
            }
            return fail(404, "Unhandled " + method + " " + path);
        };
        const page = createPage(api, auth);
        const tab = page.contentLoader.item;
        verify(tab !== null);
        tryCompare(tab, "loading", false);
        compare(tab.libraries.length, 1);
        compare(findCall(api, "GET", "/api/libraries").method, "GET");

        // Validation failure keeps the create dialog open with an error.
        tab.openCreate();
        tab.createName = "New Movies";
        tab.createPath = "/srv/media/movies";
        tab.createType = "movie";
        validateResponse = { valid: false, error: "Path does not exist", resolvedPath: null, exists: false, readable: false };
        tab.validatePath();
        tryVerify(() => tab.pathResult !== null);
        compare(tab.pathResult.valid, false);
        compare(tab.pathResult.error, "Path does not exist");
        const validateCall = findCall(api, "POST", "/api/libraries/validate-path");
        compare(validateCall.body.path, "/srv/media/movies");
        tab.submitCreate();
        verify(tab.createError.indexOf("valid library path") >= 0);
        compare(countCalls(api, "POST", "/api/libraries"), 0);
        verify(tab.createDialog.opened);

        // Successful create.
        validateResponse = { valid: true, error: null, resolvedPath: "/srv/media/movies", exists: true, readable: true };
        tab.validatePath();
        tryVerify(() => tab.pathResult.valid);
        compare(tab.pathResult.resolvedPath, "/srv/media/movies");
        tab.createSlug = "movies";
        tab.createDialog.confirmButton.activate();
        tryCompare(tab, "noticeText", "Library created.");
        const createCall = findCall(api, "POST", "/api/libraries");
        verify(createCall !== null);
        compare(createCall.body.name, "New Movies");
        compare(createCall.body.path, "/srv/media/movies");
        compare(createCall.body.type, "movie");
        compare(createCall.body.slug, "movies");
        compare(tab.createDialog.opened, false);
        tryVerify(() => tab.libraries.length === 2);

        // Edit.
        tab.openEdit(tab.libraries[0]);
        compare(tab.editName, "Music");
        tab.editName = "Music Library";
        tab.editSortOrder = "7";
        tab.editDialog.confirmButton.activate();
        tryCompare(tab, "noticeText", "Library updated.");
        const editCall = findCall(api, "PATCH", "/api/libraries/lib1");
        verify(editCall !== null);
        compare(editCall.body.name, "Music Library");
        compare(editCall.body.sortOrder, 7);
        tryVerify(() => tab.libraries[0].name === "Music Library");

        // Scan with rescan option.
        tab.openScan(tab.libraries[0]);
        tab.scanRescan = true;
        tab.scanDialog.confirmButton.activate();
        tryCompare(tab, "noticeText", "Scan started for Music Library (rescan)");
        const scanCall = findCall(api, "POST", "/api/libraries/lib1/scan");
        verify(scanCall !== null);
        compare(scanCall.body.rescan, true);

        // Scan all.
        tab.scanAll();
        tryVerify(() => findCall(api, "POST", "/api/libraries/scan-all") !== null);
        tryVerify(() => tab.noticeText.indexOf("dispatched for 2 libraries") >= 0);
        verify(tab.noticeText.indexOf("1 skipped") >= 0);

        // Open detail navigates through the router.
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
        tab.router = router;
        tab.openDetail("lib1");
        compare(router.lastPath, "/admin/library/lib1");

        // Delete with confirmation and error reopen visibility.
        deleteStatus = 500;
        tab.openDelete(tab.libraries[0]);
        tab.deleteDialog.confirmButton.activate();
        tryCompare(tab, "deleteError", "Cannot delete");
        tryVerify(() => tab.deleteDialog.opened);
        deleteStatus = 200;
        tab.deleteDialog.confirmButton.activate();
        tryCompare(tab, "noticeText", "Library deleted.");
        verify(findCall(api, "DELETE", "/api/libraries/lib1") !== null);
    }

    function test_libraries_load_error_and_retry() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createFakeAuth(true);
        let failing = true;
        api.handler = function(method, path) {
            if (method === "GET" && path === "/api/libraries") {
                if (failing) return fail(500, "Server is down");
                return ok({ data: [] });
            }
            return fail(404, "Unhandled");
        };
        const page = createPage(api, auth);
        const tab = page.contentLoader.item;
        tryCompare(tab, "loading", false);
        compare(tab.errorText, "Server is down");
        failing = false;
        tab.reload();
        tryCompare(tab, "loading", false);
        compare(tab.errorText, "");
        compare(tab.libraries.length, 0);
    }

    function test_genres_tab_crud_and_membership() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createFakeAuth(true);
        let genres = [{ publicId: "genre-1", name: "Rock", slug: "rock", parentId: null, mbid: "mbid-rock" }];
        let createFail = false;
        api.handler = function(method, path, body) {
            if (method === "GET" && path === "/api/genres/") return ok({ data: genres });
            if (method === "POST" && path === "/api/genres/") {
                if (createFail) return fail(422, "Slug already exists");
                genres = genres.concat([{ publicId: "genre-2", name: body.name, slug: body.slug,
                    parentId: body.parentId, mbid: body.mbid }]);
                return ok({ data: genres[genres.length - 1] });
            }
            if (method === "PATCH" && path === "/api/genres/rock") {
                genres = [Object.assign({}, genres[0], body)];
                return ok({ data: genres[0] });
            }
            if (method === "POST" && path === "/api/genres/rock/songs") return ok({ data: null });
            if (method === "DELETE" && path === "/api/genres/rock/songs/song-1") return ok({ data: null });
            if (method === "POST" && path === "/api/genres/rock/albums") return ok({ data: null });
            if (method === "DELETE" && path === "/api/genres/rock/albums/album-1") return ok({ data: null });
            if (method === "DELETE" && path === "/api/genres/rock") { genres = []; return ok({ data: null }); }
            return fail(404, "Unhandled " + method + " " + path);
        };
        const page = createPage(api, auth);
        page.selectTab("genres");
        const tab = page.contentLoader.item;
        verify(tab !== null);
        tryCompare(tab, "loading", false);
        compare(tab.genres.length, 1);
        const listCall = findCall(api, "GET", "/api/genres/");
        verify(listCall !== null);
        compare(listCall.query.flat, true);

        tab.openCreate();
        tab.editName = "Jazz";
        tab.editSlug = "jazz";
        compare(tab.editSlug, "jazz");
        createFail = true;
        tab.genreDialog.confirmButton.activate();
        tryCompare(tab, "dialogError", "Slug already exists");
        tryVerify(() => tab.genreDialog.opened);
        createFail = false;
        tab.genreDialog.confirmButton.activate();
        tryCompare(tab, "noticeText", "Genre created.");
        const createCall = findCall(api, "POST", "/api/genres/");
        verify(createCall !== null);
        compare(createCall.body.name, "Jazz");
        compare(createCall.body.slug, "jazz");
        compare(createCall.body.parentId, null);
        compare(createCall.body.mbid, null);
        verify(tab.genreDialog.opened === false);

        tryVerify(() => tab.genres.length === 2);
        const rock = tab.genres[0];
        tab.openEdit(rock);
        tab.editName = "Rock Music";
        tab.editSlug = "rock-music";
        tab.genreDialog.confirmButton.activate();
        tryCompare(tab, "noticeText", "Genre updated.");
        const editCall = findCall(api, "PATCH", "/api/genres/rock");
        verify(editCall !== null);
        compare(editCall.body.name, "Rock Music");
        compare(editCall.body.slug, "rock-music");

        tab.openManage(rock);
        tab.manageSongId = "song-1";
        tab.addSong();
        tryCompare(tab, "noticeText", "Genre membership updated.");
        compare(findCall(api, "POST", "/api/genres/rock/songs").body.songId, "song-1");
        tab.removeSong();
        tryCompare(tab, "noticeText", "Genre membership removed.");
        verify(findCall(api, "DELETE", "/api/genres/rock/songs/song-1") !== null);
        tab.manageAlbumId = "album-1";
        tab.addAlbum();
        tryCompare(tab, "noticeText", "Genre membership updated.");
        compare(findCall(api, "POST", "/api/genres/rock/albums").body.albumId, "album-1");
        tab.removeAlbum();
        tryCompare(tab, "noticeText", "Genre membership removed.");
        verify(findCall(api, "DELETE", "/api/genres/rock/albums/album-1") !== null);
        tab.manageDialog.confirmButton.activate();

        tab.openDelete(rock);
        tab.deleteDialog.confirmButton.activate();
        tryCompare(tab, "noticeText", "Genre deleted.");
        verify(findCall(api, "DELETE", "/api/genres/rock") !== null);
    }

    function test_duplicates_tab_library_selector_groups_and_merge() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createFakeAuth(true);
        let mergeFails = false;
        const groups = [{
            albumIds: ["album-1", "album-2"],
            confidence: 0.96,
            albumCount: 2,
            albums: [
                { publicId: "album-1", title: "Gold", year: 1992, label: "Polydor", barcode: "123",
                  artists: [{ name: "ABBA" }], lockedFields: [], createdAt: "2026-01-01T00:00:00Z", coverImage: null },
                { publicId: "album-2", title: "Gold (Deluxe)", year: 2001, label: "Polydor", barcode: "456",
                  artists: [{ name: "ABBA" }], lockedFields: [], createdAt: "2026-01-02T00:00:00Z", coverImage: null }
            ]
        }];
        api.handler = function(method, path, body, query) {
            if (method === "GET" && path === "/api/libraries") {
                return ok({ data: [
                    { publicId: "lib1", name: "Music", slug: "music", type: "music", sortOrder: 1 },
                    { publicId: "lib2", name: "Movies", slug: "movies", type: "movie", sortOrder: 2 }
                ] });
            }
            if (method === "GET" && path === "/api/admin/albums/duplicates") {
                if (query.libraryId === "lib1") return ok({ data: groups });
                return ok({ data: [] });
            }
            if (method === "POST" && path === "/api/albums/merge") {
                if (mergeFails) return fail(409, "The albums changed meanwhile");
                return ok({ data: { publicId: body.targetPublicId } });
            }
            return fail(404, "Unhandled " + method + " " + path);
        };
        const page = createPage(api, auth);
        page.selectTab("duplicates");
        wait(0);
        const tab = page.contentLoader.item;
        verify(tab !== null);
        tryCompare(tab, "selectedLibraryId", "lib1");
        tryCompare(tab, "loading", false);
        compare(tab.groups.length, 1);
        compare(tab.totalAlbumsAffected, 2);
        const dupCall = findCall(api, "GET", "/api/admin/albums/duplicates");
        compare(dupCall.query.libraryId, "lib1");

        findChild(tab, "duplicateGroupMerge").activate();
        wait(0);
        tab.mergeDialog.targetId = "album-2";
        mergeFails = true;
        tab.mergeDialog.confirmButton.activate();
        tryCompare(tab.mergeDialog, "errorText", "The albums changed meanwhile");
        tryCompare(tab.mergeDialog, "opened", true);
        mergeFails = false;
        tab.mergeDialog.confirmButton.activate();
        tryVerify(() => tab.noticeText.length > 0);
        const mergeCall = findCall(api, "POST", "/api/albums/merge");
        compare(mergeCall.body.targetPublicId, "album-2");
        compare(mergeCall.body.sourcePublicId, "album-1");
        compare(tab.noticeText, "The duplicate albums have been merged.");
        verify(tab.mergeDialog.opened === false);

        tab.selectLibrary("lib2");
        tryVerify(() => findCall(api, "GET", "/api/admin/albums/duplicates").query.libraryId === "lib2");
        tryCompare(tab, "loading", false);
        compare(tab.selectedLibraryId, "lib2");
        compare(tab.groups.length, 0);
    }

    function test_lyrics_tab_super_admin_bulk_fetch_and_read_only_admin() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const superAuth = createFakeAuth(true);
        let bulkCalls = 0;
        api.handler = function(method, path, body) {
            if (method === "GET" && path === "/api/admin/lyrics/coverage") {
                return ok({ data: { totalTracks: 10, tracksWithLyrics: 8, tracksWithoutLyrics: 2,
                    coveragePercentage: 80, bySource: { lrclib: 8 } } });
            }
            if (method === "GET" && path === "/api/admin/lyrics/sync-status") {
                return ok({ data: { lastSyncAt: "2026-12-18T10:00:00Z", recentJobs: 4, completedJobs: 3,
                    failedJobs: 1, latestRun: { jobId: "job-1", finishedAt: "2026-12-18T10:00:00Z",
                        queued: 5, found: 3, noMatch: 1, skippedNoArtist: 1, skippedNoLength: 0,
                        rejected: 0, unavailable: 0 } } });
            }
            if (method === "POST" && path === "/api/admin/lyrics/bulk-fetch") {
                bulkCalls += 1;
                return ok({ data: { jobsEnqueued: 3, skippedNoArtist: 1, skippedNoLength: 2 } });
            }
            return fail(404, "Unhandled");
        };
        const page = createPage(api, superAuth);
        page.selectTab("lyrics");
        const tab = page.contentLoader.item;
        verify(tab !== null);
        tryCompare(tab, "coverageLoading", false);
        tryCompare(tab, "syncLoading", false);
        compare(tab.coverage.coveragePercentage, 80);
        compare(tab.syncStatus.recentJobs, 4);
        compare(tab.coverage.sources.length, 1);
        verify(tab.fetchButton.visible);
        tab.triggerBulkFetch();
        tryVerify(() => tab.bulkNotice.length > 0);
        compare(bulkCalls, 1);
        const bulkCall = findCall(api, "POST", "/api/admin/lyrics/bulk-fetch");
        verify(bulkCall !== null);
        compare(Object.keys(bulkCall.body).length, 0);
        verify(tab.bulkNotice.indexOf("Enqueued 3 fetch jobs") >= 0);
        verify(tab.bulkNotice.indexOf("without an artist") >= 0);

        const adminAuth = createFakeAuth(false);
        const adminPage = createPage(api, adminAuth);
        adminPage.selectTab("lyrics");
        const adminTab = adminPage.contentLoader.item;
        tryCompare(adminTab, "coverageLoading", false);
        compare(adminTab.fetchButton.visible, false);
        adminTab.triggerBulkFetch();
        compare(adminTab.bulkBusy, false);
        compare(bulkCalls, 1);
    }

    function test_lyrics_tab_errors_and_retry() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createFakeAuth(true);
        let failCalls = true;
        api.handler = function(method, path) {
            if (method === "GET" && path === "/api/admin/lyrics/coverage") {
                if (failCalls) return fail(503, "Coverage unavailable");
                return ok({ data: { totalTracks: 1, tracksWithLyrics: 1, tracksWithoutLyrics: 0,
                    coveragePercentage: 100, bySource: {} } });
            }
            if (method === "GET" && path === "/api/admin/lyrics/sync-status") {
                if (failCalls) return fail(503, "Sync unavailable");
                return ok({ data: { lastSyncAt: null, recentJobs: 0, completedJobs: 0, failedJobs: 0, latestRun: null } });
            }
            return fail(404, "Unhandled");
        };
        const page = createPage(api, auth);
        page.selectTab("lyrics");
        const tab = page.contentLoader.item;
        tryCompare(tab, "coverageLoading", false);
        tryCompare(tab, "syncLoading", false);
        compare(tab.coverageError, "Coverage unavailable");
        compare(tab.syncError, "Sync unavailable");
        verify(tab.coverageErrorState.visible);
        verify(tab.syncErrorState.visible);
        failCalls = false;
        tab.loadCoverage();
        tab.loadSyncStatus();
        tryCompare(tab, "coverageLoading", false);
        tryCompare(tab, "syncLoading", false);
        compare(tab.coverageError, "");
        compare(tab.syncError, "");
        compare(tab.coverage.coveragePercentage, 100);
    }
}
