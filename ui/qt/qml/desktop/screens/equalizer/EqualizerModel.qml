import QtQuick
import Baander.Desktop.Components

/**
 * What the desktop equalizer screen shows. The properties of the settings have the names of their payload and
 * drive the editor and the visualizer; the client core says what a change makes of them and how they sound.
 */
QtObject {
    id: root
    /** The `desktopClient` of the context when there is none. */
    property var client: null

    // Static vocabulary shared with the web equalizer.
    readonly property var bandLabels: ["31.5", "63", "125", "250", "500", "1K", "2K", "4K", "8K", "16K"]
    readonly property var presetNames: ["FLAT", "ROCK", "POP", "JAZZ", "CLASSICAL", "BASS", "TREBLE", "VOCAL", "LOUDNESS"]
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

    property ClientActions actions: ClientActions { client: root.client }

    function clone(value) {
        if (value === null || value === undefined) return value;
        return JSON.parse(JSON.stringify(value));
    }

    function flatBands() {
        const result = [];
        for (let i = 0; i < 10; ++i) result.push({ gain: 0, q: 0.7 });
        return result;
    }

    /** The client core's answer to one change of these settings, or null. */
    function settingsAfter(settings, change) {
        let answer = null;
        root.actions.call("equalizer.change", { settings: settings, change: change }, function(reply) {
            if (reply.ok) answer = reply.value;
        });
        return answer;
    }

    /** The settings whole and in range. */
    function completeSettings(settings) {
        const answer = root.settingsAfter(settings, {});
        return answer ? answer.settings : settings;
    }

    function applySettings(settings) {
        root.show(root.completeSettings(settings));
    }

    function show(settings) {
        for (const name in settings) {
            // The same list again would make the rows on it anew.
            const same = JSON.stringify(root[name]) === JSON.stringify(settings[name]);
            if (name !== "schemaVersion" && !same) root[name] = settings[name];
        }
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

    /** The settings changed by hand. */
    signal edited()

    function markDirty() {
        root.dirty = true;
        root.saveError = "";
        root.statusMessage = "";
        root.edited();
    }

    /** Makes one change by hand. False when it changes nothing. */
    function change(what) {
        const answer = root.settingsAfter(root.capturePayload(), what);
        if (!answer || !answer.changed) return false;
        root.show(answer.settings);
        root.markDirty();
        return true;
    }

    function featureSupported(feature) {
        return root.unsupportedFeatures.indexOf(feature) < 0;
    }

    function setEqMode(mode) { root.change({ eqMode: mode }) }
    function setEnabled(value) { root.change({ enabled: !!value }) }
    function setPreampDb(value) { root.change({ preampDb: Number(value) }) }
    function setBandGain(index, gain) { root.change({ band: { index: index, gain: Number(gain) } }) }
    function setBandQ(index, q) { root.change({ band: { index: index, q: Number(q) } }) }
    function applyPreset(name) { root.change({ preset: name }) }
    function addFilter() { return root.change({ addFilter: true }) }
    function removeFilter(index) { root.change({ removeFilter: index }) }
    function updateFilter(index, patch) { root.change({ filter: Object.assign({ index: index }, patch) }) }
    function setMasterGain(value) { root.change({ masterGain: Number(value) }) }
    function setCompressionEnabled(value) { root.change({ compressionEnabled: !!value }) }
    function setCompressorThreshold(value) { root.change({ compressorThreshold: Number(value) }) }
    function setCompressorRatio(value) { root.change({ compressorRatio: Number(value) }) }
    function setCompressorKnee(value) { root.change({ compressorKnee: Number(value) }) }
    function setCompressorAttack(value) { root.change({ compressorAttack: Number(value) }) }
    function setCompressorRelease(value) { root.change({ compressorRelease: Number(value) }) }
    function setStereoEnabled(value) { root.change({ stereoEnabled: !!value }) }
    function setStereoWidth(value) { root.change({ stereoWidth: Number(value) }) }
    function setStereoMode(mode) { root.change({ stereoMode: String(mode) }) }
    function setCrossfeedEnabled(value) { root.change({ crossfeedEnabled: !!value }) }
    function setCrossfeedPreset(preset) { root.change({ crossfeedPreset: String(preset) }) }
    function setLoudnessContourEnabled(value) { root.change({ loudnessContourEnabled: !!value }) }
    function moveChainStage(index, delta) { return root.change({ moveStep: { index: index, by: delta } }) }
    function setNormalizationEnabled(value) { root.change({ normalizationEnabled: !!value }) }
    function setTargetLufs(value) { return root.change({ targetLufs: Number(value) }) }
    function setVisualizerMode(mode) { root.change({ visualizerMode: mode }) }
    function resetEq() { root.change({ reset: "equalizer" }) }
    function resetAllSettings() { root.change({ reset: "all" }) }

    /** What the equalizer adds at each frequency, in dB. */
    function responseDb(frequencies) {
        const equalizer = {
            schemaVersion: 1, enabled: root.enabled, eqMode: root.eqMode, preampDb: root.preampDb,
            bands: root.bands, filters: root.filters
        };
        let gains = [];
        root.actions.call("equalizer.curve", { settings: equalizer, frequencies: frequencies, sampleRate: root.sampleRate },
                          function(reply) { if (reply.ok) gains = reply.value; });
        return gains;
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
