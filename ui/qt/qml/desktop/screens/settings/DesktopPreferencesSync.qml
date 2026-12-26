import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Applies the theme and the layout that the account has saved, also when another client changes them, and
 * saves the layout chosen here. The music engine follows its preferences itself. It also tells the user when
 * the chosen audio output goes away and comes back.
 */
Item {
    id: root

    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var controller: null
    /** `DesktopAppearance`; without one the theme takes what the account has. */
    property var appearance: typeof desktopAppearance !== "undefined" ? desktopAppearance : null

    /** The server has answered, or could not. */
    readonly property bool layoutLoaded: layout.loaded || layout.errorMessage.length > 0
    property int layoutVersion: 0
    /** The last layout chosen here, which the shell shows already. */
    property var ownLayout: null
    readonly property alias conflict: layout.conflict

    signal layoutLoadedSignal(var payload)

    /** Reads what the music engine plays with, for the account that is signed in now. */
    function sync() {
        Qt.callLater(() => actions.call("settings.player", {}, reply => {
            const engine = root.controller ? root.controller.musicEngine : null
            if (reply.ok && engine && typeof engine.refreshPreferences === "function") engine.refreshPreferences()
        }))
    }

    function saveLayout(mode, activeTab) {
        if (!root.layoutLoaded) return
        if (mode !== "compact" && mode !== "expanded") return
        if (["queue", "lyrics", "details", "info"].indexOf(String(activeTab)) < 0) return
        root.ownLayout = { mode: mode, activeTab: activeTab }
        layout.save(root.ownLayout)
    }

    function applyLayout() {
        if (layout.version === root.layoutVersion) return
        root.layoutVersion = layout.version
        const own = root.ownLayout
        root.ownLayout = null
        if (own !== null && layout.payload.mode === own.mode && layout.payload.activeTab === own.activeTab) return
        if (layout.state.payload !== null) root.layoutLoadedSignal(layout.payload)
    }

    Component.onCompleted: if (root.visible) root.sync()

    ClientActions {
        id: actions
        client: root.client
    }

    SettingsDocument {
        id: layout
        client: root.client
        name: "settings.layout"
        active: root.visible
        onAnswered: root.applyLayout()
        // Another account may have the version of the one before.
        onLoadedChanged: if (!layout.loaded) root.layoutVersion = 0
    }

    ClientRead {
        id: moodRead
        client: root.client
        name: "settings.themeMood"
        active: root.visible
        onChanged: {
            const mood = moodRead.value ? moodRead.value.mood : ""
            if (DesktopTheme.moodNames.indexOf(mood) < 0) return
            if (root.appearance) root.appearance.readMood(mood)
            else DesktopTheme.applyMood(mood)
        }
    }

    ClientRead {
        id: accentRead
        client: root.client
        name: "settings.accentColor"
        active: root.visible
        onChanged: {
            const color = accentRead.value ? accentRead.value.color : ""
            if (DesktopTheme.accentNames.indexOf(color) < 0) return
            if (root.appearance) root.appearance.setAccent(color)
            else DesktopTheme.applyAccent(color)
        }
    }

    Connections {
        target: root.controller && root.controller.musicEngine && root.controller.musicEngine.audioOutputs
            ? root.controller.musicEngine.audioOutputs : null
        ignoreUnknownSignals: true
        function onLost(label) { DesktopToasts.show(label + " is not connected. Music plays on the system default.", "info") }
        function onReturned(label) { DesktopToasts.show("Music plays on " + label + " again.", "info") }
    }
}
