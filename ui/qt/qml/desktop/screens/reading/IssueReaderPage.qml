import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * An open issue: its pages on the whole area, with a bar above and one below that go away while nobody uses them. The
 * client core turns, zooms and moves the pages, holds their pictures and reports where the member stands; this draws
 * what it says. The player bar is away meanwhile, and a button above the pages pauses what plays. In full screen the page
 * takes the whole window, without the navigation and the panel.
 *
 * The route can ask for a `page`, as the result of a search does. The core opens the issue there.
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
    /** Whether the search in the issue is open. */
    property bool searching: false
    /** What there is to draw of it. */
    readonly property var search: Object.assign({ searchable: false, words: "", loading: false, failed: false, message: "", pages: [] },
                                                searchWatch.state)
    /** Whether the search leaves too little room for the pages beside it. */
    readonly property bool searchCovers: root.width < DesktopTheme.scaled(768)

    readonly property alias stage: stage
    readonly property alias topBar: topBar
    readonly property alias bottomBar: bottomBar
    readonly property alias chooser: chooser
    readonly property alias backButton: backButton
    readonly property alias playbackButton: playbackButton
    readonly property alias shiftButton: shiftButton
    readonly property alias fitButton: fitButton
    readonly property alias searchButton: searchButton
    readonly property alias downloadButton: downloadButton
    readonly property alias fullButton: fullButton
    readonly property alias previousButton: previousButton
    readonly property alias nextButton: nextButton
    readonly property alias notice: notice
    readonly property alias retryButton: retryButton
    /** The open search, or null. */
    readonly property ReaderSearch searchPanel: searchLoader.item as ReaderSearch

    focus: false
    anchors.fill: parent

    /** Gives the keys to the pages. The scope would pass them on to the control that had them last. */
    function focusInitial() {
        controls.focus = false;
        searchLoader.focus = false;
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

    function closeSearch() {
        root.searching = false;
        root.focusInitial();
    }

    function measure() {
        if (stage.width <= 0 || stage.height <= 0) return;
        root.act("resize", { width: stage.width, height: stage.height, pixelRatio: stage.pixelRatio });
    }

    function show(state) {
        if (!state) return;
        // Before the places of the pages change, which then move there or not.
        stage.settles = state.settles === true && !DesktopTheme.reducedMotion;
        const opened = root.reader.status !== "reading" && state.status === "reading";
        root.reader = state;
        if (state.status === "opening") {
            // The words belonged to the reader before.
            if (root.searching) root.closeSearch();
            root.measure();
        }
        if (opened) root.wake();
        root.forgetAskedPage();
        if (state.taps !== root.tapsSeen) {
            root.tapsSeen = state.taps;
            if (root.resting) root.wake();
            else root.resting = true;
        }
    }

    function leave() {
        if (!root.router) return;
        if (root.router.canGoBack) root.router.back();
        else root.router.navigate(root.issue ? ReadingRoutes.title({ publicId: root.issue.publication.publicId }) : ReadingRoutes.home);
    }

    /** Shows the controls, which go away again unless one of them has the focus. */
    function wake() {
        root.resting = false;
        if (controls.activeFocus) rest.stop();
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
     * the sidebar takes the focus out of this page. Keys with a modifier belong to the shell.
     */
    function takesKey(event) {
        const typesPlus = event.key === Qt.Key_Plus && (event.modifiers & ~(Qt.ShiftModifier | Qt.KeypadModifier)) === 0;
        if (DesktopKeys.modified(event) && !typesPlus) return false;
        if (event.key === Qt.Key_Escape) {
            if (root.searching) root.closeSearch();
            else if (root.fillsWindow) root.fillsWindow = false;
            else root.leave();
            return true;
        }
        if (!root.reading || searchLoader.activeFocus) return false;
        if (event.key === Qt.Key_F) {
            if (!event.isAutoRepeat) root.fillsWindow = !root.fillsWindow;
            return true;
        }
        const name = root.keyNames[event.key];
        if (!name) return false;
        root.act("press", { key: name });
        return true;
    }

    Keys.onPressed: event => { event.accepted = root.takesKey(event); }

    Component.onCompleted: root.readRoute()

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

    /** The pages with their controls, which make room for the search beside them. */
    Item {
        id: pages
        width: root.width - (root.searching && !root.searchCovers ? searchLoader.width : 0)
        height: parent.height
        visible: !root.searching || !root.searchCovers

        ReaderStage {
            id: stage
            objectName: "readerStage"
            anchors.fill: parent
            visible: root.reading
            reader: root.reader
            issueId: root.issueId
            onActed: (name, parameters) => root.act(name, parameters)
            onWidthChanged: root.measure()
            onHeightChanged: root.measure()
            onPixelRatioChanged: root.measure()

            DesktopAnnouncement {
                item: stage
                text: root.reader.shownText || ""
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
                anchors.top: parent.top

                Edge { anchors.bottom: parent.bottom }

                DesktopIconButton {
                    id: backButton
                    objectName: "readerBack"
                    x: 16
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
                    anchors.rightMargin: 16
                    anchors.verticalCenter: parent.verticalCenter
                    spacing: 8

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

                    DesktopButton {
                        id: shiftButton
                        objectName: "readerShiftPairs"
                        anchors.verticalCenter: parent.verticalCenter
                        visible: root.reader.twoPages === true
                        text: "Shift pairs"
                        size: "sm"
                        variant: "ghost"
                        twoState: true
                        checked: root.reader.shifted === true
                        onClicked: {
                            root.act("shiftPairs");
                            root.giveKeysBack();
                        }
                    }

                    DesktopButton {
                        id: fitButton
                        objectName: "readerFitWidth"
                        anchors.verticalCenter: parent.verticalCenter
                        text: "Fit width"
                        size: "sm"
                        variant: "ghost"
                        twoState: true
                        checked: root.reader.fitsWidth === true
                        onClicked: {
                            root.act("switchFit");
                            root.giveKeysBack();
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
                        checked: root.searching
                        onClicked: {
                            if (root.searching) root.closeSearch();
                            else root.searching = true;
                        }
                    }

                    DesktopIconButton {
                        id: downloadButton
                        objectName: "readerDownload"
                        readonly property bool busy: IssueDownloads.isRunning(root.issue)
                        anchors.verticalCenter: parent.verticalCenter
                        visible: root.issue !== null && root.issue.canDownload === true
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
        id: searchLoader
        anchors.right: parent.right
        width: root.searchCovers ? parent.width : DesktopTheme.scaled(320)
        height: parent.height
        active: root.searching
        sourceComponent: ReaderSearch {
            search: root.search
            covers: root.searchCovers
            onSubmitted: words => root.act("find", { q: words })
            onPageChosen: page => {
                root.act("goTo", { page: page });
                if (root.searchCovers) root.closeSearch();
            }
            onCloseRequested: root.closeSearch()
        }
    }
}
