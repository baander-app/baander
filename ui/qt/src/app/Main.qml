import QtQuick
import QtQuick.Controls.Basic
import Baander.Theme
import Baander.Desktop.Components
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
    readonly property var tray: typeof trayIcon !== "undefined" ? trayIcon : null
    readonly property var localSettings: typeof desktopSettings !== "undefined" ? desktopSettings : null
    readonly property var appearance: typeof desktopAppearance !== "undefined" ? desktopAppearance : null
    readonly property var placement: typeof windowPlacement !== "undefined" ? windowPlacement : null
    /** The desktop window has the size and the place it opens with. */
    property bool placed: app.placement === null
    /** The TV mode's window is not a surface of the screen yet. One that is shown before stays a window with a title bar. */
    property bool tvWindowHeld: false
    property bool opensMaximized: false
    /** The desktop window is out of view, and the tray's menu brings it back. */
    property bool windowHidden: false
    /** Music or a station, not on another device. */
    readonly property bool musicPlaysHere: {
        const item = app.controller ? app.controller.nowPlaying : undefined;
        return item !== undefined && item.playing === true && item.remote !== true && item.kind !== "video";
    }
    property bool allowClose: false
    property bool shutdownInProgress: false
    readonly property bool playerOpen: app.controller ? app.controller.playerOpen === true : false
    readonly property bool playerCoversShell: app.desktopMode && app.playerOpen
    /** Null until the desktop mode was used once. */
    readonly property DesktopRoot desktopRoot: desktopRootLoader.item as DesktopRoot
    readonly property Window shellWindow: app.desktopMode ? desktopWindowObject : tvWindowObject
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

    /** The desktop window only hides while music plays on, if the tray can bring it back. */
    function handleDesktopClosing(close) {
        const staysInTray = app.musicPlaysHere && !app.playerOpen && !app.shutdownInProgress
            && app.localSettings !== null && app.localSettings.keepPlayingWhenClosed
            && app.tray !== null && app.tray.isShown();
        if (!staysInTray) return app.handleClosing(close);
        close.accepted = false;
        app.windowHidden = true;
        if (app.localSettings.closingExplained()) return;
        app.tray.showMessage("closing", "Bånder keeps playing", "Use the tray icon to open the window again or to quit.");
        app.localSettings.setClosingExplained();
    }

    function leavePlayer() {
        if (app.controller && typeof app.controller.requestLeavePlayer === "function") app.controller.requestLeavePlayer();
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

    function showAppearance() {
        if (app.appearance) DesktopTheme.applyTheme(app.appearance.mood, app.appearance.accent);
    }

    Component.onCompleted: {
        app.showAppearance();
        if (app.placement) app.opensMaximized = app.placement.restore(desktopWindowObject);
        app.placed = true;
    }

    property QtObject appearanceConnection: Connections {
        target: app.appearance
        function onChanged() { app.showAppearance(); }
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
        // An open menu has the keys, and gives them back when it closes.
        if (DesktopKeys.holds(desktopTitleBar.Overlay.overlay, desktopWindowObject.activeFocusItem)) return;
        if (app.playerAboveNativeWindow) playerPlace.forceActiveFocus();
        else desktopPlayerOverlay.focusInitial();
    }

    function toggleFullScreen() {
        if (app.playerOpen) app.togglePlayerFullscreen();
        else if (app.desktopMode) app.desktopRoot.shell.toggleFullScreen();
    }

    property QtObject menuConnection: Connections {
        target: app.menu
        function onShowRequested() { app.showWindow(); }
        function onHideRequested() { app.windowHidden = true; }
        function onSettingsRequested() {
            app.showWindow();
            app.desktopRoot.navigate("/settings");
        }
        function onFullScreenRequested() { app.toggleFullScreen(); }
        function onTvModeRequested() {
            app.showWindow();
            app.desktopRoot.switchToTv();
        }
        function onMinimizeRequested() { app.shellWindow.showMinimized(); }
        function onZoomRequested() {
            if (app.shellWindow.visibility === Window.Windowed) app.shellWindow.showMaximized();
            else app.shellWindow.showNormal();
        }
        function onQuitRequested() { app.quit(); }
    }

    property QtObject arrivalsBinding: Binding {
        target: app.desktopRoot ? app.desktopRoot.shell.notificationCenter : null
        property: "watchesArrivals"
        value: app.desktopMode && app.desktopRoot !== null && app.desktopRoot.admitted && app.tray !== null
            && app.localSettings !== null && app.localSettings.desktopNotifications
    }

    property QtObject arrivalsConnection: Connections {
        target: app.desktopRoot ? app.desktopRoot.shell.notificationCenter : null
        function onArrived(title, text) {
            const inUse = desktopWindowObject.active && desktopWindowObject.visible && desktopWindowObject.visibility !== Window.Minimized;
            if (!inUse) app.tray.showMessage("notifications", title, text);
        }
    }

    property QtObject trayConnection: Connections {
        target: app.tray
        function onMessageClicked(purpose) {
            app.showWindow();
            // A film covers the shell and its panel.
            if (purpose === "notifications" && app.desktopRoot && app.desktopRoot.admitted && !app.playerCoversShell) app.desktopRoot.shell.notificationCenter.openPanel();
        }
    }

    // On macOS a click on the Dock's icon only activates the application, also when it is active already.
    property QtObject dockConnection: Connections {
        target: Qt.application
        enabled: Qt.platform.os === "osx"
        function onStateChanged() {
            if (Qt.application.state === Qt.ApplicationActive && app.windowHidden) app.showWindow();
        }
    }

    // mpv's own window has the keyboard while a film fills the screen.
    property QtObject playerKeyConnection: Connections {
        target: app.engine
        enabled: app.playerAboveNativeWindow
        ignoreUnknownSignals: true
        function onClientMessage(name, args) {
            if (name === "window" && args[0] === "close") app.leavePlayer();
            // The next Tab then moves through the controls themselves.
            if (name === "key" && args[0] === "tab") desktopPlayerWindowObject.requestActivate();
        }
    }

    property QtObject shellReachableBinding: Binding {
        target: app.menu
        property: "shellReachable"
        value: app.desktopMode && !app.playerOpen && app.desktopRoot !== null && app.desktopRoot.admitted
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

    // A film in a window leaves the monitor as it is, and so does one whose window is minimized.
    property QtObject fillsScreenBinding: Binding {
        target: app.engine
        property: "fillsScreen"
        value: !app.desktopMode || app.playerFullscreen
            && (app.nativeFullscreen || desktopWindowObject.visibility === Window.FullScreen)
    }

    onDesktopModeChanged: {
        if (!app.desktopMode) app.playerFullscreen = false;
    }

    onPlayerCoversShellChanged: {
        if (app.playerCoversShell) {
            // Another device may have started the film.
            if (app.windowHidden) app.showWindow();
            app.followWindowVisibility();
        }
        // The shell then gives the focus back to the item that had it.
        else if (app.desktopRoot) Qt.callLater(app.desktopRoot.forceActiveFocus);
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
        visibility: app.desktopMode || app.tvWindowHeld ? Window.Hidden : Window.FullScreen
        title: Qt.application.displayName
        color: Theme.color.background

        /**
         * The pages are laid out on a canvas and drawn as large as this screen is, so that a size of the TV mode shows the
         * same on every screen of one shape. A smaller size makes the canvas larger, and a wider or higher screen makes it wider or higher.
         */
        Item {
            id: tvCanvas
            objectName: "tvCanvas"
            readonly property real room: Theme.canvas[app.uiMode?.tvSize] ?? Theme.canvas.normal
            readonly property real factor: Math.max(0.1, Math.min(tvWindowObject.width / Theme.canvas.width, tvWindowObject.height / Theme.canvas.height) / tvCanvas.room)
            width: tvWindowObject.width / tvCanvas.factor
            height: tvWindowObject.height / tvCanvas.factor
            scale: tvCanvas.factor
            transformOrigin: Item.TopLeft

            /** Made for the first switch to the TV mode, and kept from then on. */
            Loader {
                id: tvRootLoader
                objectName: "tvRootLoader"
                anchors.fill: parent
                focus: true
                active: !app.desktopMode || tvRootLoader.item !== null
                sourceComponent: AppRoot {
                    focus: true
                    canvasFactor: tvCanvas.factor
                    controller: app.controller
                    playbackOverlay: app.overlay
                }
            }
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
        visible: app.placed && app.desktopMode && !app.windowHidden
        onVisibleChanged: {
            if (!desktopWindowObject.visible || !app.opensMaximized) return;
            app.opensMaximized = false;
            desktopWindowObject.showMaximized();
        }
        // What is open comes first, because a list of windows cuts the end.
        title: [app.desktopRoot && app.desktopRoot.admitted && !app.playerOpen ? app.desktopRoot.shell.openItem : "", Qt.application.displayName]
            .filter(name => name.length > 0).join(" · ")
        flags: app.customWindowChrome ? (Qt.Window | Qt.FramelessWindowHint) : Qt.Window
        color: DesktopTheme.color.background
        palette: DesktopPalette {}

        DesktopTitleBar {
            id: desktopTitleBar
            objectName: "desktopTitleBar"
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            menu: app.menu
            closeKey: app.playerCoversShell ? "" : "Ctrl+W"
            leftButtons: typeof windowButtons !== "undefined" ? windowButtons.left : []
            rightButtons: typeof windowButtons !== "undefined" ? windowButtons.right : ["minimize", "maximize", "close"]
            onFullScreenRequested: app.toggleFullScreen()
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

        Shortcut {
            sequences: [StandardKey.Close]
            onActivated: {
                if (app.playerCoversShell) app.leavePlayer();
                else desktopWindowObject.close();
            }
        }

        DesktopResizeHandles {
            objectName: "desktopResizeHandles"
            anchors.fill: parent
            enabled: app.customWindowChrome
            z: 110
        }

        /** As in the TV mode's window. */
        Loader {
            id: desktopRootLoader
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: desktopTitleBar.bottom
            anchors.bottom: parent.bottom
            active: app.desktopMode || desktopRootLoader.item !== null
            sourceComponent: DesktopRoot {
                objectName: "desktopRoot"
                enabled: !app.playerCoversShell
                // Without opacity nothing of it is drawn below the film, while it keeps its focus and its place.
                opacity: app.playerCoversShell ? 0 : 1
                controller: app.controller
                uiMode: app.uiMode
                authComponent: Component {
                    DesktopAuthRoot {
                        anchors.fill: parent
                    }
                }
            }
        }

        FocusScope {
            id: playerPlace
            objectName: "desktopPlayerPlace"
            anchors.fill: desktopRootLoader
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
        onClosing: function(close) { app.handleDesktopClosing(close); }
    }

    /** The surface above mpv's own window, which holds the player in full screen. */
    property Window desktopPlayerWindow: Window {
        id: desktopPlayerWindowObject
        objectName: "desktopPlayerWindow"
        screen: desktopWindowObject.screen
        visible: app.playerAboveNativeWindow
        title: Qt.application.displayName
        color: "transparent"
        palette: DesktopPalette {}
        flags: Qt.Window | Qt.FramelessWindowHint | Qt.WindowStaysOnTopHint
        x: Screen.virtualX
        y: Screen.virtualY
        width: Screen.width
        height: Screen.height

        onClosing: function(close) {
            close.accepted = false;
            app.leavePlayer();
        }

        Shortcut {
            sequences: [StandardKey.Close]
            onActivated: desktopPlayerWindowObject.close()
        }
    }
}
