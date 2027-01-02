import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * What the readers of issues and of books have in common: the bars above and below the pages, which go away while nobody uses
 * them, the buttons beside the pages, the panel, and the keys. A reader puts its pages, what lies on them, its part of the
 * lower bar and its panel into it, and passes on what the member asks for: the client core decides what follows, and its state
 * is `reader`. The player bar is away meanwhile, and a button above the pages pauses what plays. In full screen the pages take
 * the whole window, without the navigation and the panel of the shell.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: ""
    property bool selfNavigating: false
    /** The page stays loaded while only its `params` change. */
    readonly property bool takesParams: true

    /** The operations of the reader in the client core begin with it, such as `reading`. */
    property string names: ""
    /** The state of the reader in the client core, set with each of its reports. */
    property var reader: ({ status: "opening" })
    readonly property bool reading: root.reader.status === "reading"
    /** Above the pages, in two lines. */
    property string heading: ""
    property string subheading: ""
    /** The name of the open issue or book for the title of the window, or empty. */
    property string openItem: ""
    /** What the search button says, such as "Search this issue". */
    property string searchText: ""
    /** What is searched now. */
    property string words: ""
    /** The button that a key has opened the panel from, or null for the pages. */
    property Item panelOpener: null
    /** The tabs of the panel's button, in words. */
    property string panelText: ""
    /** The first of them, in the place of the icon. */
    property string panelWord: ""
    /** The original file: whether the member may have it, and whether it is on its way. */
    property bool canDownload: false
    property bool downloading: false
    /** Whether there is something to search. */
    property bool offersSearch: true

    /** What cannot be read, above the reason, and what the button for another try says while that is on its way. */
    property string noticeName: ""
    property string busyText: ""
    /** Speaks to a screen reader for the pages. */
    property Item announcer: pagesArea

    /** The pages, on the whole area below the bars. */
    default property alias pagesContent: pagesArea.data
    /** What lies on the pages and above the controls. */
    property alias overlays: overlayArea.data
    /** The panel View of the reader, which keeps the controls in sight while it is open. */
    property alias viewArea: viewArea.data
    property var viewPanel: null
    /** Above the lower bar, at the right. */
    property alias offers: offerColumn.data
    property bool hasOffers: false
    /** In the lower bar. */
    property alias placeBar: placeArea.data
    /** Where the way back stands in the lower bar, or null to have it above the bar. */
    property Item returnPlace: null
    /** The same for what leads through the finds of a search. */
    property Item stripPlace: null
    /** The buttons for the bookmarks at the corners of two pages. */
    property alias ribbonButtons: ribbonArea.data
    /** Where these pages take a bookmark, each with its `page` and the place `x`, `y` of its upper outer corner below the upper bar. */
    property var corners: []
    property real bottomHeight: topBar.height
    /** Between a button that turns the page and the edge. */
    property int turnMargin: 16
    /** Whether buttons beside the pages turn them. */
    property bool turnsAside: true
    /** What is shown before the pages are there. */
    property alias opening: openingArea.data
    /** The panel. It has `takeFocus()`. */
    property Component panelComponent: null

    /** Whether the page takes the whole screen. The shell sees to it, and takes it back when the window leaves full screen. */
    property bool fillsWindow: false
    /** The shell leaves its player bar away. */
    readonly property bool takesPlayer: true
    /** What plays, on this device or on another, as every part of the app shows it. */
    readonly property var playing: root.controller?.nowPlaying ?? ({})
    /** Whether the controls are out of sight. */
    property bool resting: false
    property int tapsSeen: 0
    /** What the reader has said and asked for so far, by the counts of its state. */
    property var countsSeen: ({ barAsked: 0, spoken: 0, notice: 0, wakes: 0 })
    /** The selected words or the open highlight, or null. */
    readonly property var selection: root.reader.selection || null
    /** What a screen reader hears of the pages in sight, and how often other pages have come there. */
    property string heardText: ""
    property int heardCount: 0
    /** The tab of the open panel, or empty while it is closed. */
    property string panelTab: ""
    /** The tab that its button opens, which this device has shown last, or empty for that of the search. */
    readonly property string lastTab: root.reader.panel || root.reader.view?.panel || ""
    /** Whether the panel lies over the pages, which would keep less than 560 beside it. */
    readonly property bool panelCovers: root.width < DesktopTheme.scaled(880)
    /** Whether it does so now. The client core counts no time that a page is looked at meanwhile. */
    readonly property bool pagesCovered: root.panelTab.length > 0 && root.panelCovers
    /** Whether the bars have no room for all that belongs in them. */
    readonly property bool narrow: root.width < DesktopTheme.scaled(768)
    /** Whether the upper bar has words in the place of its icons. */
    readonly property bool hasWords: !root.panelCovers
    /** Whether the download and full screen have to stand in the panel View. */
    readonly property bool short: root.narrow || pages.width < DesktopTheme.scaled(600)
    /** Whether the lower bar has room for all that belongs in it in one row. */
    readonly property bool oneRow: pages.width >= DesktopTheme.scaled(720)
    /** The side whose button for the turn shows, because the mouse is near it: `left`, `right` or empty. */
    property string near: ""
    /** The page whose corner the mouse is near, or null. The outline for its bookmark shows then. */
    property var nearCorner: null
    /** The control below the mouse, or null. One that goes away under a mouse that stands still is not visible any more. */
    property Item belowMouse: null
    readonly property bool usesControl: controls.activeFocus || root.viewPanel !== null && root.viewPanel.panel.visible
        || root.belowMouse !== null && root.belowMouse.visible
    /** How much of the lower edge a notice leaves free. */
    readonly property real noticeRoom: bottomBar.height + (offerColumn.visible ? offerColumn.height + 16 : 0)

    readonly property alias topBar: topBar
    readonly property alias bottomBar: bottomBar
    readonly property alias controls: controls
    readonly property alias pagesArea: pagesArea
    /** The pages with their bars, beside the panel. */
    readonly property alias pagesFrame: pages
    readonly property alias pointer: hover
    readonly property alias backButton: backButton
    readonly property alias playbackButton: playbackButton
    readonly property alias bookmarkButton: bookmarkButton
    readonly property alias searchButton: searchButton
    readonly property alias panelButton: panelButton
    readonly property alias downloadButton: downloadButton
    readonly property alias fullButton: fullButton
    readonly property alias leftButton: leftButton
    readonly property alias rightButton: rightButton
    /** In the order of reading. */
    readonly property Item previousButton: root.reader.rightToLeft === true ? rightButton : leftButton
    readonly property Item nextButton: root.reader.rightToLeft === true ? leftButton : rightButton
    readonly property alias highlightBar: highlightBar
    readonly property alias returnButton: returnButton
    readonly property alias findStrip: findStrip
    readonly property alias actions: actions
    readonly property alias shrinkButton: shrinkButton
    readonly property alias placeProblem: placeProblem
    readonly property alias noteOffer: noteOffer
    readonly property alias pagesStop: pagesStop
    readonly property alias pagesRing: pagesRing
    readonly property alias notice: notice
    readonly property alias retryButton: retryButton
    /** The open panel, or null. */
    readonly property Item panel: panelLoader.item
    readonly property alias panelLoader: panelLoader

    /** Takes a key for what lies open on the pages: gets the event and returns whether it did. */
    property var overlayTakesKey: null
    /** Does what a key means for the pages, by its name in the client core, where that is more than to pass it on. */
    property var pressPages: null
    /** A part of a page is enlarged. The controls would lie on what somebody wants to see closely. */
    readonly property bool enlarged: !!root.reader.enlarged

    /** The mark that the buttons over the words are about. */
    property var mark: ({})
    /** Where the selected words stand on the pages. */
    property rect selectionPlace: Qt.rect(0, 0, 0, 0)

    signal bookmarkRequested()
    signal downloadRequested()
    /** The member leaves the reader, which has no page to go back to. */
    signal homeRequested()
    signal retryRequested()
    signal copyRequested()
    signal colorChosen(string color)
    signal noteRequested()
    /** `words` are others, which the route takes too, so that Back and Forward come to them again. */
    signal searched()
    /** A new bookmark gets its note. */
    signal offeredNoteRequested()
    signal removeRequested()
    /** The help of the keys is to open. `opener` is the button that a key has pressed for it, or null. */
    signal helpRequested(Item opener)
    /** A key has moved the word cursor. */
    signal wordsMoved()

    focus: false
    anchors.fill: parent

    onPagesCoveredChanged: root.tellCover()
    // Another issue can have opened below the same panel.
    onReadingChanged: root.tellCover()

    function tellCover() { if (root.reading) root.act("cover", { covered: root.pagesCovered }); }

    /** Gives the keys to the pages. A scope would pass them on to what had them last, as to the browser view of a book after a press. */
    function focusInitial() {
        const focused = root.Window.activeFocusItem;
        for (let item = DesktopKeys.holds(root, focused) ? focused : root; item !== root; item = item.parent) item.focus = false;
        pagesStop.focus = false;
        controls.focus = false;
        overlayArea.focus = false;
        highlightBar.focus = false;
        panelLoader.focus = false;
        root.forceActiveFocus();
    }

    /** Passes `name` and its parameters to the open reader. */
    function act(name, parameters) { actions.call(root.names + "." + name, parameters || {}); }

    /** What the open reader answers to `name`, which it does at once, or an empty object. */
    function ask(name, parameters) {
        let value = null;
        actions.call(root.names + "." + name, parameters || {}, answer => { value = answer.value; });
        return value || ({});
    }

    /** Opens the panel at `tab`, whose content gets the keys when a key asked for it or there are no pages beside it. */
    function openPanel(tab) {
        // What had the keys gets them back.
        if (root.panelTab.length === 0) root.panelOpener = DesktopKeys.keyboard && controls.activeFocus ? root.Window.activeFocusItem : null;
        root.panelTab = tab;
        if (tab !== "search") root.act("setView", { panel: tab });
        if (tab === "search" || root.panelCovers || DesktopKeys.keyboard) panelLoader.item.takeFocus();
    }

    /** Shows another tab of the open panel. Its tab keeps the keys, but for the search, which goes on with the field. */
    function changeTab(tab) {
        root.panelTab = tab;
        if (tab === "search") panelLoader.item.takeFocus();
        else root.act("setView", { panel: tab });
    }

    function closePanel() {
        const opener = root.panelOpener;
        root.panelOpener = null;
        root.panelTab = "";
        if (DesktopKeys.keyboard && opener && opener.visible) opener.forceActiveFocus(Qt.BacktabFocusReason);
        else root.focusInitial();
    }

    /** The tab beside the search that this device has shown last. */
    function switchPanel() {
        if (root.panelTab.length > 0 && root.panelTab !== "search") root.closePanel();
        else root.openPanel(root.lastTab);
    }

    function switchSearch() {
        if (root.panelTab === "search") root.closePanel();
        else root.openPanel("search");
    }

    /** Opens the search for a key of the shell, and tells whether there is one. */
    function takesSearch() {
        if (!root.reading || !root.offersSearch) return false;
        if (root.panelTab === "search") panelLoader.item.takeFocus();
        else root.openPanel("search");
        return true;
    }

    /** Searches for the words, or with an empty text for nothing any more. */
    function find(words) {
        root.words = words.trim();
        root.act("find", { q: words });
        root.searched();
    }

    /** Sends the words of the search field. The same as before lead to the next find, on pages that the panel has to leave. */
    function enterSearch(words) {
        if (words.length > 0 && root.ask("enterSearch", { q: words }).stepped === true) return root.leavePanel();
        root.find(words);
    }

    function searchSelected() {
        const words = root.ask("findSelected").words;
        if (!words) return;
        root.words = words;
        root.searched();
        root.openPanel("search");
    }

    /** After a place was chosen from the panel, which leads to the pages. */
    function leavePanel() {
        root.panelOpener = null;
        if (root.panelCovers) root.closePanel();
        else root.giveKeysBack();
    }

    /** Takes over the counts of a reader that opens, so that nothing of the one before is said again. */
    function begin(state) { root.countsSeen = root.countsOf(state); }

    function countsOf(state) {
        return { barAsked: state.barAsked || 0, spoken: state.spoken?.count || 0, notice: state.notice?.count || 0, wakes: state.wakes || 0 };
    }

    /** Says, shows and opens what the reader has asked for since its last report. */
    function answerCounts(state) {
        const seen = root.countsSeen;
        const counts = root.countsOf(state);
        root.countsSeen = counts;
        if (counts.spoken > seen.spoken) root.announcer.Accessible.announce(state.spoken.text, Accessible.Polite);
        if (counts.notice > seen.notice) PageMarks.tell(state.notice.text);
        if (counts.barAsked > seen.barAsked && highlightBar.visible) highlightBar.takeFocus();
        if (counts.wakes > seen.wakes) root.wake();
        const taps = state.taps || 0;
        if (taps !== root.tapsSeen) {
            root.tapsSeen = taps;
            if (root.resting) root.wake();
            else root.resting = true;
        }
    }

    function leave() {
        if (!root.router) return;
        if (root.router.canGoBack) root.router.back();
        else root.homeRequested();
    }

    /** Shows the controls, which go away again once none of them has the focus, the mouse or its panel open. */
    function wake() {
        root.resting = false;
        rest.restart();
    }

    /** The mouse is at this place of the pages. The client core tells a hand that rests from one that wants the controls. */
    function passMouse(at) {
        let told = { wakes: true, near: "", corner: null };
        actions.call("reader.pointer", { x: at.x, y: at.y, width: controls.width, height: controls.height, corners: root.corners, time: Date.now() },
                     answer => { told = answer.value || told; });
        root.near = told.near;
        root.nearCorner = told.corner;
        const control = controls.childAt(at.x, at.y);
        root.pointAt(control === ribbonArea ? ribbonArea.childAt(at.x, at.y) : control);
        console.log("T", Date.now() % 100000, "pass", at.x, at.y, "wakes", told.wakes);
        if (told.wakes) root.wake();
    }

    function pointAt(control) {
        const hasLeft = root.belowMouse !== null && control === null;
        root.belowMouse = control;
        if (hasLeft && !root.resting) rest.restart();
    }

    function loseMouse() {
        console.log("T", Date.now() % 100000, "lose");
        actions.call("reader.pointerLeft", {});
        root.near = "";
        root.nearCorner = null;
        root.pointAt(null);
    }

    /**
     * A finger is at this place of the window. It keeps controls that are there. Where they rest it means the pages below, which
     * would lose its press to controls that come, and a tap brings them. Qt reports the place as one of the pointer, too.
     */
    function passFinger(at) {
        hover.seen = at;
        root.near = "";
        root.nearCorner = null;
        root.belowMouse = null;
        if (!root.resting) root.wake();
    }

    /** A pointer that used a control leaves the keys to the pages, so that Space reads on. */
    function giveKeysBack() { if (!DesktopKeys.keyboard) root.focusInitial(); }

    readonly property var keyNames: ({
        [Qt.Key_Right]: "right", [Qt.Key_Left]: "left", [Qt.Key_Down]: "down", [Qt.Key_Up]: "up",
        [Qt.Key_PageDown]: "pageDown", [Qt.Key_PageUp]: "pageUp", [Qt.Key_Space]: "pageDown",
        [Qt.Key_Home]: "home", [Qt.Key_End]: "end", [Qt.Key_Return]: "enter", [Qt.Key_Enter]: "enter",
        [Qt.Key_Plus]: "zoomIn", [Qt.Key_Equal]: "zoomIn", [Qt.Key_Minus]: "zoomOut", [Qt.Key_0]: "zoomReset"
    })

    /** Those that turn or move the pages. */
    readonly property var readingKeys: ["right", "left", "down", "up", "pageDown", "pageUp", "home", "end"]

    /**
     * Does what a key means in the reader and tells whether it means anything. The shell asks too, because a press on
     * the sidebar takes the focus out of this page, and with `inDetails` while its own panel has the focus. Keys with a
     * modifier belong to the shell.
     */
    function takesKey(event, inDetails) {
        const inPages = !inDetails && root.reading && !panelLoader.activeFocus;
        if (inPages && root.overlayTakesKey !== null && root.overlayTakesKey(event)) return true;
        if (inPages && root.takesKeyOfWords(event)) return true;
        if (root.reading && event.key === Qt.Key_F3 && (event.modifiers & ~Qt.ShiftModifier) === 0) {
            if (root.reader.findStrip) root.act("stepFind", { step: event.modifiers === Qt.ShiftModifier ? -1 : 1 });
            return true;
        }
        const typesPlus = event.key === Qt.Key_Plus && (event.modifiers & ~(Qt.ShiftModifier | Qt.KeypadModifier)) === 0;
        if (DesktopKeys.modified(event) && !typesPlus) return false;
        const held = event.isAutoRepeat;
        if (root.reading && !(root.Window.activeFocusItem instanceof TextInput)) {
            if (event.key === Qt.Key_B) {
                if (!held) root.bookmarkRequested();
                return true;
            }
            if (event.key === Qt.Key_O) {
                if (!held) root.switchPanel();
                return true;
            }
            // Without a jump to undo it does nothing, instead of leaving the reader.
            if (event.key === Qt.Key_Backspace) {
                if (!held && root.reader.returnLabel) root.act("goBack");
                return true;
            }
        }
        if (inDetails) return false;
        if (event.key === Qt.Key_Escape) {
            if (root.panelTab.length > 0) root.closePanel();
            else if (root.reading && root.ask("press", { key: "escape" }).taken === true) return true;
            else if (root.reader.findStrip) root.find("");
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
        if (root.readingKeys.includes(name)) pagesStop.reads = true;
        if (root.pressPages !== null) root.pressPages(name);
        else root.act("press", { key: name });
        if (root.reader.wordCursor === true) root.uncoverWords();
        return true;
    }

    /** Sends the controls away, which would cover the first and the last lines of the page from the word cursor. */
    function uncoverWords() { if (!controls.activeFocus) root.resting = true; }

    /** While something is open on the pages or has the word cursor, these keys belong to it, also those that the shell has another use for. */
    function takesKeyOfWords(event) {
        const hasWords = root.selection !== null || root.reader.wordCursor === true;
        if (!hasWords && !root.reader.note && !root.enlarged) return false;
        if (root.selection !== null && event.matches(StandardKey.Copy)) {
            root.copyRequested();
            return true;
        }
        if (event.key === Qt.Key_Escape && !DesktopKeys.modified(event)) return root.ask("press", { key: "escape" }).taken === true;
        const selects = (event.modifiers & ~Qt.KeypadModifier) === Qt.ShiftModifier;
        const moves = [Qt.Key_Left, Qt.Key_Right, Qt.Key_Up, Qt.Key_Down, Qt.Key_Home, Qt.Key_End].includes(event.key);
        if (!hasWords || !moves || DesktopKeys.modified(event) && !selects) return false;
        // In the bar they go from button to button.
        if (highlightBar.activeFocus) return true;
        root.act("press", { key: root.keyNames[event.key], "extends": selects });
        root.uncoverWords();
        return true;
    }

    Keys.onPressed: event => { event.accepted = root.takesKey(event); }

    ClientActions {
        id: actions
        client: root.client
    }

    Timer {
        id: rest
        interval: root.reader.controlsRest || 3000
        onTriggered: {
            if (root.usesControl) rest.restart();
            else root.resting = true;
        }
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

    /** The button at one side of the pages. It shows for a mouse that is near and for the focus, and a screen reader finds it at all times. */
    component TurnButton: Rectangle {
        id: turnButton
        property string side: ""
        readonly property bool shown: turnButton.enabled && (root.near === turnButton.side || turnIcon.activeFocus)
        property alias iconName: turnIcon.iconName
        /** What it does, as the client core says: `step`, `label` and whether it is `possible`. */
        property var turn: null
        property alias button: turnIcon

        anchors.verticalCenter: parent.verticalCenter
        visible: root.turnsAside
        enabled: turnButton.turn !== null && turnButton.turn.possible
        width: turnIcon.width
        height: turnIcon.height
        radius: DesktopTheme.radius.md
        color: DesktopTheme.color.card
        border.width: 1
        border.color: DesktopTheme.color.border
        opacity: turnButton.shown ? 1 : 0

        Behavior on opacity { NumberAnimation { duration: DesktopTheme.reducedMotion ? 0 : 120; easing.type: Easing.OutQuad } }

        // Out of sight it leaves a press to the pages.
        Binding {
            target: turnIcon.mouseArea
            property: "enabled"
            value: turnButton.shown
        }

        DesktopIconButton {
            id: turnIcon
            size: "iconLg"
            onPaper: true
            tooltip: turnButton.turn !== null ? turnButton.turn.label : ""
            variant: "ghost"
            onClicked: {
                root.act("turn", { step: turnButton.turn.step });
                root.giveKeysBack();
            }
        }
    }

    /** The pages with their controls, which make room for the panel beside them. */
    Item {
        id: pages
        width: root.width - (root.panelTab.length > 0 && !root.panelCovers ? panelLoader.width : 0)
        height: parent.height
        visible: !root.pagesCovered

        Item {
            id: pagesArea
            anchors.fill: parent

            DesktopAnnouncement {
                item: root.announcer
                text: root.heardText
                count: root.heardCount
                urgent: false
            }
        }

        FocusScope {
            id: controls
            objectName: "readerControls"
            anchors.fill: parent
            visible: root.reading && !root.enlarged
            onVisibleChanged: if (!controls.visible && controls.activeFocus) root.focusInitial()
            /** The lower edge of what stands above the lower bar. */
            readonly property real aboveBar: bottomBar.y - 16 - (findStrip.visible && findStrip.raised ? findStrip.height : 0)
                - (placeProblem.visible ? placeProblem.height : 0)
            // They keep their places among the Tab stops and come back with the focus.
            opacity: root.resting ? 0 : 1
            onActiveFocusChanged: root.wake()
            // A control that goes, such as the ribbon of a removed bookmark, leaves the keys to the scope around it.
            Window.onActiveFocusItemChanged: if (controls.Window.activeFocusItem === controls) Qt.callLater(controls.passKeysOn)

            function passKeysOn() { if (controls.Window.activeFocusItem === controls) root.focusInitial(); }

            Behavior on opacity { NumberAnimation { duration: DesktopTheme.reducedMotion ? 0 : 120; easing.type: Easing.OutQuad } }

            // The controls lie over the pages, which hear nothing of a pointer that hovers.
            HoverHandler {
                id: hover
                property point seen: Qt.point(-1, -1)
                /** The pointer itself has moved, and not only the pages below it. */
                signal moved()
                onPointChanged: {
                    const at = point.scenePosition;
                    console.log("T", Date.now() % 100000, "point", at.x, at.y, point.device?.type, "seen", seen.x);
                    if (at.x === seen.x && at.y === seen.y) return;
                    if (point.device?.type === PointerDevice.TouchScreen) return root.passFinger(at);
                    seen = at;
                    root.passMouse(point.position);
                    moved();
                }
                onHoveredChanged: if (!hovered) root.loseMouse()
            }

            Item {
                id: ribbonArea
                anchors.fill: parent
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
                    shortcut: "Esc"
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
                        text: root.heading
                        heading: true
                        fontWeight: 600
                    }

                    DesktopText {
                        objectName: "readerIssue"
                        width: parent.width
                        visible: text.length > 0
                        text: root.subheading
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
                            root.bookmarkRequested();
                            root.giveKeysBack();
                        }

                        Binding {
                            target: bookmarkButton.icon
                            property: "filled"
                            value: bookmarkButton.checked
                        }
                    }

                    ReaderTool {
                        id: searchButton
                        objectName: "readerSearch"
                        anchors.verticalCenter: parent.verticalCenter
                        visible: root.offersSearch
                        icon: "search"
                        action: root.searchText
                        word: "Search"
                        shortcut: "Ctrl+F"
                        showsWord: root.hasWords
                        twoState: true
                        checked: root.panelTab === "search"
                        onClicked: root.switchSearch()
                    }

                    ReaderTool {
                        id: panelButton
                        objectName: "readerPanel"
                        anchors.verticalCenter: parent.verticalCenter
                        icon: "panel-right"
                        action: root.panelText
                        word: root.panelWord
                        showsWord: root.hasWords
                        shortcut: "O"
                        twoState: true
                        checked: root.panelTab.length > 0 && root.panelTab !== "search"
                        onClicked: {
                            root.giveKeysBack();
                            root.switchPanel();
                        }
                    }

                    Item {
                        id: viewArea
                        anchors.verticalCenter: parent.verticalCenter
                        width: childrenRect.width
                        height: childrenRect.height
                    }

                    ReaderTool {
                        id: downloadButton
                        objectName: "readerDownload"
                        anchors.verticalCenter: parent.verticalCenter
                        visible: !root.short && root.canDownload
                        icon: "download"
                        action: root.downloading ? "Downloading the file…" : "Download the file"
                        word: "Download"
                        showsWord: root.hasWords
                        enabled: !root.downloading
                        onClicked: {
                            root.downloadRequested();
                            root.giveKeysBack();
                        }
                    }

                    ReaderTool {
                        id: fullButton
                        objectName: "readerFullScreen"
                        anchors.verticalCenter: parent.verticalCenter
                        visible: !root.short
                        icon: root.fillsWindow ? "exit-fullscreen" : "fullscreen"
                        action: root.fillsWindow ? "Leave full screen" : "Full screen"
                        word: fullButton.action
                        showsWord: root.hasWords
                        shortcut: "F"
                        onClicked: {
                            root.fillsWindow = !root.fillsWindow;
                            root.giveKeysBack();
                        }
                    }
                }
            }

            TurnButton {
                id: leftButton
                objectName: "readerLeft"
                side: "left"
                anchors.left: parent.left
                anchors.leftMargin: root.turnMargin
                iconName: "chevron-left"
                turn: root.reader.leftTurn || null
            }

            TurnButton {
                id: rightButton
                objectName: "readerRight"
                side: "right"
                anchors.right: parent.right
                anchors.rightMargin: root.turnMargin
                iconName: "chevron-right"
                turn: root.reader.rightTurn || null
            }

            ReaderOffer {
                id: returnButton
                objectName: "readerReturn"
                inBar: root.returnPlace !== null
                parent: root.returnPlace ?? controls
                x: returnButton.inBar ? 0 : 16
                y: returnButton.inBar ? Math.round((parent.height - height) / 2) : controls.aboveBar - height
                visible: !!root.reader.returnLabel
                room: returnButton.inBar ? parent.width : parent.width - 32
                text: root.reader.returnStart || root.reader.returnLabel || ""
                ending: root.reader.returnEnd || ""
                onClicked: {
                    root.act("goBack");
                    root.giveKeysBack();
                }
                onVanished: root.focusInitial()
            }

            Column {
                id: offerColumn
                readonly property bool fitsBeside: returnButton.inBar || !returnButton.visible || width + returnButton.width + 48 <= parent.width
                anchors.right: parent.right
                anchors.rightMargin: 16
                y: (offerColumn.fitsBeside ? controls.aboveBar : returnButton.y - 8) - height
                visible: root.hasOffers
                spacing: 8
            }

            FindStrip {
                id: findStrip
                objectName: "findStrip"
                parent: root.stripPlace ?? controls
                raised: root.stripPlace === null
                // In the lower row of narrow pages it begins where the chapter would.
                x: findStrip.raised ? parent.width - width - 16 : root.oneRow ? parent.width - width : 0
                y: findStrip.raised ? controls.aboveBar + 8 : Math.round((parent.height - height) / 2)
                visible: !!root.reader.findStrip
                strip: root.reader.findStrip || null
                onStepped: step => {
                    root.act("stepFind", { step: step });
                    root.giveKeysBack();
                }
                onEnded: {
                    root.find("");
                    root.focusInitial();
                }
                onVanished: root.focusInitial()
            }

            // On the edge of the bar, which has no room of its own for it in a narrow window.
            Rectangle {
                id: placeProblem
                objectName: "readerPlaceProblem"
                readonly property alias text: placeProblemText.text
                y: bottomBar.y - height + 1
                width: placeProblemText.implicitWidth + 32
                height: placeProblemText.height + 8
                visible: text.length > 0
                topRightRadius: DesktopTheme.radius.md
                color: DesktopTheme.color.card
                border.width: 1
                border.color: DesktopTheme.color.border

                DesktopText {
                    id: placeProblemText
                    x: 16
                    y: 4
                    text: root.reader.placeProblem || ""
                    typeRole: DesktopTheme.text.caption

                    DesktopAnnouncement {
                        item: controls
                        text: placeProblemText.text
                        urgent: false
                    }
                }
            }

            Bar {
                id: bottomBar
                objectName: "readerBottomBar"
                height: root.bottomHeight
                anchors.bottom: parent.bottom

                Edge { anchors.top: parent.top }

                Item {
                    id: placeArea
                    x: 16
                    width: parent.width - 32
                    height: parent.height
                }
            }
        }

        FocusScope {
            id: overlayArea
            anchors.fill: parent
        }

        NoteOffer {
            id: noteOffer
            offer: root.reader.noteOffer || null
            onPressed: {
                root.offeredNoteRequested();
                root.act("endNoteOffer");
            }
            onEnded: root.act("endNoteOffer")
            onVanished: root.focusInitial()
        }

        // The offer follows the button that has set the bookmark.
        Binding {
            target: bookmarkButton.KeyNavigation
            property: "tab"
            value: noteOffer.visible ? noteOffer.button : null
        }

        ReaderOffer {
            id: shrinkButton
            objectName: "readerShrink"
            anchors.horizontalCenter: parent.horizontalCenter
            anchors.bottom: parent.bottom
            anchors.bottomMargin: 16
            visible: root.reading && root.enlarged
            room: parent.width - 32
            text: root.reader.enlarged ? root.reader.enlarged.label : ""
            onClicked: {
                root.act("shrink");
                root.focusInitial();
            }
            onVanished: root.focusInitial()
        }

        HighlightBar {
            id: highlightBar
            objectName: "highlightBar"
            selection: root.selection
            colors: root.reader.highlightColors || []
            searchText: root.searchText
            paper: root.reader.paper || root.reader.view?.paper || ""
            place: root.selectionPlace
            from: topBar.height + 8
            to: parent.height - bottomBar.height - 8
            onCopyRequested: {
                root.copyRequested();
                root.giveKeysBack();
            }
            onColorChosen: color => {
                root.colorChosen(color);
                root.giveKeysBack();
            }
            onNoteRequested: root.noteRequested()
            onSearchRequested: root.searchSelected()
            onRemoveRequested: root.removeRequested()
            onVanished: root.focusInitial()
        }

        // The stop of the Tab key for the pages, whose keys all go to the reader. It holds no focus that came another way, so an
        // issue opens without a ring. The ring stays when the bars rest, until somebody reads.
        Item {
            id: pagesStop
            objectName: "readerPages"
            /** Whether a key has turned or moved the pages since the focus came. */
            property bool reads: false
            anchors.fill: parent
            visible: root.reading
            activeFocusOnTab: true
            Accessible.role: Accessible.Grouping
            Accessible.name: "Pages"
            Accessible.focusable: true
            Accessible.focused: pagesStop.activeFocus
            onActiveFocusChanged: {
                pagesStop.reads = false;
                if (pagesStop.activeFocus) root.wake();
            }

            Rectangle {
                id: pagesRing
                anchors.fill: parent
                visible: !pagesStop.reads && DesktopKeys.showsFocus(pagesStop)
                color: "transparent"
                border.color: DesktopTheme.focus.ringColor
                border.width: DesktopTheme.focus.ringWidth

                Rectangle {
                    anchors.fill: parent
                    anchors.margins: DesktopTheme.focus.ringWidth
                    color: "transparent"
                    border.color: DesktopTheme.color.background
                    border.width: DesktopTheme.focus.ringOffset
                }
            }
        }

        Item {
            id: openingArea
            anchors.fill: parent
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
                text: root.noticeName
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
                    text: root.reader.busy !== true ? "Retry" : root.busyText
                    enabled: root.reader.busy !== true
                    onClicked: root.retryRequested()
                }

                DesktopButton {
                    objectName: "readerNoticeDownload"
                    visible: root.canDownload
                    text: root.downloading ? "Downloading…" : "Download the file"
                    enabled: !root.downloading
                    onClicked: root.downloadRequested()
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
        width: root.panelCovers ? parent.width : DesktopTheme.scaled(320)
        height: parent.height
        active: root.panelTab.length > 0
        sourceComponent: root.panelComponent
    }
}
