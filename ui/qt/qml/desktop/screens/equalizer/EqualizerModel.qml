import QtQuick

/**
 * State, validation and exchange logic for the desktop equalizer screen. Audio preference
 * values mirror the server contract (`/api/user/audio-preferences/`); the controlled QML
 * properties drive both the editor bindings and the visualizer response preview.
 */
QtObject {
    id: root

    // Static vocabulary shared with the web equalizer.
    readonly property var bandFrequencies: [31.5, 63, 125, 250, 500, 1000, 2000, 4000, 8000, 16000]
    readonly property var bandLabels: ["31.5", "63", "125", "250", "500", "1K", "2K", "4K", "8K", "16K"]
    readonly property var presetNames: ["FLAT", "ROCK", "POP", "JAZZ", "CLASSICAL", "BASS", "TREBLE", "VOCAL", "LOUDNESS"]
    readonly property var presets: ({
        FLAT: [0, 0, 0, 0, 0, 0, 0, 0, 0, 0],
        ROCK: [4, 3, 1, -1, -2, 0, 1, 3, 4, 4],
        POP: [-1, 1, 3, 4, 3, 0, -1, -1, 1, 2],
        JAZZ: [3, 2, 0, 2, -2, -2, 0, 1, 3, 3],
        CLASSICAL: [4, 3, 2, 1, -1, -1, 0, 2, 3, 4],
        BASS: [6, 5, 4, 2, 0, -1, -2, -2, -1, 0],
        TREBLE: [0, -1, -2, -1, 0, 1, 3, 4, 5, 6],
        VOCAL: [-2, -1, 0, 2, 4, 4, 2, 0, -1, -2],
        LOUDNESS: [6, 5, 4, 2, 0, -1, -2, -3, -4, -5]
    })
    readonly property var profileIcons: ["headphones", "speakers", "hifi-speaker", "wireless-speaker", "car", "tv", "monitor", "custom"]
    readonly property var profileIconLabels: ({
        headphones: "HP",
        speakers: "SPK",
        "hifi-speaker": "HiFi",
        "wireless-speaker": "Wifi",
        car: "Car",
        tv: "TV",
        monitor: "Mon",
        custom: "..."
    })
    readonly property var filterTypes: ["peaking", "lowshelf", "highshelf"]
    readonly property var visualizerModes: [
        { value: "spectrum", label: "Spectrum" },
        { value: "meters", label: "Meters" },
        { value: "phase", label: "Phase" },
        { value: "enhanced-spectrum", label: "Enhanced" },
        { value: "circular", label: "Circular" },
        { value: "spectrogram", label: "Spectrogram" },
        { value: "particles", label: "Particles" }
    ]
    readonly property var defaultChainOrder: ["eq", "compressor", "stereo", "crossfeed", "loudness", "masterGain"]
    readonly property var chainLabels: ({
        eq: "EQ",
        compressor: "Compressor",
        stereo: "Stereo width",
        crossfeed: "Crossfeed",
        loudness: "Loudness contour",
        masterGain: "Master gain / normalization"
    })
    readonly property var loudnessPresets: [
        { name: "Quiet", value: -23 },
        { name: "Relaxed", value: -18 },
        { name: "Balanced", value: -16 },
        { name: "Louder", value: -14 }
    ]
    // Every processing stage has a lavfi implementation in MusicEngine.
    readonly property var unsupportedFeatures: []
    readonly property var legacyKeys: [
        "enabled", "bands", "preset", "visualizerMode", "compressionEnabled",
        "compressorThreshold", "compressorRatio", "compressorKnee", "compressorAttack",
        "compressorRelease", "masterGain", "normalizationEnabled", "targetLufs",
        "stereoEnabled", "stereoWidth", "stereoMode", "crossfeedEnabled",
        "crossfeedPreset", "loudnessContourEnabled", "chainOrder"
    ]
    readonly property var sampleRate: 48000
    readonly property int maxFilters: 15

    // Audio preference state.
    property bool prefsLoading: false
    property bool prefsLoaded: false
    property bool prefsEmpty: false
    property string prefsError: ""
    property string saveError: ""
    property bool saving: false
    property bool dirty: false
    property int version: 0
    property bool hasConflict: false
    property int conflictVersion: 0
    property string statusMessage: ""
    property var accountPayload: null

    property bool enabled: true
    property string eqMode: "graphic"
    property real preampDb: 0
    property var filters: []
    property var bands: flatBands()
    property string preset: "FLAT"
    property string visualizerMode: "spectrum"
    property bool compressionEnabled: false
    property real compressorThreshold: -24
    property real compressorRatio: 3
    property real compressorKnee: 30
    property real compressorAttack: 3
    property real compressorRelease: 250
    property real masterGain: 0
    property bool normalizationEnabled: false
    property real targetLufs: -14
    property bool stereoEnabled: false
    property real stereoWidth: 1
    property string stereoMode: "normal"
    property bool crossfeedEnabled: false
    property string crossfeedPreset: "normal"
    property bool loudnessContourEnabled: false
    property var chainOrder: ["eq", "compressor", "stereo", "crossfeed", "loudness", "masterGain"]

    // Named profile state.
    property var profiles: []
    property bool profilesLoading: false
    property bool profilesLoaded: false
    property string profilesError: ""
    property string profilesStatus: ""
    property bool profilesBusy: false
    property string activeProfileId: ""

    // Audio system output profile assignment state.
    property var devices: []
    property var assignments: []
    property bool outputsLoading: false
    property bool outputsLoaded: false
    property string outputsError: ""
    property string outputsStatus: ""
    property bool outputsBusy: false

    // Local A/B comparison snapshots.
    property var slotA: null
    property var slotB: null
    property string activeSlot: ""

    function hasOwn(object, key) {
        return object !== null && object !== undefined && Object.prototype.hasOwnProperty.call(object, key);
    }

    function isObject(value) {
        return value !== null && typeof value === "object" && !Array.isArray(value);
    }

    function clone(value) {
        if (value === null || value === undefined) return value;
        return JSON.parse(JSON.stringify(value));
    }

    function flatBands() {
        const result = [];
        for (let i = 0; i < 10; ++i) result.push({ gain: 0, q: 0.7 });
        return result;
    }

    function defaultSettings() {
        return {
            schemaVersion: 1,
            eqMode: "graphic",
            preampDb: 0,
            filters: [],
            enabled: true,
            bands: flatBands(),
            preset: "FLAT",
            visualizerMode: "spectrum",
            compressionEnabled: false,
            compressorThreshold: -24,
            compressorRatio: 3,
            compressorKnee: 30,
            compressorAttack: 3,
            compressorRelease: 250,
            masterGain: 0,
            normalizationEnabled: false,
            targetLufs: -14,
            stereoEnabled: false,
            stereoWidth: 1,
            stereoMode: "normal",
            crossfeedEnabled: false,
            crossfeedPreset: "normal",
            loudnessContourEnabled: false,
            chainOrder: defaultChainOrder.slice()
        };
    }

    function finiteNumber(value, fallback) {
        return typeof value === "number" && isFinite(value) ? value : fallback;
    }

    function clamped(value, min, max, fallback) {
        const number = finiteNumber(value, fallback);
        return Math.max(min, Math.min(max, number));
    }

    function boolValue(value, fallback) {
        return typeof value === "boolean" ? value : fallback;
    }

    function choiceValue(value, choices, fallback) {
        return typeof value === "string" && choices.indexOf(value) >= 0 ? value : fallback;
    }

    function normalizeBands(raw, fallback) {
        if (!Array.isArray(raw) || raw.length !== 10) {
            return fallback ? clone(fallback) : flatBands();
        }
        const result = [];
        for (let i = 0; i < 10; ++i) {
            const entry = raw[i];
            if (isObject(entry)) {
                result.push({
                    gain: clamped(entry.gain, -12, 12, 0),
                    q: clamped(entry.q, 0.1, 10, 0.7)
                });
            } else if (typeof entry === "number" && isFinite(entry)) {
                result.push({ gain: Math.max(-12, Math.min(12, entry)), q: 0.7 });
            } else {
                result.push({ gain: 0, q: 0.7 });
            }
        }
        return result;
    }

    function normalizeFilters(raw) {
        if (!Array.isArray(raw)) return [];
        const result = [];
        for (let i = 0; i < raw.length && result.length < root.maxFilters; ++i) {
            const entry = raw[i];
            if (!isObject(entry)) continue;
            result.push({
                enabled: boolValue(entry.enabled, true),
                type: choiceValue(entry.type, root.filterTypes, "peaking"),
                frequency: clamped(entry.frequency, 20, 20000, 1000),
                gain: clamped(entry.gain, -24, 24, 0),
                q: clamped(entry.q, 0.1, 20, 0.7)
            });
        }
        return result;
    }

    function normalizeChain(raw, fallback) {
        if (!Array.isArray(raw) || raw.length !== root.defaultChainOrder.length) {
            return fallback ? fallback.slice() : root.defaultChainOrder.slice();
        }
        const seen = {};
        const result = [];
        for (let i = 0; i < raw.length; ++i) {
            const module = raw[i];
            if (root.defaultChainOrder.indexOf(module) < 0 || seen[module] === true) {
                return fallback ? fallback.slice() : root.defaultChainOrder.slice();
            }
            seen[module] = true;
            result.push(module);
        }
        return result;
    }

    function normalizePayload(payload, base) {
        const out = base ? clone(base) : defaultSettings();
        if (!isObject(payload)) return out;
        out.enabled = boolValue(payload.enabled, out.enabled);
        out.eqMode = choiceValue(payload.eqMode, ["graphic", "parametric"], out.eqMode);
        out.preampDb = clamped(payload.preampDb, -24, 24, out.preampDb);
        if (root.hasOwn(payload, "filters")) out.filters = normalizeFilters(payload.filters);
        if (root.hasOwn(payload, "bands")) out.bands = normalizeBands(payload.bands, out.bands);
        out.preset = choiceValue(payload.preset, root.presetNames, out.preset);
        out.visualizerMode = choiceValue(payload.visualizerMode,
            root.visualizerModes.map(function(entry) { return entry.value; }), out.visualizerMode);
        out.compressionEnabled = boolValue(payload.compressionEnabled, out.compressionEnabled);
        out.compressorThreshold = clamped(payload.compressorThreshold, -50, 0, out.compressorThreshold);
        out.compressorRatio = clamped(payload.compressorRatio, 1, 20, out.compressorRatio);
        out.compressorKnee = clamped(payload.compressorKnee, 0, 40, out.compressorKnee);
        out.compressorAttack = clamped(payload.compressorAttack, 0.1, 100, out.compressorAttack);
        out.compressorRelease = clamped(payload.compressorRelease, 10, 1000, out.compressorRelease);
        out.masterGain = clamped(payload.masterGain, -12, 12, out.masterGain);
        out.normalizationEnabled = boolValue(payload.normalizationEnabled, out.normalizationEnabled);
        out.targetLufs = finiteNumber(payload.targetLufs, out.targetLufs);
        out.stereoEnabled = boolValue(payload.stereoEnabled, out.stereoEnabled);
        out.stereoWidth = clamped(payload.stereoWidth, 0, 2, out.stereoWidth);
        out.stereoMode = choiceValue(payload.stereoMode, ["normal", "mid", "side"], out.stereoMode);
        out.crossfeedEnabled = boolValue(payload.crossfeedEnabled, out.crossfeedEnabled);
        out.crossfeedPreset = choiceValue(payload.crossfeedPreset, ["light", "normal", "heavy"], out.crossfeedPreset);
        out.loudnessContourEnabled = boolValue(payload.loudnessContourEnabled, out.loudnessContourEnabled);
        if (root.hasOwn(payload, "chainOrder")) out.chainOrder = normalizeChain(payload.chainOrder, out.chainOrder);
        return out;
    }

    function applySettings(settings) {
        const next = root.normalizePayload(settings, root.defaultSettings());
        root.enabled = next.enabled;
        root.eqMode = next.eqMode;
        root.preampDb = next.preampDb;
        root.filters = clone(next.filters);
        root.bands = clone(next.bands);
        root.preset = next.preset;
        root.visualizerMode = next.visualizerMode;
        root.compressionEnabled = next.compressionEnabled;
        root.compressorThreshold = next.compressorThreshold;
        root.compressorRatio = next.compressorRatio;
        root.compressorKnee = next.compressorKnee;
        root.compressorAttack = next.compressorAttack;
        root.compressorRelease = next.compressorRelease;
        root.masterGain = next.masterGain;
        root.normalizationEnabled = next.normalizationEnabled;
        root.targetLufs = next.targetLufs;
        root.stereoEnabled = next.stereoEnabled;
        root.stereoWidth = next.stereoWidth;
        root.stereoMode = next.stereoMode;
        root.crossfeedEnabled = next.crossfeedEnabled;
        root.crossfeedPreset = next.crossfeedPreset;
        root.loudnessContourEnabled = next.loudnessContourEnabled;
        root.chainOrder = clone(next.chainOrder);
    }

    function capturePayload() {
        return {
            schemaVersion: 1,
            eqMode: root.eqMode,
            preampDb: root.preampDb,
            filters: root.filters.map(function(filter) { return clone(filter); }),
            enabled: root.enabled,
            bands: root.bands.map(function(band) { return clone(band); }),
            preset: root.preset,
            visualizerMode: root.visualizerMode,
            compressionEnabled: root.compressionEnabled,
            compressorThreshold: root.compressorThreshold,
            compressorRatio: root.compressorRatio,
            compressorKnee: root.compressorKnee,
            compressorAttack: root.compressorAttack,
            compressorRelease: root.compressorRelease,
            masterGain: root.masterGain,
            normalizationEnabled: root.normalizationEnabled,
            targetLufs: root.targetLufs,
            stereoEnabled: root.stereoEnabled,
            stereoWidth: root.stereoWidth,
            stereoMode: root.stereoMode,
            crossfeedEnabled: root.crossfeedEnabled,
            crossfeedPreset: root.crossfeedPreset,
            loudnessContourEnabled: root.loudnessContourEnabled,
            chainOrder: root.chainOrder.slice()
        };
    }

    function rememberAccountSettings() {
        root.accountPayload = clone(root.capturePayload());
    }

    function restoreAccountSettings() {
        if (root.accountPayload === null || root.accountPayload === undefined) return false;
        root.applySettings(root.normalizePayload(root.accountPayload, root.defaultSettings()));
        return true;
    }

    function markDirty() {
        root.dirty = true;
        root.saveError = "";
        root.statusMessage = "";
    }

    /** Returns a readable validation message, or an empty string when valid. */
    function validatePayload(payload) {
        if (!root.isObject(payload)) return "Audio settings must be an object.";
        if (payload.schemaVersion !== 1) return "Unsupported audio settings version.";
        if (["graphic", "parametric"].indexOf(payload.eqMode) < 0) return "Invalid equalizer mode.";
        if (typeof payload.preampDb !== "number" || !isFinite(payload.preampDb)
                || payload.preampDb < -24 || payload.preampDb > 24) return "Preamp must be between -24 and 24 dB.";
        if (!Array.isArray(payload.bands) || payload.bands.length !== 10) return "Exactly 10 graphic EQ bands are required.";
        for (let i = 0; i < payload.bands.length; ++i) {
            const band = payload.bands[i];
            if (!root.isObject(band)
                    || typeof band.gain !== "number" || !isFinite(band.gain) || band.gain < -12 || band.gain > 12
                    || typeof band.q !== "number" || !isFinite(band.q) || band.q < 0.1 || band.q > 10) {
                return "Band " + (i + 1) + " must use gain -12–12 dB and Q 0.1–10.";
            }
        }
        if (!Array.isArray(payload.filters) || payload.filters.length > root.maxFilters) {
            return "At most 15 parametric filters are supported.";
        }
        for (let i = 0; i < payload.filters.length; ++i) {
            const filter = payload.filters[i];
            if (!root.isObject(filter)
                    || typeof filter.enabled !== "boolean"
                    || root.filterTypes.indexOf(filter.type) < 0
                    || typeof filter.frequency !== "number" || !isFinite(filter.frequency)
                    || filter.frequency < 20 || filter.frequency > 20000
                    || typeof filter.gain !== "number" || !isFinite(filter.gain)
                    || filter.gain < -24 || filter.gain > 24
                    || typeof filter.q !== "number" || !isFinite(filter.q)
                    || filter.q < 0.1 || filter.q > 20) {
                return "Filter " + (i + 1) + " has an invalid type, frequency, gain or Q.";
            }
        }
        if (typeof payload.enabled !== "boolean") return "EQ enabled must be true or false.";
        if (root.presetNames.indexOf(payload.preset) < 0) return "Invalid EQ preset.";
        const modeValues = root.visualizerModes.map(function(entry) { return entry.value; });
        if (modeValues.indexOf(payload.visualizerMode) < 0) return "Invalid visualizer mode.";
        if (typeof payload.compressionEnabled !== "boolean"
                || typeof payload.stereoEnabled !== "boolean"
                || typeof payload.crossfeedEnabled !== "boolean"
                || typeof payload.loudnessContourEnabled !== "boolean"
                || typeof payload.normalizationEnabled !== "boolean") return "Processing switches must be true or false.";
        if (typeof payload.compressorThreshold !== "number" || !isFinite(payload.compressorThreshold)
                || payload.compressorThreshold < -50 || payload.compressorThreshold > 0) return "Compressor threshold must be between -50 and 0 dB.";
        if (typeof payload.compressorRatio !== "number" || !isFinite(payload.compressorRatio)
                || payload.compressorRatio < 1 || payload.compressorRatio > 20) return "Compressor ratio must be between 1 and 20.";
        if (typeof payload.compressorKnee !== "number" || !isFinite(payload.compressorKnee)
                || payload.compressorKnee < 0 || payload.compressorKnee > 40) return "Compressor knee must be between 0 and 40 dB.";
        if (typeof payload.compressorAttack !== "number" || !isFinite(payload.compressorAttack)
                || payload.compressorAttack < 0.1 || payload.compressorAttack > 100) return "Compressor attack must be between 0.1 and 100 ms.";
        if (typeof payload.compressorRelease !== "number" || !isFinite(payload.compressorRelease)
                || payload.compressorRelease < 10 || payload.compressorRelease > 1000) return "Compressor release must be between 10 and 1000 ms.";
        if (typeof payload.masterGain !== "number" || !isFinite(payload.masterGain)
                || payload.masterGain < -12 || payload.masterGain > 12) return "Master gain must be between -12 and 12 dB.";
        if (typeof payload.targetLufs !== "number" || !isFinite(payload.targetLufs)) return "Enter a finite loudness target in LUFS.";
        if (typeof payload.stereoWidth !== "number" || !isFinite(payload.stereoWidth)
                || payload.stereoWidth < 0 || payload.stereoWidth > 2) return "Stereo width must be between 0 and 2.";
        if (["normal", "mid", "side"].indexOf(payload.stereoMode) < 0) return "Invalid stereo mode.";
        if (["light", "normal", "heavy"].indexOf(payload.crossfeedPreset) < 0) return "Invalid crossfeed preset.";
        if (!Array.isArray(payload.chainOrder) || payload.chainOrder.length !== root.defaultChainOrder.length) {
            return "Processing chain order must contain every stage once.";
        }
        const seen = {};
        for (let i = 0; i < payload.chainOrder.length; ++i) {
            const module = payload.chainOrder[i];
            if (root.defaultChainOrder.indexOf(module) < 0 || seen[module] === true) {
                return "Processing chain order must contain every stage once.";
            }
            seen[module] = true;
        }
        return "";
    }

    function featureSupported(feature) {
        return root.unsupportedFeatures.indexOf(feature) < 0;
    }

    function setEqMode(mode) {
        if (mode !== "graphic" && mode !== "parametric") return;
        if (root.eqMode === mode) return;
        root.eqMode = mode;
        root.markDirty();
    }

    function setEnabled(value) {
        const next = !!value;
        if (root.enabled === next) return;
        root.enabled = next;
        root.markDirty();
    }

    function setPreampDb(value) {
        const next = Math.max(-24, Math.min(24, Number(value)));
        if (!isFinite(next) || root.preampDb === next) return;
        root.preampDb = next;
        root.markDirty();
    }

    function setBandGain(index, gain) {
        if (index < 0 || index >= root.bands.length) return;
        const nextGain = Math.max(-12, Math.min(12, Number(gain)));
        if (!isFinite(nextGain)) return;
        const copy = root.bands.map(function(band) { return clone(band); });
        if (copy[index].gain === nextGain && root.preset === "FLAT") return;
        copy[index].gain = nextGain;
        root.bands = copy;
        root.preset = "FLAT";
        root.markDirty();
    }

    function setBandQ(index, q) {
        if (index < 0 || index >= root.bands.length) return;
        const nextQ = Math.max(0.1, Math.min(10, Number(q)));
        if (!isFinite(nextQ)) return;
        const copy = root.bands.map(function(band) { return clone(band); });
        if (copy[index].q === nextQ) return;
        copy[index].q = nextQ;
        root.bands = copy;
        root.markDirty();
    }

    function applyPreset(name) {
        if (root.presetNames.indexOf(name) < 0) return;
        const gains = root.presets[name];
        const nextBands = [];
        for (let i = 0; i < 10; ++i) nextBands.push({ gain: gains[i], q: 0.7 });
        root.bands = nextBands;
        root.preset = name;
        root.markDirty();
    }

    function addFilter() {
        if (root.filters.length >= root.maxFilters) return false;
        const copy = root.filters.map(function(filter) { return clone(filter); });
        copy.push({ enabled: true, type: "peaking", frequency: 1000, gain: 0, q: 0.7 });
        root.filters = copy;
        root.markDirty();
        return true;
    }

    function removeFilter(index) {
        if (index < 0 || index >= root.filters.length) return;
        const copy = [];
        for (let i = 0; i < root.filters.length; ++i) {
            if (i !== index) copy.push(clone(root.filters[i]));
        }
        root.filters = copy;
        root.markDirty();
    }

    function updateFilter(index, patch) {
        if (index < 0 || index >= root.filters.length || !root.isObject(patch)) return;
        const copy = root.filters.map(function(filter) { return clone(filter); });
        const filter = copy[index];
        if (root.hasOwn(patch, "enabled")) filter.enabled = !!patch.enabled;
        if (root.hasOwn(patch, "type") && root.filterTypes.indexOf(patch.type) >= 0) filter.type = patch.type;
        if (root.hasOwn(patch, "frequency") && typeof patch.frequency === "number" && isFinite(patch.frequency)) {
            filter.frequency = Math.max(20, Math.min(20000, patch.frequency));
        }
        if (root.hasOwn(patch, "gain") && typeof patch.gain === "number" && isFinite(patch.gain)) {
            filter.gain = Math.max(-24, Math.min(24, patch.gain));
        }
        if (root.hasOwn(patch, "q") && typeof patch.q === "number" && isFinite(patch.q)) {
            filter.q = Math.max(0.1, Math.min(20, patch.q));
        }
        root.filters = copy;
        root.markDirty();
    }

    function setMasterGain(value) {
        const next = Math.max(-12, Math.min(12, Number(value)));
        if (!isFinite(next) || root.masterGain === next) return;
        root.masterGain = next;
        root.markDirty();
    }

    function setCompressionEnabled(value) {
        const next = !!value;
        if (root.compressionEnabled === next) return;
        root.compressionEnabled = next;
        root.markDirty();
    }

    function setCompressorThreshold(value) {
        const next = Math.max(-50, Math.min(0, Number(value)));
        if (!isFinite(next) || root.compressorThreshold === next) return;
        root.compressorThreshold = next;
        root.markDirty();
    }

    function setCompressorRatio(value) {
        const next = Math.max(1, Math.min(20, Number(value)));
        if (!isFinite(next) || root.compressorRatio === next) return;
        root.compressorRatio = next;
        root.markDirty();
    }

    function setCompressorKnee(value) {
        const next = Math.max(0, Math.min(40, Number(value)));
        if (!isFinite(next) || root.compressorKnee === next) return;
        root.compressorKnee = next;
        root.markDirty();
    }

    function setCompressorAttack(value) {
        const next = Math.max(0.1, Math.min(100, Number(value)));
        if (!isFinite(next) || root.compressorAttack === next) return;
        root.compressorAttack = next;
        root.markDirty();
    }

    function setCompressorRelease(value) {
        const next = Math.max(10, Math.min(1000, Number(value)));
        if (!isFinite(next) || root.compressorRelease === next) return;
        root.compressorRelease = next;
        root.markDirty();
    }

    function setStereoEnabled(value) {
        const next = !!value;
        if (root.stereoEnabled === next) return;
        root.stereoEnabled = next;
        root.markDirty();
    }

    function setStereoWidth(value) {
        const next = Math.max(0, Math.min(2, Number(value)));
        if (!isFinite(next) || root.stereoWidth === next) return;
        root.stereoWidth = next;
        root.markDirty();
    }

    function setStereoMode(mode) {
        const next = String(mode);
        if (["normal", "mid", "side"].indexOf(next) < 0 || root.stereoMode === next) return;
        root.stereoMode = next;
        root.markDirty();
    }

    function setCrossfeedEnabled(value) {
        const next = !!value;
        if (root.crossfeedEnabled === next) return;
        root.crossfeedEnabled = next;
        root.markDirty();
    }

    function setCrossfeedPreset(preset) {
        const next = String(preset);
        if (["light", "normal", "heavy"].indexOf(next) < 0 || root.crossfeedPreset === next) return;
        root.crossfeedPreset = next;
        root.markDirty();
    }

    function setLoudnessContourEnabled(value) {
        const next = !!value;
        if (root.loudnessContourEnabled === next) return;
        root.loudnessContourEnabled = next;
        root.markDirty();
    }

    function setChainOrder(order) {
        const next = root.normalizeChain(order, root.chainOrder);
        if (!Array.isArray(order) || next.length !== order.length) return false;
        for (let i = 0; i < order.length; ++i) {
            if (String(order[i]) !== next[i]) return false;
        }
        let same = true;
        for (let i = 0; i < next.length; ++i) {
            if (root.chainOrder[i] !== next[i]) same = false;
        }
        if (same) return true;
        root.chainOrder = next;
        root.markDirty();
        return true;
    }

    function moveChainStage(index, delta) {
        const target = Number(index) + Number(delta);
        if (!Number.isInteger(Number(index)) || !Number.isInteger(Number(delta))
                || index < 0 || index >= root.chainOrder.length
                || target < 0 || target >= root.chainOrder.length) return false;
        const next = root.chainOrder.slice();
        const moved = next[index];
        next[index] = next[target];
        next[target] = moved;
        return root.setChainOrder(next);
    }

    function setNormalizationEnabled(value) {
        const next = !!value;
        if (root.normalizationEnabled === next) return;
        root.normalizationEnabled = next;
        root.markDirty();
    }

    function setTargetLufs(value) {
        const next = Number(value);
        if (!isFinite(next) || root.targetLufs === next) return false;
        root.targetLufs = next;
        root.markDirty();
        return true;
    }

    function setVisualizerMode(mode) {
        const values = root.visualizerModes.map(function(entry) { return entry.value; });
        if (values.indexOf(mode) < 0 || root.visualizerMode === mode) return;
        root.visualizerMode = mode;
        root.markDirty();
    }

    function resetEq() {
        root.enabled = true;
        root.preampDb = 0;
        root.bands = flatBands();
        root.preset = "FLAT";
        root.filters = [];
        root.markDirty();
    }

    function resetAllSettings() {
        root.applySettings(root.defaultSettings());
        root.markDirty();
    }

    function validateProfileName(name) {
        const text = String(name === undefined || name === null ? "" : name).trim();
        let count = 0;
        for (let i = 0; i < text.length; ++i) {
            const code = text.charCodeAt(i);
            if (code >= 0xD800 && code <= 0xDBFF && i + 1 < text.length) {
                ++i;
            }
            ++count;
        }
        if (count < 1 || count > 255) throw new Error("Profile name must contain 1–255 characters.");
        return text;
    }

    function byteLength(text) {
        const encoded = encodeURIComponent(String(text));
        let length = 0;
        for (let i = 0; i < encoded.length; ++i) {
            if (encoded.charAt(i) === "%") {
                i += 2;
            }
            ++length;
        }
        return length;
    }

    function validateExchangePayload(payload) {
        if (Array.isArray(payload) && payload.length === 0) return payload;
        if (!root.isObject(payload)) throw new Error("Profile settings must be an object.");
        if (root.byteLength(JSON.stringify(payload)) > 16384) throw new Error("Profile settings exceed 16 KiB.");
        if (root.hasOwn(payload, "schemaVersion")) {
            const message = root.validatePayload(payload);
            if (message.length > 0) throw new Error(message);
        }
        return clone(payload);
    }

    function decodeProfilePayload(payload, base) {
        if (Array.isArray(payload)) {
            if (payload.length === 0) return clone(base ? base : root.defaultSettings());
            return null;
        }
        if (!root.isObject(payload)) return null;
        if (root.hasOwn(payload, "schemaVersion")) {
            if (root.validatePayload(payload) !== "") return null;
            return root.normalizePayload(payload, root.defaultSettings());
        }
        for (const key in payload) {
            if (root.hasOwn(payload, key) && root.legacyKeys.indexOf(key) < 0) return null;
        }
        return root.normalizePayload(payload, base ? base : root.defaultSettings());
    }

    function exportBaanderProfile(profile) {
        if (!profile || !root.isObject(profile)) throw new Error("No profile is selected.");
        const name = root.validateProfileName(profile.name);
        const icon = root.profileIcons.indexOf(profile.icon) >= 0 ? profile.icon : "custom";
        const settings = root.validateExchangePayload(profile.payload === undefined ? {} : profile.payload);
        return JSON.stringify({
            format: "baander-eq-profile",
            schemaVersion: 1,
            name: name,
            icon: icon,
            settings: settings
        }) + "\n";
    }

    function exportApoCorrection(profile) {
        if (!profile || !root.isObject(profile)) throw new Error("No profile is selected.");
        const decoded = root.decodeProfilePayload(profile.payload, root.defaultSettings());
        if (!decoded || decoded.eqMode !== "parametric") {
            throw new Error("Text export requires a saved parametric correction. Use Bånder export for this profile.");
        }
        const aliases = { peaking: "PK", lowshelf: "LSC", highshelf: "HSC" };
        const lines = [
            "# " + String(profile.name || "").replace(/[\r\n]/g, " "),
            "# Input preamp and parametric filters only. Use Bånder format for the complete processing chain.",
            "Preamp: " + decoded.preampDb + " dB"
        ];
        for (let i = 0; i < decoded.filters.length; ++i) {
            const filter = decoded.filters[i];
            lines.push("Filter " + (i + 1) + ": " + (filter.enabled ? "ON" : "OFF") + " "
                + aliases[filter.type] + " Fc " + filter.frequency + " Hz Gain " + filter.gain
                + " dB Q " + filter.q);
        }
        return lines.join("\n") + "\n";
    }

    function parseImportText(text, fallbackName) {
        const source = String(text === undefined || text === null ? "" : text);
        if (root.byteLength(source) > 65536) throw new Error("Profile file exceeds 64 KiB.");
        const withoutBom = source.replace(/^\uFEFF/, "");
        if (withoutBom.trim().length === 0) throw new Error("Profile file is empty.");
        const trimmed = withoutBom.replace(/^\s+/, "");
        if (trimmed.startsWith("{") || trimmed.startsWith("[")) {
            let document;
            try {
                document = JSON.parse(withoutBom);
            } catch (error) {
                throw new Error("The profile document is not valid JSON.");
            }
            if (!root.isObject(document) || document.format !== "baander-eq-profile" || document.schemaVersion !== 1) {
                throw new Error("Unsupported Bånder profile document version.");
            }
            const allowed = ["format", "schemaVersion", "name", "icon", "settings"];
            for (const key in document) {
                if (root.hasOwn(document, key) && allowed.indexOf(key) < 0) {
                    throw new Error("Unsupported Bånder profile document fields.");
                }
            }
            if (root.profileIcons.indexOf(document.icon) < 0) throw new Error("Invalid profile icon.");
            const name = root.validateProfileName(document.name);
            const payload = root.validateExchangePayload(document.settings);
            return { name: name, icon: document.icon, payload: payload };
        }
        const numberPattern = "([+-]?(?:\\d+(?:\\.\\d*)?|\\.\\d+))";
        const preampPattern = new RegExp("^Preamp:\\s*" + numberPattern + "\\s+dB$", "i");
        const filterPattern = new RegExp("^Filter(?:\\s+\\d+)?:\\s*(ON|OFF)\\s+(PK|PEQ|LS|LSC|HS|HSC)\\s+Fc\\s+"
            + numberPattern + "\\s+Hz\\s+Gain\\s+" + numberPattern + "\\s+dB\\s+Q\\s+" + numberPattern + "$", "i");
        let preampDb = 0;
        let foundPreamp = false;
        const filters = [];
        const lines = withoutBom.split(/\r?\n/);
        for (let i = 0; i < lines.length; ++i) {
            const line = lines[i].split("#")[0].trim();
            if (line.length === 0) continue;
            const fail = function(message) { throw new Error("Line " + (i + 1) + ": " + message); };
            const preamp = preampPattern.exec(line);
            if (preamp) {
                if (foundPreamp) fail("Multiple preamps are not supported.");
                preampDb = Number(preamp[1]);
                if (!isFinite(preampDb) || preampDb < -24 || preampDb > 24) fail("Preamp must be between -24 and 24 dB.");
                foundPreamp = true;
                continue;
            }
            const match = filterPattern.exec(line);
            if (!match) fail("Unsupported correction command. Use PK/PEQ, LS/LSC or HS/HSC with Fc, Gain and Q.");
            const state = match[1].toUpperCase();
            const alias = match[2].toUpperCase();
            const filter = {
                enabled: state === "ON",
                type: alias === "PK" || alias === "PEQ" ? "peaking" : (alias === "LS" || alias === "LSC" ? "lowshelf" : "highshelf"),
                frequency: Number(match[3]),
                gain: Number(match[4]),
                q: Number(match[5])
            };
            if (!isFinite(filter.frequency) || filter.frequency < 20 || filter.frequency > 20000) fail("Frequency must be between 20 and 20000 Hz.");
            if (!isFinite(filter.gain) || filter.gain < -24 || filter.gain > 24) fail("Gain must be between -24 and 24 dB.");
            if (!isFinite(filter.q) || filter.q < 0.1 || filter.q > 20) fail("Q must be between 0.1 and 20.");
            if (filters.length === root.maxFilters) fail("At most 15 filters are supported.");
            filters.push(filter);
        }
        if (!foundPreamp && filters.length === 0) throw new Error("The file contains no correction commands.");
        const settings = root.defaultSettings();
        settings.eqMode = "parametric";
        settings.preampDb = preampDb;
        settings.filters = filters;
        return { name: root.validateProfileName(fallbackName || "Imported profile"), icon: "custom", payload: settings };
    }

    // ---- Response curve math (RBJ coefficients matching the web and MusicEngine) ----

    function filterCoefficients(filter, rate) {
        const frequency = Math.min(filter.frequency, rate / 2 * 0.999);
        const omega = 2 * Math.PI * frequency / rate;
        const cosine = Math.cos(omega);
        const a = Math.pow(10, filter.gain / 40);
        const alpha = Math.sin(omega) / (2 * filter.q);
        const beta = 2 * Math.sqrt(a) * alpha;
        if (filter.type === "peaking") {
            return {
                feedforward: [1 + alpha * a, -2 * cosine, 1 - alpha * a],
                feedback: [1 + alpha / a, -2 * cosine, 1 - alpha / a]
            };
        }
        if (filter.type === "lowshelf") {
            return {
                feedforward: [
                    a * (a + 1 - (a - 1) * cosine + beta),
                    2 * a * (a - 1 - (a + 1) * cosine),
                    a * (a + 1 - (a - 1) * cosine - beta)
                ],
                feedback: [
                    a + 1 + (a - 1) * cosine + beta,
                    -2 * (a - 1 + (a + 1) * cosine),
                    a + 1 + (a - 1) * cosine - beta
                ]
            };
        }
        return {
            feedforward: [
                a * (a + 1 + (a - 1) * cosine + beta),
                -2 * a * (a - 1 + (a + 1) * cosine),
                a * (a + 1 + (a - 1) * cosine - beta)
            ],
            feedback: [
                a + 1 - (a - 1) * cosine + beta,
                2 * (a - 1 - (a + 1) * cosine),
                a + 1 - (a - 1) * cosine - beta
            ]
        };
    }

    function coefficientPower(coefficients, omega) {
        let real = 0;
        let imaginary = 0;
        for (let index = 0; index < coefficients.length; ++index) {
            real += coefficients[index] * Math.cos(omega * index);
            imaginary -= coefficients[index] * Math.sin(omega * index);
        }
        return real * real + imaginary * imaginary;
    }

    function activeFilters() {
        if (!root.enabled) return [];
        if (root.eqMode === "parametric") {
            return root.filters.filter(function(filter) { return filter.enabled; });
        }
        const result = [];
        for (let i = 0; i < root.bands.length && i < 10; ++i) {
            result.push({
                enabled: true,
                type: "peaking",
                frequency: root.bandFrequencies[i],
                gain: root.bands[i].gain,
                q: root.bands[i].q
            });
        }
        return result;
    }

    function responseDb(frequency, rate) {
        const sampleRate = rate || root.sampleRate;
        if (!root.enabled) return 0;
        const omega = 2 * Math.PI * frequency / sampleRate;
        const filters = root.activeFilters();
        let gain = root.preampDb;
        for (let i = 0; i < filters.length; ++i) {
            const coefficients = root.filterCoefficients(filters[i], sampleRate);
            const power = root.coefficientPower(coefficients.feedforward, omega)
                / root.coefficientPower(coefficients.feedback, omega);
            gain += 10 * Math.log10(Math.max(1e-12, power));
        }
        return Math.max(-30, Math.min(30, gain));
    }

    // ---- Local A/B comparison ----

    function captureSlot(slot) {
        if (slot !== "A" && slot !== "B") return;
        const snapshot = {
            label: "Slot " + slot,
            timestamp: Date.now(),
            settings: root.capturePayload()
        };
        if (slot === "A") root.slotA = snapshot;
        else root.slotB = snapshot;
        root.activeSlot = slot;
    }

    function applySlot(slot) {
        const snapshot = slot === "A" ? root.slotA : (slot === "B" ? root.slotB : null);
        if (!snapshot) return false;
        root.applySettings(snapshot.settings);
        root.activeSlot = slot;
        root.markDirty();
        return true;
    }

    function toggleCompare() {
        if (!root.slotA || !root.slotB) return "";
        const next = root.activeSlot === "A" ? "B" : "A";
        root.applySlot(next);
        return next;
    }

    function clearSlot(slot) {
        if (slot === "A") root.slotA = null;
        else if (slot === "B") root.slotB = null;
        else return;
        if (root.activeSlot === slot) root.activeSlot = "";
    }

    function clearCompare() {
        root.slotA = null;
        root.slotB = null;
        root.activeSlot = "";
    }
}
