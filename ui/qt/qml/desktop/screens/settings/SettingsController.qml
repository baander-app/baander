import QtQuick
import Baander.DesktopTheme

/**
 * Shared state for the desktop Settings page: the user's keyed settings, theme mood and accent
 * color, audio preferences and player preferences. Requests go through the desktop API bridge;
 * successful audio or player saves ask the shared MusicEngine to refresh what it reads.
 */
QtObject {
    id: root

    property var api: null
    property var auth: null
    property var controller: null

    property var settingsMap: ({})
    property bool settingsLoading: false
    property bool settingsLoaded: false
    property string settingsError: ""
    property int settingsRevision: 0

    property string themeMood: "dark"
    property string accentColor: "violet"
    property bool themeLoading: false
    property bool themeLoaded: false
    property string themeError: ""
    property int themeRevision: 0

    property var audioPayload: root.defaultAudioPayload()
    property int audioVersion: 0
    property bool audioLoading: false
    property bool audioLoaded: false
    property string audioError: ""
    property int audioRevision: 0

    property var playerPayload: root.defaultPlayerPayload()
    property int playerVersion: 0
    property bool playerLoading: false
    property bool playerLoaded: false
    property string playerError: ""
    property int playerRevision: 0

    /** An audio or player save that met a newer server version, for SettingsConflictDialog, or null. */
    property var conflict: null

    /** Set while a form of the page holds edits that a read would replace. */
    property bool editing: false
    property int writesBegun: 0
    property int writesEnded: 0
    /** A live read waits for these, and one that they overlap is dropped. */
    readonly property bool held: root.editing || root.conflict !== null || root.writesBegun !== root.writesEnded

    signal settingsChanged()
    signal themeChanged()
    signal audioChanged()
    signal playerChanged()

    function hasApi() {
        return root.api !== null && root.api !== undefined && typeof root.api.get === "function"
    }

    function errorText(response, fallback) {
        if (response && response.error && String(response.error).length > 0) return String(response.error)
        if (response && response.status > 0) return fallback + " (HTTP " + response.status + ")."
        return fallback
    }

    function clear() {
        root.settingsMap = ({})
        root.settingsLoaded = false
        root.settingsError = ""
        root.settingsRevision++
        root.audioPayload = root.defaultAudioPayload()
        root.audioVersion = 0
        root.audioLoaded = false
        root.audioError = ""
        root.audioRevision++
        root.playerPayload = root.defaultPlayerPayload()
        root.playerVersion = 0
        root.playerLoaded = false
        root.playerError = ""
        root.playerRevision++
        root.emitSettingsChanged()
        root.emitAudioChanged()
        root.emitPlayerChanged()
    }

    /** The `{payload, version}` a preferences route answers with, or null when nothing is saved. */
    function preferencesEntry(response) {
        const entry = response && response.data ? response.data.data : null
        if (!entry || !entry.payload || typeof entry.payload !== "object") return null
        return { payload: entry.payload, version: typeof entry.version === "number" ? entry.version : 0 }
    }

    function holdConflict(response, keep, adopt) {
        root.conflict = {
            response: response,
            keep: version => {
                root.conflict = null
                keep(version)
            },
            adopt: () => {
                root.conflict = null
                adopt()
            }
        }
    }

    function emitSettingsChanged() { root.settingsChanged() }
    function emitAudioChanged() { root.audioChanged() }
    function emitPlayerChanged() { root.playerChanged() }
    function emitThemeChanged() { root.themeChanged() }

    function reload() {
        if (!root.hasApi()) return
        root.loadSettings()
        root.loadTheme()
        root.loadAudioPreferences()
        root.loadPlayerPreferences()
    }

    /** Reads the whole page again after a live change; a failed read changes nothing and says nothing. */
    function refresh(done) {
        const paths = ["/api/user/settings", "/api/user/theme-mood/", "/api/user/accent-color/",
                       "/api/user/audio-preferences/", "/api/user/player-preferences/"]
        const writes = root.writesBegun
        const answers = []
        let pending = paths.length
        paths.forEach((path, index) => root.api.get(path, function(response) {
            answers[index] = response
            if (--pending > 0) return
            if (root.held || writes !== root.writesBegun || !answers.every(answer => answer.ok)) {
                done(false)
                return
            }
            root.applySettings(answers[0])
            root.applyMood(answers[1])
            root.applyAccent(answers[2])
            root.themeLoaded = true
            root.themeError = ""
            root.emitThemeChanged()
            root.applyAudio(answers[3])
            root.applyPlayer(answers[4])
            done(true)
        }))
    }

    /** Sends a `put` or `remove`. */
    function write(method, path, body, done) {
        ++root.writesBegun
        root.api[method](path, body, function(response) {
            ++root.writesEnded
            done(response)
        })
    }

    // ---- Keyed user settings ----

    function loadSettings() {
        if (!root.hasApi()) return
        root.settingsLoading = true
        root.settingsError = ""
        root.api.get("/api/user/settings", function(response) {
            root.settingsLoading = false
            if (!response || !response.ok) {
                root.settingsError = root.errorText(response, "Unable to load your settings.")
                root.settingsLoaded = false
                root.settingsRevision++
                root.emitSettingsChanged()
                return
            }
            root.applySettings(response)
        })
    }

    function applySettings(response) {
        const list = response.data && Array.isArray(response.data.data) ? response.data.data : []
        const map = {}
        for (let i = 0; i < list.length; ++i) {
            const entry = list[i]
            if (entry && typeof entry.key === "string") map[entry.key] = entry
        }
        root.settingsMap = map
        root.settingsLoaded = true
        root.settingsError = ""
        root.settingsRevision++
        root.emitSettingsChanged()
    }

    function entryFor(key) {
        const map = root.settingsMap
        return map && map[key] !== undefined ? map[key] : null
    }

    function updateSettingEntry(entry) {
        if (!entry || typeof entry.key !== "string") return
        const map = {}
        for (const key in root.settingsMap) map[key] = root.settingsMap[key]
        map[entry.key] = entry
        root.settingsMap = map
        root.settingsRevision++
        root.emitSettingsChanged()
    }

    function saveSetting(key, value, done) {
        if (!root.hasApi() || typeof root.api.put !== "function") {
            if (done) done(false, "The desktop API bridge is not connected.")
            return
        }
        root.write("put", "/api/user/settings/" + encodeURIComponent(key), { value: value }, function(response) {
            if (!response || !response.ok) {
                const message = root.errorText(response, "Unable to save this setting.")
                if (done) done(false, message)
                return
            }
            const saved = response.data && response.data.data
            if (saved && typeof saved === "object" && saved.key) {
                root.updateSettingEntry(saved)
            } else {
                const existing = root.entryFor(key) || {}
                const entry = {}
                for (const field in existing) entry[field] = existing[field]
                entry.key = key
                entry.value = value
                entry.choice = value
                root.updateSettingEntry(entry)
            }
            if (done) done(true, "")
        })
    }

    function resetSetting(key, done) {
        if (!root.hasApi() || typeof root.api.remove !== "function") {
            if (done) done(false, "The desktop API bridge is not connected.")
            return
        }
        root.write("remove", "/api/user/settings/" + encodeURIComponent(key), {}, function(response) {
            if (!response || !response.ok) {
                const message = root.errorText(response, "Unable to reset this setting.")
                if (done) done(false, message)
                return
            }
            const saved = response.data && response.data.data
            if (saved && typeof saved === "object" && saved.key) {
                root.updateSettingEntry(saved)
            } else {
                const existing = root.entryFor(key) || {}
                const entry = {}
                for (const field in existing) entry[field] = existing[field]
                entry.key = key
                entry.choice = null
                if (entry.resetValue !== undefined) entry.value = entry.resetValue
                root.updateSettingEntry(entry)
            }
            if (done) done(true, "")
        })
    }

    // ---- Theme mood and accent color ----

    function loadTheme() {
        if (!root.hasApi()) return
        root.themeLoading = true
        root.themeError = ""
        let pending = 2
        let failure = ""
        const finish = function() {
            --pending
            if (pending > 0) return
            root.themeLoading = false
            root.themeLoaded = failure.length === 0
            root.themeError = failure
            root.emitThemeChanged()
        }
        root.api.get("/api/user/theme-mood/", function(response) {
            if (response && response.ok) root.applyMood(response)
            else failure = root.errorText(response, "Unable to load the theme mood.")
            finish()
        })
        root.api.get("/api/user/accent-color/", function(response) {
            if (response && response.ok) root.applyAccent(response)
            else if (failure.length === 0) failure = root.errorText(response, "Unable to load the accent color.")
            finish()
        })
    }

    function applyMood(response) {
        const mood = response.data ? (response.data.mood !== undefined ? response.data.mood
            : (response.data.data ? response.data.data.mood : undefined)) : undefined
        if (typeof mood === "string" && DesktopTheme.moodNames.indexOf(mood) >= 0) {
            root.themeMood = mood
            DesktopTheme.applyMood(mood)
        }
    }

    function applyAccent(response) {
        const color = response.data && response.data.data ? response.data.data.color
            : (response.data ? response.data.color : undefined)
        if (typeof color === "string" && DesktopTheme.accentNames.indexOf(color) >= 0) {
            root.accentColor = color
            DesktopTheme.applyAccent(color)
        }
    }

    function setMood(mood, done) {
        if (DesktopTheme.moodNames.indexOf(mood) < 0) {
            if (done) done(false, "Unknown theme mood.")
            return
        }
        root.themeMood = mood
        DesktopTheme.applyMood(mood)
        root.themeError = ""
        root.themeRevision++
        root.emitThemeChanged()
        if (!root.hasApi() || typeof root.api.put !== "function") {
            if (done) done(false, "The desktop API bridge is not connected.")
            return
        }
        root.write("put", "/api/user/theme-mood/", { mood: mood }, function(response) {
            if (!response || !response.ok) {
                root.themeError = root.errorText(response, "Unable to save the theme mood.")
                root.emitThemeChanged()
                if (done) done(false, root.themeError)
                return
            }
            if (done) done(true, "")
        })
    }

    function setAccent(color, done) {
        if (DesktopTheme.accentNames.indexOf(color) < 0) {
            if (done) done(false, "Unknown accent color.")
            return
        }
        root.accentColor = color
        DesktopTheme.applyAccent(color)
        root.themeError = ""
        root.themeRevision++
        root.emitThemeChanged()
        if (!root.hasApi() || typeof root.api.put !== "function") {
            if (done) done(false, "The desktop API bridge is not connected.")
            return
        }
        root.write("put", "/api/user/accent-color/", { color: color }, function(response) {
            if (!response || !response.ok) {
                root.themeError = root.errorText(response, "Unable to save the accent color.")
                root.emitThemeChanged()
                if (done) done(false, root.themeError)
                return
            }
            if (done) done(true, "")
        })
    }

    // ---- Audio preferences ----

    function defaultAudioPayload() {
        const bands = []
        for (let i = 0; i < 10; ++i) bands.push({ gain: 0, q: 0.7 })
        return {
            schemaVersion: 1,
            eqMode: "graphic",
            preampDb: 0,
            filters: [],
            enabled: true,
            bands: bands,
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
            chainOrder: ["eq", "compressor", "stereo", "crossfeed", "loudness", "masterGain"]
        }
    }

    function mergedAudioPayload(overrides) {
        const payload = root.defaultAudioPayload()
        const sources = [root.audioPayload, overrides]
        for (let s = 0; s < sources.length; ++s) {
            const source = sources[s]
            if (!source || typeof source !== "object") continue
            for (const key in source) {
                if (key !== "schemaVersion" && key !== "eqMode" && key !== "preampDb" && key !== "filters"
                        && key !== "enabled" && key !== "bands" && key !== "preset"
                        && key !== "visualizerMode" && key !== "compressionEnabled"
                        && key !== "compressorThreshold" && key !== "compressorRatio"
                        && key !== "compressorKnee" && key !== "compressorAttack"
                        && key !== "compressorRelease" && key !== "masterGain"
                        && key !== "normalizationEnabled" && key !== "targetLufs"
                        && key !== "stereoEnabled" && key !== "stereoWidth"
                        && key !== "stereoMode" && key !== "crossfeedEnabled"
                        && key !== "crossfeedPreset" && key !== "loudnessContourEnabled"
                        && key !== "chainOrder") continue
                if (source[key] !== undefined && source[key] !== null) payload[key] = source[key]
            }
        }
        return payload
    }

    function loadAudioPreferences(done) {
        if (!root.hasApi()) return
        root.audioLoading = true
        root.audioError = ""
        root.api.get("/api/user/audio-preferences/", function(response) {
            root.audioLoading = false
            if (!response || !response.ok) {
                root.audioError = root.errorText(response, "Unable to load audio preferences.")
                root.audioLoaded = false
                root.audioRevision++
                root.emitAudioChanged()
                if (done) done(false, root.audioError)
                return
            }
            root.applyAudio(response)
            if (done) done(true, "")
        })
    }

    function applyAudio(response) {
        const entry = root.preferencesEntry(response)
        root.audioPayload = entry ? root.mergedAudioPayload(entry.payload) : root.defaultAudioPayload()
        root.audioVersion = entry ? entry.version : 0
        root.audioLoaded = true
        root.audioError = ""
        root.audioRevision++
        root.emitAudioChanged()
    }

    function refreshEnginePreferences() {
        const controller = root.controller
        if (!controller) return
        const engine = controller.musicEngine
        if (engine && typeof engine.refreshPreferences === "function") engine.refreshPreferences()
    }

    function saveAudioPreferences(patch, done) {
        if (!root.hasApi() || typeof root.api.put !== "function") {
            if (done) done(false, "The desktop API bridge is not connected.")
            return
        }
        root.putAudioPreferences(root.mergedAudioPayload(patch), root.audioVersion, done)
    }

    function putAudioPreferences(payload, version, done) {
        root.audioLoading = true
        root.write("put", "/api/user/audio-preferences/", {
            payload: payload,
            version: version
        }, function(response) {
            root.audioLoading = false
            if (response && response.status === 409) {
                root.holdConflict(response, current => root.putAudioPreferences(payload, current, done),
                                  () => root.loadAudioPreferences(done))
                return
            }
            if (!response || !response.ok) {
                root.audioError = root.errorText(response, "Unable to save audio preferences.")
                root.audioRevision++
                root.emitAudioChanged()
                if (done) done(false, root.audioError)
                return
            }
            const saved = root.preferencesEntry(response)
            root.audioPayload = root.mergedAudioPayload(saved ? saved.payload : payload)
            root.audioVersion = saved ? saved.version : version + 1
            root.audioLoaded = true
            root.audioError = ""
            root.audioRevision++
            root.emitAudioChanged()
            root.refreshEnginePreferences()
            if (done) done(true, "")
        })
    }

    // ---- Player preferences ----

    function defaultPlayerPayload() {
        return {
            shuffle: false,
            repeat: "off",
            volume: 1.0,
            muted: false,
            crossfadeEnabled: false,
            crossfadeDuration: 5.0,
            replayGainEnabled: false,
            replayGainMode: "track",
            replayGainPreAmp: 0.0
        }
    }

    function mergedPlayerPayload(overrides) {
        const payload = root.defaultPlayerPayload()
        const sources = [root.playerPayload, overrides]
        for (let s = 0; s < sources.length; ++s) {
            const source = sources[s]
            if (!source || typeof source !== "object") continue
            for (const key in payload) {
                if (source[key] !== undefined && source[key] !== null) payload[key] = source[key]
            }
        }
        return payload
    }

    function loadPlayerPreferences(done) {
        if (!root.hasApi()) return
        root.playerLoading = true
        root.playerError = ""
        root.api.get("/api/user/player-preferences/", function(response) {
            root.playerLoading = false
            if (!response || !response.ok) {
                root.playerError = root.errorText(response, "Unable to load player preferences.")
                root.playerLoaded = false
                root.playerRevision++
                root.emitPlayerChanged()
                if (done) done(false, root.playerError)
                return
            }
            root.applyPlayer(response)
            if (done) done(true, "")
        })
    }

    function applyPlayer(response) {
        const entry = root.preferencesEntry(response)
        root.playerPayload = entry ? root.mergedPlayerPayload(entry.payload) : root.defaultPlayerPayload()
        root.playerVersion = entry ? entry.version : 0
        root.playerLoaded = true
        root.playerError = ""
        root.playerRevision++
        root.emitPlayerChanged()
    }

    function savePlayerPreferences(patch, done) {
        if (!root.hasApi() || typeof root.api.put !== "function") {
            if (done) done(false, "The desktop API bridge is not connected.")
            return
        }
        root.putPlayerPreferences(root.mergedPlayerPayload(patch), root.playerVersion, done)
    }

    function putPlayerPreferences(payload, version, done) {
        root.playerLoading = true
        root.write("put", "/api/user/player-preferences/", {
            payload: payload,
            version: version
        }, function(response) {
            root.playerLoading = false
            if (response && response.status === 409) {
                root.holdConflict(response, current => root.putPlayerPreferences(payload, current, done),
                                  () => root.loadPlayerPreferences(done))
                return
            }
            if (!response || !response.ok) {
                root.playerError = root.errorText(response, "Unable to save player preferences.")
                root.playerRevision++
                root.emitPlayerChanged()
                if (done) done(false, root.playerError)
                return
            }
            const saved = root.preferencesEntry(response)
            root.playerPayload = root.mergedPlayerPayload(saved ? saved.payload : payload)
            root.playerVersion = saved ? saved.version : version + 1
            root.playerLoaded = true
            root.playerError = ""
            root.playerRevision++
            root.emitPlayerChanged()
            root.refreshEnginePreferences()
            if (done) done(true, "")
        })
    }
}
