import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * An open book in the design of its publisher, whose pages an engine lays out in a browser view. The client core decides what
 * it shows and reports where the member stands; this places the view, the ribbons and what opens on the pages.
 *
 * The route can ask for a place, `section` and `character`, as the result of a search does with the words `q`. The core opens
 * the book there and marks the words, and `list=finds` opens the list of all finds beside the pages.
 */
ReaderFrame {
    id: root
    // The engine leaves room for the button beside the text.
    turnMargin: 4
    readonly property string bookId: String(root.params.publicId || "")
    /** The place that the route asked for, or null. */
    property var askedPlace: null
    /** What was searched when a result opened the book, or empty. */
    property string askedWords: ""
    /** What is searched in it now. */
    property string words: ""
    /** Whether the list of the finds is still to open. */
    property bool listsFinds: false
    /** What the core has reported. Without a browser view `reader` says why instead. */
    property var reported: ({ status: "opening" })
    readonly property var book: root.reader.book || null
    readonly property string title: root.book ? root.book.title : "Reading"
    readonly property bool opens: root.reader.status === "opening" || root.reader.status === "preparing"

    readonly property alias view: view
    readonly property alias placeSlider: placeRow
    readonly property alias note: note
    readonly property alias linkDialog: linkDialog
    readonly property alias ribbons: ribbons
    readonly property alias texts: texts
    readonly property alias failure: failure
    readonly property alias failureRetry: failureRetry

    routeName: "books.reader"
    names: "books"
    announcer: stage
    heading: root.book ? root.book.title : ""
    subheading: root.book ? root.book.authorsText : ""
    searchText: "Search this book"
    panelText: "Contents and bookmarks"
    panelWord: "Contents"
    canDownload: root.book !== null && root.book.canDownload === true
    downloading: BookDownloads.isRunning(root.book)
    viewPanel: viewPanel
    returnPlace: placeRow.backPlace
    bottomHeight: !root.oneRow ? Math.max(topBar.height, 2 * placeRow.rowHeight + 20) : topBar.height
    noticeName: root.book ? root.book.title : ""
    busyText: "Opening the book…"
    overlayTakesKey: note.takesKey
    mark: root.selection || ({})
    selectionPlace: root.selection === null || !root.selection.box ? Qt.rect(0, 0, 0, 0)
        : Qt.rect(root.selection.box.left, root.selection.box.top, root.selection.box.width, root.selection.box.height)

    onBookmarkRequested: PageMarks.switchBookmark()
    onDownloadRequested: BookDownloads.ask(root.book)
    onHomeRequested: root.router.navigate(root.book ? BookRoutes.book(root.bookId) : BookRoutes.home)
    onRetryRequested: {
        if (view.problem.length === 0) return watch.retry();
        view.start();
        root.show(root.reported);
    }
    onCopyRequested: {
        const copied = root.ask("selectedText");
        if (!copied.text) return;
        DesktopClipboard.put(copied.text);
        PageMarks.tell(copied.message);
    }
    onColorChosen: color => PageMarks.colour(root.mark, color)
    onNoteRequested: PageMarks.noteRequested(root.mark)
    onRemoveRequested: PageMarks.remove(root.mark)

    function readRoute() {
        const query = root.router ? root.router.query : {};
        const section = Number(query.section), character = Number(query.character);
        root.askedPlace = section >= 1 && character >= 0 ? { section: Math.floor(section), character: Math.floor(character) } : null;
        root.askedWords = query.q || "";
        root.words = root.askedWords;
        root.listsFinds = query.list === "finds";
    }

    /** Changes the route of the open book, which stays as it is. */
    function writeRoute(place) {
        root.selfNavigating = true;
        try {
            root.router.replace(BookRoutes.readerAt(root.bookId, place, root.words));
        } finally {
            root.selfNavigating = false;
        }
    }

    /** Searches the book. The words are in its route too, so that Back and Forward come to them again. */
    function find(words) {
        root.words = words.trim();
        root.act("find", { q: words });
        if (root.router) root.writeRoute(root.router.query.section !== undefined ? root.askedPlace : null);
    }

    /** Takes the place out of the route once the member has read on, so that Forward opens the book where they stopped. */
    function forgetAskedPlace() {
        if (root.reader.turned !== true || !root.router || root.router.query.section === undefined) return;
        root.writeRoute(null);
    }

    /** Tells where the controls of narrow pages end, above which the words have to end. */
    function measure() {
        root.act("resize", { width: stage.width, roomBelow: root.oneRow ? 0 : root.bottomHeight + 8 });
    }

    /** Goes to a place that was chosen from the panel. */
    function openPlace(place) {
        root.act("goTo", { place: place });
        root.leavePanel();
    }

    function show(state) {
        if (!state) return;
        root.reported = state;
        // The core has something for the engine, which answers with the next state.
        view.passCommands();
        const opened = !root.reading && state.status === "reading";
        const isMissing = view.problem.length > 0 && state.status !== "unreadable";
        root.reader = isMissing ? Object.assign({}, state, { status: "failed", message: view.problem, mayRetry: true, busy: false }) : state;
        if (state.status === "opening") {
            root.begin(state);
            root.heardText = "";
        }
        if (opened) {
            root.wake();
            if (root.listsFinds) root.openPanel("search");
            root.listsFinds = false;
        }
        root.heardText = state.shownText || "";
        root.heardCount = state.shownCount || 0;
        root.forgetAskedPlace();
        root.answerCounts(state);
    }

    Component.onCompleted: root.readRoute()
    onBottomHeightChanged: root.measure()

    onParamsChanged: {
        root.readRoute();
        if (!root.opens) root.focusInitial();
    }

    data: [
        ClientWatch {
            id: watch
            client: root.client
            name: root.bookId.length > 0 ? "books.reader" : ""
            parameters: Object.assign({
                bookId: root.bookId, address: view.address, q: root.askedWords, simpleFont: view.simpleFont,
                systemTextSize: Math.round(DesktopTheme.textScale * 100)
            }, root.askedPlace ? { place: root.askedPlace } : {})
            // Another book or place gets a reader of its own, and the engine is there already.
            onWatchBegan: {
                root.act("setStill", { still: stage.still });
                root.measure();
                view.announce();
            }
            onStateChanged: root.show(watch.state)
        },
        ClientWatch {
            id: searchWatch
            client: root.client
            name: watch.name.length > 0 ? "books.readerSearch" : ""
        },
        ClientWatch {
            id: contentsWatch
            client: root.client
            name: watch.name.length > 0 ? "books.contents" : ""
        },
        Connections {
            target: root.router
            ignoreUnknownSignals: true
            // The route of the page that comes next does not open the book anew.
            function onRouteChanged() { if (!root.selfNavigating && root.router.path === BookRoutes.reader(root.bookId)) root.readRoute(); }
        }
    ]

    Item {
        id: stage
        objectName: "bookStage"
        anchors.fill: parent
        visible: root.reading
        /** Whether the pages turn without a movement. */
        readonly property bool still: DesktopTheme.reducedMotion
        onStillChanged: root.act("setStill", { still: stage.still })
        onWidthChanged: root.measure()

        BookView {
            id: view
            objectName: "bookView"
            anchors.fill: parent
            client: root.client
            pageColor: DesktopTheme.color.background
            onProblemChanged: root.show(root.reported)
            onKeysTaken: root.focusInitial()
        }

        // The keys stay with the reader, so a screen reader finds the words of the pages here.
        Repeater {
            id: texts
            model: root.reader.pages || []
            delegate: Item {
                required property var modelData
                x: modelData.left
                y: modelData.top
                width: modelData.width
                height: modelData.height
                Accessible.role: Accessible.StaticText
                Accessible.name: modelData.text || ""
            }
        }

        Repeater {
            id: ribbons
            model: (root.reader.pages || []).filter(page => page.bookmarked)
            delegate: BookmarkSign {
                required property var modelData
                readonly property int inset: 12
                x: modelData.left + (modelData.ribbonAtLeft ? inset : modelData.width - inset - width)
                y: Math.max(modelData.top, root.resting ? 0 : root.topBar.height)
            }
        }

        Rectangle {
            id: failure
            objectName: "bookFailure"
            anchors.centerIn: parent
            visible: !!root.reader.failedText
            width: Math.min(parent.width - 48, failureText.implicitWidth + 32)
            height: failureText.height + failureRetry.height + 48
            radius: DesktopTheme.radius.lg
            color: DesktopTheme.color.card
            border.width: 1
            border.color: DesktopTheme.color.border

            DesktopErrorText {
                id: failureText
                x: 16
                y: 16
                width: parent.width - 32
                text: root.reader.failedText || ""
                typeRole: DesktopTheme.text.body
                horizontalAlignment: Text.AlignHCenter
            }

            DesktopButton {
                id: failureRetry
                objectName: "bookFailureRetry"
                anchors.horizontalCenter: parent.horizontalCenter
                anchors.top: failureText.bottom
                anchors.topMargin: 16
                text: "Retry"
                onClicked: {
                    root.act("retrySections");
                    root.focusInitial();
                }
            }
        }
    }

    viewArea: BookViewPanel {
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
        onDownloadRequested: root.downloadRequested()
        onFullScreenRequested: root.fillsWindow = !root.fillsWindow
        onClosed: {
            root.giveKeysBack();
            root.wake();
        }
    }

    placeBar: BookPlaceBar {
        id: placeRow
        anchors.fill: parent
        reader: root.reader
        narrow: !root.oneRow
        hasBack: !!root.reader.returnLabel
        backWidth: root.returnButton.width
        onNameAsked: share => placeRow.draggedText = root.ask("nameShare", { share: share }).text || ""
        onShareChosen: share => {
            root.act("goTo", { share: share });
            root.giveKeysBack();
        }
        onMoveRequested: by => root.act("goTo", { by: by })
    }

    overlays: [
        // While the controls rest, a finger that touches a bar means to bring them back, and none of its buttons.
        ReaderTouch {
            width: parent.width
            height: root.topBar.height
            visible: root.reading && root.resting
            onTouched: phase => { if (phase === "up") root.wake(); }
        },
        ReaderTouch {
            anchors.bottom: parent.bottom
            width: parent.width
            height: root.bottomBar.height
            visible: root.reading && root.resting
            onTouched: phase => { if (phase === "up") root.wake(); }
        },
        // A press on the pages comes from the engine, and the core knows what it meant.
        PointHandler {
            acceptedButtons: Qt.AllButtons
            enabled: root.reading && !!root.reader.note
            onActiveChanged: {
                const at = point.position;
                const onBars = at.y < root.topBar.height || at.y > root.pagesArea.height - root.bottomBar.height;
                if (active && onBars && !note.contains(note.mapFromItem(parent, at.x, at.y))) root.act("closeNote");
            }
        },
        BookNote {
            id: note
            objectName: "bookNote"
            note: root.reader.note || null
            narrow: root.narrow
            onGoRequested: {
                root.act("goToNote");
                root.focusInitial();
            }
            onVanished: root.focusInitial()
        },
        DesktopDialog {
            id: linkDialog
            objectName: "bookLinkDialog"
            readonly property var link: root.reader.link || null
            holdsInput: false
            onLinkChanged: {
                if (linkDialog.link === null) return linkDialog.close();
                linkDialog.title = linkDialog.link.title;
                linkDialog.message = linkDialog.link.address;
                linkDialog.confirmText = linkDialog.link.confirm;
                linkDialog.address = linkDialog.link.address;
                linkDialog.open();
            }
            property string address: ""
            onAccepted: Qt.openUrlExternally(linkDialog.address)
            onClosed: {
                root.act("closeLink");
                root.focusInitial();
            }
        }
    ]

    opening: Column {
        objectName: "bookOpening"
        anchors.centerIn: parent
        width: Math.max(0, Math.min(480, parent.width - 48))
        visible: root.opens
        spacing: 16

        PrintedCover {
            anchors.horizontalCenter: parent.horizontalCenter
            width: Math.min(224, parent.width * 0.6)
            height: Math.min(width * 3 / 2, root.height / 2)
            radius: DesktopTheme.radius.lg
            picture: root.book ? root.book.coverUrl || "" : ""
        }

        DesktopText {
            width: parent.width
            visible: text.length > 0
            text: root.book ? root.book.title : ""
            heading: true
            typeRole: DesktopTheme.text.title
            horizontalAlignment: Text.AlignHCenter
            fit: "wrap"
        }

        Row {
            anchors.horizontalCenter: parent.horizontalCenter
            spacing: 8

            DesktopSpinner {
                anchors.verticalCenter: parent.verticalCenter
                width: 16
                height: 16
                running: root.opens
            }

            DesktopText {
                id: openingText
                objectName: "bookOpeningText"
                text: root.reader.openingText || "Opening the book…"
                color: DesktopTheme.color.mutedForeground

                DesktopAnnouncement {
                    item: openingText
                    text: openingText.text
                    urgent: false
                }
            }
        }
    }

    panelComponent: ReaderPanel {
        tab: root.panelTab
        covers: root.panelCovers
        entries: [{ key: "contents", label: "Contents" }, { key: "bookmarks", label: "Bookmarks" }, { key: "search", label: "Search" }]
        part: root.panelTab === "search" ? searchPart : root.panelTab === "bookmarks" ? marksPart : contentsPart
        onTabChosen: tab => root.changeTab(tab)
        onCloseRequested: root.closePanel()
    }

    Component {
        id: contentsPart
        BookContents {
            readonly property var contents: contentsWatch.state || ({})
            chapters: contents.rows || []
            message: contents.message || ""
            onChapterPressed: chapter => root.openPlace(chapter.place)
        }
    }

    Component {
        id: marksPart
        MarkList {
            client: root.client
            bookId: root.bookId
            onChosen: mark => root.openPlace(mark.place)
        }
    }

    Component {
        id: searchPart
        ReaderSearch {
            readonly property var found: Object.assign({ words: "", loading: false, failed: false, message: "", finds: [] }, searchWatch.state)
            // The core tells its words a moment later than the page knows them.
            search: Object.assign({}, found, { searchable: true, words: root.words })
            finds: found.finds
            placeholder: "Words in the book"
            loadingText: "Searching the book…"
            onSubmitted: words => root.find(words)
            onChosen: find => root.openPlace(find.place)
        }
    }
}
