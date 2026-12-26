import QtQuick
import QtTest
import Baander.Desktop.Components
import Baander.Desktop.Screens
import Baander.Test

TestCase {
    id: testCase
    name: "DesktopExtrasDownloads"
    when: windowShown
    width: 1280
    height: 900

    readonly property string deviceUuid: "11111111-1111-4111-8111-111111111111"

    function ok(data, status) {
        return {
            ok: true, status: status || 200, data: { data: data }, error: "", errorCode: "",
            errorReason: "", retryAfterSeconds: 0, networkError: 0
        };
    }

    function refused(status, reason, message) {
        return {
            ok: false, status: status, data: null, error: message || "The request failed.", errorCode: "ERR",
            errorReason: reason || "", retryAfterSeconds: 0, networkError: 0
        };
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var routes: ({})
            property var requests: []

            function respond(method, path, body, callback) {
                requests = requests.concat([{ method: method, path: path, body: body || {} }]);
                const route = routes[method + " " + path];
                const answer = typeof route === "function" ? route(body || {}) : route;
                callback(answer || refused(404, "", "Unexpected " + method + " " + path));
            }

            function get(path, callback) { respond("GET", path, null, callback); }
            function getWithQuery(path, query, callback) {
                respond("GET", path, query, answer => callback(path === "/api/downloads" && answer.ok ? listOf(answer.data.data, query) : answer));
            }
            /** The part of all downloads that the server answers with. */
            function listOf(downloads, query) {
                const undelivered = downloads.filter(row => row.state === "failed" || (row.state === "cancelled" && row.reason !== "member")
                                                         || (row.state === "released" && !row.fetchedAt));
                const listed = query.list === "undelivered" ? undelivered
                    : downloads.filter(row => ["queued", "preparing", "paused", "ready", "fetched"].includes(row.state));
                const from = query.cursor ? listed.findIndex(row => row.id === query.cursor) + 1 : 0;
                const page = query.limit ? listed.slice(from, from + query.limit) : listed;
                const follows = from + page.length < listed.length;
                const answer = testCase.ok(page);
                answer.data.meta = { nextCursor: follows ? page[page.length - 1].id : null, undelivered: undelivered.length };
                return answer;
            }
            function post(path, body, callback) { respond("POST", path, body, callback); }
            function patch(path, body, callback) { respond("PATCH", path, body, callback); }
            function remove(path, body, callback) { respond("DELETE", path, body, callback); }

            function count(method, path) { return sent(method, path).length; }
            function sent(method, path) {
                return requests.filter(entry => entry.method === method && entry.path === path);
            }
        }
    }

    /** `desktopDownloads` without a disk: it keeps entries and titles, and records what the page asks. */
    Component {
        id: fakeDownloadsComponent
        QtObject {
            property bool online: true
            property var account: ({ serverOrigin: "https://media.baander.app", userId: "alice" })
            property var accounts: [account]
            property var downloads: []
            property string folder: "/home/member/Downloads/Bånder"
            property double totalBytes: 1610612736
            property double freeBytes: 10737418240
            property string deviceId: testCase.deviceUuid
            property string deviceName: "Bånder on desk"
            property var titles: ({})
            property var calls: []
            /** The function that answers false. */
            property string refuses: ""

            signal transferProgress(string downloadId, double receivedBytes, double sizeBytes)
            signal fetchConfirmed(string downloadId)

            function log(name, argument) { calls = calls.concat([{ name: name, argument: argument }]); return name !== refuses; }
            function called(name) { return calls.filter(call => call.name === name).map(call => call.argument); }
            function deviceCapabilities() { return { containers: ["mp4"], videoCodecs: ["h264"], screenClass: "desktop" }; }
            function download(id) { return downloads.find(entry => entry.downloadId === id) || {}; }
            function titleOf(id) { return titles[id] || {}; }
            function rememberTitle(id, title) { titles[id] = title; }
            function startTransfer(row, title) { return log("startTransfer", row.id); }
            function pause(id) { log("pause", id); }
            function resume(id) { return log("resume", id); }
            function reveal(id) { return log("reveal", id); }
            function setFolder(url) { return log("setFolder", String(url)); }
            function selectAccount(origin, user) {
                account = accounts.find(entry => entry.serverOrigin === origin && entry.userId === user);
                log("selectAccount", user);
            }
            function refresh() { log("refresh", ""); }
            function remove(id) {
                downloads = downloads.filter(entry => entry.downloadId !== id);
                return log("remove", id);
            }
        }
    }

    Component { id: clientComponent; ScriptedClient { families: ["downloads"] } }

    Component {
        id: fakeControllerComponent
        QtObject {
            property var played: []
            function playDownload(entry) { played = played.concat([entry]); }
        }
    }

    Component {
        id: toastHostComponent
        QtObject {
            property var shown: []
            function notify(text, kind) { shown = shown.concat([{ text: String(text), kind: String(kind) }]); }
        }
    }

    Component { id: pageComponent; DownloadsPage {} }
    Component { id: actionsComponent; DownloadActions {} }

    ScreenReader { id: reader }

    property var toasts: null
    /** The server of the page or menu that a test opened last, and the client that asks it. */
    property var api: null
    property var client: null

    function init() {
        toasts = createTemporaryObject(toastHostComponent, testCase);
        DesktopToasts.host = toasts;
    }

    function cleanup() { DesktopToasts.host = null; }

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function serverRow(id, state, extra) {
        return Object.assign({
            id: id, video: "video-" + id, device: "dev-1", state: state,
            stage: state === "preparing" ? "video" : null, reason: null, progressPercent: 0, queuePosition: null,
            selection: {
                original: false, resolution: "1080p", videoCodec: "h264", rateMode: "quality", rateValue: 3,
                audioStreams: [1], subtitles: [], burnInSubtitle: null, keepHdr: false
            },
            title: { name: "Night Signal", kind: "movie", id: "movie-1", year: 2020, series: null, seasonNumber: null, episodeNumber: null },
            fileName: "Night Signal (2020).mp4", estimate: null, fileBytes: null, sha256: null, transferUrl: null,
            createdAt: "2026-01-01T00:00:00Z", queuedAt: null, readyAt: null, fetchedAt: null, purgeAfter: null
        }, extra || {});
    }

    function readyRow(id, extra) {
        return serverRow(id, "ready", Object.assign({
            fileBytes: 1073741824, sha256: "ab", transferUrl: "/api/downloads/" + id + "/file?token=t"
        }, extra || {}));
    }

    function localEntry(id, status, extra) {
        return Object.assign({
            downloadId: id, videoPublicId: "video-" + id, titleKind: "movie", titleId: "movie-1", title: "Night Signal",
            path: "/home/member/Downloads/Bånder/Night Signal.mp4", fileName: "Night Signal.mp4",
            folder: "/home/member/Downloads/Bånder", original: false, status: status, pauseReason: "", failure: "",
            sizeBytes: 1073741824, receivedBytes: 536870912, positionSeconds: 0, createdAt: "2026-01-02T00:00:00Z",
            updatedAt: "2026-01-02T00:00:00Z"
        }, extra || {});
    }

    readonly property var thisDevice: ({ publicId: "dev-1", deviceId: testCase.deviceUuid, name: "Bånder on desk" })
    readonly property var tablet: ({ publicId: "dev-2", deviceId: "22222222-2222-4222-8222-222222222222", name: "Tablet" })

    function rateModes() {
        return ["quality", "bitrate", "size"].map(mode => ({ mode: mode, available: true, reason: null }));
    }

    function choices(changes) {
        return Object.assign({
            video: "video-1",
            original: { available: true, reason: null },
            resolutions: [
                { id: "source", width: 1920, height: 1080, available: true, reason: null },
                { id: "480p", width: 854, height: 480, available: true, reason: null },
                { id: "720p", width: 1280, height: 720, available: true, reason: null },
                { id: "1080p", width: 1920, height: 1080, available: true, reason: null },
                { id: "1440p", width: 2560, height: 1440, available: false, reason: "above_source" },
                { id: "4K", width: 3840, height: 2160, available: false, reason: "above_source" }
            ],
            codecs: [
                {
                    codec: "h264", available: true, reason: null, rateModes: rateModes(),
                    hdr: { available: false, reason: "server_cannot_encode", rateModes: [] }
                },
                {
                    codec: "hevc", available: true, reason: null, rateModes: rateModes(),
                    hdr: { available: true, reason: null, rateModes: rateModes() }
                },
                {
                    codec: "av1", available: false, reason: "device_cannot_decode", rateModes: [],
                    hdr: { available: false, reason: "device_cannot_decode", rateModes: [] }
                }
            ],
            audioTracks: [
                { streamIndex: 1, codec: "aac", channels: 2, language: "en", title: "English", default: true, action: "copy" },
                { streamIndex: 2, codec: "ac3", channels: 6, language: "de", title: "German", default: false, action: "convert" }
            ],
            subtitleTracks: [
                { key: "s3", codec: "subrip", language: "en", title: "English", default: true, forced: false, sdh: false,
                  delivery: "soft", reason: null },
                { key: "s4", codec: "hdmv_pgs_subtitle", language: "de", title: "German", default: false, forced: false, sdh: false,
                  delivery: "burn_in", reason: "image_subtitle" },
                { key: "x5", codec: "subrip", language: "da", title: null, default: false, forced: false, sdh: true,
                  delivery: "soft", reason: null }
            ]
        }, changes || {});
    }

    function preset(id, name, extra) {
        return Object.assign({
            id: id, device: "dev-1", name: name, isDefault: false,
            choices: {
                resolution: "720p", videoCodec: "hevc", rateMode: "bitrate", rateValue: 2500000, audioLanguages: ["de"],
                subtitleLanguage: null, burnInSubtitles: false, keepHdr: false
            }
        }, extra || {});
    }

    readonly property string presetsPath: "/api/devices/dev-1/download-presets"

    function estimate(state, extra) {
        return Object.assign({
            id: "est-1", state: state, estimatedBytes: null, quality: null, queuePosition: null, progressPercent: 0, reason: null
        }, extra || {});
    }

    function routes(changes) {
        return Object.assign({
            "GET /api/devices": ok([thisDevice]),
            "GET /api/downloads": ok([]),
            ["GET " + presetsPath]: ok([]),
            "POST /api/downloads/choices": ok(choices()),
            "POST /api/downloads/estimates": ok(estimate("ready", { estimatedBytes: 1073741824 }))
        }, changes || {});
    }

    function createApi(changes) {
        const api = create(fakeApiComponent);
        // An initial property would arrive as QVariant lists, which are no JavaScript arrays.
        api.routes = routes(changes);
        return api;
    }

    /** Signs in on a server with these routes, and gives the files of this computer. */
    function connect(changes, downloadsProperties) {
        const downloads = create(fakeDownloadsComponent, downloadsProperties || {});
        testCase.api = createApi(changes);
        testCase.client = create(clientComponent, { server: testCase.api, downloads: downloads });
        tryCompare(testCase.client, "current", true);
        return downloads;
    }

    function openPage(changes, downloadsProperties, pageProperties) {
        const downloads = connect(changes, downloadsProperties);
        const page = create(pageComponent, Object.assign({ client: testCase.client, downloads: downloads }, pageProperties || {}));
        tryCompare(page, "listState", "ready");
        return page;
    }

    function createActions(changes, downloadsProperties) {
        const downloads = connect(changes, downloadsProperties);
        return create(actionsComponent, {
            client: testCase.client, downloads: downloads,
            videoId: "video-1", title: "Night Signal", titleKind: "movie", titleId: "movie-1"
        });
    }

    /** Opens the dialog of one movie as its menu does. */
    function openDialog(changes, downloadsProperties) {
        const actions = createActions(changes, downloadsProperties);
        actions.trigger("download");
        tryCompare(actions.dialog, "opened", true);
        tryVerify(() => actions.dialog.choicesState !== "loading");
        tryVerify(() => part(actions.dialog, "presetStatus").text !== "Loading presets…");
        return actions;
    }

    function rowOf(page, id) {
        const row = findChild(page, "download-" + id);
        verify(row, "a row for " + id);
        return row;
    }

    function part(parent, name) {
        const item = findChild(parent.contentItem !== undefined ? parent.contentItem : parent, name);
        verify(item, name);
        return item;
    }

    function press(parent, name) {
        const button = part(parent, name);
        verify(button.enabled, name + " is enabled");
        button.clicked();
    }

    /** Waits until the server has been asked this often, and answers the last request. */
    function asked(method, path, times) {
        tryVerify(() => testCase.api.count(method, path) === times, 5000, method + " " + path + " " + times + " times");
        return testCase.api.sent(method, path)[times - 1];
    }

    function tryNames(names, expected) {
        tryVerify(() => names().join() === expected.join(), 5000, expected.join());
    }

    function refusals(dialog) {
        const lines = [];
        const visit = function(item) {
            if (item.objectName === "downloadRefusal") lines.push(item.text);
            for (const child of item.children) visit(child);
        };
        visit(dialog.contentItem);
        return lines;
    }

    // The page

    function test_each_state_of_a_download_has_its_words_and_actions_data() {
        const server = (state, extra) => serverRow("a", state, extra);
        return [
            { tag: "queued", server: server("queued", { reason: "slot", queuePosition: 2 }), state: "Queued",
              status: "Waiting for a slot · position 2", actions: ["delete"] },
            { tag: "preparing", server: server("preparing", { progressPercent: 42 }), state: "Preparing",
              status: "Encoding video · 42%", actions: ["delete"] },
            { tag: "paused on the server", server: server("paused", { reason: "live_playback" }), state: "Paused",
              status: "Paused for live playback", actions: ["delete"] },
            { tag: "given up by the server", server: server("released"), state: "Removed",
              status: "The server removed the file before it was fetched", actions: ["dismiss"] },
            { tag: "failed on the server", server: server("failed", { reason: "encode_failed" }), state: "Failed",
              status: "Encoding failed", actions: ["retry", "dismiss"] },
            { tag: "fetched before", server: readyRow("a", { state: "fetched" }), state: "Ready to save", status: "",
              actions: ["fetch", "delete"] },
            { tag: "of another device", server: readyRow("a", { device: "dev-2" }), state: "Ready for another device",
              status: "That device fetches the file itself", actions: ["delete"] },
            { tag: "transferring", server: readyRow("a"), local: localEntry("a", "transferring"), state: "Saving",
              status: "512.0 MB of 1.0 GB", actions: ["pause", "delete"] },
            { tag: "verifying", server: readyRow("a"), local: localEntry("a", "transferring", { receivedBytes: 1073741824 }),
              state: "Verifying", status: "", actions: ["delete"] },
            { tag: "paused by the member", server: readyRow("a"), local: localEntry("a", "paused", { pauseReason: "user" }),
              state: "Paused", status: "Paused at 512.0 MB of 1.0 GB", actions: ["resume", "delete"] },
            { tag: "low space", server: readyRow("a"), local: localEntry("a", "paused", { pauseReason: "low_space" }),
              state: "Paused", status: "Paused because the downloads folder is low on space at 512.0 MB of 1.0 GB",
              actions: ["resume", "delete"] },
            { tag: "transfer failed", server: readyRow("a"), local: localEntry("a", "failed", { failure: "checksum_mismatch" }),
              state: "Not saved", status: "The downloaded file does not match the server’s checksum",
              actions: ["retryTransfer", "delete"] },
            { tag: "saved", server: server("fetched"), local: localEntry("a", "ready"), state: "On this computer", status: "",
              actions: ["play", "reveal", "delete"] },
            { tag: "missing", server: readyRow("a", { state: "fetched" }), local: localEntry("a", "missing"),
              state: "File missing", status: "The file is no longer in /home/member/Downloads/Bånder",
              actions: ["fetch", "delete"] },
            { tag: "missing and gone", server: server("expired"), local: localEntry("a", "missing"), state: "File missing",
              status: "The file is no longer in /home/member/Downloads/Bånder", actions: ["delete"] }
        ];
    }

    function test_each_state_of_a_download_has_its_words_and_actions(data) {
        const page = openPage({ "GET /api/devices": ok([thisDevice, tablet]), "GET /api/downloads": ok([data.server]) },
                              { downloads: data.local ? [data.local] : [] });
        tryVerify(() => findChild(page, "download-a"));
        const row = rowOf(page, "a");
        compare(findChild(row, "downloadRowState").text, data.state);
        compare(findChild(row, "downloadRowStatus").text, data.status);
        compare(row.actions.map(action => action.name), data.actions);
    }

    function test_downloads_that_ended_as_the_member_wanted_are_not_listed() {
        const page = openPage({ "GET /api/downloads": ok([
            serverRow("a", "cancelled", { reason: "member" }), serverRow("b", "expired", { fetchedAt: "2026-01-02T00:00:00Z" }),
            serverRow("c", "cancelled", { reason: "admin" })
        ]) });
        tryCompare(page, "rowIds", ["c"]);
        press(rowOf(page, "c"), "downloadAction-dismiss");
        tryCompare(page, "rowIds", []);
        verify(findChild(page, "downloadsEmpty").visible);
    }

    function test_older_undelivered_downloads_are_read_in_pages() {
        const failed = [];
        for (let i = 0; i < 101; ++i) failed.push(serverRow("f" + i, "failed", { reason: "encode_failed" }));
        let refuses = false;
        const page = openPage({ "GET /api/downloads": () => refuses ? refused(400, "", "Not now.") : ok([serverRow("a", "queued")].concat(failed)) });
        const button = part(page, "downloadsLoadMore");
        tryCompare(button, "text", "Load more");
        compare(page.rowIds.length, 51);
        compare(page.rowIds[0], "a");
        verify(!part(page, "downloadsMoreError").visible);

        refuses = true;
        button.forceActiveFocus();
        keyClick(Qt.Key_Space);
        tryCompare(part(page, "downloadsMoreError"), "text", "Not now.");
        compare(page.rowIds.length, 51);
        refuses = false;
        press(page, "downloadsLoadMore");
        tryVerify(() => page.rowIds.length === 101);
        tryVerify(() => button.activeFocus);
        verify(!part(page, "downloadsMoreError").visible);
        press(page, "downloadsLoadMore");
        tryVerify(() => page.rowIds.length === 102);
        verify(!button.visible);
    }

    function test_the_page_is_not_empty_before_the_undelivered_downloads_are_read() {
        let refuses = true;
        const page = openPage({ "GET /api/downloads": query => refuses && query.list === "undelivered" ? refused(400, "", "Not now.") : ok([serverRow("a", "failed")]) });
        tryCompare(part(page, "downloadsMoreError"), "text", "Not now.");
        compare(page.rowIds.length, 0);
        verify(!findChild(page, "downloadsEmpty").visible);
        refuses = false;
        press(page, "downloadsLoadMore");
        tryCompare(page, "rowIds", ["a"]);
    }

    function test_a_finished_download_of_this_computer_starts_its_transfer_once() {
        let rows = [serverRow("a", "preparing"), readyRow("b", { device: "dev-2" })];
        const page = openPage({ "GET /api/downloads": () => ok(rows) });
        compare(page.downloads.called("startTransfer"), []);

        rows = [readyRow("a"), rows[1]];
        testCase.client.change(["downloads"]);
        tryVerify(() => page.downloads.called("startTransfer").length === 1);
        compare(page.downloads.called("startTransfer"), ["a"]);

        const reads = testCase.api.count("GET", "/api/downloads");
        testCase.client.change(["downloads"]);
        tryVerify(() => testCase.api.count("GET", "/api/downloads") > reads);
        compare(page.downloads.called("startTransfer"), ["a"]);
    }

    function test_progress_reaches_the_row_without_rebuilding_it() {
        const page = openPage({ "GET /api/downloads": ok([readyRow("a")]) }, { downloads: [localEntry("a", "transferring")] });
        const row = rowOf(page, "a");
        const pause = part(row, "downloadAction-pause");
        page.downloads.transferProgress("a", 805306368, 1073741824);
        tryCompare(findChild(row, "downloadRowStatus"), "text", "768.0 MB of 1.0 GB");
        compare(part(row, "downloadAction-pause"), pause);
        page.downloads.downloads = [localEntry("a", "ready", { receivedBytes: 1073741824 })];
        tryCompare(findChild(row, "downloadRowState"), "text", "On this computer");
        compare(rowOf(page, "a"), row);
    }

    function test_sizes_folder_and_free_space_follow_the_service() {
        const page = openPage();
        const value = name => findChild(findChild(page, name), "factValue");
        tryCompare(value("downloadFolder"), "text", "/home/member/Downloads/Bånder");
        compare(value("downloadTotal").text, "1.5 GB");
        compare(value("downloadFree").text, "10.0 GB");
        page.downloads.totalBytes = 0;
        page.downloads.freeBytes = -1;
        tryCompare(value("downloadTotal"), "text", "0 B");
        compare(value("downloadFree").text, "Unknown");
    }

    function test_the_chosen_folder_goes_to_the_service() {
        const page = openPage();
        const picker = findChild(page, "downloadFolderDialog");
        verify(picker);
        press(page, "downloadChangeFolder");
        picker.selectedFolder = "file:///srv/films";
        picker.accept();
        compare(page.downloads.called("setFolder"), ["file:///srv/films"]);
    }

    function test_transfer_actions_name_their_download() {
        const page = openPage({ "GET /api/downloads": ok([
            readyRow("a"), readyRow("b"), serverRow("c", "fetched"), readyRow("d"), serverRow("e", "expired")
        ]) }, { downloads: [
            localEntry("a", "transferring"), localEntry("b", "paused"), localEntry("c", "ready"), localEntry("d", "failed"),
            localEntry("e", "failed")
        ] });
        press(rowOf(page, "a"), "downloadAction-pause");
        press(rowOf(page, "b"), "downloadAction-resume");
        press(rowOf(page, "c"), "downloadAction-reveal");
        press(rowOf(page, "d"), "downloadAction-retryTransfer");
        press(rowOf(page, "e"), "downloadAction-retryTransfer");
        compare(page.downloads.called("pause"), ["a"]);
        compare(page.downloads.called("reveal"), ["c"]);
        // The server's row has a fresh transfer URL; without one the entry's own is tried.
        compare(page.downloads.called("startTransfer"), ["b", "d"]);
        compare(page.downloads.called("resume"), ["e"]);
    }

    function test_deleting_asks_first_and_removes_the_file_and_the_server_s_copy() {
        const page = openPage({
            "GET /api/downloads": ok([readyRow("a", { state: "fetched" })]),
            "DELETE /api/downloads/a": ok(serverRow("a", "cancelled", { reason: "member" }))
        }, { downloads: [localEntry("a", "ready")] });
        press(rowOf(page, "a"), "downloadAction-delete");
        tryCompare(page.deleteDialog, "opened", true);
        verify(page.deleteDialog.message.indexOf("Night Signal") >= 0);
        compare(page.downloads.called("remove"), []);
        compare(testCase.api.count("DELETE", "/api/downloads/a"), 0);

        page.deleteDialog.accept();
        compare(page.downloads.called("remove"), ["a"]);
        tryCompare(page, "rowIds", []);
        asked("DELETE", "/api/downloads/a", 1);
        // Its answer does not bring the row back.
        wait(50);
        compare(page.rowIds, []);
        compare(page.downloads.called("startTransfer"), []);
    }

    function test_a_failed_server_deletion_is_reported_and_does_not_fetch_the_file_again() {
        const page = openPage({
            "GET /api/downloads": ok([readyRow("a")]), "DELETE /api/downloads/a": refused(503, "", "Try later.")
        }, { downloads: [localEntry("a", "transferring")] });
        press(rowOf(page, "a"), "downloadAction-delete");
        page.deleteDialog.accept();
        tryCompare(toasts, "shown", [{ text: "Try later.", kind: "error" }]);
        tryCompare(page, "rowIds", ["a"]);
        const reads = testCase.api.count("GET", "/api/downloads");
        press(page, "downloadRefresh");
        asked("GET", "/api/downloads", reads + 1);
        tryCompare(page, "listState", "ready");
        compare(page.downloads.called("startTransfer"), []);
        compare(findChild(rowOf(page, "a"), "downloadRowState").text, "Ready to save");
    }

    function test_a_finished_file_that_cannot_be_saved_says_so() {
        const downloads = connect({ "GET /api/downloads": ok([readyRow("a")]) }, { refuses: "startTransfer" });
        create(pageComponent, { client: testCase.client, downloads: downloads });
        tryCompare(toasts, "shown", [{ text: "The test refuses startTransfer.", kind: "error" }]);
        verify(downloads.called("startTransfer").every(id => id === "a"));
    }

    function test_a_retry_of_a_changed_source_keeps_the_title() {
        const page = openPage({
            "GET /api/downloads": ok([serverRow("a", "failed", { reason: "source_changed" })]),
            "POST /api/downloads/a/retry": ok(serverRow("b", "queued", { reason: "slot" }), 201)
        }, { titles: { a: { title: "Night Signal", titleKind: "movie", titleId: "movie-1" } } });
        compare(findChild(rowOf(page, "a"), "downloadRowTitle").text, "Night Signal");
        press(rowOf(page, "a"), "downloadAction-retry");
        tryCompare(page, "rowIds", ["b"]);
        compare(findChild(rowOf(page, "b"), "downloadRowTitle").text, "Night Signal");
    }

    function test_signed_out_the_files_on_this_computer_stay_listed() {
        const page = openPage({}, { online: false, downloads: [localEntry("a", "ready")] });
        compare(testCase.api.requests.length, 0);
        compare(page.rowIds, ["a"]);
        compare(rowOf(page, "a").actions.map(action => action.name), ["play", "reveal", "delete"]);
        verify(findChild(page, "downloadsOffline").visible);
        press(rowOf(page, "a"), "downloadAction-delete");
        compare(page.deleteDialog.message, "“Night Signal” is deleted from this computer.");
        page.deleteDialog.accept();
        compare(page.downloads.called("remove"), ["a"]);
        compare(testCase.api.requests.length, 0);
    }

    function test_play_hands_the_file_to_the_player_data() {
        return [{ tag: "signed in", online: true }, { tag: "signed out", online: false }];
    }

    function test_play_hands_the_file_to_the_player(data) {
        const page = openPage({ "GET /api/downloads": ok([serverRow("a", "fetched")]) },
                              { online: data.online, downloads: [localEntry("a", "ready")] },
                              { controller: create(fakeControllerComponent) });
        press(rowOf(page, "a"), "downloadAction-play");
        compare(page.controller.played.length, 1);
        compare(page.controller.played[0].downloadId, "a");
        compare(page.controller.played[0].path, "/home/member/Downloads/Bånder/Night Signal.mp4");
    }

    function test_signed_out_the_accounts_with_downloads_can_be_chosen() {
        const alice = { serverOrigin: "https://media.baander.app", userId: "alice" };
        const bob = { serverOrigin: "https://home.baander.app", userId: "bob" };
        const page = openPage({}, { online: false, account: {}, accounts: [alice, bob] });
        const chooser = part(page, "downloadAccounts");
        verify(chooser.visible);
        // Until one is chosen there is nothing to say about downloads or their size.
        verify(!part(page, "downloadsEmpty").visible);
        verify(!part(page, "downloadStorage").visible);
        compare(part(chooser, "downloadAccount-1").text, "bob · https://home.baander.app");

        press(chooser, "downloadAccount-1");
        compare(page.downloads.called("selectAccount"), ["bob"]);
        page.downloads.downloads = [localEntry("b", "ready")];
        tryCompare(page, "rowIds", ["b"]);
        verify(part(page, "downloadStorage").visible);
        // The other account stays one press away.
        verify(chooser.visible);
        press(chooser, "downloadAccount-0");
        compare(page.downloads.account.userId, "alice");
    }

    function test_the_accounts_are_not_offered_when_there_is_no_choice_data() {
        const alice = { serverOrigin: "https://media.baander.app", userId: "alice" };
        const bob = { serverOrigin: "https://home.baander.app", userId: "bob" };
        return [
            { tag: "signed in", online: true, account: alice, accounts: [alice, bob],
              empty: "No downloads yet. Choose Download in the menu of a movie, an episode or an extra." },
            { tag: "one account", online: false, account: alice, accounts: [alice],
              empty: "This account has no downloads on this computer." },
            { tag: "no account", online: false, account: {}, accounts: [], empty: "No account has downloads on this computer." }
        ];
    }

    function test_the_accounts_are_not_offered_when_there_is_no_choice(data) {
        const page = openPage({}, { online: data.online, account: data.account, accounts: data.accounts });
        verify(!part(page, "downloadAccounts").visible);
        verify(part(page, "downloadsEmpty").visible);
        compare(part(page, "downloadsEmpty").text, data.empty);
    }

    SignalSpy { id: signInSpy; signalName: "signInRequested" }

    function test_signed_out_the_page_leads_to_the_sign_in() {
        const page = openPage({}, { online: false });
        signInSpy.target = page;
        signInSpy.clear();
        press(page, "downloadsSignIn");
        compare(signInSpy.count, 1);
        page.downloads.online = true;
        verify(!part(page, "downloadsSignIn").visible);
    }

    function test_a_failed_read_can_be_repeated_and_a_filter_shows_one_device() {
        let fail = true;
        const page = openPage({}, {}, {});
        testCase.api.routes = routes({
            "GET /api/devices": ok([thisDevice, tablet]),
            "GET /api/downloads": () => fail ? refused(503, "", "Downloads are not available.")
                : ok([serverRow("a", "queued"), serverRow("b", "queued", { device: "dev-2" })])
        });
        press(page, "downloadRefresh");
        const problem = findChild(page, "downloadsError");
        tryCompare(problem, "visible", true);
        compare(problem.message, "Downloads are not available.");
        fail = false;
        problem.retryRequested();
        tryCompare(page, "rowIds", ["a", "b"]);
        verify(!problem.visible);
        const filter = findChild(page, "downloadDeviceFilter");
        compare(filter.options.map(option => option.label), ["All devices", "Bånder on desk (this computer)", "Tablet"]);
        filter.selectIndex(2);
        compare(page.rowIds, ["b"]);
    }

    function test_a_video_id_opens_the_dialog() {
        const page = openPage();
        findChild(page, "downloadVideoId").text = " video-9 ";
        press(page, "downloadVideoButton");
        tryCompare(page.dialog, "opened", true);
        compare(asked("POST", "/api/downloads/choices", 1).body.video, "video-9");
    }

    // The dialog

    function test_refused_choices_show_the_server_s_reason() {
        const actions = openDialog({ "POST /api/downloads/choices": ok(choices({ original: { available: false, reason: "disc_title" } })) });
        const dialog = actions.dialog;
        compare(testCase.api.sent("POST", "/api/downloads/choices")[0].body,
                { video: "video-1", device: actions.downloads.deviceCapabilities() });
        compare(refusals(dialog), ["1440p, 4K: This option is larger than the source",
                                   "AV1: This device cannot play this choice",
                                   "de · German: Image subtitles can only be burned in"]);
        verify(!part(dialog, "downloadCodec-av1").enabled);
        verify(!part(dialog, "downloadOriginal").enabled);
        compare(part(dialog, "downloadOriginalNote").text, "Disc titles are always converted");
        verify(!part(dialog, "downloadKeepHdr").enabled);
        compare(part(dialog, "downloadHdrNote").text, "This server cannot encode this choice");
        press(dialog, "downloadCodec-hevc");
        verify(part(dialog, "downloadKeepHdr").enabled);
        verify(!part(dialog, "downloadHdrNote").visible);
    }

    function test_the_selection_is_estimated_and_started_with_its_title() {
        const actions = openDialog({
            "POST /api/downloads": body => ok(serverRow("new", "queued", { selection: body.selection }), 201)
        });
        const dialog = actions.dialog;
        tryCompare(dialog, "estimateState", "ready");
        compare(testCase.api.sent("POST", "/api/downloads/estimates")[0].body.selection, {
            original: false, resolution: "1080p", videoCodec: "h264", rateMode: "quality", rateValue: 3, audioStreams: [1],
            subtitles: [], burnInSubtitle: null, keepHdr: false
        });
        compare(part(dialog, "downloadEstimate").text, "Estimated size: 1.0 GB");

        part(dialog, "downloadResolution").selectIndex(2);
        press(dialog, "downloadCodec-hevc");
        part(dialog, "downloadKeepHdr").toggle();
        press(dialog, "downloadRateMode-size");
        part(dialog, "downloadSize").text = "1,5";
        part(dialog, "downloadAudio-2").toggle();
        part(dialog, "downloadSubtitle-x5").toggle();
        part(dialog, "downloadSubtitle-s3").toggle();
        part(dialog, "downloadBurnIn").selectIndex(2);
        compare(dialog.estimateState, "loading");
        tryCompare(dialog, "estimateState", "ready");
        // One request for all of the changes above.
        compare(testCase.api.count("POST", "/api/downloads/estimates"), 2);

        press(dialog, "downloadStart");
        const body = asked("POST", "/api/downloads", 1).body;
        compare(body.video, "video-1");
        compare(body.deviceId, "dev-1");
        compare(body.device, actions.downloads.deviceCapabilities());
        compare(body.presetId, undefined);
        verify(String(body.requestId).length === 36);
        compare(body.selection, {
            original: false, resolution: "720p", videoCodec: "hevc", rateMode: "size", rateValue: 1610612736,
            audioStreams: [1, 2], subtitles: ["s3", "x5"], burnInSubtitle: "s4", keepHdr: true
        });
        tryCompare(dialog, "opened", false);
        compare(actions.downloads.titles["new"], { title: "Night Signal", titleKind: "movie", titleId: "movie-1" });
        compare(toasts.shown[0].kind, "success");
    }

    /** Whether a reader hears that the button `name` is chosen; every such button says so either way. */
    function heardAsChosen(parent, name) {
        const states = reader.read(part(parent, name)).states;
        verify(states.indexOf("checkable") >= 0, name + " says whether it is chosen: " + states);
        return states.indexOf("checked") >= 0;
    }

    function test_a_reader_hears_the_chosen_codec_rate_and_preset() {
        const dialog = openDialog({ ["GET " + presetsPath]: ok([preset("p-1", "Travel"), preset("p-2", "Small")]) }).dialog;
        verify(heardAsChosen(dialog, "downloadCodec-h264"));
        verify(!heardAsChosen(dialog, "downloadCodec-hevc"));
        verify(!heardAsChosen(dialog, "downloadCodec-av1"));
        verify(heardAsChosen(dialog, "downloadRateMode-quality"));
        verify(!heardAsChosen(dialog, "downloadRateMode-bitrate"));
        const travel = part(dialog, "preset-p-1");
        const small = part(dialog, "preset-p-2");
        verify(!heardAsChosen(travel, "presetUse"));
        press(travel, "presetUse");
        verify(heardAsChosen(travel, "presetUse"));
        verify(!heardAsChosen(small, "presetUse"));
        verify(heardAsChosen(dialog, "downloadCodec-hevc"));
        verify(!heardAsChosen(dialog, "downloadCodec-h264"));
        verify(heardAsChosen(dialog, "downloadRateMode-bitrate"));
        // Each row names itself, because its buttons do not say what they choose.
        const row = reader.read(part(dialog, "downloadCodec-h264").parent);
        compare([row.role, row.name], ["Grouping", "Video codec"]);
    }

    function test_the_choices_of_a_row_are_one_tab_stop() {
        const dialog = openDialog({ ["GET " + presetsPath]: ok([preset("p-1", "Travel")]) }).dialog;
        const h264 = part(dialog, "downloadCodec-h264");
        verify(waitForPolish(testCase.Window.window));
        h264.forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_Right);
        tryCompare(part(dialog, "downloadCodec-hevc"), "activeFocus", true);
        keyClick(Qt.Key_Space);
        tryCompare(dialog, "videoCodec", "hevc");
        verify(part(dialog, "downloadCodec-hevc").activeFocus, "the answer leaves the focus where it is");
        keyClick(Qt.Key_Tab);
        tryCompare(part(dialog, "downloadKeepHdr"), "activeFocus", true);
        const row = part(dialog, "preset-p-1");
        part(row, "presetUse").forceActiveFocus(Qt.TabFocusReason);
        keyClick(Qt.Key_End);
        tryCompare(part(row, "presetDelete"), "activeFocus", true);
        keyClick(Qt.Key_Tab);
        tryCompare(part(dialog, "presetName").input, "activeFocus", true);
    }

    function test_a_dialog_opens_on_its_first_choice_and_return_in_a_field_starts() {
        const dialog = openDialog().dialog;
        tryCompare(part(dialog, "downloadOriginal"), "activeFocus", true);
        press(dialog, "downloadRateMode-size");
        part(dialog, "downloadSize").focusInput();
        part(dialog, "downloadSize").text = "0";
        keyClick(Qt.Key_Return);
        wait(20);
        compare(testCase.api.count("POST", "/api/downloads"), 0);
        part(dialog, "downloadSize").text = "1.5";
        tryVerify(() => dialog.canStart);
        keyClick(Qt.Key_Return);
        compare(asked("POST", "/api/downloads", 1).body.selection.rateMode, "size");
    }

    function test_a_subtitle_is_in_the_file_or_in_the_picture() {
        const dialog = openDialog().dialog;
        compare(dialog.subtitleRepeater.count, 2);
        verify(!findChild(dialog.contentItem, "downloadSubtitle-s4"));
        compare(part(dialog, "downloadBurnIn").options.map(option => option.label),
                ["None", "en · English · default", "de · German", "da · SDH"]);
        part(dialog, "downloadSubtitle-s3").toggle();
        verify(part(dialog, "downloadSubtitle-s3").checked);
        part(dialog, "downloadBurnIn").selectIndex(1);
        verify(!part(dialog, "downloadSubtitle-s3").checked);
        part(dialog, "downloadSubtitle-s3").toggle();
        compare(part(dialog, "downloadBurnIn").value, "");
        compare(dialog.subtitles, ["s3"]);
    }

    function test_a_video_without_audio_can_be_converted() {
        const dialog = openDialog({ "POST /api/downloads/choices": ok(choices({ audioTracks: [], subtitleTracks: [] })) }).dialog;
        compare(part(dialog, "downloadError").text, "");
        verify(dialog.startButton.enabled);
        press(dialog, "downloadStart");
        compare(asked("POST", "/api/downloads", 1).body.selection.audioStreams, []);
    }

    function test_an_original_file_is_fetched_at_once() {
        const actions = openDialog({ "POST /api/downloads": ok(readyRow("new"), 201) });
        part(actions.dialog, "downloadSubtitle-s3").toggle();
        part(actions.dialog, "downloadOriginal").toggle();
        verify(!part(actions.dialog, "downloadSubtitle-s3").visible);
        verify(!part(actions.dialog, "downloadBurnIn").visible);
        press(actions.dialog, "downloadStart");
        compare(asked("POST", "/api/downloads", 1).body.selection, { original: true });
        tryVerify(() => actions.downloads.called("startTransfer").length === 1);
        compare(actions.downloads.called("startTransfer"), ["new"]);
        // The file is on its way, so there is nothing to say.
        tryCompare(actions.dialog, "opened", false);
        compare(toasts.shown, []);
    }

    function test_an_incomplete_selection_says_what_is_missing_data() {
        return [
            { tag: "audio", change: dialog => part(dialog, "downloadAudio-1").toggle(), text: "Choose at least one audio track." },
            { tag: "bitrate", change: dialog => { press(dialog, "downloadRateMode-bitrate"); part(dialog, "downloadBitrate").text = "fast"; },
              text: "Enter a number above 0." },
            { tag: "size", change: dialog => { press(dialog, "downloadRateMode-size"); part(dialog, "downloadSize").text = "0"; },
              text: "Enter a number above 0." }
        ];
    }

    function test_an_incomplete_selection_says_what_is_missing(data) {
        const dialog = openDialog().dialog;
        data.change(dialog);
        compare(part(dialog, "downloadError").text, data.text);
        verify(!dialog.startButton.enabled);
        compare(dialog.estimateState, "idle");
    }

    function test_an_estimate_is_followed_until_it_is_ready() {
        let polls = 0;
        const dialog = openDialog({
            "POST /api/downloads/estimates": ok(estimate("queued", { queuePosition: 2 }), 202),
            "GET /api/downloads/estimates/est-1": () => ++polls === 1 ? ok(estimate("running", { progressPercent: 40 }))
                : ok(estimate("ready", {
                    estimatedBytes: 21474836480,
                    quality: { model: "vmaf_v1.0.16_3d0h", meanScore: 95.5, lowScore: 88.2, samples: 8, basis: "sdr" }
                }))
        }).dialog;
        const line = part(dialog, "downloadEstimate");
        tryCompare(line, "text", "Waiting for a slot… Position 2");
        tryCompare(line, "text", "Measuring sample encodes… 40%");
        tryCompare(line, "text", "Estimated size: 20.0 GB");
        compare(part(dialog, "downloadEstimateQuality").text,
                "Quality score 95.5, 5th percentile 88.2 · 8 samples · vmaf_v1.0.16_3d0h");
        compare(part(dialog, "downloadSpaceWarning").text, "This is larger than the free space in the downloads folder (10.0 GB).");
        verify(part(dialog, "downloadSpaceWarning").visible);
        verify(dialog.startButton.enabled);
        dialog.close();
        const asked = polls;
        wait(1200);
        compare(polls, asked);
    }

    function test_a_refused_start_after_the_dialog_closed_is_a_toast() {
        let dialog = null;
        const actions = openDialog({ "POST /api/downloads": () => {
            dialog.close();
            return refused(409, "active_limit");
        } });
        dialog = actions.dialog;
        press(dialog, "downloadStart");
        tryCompare(toasts, "shown", [{ text: "You already have as many active downloads as your limit allows.", kind: "error" }]);
        actions.trigger("download");
        verify(!dialog.starting);
        compare(part(dialog, "downloadError").text, "");
    }

    function test_a_failed_estimate_shows_its_reason_and_can_be_repeated() {
        let answer = ok(estimate("failed", { reason: "encoder_unavailable" }));
        const dialog = openDialog({ "POST /api/downloads/estimates": () => answer }).dialog;
        tryCompare(dialog, "estimateState", "error");
        compare(part(dialog, "downloadEstimate").text, "Encoder unavailable.");
        answer = ok(estimate("ready", { estimatedBytes: 1024 }));
        press(dialog, "downloadEstimateRetry");
        tryCompare(dialog, "estimateState", "ready");
    }

    function test_refused_choices_and_starts_keep_the_dialog_open() {
        let answer = refused(403, "downloads_disabled");
        const actions = openDialog({
            "POST /api/downloads/choices": () => answer, "POST /api/downloads": refused(409, "active_limit")
        });
        const dialog = actions.dialog;
        compare(dialog.choicesError, "Downloads are turned off for your account.");
        verify(!dialog.startButton.enabled);
        answer = ok(choices());
        part(dialog, "downloadChoicesError").retryRequested();
        tryCompare(dialog, "choicesState", "ready");
        part(dialog, "downloadResolution").selectIndex(2);
        press(dialog, "downloadStart");
        tryCompare(part(dialog, "downloadError"), "text", "You already have as many active downloads as your limit allows.");
        verify(dialog.opened);
        // The choices were read again, and the selection stayed.
        asked("POST", "/api/downloads/choices", 3);
        compare(dialog.resolution, "720p");
    }

    function test_a_new_computer_is_registered_with_its_first_download() {
        let registered = false;
        const actions = openDialog({
            "GET /api/devices": () => ok(registered ? [thisDevice] : []),
            "POST /api/devices": () => { registered = true; return ok({ message: "Registered." }); },
            "POST /api/downloads": ok(serverRow("new", "queued"), 201)
        });
        compare(testCase.api.count("POST", "/api/devices"), 0);
        press(actions.dialog, "downloadStart");
        compare(asked("POST", "/api/devices", 1).body, { deviceId: deviceUuid, name: "Bånder on desk" });
        compare(asked("POST", "/api/downloads", 1).body.deviceId, "dev-1");
    }

    function test_a_download_can_be_prepared_for_another_device() {
        const actions = openDialog({
            "GET /api/devices": ok([thisDevice, tablet]),
            "GET /api/devices/dev-2/download-presets": ok([preset("p-9", "Travel")]),
            "POST /api/downloads": ok(readyRow("new", { device: "dev-2" }), 201)
        });
        const box = part(actions.dialog, "downloadDeviceBox");
        verify(box.visible);
        box.selectIndex(1);
        tryNames(() => actions.dialog.presets.presets.map(entry => entry.name), ["Travel"]);
        press(actions.dialog, "downloadStart");
        compare(asked("POST", "/api/downloads", 1).body.deviceId, "dev-2");
        tryCompare(actions.dialog, "opened", false);
        compare(actions.downloads.called("startTransfer"), []);
    }

    // The presets

    function test_a_preset_fills_the_choices_and_any_change_leaves_it() {
        const actions = openDialog({
            ["GET " + presetsPath]: ok([preset("p-1", "Travel", { choices: Object.assign(preset("", "").choices, { resolution: "4K" }) })]),
            "POST /api/downloads": ok(serverRow("new", "queued"), 201)
        });
        const dialog = actions.dialog;
        press(part(dialog, "preset-p-1"), "presetUse");
        // The preset's resolution is a ceiling, and this source has a tier's own frame.
        compare(dialog.resolution, "1080p");
        compare(dialog.videoCodec, "hevc");
        compare(part(dialog, "downloadBitrate").text, "2.5");
        compare(dialog.audioStreams, [2]);
        verify(part(dialog, "downloadAudio-2").checked);
        press(dialog, "downloadStart");
        let body = asked("POST", "/api/downloads", 1).body;
        // What the dialog shows is what is asked for.
        compare(body.presetId, undefined);
        compare(body.selection, {
            original: false, resolution: "1080p", videoCodec: "hevc", rateMode: "bitrate", rateValue: 2500000, audioStreams: [2],
            subtitles: [], burnInSubtitle: null, keepHdr: false
        });
        tryCompare(dialog, "opened", false);

        actions.trigger("download");
        tryCompare(dialog, "choicesState", "ready");
        tryCompare(dialog.presets, "presetIds", ["p-1"]);
        press(part(dialog, "preset-p-1"), "presetUse");
        part(dialog, "downloadBitrate").text = "3";
        press(dialog, "downloadStart");
        body = asked("POST", "/api/downloads", 2).body;
        compare(body.selection.rateValue, 3000000);
    }

    function test_presets_are_saved_renamed_made_the_default_and_deleted_with_one_request_each() {
        const one = presetsPath + "/p-1";
        const two = presetsPath + "/p-2";
        const actions = openDialog({
            ["GET " + presetsPath]: ok([preset("p-1", "Travel", { isDefault: true })]),
            ["POST " + presetsPath]: body => ok(Object.assign(preset("p-2", body.name), { isDefault: body.isDefault }), 201),
            ["PATCH " + one]: body => ok(preset("p-1", body.name || "Trip", { isDefault: body.isDefault === true })),
            ["DELETE " + two]: ok(null, 204)
        });
        const dialog = actions.dialog;
        const names = () => dialog.presets.presets.map(entry => entry.name + (entry.isDefault ? "*" : ""));
        const mutations = () => testCase.api.requests.filter(
            request => request.method !== "GET" && request.path.indexOf(presetsPath) === 0);

        part(dialog, "downloadBurnIn").selectIndex(2);
        verify(!part(dialog, "presetSave").enabled);
        part(dialog, "presetName").text = " Small ";
        part(dialog, "presetMakeDefault").toggle();
        press(dialog, "presetSave");
        tryVerify(() => mutations().length === 1);
        compare(mutations()[0].body, {
            name: "Small", isDefault: true, choices: {
                resolution: "1080p", videoCodec: "h264", rateMode: "quality", rateValue: 3, audioLanguages: ["en"],
                subtitleLanguage: "de", burnInSubtitles: true, keepHdr: false
            }
        });
        tryNames(names, ["Travel", "Small*"]);
        compare(dialog.presetId, "p-2");
        compare(part(dialog, "presetName").text, "");

        const row = part(dialog, "preset-p-1");
        part(row, "presetRename").forceActiveFocus();
        keyClick(Qt.Key_Return);
        keyClick(Qt.Key_Escape);
        compare(dialog.opened, true);
        verify(!part(row, "presetRenameField").visible);
        verify(part(row, "presetRename").activeFocus);
        keyClick(Qt.Key_Return);
        compare(part(row, "presetRenameField").text, "Travel");
        part(row, "presetRenameField").text = "Trip";
        keyClick(Qt.Key_Return);
        tryNames(names, ["Trip", "Small*"]);
        verify(part(row, "presetRename").activeFocus);
        compare(mutations()[1].body, { name: "Trip" });

        press(row, "presetDefault");
        tryNames(names, ["Trip*", "Small"]);
        compare(mutations()[2].body, { isDefault: true });

        press(part(dialog, "preset-p-2"), "presetDelete");
        tryNames(names, ["Trip*"]);
        compare(mutations().length, 4);
        compare(dialog.presetId, "");
        compare(testCase.api.count("GET", presetsPath), 1);
    }

    function test_presets_that_cannot_be_read_can_be_read_again() {
        let fail = true;
        const dialog = openDialog({
            "GET /api/devices": () => fail ? refused(503) : ok([thisDevice]), ["GET " + presetsPath]: ok([preset("p-1", "Travel")])
        }).dialog;
        compare(part(dialog, "presetStatus").text, "Could not load the presets.");
        fail = false;
        press(dialog, "presetReload");
        tryCompare(dialog.presets, "presetIds", ["p-1"]);
        verify(!part(dialog, "presetStatus").visible);
    }

    function test_a_taken_name_shows_beside_the_name() {
        const actions = openDialog({
            ["GET " + presetsPath]: ok([preset("p-1", "Travel"), preset("p-2", "Small")]),
            ["POST " + presetsPath]: refused(409, "name_taken"),
            ["PATCH " + presetsPath + "/p-2"]: refused(409, "name_taken")
        });
        const dialog = actions.dialog;
        part(dialog, "presetName").text = "Travel";
        press(dialog, "presetSave");
        tryCompare(part(dialog, "presetName"), "errorText", "A preset with that name already exists.");
        part(dialog, "presetName").text = "Trave";
        compare(part(dialog, "presetName").errorText, "");

        const row = part(dialog, "preset-p-2");
        press(row, "presetRename");
        part(row, "presetRenameField").text = "Travel";
        press(row, "presetRenameSave");
        tryCompare(part(row, "presetRenameField"), "errorText", "A preset with that name already exists.");
        verify(row.editing);
    }

    // The menu

    function openActions(changes) {
        const actions = createActions(changes);
        actions.prepare();
        tryVerify(() => actions.entries.length === 2);
        return actions;
    }

    function test_the_default_preset_starts_a_download_in_one_step() {
        const actions = openActions({
            ["GET " + presetsPath]: ok([preset("p-1", "Small"), preset("p-2", "Travel", { isDefault: true })]),
            "POST /api/downloads": ok(serverRow("new", "queued"), 201)
        });
        compare(actions.entries.map(entry => entry.label), ["Download…", "Download with Travel"]);
        actions.trigger("downloadPreset");
        const body = asked("POST", "/api/downloads", 1).body;
        compare(body.presetId, "p-2");
        compare(body.deviceId, "dev-1");
        tryVerify(() => toasts.shown.length === 1);
        compare(actions.dialog, null);
        compare(actions.downloads.titles["new"].titleId, "movie-1");
        compare(testCase.api.count("POST", "/api/downloads"), 1);
    }

    function test_a_refused_preset_opens_the_dialog_with_the_reason() {
        const actions = openActions({
            ["GET " + presetsPath]: ok([preset("p-2", "Travel", { isDefault: true })]),
            "POST /api/downloads": refused(409, "device_cannot_decode")
        });
        actions.trigger("downloadPreset");
        tryVerify(() => actions.dialog !== null && actions.dialog.opened);
        compare(part(actions.dialog, "downloadError").text, "This device cannot play this choice.");
        tryCompare(actions.dialog, "choicesState", "ready");
        compare(toasts.shown, []);
    }

    function test_without_the_download_service_there_is_no_entry() {
        const actions = create(actionsComponent, { downloads: null, videoId: "video-1" });
        compare(actions.entries, []);
    }
}
