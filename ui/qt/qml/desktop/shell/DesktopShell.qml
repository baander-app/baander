import QtQuick
import QtQuick.Controls.Basic
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

/**
 * Desktop shell layout: left sidebar, routed main content, collapsible right context panel,
 * bottom now-playing bar, toast overlay, quick search and keyboard shortcuts. All playback state
 * comes from the shared AppController; navigation stays in one route/history model.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var uiMode: typeof uiModeController !== "undefined" ? uiModeController : null
    property var auth: null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var live: typeof desktopLive !== "undefined" ? desktopLive : null
    property var localSettings: typeof desktopSettings !== "undefined" ? desktopSettings : null
    property var downloads: typeof desktopDownloads !== "undefined" ? desktopDownloads : null
    property bool isAdmin: false
    property bool contextPanelOpen: true
    /** The saved layout, `expanded` or `compact`: whether the panel is open in a wide window. */
    property string layoutMode: "expanded"
    /** Whether the sidebar is an icon rail in a wide window. */
    property bool sidebarRail: false
    /**
     * The page beside the sidebar and the panel gets too small, so the sidebar starts as an icon rail and the panel
     * covers the page.
     */
    readonly property bool narrow: root.width > 0 && root.width < DesktopTheme.scaled(DesktopTheme.layout.narrowWidth)
    property bool shortcutsOpen: false
    property bool lyricsFullscreenOpen: false
    property bool applyingLayout: false
    property bool ready: false
    /** Something other than a popup covers the page, and its keys and buttons with it. */
    readonly property bool covered: root.shortcutsOpen || root.lyricsFullscreenOpen || notificationCenter.panelOpen
    /** The control that had the focus when F6 left a part of the window. */
    readonly property var areaFocus: new Map()
    readonly property bool layoutReady: preferencesSync ? (preferencesSync.layoutLoaded || root.client === null) : true
    property alias activeContextTab: contextPanel.activeTab
    property alias router: router
    property alias sidebar: sidebar
    property alias routeView: routeView
    property alias contextPanel: contextPanel
    property alias nowPlayingBar: nowPlayingBar
    property alias toasts: toasts
    /** Null until the help was opened once. */
    readonly property Item shortcutsOverlay: shortcutsLoader.item
    property alias lyricsOverlay: lyricsOverlay
    property alias notificationsPanel: notificationsPanel
    property alias notificationCenter: notificationCenter
    property alias preferencesSync: preferencesSync
    property alias liveOutage: liveOutage
    property alias spotlight: spotlight
    property alias partyPresence: partyPresence
    readonly property var playback: nowPlayingBar.playbackState
    readonly property bool canUndoClearQueue: root.playback.canUndoClearQueue
    readonly property string queueClearedNotice: "Queue cleared"
    readonly property bool isSuperAdmin: root.auth !== null && root.auth.isSuperAdmin === true
    readonly property bool isGuest: root.auth !== null && root.auth.guest === true
    readonly property alias tvModeDialog: tvModeDialog
    readonly property alias pageNote: pageNote
    readonly property alias readAllDialog: readAllDialog
    /** The name of the open issue or book, or empty. */
    readonly property string openItem: routeView.currentScreen?.openItem ?? ""
    /** The page has the whole screen, as an open issue or book can. */
    readonly property bool pageFillsWindow: routeView.currentScreen !== null && routeView.currentScreen.fillsWindow === true
    /** The page has the room of the player bar as well, and steers what plays itself. */
    readonly property bool pageTakesPlayer: root.pageFillsWindow
        || routeView.currentScreen !== null && routeView.currentScreen.takesPlayer === true
    property int visibilityBeforePage: Window.Windowed
    property Item helpOpener: null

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

    Binding {
        target: IssueDownloads
        property: "client"
        value: root.client
    }

    Binding {
        target: BookDownloads
        property: "client"
        value: root.client
    }

    Binding {
        target: PageMarks
        property: "client"
        value: root.client
    }

    Connections {
        target: PageMarks
        function onNoteRequested(mark) { pageNote.write(mark); }
    }

    PageNote { id: pageNote }

    Binding {
        target: ReadingTitles
        property: "client"
        value: root.client
    }

    Connections {
        target: ReadingTitles
        function onReadAllAsked(publication) { readAllDialog.ask(publication); }
    }

    ReadAllDialog { id: readAllDialog }

    Binding {
        target: DesktopRadio
        property: "host"
        value: root.controller && root.controller.musicEngine ? root.controller.musicEngine.radio || null : null
    }

    DesktopNotificationCenter {
        id: notificationCenter
        client: root.client
    }

    PartyPresence {
        id: partyPresence
        client: root.client
        controller: root.controller
        router: router
    }

    DesktopLiveOutage {
        id: liveOutage
        readonly property string notice:
            "Live updates unavailable. What you see may be out of date until the connection recovers."
        live: root.live
        shown: root.visible && root.Window.window !== null && root.Window.window.visible
            && root.Window.window.visibility !== Window.Minimized
        onNoticeDue: root.notify(liveOutage.notice, "warning")
        onEntryDue: since => notificationCenter.outage = { since: since, isRead: false }
        onEnded: {
            toasts.dismiss(liveOutage.notice)
            notificationCenter.outage = null
        }
    }

    // Transfers and offline reports go on under every page.
    Connections {
        target: root.downloads
        // The signed-out downloads page has toasts of its own.
        enabled: root.visible
        ignoreUnknownSignals: true
        function onActionFailed(message) { root.notify(message, "error") }
        function onProgressDropped() {
            root.notify("The server no longer has a video you watched offline, so its progress was dropped.", "warning")
        }
    }

    DesktopPreferencesSync {
        id: preferencesSync
        client: root.client
        controller: root.controller
        onLayoutLoadedSignal: function(payload) { root.applyLayoutPreferences(payload) }
    }

    Item {
        id: tooltipHost
        objectName: "desktopTooltipHost"
        anchors.fill: parent
        z: 2000
    }

    DesktopShortcuts {
        id: shortcuts
        shell: root
    }

    Keys.onPressed: event => {
        const focused = root.Window.activeFocusItem;
        const page = routeView.currentScreen;
        // An open issue or book keeps its keys when a press on the player has taken the focus out of it.
        const isElsewhere = root.covered || focused instanceof TextInput || focused instanceof TextEdit;
        event.accepted = !isElsewhere && page !== null && typeof page.takesKey === "function" && page.takesKey(event, root.panelHasFocus());
        if (event.accepted) return;
        event.accepted = DesktopKeys.scrolls(event, root.scrolledArea());
        if (event.accepted || focused instanceof TextInput || focused instanceof TextEdit) return;
        event.accepted = shortcuts.handle(event);
    }

    // Whichever control cleared the queue, and only while it can come back.
    onCanUndoClearQueueChanged: {
        if (root.canUndoClearQueue) root.notify(root.queueClearedNotice, "info", "Undo", () => root.playback.undoClearQueue());
        else toasts.dismiss(root.queueClearedNotice);
    }

    onPageFillsWindowChanged: {
        const window = root.Window.window;
        if (!window) return;
        if (root.pageFillsWindow) {
            root.visibilityBeforePage = window.visibility;
            window.visibility = Window.FullScreen;
        } else if (window.visibility === Window.FullScreen) {
            window.visibility = root.visibilityBeforePage;
        }
    }

    // F11 and the system take a window out of full screen too.
    Connections {
        target: root.pageFillsWindow ? root.Window.window : null
        function onVisibilityChanged() {
            const visibility = root.Window.window.visibility;
            // The page may have gone just now, and with it the wish for the whole window.
            if (root.pageFillsWindow && (visibility === Window.Windowed || visibility === Window.Maximized)) routeView.currentScreen.fillsWindow = false;
        }
    }

    onNarrowChanged: {
        root.contextPanelOpen = !root.narrow && root.layoutMode === "expanded";
        sidebar.collapsed = root.narrow || root.sidebarRail;
    }

    Component.onCompleted: {
        DesktopTooltipLayer.host = tooltipHost
        DesktopToasts.host = root
        DesktopSelection.host = root
        root.ready = true
    }
    Component.onDestruction: {
        if (DesktopTooltipLayer.host === tooltipHost) DesktopTooltipLayer.host = null
        if (DesktopToasts.host === root) DesktopToasts.host = null
        if (DesktopSelection.host === root) DesktopSelection.host = null
    }

    /** Drops what the shell shows of the account before, and reads it for the one admitted now. */
    function loadAccount() {
        contextPanel.details.clear();
        toasts.clear();
        sidebar.restart();
        preferencesSync.sync();
        routeView.loadRoute();
        // The sign-in form had focus. It is gone, and the shell is only shown after this call.
        Qt.callLater(root.focusInitial);
    }

    function navigate(path) { router.navigate(path); }
    function replace(path) { router.replace(path); }
    function back() { return router.back(); }
    function forward() { return router.forward(); }

    /** Goes to the next part of the window, or with -1 to the previous: to the control the last visit left, or the first. */
    function goToArea(step) {
        const areas = [sidebar, routeView, contextPanel, nowPlayingBar, toasts]
            .filter(area => area.visible && (area !== toasts || toasts.count > 0));
        const focused = root.Window.activeFocusItem;
        const from = areas.findIndex(area => DesktopKeys.holds(area, focused));
        // A page that has just opened holds the focus itself, which shows no ring.
        if (from >= 0 && focused !== routeView.currentScreen) root.areaFocus.set(areas[from], focused);
        const area = areas[(Math.max(from, step < 0 ? 0 : -1) + step + areas.length) % areas.length];
        const last = root.areaFocus.get(area);
        const next = last && last.visible && last.enabled && DesktopKeys.holds(area, last) ? last : area.nextItemInFocusChain();
        areaReveal.focusByTab(DesktopKeys.holds(area, next) ? next : area, Qt.TabFocusReason);
    }

    /** The first time on this device it asks, because what leads there does not lead back. */
    function switchToTv() {
        if (root.uiMode && !root.uiMode.tvModeExplained()) tvModeDialog.open();
        else root.enterTvMode();
    }

    function enterTvMode() {
        if (root.uiMode) root.uiMode.switchToTv();
        else root.switchToTvRequested();
    }

    function switchToDesktop() {
        if (root.uiMode && typeof root.uiMode.switchToDesktop === "function") root.uiMode.switchToDesktop();
        else root.switchToDesktopRequested();
    }

    function notify(text, kind, actionText, action) {
        const message = String(text === undefined || text === null ? "" : text);
        if (message.length === 0) return;
        toasts.notify(message, kind, actionText, action);
        root.notificationRequested(message);
    }

    function focusSearch() {
        // An open issue or book has a search of its own.
        const page = routeView.currentScreen;
        if (page && typeof page.takesSearch === "function" && page.takesSearch()) return;
        sidebar.focusSearch();
        root.searchRequested();
    }

    function toggleSidebar() {
        sidebar.toggleCollapsed();
        root.toggleSidebarRequested();
    }

    function toggleContextPanel() {
        root.setContextPanelOpen(!root.contextPanelOpen);
        root.toggleContextPanelRequested();
        root.saveLayoutPreferences();
    }

    function setContextPanelOpen(open) {
        const hadFocus = root.panelHasFocus();
        root.contextPanelOpen = open;
        if (!root.narrow) root.layoutMode = open ? "expanded" : "compact";
        if (open && root.narrow) contextPanel.closeButton.forceActiveFocus();
        else if (!open && hadFocus) root.focusInitial();
    }

    /** What the scrolling keys move: the layer over the page, the panel with the focus, or the page. */
    function scrolledArea() {
        if (root.shortcutsOpen) return root.shortcutsOverlay;
        if (root.lyricsFullscreenOpen) return lyricsOverlay;
        if (notificationCenter.panelOpen) return notificationsPanel;
        return root.panelHasFocus() ? contextPanel : routeView;
    }

    function panelHasFocus() { return DesktopKeys.holds(contextPanel, root.Window.activeFocusItem); }

    /** Escape closes the panel while it has focus or covers the page. */
    function closeFocusedPanel() {
        if (!root.contextPanelOpen || !(root.narrow || root.panelHasFocus())) return false;
        root.toggleContextPanel();
    }

    function layoutTabIn(tab) {
        if (tab === "info") return "nowPlaying";
        if (tab === "queue" || tab === "lyrics" || tab === "details" || tab === "nowPlaying") return tab;
        return "nowPlaying";
    }

    function layoutTabOut(tab) {
        if (tab === "nowPlaying") return "info";
        if (tab === "queue" || tab === "lyrics" || tab === "details") return tab;
        return "queue";
    }

    function applyLayoutPreferences(payload) {
        if (!payload) return;
        root.applyingLayout = true;
        if (payload.mode === "compact" || payload.mode === "expanded") {
            root.layoutMode = payload.mode;
            root.contextPanelOpen = !root.narrow && payload.mode === "expanded";
        }
        if (payload.activeTab !== undefined) contextPanel.activeTab = root.layoutTabIn(String(payload.activeTab));
        root.applyingLayout = false;
    }

    function saveLayoutPreferences() {
        if (root.applyingLayout || !root.layoutReady || !preferencesSync) return;
        preferencesSync.saveLayout(root.layoutMode, root.layoutTabOut(contextPanel.activeTab));
    }

    function showContextTab(tab) {
        root.applyingLayout = true;
        contextPanel.activeTab = root.layoutTabIn(tab);
        root.setContextPanelOpen(true);
        root.applyingLayout = false;
        root.saveLayoutPreferences();
    }

    /** The host functions of DesktopSelection. */
    function selectItem(kind, publicId) {
        root.openDetails(kind, publicId, false);
    }

    function editItem(kind, publicId) {
        root.openDetails(kind, publicId, true);
    }

    function openDetails(kind, publicId, editing) {
        if (!publicId) return;
        contextPanel.details.editing = editing;
        root.followItem(kind, publicId);
        root.showContextTab("details");
    }

    function followItem(kind, publicId) {
        if (publicId) contextPanel.details.show(kind, publicId);
    }

    function selectPlayingAlbum() {
        const playback = root.playback;
        if (playback.spoken && playback.item.id) return root.selectItem(playback.item.episode ? "podcastEpisode" : "audiobook", playback.item.id);
        if (playback.radio || playback.spoken || playback.videoActive || playback.remoteVideo) return false;
        const track = root.playback.track || {};
        const albumId = track.albumPublicId || track.albumId;
        if (albumId) root.selectItem("album", String(albumId));
        else if (root.playback.trackId.length > 0) root.selectItem("song", root.playback.trackId);
        else return false;
    }

    /** `opener` is the button that gets the focus back when a key closes the help, or null for the page. */
    function openShortcutsHelp(opener) {
        root.helpOpener = opener || null;
        root.shortcutsOpen = true;
        root.shortcutsHelpRequested();
    }

    function closeShortcutsHelp() {
        const opener = root.helpOpener;
        root.helpOpener = null;
        root.shortcutsOpen = false;
        if (DesktopKeys.keyboard && opener && opener.visible) opener.forceActiveFocus(Qt.BacktabFocusReason);
        else root.focusInitial();
    }

    function toggleShortcutsHelp() {
        if (root.shortcutsOpen) root.closeShortcutsHelp();
        else root.openShortcutsHelp();
    }

    function toggleSpotlight() {
        if (spotlight.opened) spotlight.close();
        else spotlight.open();
    }

    function seekBy(seconds) {
        // A radio stream has no duration and cannot seek.
        if (root.playback.duration <= 0) return false;
        root.playback.seekTo(root.playback.position + seconds);
    }

    function changeVolume(step) {
        root.playback.setVolume(root.playback.volume + step);
    }

    function clearQueue() {
        if (root.playback.queueCount === 0) return false;
        root.playback.clearQueue();
    }

    function openMedia(media) {
        const base = router.routeForMedia(media);
        if (router.path !== base && router.path.indexOf(base + "/") !== 0) router.switchMedia(media);
    }

    function showBrowseView(index) {
        const page = routeView.currentScreen;
        if (!page || page.routeName !== "music.browse") return false;
        page.setViewMode(page.modes[index].key);
    }

    function showLyricsOfTrack() {
        if ((!root.playback.hasTrack || root.playback.spoken) && !root.lyricsFullscreenOpen) return false;
        root.toggleFullscreenLyrics();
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

    FocusReveal { id: areaReveal }

    // A Shortcut works although its item is disabled. A film disables what is around the shell, the sign-in the shell
    // alone, where the last two still have a use.
    Shortcut {
        sequence: "Ctrl+K"
        enabled: root.enabled
        onActivated: root.toggleSpotlight()
    }
    Shortcut {
        sequence: "Ctrl+F"
        enabled: root.enabled
        onActivated: root.focusSearch()
    }
    Shortcut {
        sequence: "Ctrl+B"
        enabled: root.enabled
        onActivated: root.toggleSidebar()
    }
    Shortcut {
        sequence: "Ctrl+J"
        enabled: root.enabled
        onActivated: root.toggleContextPanel()
    }
    // Qt's own sequences for it have Backspace on some desktops, which an open issue or book takes for itself.
    Shortcut {
        sequences: ["Alt+Left", "Back"]
        enabled: root.enabled && !root.covered
        onActivated: root.back()
    }
    Shortcut {
        sequences: [StandardKey.Forward]
        enabled: root.enabled && !root.covered
        onActivated: root.forward()
    }
    Shortcut {
        sequence: "F6"
        enabled: root.enabled && !root.covered
        onActivated: root.goToArea(1)
    }
    Shortcut {
        sequence: "Shift+F6"
        enabled: root.enabled && !root.covered
        onActivated: root.goToArea(-1)
    }
    Shortcut {
        sequence: "Ctrl+,"
        enabled: root.enabled && !root.covered
        onActivated: root.navigate("/settings")
    }
    Shortcut {
        sequence: "F1"
        enabled: root.enabled
        onActivated: root.openShortcutsHelp()
    }
    Shortcut {
        sequence: "Ctrl+Shift+L"
        enabled: root.enabled
        onActivated: root.toggleFullscreenLyrics()
    }
    Shortcut {
        sequence: "Ctrl+Shift+M"
        enabled: root.parent !== null && root.parent.enabled
        onActivated: root.switchToTv()
    }
    Shortcut {
        sequence: "F11"
        enabled: root.parent !== null && root.parent.enabled
        onActivated: root.toggleFullScreen()
    }

    // Over everything, because the panel takes every button. A MouseArea here would show its arrow in place of every hand.
    Item {
        anchors.fill: parent
        z: 3000

        TapHandler {
            acceptedButtons: Qt.BackButton | Qt.ForwardButton
            enabled: !root.covered
            onTapped: (point, button) => {
                if (button === Qt.BackButton) root.back();
                else root.forward();
            }
        }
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
        anchors.bottom: root.pageTakesPlayer ? parent.bottom : nowPlayingBar.top

        DesktopSidebar {
            id: sidebar
            objectName: "desktopSidebar"
            visible: !root.pageFillsWindow
            anchors.left: parent.left
            anchors.top: parent.top
            anchors.bottom: parent.bottom
            router: router
            controller: root.controller
            client: root.client
            notificationCenter: notificationCenter
            isAdmin: root.isAdmin
            isSuperAdmin: root.isSuperAdmin
            isGuest: root.isGuest
            onCollapsedChanged: {
                if (!root.narrow) root.sidebarRail = sidebar.collapsed;
                // The rail has no search field, which would go on taking the keys unseen.
                if (sidebar.collapsed && DesktopKeys.holds(sidebar.searchInput, root.Window.activeFocusItem)) root.focusInitial();
            }
            onNotificationsRequested: notificationCenter.togglePanel()
            onPanelActionRequested: function(tab) { root.showContextTab(tab) }
        }

        Item {
            id: contentHost
            anchors.left: root.pageFillsWindow ? parent.left : sidebar.right
            anchors.top: parent.top
            anchors.bottom: parent.bottom
            anchors.right: root.contextPanelOpen && !root.narrow && !root.pageFillsWindow ? contextPanel.left : parent.right

            DesktopRouteView {
                id: routeView
                objectName: "desktopRouteView"
                anchors.fill: parent
                router: router
                controller: root.controller
            }
        }

        DesktopSongDropPanel {
            id: songDropPanel
            anchors.left: parent.left
            anchors.top: parent.top
            anchors.bottom: parent.bottom
            // Wide enough to read, also over the page beside the icon rail.
            width: Math.max(sidebar.width, DesktopTheme.layout.sidebarWidth)
            z: 1
            client: root.client
            controller: root.controller
            auth: root.auth
        }

        DesktopContextPanel {
            id: contextPanel
            objectName: "desktopContextPanel"
            anchors.right: parent.right
            anchors.top: parent.top
            anchors.bottom: parent.bottom
            visible: root.contextPanelOpen && !root.pageFillsWindow
            enabled: visible
            controller: root.controller
            client: root.client
            isAdmin: root.isAdmin
            panelWidth: root.localSettings && root.localSettings.contextPanelWidth > 0
                ? root.localSettings.contextPanelWidth : DesktopTheme.layout.contextPanelWidth
            availableWidth: root.width - sidebar.width - DesktopTheme.layout.contextPanelMinWidth
            onCloseRequested: root.toggleContextPanel()
            onFullscreenLyricsRequested: root.openFullscreenLyrics()
            onNavigateRequested: path => {
                if (root.narrow) root.setContextPanelOpen(false);
                root.navigate(path);
            }
            onResized: width => {
                if (root.localSettings) root.localSettings.setContextPanelWidth(width)
            }
        }
    }

    DesktopNowPlayingBar {
        id: nowPlayingBar
        objectName: "desktopNowPlayingBar"
        visible: !root.pageTakesPlayer
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        controller: root.controller
        client: root.client
        partyPresence: partyPresence
        openTab: root.contextPanelOpen ? contextPanel.activeTab : ""
        onPartyRequested: partyId => partyPresence.openParty(partyId)
        onEqualizerRequested: root.navigate("/equalizer")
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
        client: root.client
        onCloseRequested: root.closeFullscreenLyrics()
    }

    DesktopToastOverlay {
        id: toasts
        objectName: "desktopToasts"
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.bottom: root.pageTakesPlayer ? parent.bottom : nowPlayingBar.top
        // Above the controls that a page has at its lower edge.
        anchors.bottomMargin: routeView.currentScreen !== null && routeView.currentScreen.noticeRoom || 0
        z: 1500
        onFocusLost: root.focusInitial()
    }

    DesktopDragLabel {
        z: 1600
    }

    Connections {
        target: DesktopSelection
        // In a narrow window the panel would lie over the bar.
        function onBarShownChanged() { if (DesktopSelection.barShown && root.narrow) root.setContextPanelOpen(false); }
    }

    Loader {
        id: shortcutsLoader
        anchors.fill: parent
        z: 2000
        active: root.shortcutsOpen || shortcutsLoader.item !== null
        sourceComponent: DesktopShortcutsOverlay {
            objectName: "desktopShortcutsOverlay"
            open: root.shortcutsOpen
            groups: routeView.currentScreen?.reading === true ? shortcuts.groupsOver(routeView.currentScreen) : shortcuts.groups
            onCloseRequested: root.closeShortcutsHelp()
        }
    }

    DesktopNotificationsPanel {
        id: notificationsPanel
        center: notificationCenter
        panelBottom: sidebar.bellTop - 8
        isAdmin: root.isAdmin
        onCloseRequested: notificationCenter.closePanel()
        onChoicesRequested: {
            root.navigate("/settings")
            routeView.currentScreen.showMessages()
        }
    }

    DesktopDialog {
        id: tvModeDialog
        objectName: "desktopTvModeDialog"
        title: "Switch to TV mode?"
        message: "TV mode is the view for a television, with large text, for a remote control or the arrow keys. It has a sign-in of its own, and Bånder opens in it again the next time you start the app.\n\n"
            + "To come back, choose \"Switch to desktop mode\" on its sign-in page, or under \"Settings\" in the menu on the left."
        confirmText: "Switch"
        onAccepted: {
            root.uiMode.setTvModeExplained();
            root.enterTvMode();
        }
    }

    DesktopSpotlight {
        id: spotlight
        objectName: "desktopSpotlight"
        client: root.client
        controller: root.controller
        offersReading: sidebar.model.mediaTypes.includes("ebooks") && sidebar.model.readingKinds.issues
        offersBooks: sidebar.model.mediaTypes.includes("ebooks") && sidebar.model.readingKinds.books
        offersAudiobooks: sidebar.model.mediaTypes.includes("audiobooks")
        offersPodcasts: sidebar.model.mediaTypes.includes("podcasts")
        onNavigateRequested: path => root.navigate(path)
    }

    Connections {
        target: routeView.currentScreen
        ignoreUnknownSignals: true
        function onTvModeRequested() { root.switchToTv(); }
        function onHelpRequested(opener) { root.openShortcutsHelp(opener); }
    }

    Connections {
        target: routeView
        function onCurrentMatchChanged() {
            const kinds = { "music.album": "album", "music.artist": "artist", "music.song": "song", "movies.movie": "movie", "reading.issue": "issue", "books.book": "book", "books.reader": "book", "audiobooks.book": "audiobook",
                "podcasts.show": "podcastShow", "podcasts.episode": "podcastEpisode" };
            const match = routeView.currentMatch;
            if (kinds[match.name]) root.followItem(kinds[match.name], match.params.publicId);
        }
    }

    Connections {
        target: contextPanel
        ignoreUnknownSignals: true
        function onActiveTabChanged() {
            if (root.ready && !root.applyingLayout && root.layoutReady) root.saveLayoutPreferences()
        }
    }
}
