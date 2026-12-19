import QtQuick
import QtTest
import Baander.Desktop.Screens

TestCase {
    id: testCase
    name: "DesktopExtrasDownloads"
    when: windowShown
    width: 1280
    height: 900

    function create(component, properties) {
        return createTemporaryObject(component, testCase.Window.window.contentItem, properties);
    }

    function response(ok, status, data) {
        return { ok: ok, status: status, data: data, error: ok ? "" : "Request failed", errorCode: ok ? "" : "ERR", errorReason: "", retryAfterSeconds: 0, networkError: 0 };
    }

    function errorResponse(status, message, reason) {
        return { ok: false, status: status, data: null, error: message, errorCode: "ERR", errorReason: reason || "", retryAfterSeconds: 0, networkError: 0 };
    }

    function clone(value) {
        return JSON.parse(JSON.stringify(value));
    }

    Component {
        id: fakeApiComponent
        QtObject {
            property var calls: []
            property var handler: null
            function dispatch(method, path, body, query, callback) {
                const record = { method: method, path: path, body: body || {}, query: query || {} };
                calls = calls.concat([record]);
                let answer = errorResponse(404, "Unexpected " + method + " " + path, "");
                if (handler) answer = handler(method, path, body || {}, query || {}) || answer;
                if (callback && typeof callback === "function") callback(answer);
            }
            function get(path, callback) { dispatch("GET", path, {}, {}, callback); }
            function getWithQuery(path, query, callback) { dispatch("GET", path, {}, query || {}, callback); }
            function post(path, body, callback) { dispatch("POST", path, body || {}, {}, callback); }
            function patch(path, body, callback) { dispatch("PATCH", path, body || {}, {}, callback); }
            function remove(path, body, callback) { dispatch("DELETE", path, body || {}, {}, callback); }
            function del(path, body, callback) { dispatch("DELETE", path, body || {}, {}, callback); }
        }
    }

    Component {
        id: fakeAuthComponent
        QtObject {
            property bool authenticated: true
            property string publicId: "user-1"
            property bool guest: false
        }
    }

    Component {
        id: downloadsComponent
        DownloadsPage {}
    }

    function download(id, state, reason) {
        return {
            id: id,
            video: "video-1",
            device: "dev-1",
            state: state,
            stage: state === "preparing" ? "video" : null,
            reason: reason || null,
            progressPercent: state === "preparing" ? 42 : 0,
            queuePosition: state === "queued" ? 1 : null,
            selection: { original: false, resolution: "1080p", videoCodec: "h264", rateMode: "quality", rateValue: 3, audioStreams: [1], keepHdr: false },
            estimate: null,
            fileBytes: state === "ready" ? 1048576 : null,
            sha256: null,
            createdAt: "2026-01-01T00:00:00Z",
            queuedAt: "2026-01-01T00:00:00Z",
            readyAt: null,
            fetchedAt: null,
            purgeAfter: null
        };
    }

    function sampleChoices(originalAvailable) {
        return {
            video: "video-1",
            original: { available: originalAvailable === true, reason: originalAvailable === true ? null : "disc_title" },
            resolutions: [
                { id: "source", width: 1920, height: 1080, available: true, reason: null },
                { id: "1080p", width: 1920, height: 1080, available: true, reason: null },
                { id: "2160p", width: 3840, height: 2160, available: false, reason: "above_source" }
            ],
            codecs: [
                {
                    codec: "h264", available: true, reason: null,
                    rateModes: [
                        { mode: "quality", available: true, reason: null },
                        { mode: "bitrate", available: true, reason: null },
                        { mode: "size", available: true, reason: null }
                    ],
                    hdr: { available: false, reason: "server_cannot_encode", rateModes: [] }
                },
                {
                    codec: "hevc", available: true, reason: null,
                    rateModes: [
                        { mode: "quality", available: true, reason: null },
                        { mode: "bitrate", available: true, reason: null },
                        { mode: "size", available: true, reason: null }
                    ],
                    hdr: {
                        available: true, reason: null,
                        rateModes: [
                            { mode: "quality", available: true, reason: null },
                            { mode: "bitrate", available: true, reason: null },
                            { mode: "size", available: true, reason: null }
                        ]
                    }
                },
                {
                    codec: "av1", available: false, reason: "device_cannot_decode",
                    rateModes: [],
                    hdr: { available: false, reason: "device_cannot_decode", rateModes: [] }
                }
            ],
            audioTracks: [
                { streamIndex: 1, codec: "aac", channels: 2, language: "en", title: "English", default: true, action: "copy" },
                { streamIndex: 2, codec: "ac3", channels: 6, language: "de", title: "German", default: false, action: "convert" }
            ],
            subtitleTracks: [
                { key: "s-1", codec: "subrip", language: "en", title: "English", default: true, forced: false, sdh: false, delivery: "soft", reason: null },
                { key: "s-2", codec: "hdmv_pgs_subtitle", language: "de", title: "German", default: false, forced: false, sdh: false, delivery: "burn_in", reason: "image_subtitle" }
            ]
        };
    }

    function test_downloads_list_devices_cancel_retry_filter_and_states() {
        const api = create(fakeApiComponent);
        const auth = create(fakeAuthComponent);
        let downloads = [
            download("dl-1", "queued", "slot"),
            download("dl-2", "ready", null),
            download("dl-3", "failed", "encode_failed")
        ];
        const devices = [
            { publicId: "dev-1", deviceId: "11111111-1111-4111-8111-111111111111", name: "Laptop", lastUsedAt: null },
            { publicId: "dev-2", deviceId: "22222222-2222-4222-8222-222222222222", name: "Tablet", lastUsedAt: "2026-01-01T00:00:00Z" }
        ];
        let downloadsFail = false;
        api.handler = function(method, path, body, query) {
            if (method === "GET" && path === "/api/devices") return response(true, 200, { data: devices });
            if (method === "GET" && path === "/api/downloads") {
                if (downloadsFail) return errorResponse(500, "Downloads unavailable", "");
                let rows = downloads;
                if (query.device) rows = rows.filter(function(item) { return item.device === query.device; });
                return response(true, 200, { data: rows });
            }
            if (method === "DELETE" && path === "/api/downloads/dl-1") {
                downloads[0] = clone(downloads[0]);
                downloads[0].state = "cancelled";
                downloads[0].reason = "member";
                return response(true, 200, { data: downloads[0] });
            }
            if (method === "POST" && path === "/api/downloads/dl-3/retry") {
                downloads[2] = clone(downloads[2]);
                downloads[2].state = "queued";
                downloads[2].reason = "slot";
                return response(true, 200, { data: downloads[2] });
            }
            return errorResponse(404, "Unexpected " + method + " " + path, "");
        };
        const page = create(downloadsComponent, { api: api, auth: auth });
        verify(page !== null);
        wait(0);
        compare(page.routeName, "downloads");
        compare(page.devicesState, "ready");
        compare(page.devices.length, 2);
        compare(page.deviceOptions.length, 3);
        compare(page.deviceOptions[0].value, "");
        compare(page.deviceOptions[1].value, "dev-1");
        compare(page.downloadsState, "ready");
        compare(page.downloads.length, 3);
        compare(page.downloadsRepeater.count, 3);
        verify(page.unavailableCard.visible);
        compare(page.canCancel("queued"), true);
        compare(page.canCancel("ready"), true);
        compare(page.canCancel("failed"), false);
        compare(page.canRetry("failed"), true);
        compare(page.canRetry("queued"), false);
        compare(page.stateLabel("queued"), "Queued");
        compare(page.formatSelection(download("x", "queued").selection), "1080p · H264 · quality 3");
        verify(page.downloadReasonText("slot").indexOf("download slot") >= 0);
        verify(page.reasonText("above_source").indexOf("Above the source") >= 0);

        page.selectDevice("dev-1");
        wait(0);
        const filtered = api.calls.filter(function(c) { return c.method === "GET" && c.path === "/api/downloads" && c.query.device === "dev-1"; })[0];
        verify(filtered !== undefined);
        compare(page.downloads.length, 3);

        page.cancelDownload("dl-1");
        wait(0);
        verify(api.calls.some(function(c) { return c.method === "DELETE" && c.path === "/api/downloads/dl-1"; }));
        compare(page.downloads[0].state, "cancelled");
        verify(page.notice.indexOf("cancelled") >= 0);

        page.retryDownload("dl-3");
        wait(0);
        verify(api.calls.some(function(c) { return c.method === "POST" && c.path === "/api/downloads/dl-3/retry"; }));
        compare(page.downloads[2].state, "queued");
        verify(page.notice.indexOf("queued") >= 0);

        downloadsFail = true;
        page.loadDownloads(false);
        wait(0);
        compare(page.downloadsState, "error");
        compare(page.downloadsError, "Downloads unavailable");
        verify(page.downloadsErrorState.visible);

        downloads = [];
        downloadsFail = false;
        page.selectedDeviceId = "";
        page.loadDownloads(false);
        wait(0);
        compare(page.downloadsState, "ready");
        compare(page.downloads.length, 0);
        verify(page.downloadsEmptyState.visible);
    }

    function test_choices_reasons_estimate_poll_and_start_download() {
        const api = create(fakeApiComponent);
        const auth = create(fakeAuthComponent);
        let downloads = [];
        let choicesResult = sampleChoices(false);
        let choicesError = null;
        const estimateRequests = [];
        let estimatePolls = 0;
        api.handler = function(method, path, body, query) {
            if (method === "GET" && path === "/api/devices") {
                return response(true, 200, { data: [{ publicId: "dev-1", deviceId: "11111111-1111-4111-8111-111111111111", name: "Laptop", lastUsedAt: null }] });
            }
            if (method === "GET" && path === "/api/downloads") return response(true, 200, { data: downloads });
            if (method === "POST" && path === "/api/downloads/choices") {
                if (choicesError) return errorResponse(403, "Forbidden", choicesError);
                return response(true, 200, { data: choicesResult });
            }
            if (method === "POST" && path === "/api/downloads/estimates") {
                estimateRequests.push(body);
                return response(true, 202, {
                    data: {
                        id: "est-1", state: "queued", estimatedBytes: null, quality: null,
                        queuePosition: 2, progressPercent: 0, reason: null
                    }
                });
            }
            if (method === "GET" && path === "/api/downloads/estimates/est-1") {
                estimatePolls += 1;
                return response(true, 200, {
                    data: {
                        id: "est-1", state: "ready", estimatedBytes: 123456789,
                        quality: { model: "vmaf_v1.0.16_3d0h", meanScore: 95.5, lowScore: 88.2, samples: 8, basis: "sdr" },
                        queuePosition: null, progressPercent: 100, reason: null
                    }
                });
            }
            if (method === "POST" && path === "/api/downloads") {
                const created = download("dl-new", "queued", "slot");
                created.video = body.video;
                created.device = body.deviceId;
                created.selection = body.selection;
                downloads = [created].concat(downloads);
                return response(true, 201, { data: created });
            }
            return errorResponse(404, "Unexpected " + method + " " + path, "");
        };
        const page = create(downloadsComponent, { api: api, auth: auth });
        wait(0);
        page.selectDevice("dev-1");
        wait(0);
        compare(page.hasSelectedDevice, true);
        compare(page.selectedDeviceName, "Laptop");

        page.videoId = "video-1";
        wait(0);
        page.loadChoices();
        wait(0);
        compare(page.choicesState, "ready");
        compare(page.resolutionChoices.length, 3);
        compare(page.codecChoices.length, 3);
        compare(page.audioTrackChoices.length, 2);
        compare(page.subtitleTrackChoices.length, 2);
        compare(page.resolutionRepeater.count, 3);
        compare(page.codecRepeater.count, 3);
        compare(page.audioTracksRepeater.count, 2);
        compare(page.rateModeRepeater.count, 3);
        compare(page.subtitleTrackChoices[1].reason, "image_subtitle");
        compare(page.choiceOriginal, false);
        compare(page.selectedResolution, "source");
        compare(page.selectedCodec, "h264");
        compare(page.selectedRateMode, "quality");
        compare(page.rateValueText, "3");
        compare(page.selectedAudioStreams.length, 2);
        verify(page.reasonText(choicesResult.resolutions[2].reason).length > 0);
        verify(page.reasonText(choicesResult.codecs[2].reason).length > 0);
        verify(page.reasonText(choicesResult.original.reason).length > 0);
        verify(page.selectionError.length === 0);

        page.selectResolution("2160p");
        verify(page.selectionError.indexOf("Above the source") >= 0);
        compare(page.selectedResolution, "source");
        page.selectCodec("av1");
        verify(page.selectionError.indexOf("cannot decode") >= 0);
        compare(page.selectedCodec, "h264");
        page.selectRateMode("bitrate");
        compare(page.selectedRateMode, "bitrate");
        compare(page.rateValueText, "5000000");

        page.selectResolution("1080p");
        page.selectCodec("hevc");
        compare(page.selectedCodec, "hevc");
        page.selectKeepHdr(true);
        compare(page.keepHdr, true);
        verify(page.selectedCodecEntry.hdr.available);
        page.selectKeepHdr(false);
        compare(page.keepHdr, false);
        page.toggleAudioStream(2, false);
        compare(page.selectedAudioStreams.indexOf(2), -1);
        page.toggleAudioStream(2, true);
        compare(page.selectedAudioStreams.indexOf(2) >= 0, true);
        page.selectRateMode("bitrate");
        page.rateValueText = "2500000";
        wait(0);

        page.requestEstimate();
        wait(0);
        compare(estimateRequests.length, 1);
        compare(estimateRequests[0].video, "video-1");
        compare(estimateRequests[0].device.screenClass, "desktop");
        compare(estimateRequests[0].selection.resolution, "1080p");
        compare(estimateRequests[0].selection.videoCodec, "hevc");
        compare(estimateRequests[0].selection.rateMode, "bitrate");
        compare(estimateRequests[0].selection.rateValue, 2500000);
        compare(estimateRequests[0].selection.audioStreams.length, 2);
        compare(page.estimateState, "pending");
        compare(page.estimateId, "est-1");
        compare(page.estimateCard.visible, true);
        compare(page.estimatePollTimer.running, true);

        page.pollEstimate();
        wait(0);
        compare(estimatePolls, 1);
        compare(page.estimateState, "ready");
        compare(page.estimate.estimatedBytes, 123456789);
        compare(page.estimate.quality.model, "vmaf_v1.0.16_3d0h");
        compare(page.estimate.quality.meanScore, 95.5);
        compare(page.estimatePollTimer.running, false);

        page.startDownload();
        wait(0);
        const startCall = api.calls.filter(function(c) { return c.method === "POST" && c.path === "/api/downloads" && c.body.video === "video-1"; })[0];
        verify(startCall !== undefined);
        verify(String(startCall.body.requestId).length >= 32);
        compare(startCall.body.deviceId, "dev-1");
        compare(startCall.body.device.containers.length > 0, true);
        compare(startCall.body.selection.resolution, "1080p");
        compare(startCall.body.selection.videoCodec, "hevc");
        compare(startCall.body.selection.rateMode, "bitrate");
        compare(startCall.body.selection.rateValue, 2500000);
        compare(page.downloads.length, 1);
        compare(page.downloads[0].id, "dl-new");
        verify(page.notice.indexOf("started") >= 0);

        page.selectedDeviceId = "";
        const postsBefore = api.calls.filter(function(c) { return c.method === "POST" && c.path === "/api/downloads"; }).length;
        page.startDownload();
        verify(page.actionError.indexOf("Choose a device") >= 0);
        const postsAfter = api.calls.filter(function(c) { return c.method === "POST" && c.path === "/api/downloads"; }).length;
        compare(postsAfter, postsBefore);

        choicesResult = sampleChoices(true);
        page.selectedDeviceId = "dev-1";
        page.loadChoices();
        wait(0);
        compare(page.choiceOriginal, true);
        const selection = page.buildSelection(false);
        verify(selection !== null);
        compare(selection.original, true);
        compare(selection.resolution, null);

        choicesError = "downloads_disabled";
        api.handler = (function(previous) {
            return function(method, path, body, query) {
                if (method === "POST" && path === "/api/downloads/choices") return errorResponse(403, "Forbidden", "downloads_disabled");
                return previous(method, path, body, query);
            };
        })(api.handler);
        page.loadChoices();
        wait(0);
        compare(page.choicesState, "error");
        compare(page.choicesErrorReason, "downloads_disabled");
        verify(page.choicesError.indexOf("disabled") >= 0);
        verify(page.choicesErrorState.visible);
    }

    function test_missing_api_guards_and_estimate_failure() {
        const page = create(downloadsComponent, { api: null });
        wait(0);
        compare(page.devicesState, "error");
        compare(page.downloadsState, "error");
        verify(page.devicesError.indexOf("not connected") >= 0);
        verify(page.downloadsError.indexOf("not connected") >= 0);
        verify(page.unavailableCard.visible);

        const api = create(fakeApiComponent);
        api.handler = function(method, path) {
            if (method === "GET" && path === "/api/devices") return response(true, 200, { data: [{ publicId: "dev-1", name: "Laptop" }] });
            if (method === "GET" && path === "/api/downloads") return response(true, 200, { data: [] });
            if (method === "POST" && path === "/api/downloads/choices") return response(true, 200, { data: sampleChoices(false) });
            if (method === "POST" && path === "/api/downloads/estimates") {
                return response(true, 202, {
                    data: { id: "est-bad", state: "queued", estimatedBytes: null, quality: null, queuePosition: 1, progressPercent: 0, reason: null }
                });
            }
            if (method === "GET" && path === "/api/downloads/estimates/est-bad") {
                return response(true, 200, {
                    data: { id: "est-bad", state: "failed", estimatedBytes: null, quality: null, queuePosition: null, progressPercent: 0, reason: "encoder_unavailable" }
                });
            }
            return errorResponse(404, "Unexpected " + method + " " + path, "");
        };
        const realPage = create(downloadsComponent, { api: api });
        wait(0);
        realPage.videoId = "video-1";
        realPage.selectResolution("1080p");
        realPage.loadChoices();
        realPage.selectResolution("1080p");
        realPage.requestEstimate();
        wait(0);
        compare(realPage.estimateState, "pending");
        realPage.pollEstimate();
        wait(0);
        compare(realPage.estimateState, "error");
        compare(realPage.estimateErrorReason, "encoder_unavailable");
        verify(realPage.estimateError.indexOf("Encoder unavailable") >= 0);
        compare(realPage.estimatePollTimer.running, false);
    }
}
