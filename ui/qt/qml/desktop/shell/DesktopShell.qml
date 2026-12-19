import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

/**
 * Desktop shell layout: left sidebar, routed main content, collapsible right context panel,
 * bottom now-playing bar, toast overlay and keyboard shortcut hooks. All playback state comes
 * from the shared AppController; navigation stays in one route/history model.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var uiMode: typeof uiModeController !== "undefined" ? uiModeController : null
    property var playbackOverlay: null
    property var auth: null
    property bool isAdmin: false
    property bool contextPanelOpen: true
    property bool shortcutsOpen: false
    property bool lyricsFullscreenOpen: false
    property alias activeContextTab: contextPanel.activeTab
    property alias router: router
    property alias sidebar: sidebar
    property alias routeView: routeView
    property alias contextPanel: contextPanel
    property alias nowPlayingBar: nowPlayingBar
    property alias toasts: toasts
    property alias shortcutsOverlay: shortcutsOverlay
    property alias lyricsOverlay: lyricsOverlay

    signal searchRequested()
    signal toggleSidebarRequested()
    signal toggleContextPanelRequested()
    signal shortcutsHelpRequested()
    signal switchToTvRequested()
    signal switchToDesktopRequested()
    signal notificationRequested(string text)

    anchors.fill: parent
    focus: true

    DesktopRouter {
        id: router
    }

    function navigate(path) { router.navigate(path); }
    function replace(path) { router.replace(path); }
    function back() { return router.back(); }
    function forward() { return router.forward(); }

    function switchToTv() {
        if (root.uiMode && typeof root.uiMode.switchToTv === "function") root.uiMode.switchToTv();
        else root.switchToTvRequested();
    }

    function switchToDesktop() {
        if (root.uiMode && typeof root.uiMode.switchToDesktop === "function") root.uiMode.switchToDesktop();
        else root.switchToDesktopRequested();
    }

    function toggleMode() {
        if (root.uiMode && typeof root.uiMode.isDesktop === "boolean") {
            if (root.uiMode.isDesktop) root.switchToTv();
            else root.switchToDesktop();
        } else {
            root.switchToTv();
        }
    }

    function notify(text, kind) {
        const message = String(text === undefined || text === null ? "" : text);
        if (message.length === 0) return;
        toasts.notify(message, kind);
        root.notificationRequested(message);
    }

    function focusSearch() {
        sidebar.focusSearch();
        root.searchRequested();
    }

    function toggleSidebar() {
        sidebar.toggleCollapsed();
        root.toggleSidebarRequested();
    }

    function toggleContextPanel() {
        root.contextPanelOpen = !root.contextPanelOpen;
        root.toggleContextPanelRequested();
    }

    function showContextTab(tab) {
        contextPanel.activeTab = tab;
        root.contextPanelOpen = true;
    }

    function openShortcutsHelp() {
        root.shortcutsOpen = true;
        root.shortcutsHelpRequested();
    }

    function closeShortcutsHelp() {
        root.shortcutsOpen = false;
    }

    function openFullscreenLyrics() {
        root.lyricsFullscreenOpen = true;
        Qt.callLater(function() {
            if (lyricsOverlay && typeof lyricsOverlay.focusInitial === "function") lyricsOverlay.focusInitial();
        });
    }

    function closeFullscreenLyrics() {
        root.lyricsFullscreenOpen = false;
        root.forceActiveFocus();
    }

    function toggleFullscreenLyrics() {
        if (root.lyricsFullscreenOpen) root.closeFullscreenLyrics();
        else root.openFullscreenLyrics();
    }

    function toggleFullScreen() {
        const window = root.Window.window;
        if (!window) return;
        window.visibility = window.visibility === Window.FullScreen ? Window.Windowed : Window.FullScreen;
    }

    function focusInitial() {
        if (routeView.currentScreen) routeView.focusInitial();
        else root.forceActiveFocus();
    }

    Shortcut {
        sequence: "Ctrl+K"
        onActivated: root.focusSearch()
    }
    Shortcut {
        sequence: "Ctrl+F"
        onActivated: root.focusSearch()
    }
    Shortcut {
        sequence: "Ctrl+B"
        onActivated: root.toggleSidebar()
    }
    Shortcut {
        sequence: "Ctrl+J"
        onActivated: root.toggleContextPanel()
    }
    Shortcut {
        sequence: "F1"
        onActivated: root.openShortcutsHelp()
    }
    Shortcut {
        sequence: "Ctrl+Shift+M"
        onActivated: root.toggleMode()
    }
    Shortcut {
        sequence: "Ctrl+Shift+L"
        onActivated: root.toggleFullscreenLyrics()
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    Item {
        id: topArea
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.bottom: nowPlayingBar.top

        DesktopSidebar {
            id: sidebar
            objectName: "desktopSidebar"
            anchors.left: parent.left
            anchors.top: parent.top
            anchors.bottom: parent.bottom
            router: router
            controller: root.controller
            isAdmin: root.isAdmin
            onSwitchToTvRequested: root.switchToTv()
        }

        Item {
            id: contentHost
            anchors.left: sidebar.right
            anchors.top: parent.top
            anchors.bottom: parent.bottom
            anchors.right: root.contextPanelOpen ? contextPanel.left : parent.right

            DesktopRouteView {
                id: routeView
                objectName: "desktopRouteView"
                anchors.fill: parent
                router: router
                controller: root.controller
            }
        }

        DesktopContextPanel {
            id: contextPanel
            objectName: "desktopContextPanel"
            anchors.right: parent.right
            anchors.top: parent.top
            anchors.bottom: parent.bottom
            visible: root.contextPanelOpen
            enabled: visible
            controller: root.controller
            onCloseRequested: root.toggleContextPanel()
            onFullscreenLyricsRequested: root.openFullscreenLyrics()
        }
    }

    DesktopNowPlayingBar {
        id: nowPlayingBar
        objectName: "desktopNowPlayingBar"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        controller: root.controller
        onQueueRequested: root.showContextTab("queue")
        onLyricsRequested: root.showContextTab("lyrics")
        onContextToggleRequested: root.toggleContextPanel()
        onFullscreenRequested: root.toggleFullScreen()
    }

    DesktopLyricsOverlay {
        id: lyricsOverlay
        objectName: "desktopLyricsOverlay"
        anchors.fill: parent
        z: 1400
        visible: root.lyricsFullscreenOpen
        enabled: visible
        controller: root.controller
        onCloseRequested: root.closeFullscreenLyrics()
    }

    DesktopToastOverlay {
        id: toasts
        objectName: "desktopToasts"
        anchors.fill: parent
        z: 1500
    }

    DesktopShortcutsOverlay {
        id: shortcutsOverlay
        objectName: "desktopShortcutsOverlay"
        anchors.fill: parent
        open: root.shortcutsOpen
        onCloseRequested: root.closeShortcutsHelp()
    }
}
