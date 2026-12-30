import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * An open issue: its pages on the whole area, with a bar above and one below that go away while nobody uses them. The
 * client core turns, zooms and moves the pages, holds their pictures and reports where the member stands; this draws
 * what it says. The player bar is away meanwhile, and a button above the pages pauses what plays. In full screen the page
 * takes the whole window, without the navigation and the panel of the shell.
 *
 * The route can ask for a `page`, as the result of a search does. The core opens the issue there. The page stays when the
 * route goes to another issue, so that the next one opens in full screen as well.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "reading.issue"
    property bool selfNavigating: false
    /** The page stays loaded while only its `params` change. */
    readonly property bool takesParams: true

    readonly property string issueId: String(root.params.publicId || "")
    /** The page that the route asked for, or 0. */
    property int askedPage: 0
    /** The state of the reader in the client core, set with each of its reports. */
    property var reader: ({ status: "opening" })
    readonly property var issue: root.reader.issue || null
    readonly property bool reading: root.reader.status === "reading"
    readonly property string title: root.issue ? root.issue.fullName : "Reading"
    /** Whether the page takes the whole screen. The shell sees to it, and takes it back when the window leaves full screen. */
    property bool fillsWindow: false
    /** The shell leaves its player bar away. */
    readonly property bool takesPlayer: true
    /** What plays, on this device or on another, as every part of the app shows it. */
    readonly property var playing: root.controller?.nowPlaying ?? ({})
    /** Whether the controls are out of sight. */
    property bool resting: false
    property int tapsSeen: 0
    /** The tab of the open panel, `pages`, `bookmarks` or `search`, or empty while it is closed. */
    property string panelTab: ""
    /** The sheet that a screen reader has heard of last, and what it hears of the shown one. */
    property string heardSheet: ""
    property string heardText: ""
    /** What there is to draw of the search in the issue. */
    readonly property var search: Object.assign({ searchable: false, words: "", loading: false, failed: false, message: "", pages: [] },
                                                searchWatch.state)
    /** Whether the panel would leave too little room for the pages beside it, and the toolbar has none for every button. */
    readonly property bool narrow: root.width < DesktopTheme.scaled(768)
    /** How much of the lower edge a notice leaves free. */
    readonly property real noticeRoom: bottomBar.height + (issueButtons.visible ? issueButtons.height + 16 : 0)

    readonly property alias stage: stage
    readonly property alias topBar: topBar
    readonly property alias bottomBar: bottomBar
    readonly property alias chooser: chooser
    readonly property alias backButton: backButton
    readonly property alias playbackButton: playbackButton
    readonly property alias bookmarkButton: bookmarkButton
    readonly property alias searchButton: searchButton
    readonly property alias panelButton: panelButton
    readonly property alias viewMenu: viewMenu
    readonly property alias downloadButton: downloadButton
    readonly property alias fullButton: fullButton
    readonly property alias previousButton: previousButton
    readonly property alias nextButton: nextButton
    readonly property alias returnButton: returnButton
    readonly property alias previousIssueButton: previousIssueButton
    readonly property alias nextIssueButton: nextIssueButton
    readonly property alias notice: notice
    readonly property alias retryButton: retryButton
    /** The open panel, or null. */
    readonly property ReaderPanel panel: panelLoader.item as ReaderPanel

    focus: false
    anchors.fill: parent

    /** Gives the keys to the pages. The scope would pass them on to the control that had them last. */
    function focusInitial() {
        controls.focus = false;
        panelLoader.focus = false;
        root.forceActiveFocus();
    }

    /** Passes `name` and its parameters to the open reader. */
    function act(name, parameters) { actions.call("reading." + name, parameters || {}); }

    function readRoute() { root.askedPage = root.router ? Number(root.router.query.page) || 0 : 0; }

    /** Takes the page out of the route once the member has turned to another one, so that Forward opens the issue where they stopped. */
    function forgetAskedPage() {
        if (root.reader.turned !== true || !root.router || root.router.query.page === undefined) return;
        root.selfNavigating = true;
        try {
            root.router.replace(ReadingRoutes.issue(root.issueId));
        } finally {
            root.selfNavigating = false;
        }
    }

    /** Opens the panel at `tab`, whose content gets the keys when a key asked for it or there are no pages beside it. */
    function openPanel(tab) {
        root.panelTab = tab;
        if (tab !== "search") root.act("setView", { panel: tab });
        if (tab === "search" || root.narrow || DesktopKeys.keyboard) panelLoader.item.takeFocus();
    }

    /** Shows another tab of the open panel. Its tab keeps the keys, but for the search, which goes on with the field. */
    function changeTab(tab) {
        root.panelTab = tab;
        if (tab === "search") panelLoader.item.takeFocus();
        else root.act("setView", { panel: tab });
    }

    function closePanel() {
        root.panelTab = "";
        root.focusInitial();
    }

    /** The tab of the pages or of the bookmarks, whichever this device has shown last. */
    function switchPanel() {
        if (root.panelTab === "pages" || root.panelTab === "bookmarks") root.closePanel();
        else root.openPanel(root.reader.panel === "bookmarks" ? "bookmarks" : "pages");
    }

    function switchSearch() {
        if (root.panelTab === "search") root.closePanel();
        else root.openPanel("search");
    }

    function switchBookmark() {
        const bookmark = root.reader.bookmark;
        if (!bookmark) return;
        if (bookmark.set) PageMarks.remove(root.issueId, bookmark.page, bookmark.note);
        else PageMarks.set(root.issueId, bookmark.page);
    }

    /** Goes to a page that was chosen from the panel. */
    function openPage(page) {
        root.act("goTo", { page: page });
        if (root.narrow) root.closePanel();
    }

    /** Opens the issue before or after this one in its place. */
    function openIssue(issue) { root.router.replace(ReadingRoutes.issue(issue.issueId)); }

    function measure() {
        if (stage.width <= 0 || stage.height <= 0) return;
        root.act("resize", { width: stage.width, height: stage.height, pixelRatio: stage.pixelRatio });
    }

    function show(state) {
        if (!state) return;
        // Before the places of the pages change, which then move there or not.
        stage.settles = state.settles === true && !DesktopTheme.reducedMotion;
        const opened = root.reader.status !== "reading" && state.status === "reading";
        const reachedEnd = state.after === false && root.reader.after !== false;
        root.reader = state;
        if (state.status === "opening") {
            // The words belonged to the reader before.
            if (root.panelTab === "search") root.closePanel();
            root.heardSheet = "";
            root.heardText = "";
            root.measure();
        }
        root.hear(state);
        // The last page offers the next issue.
        if (opened || reachedEnd) root.wake();
        root.forgetAskedPage();
        if (state.taps !== root.tapsSeen) {
            root.tapsSeen = state.taps;
            if (root.resting) root.wake();
            else root.resting = true;
        }
    }

    /** A screen reader hears of another sheet, and not again of the same one when a bookmark has changed. */
    function hear(state) {
        const shown = (state.sheets || []).find(sheet => sheet.side === 0);
        if (!shown || shown.key === root.heardSheet) return;
        root.heardSheet = shown.key;
        root.heardText = state.shownText;
    }

    function leave() {
        if (!root.router) return;
        if (root.router.canGoBack) root.router.back();
        else root.router.navigate(root.issue ? ReadingRoutes.title({ publicId: root.issue.publication.publicId }) : ReadingRoutes.home);
    }

    /** Shows the controls, which go away again unless one of them has the focus or its menu is open. */
    function wake() {
        root.resting = false;
        if (controls.activeFocus || viewMenu.menu.visible) rest.stop();
        else rest.restart();
    }

    /** A pointer that used a control leaves the keys to the pages, so that Space reads on. */
    function giveKeysBack() { if (!DesktopKeys.keyboard) root.focusInitial(); }

    readonly property var keyNames: ({
        [Qt.Key_Right]: "right", [Qt.Key_Left]: "left", [Qt.Key_Down]: "down", [Qt.Key_Up]: "up",
        [Qt.Key_PageDown]: "pageDown", [Qt.Key_PageUp]: "pageUp", [Qt.Key_Space]: "pageDown",
        [Qt.Key_Home]: "home", [Qt.Key_End]: "end",
        [Qt.Key_Plus]: "zoomIn", [Qt.Key_Equal]: "zoomIn", [Qt.Key_Minus]: "zoomOut", [Qt.Key_0]: "zoomReset"
    })

    /**
     * Does what a key means in the reader and tells whether it means anything. The shell asks too, because a press on
     * the sidebar takes the focus out of this page, and with `inDetails` while its own panel has the focus. Keys with a
     * modifier belong to the shell.
     */
    function takesKey(event, inDetails) {
        const typesPlus = event.key === Qt.Key_Plus && (event.modifiers & ~(Qt.ShiftModifier | Qt.KeypadModifier)) === 0;
        if (DesktopKeys.modified(event) && !typesPlus) return false;
        const held = event.isAutoRepeat;
        if (root.reading && !(root.Window.activeFocusItem instanceof TextInput)) {
            if (event.key === Qt.Key_B) {
                if (!held) root.switchBookmark();
                return true;
            }
            if (event.key === Qt.Key_O) {
                if (!held) root.switchPanel();
                return true;
            }
            // Without a jump to undo it does nothing, instead of leaving the issue.
            if (event.key === Qt.Key_Backspace) {
                if (!held && root.reader.returnPage > 0) root.act("goBack");
                return true;
            }
        }
        if (inDetails) return false;
        if (event.key === Qt.Key_Escape) {
            if (root.panelTab.length > 0) root.closePanel();
            else if (root.fillsWindow) root.fillsWindow = false;
            else root.leave();
            return true;
        }
        if (!root.reading || panelLoader.activeFocus) return false;
        if (event.key === Qt.Key_F) {
            if (!held) root.fillsWindow = !root.fillsWindow;
            return true;
        }
        const name = root.keyNames[event.key];
        if (!name) return false;
        root.act("press", { key: name });
        return true;
    }

    Keys.onPressed: event => { event.accepted = root.takesKey(event); }

    Component.onCompleted: root.readRoute()

    onParamsChanged: {
        root.readRoute();
        if (root.reader.status !== "opening") root.focusInitial();
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        // The route of the page that comes next does not open the issue anew.
        function onRouteChanged() { if (!root.selfNavigating && root.router.path === ReadingRoutes.issue(root.issueId)) root.readRoute(); }
    }

    ClientWatch {
        id: watch
        client: root.client
        name: root.issueId.length > 0 ? "reading.reader" : ""
        parameters: ({ issueId: root.issueId, page: root.askedPage, dates: SystemDates.words })
        onStateChanged: root.show(watch.state)
    }

    ClientWatch {
        id: searchWatch
        client: root.client
        name: watch.name.length > 0 ? "reading.readerSearch" : ""
    }

    ClientActions {
        id: actions
        client: root.client
    }

    Timer {
        id: rest
        interval: root.reader.controlsRest || 3000
        onTriggered: root.resting = true
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    component Bar: Rectangle {
        width: parent.width
        height: Math.max(48, DesktopTheme.scaled(32) + 16)
        color: DesktopTheme.color.card

        // The pages below take no part in what is done here.
        MouseArea {
            anchors.fill: parent
            hoverEnabled: true
            onWheel: wheel => wheel.accepted = true
        }
    }

    component Edge: Rectangle {
        width: parent.width
        height: 1
        color: DesktopTheme.color.border
    }

    component TurnButton: Rectangle {
        id: turnButton
        property alias iconName: turnIcon.iconName
        property string label: ""
        property alias button: turnIcon
        signal turned()

        anchors.verticalCenter: parent.verticalCenter
        width: turnIcon.width
        height: turnIcon.height
        radius: DesktopTheme.radius.md
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        DesktopIconButton {
            id: turnIcon
            size: "iconLg"
            tooltip: turnButton.label
            variant: "ghost"
            onClicked: turnButton.turned()
        }
    }

    /** Words in a button that lies on the pages, above the lower bar. */
    component LabelledButton: Rectangle {
        id: labelledButton
        property alias button: label
        property string text: ""
        property alias iconName: label.iconName
        /** The widest that it gets. */
        property real room: 0
        signal clicked()
        /** It has gone while it had the keys. */
        signal vanished()

        onVisibleChanged: if (!visible && label.activeFocus) labelledButton.vanished()

        width: Math.min(label.implicitWidth, labelledButton.room)
        height: label.height
        radius: DesktopTheme.radius.md
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border

        DesktopButton {
            id: label
            width: parent.width
            text: labelledButton.text
            size: "lg"
            variant: "ghost"
            onClicked: labelledButton.clicked()
        }
    }

    /** The pages with their controls, which make room for the panel beside them. */
    Item {
        id: pages
        width: root.width - (root.panelTab.length > 0 && !root.narrow ? panelLoader.width : 0)
        height: parent.height
        visible: root.panelTab.length === 0 || !root.narrow

        ReaderStage {
            id: stage
            objectName: "readerStage"
            anchors.fill: parent
            visible: root.reading
            reader: root.reader
            issueId: root.issueId
            covered: root.resting ? 0 : topBar.height
            onActed: (name, parameters) => root.act(name, parameters)
            onWidthChanged: root.measure()
            onHeightChanged: root.measure()
            onPixelRatioChanged: root.measure()

            Behavior on covered { NumberAnimation { duration: DesktopTheme.reducedMotion ? 0 : 120; easing.type: Easing.OutQuad } }

            DesktopAnnouncement {
                item: stage
                text: root.heardText
                urgent: false
            }
        }

        FocusScope {
            id: controls
            objectName: "readerControls"
            anchors.fill: parent
            visible: root.reading
            // They keep their places among the Tab stops and come back with the focus.
            opacity: root.resting ? 0 : 1
            onActiveFocusChanged: root.wake()

            Behavior on opacity { NumberAnimation { duration: DesktopTheme.reducedMotion ? 0 : 120; easing.type: Easing.OutQuad } }

            HoverHandler {
                property point seen: Qt.point(-1, -1)
                // It is told again where the pointer is when only the pages have moved below it.
                onPointChanged: {
                    const at = point.scenePosition;
                    if (at.x === seen.x && at.y === seen.y) return;
                    seen = at;
                    root.wake();
                }
            }

            Bar {
                id: topBar
                objectName: "readerTopBar"
                readonly property int margin: root.narrow ? 8 : 16
                anchors.top: parent.top

                Edge { anchors.bottom: parent.bottom }

                DesktopIconButton {
                    id: backButton
                    objectName: "readerBack"
                    x: topBar.margin
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "chevron-left"
                    tooltip: "Back"
                    variant: "ghost"
                    onClicked: root.leave()
                }

                Column {
                    anchors.left: backButton.right
                    anchors.leftMargin: 8
                    anchors.right: tools.left
                    anchors.rightMargin: 16
                    anchors.verticalCenter: parent.verticalCenter

                    DesktopText {
                        objectName: "readerTitle"
                        width: parent.width
                        text: root.issue ? root.issue.publication.title : ""
                        heading: true
                        fontWeight: 600
                    }

                    DesktopText {
                        objectName: "readerIssue"
                        width: parent.width
                        visible: text.length > 0
                        text: root.issue ? root.issue.issueLine : ""
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                }

                Row {
                    id: tools
                    anchors.right: parent.right
                    anchors.rightMargin: topBar.margin
                    anchors.verticalCenter: parent.verticalCenter
                    spacing: root.narrow ? 4 : 8

                    DesktopIconButton {
                        id: playbackButton
                        objectName: "readerPlayback"
                        readonly property bool plays: root.playing.playing === true
                        anchors.verticalCenter: parent.verticalCenter
                        visible: (root.playing.title || "").length > 0
                        iconName: playbackButton.plays ? "pause" : "play"
                        tooltip: (playbackButton.plays ? "Pause " : "Play ") + (root.playing.title || "")
                        variant: "ghost"
                        onClicked: {
                            root.controller.togglePlaying();
                            root.giveKeysBack();
                        }
                    }

                    DesktopIconButton {
                        id: bookmarkButton
                        objectName: "readerBookmark"
                        readonly property var bookmark: root.reader.bookmark || ({ set: false, label: "" })
                        anchors.verticalCenter: parent.verticalCenter
                        iconName: "bookmark"
                        tooltip: bookmarkButton.bookmark.label
                        shortcut: "B"
                        variant: "ghost"
                        checked: bookmarkButton.bookmark.set === true
                        // Its name says what a press does, so it has no state beside that.
                        Accessible.role: Accessible.Button
                        onClicked: {
                            root.switchBookmark();
                            root.giveKeysBack();
                        }

                        Binding {
                            target: bookmarkButton.icon
                            property: "filled"
                            value: bookmarkButton.checked
                        }
                    }

                    DesktopIconButton {
                        id: searchButton
                        objectName: "readerSearch"
                        anchors.verticalCenter: parent.verticalCenter
                        iconName: "search"
                        tooltip: "Search this issue"
                        variant: "ghost"
                        twoState: true
                        checked: root.panelTab === "search"
                        onClicked: root.switchSearch()
                    }

                    DesktopIconButton {
                        id: panelButton
                        objectName: "readerPanel"
                        anchors.verticalCenter: parent.verticalCenter
                        iconName: "panel-right"
                        tooltip: "Pages and bookmarks"
                        shortcut: "O"
                        variant: "ghost"
                        twoState: true
                        checked: root.panelTab === "pages" || root.panelTab === "bookmarks"
                        onClicked: {
                            root.giveKeysBack();
                            root.switchPanel();
                        }
                    }

                    ReaderViewMenu {
                        id: viewMenu
                        anchors.verticalCenter: parent.verticalCenter
                        reader: root.reader
                        narrow: root.narrow
                        canDownload: root.issue !== null && root.issue.canDownload === true
                        downloading: IssueDownloads.isRunning(root.issue)
                        fillsWindow: root.fillsWindow
                        onViewChosen: view => root.act("setView", view)
                        onShiftRequested: root.act("shiftPairs")
                        onDownloadRequested: IssueDownloads.ask(root.issue)
                        onFullScreenRequested: root.fillsWindow = !root.fillsWindow
                        onClosed: {
                            root.giveKeysBack();
                            root.wake();
                        }
                    }

                    DesktopIconButton {
                        id: downloadButton
                        objectName: "readerDownload"
                        readonly property bool busy: IssueDownloads.isRunning(root.issue)
                        anchors.verticalCenter: parent.verticalCenter
                        visible: !root.narrow && root.issue !== null && root.issue.canDownload === true
                        iconName: "download"
                        tooltip: downloadButton.busy ? "Downloading the PDF…" : "Download the PDF"
                        variant: "ghost"
                        enabled: !downloadButton.busy
                        onClicked: {
                            IssueDownloads.ask(root.issue);
                            root.giveKeysBack();
                        }
                    }

                    DesktopIconButton {
                        id: fullButton
                        objectName: "readerFullScreen"
                        anchors.verticalCenter: parent.verticalCenter
                        visible: !root.narrow
                        iconName: root.fillsWindow ? "exit-fullscreen" : "fullscreen"
                        tooltip: root.fillsWindow ? "Leave full screen" : "Full screen"
                        shortcut: "F"
                        variant: "ghost"
                        onClicked: {
                            root.fillsWindow = !root.fillsWindow;
                            root.giveKeysBack();
                        }
                    }
                }
            }

            TurnButton {
                id: previousButton
                objectName: "readerPrevious"
                anchors.left: parent.left
                anchors.leftMargin: 16
                iconName: "chevron-left"
                label: "Previous page"
                enabled: root.reader.before === true
                onTurned: {
                    root.act("turn", { step: -1 });
                    root.giveKeysBack();
                }
            }

            TurnButton {
                id: nextButton
                objectName: "readerNext"
                anchors.right: parent.right
                anchors.rightMargin: 16
                iconName: "chevron-right"
                label: "Next page"
                enabled: root.reader.after === true
                onTurned: {
                    root.act("turn", { step: 1 });
                    root.giveKeysBack();
                }
            }

            LabelledButton {
                id: returnButton
                objectName: "readerReturn"
                anchors.left: parent.left
                anchors.leftMargin: 16
                anchors.bottom: bottomBar.top
                anchors.bottomMargin: 16
                visible: root.reader.returnPage > 0
                room: parent.width - 32
                iconName: "undo"
                text: root.reader.returnLabel || ""
                onClicked: {
                    root.act("goBack");
                    root.giveKeysBack();
                }
                onVanished: root.focusInitial()
            }

            Column {
                id: issueButtons
                readonly property bool fitsBeside: !returnButton.visible || width + returnButton.width + 48 <= parent.width
                anchors.right: parent.right
                anchors.rightMargin: 16
                anchors.bottom: issueButtons.fitsBeside ? bottomBar.top : returnButton.top
                anchors.bottomMargin: issueButtons.fitsBeside ? 16 : 8
                visible: !!root.reader.previousIssue || !!root.reader.nextIssue
                spacing: 8

                LabelledButton {
                    id: previousIssueButton
                    objectName: "readerPreviousIssue"
                    anchors.right: parent.right
                    visible: !!root.reader.previousIssue
                    room: controls.width - 32
                    text: root.reader.previousIssue ? root.reader.previousIssue.label : ""
                    onClicked: root.openIssue(root.reader.previousIssue)
                    onVanished: root.focusInitial()
                }

                LabelledButton {
                    id: nextIssueButton
                    objectName: "readerNextIssue"
                    anchors.right: parent.right
                    visible: !!root.reader.nextIssue
                    room: controls.width - 32
                    text: root.reader.nextIssue ? root.reader.nextIssue.label : ""
                    onClicked: root.openIssue(root.reader.nextIssue)
                    onVanished: root.focusInitial()
                }
            }

            Bar {
                id: bottomBar
                objectName: "readerBottomBar"
                anchors.bottom: parent.bottom

                Edge { anchors.top: parent.top }

                ReaderChooser {
                    id: chooser
                    anchors.verticalCenter: parent.verticalCenter
                    x: 16
                    width: parent.width - 32
                    page: root.reader.page || 1
                    pageCount: root.reader.pageCount || 1
                    shownText: root.reader.shownText || ""
                    onPageChosen: page => {
                        root.act("goTo", { page: page });
                        root.giveKeysBack();
                    }
                    onDone: root.focusInitial()
                }
            }
        }

        // While the controls rest, a finger that touches one of them means the page below it.
        ReaderTouch {
            anchors.fill: parent
            visible: root.reading && root.resting
            onTouched: (phase, points) => stage.followFingers(phase, points)
        }

        DesktopSkeleton {
            objectName: "readerOpening"
            anchors.centerIn: parent
            visible: root.reader.status === "opening"
            // An upright A4 page, since the issue's own sizes are not known yet.
            height: Math.min(parent.height, parent.width * 297 / 210)
            width: height * 210 / 297
            radius: 0
            Accessible.role: Accessible.StaticText
            Accessible.name: "Opening the issue…"
        }

        Column {
            id: notice
            objectName: "readerNotice"
            anchors.centerIn: parent
            width: Math.max(0, Math.min(480, parent.width - 48))
            visible: root.reader.status === "failed" || root.reader.status === "unreadable"
            spacing: 16

            DesktopText {
                width: parent.width
                visible: text.length > 0
                text: root.issue ? root.issue.fullName : ""
                heading: true
                typeRole: DesktopTheme.text.title
                horizontalAlignment: Text.AlignHCenter
                fit: "wrap"
            }

            DesktopErrorText {
                objectName: "readerReason"
                width: parent.width
                text: root.reader.message || ""
                typeRole: DesktopTheme.text.body
                horizontalAlignment: Text.AlignHCenter
            }

            Row {
                anchors.horizontalCenter: parent.horizontalCenter
                spacing: 8

                DesktopButton {
                    id: retryButton
                    objectName: "readerRetry"
                    visible: root.reader.mayRetry === true
                    text: root.reader.busy !== true ? "Retry" : root.issue ? "Looking for the file…" : "Opening the issue…"
                    enabled: root.reader.busy !== true
                    onClicked: watch.retry()
                }

                DesktopButton {
                    objectName: "readerNoticeDownload"
                    visible: root.issue !== null && root.issue.canDownload === true
                    text: IssueDownloads.isRunning(root.issue) ? "Downloading…" : "Download the PDF"
                    enabled: !IssueDownloads.isRunning(root.issue)
                    onClicked: IssueDownloads.ask(root.issue)
                }

                DesktopButton {
                    objectName: "readerNoticeBack"
                    text: "Back"
                    variant: "ghost"
                    onClicked: root.leave()
                }
            }
        }
    }

    Loader {
        id: panelLoader
        anchors.right: parent.right
        width: root.narrow ? parent.width : DesktopTheme.scaled(320)
        height: parent.height
        active: root.panelTab.length > 0
        sourceComponent: ReaderPanel {
            client: root.client
            issueId: root.issueId
            tab: root.panelTab
            search: root.search
            paper: root.reader.paper || ""
            pixelRatio: stage.pixelRatio
            covers: root.narrow
            onTabChosen: tab => root.changeTab(tab)
            onSubmitted: words => root.act("find", { q: words })
            onPageChosen: page => root.openPage(page)
            onCloseRequested: root.closePanel()
        }
    }
}
