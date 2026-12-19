import QtQuick
import Baander.Theme
import Baander.Screens

Window {
    id: window
    width: Theme.canvas.width
    height: Theme.canvas.height
    visible: true
    title: Qt.application.displayName
    color: Theme.color.background

    readonly property var controller: typeof appController !== "undefined" ? appController : null
    readonly property var overlay: typeof playbackOverlay !== "undefined" ? playbackOverlay : null
    property bool allowClose: false
    property bool shutdownInProgress: false

    AppRoot {
        anchors.fill: parent
        controller: window.controller
        playbackOverlay: window.overlay
    }

    onClosing: function(close) {
        if (window.allowClose) return;
        if (window.controller && typeof window.controller.shutdown === "function"
                && window.controller.shutdownComplete !== true) {
            close.accepted = false;
            if (!window.shutdownInProgress) {
                window.shutdownInProgress = true;
                window.controller.shutdown();
            }
            return;
        }
        window.allowClose = true;
    }

    Connections {
        target: window.controller
        ignoreUnknownSignals: true
        function onShutdownFinished() {
            window.allowClose = true;
            Qt.quit();
        }
    }
}
