import QtQuick
import Baander.DesktopTheme

/**
 * Desktop preference bootstrap mirroring the web preference session: loads the saved theme
 * mood/accent, player preferences and layout preferences. Layout changes are saved with the
 * web's `{payload, version}` shape; the shared MusicEngine refreshes from its own API client.
 */
QtObject {
    id: root

    property var api: null
    property var controller: null
    property bool ready: false
    property bool layoutLoaded: false
    property int layoutVersion: 0
    property bool syncing: false

    signal layoutLoadedSignal(var payload)

    function hasApi() {
        return root.api !== null && root.api !== undefined && typeof root.api.get === "function"
    }

    function refreshEngineIfAvailable() {
        if (!root.controller) return
        const engine = root.controller.musicEngine
        if (engine && typeof engine.refreshPreferences === "function") engine.refreshPreferences()
    }

    function sync() {
        if (!root.hasApi() || root.syncing) return
        root.syncing = true
        let pending = 4
        const finish = function() {
            --pending
            if (pending <= 0) root.syncing = false
        }

        root.api.get("/api/user/theme-mood/", function(response) {
            if (response && response.ok) {
                const payload = response.data || {}
                const mood = payload.mood !== undefined ? payload.mood
                    : (payload.data ? payload.data.mood : undefined)
                if (typeof mood === "string" && DesktopTheme.moodNames.indexOf(mood) >= 0) {
                    DesktopTheme.applyMood(mood)
                }
            }
            finish()
        })

        root.api.get("/api/user/accent-color/", function(response) {
            if (response && response.ok) {
                const payload = response.data || {}
                const color = payload.data && payload.data.color !== undefined ? payload.data.color : payload.color
                if (typeof color === "string" && DesktopTheme.accentNames.indexOf(color) >= 0) {
                    DesktopTheme.applyAccent(color)
                }
            }
            finish()
        })

        root.api.get("/api/user/player-preferences/", function(response) {
            if (response && response.ok) root.refreshEngineIfAvailable()
            finish()
        })

        root.api.get("/api/user/layout-preferences/", function(response) {
            if (response && response.ok && response.status !== 204 && response.data) {
                const payload = response.data.payload && typeof response.data.payload === "object"
                    ? response.data.payload : null
                if (payload && typeof response.data.version === "number") root.layoutVersion = response.data.version
                root.layoutLoaded = true
                if (payload) root.layoutLoadedSignal(payload)
            } else {
                root.layoutLoaded = true
            }
            finish()
        })
    }

    function saveLayout(mode, activeTab, done) {
        if (!root.hasApi() || !root.layoutLoaded || typeof root.api.put !== "function") return
        if (mode !== "compact" && mode !== "expanded") return
        if (["queue", "lyrics", "details", "info"].indexOf(String(activeTab)) < 0) return
        root.api.put("/api/user/layout-preferences/", {
            payload: { mode: mode, activeTab: activeTab },
            version: root.layoutVersion
        }, function(response) {
            if (response && response.ok && response.data && typeof response.data.version === "number") {
                root.layoutVersion = response.data.version
            }
            if (done) done(response && response.ok)
        })
    }

    onApiChanged: if (root.ready && root.hasApi()) root.sync()
    Component.onCompleted: {
        root.ready = true
        if (root.hasApi()) root.sync()
    }
}
