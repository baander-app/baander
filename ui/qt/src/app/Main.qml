import QtQuick
import Baander.Theme
import Baander.Screens
import Baander.DesktopTheme
import Baander.Desktop.Shell
import Baander.Desktop.Screens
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
    // The desktop window draws its own title bar outside macOS, where the native traffic
    // lights stay in the system frame.
    readonly property bool customWindowChrome: Qt.platform.os !== "osx"
    /** The commands of the tray and the menus; the window carries out what concerns it. */
    readonly property var menu: typeof applicationMenu !== "undefined" ? applicationMenu : null
    /** The tray's menu took the desktop window out of view. */
    property bool windowHidden: false
    property bool allowClose: false
    property bool shutdownInProgress: false
    property bool playerFullscreen: false
    readonly property bool playerOpen: app.controller ? app.controller.playerOpen === true : false

    /** Ends the application once playback has stopped. True when a window may already close. */
    function quit() {
        if (!app.allowClose && app.controller && typeof app.controller.shutdown === "function"
                && app.controller.shutdownComplete !== true) {
            if (!app.shutdownInProgress) {
                app.shutdownInProgress = true;
                app.controller.shutdown();
            }
            return false;
        }
        app.allowClose = true;
        Qt.callLater(Qt.quit);
        return true;
    }

    function handleClosing(close) {
        close.accepted = app.quit();
    }

    function showWindow() {
        app.windowHidden = false;
        const window = !app.desktopMode ? tvWindowObject
            : desktopWindowObject.visible ? desktopWindowObject : desktopPlayerWindowObject;
        app.menu.activate(window);
    }

    function finishShutdown() {
        app.allowClose = true;
        Qt.quit();
    }

    function togglePlayerFullscreen() {
        if (!app.playerOpen) return;
        app.playerFullscreen = !app.playerFullscreen;
    }

    function toggleFullScreen() {
        if (app.playerOpen) app.togglePlayerFullscreen();
        else if (app.desktopMode) desktopRootObject.shell.toggleFullScreen();
    }

    property QtObject menuConnection: Connections {
        target: app.menu
        function onShowRequested() { app.showWindow(); }
        function onHideRequested() { app.windowHidden = true; }
        function onSettingsRequested() {
            app.showWindow();
            desktopRootObject.navigate("/settings");
        }
        function onFullScreenRequested() { app.toggleFullScreen(); }
        function onQuitRequested() { app.quit(); }
    }

    property QtObject settingsReachableBinding: Binding {
        target: app.menu
        property: "settingsReachable"
        value: app.desktopMode && !app.playerOpen && desktopRootObject.admitted
    }

    // mpv draws the video in a window of its own, which would stay behind the hidden one.
    property QtObject windowHideableBinding: Binding {
        target: app.menu
        property: "windowHideable"
        value: desktopWindowObject.visible && !app.playerOpen
    }

    onDesktopModeChanged: {
        if (!app.desktopMode) app.playerFullscreen = false;
    }

    property QtObject shutdownConnection: Connections {
        target: app.controller
        ignoreUnknownSignals: true
        function onShutdownFinished() { app.finishShutdown(); }
        function onPlayerOpenChanged() {
            const open = app.controller ? app.controller.playerOpen === true : false;
            if (!open) {
                app.playerFullscreen = false;
            } else if (app.desktopMode) {
                // Enter playback as a full-screen takeover so the transparent top-layer player
                // window never spawns as a small window stacked over the app shell.
                app.playerFullscreen = true;
            }
        }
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
        visible: app.desktopMode && !app.windowHidden && !(app.playerFullscreen && app.playerOpen)
        title: Qt.application.displayName
        flags: app.customWindowChrome ? (Qt.Window | Qt.FramelessWindowHint) : Qt.Window
        color: DesktopTheme.color.background

        DesktopTitleBar {
            id: desktopTitleBar
            objectName: "desktopTitleBar"
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            menu: app.menu
            visible: app.customWindowChrome && desktopWindowObject.visibility !== Window.FullScreen
            height: visible ? implicitHeight : 0
            z: 100
        }

        Shortcut {
            sequences: [StandardKey.Quit]
            // The menu bar of macOS has this key.
            enabled: app.customWindowChrome
            onActivated: app.quit()
        }

        DesktopResizeHandles {
            objectName: "desktopResizeHandles"
            anchors.fill: parent
            enabled: app.customWindowChrome
            z: 110
        }

        DesktopRoot {
            id: desktopRootObject
            objectName: "desktopRoot"
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: desktopTitleBar.bottom
            anchors.bottom: parent.bottom
            controller: app.controller
            uiMode: app.uiMode
            authComponent: Component {
                DesktopAuthRoot {
                    anchors.fill: parent
                }
            }
        }

        onClosing: function(close) { app.handleClosing(close); }
    }

    property Window desktopPlayerWindow: Window {
        id: desktopPlayerWindowObject
        objectName: "desktopPlayerWindow"
        readonly property bool expanded: app.playerFullscreen && app.playerOpen
        readonly property var targetScreen: desktopWindowObject.screen
        screen: desktopWindowObject.screen
        visible: app.desktopMode && app.playerOpen
        title: Qt.application.displayName
        color: "transparent"
        flags: Qt.Window | Qt.FramelessWindowHint | Qt.WindowStaysOnTopHint
        x: expanded && targetScreen ? targetScreen.virtualX : desktopWindowObject.x
        y: expanded && targetScreen ? targetScreen.virtualY : desktopWindowObject.y
        width: expanded && targetScreen ? targetScreen.width : desktopWindowObject.width
        height: expanded && targetScreen ? targetScreen.height : desktopWindowObject.height

        DesktopVideoPlayerOverlay {
            id: desktopPlayerOverlay
            objectName: "desktopVideoPlayer"
            anchors.fill: parent
            controller: app.controller
            targetWindow: desktopWindowObject
            active: app.desktopMode && app.playerOpen
            fullscreen: app.playerFullscreen
            onFullscreenRequested: app.togglePlayerFullscreen()
        }

        onClosing: function(close) {
            close.accepted = false;
            if (app.controller && typeof app.controller.requestLeavePlayer === "function") {
                app.controller.requestLeavePlayer();
            }
        }
    }
}
