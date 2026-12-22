import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Desktop preference bootstrap mirroring the web preference session: loads the saved theme
 * mood/accent, player preferences and layout preferences. Layout changes are saved with the
 * web's `{payload, version}` shape, one save at a time so that two quick changes never meet each
 * other's version; the shared MusicEngine refreshes from its own API client.
 * It also tells the user when the chosen audio output goes away and comes back.
 */
QtObject {
    id: root

    property var api: null
    property var controller: null
    property bool ready: false
    property bool layoutLoaded: false
    property int layoutVersion: 0
    /** The latest layout the server has not taken yet, or null. */
    property var unsavedLayout: null
    property bool savingLayout: false
    /** A layout save that met a newer server version, for SettingsConflictDialog, or null. */
    property var conflict: null
    /** Counts the `sync` calls; an answer to an earlier one may belong to another account. */
    property int serial: 0

    signal layoutLoadedSignal(var payload)

    property Connections audioOutputNotices: Connections {
        target: root.controller && root.controller.musicEngine && root.controller.musicEngine.audioOutputs
            ? root.controller.musicEngine.audioOutputs : null
        ignoreUnknownSignals: true
        function onLost(label) { DesktopToasts.show(label + " is not connected. Music plays on the system default.", "info") }
        function onReturned(label) { DesktopToasts.show("Music plays on " + label + " again.", "info") }
    }

    function hasApi() {
        return root.api !== null && root.api !== undefined && typeof root.api.get === "function"
    }

    function refreshEngineIfAvailable() {
        if (!root.controller) return
        const engine = root.controller.musicEngine
        if (engine && typeof engine.refreshPreferences === "function") engine.refreshPreferences()
    }

    /** Reads everything for the account that is signed in now. */
    function sync() {
        if (!root.hasApi()) return
        const serial = ++root.serial
        root.layoutLoaded = false
        root.layoutVersion = 0
        root.unsavedLayout = null
        root.savingLayout = false
        root.conflict = null

        root.readTheme(() => {})
        root.api.get("/api/user/player-preferences/", function(response) {
            if (serial === root.serial && response && response.ok) root.refreshEngineIfAvailable()
        })
        root.readLayout(() => {})
    }

    /**
     * Reads the theme and the layout again after another client changed them; `done(ok)` as in
     * DesktopLiveReload. The music engine follows its preferences itself.
     */
    function refresh(done) {
        let pending = 2
        let read = true
        const finish = ok => {
            read = read && ok
            if (--pending === 0) done(read)
        }
        root.readTheme(finish)
        root.readLayout(finish)
    }

    function readTheme(done) {
        const serial = root.serial
        let pending = 2
        let read = true
        const answered = (response, key, known, apply) => {
            const ok = serial === root.serial && Boolean(response) && response.ok === true
            const payload = ok ? response.data || {} : {}
            const value = payload.data && payload.data[key] !== undefined ? payload.data[key] : payload[key]
            if (typeof value === "string" && known.indexOf(value) >= 0) apply(value)
            read = read && ok
            if (--pending === 0) done(read)
        }
        root.api.get("/api/user/theme-mood/", response =>
            answered(response, "mood", DesktopTheme.moodNames, mood => DesktopTheme.applyMood(mood)))
        root.api.get("/api/user/accent-color/", response =>
            answered(response, "color", DesktopTheme.accentNames, color => DesktopTheme.applyAccent(color)))
    }

    function readLayout(done) {
        const serial = root.serial
        root.api.get("/api/user/layout-preferences/", function(response) {
            // The user's own newer choice wins; its save finds out whether the versions conflict.
            if (serial !== root.serial || root.unsavedLayout !== null) {
                done(false)
                return
            }
            const ok = Boolean(response) && response.ok === true
            const entry = ok && response.data ? response.data.data : null
            root.layoutLoaded = true
            if (entry && entry.payload && typeof entry.payload === "object") {
                const known = root.layoutVersion
                if (typeof entry.version === "number") root.layoutVersion = entry.version
                if (known === 0 || known !== root.layoutVersion) root.layoutLoadedSignal(entry.payload)
            }
            done(ok)
        })
    }

    function saveLayout(mode, activeTab) {
        if (!root.hasApi() || !root.layoutLoaded || typeof root.api.put !== "function") return
        if (mode !== "compact" && mode !== "expanded") return
        if (["queue", "lyrics", "details", "info"].indexOf(String(activeTab)) < 0) return
        root.unsavedLayout = { mode: mode, activeTab: activeTab }
        root.sendLayout()
    }

    function sendLayout() {
        if (root.unsavedLayout === null || root.savingLayout || root.conflict !== null) return
        const serial = root.serial
        const sent = root.unsavedLayout
        root.savingLayout = true
        root.api.put("/api/user/layout-preferences/", { payload: sent, version: root.layoutVersion }, function(response) {
            if (serial !== root.serial) return
            root.savingLayout = false
            if (response && response.status === 409) {
                root.conflict = { response: response, keep: root.keepLayout, adopt: root.adoptLayout }
                return
            }
            const entry = response && response.ok && response.data ? response.data.data : null
            if (entry && typeof entry.version === "number") root.layoutVersion = entry.version
            if (root.unsavedLayout === sent) root.unsavedLayout = null
            root.sendLayout()
        })
    }

    function keepLayout(version) {
        root.conflict = null
        root.layoutVersion = version
        root.sendLayout()
    }

    function adoptLayout() {
        root.conflict = null
        root.unsavedLayout = null
        root.layoutVersion = 0
        root.readLayout(() => {})
    }

    onApiChanged: if (root.ready && root.hasApi()) root.sync()
    Component.onCompleted: {
        root.ready = true
        if (root.hasApi()) root.sync()
    }
}
