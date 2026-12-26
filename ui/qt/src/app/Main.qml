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
    readonly property var engine: app.controller && app.controller.videoEngine ? app.controller.videoEngine : null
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
    readonly property bool playerOpen: app.controller ? app.controller.playerOpen === true : false
    readonly property bool playerCoversShell: app.desktopMode && app.playerOpen
    /** The desktop player fills the screen. */
    property bool playerFullscreen: false
    /** In full screen the picture lies in mpv's own window; without one the app's window fills the screen. */
    readonly property bool nativeFullscreen: app.engine !== null && app.engine.nativeWindowPossible === true
    readonly property bool playerAboveNativeWindow: app.playerCoversShell && app.playerFullscreen && app.nativeFullscreen
    /** What the app's window goes back to after a film that filled the screen in it. */
    property int visibilityBeforeFilm: Window.Windowed

    /** Ends the application once playback has stopped. True when a window may already close. */
    function quit() {
        if (!app.allowClose && app.controller && typeof app.controller.shutdown === "function"
                && app.controller.shutdownComplete !== true) {
            if (!app.shutdownInProgress) {
                app.shutdownInProgress = true;
                shutdownLimit.start();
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
        // The app's window would rise above mpv's, while the controls stay on the screen.
        app.menu.activate(!app.desktopMode ? tvWindowObject
            : app.playerAboveNativeWindow ? desktopPlayerWindowObject : desktopWindowObject);
    }

    function finishShutdown() {
        app.allowClose = true;
        Qt.quit();
    }

    /** Playback has stopped. The server keeps a film's encoded session until it hears that it is over. */
    function finishAfterRelease() {
        if (app.engine === null || app.engine.releasing !== true) app.finishShutdown();
    }

    /** A server that does not answer keeps nobody from quitting. */
    property Timer shutdownTimer: Timer {
        id: shutdownLimit
        interval: 5000
        onTriggered: app.finishShutdown()
    }

    property QtObject releaseConnection: Connections {
        target: app.controller && app.controller.shutdownComplete === true ? app.engine : null
        ignoreUnknownSignals: true
        function onReleased() { app.finishAfterRelease(); }
    }

    function togglePlayerFullscreen() {
        if (!app.playerCoversShell) return;
        if (app.nativeFullscreen) {
            app.playerFullscreen = !app.playerFullscreen;
        } else if (app.playerFullscreen) {
            desktopWindowObject.visibility = app.visibilityBeforeFilm === Window.FullScreen
                ? Window.Windowed : app.visibilityBeforeFilm;
        } else {
            app.visibilityBeforeFilm = desktopWindowObject.visibility;
            desktopWindowObject.visibility = Window.FullScreen;
        }
    }

    /** Without mpv's own window the player fills the screen when the app's window does, whoever changed that. */
    function followWindowVisibility() {
        const visibility = desktopWindowObject.visibility;
        if (!app.playerCoversShell || app.nativeFullscreen
                || visibility === Window.Hidden || visibility === Window.Minimized) return;
        app.playerFullscreen = visibility === Window.FullScreen;
    }

    /** The shell below also gives itself the focus while it is disabled, such as for another account. */
    function focusPlayer() {
        if (!app.playerCoversShell) return;
        if (app.playerAboveNativeWindow) playerPlace.forceActiveFocus();
        else desktopPlayerOverlay.focusInitial();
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

    // A film would play on out of view.
    property QtObject windowHideableBinding: Binding {
        target: app.menu
        property: "windowHideable"
        value: desktopWindowObject.visible && !app.playerOpen
    }

    // The TV shell always has mpv's own window where there can be one.
    property QtObject renderContextBinding: Binding {
        target: app.engine
        property: "usesRenderContext"
        value: app.desktopMode && !app.playerFullscreen
    }

    // A film in a window leaves the monitor as it is.
    property QtObject fillsScreenBinding: Binding {
        target: app.engine
        property: "fillsScreen"
        value: !app.desktopMode || app.playerFullscreen
    }

    onDesktopModeChanged: {
        if (!app.desktopMode) app.playerFullscreen = false;
    }

    onPlayerCoversShellChanged: {
        if (app.playerCoversShell) app.followWindowVisibility();
        // The shell then gives the focus back to the item that had it.
        else Qt.callLater(desktopRootObject.forceActiveFocus);
    }

    property QtObject shutdownConnection: Connections {
        target: app.controller
        ignoreUnknownSignals: true
        function onShutdownFinished() { app.finishAfterRelease(); }
        function onPlayerOpenChanged() {
            if (!app.desktopMode || app.nativeFullscreen) {
                app.playerFullscreen = false;
            } else if (app.controller.playerOpen === true) {
                app.visibilityBeforeFilm = desktopWindowObject.visibility;
            } else if (app.playerFullscreen) {
                desktopWindowObject.visibility = app.visibilityBeforeFilm;
                app.playerFullscreen = false;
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
        // It stays below mpv's window: shown again, a compositor may put it in another place.
        visible: app.desktopMode && !app.windowHidden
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
            enabled: !app.playerCoversShell
            controller: app.controller
            uiMode: app.uiMode
            authComponent: Component {
                DesktopAuthRoot {
                    anchors.fill: parent
                }
            }
        }

        FocusScope {
            id: playerPlace
            objectName: "desktopPlayerPlace"
            anchors.fill: desktopRootObject
            visible: app.playerCoversShell
            z: 50
            // mpv's window has the keyboard in full screen, unless the user goes back to this one.
            Keys.forwardTo: app.playerAboveNativeWindow ? [desktopPlayerOverlay] : []
            onFocusChanged: if (!focus) Qt.callLater(app.focusPlayer)

            Rectangle {
                anchors.fill: parent
                color: "black"
            }

            DesktopVideoPlayerOverlay {
                id: desktopPlayerOverlay
                objectName: "desktopVideoPlayer"
                parent: app.playerAboveNativeWindow ? desktopPlayerWindowObject.contentItem : playerPlace
                controller: app.controller
                active: app.playerCoversShell
                fullscreen: app.playerFullscreen
                onFullscreenRequested: app.togglePlayerFullscreen()
            }
        }

        onVisibilityChanged: app.followWindowVisibility()
        onClosing: function(close) { app.handleClosing(close); }
    }

    /** The surface above mpv's own window, which holds the player in full screen. */
    property Window desktopPlayerWindow: Window {
        id: desktopPlayerWindowObject
        objectName: "desktopPlayerWindow"
        screen: desktopWindowObject.screen
        visible: app.playerAboveNativeWindow
        title: Qt.application.displayName
        color: "transparent"
        flags: Qt.Window | Qt.FramelessWindowHint | Qt.WindowStaysOnTopHint
        x: Screen.virtualX
        y: Screen.virtualY
        width: Screen.width
        height: Screen.height

        onClosing: function(close) {
            close.accepted = false;
            if (app.controller && typeof app.controller.requestLeavePlayer === "function") {
                app.controller.requestLeavePlayer();
            }
        }
    }
}
