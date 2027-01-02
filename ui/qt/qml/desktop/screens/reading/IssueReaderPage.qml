import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * An open issue: its pages on the whole area, with a bar above and one below that go away while nobody uses them. The
 * client core turns, zooms and moves the pages, holds their pictures and reports where the member stands; this draws
 * what it says.
 *
 * The route can ask for a `page`, as the result of a search does with the words `q`. The core opens the issue there and
 * marks the words. This page stays when the route goes to another issue, so that the next one opens in full screen as well.
 */
ReaderFrame {
    id: root
    readonly property string issueId: String(root.params.publicId || "")
    /** The page that the route asked for, or 0. */
    property int askedPage: 0
    /** What was searched when a result opened the issue, or empty. */
    property string askedWords: ""
    readonly property var issue: root.reader.issue || null
    readonly property string title: root.issue ? root.issue.fullName : "Reading"
    /** The words of the pages stand in their place. */
    readonly property bool asText: !!root.reader.text
    /** The shown pages with their places on the stage, each with its `page`. */
    readonly property var placedPages: {
        const scrolled = root.reader.scroll ? Qt.point(strip.flickable.contentX, strip.flickable.contentY) : Qt.point(0, 0);
        const placed = sheet => sheet.pages.map(page => ({
            page: page, area: Qt.rect(sheet.offset + sheet.left + page.left - scrolled.x, sheet.top - scrolled.y, page.width, sheet.height)
        }));
        return [].concat(...(root.reader.sheets || []).filter(sheet => sheet.side === 0).map(placed));
    }
    /** The page with the selection, on the stage. */
    readonly property rect selectionPage: {
        const placed = root.selection ? root.placedPages.find(one => one.page.page === root.selection.page) : undefined;
        return placed ? placed.area : Qt.rect(0, 0, 0, 0);
    }
    /** Those that have buttons for their bookmarks at their corners. */
    readonly property var ribbons: root.placedPages.filter(placed => placed.page.ribbonButton === true)
        .map(placed => root.ribbonOf(placed)).filter(ribbon => ribbon.fits)
    readonly property var offeredRibbon: {
        const offer = root.reader.noteOffer;
        const placed = offer ? root.placedPages.find(one => one.page.page === offer.page) : undefined;
        return placed ? root.ribbonOf(placed) : ({ x: 0, y: 0, atLeft: false });
    }
    /** The sheet that a screen reader has heard of last. */
    property string heardSheet: ""
    /** What there is to draw of the search in the issue. */
    readonly property var search: Object.assign({ searchable: false, words: "", loading: false, failed: false, message: "", pages: [] },
                                                searchWatch.state)

    readonly property alias stage: stage
    readonly property alias strip: strip
    readonly property alias pageText: pageText
    readonly property alias ribbonRow: ribbonRow
    readonly property alias titleEndText: titleEndText
    readonly property alias allIssuesButton: allIssuesButton
    readonly property alias chooser: chooser
    readonly property alias startHandle: startHandle
    readonly property alias endHandle: endHandle
    readonly property alias previousIssueButton: previousIssueButton
    readonly property alias nextIssueButton: nextIssueButton

    routeName: "reading.issue"
    openItem: root.issue ? root.issue.fullName : ""
    names: "reading"
    announcer: stage
    heading: root.issue ? root.issue.publication.title : ""
    subheading: root.issue ? root.issue.storyLine : ""
    searchText: "Search this issue"
    panelText: "Pages and bookmarks"
    panelWord: "Pages"
    canDownload: root.issue !== null && root.issue.canDownload === true
    downloading: IssueDownloads.isRunning(root.issue)
    viewPanel: viewPanel
    returnPlace: root.oneRow && (root.reader.pageCount || 0) > 1 ? backPlace : null
    hasOffers: !!root.reader.previousIssue || !!root.reader.nextIssue || !!root.reader.titleEnd
    stripPlace: root.oneRow ? stripPlace : null
    pressPages: name => root.press(name)
    turnsAside: !root.asText
    noteOffer.signX: root.offeredRibbon.x
    noteOffer.signY: Math.max(root.offeredRibbon.y, root.topBar.height)
    noteOffer.atLeft: root.offeredRibbon.atLeft
    noticeName: root.issue ? root.issue.fullName : ""
    busyText: root.issue ? "Looking for the file…" : "Opening the issue…"
    mark: root.selection === null ? ({}) : ({
        kind: root.selection.kind, issueId: root.selection.issueId, markId: root.selection.markId, page: root.selection.page, note: root.selection.note,
        text: root.ask("selectedText").text || ""
    })
    selectionPlace: root.selection === null ? Qt.rect(0, 0, 0, 0) : Qt.rect(
        root.selectionPage.x + root.selection.box.left * root.selectionPage.width, root.selectionPage.y + root.selection.box.top * root.selectionPage.height,
        root.selection.box.width * root.selectionPage.width, root.selection.box.height * root.selectionPage.height)

    onBookmarkRequested: root.switchBookmark()
    onDownloadRequested: IssueDownloads.ask(root.issue)
    onHomeRequested: root.router.navigate(root.issue ? ReadingRoutes.title({ publicId: root.issue.publication.publicId }) : ReadingRoutes.home)
    onRetryRequested: watch.retry()
    onCopyRequested: root.copyWords()
    onColorChosen: color => PageMarks.colour(root.mark, color)
    onNoteRequested: PageMarks.noteRequested(root.mark)
    onRemoveRequested: PageMarks.remove(root.mark)
    onSearched: if (root.router) root.writeRoute(Number(root.router.query.page) || 0)
    onOfferedNoteRequested: PageMarks.noteRequested({ kind: "bookmark", issueId: root.issueId, page: root.reader.noteOffer.page, note: "" })

    function readRoute() {
        const query = root.router ? root.router.query : {};
        root.askedPage = Number(query.page) || 0;
        root.askedWords = query.q || "";
        root.words = root.askedWords;
    }

    /** Changes the route of the open issue, which stays as it is. */
    function writeRoute(page) {
        root.selfNavigating = true;
        try {
            root.router.replace(ReadingRoutes.issuePage(root.issueId, page, root.words));
        } finally {
            root.selfNavigating = false;
        }
    }

    /** Takes the page out of the route once the member has turned to another one, so that Forward opens the issue where they stopped. */
    function forgetAskedPage() {
        if (root.reader.turned !== true || !root.router || root.router.query.page === undefined) return;
        root.writeRoute(0);
    }

    function switchBookmark() {
        const bookmark = root.reader.bookmark;
        if (bookmark) root.switchBookmarkOf(bookmark.page, bookmark.set);
    }

    function switchBookmarkOf(page, isSet) {
        // The core knows the note, which comes back with the bookmark.
        if (isSet) PageMarks.remove({ kind: "bookmark", issueId: root.issueId, page: page });
        else PageMarks.setBookmark(root.issueId, page);
    }

    /** Where the ribbon of a page hangs, or would: in the upper outer corner of what is in sight of it. */
    function ribbonOf(placed) {
        const inset = 12, width = 20;
        const from = Math.max(0, placed.area.x), to = Math.min(stage.width, placed.area.x + placed.area.width);
        return {
            page: placed.page.page, atLeft: placed.page.ribbonAtLeft === true, label: placed.page.bookmarkLabel, on: placed.page.bookmarked === true,
            noted: placed.page.noted || null, corner: placed.page.ribbonAtLeft ? from : to,
            x: placed.page.ribbonAtLeft ? from + inset : to - inset - width, y: Math.max(0, placed.area.y), fits: to - from >= width + 2 * inset
        };
    }

    /** Goes to a page that was chosen from the panel, and brings a highlight on it into sight. */
    function openPage(page, markId) {
        root.act("goTo", { page: page, markId: markId || "" });
        root.leavePanel();
    }

    function openFind(page) {
        root.act("goToFind", { page: page });
        root.leavePanel();
    }

    function press(key) {
        const answer = root.ask("press", { key: key, atStart: pageText.atStart, atEnd: pageText.atEnd });
        if (answer.textBy) pageText.moveBy(answer.textBy);
    }

    /** That of the books, which this text has too. */
    function chooseTextSize(size) { root.actions.call("books.setView", { size: size }); }

    function copyMarks() {
        const copied = root.ask("marksText");
        DesktopClipboard.put(copied.text);
        PageMarks.tell(copied.message);
    }

    function openAllIssues() { root.router.navigate(ReadingRoutes.title({ publicId: root.reader.titleEnd.publicationId })); }

    function copyWords() {
        const copied = root.ask("selectedText");
        if (!copied.text) return;
        DesktopClipboard.put(copied.text);
        PageMarks.tell(copied.message);
    }

    function passHand(name, parameters) {
        if (name === "touch" && !parameters.mouse) root.passFinger(stage.mapToItem(null, parameters.x, parameters.y));
        root.act(name, parameters);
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
        strip.settles = stage.settles;
        const opened = root.reader.status !== "reading" && state.status === "reading";
        root.reader = state;
        if (state.issue) root.offersSearch = state.offersSearch !== false;
        if (state.status === "opening") {
            // The words belonged to the reader before.
            if (root.panelTab === "search") root.closePanel();
            root.heardSheet = "";
            root.heardText = "";
            root.begin(state);
            root.measure();
        }
        root.hear(state);
        // The pages may have moved below it.
        Qt.callLater(root.lookBelowPointer);
        if (opened) root.wake();
        root.forgetAskedPage();
        root.answerCounts(state);
    }

    /** A screen reader hears of another sheet, or another page of a strip, and not again of the same one when a bookmark has changed. */
    function hear(state) {
        const shown = (state.sheets || []).find(sheet => sheet.side === 0);
        const key = state.scroll ? String(state.page) : shown ? shown.key : "";
        if (!shown || key === root.heardSheet) return;
        root.heardSheet = key;
        root.heardText = state.shownText;
    }

    /** Gives the mouse pointer the shape of what a press would do. While it is pressed it keeps the one it had. */
    function lookBelowPointer() {
        if (!root.visible || !root.pointer.hovered || stage.mouse.pressed || strip.hands.mouse.pressed) return;
        const at = root.pointer.point.position;
        stage.pointer = root.ask("pointAt", { x: at.x, y: at.y }).cursor || "arrow";
    }

    Component.onCompleted: root.readRoute()

    onParamsChanged: {
        root.readRoute();
        if (root.reader.status !== "opening") root.focusInitial();
    }

    ReaderStage {
        id: stage
        objectName: "readerStage"
        anchors.fill: parent
        visible: root.reading
        reader: root.reader
        issueId: root.issueId
        covered: root.resting ? 0 : root.topBar.height
        onActed: (name, parameters) => root.passHand(name, parameters)
        onWidthChanged: root.measure()
        onHeightChanged: root.measure()
        onPixelRatioChanged: root.measure()

        Behavior on covered { NumberAnimation { duration: DesktopTheme.reducedMotion ? 0 : 120; easing.type: Easing.OutQuad } }
    }

    ScrollStage {
        id: strip
        objectName: "readerScrollStage"
        anchors.fill: parent
        enabled: root.reading
        reader: root.reader
        issueId: root.issueId
        covered: stage.covered
        pixelRatio: stage.pixelRatio
        pointer: stage.pointer
        onActed: (name, parameters) => root.passHand(name, parameters)
    }

    PageAsText {
        id: pageText
        objectName: "readerPageAsText"
        anchors.fill: parent
        text: root.reader.text || null
        paper: root.reader.paper || ""
        above: root.topBar.height
        below: root.bottomBar.height
        hasPrevious: root.reader.before === true
        hasNext: root.reader.after === true
        onTurned: step => {
            root.act("turn", { step: step });
            root.giveKeysBack();
        }
        onActed: (name, parameters) => root.passHand(name, parameters)
    }

    /** A bar that rests lies over pages that scroll, or over text, which a finger means there. */
    component RestingBar: ReaderTouch {
        width: parent.width
        visible: root.reading && root.resting && (root.asText || !!root.reader.scroll)
        onTouched: (phase, points) => (root.asText ? pageText : strip).hands.followFingers(phase,
            points.map(point => ({ pointId: point.pointId, x: point.x, y: point.y + y })))
    }

    data: [
        ClientWatch {
            id: watch
            client: root.client
            name: root.issueId.length > 0 ? "reading.reader" : ""
            parameters: ({ issueId: root.issueId, page: root.askedPage, q: root.askedWords, scrolls: true, dates: SystemDates.words })
            onStateChanged: root.show(watch.state)
        },
        ClientWatch {
            id: searchWatch
            client: root.client
            name: watch.name.length > 0 ? "reading.readerSearch" : ""
        },
        Connections {
            target: root.router
            ignoreUnknownSignals: true
            // The route of the page that comes next does not open the issue anew.
            function onRouteChanged() { if (!root.selfNavigating && root.router.path === ReadingRoutes.issue(root.issueId)) root.readRoute(); }
        },
        Connections {
            target: root.pointer
            function onMoved() { root.lookBelowPointer(); }
        }
    ]

    viewArea: ReaderViewPanel {
        id: viewPanel
        reader: root.reader
        area: root.pagesFrame
        below: root.topBar.height
        showsWord: root.hasWords
        narrow: root.narrow
        short: root.short
        canDownload: root.canDownload
        downloading: root.downloading
        fillsWindow: root.fillsWindow
        onViewChosen: view => root.act("setView", view)
        onHelpRequested: root.helpRequested(DesktopKeys.keyboard ? viewPanel.button : null)
        onDirectionChosen: direction => root.act("setDirection", { direction: direction })
        onShiftRequested: root.act("shiftPairs")
        onTextRequested: on => root.act("readAsText", { on: on })
        onTextSizeChosen: size => root.chooseTextSize(size)
        onDownloadRequested: root.downloadRequested()
        onFullScreenRequested: root.fillsWindow = !root.fillsWindow
        onClosed: {
            root.giveKeysBack();
            root.wake();
        }
    }

    placeBar: [
        Item {
            id: backPlace
            width: DesktopTheme.scaled(152)
            height: parent.height
        },
        ReaderChooser {
            id: chooser
            anchors.verticalCenter: parent.verticalCenter
            width: parent.width
            before: root.returnPlace !== null ? backPlace.width : 0
            after: stripPlace.width
            pageCount: root.reader.pageCount || 1
            step: root.reader.step || 1
            stepCount: root.reader.stepCount || 1
            pageText: root.reader.pageText || ""
            hasPairs: root.reader.twoPages === true
            shownText: root.reader.shownText || ""
            rightToLeft: root.reader.rightToLeft === true
            onNameAsked: step => chooser.draggedName = root.ask("nameStep", { step: step })
            onStepChosen: step => {
                root.act("goTo", { step: step });
                root.giveKeysBack();
            }
            onPageChosen: page => {
                root.act("goTo", { page: page });
                root.giveKeysBack();
            }
            onDone: root.focusInitial()
        },
        Item {
            id: stripPlace
            anchors.right: parent.right
            width: root.oneRow && root.findStrip.visible ? root.findStrip.width : 0
            height: parent.height
        }
    ]

    corners: root.ribbons.map(ribbon => ({ page: ribbon.page, x: ribbon.corner, y: Math.max(ribbon.y, root.topBar.height) }))
    ribbonButtons: Repeater {
        id: ribbonRow
        model: DesktopRowModel {
            keyField: "page"
            items: root.ribbons
        }

        delegate: RibbonButton {
            readonly property var ribbon: JSON.parse(model.json)
            objectName: "readerRibbon-" + ribbon.page
            x: ribbon.x - (width - 20) / 2
            y: Math.max(ribbon.y, root.topBar.height)
            label: ribbon.label
            on: ribbon.on
            near: root.nearCorner === ribbon.page
            repeated: ribbon.page === root.reader.page && !ribbon.noted
            pressable: !root.resting
            onClicked: {
                root.giveKeysBack();
                if (ribbon.noted) PageMarks.noteRequested(ribbon.noted);
                else root.switchBookmarkOf(ribbon.page, ribbon.on);
            }
        }
    }

    offers: [
        ReaderOffer {
            id: previousIssueButton
            objectName: "readerPreviousIssue"
            anchors.right: parent.right
            visible: !!root.reader.previousIssue
            room: root.controls.width - 32
            text: root.reader.previousIssue ? root.reader.previousIssue.label : ""
            onClicked: root.openIssue(root.reader.previousIssue)
            onVanished: root.focusInitial()
        },
        ReaderOffer {
            id: nextIssueButton
            objectName: "readerNextIssue"
            anchors.right: parent.right
            visible: !!root.reader.nextIssue
            room: root.controls.width - 32
            text: root.reader.nextIssue ? root.reader.nextIssue.label : ""
            onClicked: root.openIssue(root.reader.nextIssue)
            onVanished: root.focusInitial()
        },
        Row {
            anchors.right: parent.right
            visible: !!root.reader.titleEnd
            spacing: 8

            Rectangle {
                anchors.verticalCenter: parent.verticalCenter
                width: titleEndText.implicitWidth + 16
                height: allIssuesButton.height
                radius: DesktopTheme.radius.md
                color: DesktopTheme.color.card

                DesktopText {
                    id: titleEndText
                    objectName: "readerTitleEnd"
                    anchors.centerIn: parent
                    text: root.reader.titleEnd ? root.reader.titleEnd.text : ""
                    typeRole: DesktopTheme.text.bodySm
                }
            }

            ReaderOffer {
                id: allIssuesButton
                objectName: "readerAllIssues"
                room: root.controls.width - 32
                text: root.reader.titleEnd ? root.reader.titleEnd.label : ""
                onClicked: root.openAllIssues()
                onVanished: root.focusInitial()
            }
        }
    ]

    overlays: [
        // While the controls rest, a finger that touches one of them means the page below it.
        ReaderTouch {
            anchors.fill: parent
            visible: root.reading && root.resting && !root.reader.scroll && !root.asText
            onTouched: (phase, points) => stage.followFingers(phase, points)
        },
        RestingBar { height: root.topBar.height },
        RestingBar {
            anchors.bottom: parent.bottom
            height: root.bottomBar.height
        },
        SelectionHandle {
            id: startHandle
            objectName: "selectionStart"
            end: root.selection !== null && root.selection.handles === true ? root.selection.start : null
            page: root.selectionPage
            color: PagePaper.inkOf(root.reader.paper).cursor
            onDragged: (phase, x, y) => root.act("select", { handle: "start", phase: phase, x: x, y: y })
        },
        SelectionHandle {
            id: endHandle
            objectName: "selectionEnd"
            end: root.selection !== null && root.selection.handles === true ? root.selection.end : null
            page: root.selectionPage
            color: PagePaper.inkOf(root.reader.paper).cursor
            onDragged: (phase, x, y) => root.act("select", { handle: "end", phase: phase, x: x, y: y })
        }
    ]

    opening: DesktopSkeleton {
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

    panelComponent: ReaderPanel {
        tab: root.panelTab
        covers: root.panelCovers
        entries: [{ key: "pages", label: "Pages" }, { key: "bookmarks", label: "Bookmarks" }]
            .concat(root.offersSearch ? [{ key: "search", label: "Search" }] : [])
        part: root.panelTab === "search" ? searchPart : root.panelTab === "bookmarks" ? marksPart : pagesPart
        onTabChosen: tab => root.changeTab(tab)
        onCloseRequested: root.closePanel()
    }

    Component {
        id: pagesPart
        PageOverview {
            client: root.client
            issueId: root.issueId
            paper: root.reader.paper || ""
            pixelRatio: stage.pixelRatio
            onPageChosen: page => root.openPage(page)
        }
    }

    Component {
        id: marksPart
        MarkList {
            client: root.client
            issueId: root.issueId
            paper: root.reader.paper || ""
            pixelRatio: stage.pixelRatio
            onChosen: mark => root.openPage(mark.openPage, mark.kind === "highlight" ? mark.markId : "")
            onCopyRequested: root.copyMarks()
        }
    }

    Component {
        id: searchPart
        ReaderSearch {
            client: root.client
            search: root.search
            finds: root.search.pages
            keyField: "page"
            placeholder: "Words on the pages"
            loadingText: "Searching the pages…"
            onSubmitted: words => root.enterSearch(words)
            onChosen: find => root.openFind(find.page)
        }
    }
}
