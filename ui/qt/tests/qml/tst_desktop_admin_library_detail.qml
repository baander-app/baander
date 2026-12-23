import QtQuick
import QtTest
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopAdminLibraryDetail"
    when: windowShown
    width: 1200
    height: 900

    Component {
        id: fakeAuthComponent
        QtObject {
            property bool isAdmin: true
            property bool isSuperAdmin: true
            property var roles: ["ROLE_ADMIN", "ROLE_SUPER_ADMIN"]
            function hasRole(role) { return roles.indexOf(role) >= 0 }
        }
    }

    Component {
        id: fakeRouterComponent
        QtObject {
            property string route: "/admin/library/lib-tv"
            property var query: ({})
            property string lastPath: ""
            function navigate(path) { lastPath = String(path); route = String(path); }
            function replace(path) { route = String(path); }
        }
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var handler: null
            property var calls: []

            function perform(method, path, body, query, callback) {
                const next = calls.slice();
                next.push({ method: method, path: path, body: body || {}, query: query || {} });
                calls = next;
                let response = handler ? handler(method, path, body || {}, query || {}) : null;
                if (!response) response = { ok: false, status: 404, data: null, error: "Unhandled",
                    errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: false };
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

    Component {
        id: pageComponent
        AdminLibraryDetailPage {}
    }

    Component { id: clientComponent; ScriptedClient {} }

    function ok(data) {
        return { ok: true, status: 200, data: data, error: "", errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: false };
    }

    function fail(status, message, reason) {
        return { ok: false, status: status, data: null, error: message || "Request failed",
            errorCode: "", errorReason: reason || "", retryAfterSeconds: 0, networkError: false };
    }

    function lastCall(api, method, path) {
        for (let i = api.calls.length - 1; i >= 0; --i) {
            if (api.calls[i].method === method && api.calls[i].path === path) return api.calls[i];
        }
        return null;
    }

    function placement(noIntro, startSeconds, endSeconds, source) {
        return {
            placementId: "placement-1", episodeId: "episode-1", episodeNumber: 1, episodeTitle: "Pilot",
            videoFileId: "file-1", filePath: "/srv/tv/show/s01e01.mkv",
            startSeconds: startSeconds, endSeconds: endSeconds, source: source, noIntro: noIntro
        };
    }

    function detailHandler(state) {
        return function(method, path, body, query) {
            if (method === "GET" && path === "/api/libraries/lib-tv") return ok({ data: state.library });
            if (method === "GET" && path === "/api/libraries/lib-tv/stats") {
                if (state.statsFail) return fail(500, "Stats unavailable");
                return ok({ data: { songs: 10, albums: 2, artists: 1, genres: 1,
                    totalSize: 1073741824, totalDuration: 5400 } });
            }
            if (method === "GET" && path === "/api/admin/video-matches/libraries/lib-tv/provider-order") {
                return ok({ data: { providers: state.providers } });
            }
            if (method === "PUT" && path === "/api/admin/video-matches/libraries/lib-tv/provider-order") {
                state.providers = body.providers.slice();
                return ok({ data: { providers: state.providers } });
            }
            if (method === "GET" && path === "/api/admin/metadata/providers") {
                return ok({ data: [
                    { id: "tvdb", name: "TheTVDB", enabled: true, configured: true, attributionText: "", attributionUrl: "" },
                    { id: "tmdb", name: "TMDB", enabled: false, configured: false, attributionText: "", attributionUrl: "" }
                ] });
            }
            if (method === "GET" && path === "/api/admin/video-matches/libraries/lib-tv/rematch-preview") {
                if (state.previewFail) return fail(503, "Provider unavailable");
                return ok({ data: { libraryId: "lib-tv", totalTitles: 12, handMatchedTitles: 2, handAssignedFiles: 3 } });
            }
            if (method === "POST" && path === "/api/admin/video-matches/libraries/lib-tv/rematch") {
                if (state.rematchFail) return fail(500, "Rematch refused");
                return ok({ data: { libraryId: "lib-tv", totalTitles: 12, handMatchedTitles: 2,
                    handAssignedFiles: 3, confirmed: body.confirmed, force: body.force, queued: 9, skipped: 3 } });
            }
            if (method === "GET" && path === "/api/admin/library/lib-tv/intro-analysis") {
                return ok({ data: { enabled: state.introEnabled,
                    seasons: [{ seasonId: "season-1", seasonNumber: 1, seriesTitle: "The Show" }] } });
            }
            if (method === "PUT" && path === "/api/admin/library/lib-tv/intro-analysis") {
                if (state.introSaveFail) return fail(500, "Could not save");
                state.introEnabled = body.enabled;
                return ok({ data: { enabled: state.introEnabled,
                    seasons: [{ seasonId: "season-1", seasonNumber: 1, seriesTitle: "The Show" }] } });
            }
            if (method === "GET" && path === "/api/admin/library/lib-tv/season/season-1/intro") {
                return ok({ data: { episodes: state.episodes } });
            }
            if (method === "POST" && path === "/api/admin/library/lib-tv/season/season-1/intro/analyze") {
                return ok({ data: { queued: true } });
            }
            if (method === "PUT" && path === "/api/admin/library/lib-tv/season/season-1/intro/episode-1/placements/placement-1") {
                if (state.correctionFail) return fail(409, "Edition changed");
                state.episodes = [placement(body.noIntro === true, body.startSeconds !== undefined ? body.startSeconds : null,
                    body.endSeconds !== undefined ? body.endSeconds : null, body.noIntro ? null : "manual")];
                return ok({ data: state.episodes[0] });
            }
            if (method === "POST" && path === "/api/libraries/lib-tv/scan") return ok({ data: state.library });
            if (method === "DELETE" && path === "/api/libraries/lib-tv") return ok({ data: null });
            return fail(404, "Unhandled " + method + " " + path);
        };
    }

    function baseState() {
        return {
            library: { publicId: "lib-tv", name: "TV Shows", slug: "tv", path: "/srv/tv", type: "tv_show",
                sortOrder: 1, lastScan: null, scanStatus: "completed",
                createdAt: "2026-12-01T10:00:00Z", updatedAt: "2026-12-02T10:00:00Z" },
            providers: ["tvdb", "tmdb", "local"],
            introEnabled: true,
            episodes: [placement(false, 10, 40, "chapter")],
            statsFail: false,
            previewFail: false,
            rematchFail: false,
            introSaveFail: false,
            correctionFail: false
        };
    }

    function createDetailPage(api, auth, router) {
        const client = createTemporaryObject(clientComponent, testCase, { server: api });
        tryCompare(client, "current", true);
        const properties = { client: client, auth: auth, params: { id: "lib-tv" } };
        if (router !== undefined) properties.router = router;
        return createTemporaryObject(pageComponent, testCase.Window.window.contentItem, properties);
    }

    function test_detail_stats_panels_video_order_and_rematch() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const state = baseState();
        api.handler = detailHandler(state);
        const page = createDetailPage(api, auth);
        tryCompare(page, "loading", false);
        verify(page.library !== null);
        compare(page.library.name, "TV Shows");
        tryCompare(page, "statsLoading", false);
        verify(page.stats !== null);
        compare(page.stats.songs, 10);
        compare(page.stats.facts.map(fact => fact.value), ["10", "2", "1", "1", "1.0 GB", "1h 30m"]);
        compare(page.library.typeLabel, "tv show");

        const video = page.videoSettingsPanel;
        verify(video.visible);
        tryVerify(() => video.order.length === 3);
        tryVerify(() => video.providers.length === 2);
        compare(video.providerStatus("tvdb"), "Available");
        compare(video.providerStatus("tmdb"), "Disabled on this server");
        compare(video.providerStatus("local"), "Available");
        compare(video.providerLabel("tvdb"), "TheTVDB");
        verify(!video.changed);
        verify(video.reviewRematchButton.enabled);

        video.move(0, 1);
        compare(video.order[0], "tmdb");
        compare(video.order[1], "tvdb");
        verify(video.changed);
        verify(video.saveOrderButton.enabled);
        video.saveOrder();
        tryCompare(video, "notice", "Provider order saved.");
        const orderCall = lastCall(api, "PUT", "/api/admin/video-matches/libraries/lib-tv/provider-order");
        compare(orderCall.body.providers.length, 3);
        compare(orderCall.body.providers[0], "tmdb");
        verify(!video.changed);
        compare(video.order, ["tmdb", "tvdb", "local"]);
        verify(video.reviewRematchButton.enabled);

        video.openPreview();
        verify(video.rematchDialog.opened);
        verify(!video.rematchDialog.confirmButton.enabled);
        tryVerify(() => video.previewData !== null);
        tryCompare(video.rematchDialog.confirmButton, "enabled", true);
        compare(video.previewData.totalTitles, 12);
        compare(video.previewData.handMatchedTitles, 2);
        video.force = true;
        video.rematchDialog.confirmButton.activate();
        tryVerify(() => video.notice.indexOf("Re-match queued for 9 titles") >= 0);
        const rematchCall = lastCall(api, "POST", "/api/admin/video-matches/libraries/lib-tv/rematch");
        compare(rematchCall.body.confirmed, true);
        compare(rematchCall.body.force, true);
        verify(video.rematchDialog.opened === false);
        verify(video.notice.indexOf("3 titles kept") >= 0);

        // Rematch refusal stays visible in the reopened dialog.
        state.rematchFail = true;
        video.openPreview();
        tryCompare(video.rematchDialog.confirmButton, "enabled", true);
        video.rematchDialog.confirmButton.activate();
        tryCompare(video, "rematchError", "Rematch refused");
        tryVerify(() => video.rematchDialog.opened);
    }

    function test_intro_analysis_enable_analyze_and_correction() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const state = baseState();
        api.handler = detailHandler(state);
        const page = createDetailPage(api, auth);
        tryCompare(page, "loading", false);
        const intro = page.introAnalysisPanel;
        verify(intro.visible);
        tryCompare(intro, "selectedSeasonId", "season-1");
        verify(intro.settings.enabled);
        tryVerify(() => intro.episodes.length === 1);
        compare(intro.episodes[0].statusText, "10–40 seconds · Chapter");
        compare(intro.seasonOptions(), [{ label: "The Show · Season 1", value: "season-1" }]);

        verify(intro.analyzeButton.enabled);
        intro.analyzeSeason();
        tryCompare(intro, "analyzeNotice", "Season analysis queued.");
        verify(lastCall(api, "POST", "/api/admin/library/lib-tv/season/season-1/intro/analyze") !== null);

        // Mark this edition as having no intro.
        intro.openCorrection(intro.episodes[0]);
        verify(intro.correctionDialog.opened);
        intro.editNoIntro = true;
        intro.correctionDialog.confirmButton.activate();
        tryCompare(intro, "noticeText", "Intro updated.");
        const noIntroCall = lastCall(api, "PUT",
            "/api/admin/library/lib-tv/season/season-1/intro/episode-1/placements/placement-1");
        compare(noIntroCall.body.noIntro, true);
        verify(intro.correctionDialog.opened === false);
        tryVerify(() => intro.episodes.length === 1 && intro.episodes[0].statusText === "No intro — manual decision");

        // Invalid start/end is refused before the API call.
        const puts = api.calls.filter(call => call.method === "PUT").length;
        intro.openCorrection(intro.episodes[0]);
        intro.editNoIntro = false;
        intro.editStart = "15";
        intro.editEnd = "";
        verify(!intro.correctionValid());
        verify(!intro.correctionDialog.confirmButton.enabled);
        intro.submitCorrection();
        tryVerify(() => intro.correctError.indexOf("Enter an end after the start") >= 0);
        verify(intro.correctionDialog.opened);
        compare(api.calls.filter(call => call.method === "PUT").length, puts);
        // The refused dialog opens again a turn later.
        wait(0);

        intro.editEnd = "50";
        verify(intro.correctionValid());
        intro.noticeText = "";
        intro.correctionDialog.confirmButton.activate();
        tryCompare(intro, "noticeText", "Intro updated.");
        const correctionCall = lastCall(api, "PUT",
            "/api/admin/library/lib-tv/season/season-1/intro/episode-1/placements/placement-1");
        compare(correctionCall.body.noIntro, false);
        compare(correctionCall.body.startSeconds, 15);
        compare(correctionCall.body.endSeconds, 50);
        verify(intro.correctionDialog.opened === false);

        // Server refusal reloads saved intros and stays visible.
        state.correctionFail = true;
        tryVerify(() => intro.episodes[0].startSeconds === 15);
        intro.openCorrection(intro.episodes[0]);
        intro.editStart = "2";
        intro.editEnd = "8";
        intro.correctionDialog.confirmButton.activate();
        tryCompare(intro, "correctError", "Edition changed");
        tryVerify(() => intro.correctionDialog.opened);
        compare(intro.editStart, "15");
        compare(intro.editEnd, "50");

        // Disable analysis.
        intro.setEnabled(false);
        tryCompare(intro, "saving", false);
        const disableCall = lastCall(api, "PUT", "/api/admin/library/lib-tv/intro-analysis");
        compare(disableCall.body.enabled, false);
        verify(!intro.settings.enabled);
        verify(!intro.analyzeButton.enabled);

        state.introSaveFail = true;
        intro.setEnabled(true);
        tryCompare(intro, "saveError", "Could not save");
        verify(!intro.settings.enabled);
    }

    function test_detail_scan_delete_navigation_and_error_states() {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const auth = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        const router = createTemporaryObject(fakeRouterComponent, testCase.Window.window.contentItem);
        const state = baseState();
        api.handler = detailHandler(state);
        const page = createDetailPage(api, auth, router);
        tryCompare(page, "loading", false);
        verify(page.library !== null);

        page.openScan();
        verify(page.scanDialog.opened);
        page.scanRescan = true;
        page.scanDialog.confirmButton.activate();
        tryCompare(page, "noticeText", "Scan started (rescan)");
        const scanCall = lastCall(api, "POST", "/api/libraries/lib-tv/scan");
        verify(scanCall !== null);
        compare(scanCall.body.rescan, true);

        page.openDelete();
        verify(page.deleteDialog.opened);
        page.deleteDialog.confirmButton.activate();
        tryCompare(router, "lastPath", "/admin/library");
        verify(lastCall(api, "DELETE", "/api/libraries/lib-tv") !== null);

        // Not found state offers a way back to libraries.
        const missingApi = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        missingApi.handler = function(method, path) {
            if (method === "GET" && path === "/api/libraries/lib-tv") return fail(404, "Library not found");
            if (method === "GET" && path === "/api/libraries/lib-tv/stats") return fail(404, "Not found");
            return fail(404, "Unhandled");
        };
        const missingPage = createDetailPage(missingApi, auth, router);
        tryCompare(missingPage, "loading", false);
        compare(missingPage.library, null);
        compare(missingPage.errorText, "Library not found");
        missingPage.backToLibraries();
        compare(router.lastPath, "/admin/library");

        // Non-admin gate makes no requests.
        const nonAdmin = createTemporaryObject(fakeAuthComponent, testCase.Window.window.contentItem);
        nonAdmin.isAdmin = false;
        nonAdmin.isSuperAdmin = false;
        nonAdmin.roles = [];
        const deniedApi = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        const deniedPage = createDetailPage(deniedApi, nonAdmin);
        compare(deniedPage.routeName, "admin.libraryDetail");
        wait(100);
        compare(deniedApi.calls.filter(call => call.path.indexOf("/api/libraries") === 0).length, 0);

        // Video and intro panels hide for music libraries.
        const musicState = baseState();
        musicState.library.type = "music";
        const musicApi = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem);
        musicApi.handler = detailHandler(musicState);
        const musicPage = createDetailPage(musicApi, auth);
        tryCompare(musicPage, "loading", false);
        verify(!musicPage.videoSettingsPanel.visible);
        verify(!musicPage.introAnalysisPanel.visible);
    }
}
