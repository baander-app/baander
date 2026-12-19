import QtQuick
import QtTest
import Baander.Desktop.Screens

TestCase {
    id: testCase
    name: "DesktopEqualizer"
    when: windowShown
    width: 1440
    height: 900

    Component {
        id: fakeApiComponent
        QtObject {
            id: fakeApi
            property var handlers: ({})
            property var calls: []

            function clone(value) {
                if (value === undefined || value === null) return {};
                return JSON.parse(JSON.stringify(value));
            }

            function dispatch(method, path, body, query, callback) {
                const call = {
                    method: method,
                    path: path,
                    body: fakeApi.clone(body || {}),
                    query: fakeApi.clone(query || {})
                };
                fakeApi.calls = fakeApi.calls.concat([call]);
                let handler = fakeApi.handlers[method + " " + path];
                if (handler === undefined) handler = fakeApi.handlers[method];
                let response;
                if (typeof handler === "function") response = handler(path, call.body, call.query);
                else if (handler !== undefined) response = handler;
                else response = testCase.okResponse({});
                if (response === undefined || response === null) response = testCase.okResponse({});
                if (callback) callback(response);
                return fakeApi.calls.length;
            }

            function get(path, callback) { return dispatch("GET", path, {}, {}, callback); }
            function post(path, body, callback) { return dispatch("POST", path, body || {}, {}, callback); }
            function put(path, body, callback) { return dispatch("PUT", path, body || {}, {}, callback); }
            function remove(path, body, callback) { return dispatch("DELETE", path, body || {}, {}, callback); }
            function del(path, body, callback) { return dispatch("DELETE", path, body || {}, {}, callback); }
            function request(method, path, body, query, callback) {
                return dispatch(method, path, body || {}, query || {}, callback);
            }
        }
    }

    Component {
        id: fakeControllerComponent
        QtObject {
            property QtObject musicEngine: QtObject {
                property string state: "playing"
                property string errorMessage: ""
                property real position: 20
                property real duration: 240
                property bool paused: false
                property real volume: 0.8
                property int currentIndex: 0
                property var currentTrack: ({ title: "Track", artistName: "Artist", albumName: "Album", publicId: "song-1", length: 240 })
                property string outputMode: "processed"
                property bool bitPerfect: false
                property string filterGraph: "volume='0.94':eval=frame"
                property real normalizationGainDb: -2.5
                property var unavailableSettings: []
                property bool crossfadeActive: false
                property real crossfadeProgress: 0
                property int refreshCount: 0
                property int applyAudioPreferencesCount: 0
                property var appliedPayloads: []
                property int setVolumeCount: 0
                property int toggleCount: 0
                property int seekCount: 0
                property real lastSeek: -1
                property int previousCount: 0
                property int nextCount: 0
                function refreshPreferences() { refreshCount += 1 }
                function applyAudioPreferencesPayload(payload) {
                    applyAudioPreferencesCount += 1
                    appliedPayloads = appliedPayloads.concat([JSON.parse(JSON.stringify(payload || {}))])
                    return true
                }
                function setVolume(value) { setVolumeCount += 1; volume = value }
                function togglePause() { toggleCount += 1; paused = !paused }
                function seek(seconds) { seekCount += 1; lastSeek = seconds; position = seconds }
                function previous() { previousCount += 1 }
                function next() { nextCount += 1 }
            }
            property QtObject playbackQueue: QtObject {
                property var queue: [{ title: "Track", artistName: "Artist", albumName: "Album", publicId: "song-1", length: 240 }]
                property int currentIndex: 0
                property var currentTrack: queue[0]
                property string currentTitle: "Track"
                property string currentSubtitle: "Artist"
                property bool playing: true
                function togglePlaying() { playing = !playing }
                function seek(seconds) {}
                function previous() {}
                function next() {}
            }
            property QtObject lyricsModel: QtObject {
                property string songId: ""
                property string state: "ready"
                property string errorMessage: ""
                property var lines: [{ timestamp: 0, content: "First line" }, { timestamp: 20, content: "Second line" }]
                property string plainLyrics: ""
                property bool instrumental: false
                property int currentLine: 1
                property int position: 20
                property int loadCount: 0
                property int reloadCount: 0
                function load(id) { songId = id; loadCount += 1 }
                function setPosition(value) { position = value }
                function lineIndexForPosition(value) { return 1 }
                function reload() { reloadCount += 1 }
            }
            property bool playerOpen: false
        }
    }

    Component {
        id: pageComponent
        EqualizerPage {
            anchors.fill: parent
            autoLoad: true
        }
    }

    function okResponse(data, status) {
        return {
            ok: true,
            status: status || 200,
            data: data === undefined ? { data: {} } : { data: data },
            error: "",
            errorCode: "",
            errorReason: "",
            retryAfterSeconds: 0,
            networkError: 0
        };
    }

    function noContentResponse() {
        return {
            ok: true, status: 204, data: null, error: "",
            errorCode: "", errorReason: "", retryAfterSeconds: 0, networkError: 0
        };
    }

    function errorResponse(status, message, data) {
        return {
            ok: false, status: status, data: data === undefined ? null : data,
            error: message, errorCode: String(status), errorReason: "",
            retryAfterSeconds: 0, networkError: status === 0 ? 1 : 0
        };
    }

    function audioSettings(overrides) {
        const bands = [];
        const gains = [2, -1, 3, 0, -2, 1, 4, -3, 2, 1];
        for (let i = 0; i < 10; ++i) bands.push({ gain: gains[i], q: i % 2 === 0 ? 0.7 : 0.9 });
        const settings = {
            schemaVersion: 1,
            eqMode: "graphic",
            preampDb: 1.5,
            filters: [{ enabled: true, type: "peaking", frequency: 1200, gain: 3, q: 1.2 }],
            enabled: true,
            bands: bands,
            preset: "FLAT",
            visualizerMode: "spectrum",
            compressionEnabled: true,
            compressorThreshold: -30,
            compressorRatio: 4,
            compressorKnee: 20,
            compressorAttack: 5,
            compressorRelease: 200,
            masterGain: -1.5,
            normalizationEnabled: true,
            targetLufs: -18,
            stereoEnabled: true,
            stereoWidth: 1.4,
            stereoMode: "side",
            crossfeedEnabled: true,
            crossfeedPreset: "heavy",
            loudnessContourEnabled: true,
            chainOrder: ["stereo", "eq", "compressor", "crossfeed", "loudness", "masterGain"]
        };
        if (overrides) {
            for (const key in overrides) settings[key] = overrides[key];
        }
        return settings;
    }

    function baseHandlers(overrides) {
        const handlers = {
            "GET /api/user/audio-preferences/": function() {
                return testCase.okResponse({ payload: testCase.audioSettings(), version: 4 });
            },
            "GET /api/user/eq-profiles/": function() {
                return testCase.okResponse({ profiles: [] });
            },
            "GET /api/user/eq-output-assignments/": function() {
                return testCase.okResponse({ assignments: [] });
            },
            "GET /api/devices": function() {
                return testCase.okResponse([]);
            },
            "PUT /api/user/audio-preferences/": function(path, body) {
                return testCase.okResponse({ payload: body.payload, version: Number(body.version || 0) + 1 });
            }
        };
        if (overrides) {
            for (const key in overrides) handlers[key] = overrides[key];
        }
        return handlers;
    }

    function createPage(overrides) {
        const api = createTemporaryObject(fakeApiComponent, testCase.Window.window.contentItem, {
            handlers: baseHandlers(overrides)
        });
        const controller = createTemporaryObject(fakeControllerComponent, testCase.Window.window.contentItem);
        const page = createTemporaryObject(pageComponent, testCase.Window.window.contentItem, {
            api: api,
            controller: controller,
            auth: ({ authenticated: true })
        });
        wait(0);
        wait(0);
        return { api: api, controller: controller, page: page };
    }

    function findNamed(item, name) {
        if (!item) return null;
        if (item.objectName === name) return item;
        const kids = item.children;
        if (kids) {
            for (let i = 0; i < kids.length; ++i) {
                const found = findNamed(kids[i], name);
                if (found !== null) return found;
            }
        }
        if (item.contentItem && item.contentItem !== item) {
            const foundContent = findNamed(item.contentItem, name);
            if (foundContent !== null) return foundContent;
        }
        return null;
    }

    function mergeObjects(base, patch) {
        const result = {};
        for (const key in base) result[key] = base[key];
        for (const key in patch) result[key] = patch[key];
        return result;
    }

    function lastCall(api, method, path) {
        for (let i = api.calls.length - 1; i >= 0; --i) {
            const call = api.calls[i];
            if ((method === undefined || call.method === method) && (path === undefined || call.path === path)) return call;
        }
        return null;
    }

    function callsMatching(api, method, path) {
        let count = 0;
        for (let i = 0; i < api.calls.length; ++i) {
            if (api.calls[i].method === method && api.calls[i].path === path) count += 1;
        }
        return count;
    }

    function test_loads_preferences_profiles_devices_and_assignments() {
        const prefs = audioSettings();
        const profile = {
            publicId: "profile-1", name: "Headphones", icon: "headphones", deviceId: null,
            payload: prefs, isDefault: false, sortOrder: 0, version: 2,
            createdAt: "2026-12-19T10:00:00+00:00", updatedAt: "2026-12-19T10:05:00+00:00"
        };
        const assignment = {
            publicId: "assign-1", devicePublicId: "device-1", outputKey: "default",
            label: "Desk speakers", profilePublicId: "profile-1",
            createdAt: "2026-12-19T10:00:00+00:00", updatedAt: "2026-12-19T10:00:00+00:00"
        };
        const f = createPage({
            "GET /api/user/eq-profiles/": function() { return testCase.okResponse({ profiles: [profile] }); },
            "GET /api/devices": function() {
                return testCase.okResponse([{ publicId: "device-1", deviceId: "installation-1", name: "Office", lastUsedAt: null }]);
            },
            "GET /api/user/eq-output-assignments/": function() {
                return testCase.okResponse({ assignments: [assignment] });
            }
        });
        const page = f.page;
        const model = page.model;
        tryVerify(function() { return model.prefsLoaded && model.profilesLoaded && model.outputsLoaded; });
        compare(model.version, 4);
        compare(model.preampDb, 1.5);
        compare(model.bands[0].gain, 2);
        compare(model.masterGain, -1.5);
        compare(model.normalizationEnabled, true);
        compare(model.targetLufs, -18);
        compare(model.compressionEnabled, true);
        compare(model.chainOrder[0], "stereo");
        compare(model.dirty, false);
        compare(model.accountPayload !== null, true);
        compare(model.accountPayload.masterGain, -1.5);
        compare(model.accountPayload.preset, "FLAT");
        compare(model.profiles.length, 1);
        compare(model.profiles[0].name, "Headphones");
        compare(model.devices.length, 1);
        compare(model.devices[0].name, "Office");
        compare(model.assignments.length, 1);
        compare(model.assignments[0].label, "Desk speakers");
        compare(findNamed(page, "equalizerSaveButton").enabled, false);
        verify(findNamed(page, "equalizerVisualizer") !== null);
        verify(callsMatching(f.api, "GET", "/api/user/audio-preferences/") === 1);
        verify(callsMatching(f.api, "GET", "/api/user/eq-profiles/") === 1);
        verify(callsMatching(f.api, "GET", "/api/devices") === 1);
        verify(callsMatching(f.api, "GET", "/api/user/eq-output-assignments/") === 1);
    }

    function test_204_defaults_error_retry_and_missing_bridge_guard() {
        let mode = "error";
        const f = createPage({
            "GET /api/user/audio-preferences/": function() {
                return mode === "error" ? testCase.errorResponse(0, "The server cannot be reached.")
                    : testCase.noContentResponse();
            }
        });
        const page = f.page;
        const model = page.model;
        tryVerify(function() { return model.prefsError.length > 0 && !model.prefsLoading; });
        const errorState = findNamed(page, "equalizerPrefsErrorState");
        verify(errorState !== null);
        compare(errorState.visible, true);
        mode = "empty";
        errorState.retryButton.activate();
        wait(0);
        tryVerify(function() { return model.prefsLoaded && !model.prefsLoading; });
        compare(model.prefsEmpty, true);
        compare(model.version, 0);
        compare(model.bands[0].gain, 0);
        compare(model.masterGain, 0);
        compare(model.dirty, false);
        compare(findNamed(page, "equalizerPrefsErrorState").visible, false);

        // A page created without an API bridge does not call into undefined and stays usable.
        const bare = createTemporaryObject(pageComponent, testCase.Window.window.contentItem, {
            api: null, controller: null, autoLoad: true
        });
        wait(0);
        wait(0);
        compare(bare.model.prefsLoaded, true);
        compare(bare.model.prefsLoading, false);
        compare(bare.model.prefsError, "");
        compare(bare.model.profilesLoaded, true);
        compare(bare.model.outputsLoaded, true);
    }

    function test_graphic_equalizer_preset_preamp_reset_and_validation() {
        const f = createPage();
        const page = f.page;
        const model = page.model;
        tryVerify(function() { return model.prefsLoaded; });
        model.applyPreset("ROCK");
        compare(model.preset, "ROCK");
        compare(model.bands[0].gain, 4);
        compare(model.dirty, true);
        model.setBandGain(4, 1.5);
        compare(model.preset, "FLAT");
        compare(model.bands[4].gain, 1.5);
        model.setPreampDb(100);
        compare(model.preampDb, 24);
        model.setPreampDb(-100);
        compare(model.preampDb, -24);
        model.resetEq();
        compare(model.preampDb, 0);
        compare(model.bands[0].gain, 0);
        compare(model.preset, "FLAT");
        compare(model.filters.length, 0);
        compare(model.enabled, true);
        model.setEnabled(false);
        compare(model.enabled, false);
        compare(findNamed(page, "equalizerSaveButton").enabled, true);

        // Target LUFS input validation and clamp-free finite conversion.
        page.targetLufsDraft = "not-a-number";
        compare(page.commitTargetLufs(), false);
        verify(page.targetLufsError.length > 0);
        page.targetLufsDraft = "-20.5";
        compare(page.commitTargetLufs(), true);
        compare(model.targetLufs, -20.5);
        compare(page.targetLufsError, "");

        // Saving invalid settings is refused without a PUT request.
        model.bands = model.bands.slice(0, 9);
        const putBefore = callsMatching(f.api, "PUT", "/api/user/audio-preferences/");
        page.savePreferences();
        wait(0);
        verify(model.saveError.length > 0);
        compare(callsMatching(f.api, "PUT", "/api/user/audio-preferences/"), putBefore);
    }

    function test_save_preferences_put_payload_version_refresh_and_conflict() {
        const putBodies = [];
        let acceptWrite = true;
        const f = createPage({
            "PUT /api/user/audio-preferences/": function(path, body) {
                putBodies.push(body);
                if (!acceptWrite) {
                    return testCase.errorResponse(409, "Conflict", { error: { details: { currentVersion: 7 } } });
                }
                return testCase.okResponse({ payload: body.payload, version: 5 });
            }
        });
        const page = f.page;
        const model = page.model;
        tryVerify(function() { return model.prefsLoaded; });
        model.applyPreset("ROCK");
        compare(findNamed(page, "equalizerSaveButton").enabled, true);
        findNamed(page, "equalizerSaveButton").activate();
        wait(0);
        compare(putBodies.length, 1);
        compare(putBodies[0].version, 4);
        compare(putBodies[0].payload.schemaVersion, 1);
        compare(putBodies[0].payload.preset, "ROCK");
        compare(putBodies[0].payload.bands.length, 10);
        compare(putBodies[0].payload.bands[0].gain, 4);
        compare(putBodies[0].payload.visualizerMode, "spectrum");
        verify(Object.prototype.hasOwnProperty.call(putBodies[0].payload, "chainOrder"));
        verify(Object.prototype.hasOwnProperty.call(putBodies[0].payload, "compressorThreshold"));
        compare(model.version, 5);
        compare(model.dirty, false);
        compare(model.accountPayload.preset, "ROCK");
        compare(model.statusMessage.indexOf("playback updated") >= 0, true);
        compare(f.controller.musicEngine.refreshCount, 1);

        acceptWrite = false;
        model.setMasterGain(2.5);
        page.savePreferences();
        wait(0);
        verify(model.hasConflict);
        compare(model.conflictVersion, 7);
        const conflictCard = findNamed(page, "equalizerConflictCard");
        verify(conflictCard.visible);

        acceptWrite = true;
        const overwrite = findNamed(page, "equalizerOverwriteButton");
        overwrite.activate();
        wait(0);
        compare(putBodies.length, 3);
        compare(putBodies[2].version, 7);
        compare(putBodies[2].payload.masterGain, 2.5);
        compare(model.hasConflict, false);
        compare(model.version, 5);
        compare(model.dirty, false);
        compare(model.accountPayload.masterGain, 2.5);
        compare(model.accountPayload.preset, "ROCK");
        compare(f.controller.musicEngine.refreshCount, 2);
    }

    function test_parametric_filters_response_and_field_validation() {
        const f = createPage();
        const page = f.page;
        const model = page.model;
        tryVerify(function() { return model.prefsLoaded; });
        model.setPreampDb(0);
        model.setEqMode("parametric");
        compare(model.eqMode, "parametric");
        model.removeFilter(0);
        compare(model.filters.length, 0);
        verify(model.addFilter());
        compare(model.filters.length, 1);
        compare(model.filters[0].type, "peaking");
        model.updateFilter(0, { enabled: true, type: "peaking", frequency: 1000, gain: 6, q: 1.4 });
        compare(model.filters[0].frequency, 1000);
        const gainAtCenter = model.responseDb(1000, 48000);
        verify(Math.abs(gainAtCenter - 6) < 0.15);
        model.updateFilter(0, { type: "lowshelf", frequency: 100, gain: 4, q: 0.7 });
        compare(model.filters[0].type, "lowshelf");
        compare(page.applyFilterField(0, "frequency", "abc"), false);
        verify(page.filterError.length > 0);
        compare(page.applyFilterField(0, "frequency", "10"), false);
        compare(page.applyFilterField(0, "frequency", "2500"), true);
        compare(model.filters[0].frequency, 2500);
        compare(page.filterError, "");
        for (let i = 0; i < 14; ++i) verify(model.addFilter());
        compare(model.filters.length, 15);
        compare(model.addFilter(), false);
        model.removeFilter(0);
        compare(model.filters.length, 14);
        verify(findNamed(page, "equalizerParametricCurve") !== null);
    }

    function test_custom_dsp_controls_edit_chain_and_save() {
        const f = createPage();
        const page = f.page;
        const model = page.model;
        tryVerify(function() { return model.prefsLoaded; });
        compare(model.featureSupported("compressionEnabled"), true);
        compare(model.featureSupported("stereoEnabled"), true);
        compare(model.featureSupported("crossfeedEnabled"), true);
        compare(model.featureSupported("loudnessContourEnabled"), true);
        compare(model.featureSupported("chainOrder"), true);
        compare(model.featureSupported("normalizationEnabled"), true);
        compare(model.featureSupported("masterGain"), true);
        compare(findNamed(page, "equalizerCompressionSwitch").enabled, true);
        compare(findNamed(page, "equalizerStereoSwitch").enabled, true);
        compare(findNamed(page, "equalizerCrossfeedSwitch").enabled, true);
        compare(findNamed(page, "equalizerLoudnessContourSwitch").enabled, true);
        compare(findNamed(page, "equalizerNormalizationSwitch").enabled, true);
        compare(findNamed(page, "equalizerMasterGainSlider").enabled, true);
        compare(findNamed(page, "equalizerCompressorThresholdSlider").value, -30);
        compare(findNamed(page, "equalizerCompressorRatioSlider").value, 4);
        compare(findNamed(page, "equalizerCompressorKneeSlider").value, 20);
        compare(findNamed(page, "equalizerCompressorAttackSlider").value, 5);
        compare(findNamed(page, "equalizerCompressorReleaseSlider").value, 200);
        compare(findNamed(page, "equalizerStereoWidthSlider").value, 1.4);
        compare(findNamed(page, "equalizerProcessingNote").text.indexOf("full processing chain") >= 0, true);
        compare(findNamed(page, "equalizerProcessingStages").visible, true);

        findNamed(page, "equalizerChainDown-0").activate();
        wait(0);
        compare(model.chainOrder[0], "eq");
        compare(model.chainOrder[1], "stereo");
        compare(model.dirty, true);

        model.setCompressionEnabled(true);
        model.setCompressorThreshold(-18);
        model.setCompressorRatio(6);
        model.setCompressorKnee(12);
        model.setCompressorAttack(10);
        model.setCompressorRelease(300);
        model.setStereoEnabled(true);
        model.setStereoWidth(0.8);
        model.setStereoMode("normal");
        model.setCrossfeedEnabled(true);
        model.setCrossfeedPreset("light");
        model.setLoudnessContourEnabled(false);
        model.setMasterGain(3.5);
        page.savePreferences();
        wait(0);
        const call = lastCall(f.api, "PUT", "/api/user/audio-preferences/");
        compare(call.body.payload.compressionEnabled, true);
        compare(call.body.payload.compressorThreshold, -18);
        compare(call.body.payload.compressorRatio, 6);
        compare(call.body.payload.compressorKnee, 12);
        compare(call.body.payload.compressorAttack, 10);
        compare(call.body.payload.compressorRelease, 300);
        compare(call.body.payload.stereoEnabled, true);
        compare(call.body.payload.stereoWidth, 0.8);
        compare(call.body.payload.stereoMode, "normal");
        compare(call.body.payload.crossfeedEnabled, true);
        compare(call.body.payload.crossfeedPreset, "light");
        compare(call.body.payload.loudnessContourEnabled, false);
        compare(call.body.payload.chainOrder[0], "eq");
        compare(call.body.payload.chainOrder[1], "stereo");
        compare(call.body.payload.masterGain, 3.5);
        compare(call.body.payload.normalizationEnabled, true);
        compare(call.body.payload.targetLufs, -18);
    }

    function test_ab_compare_local_slots_toggle_and_apply_save() {
        const putBodies = [];
        const f = createPage({
            "PUT /api/user/audio-preferences/": function(path, body) {
                putBodies.push(body);
                return testCase.okResponse({ payload: body.payload, version: Number(body.version || 0) + 1 });
            }
        });
        const page = f.page;
        const model = page.model;
        tryVerify(function() { return model.prefsLoaded; });
        model.setMasterGain(3);
        model.captureSlot("A");
        compare(model.activeSlot, "A");
        verify(model.slotA !== null);
        compare(model.slotA.settings.masterGain, 3);
        model.setMasterGain(-4);
        model.captureSlot("B");
        compare(model.activeSlot, "B");
        compare(model.toggleCompare(), "A");
        compare(model.activeSlot, "A");
        compare(model.masterGain, 3);
        compare(model.toggleCompare(), "B");
        compare(model.masterGain, -4);
        compare(model.dirty, true);

        findNamed(page, "equalizerApplyAButton").activate();
        wait(0);
        compare(putBodies.length, 1);
        compare(putBodies[0].payload.masterGain, 3);
        compare(model.activeSlot, "A");
        compare(model.dirty, false);
        compare(f.controller.musicEngine.refreshCount, 1);
        findNamed(page, "equalizerClearCompareButton").activate();
        verify(model.slotA === null);
        verify(model.slotB === null);
        compare(model.activeSlot, "");
    }

    function test_profiles_crud_activate_and_import_export() {
        const prefs = audioSettings();
        const profileOne = {
            publicId: "profile-1", name: "Headphones", icon: "headphones", deviceId: null,
            payload: audioSettings({ masterGain: 5, compressionEnabled: false }),
            isDefault: false, sortOrder: 0, version: 2,
            createdAt: "2026-12-19T10:00:00+00:00", updatedAt: "2026-12-19T10:05:00+00:00"
        };
        const profileTwo = {
            publicId: "profile-2", name: "Default", icon: "speakers", deviceId: null,
            payload: [], isDefault: true, sortOrder: 1, version: 1,
            createdAt: "2026-12-19T10:00:00+00:00", updatedAt: "2026-12-19T10:00:00+00:00"
        };
        const postBodies = [];
        const putBodies = [];
        const putPrefs = [];
        const f = createPage({
            "GET /api/user/eq-profiles/": function() { return testCase.okResponse({ profiles: [profileOne, profileTwo] }); },
            "POST /api/user/eq-profiles/": function(path, body) {
                postBodies.push(body);
                const id = "created-" + postBodies.length;
                return testCase.okResponse({
                    publicId: id, name: body.name, icon: body.icon, deviceId: null,
                    payload: body.payload, isDefault: false, sortOrder: 2, version: 1,
                    createdAt: "2026-12-19T11:00:00+00:00", updatedAt: "2026-12-19T11:00:00+00:00"
                }, 201);
            },
            "PUT /api/user/eq-profiles/profile-1": function(path, body) {
                putBodies.push({ path: path, body: body });
                if (Object.prototype.hasOwnProperty.call(body, "payload")) {
                    return testCase.okResponse(testCase.mergeObjects(profileOne, { payload: body.payload, version: 3 }));
                }
                return testCase.okResponse(testCase.mergeObjects(profileOne, { name: body.name, icon: body.icon, version: 3 }));
            },
            "POST /api/user/eq-profiles/profile-1/activate": function() {
                return testCase.okResponse({ activeProfileId: "profile-1" });
            },
            "DELETE /api/user/eq-profiles/profile-2": function() { return testCase.okResponse({ deleted: true }); },
            "PUT /api/user/audio-preferences/": function(path, body) {
                putPrefs.push(body);
                return testCase.okResponse({ payload: body.payload, version: Number(body.version || 0) + 1 });
            }
        });
        const page = f.page;
        const model = page.model;
        tryVerify(function() { return model.prefsLoaded && model.profilesLoaded; });
        compare(model.profiles.length, 2);

        // New form validation and create.
        page.toggleCreateProfileForm();
        page.newProfileName = "   ";
        page.createProfile();
        verify(page.profileFormError.length > 0);
        compare(callsMatching(f.api, "POST", "/api/user/eq-profiles/"), 0);
        page.newProfileName = "Travel";
        page.newProfileIcon = "car";
        page.createProfile();
        wait(0);
        compare(callsMatching(f.api, "POST", "/api/user/eq-profiles/"), 1);
        compare(postBodies[0].name, "Travel");
        compare(postBodies[0].icon, "car");
        compare(postBodies[0].payload.schemaVersion, 1);
        compare(model.profiles.length, 3);
        compare(page.showCreateProfileForm, false);

        // Save current settings into a profile with baseline revision.
        model.setMasterGain(5);
        page.saveCurrentSettingsToProfile("profile-1");
        wait(0);
        compare(putBodies.length, 1);
        compare(putBodies[0].body.payload.masterGain, 5);
        compare(putBodies[0].body.baselineRevision, 2);
        compare(model.profiles[0].version, 3);

        // Edit profile details.
        page.beginEditProfile(model.profiles[0]);
        page.editProfileName = "Studio headphones";
        page.editProfileIcon = "monitor";
        page.saveProfileMetadata();
        wait(0);
        compare(putBodies.length, 2);
        compare(putBodies[1].body.name, "Studio headphones");
        compare(putBodies[1].body.icon, "monitor");
        compare(model.profiles[0].name, "Studio headphones");

        // Activate applies the profile and persists it for the Qt engine.
        page.activateProfile("profile-1");
        wait(0);
        compare(callsMatching(f.api, "POST", "/api/user/eq-profiles/profile-1/activate"), 1);
        compare(model.activeProfileId, "profile-1");
        compare(model.masterGain, 5);
        compare(model.dirty, false);
        compare(putPrefs.length, 0);
        compare(model.accountPayload.masterGain, -1.5);
        compare(f.controller.musicEngine.applyAudioPreferencesCount, 1);
        compare(f.controller.musicEngine.appliedPayloads[0].masterGain, 5);
        compare(f.controller.musicEngine.refreshCount, 0);

        page.useAccountSettings();
        wait(0);
        compare(model.activeProfileId, "");
        compare(model.masterGain, -1.5);
        compare(model.dirty, false);
        compare(putPrefs.length, 0);
        compare(model.accountPayload.masterGain, -1.5);
        compare(f.controller.musicEngine.applyAudioPreferencesCount, 2);
        compare(f.controller.musicEngine.appliedPayloads[1].masterGain, -1.5);

        // Default profile cannot be deleted through the action; plain delete call works for others.
        tryVerify(function() { return findNamed(page, "equalizerProfileDelete-1") !== null; });
        compare(findNamed(page, "equalizerProfileDelete-1").enabled, false);
        page.requestDeleteProfile("profile-2");
        compare(page.deleteProfileDialogOpen, true);
        page.cancelDeleteProfile();
        compare(page.deleteProfileDialogOpen, false);
        page.deleteProfile("profile-2");
        wait(0);
        compare(callsMatching(f.api, "DELETE", "/api/user/eq-profiles/profile-2"), 1);
        compare(model.profiles.length, 2);

        // Import Bånder JSON.
        const documentText = JSON.stringify({
            format: "baander-eq-profile", schemaVersion: 1, name: "Imported HP", icon: "headphones",
            settings: audioSettings({ eqMode: "parametric", preampDb: -2, filters: [{ enabled: true, type: "peaking", frequency: 1800, gain: -4, q: 2 }] })
        });
        page.openImportDialog();
        page.importProfileText = documentText;
        page.importProfile();
        wait(0);
        compare(callsMatching(f.api, "POST", "/api/user/eq-profiles/"), 2);
        compare(postBodies[1].name, "Imported HP");
        compare(postBodies[1].icon, "headphones");
        compare(postBodies[1].payload.eqMode, "parametric");
        compare(page.importDialogOpen, false);

        // Import Equalizer APO text and rejection of malformed input.
        const parsed = page.model.parseImportText("Preamp: -3 dB\nFilter 1: ON PK Fc 1000 Hz Gain 4 dB Q 1.2\n", "APO");
        compare(parsed.name, "APO");
        compare(parsed.icon, "custom");
        compare(parsed.payload.eqMode, "parametric");
        compare(parsed.payload.preampDb, -3);
        compare(parsed.payload.filters.length, 1);
        compare(parsed.payload.filters[0].type, "peaking");
        page.importProfileText = "not a profile";
        page.importProfile();
        wait(0);
        verify(page.importProfileError.length > 0);
        compare(callsMatching(f.api, "POST", "/api/user/eq-profiles/"), 2);

        // Export Bånder JSON and APO correction, including unsupported format errors.
        const baanderDoc = JSON.parse(page.model.exportBaanderProfile(model.profiles[0]));
        compare(baanderDoc.format, "baander-eq-profile");
        compare(baanderDoc.name, "Studio headphones");
        compare(baanderDoc.settings.schemaVersion, 1);
        const apo = page.model.exportApoCorrection(model.profiles[2]);
        verify(apo.indexOf("Preamp:") >= 0);
        verify(apo.indexOf("Filter 1: ON PK") >= 0);
        page.openExportDialog("profile-1", "baander");
        compare(page.exportDialogOpen, true);
        verify(page.exportText.indexOf("baander-eq-profile") >= 0);
        page.setExportFormat("apo");
        verify(page.exportError.indexOf("parametric") >= 0);
        verify(page.exportText.length === 0);
        page.closeExportDialog();
        compare(page.exportDialogOpen, false);
        compare(model.accountPayload.masterGain, -1.5);
        compare(f.controller.musicEngine.applyAudioPreferencesCount, 2);
        compare(putPrefs.length, 0);
    }

    function test_profile_activation_and_use_account_are_local_without_account_put() {
        const accountSettings = audioSettings({ masterGain: -2, preset: "FLAT" });
        const profile = {
            publicId: "profile-local", name: "Local profile", icon: "car", deviceId: null,
            payload: audioSettings({ masterGain: 7, preset: "BASS" }),
            isDefault: false, sortOrder: 0, version: 1,
            createdAt: "2026-12-19T10:00:00+00:00", updatedAt: "2026-12-19T10:00:00+00:00"
        };
        let activateCount = 0;
        let accountPutCount = 0;
        const f = createPage({
            "GET /api/user/audio-preferences/": function() {
                return testCase.okResponse({ payload: accountSettings, version: 3 });
            },
            "GET /api/user/eq-profiles/": function() {
                return testCase.okResponse({ profiles: [profile] });
            },
            "POST /api/user/eq-profiles/profile-local/activate": function() {
                activateCount += 1;
                return testCase.okResponse({ activeProfileId: "profile-local" });
            },
            "PUT /api/user/audio-preferences/": function() {
                accountPutCount += 1;
                return testCase.errorResponse(500, "The account preferences must not be overwritten.");
            },
            "PUT /api/user/eq-profiles/profile-local": function(path, body) {
                return testCase.okResponse(testCase.mergeObjects(profile, {
                    name: body.name !== undefined ? body.name : profile.name,
                    icon: body.icon !== undefined ? body.icon : profile.icon,
                    version: 2
                }));
            },
            "POST /api/user/eq-profiles/": function(path, body) {
                return testCase.okResponse({
                    publicId: "imported-1", name: body.name, icon: body.icon, deviceId: null,
                    payload: body.payload, isDefault: false, sortOrder: 1, version: 1,
                    createdAt: "", updatedAt: ""
                }, 201);
            }
        });
        const page = f.page;
        const model = page.model;
        const engine = f.controller.musicEngine;
        tryVerify(function() { return model.prefsLoaded && model.profilesLoaded; });
        compare(model.accountPayload.masterGain, -2);
        compare(model.accountPayload.preset, "FLAT");

        // Profile metadata, import and export never touch account preferences or playback.
        page.beginEditProfile(model.profiles[0]);
        page.editProfileName = "Renamed locally";
        page.editProfileIcon = "tv";
        page.saveProfileMetadata();
        wait(0);
        compare(model.profiles[0].name, "Renamed locally");
        compare(model.accountPayload.masterGain, -2);
        compare(engine.applyAudioPreferencesCount, 0);
        compare(accountPutCount, 0);

        page.openImportDialog();
        page.importProfileText = JSON.stringify({
            format: "baander-eq-profile", schemaVersion: 1, name: "Imported locally", icon: "monitor",
            settings: audioSettings({ masterGain: 4, preset: "JAZZ" })
        });
        page.importProfile();
        wait(0);
        compare(model.profiles.length, 2);
        compare(model.accountPayload.masterGain, -2);
        compare(engine.applyAudioPreferencesCount, 0);
        compare(accountPutCount, 0);

        page.openExportDialog("profile-local", "baander");
        verify(page.exportText.indexOf("baander-eq-profile") >= 0);
        page.closeExportDialog();
        compare(model.accountPayload.masterGain, -2);
        compare(engine.applyAudioPreferencesCount, 0);
        compare(accountPutCount, 0);

        // Activation validates with the server, applies locally to the editor and engine,
        // and leaves the remembered account payload and server preferences untouched.
        page.activateProfile("profile-local");
        wait(0);
        compare(activateCount, 1);
        compare(accountPutCount, 0);
        compare(model.activeProfileId, "profile-local");
        compare(model.masterGain, 7);
        compare(model.preset, "BASS");
        compare(model.dirty, false);
        compare(model.accountPayload.masterGain, -2);
        compare(model.accountPayload.preset, "FLAT");
        compare(engine.applyAudioPreferencesCount, 1);
        compare(engine.appliedPayloads[0].masterGain, 7);
        compare(engine.appliedPayloads[0].preset, "BASS");
        compare(engine.refreshCount, 0);

        // Editing and applying while a profile is active stays local and never overwrites account preferences.
        model.setMasterGain(9);
        compare(model.dirty, true);
        page.savePreferences();
        wait(0);
        compare(accountPutCount, 0);
        compare(model.activeProfileId, "profile-local");
        compare(model.dirty, false);
        compare(model.accountPayload.masterGain, -2);
        compare(engine.applyAudioPreferencesCount, 2);
        compare(engine.appliedPayloads[1].masterGain, 9);
        compare(engine.refreshCount, 0);

        model.setMasterGain(10);
        compare(model.dirty, true);
        page.useAccountSettings();
        wait(0);
        compare(model.activeProfileId, "");
        compare(model.masterGain, -2);
        compare(model.preset, "FLAT");
        compare(model.dirty, false);
        compare(model.accountPayload.masterGain, -2);
        compare(accountPutCount, 0);
        compare(engine.applyAudioPreferencesCount, 3);
        compare(engine.appliedPayloads[2].masterGain, -2);
        compare(engine.appliedPayloads[2].preset, "FLAT");
        compare(engine.refreshCount, 0);
    }

    function test_output_assignments_crud_errors_and_empty_states() {
        const profile = {
            publicId: "profile-1", name: "Headphones", icon: "headphones", payload: audioSettings(),
            isDefault: false, sortOrder: 0, version: 1, createdAt: "", updatedAt: ""
        };
        const postBodies = [];
        const putBodies = [];
        let listAssignments = [{
            publicId: "assign-1", devicePublicId: "device-1", outputKey: "default",
            label: "Headphones", profilePublicId: "profile-1", createdAt: "", updatedAt: ""
        }];
        let failOutputs = false;
        const f = createPage({
            "GET /api/user/eq-profiles/": function() { return testCase.okResponse({ profiles: [profile] }); },
            "GET /api/devices": function() {
                return testCase.okResponse([{ publicId: "device-1", deviceId: "installation-1", name: "Office", lastUsedAt: null }]);
            },
            "GET /api/user/eq-output-assignments/": function() {
                if (failOutputs) return testCase.errorResponse(503, "Output assignments unavailable.");
                return testCase.okResponse({ assignments: listAssignments });
            },
            "POST /api/user/eq-output-assignments/": function(path, body) {
                postBodies.push(body);
                const saved = {
                    publicId: "assign-new", devicePublicId: body.devicePublicId, outputKey: body.outputKey,
                    label: body.label, profilePublicId: body.profilePublicId, createdAt: "", updatedAt: ""
                };
                listAssignments = listAssignments.concat([saved]);
                return testCase.okResponse(saved, 201);
            },
            "PUT /api/user/eq-output-assignments/assign-1": function(path, body) {
                putBodies.push(body);
                return testCase.okResponse({
                    publicId: "assign-1", devicePublicId: "device-1", outputKey: body.outputKey || "default",
                    label: body.label, profilePublicId: body.profilePublicId, createdAt: "", updatedAt: ""
                });
            },
            "DELETE /api/user/eq-output-assignments/assign-1": function() {
                return testCase.okResponse({ deleted: true });
            }
        });
        const page = f.page;
        const model = page.model;
        tryVerify(function() { return model.prefsLoaded && model.profilesLoaded && model.outputsLoaded; });
        compare(model.devices.length, 1);
        compare(model.assignments.length, 1);
        compare(findNamed(page, "equalizerAssignmentsEmpty").visible, false);

        page.outputFormDeviceId = "device-1";
        page.outputFormOutputKey = "output:desk";
        page.outputFormLabel = "";
        page.outputFormProfileId = "profile-1";
        page.assignOutput();
        verify(page.outputError.indexOf("Output name") >= 0);
        compare(postBodies.length, 0);

        page.outputFormLabel = "Desk speakers";
        page.assignOutput();
        wait(0);
        compare(postBodies.length, 1);
        compare(postBodies[0].devicePublicId, "device-1");
        compare(postBodies[0].outputKey, "output:desk");
        compare(postBodies[0].label, "Desk speakers");
        compare(postBodies[0].profilePublicId, "profile-1");
        compare(model.assignments.length, 2);
        verify(model.outputsStatus.indexOf("saved") >= 0);

        page.editOutputAssignment(model.assignments[0]);
        compare(page.outputEditingId, "assign-1");
        compare(page.outputFormOutputKey, "default");
        page.outputFormLabel = "Renamed speakers";
        page.assignOutput();
        wait(0);
        compare(putBodies.length, 1);
        compare(putBodies[0].label, "Renamed speakers");
        compare(putBodies[0].profilePublicId, "profile-1");
        verify(!Object.prototype.hasOwnProperty.call(putBodies[0], "devicePublicId"));
        compare(model.assignments[0].label, "Renamed speakers");

        page.deleteOutputAssignment("assign-1");
        wait(0);
        compare(callsMatching(f.api, "DELETE", "/api/user/eq-output-assignments/assign-1"), 1);
        compare(model.assignments.length, 1);
        verify(model.outputsStatus.indexOf("removed") >= 0);

        // Empty state appears when the account has no assignments.
        const empty = createPage({
            "GET /api/user/eq-output-assignments/": function() { return testCase.okResponse({ assignments: [] }); }
        });
        tryVerify(function() { return empty.page.model.outputsLoaded; });
        compare(findNamed(empty.page, "equalizerAssignmentsEmpty").visible, true);
        // Failure state with retry.
        failOutputs = true;
        page.loadOutputs();
        wait(0);
        tryVerify(function() { return model.outputsError.length > 0 && !model.outputsLoading; });
        failOutputs = false;
        findNamed(page, "equalizerOutputsErrorState").retryButton.activate();
        wait(0);
        tryVerify(function() { return model.outputsError.length === 0 && model.outputsLoaded; });
    }

    function test_visualizer_modes_and_explicit_no_fft_limitation() {
        const f = createPage();
        const page = f.page;
        const model = page.model;
        tryVerify(function() { return model.prefsLoaded; });
        const visualizer = findNamed(page, "equalizerVisualizer");
        verify(visualizer !== null);
        compare(visualizer.liveAudioAnalysisAvailable, false);
        compare(model.visualizerModes.length, 7);
        compare(visualizer.activeMode, "spectrum");
        verify(visualizer.limitationText.indexOf("no FFT") >= 0 || visualizer.limitationText.indexOf("FFT") >= 0);
        verify(visualizer.limitationText.toLowerCase().indexOf("unavailable") >= 0);

        findNamed(page, "equalizerVisualizerMode-spectrogram").activate();
        wait(0);
        compare(model.visualizerMode, "spectrogram");
        compare(visualizer.activeMode, "spectrogram");
        verify(visualizer.limitationText.toLowerCase().indexOf("unavailable") >= 0);
        compare(model.dirty, true);

        findNamed(page, "equalizerVisualizerMode-meters").activate();
        wait(0);
        compare(visualizer.modeSummary.indexOf("live levels unavailable") >= 0, true);
        findNamed(page, "equalizerVisualizerMode-phase").activate();
        wait(0);
        compare(visualizer.modeSummary.indexOf("Stereo samples unavailable") >= 0, true);
        findNamed(page, "equalizerVisualizerMode-circular").activate();
        wait(0);
        verify(visualizer.modeSummary.indexOf("Configured response") >= 0);
        findNamed(page, "equalizerVisualizerMode-particles").activate();
        wait(0);
        verify(visualizer.modeSummary.toLowerCase().indexOf("ambient") >= 0);
        // The visualizer limitation is rendered as visible text.
        const limitation = findNamed(page, "equalizerVisualizerLimitation");
        verify(limitation.text.length > 0);
    }
}
