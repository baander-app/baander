import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Shared state for the desktop Settings page: the user's keyed settings, theme mood and accent
 * color, audio preferences and player preferences. Successful audio or player saves ask the shared
 * MusicEngine to refresh what it reads.
 */
Item {
    id: root

    property var client: null
    property var controller: null
    /** `DesktopAppearance`; without one the theme takes what the account has. */
    property var appearance: typeof desktopAppearance !== "undefined" ? desktopAppearance : null

    property var settingsMap: ({})
    readonly property alias settingsLoading: settingsRead.loading
    readonly property alias settingsError: settingsRead.errorMessage
    readonly property bool settingsLoaded: root.settingsRevision > 0 && !root.settingsLoading && root.settingsError.length === 0
    /** Counts the lists that were shown. */
    property int settingsRevision: 0

    property string themeMood: "dark"
    property string accentColor: "violet"
    readonly property bool themeLoading: moodRead.loading || accentRead.loading
    readonly property bool themeLoaded: !root.themeLoading && moodRead.value !== null && accentRead.value !== null
    property string themeError: ""

    readonly property alias audio: audioDocument
    readonly property var audioPayload: audioDocument.payload
    readonly property alias audioLoading: audioDocument.busy
    readonly property alias audioLoaded: audioDocument.loaded
    readonly property alias audioError: audioDocument.errorMessage

    readonly property alias player: playerDocument
    readonly property var playerPayload: playerDocument.payload

    /** An audio or player save that met a newer server version, for SettingsConflictDialog, or null. */
    readonly property var conflict: audioDocument.conflict || playerDocument.conflict

    /** Set while a form of the page holds edits that a read would replace. */
    property bool editing: false
    /** Nothing is read under an edit or the page's own writes. */
    readonly property bool held: root.editing || actions.busy || root.conflict !== null

    signal settingsChanged()
    signal themeChanged()
    signal audioAnswered()

    // ---- Keyed user settings ----

    function loadSettings() {
        settingsRead.retry()
    }

    function applySettings() {
        if (settingsRead.loading) return
        const map = {}
        for (const entry of settingsRead.rows) map[entry.key] = entry
        root.showSettings(map)
    }

    function showSettings(map) {
        root.settingsMap = map
        root.settingsRevision++
        root.settingsChanged()
    }

    function entryFor(key) {
        const map = root.settingsMap
        return map && map[key] !== undefined ? map[key] : null
    }

    function saveSetting(key, value, done) {
        root.writeSetting("settings.save", { key: key, value: value }, done)
    }

    function resetSetting(key, done) {
        root.writeSetting("settings.reset", { key: key }, done)
    }

    function writeSetting(name, parameters, done) {
        actions.call(name, parameters, reply => {
            if (reply.ok) root.showSettings(Object.assign({}, root.settingsMap, { [parameters.key]: reply.value }))
            if (done) done(reply.ok, reply.error)
        })
    }

    // ---- Theme mood and accent color ----

    function loadTheme() {
        moodRead.retry()
        accentRead.retry()
    }

    function applyTheme() {
        if (moodRead.loading || accentRead.loading) return
        const mood = moodRead.value ? moodRead.value.mood : ""
        if (DesktopTheme.moodNames.indexOf(mood) >= 0) {
            root.themeMood = mood
            if (root.appearance) root.appearance.readMood(mood)
            else DesktopTheme.applyMood(mood)
        }
        const color = accentRead.value ? accentRead.value.color : ""
        if (DesktopTheme.accentNames.indexOf(color) >= 0) {
            root.accentColor = color
            root.showAccent(color)
        }
        root.themeError = moodRead.errorMessage || accentRead.errorMessage
        root.themeChanged()
    }

    function showAccent(color) {
        if (root.appearance) root.appearance.setAccent(color)
        else DesktopTheme.applyAccent(color)
    }

    function setMood(mood, done) {
        if (DesktopTheme.moodNames.indexOf(mood) < 0) {
            if (done) done(false, "Unknown theme mood.")
            return
        }
        root.themeMood = mood
        if (root.appearance) root.appearance.chooseMood(mood)
        else DesktopTheme.applyMood(mood)
        root.writeTheme("settings.saveThemeMood", { mood: mood }, done)
    }

    function setAccent(color, done) {
        if (DesktopTheme.accentNames.indexOf(color) < 0) {
            if (done) done(false, "Unknown accent color.")
            return
        }
        root.accentColor = color
        root.showAccent(color)
        root.writeTheme("settings.saveAccentColor", { color: color }, done)
    }

    function writeTheme(name, parameters, done) {
        root.themeError = ""
        root.themeChanged()
        actions.call(name, parameters, reply => {
            if (!reply.ok) {
                root.themeError = reply.error
                root.themeChanged()
            }
            if (done) done(reply.ok, reply.error)
        })
    }

    // ---- Audio and player preferences ----

    function loadAudioPreferences() {
        audioDocument.refresh()
    }

    function saveAudioPreferences(changes, done) {
        audioDocument.change(changes, done)
    }

    function loadPlayerPreferences() {
        playerDocument.refresh()
    }

    function savePlayerPreferences(changes, done) {
        playerDocument.change(changes, done)
    }

    function refreshEnginePreferences() {
        const engine = root.controller ? root.controller.musicEngine : null
        if (engine && typeof engine.refreshPreferences === "function") engine.refreshPreferences()
    }

    ClientActions {
        id: actions
        client: root.client
    }

    ClientRead {
        id: settingsRead
        client: root.client
        name: "settings.list"
        held: root.held
        onChanged: root.applySettings()
        onLoadingChanged: root.applySettings()
    }

    ClientRead {
        id: moodRead
        client: root.client
        name: "settings.themeMood"
        held: root.held
        onChanged: root.applyTheme()
        onLoadingChanged: root.applyTheme()
    }

    ClientRead {
        id: accentRead
        client: root.client
        name: "settings.accentColor"
        held: root.held
        onChanged: root.applyTheme()
        onLoadingChanged: root.applyTheme()
    }

    SettingsDocument {
        id: audioDocument
        client: root.client
        name: "settings.audio"
        held: root.held
        onAnswered: root.audioAnswered()
        onSaved: root.refreshEnginePreferences()
    }

    SettingsDocument {
        id: playerDocument
        client: root.client
        name: "settings.player"
        held: root.held
        onSaved: root.refreshEnginePreferences()
    }
}
