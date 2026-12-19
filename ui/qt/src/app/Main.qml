import QtQuick
import Baander.Theme
import Baander.Screens
import Baander.DesktopTheme
import Baander.Desktop.Shell
import Baander.Desktop.Auth

/**
 * One process hosts both shells: the TV full-screen/overlay window (AppRoot) and the normal
 * resizable desktop window (DesktopRoot). Switching uiModeController.mode only changes which
 * window is visible, keeping the controller, engines, queue and live sockets intact in both.
 */
QtObject {
    id: app
    readonly property var controller: typeof appController !== "undefined" ? appController : null
    readonly property var overlay: typeof playbackOverlay !== "undefined" ? playbackOverlay : null
    readonly property var uiMode: typeof uiModeController !== "undefined" ? uiModeController : null
    readonly property bool desktopMode: app.uiMode ? String(app.uiMode.mode) === "desktop" : true
    property bool allowClose: false
    property bool shutdownInProgress: false

    function handleClosing(close) {
        if (app.allowClose) {
            close.accepted = true;
            Qt.callLater(Qt.quit);
            return;
        }
        if (app.controller && typeof app.controller.shutdown === "function"
                && app.controller.shutdownComplete !== true) {
            close.accepted = false;
            if (!app.shutdownInProgress) {
                app.shutdownInProgress = true;
                app.controller.shutdown();
            }
            return;
        }
        app.allowClose = true;
        close.accepted = true;
        Qt.callLater(Qt.quit);
    }

    function finishShutdown() {
        app.allowClose = true;
        Qt.quit();
    }

    property QtObject shutdownConnection: Connections {
        target: app.controller
        ignoreUnknownSignals: true
        function onShutdownFinished() { app.finishShutdown(); }
    }

    property Window tvWindow: Window {
        id: tvWindowObject
        objectName: "tvWindow"
        width: Theme.canvas.width
        height: Theme.canvas.height
        visible: !app.desktopMode
        title: Qt.application.displayName
        color: Theme.color.background

        AppRoot {
            anchors.fill: parent
            controller: app.controller
            playbackOverlay: app.overlay
        }

        onClosing: function(close) { app.handleClosing(close); }
    }

    property Window desktopWindow: Window {
        id: desktopWindowObject
        objectName: "desktopWindow"
        width: DesktopTheme.layout.windowDefaultWidth
        height: DesktopTheme.layout.windowDefaultHeight
        minimumWidth: DesktopTheme.layout.windowMinWidth
        minimumHeight: DesktopTheme.layout.windowMinHeight
        visible: app.desktopMode
        title: Qt.application.displayName
        color: DesktopTheme.color.background

        DesktopRoot {
            objectName: "desktopRoot"
            anchors.fill: parent
            controller: app.controller
            uiMode: app.uiMode
            playbackOverlay: app.overlay
            authComponent: Component {
                DesktopAuthRoot {
                    anchors.fill: parent
                }
            }
        }

        onClosing: function(close) { app.handleClosing(close); }
    }
}
