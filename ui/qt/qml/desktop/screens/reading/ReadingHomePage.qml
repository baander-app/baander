import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The start page of all that there is to read: the issues and books that the member has begun, the books that came last, and
 * the titles of magazines, newspapers and comics. With words in the route it shows the pages and the passages that have them
 * instead, so that Back returns to them from the reader.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "reading.home"
    property bool selfNavigating: false
    property string title: "Reading"
    property string queryText: ""
    readonly property bool searching: root.queryText.length > 0

    /** The issues and books that the member has begun, the last read first. */
    readonly property var begun: unfinishedRead.rows.map(issue => ({ publicId: issue.publicId, issue: issue }))
        .concat(kinds.books ? unfinishedBooksRead.rows.map(book => ({ publicId: book.publicId, book: book })) : [])
        .map(entry => Object.assign(entry, { readAt: Date.parse((entry.issue || entry.book).reading?.updatedAt || "") || 0 }))
        .sort((one, other) => other.readAt - one.readAt)

    readonly property alias unfinished: unfinishedRead
    readonly property alias unfinishedBooks: unfinishedBooksRead
    readonly property alias titles: titlesRead
    readonly property alias searchField: searchField
    readonly property alias results: results
    readonly property alias passages: passages
    readonly property alias lastBooks: lastBooks
    readonly property alias unfinishedCards: unfinishedCards
    readonly property alias titleCards: titleCards
    readonly property alias unfinishedState: unfinishedState
    readonly property alias titlesState: titlesState
    readonly property alias nothingBegun: nothingBegun

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function readRoute() {
        root.queryText = root.router ? root.router.query.q || "" : "";
        searchField.text = root.queryText;
    }

    function search() {
        root.queryText = searchField.text.trim();
        root.selfNavigating = true;
        try {
            root.router.navigate(root.searching ? ReadingRoutes.pagesWith(root.queryText) : ReadingRoutes.home);
        } finally {
            root.selfNavigating = false;
        }
    }

    Component.onCompleted: root.readRoute()

    ReadingKinds {
        id: kinds
        client: root.client
    }

    ClientRead {
        id: pagesRead
        client: root.client
        name: root.searching && kinds.issues ? "reading.search" : ""
        parameters: ({ q: root.queryText, dates: SystemDates.words })
    }

    ClientRead {
        id: unfinishedRead
        client: root.client
        name: root.searching ? "" : "reading.continueReading"
        parameters: ({ limit: 50, dates: SystemDates.words })
    }

    ClientRead {
        id: passagesRead
        client: root.client
        name: root.searching && kinds.books ? "books.search" : ""
        parameters: ({ q: root.queryText, limit: 20 })
    }

    ClientRead {
        id: unfinishedBooksRead
        client: root.client
        name: root.searching || !kinds.books ? "" : "books.continueReading"
        parameters: ({ limit: 50 })
    }

    ClientRead {
        id: lastBooksRead
        client: root.client
        name: root.searching || !kinds.books ? "" : "books.books"
        parameters: ({ limit: 12, sort: "added_desc" })
    }

    ClientRead {
        id: titlesRead
        client: root.client
        name: root.searching || !kinds.issues ? "" : "reading.publications"
        parameters: ({ limit: 24, lovedFirst: true, dates: SystemDates.words })
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        // The route of the page that comes next has no words for this one.
        function onRouteChanged() { if (!root.selfNavigating && root.router.path === ReadingRoutes.home) root.readRoute(); }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: ![pagesRead, passagesRead, unfinishedRead, unfinishedBooksRead, lastBooksRead, titlesRead].some(read => read.loading)

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: DesktopTheme.layout.sectionGap

            DesktopPageHeader {
                width: parent.width
                title: root.title

                DesktopTextField {
                    id: searchField
                    objectName: "readingPagesSearch"
                    width: 320
                    placeholderText: "Words on the pages"
                    onAccepted: root.search()
                }

                DesktopButton {
                    objectName: "readingPagesSearchButton"
                    text: "Search"
                    onClicked: root.search()
                }
            }

            DesktopText {
                visible: passages.visible && results.visible
                text: "Books"
                heading: true
                typeRole: DesktopTheme.text.subtitle
            }

            PassageSearchResults {
                id: passages
                width: parent.width
                visible: root.searching && kinds.books
                words: root.queryText
                read: passagesRead
                router: root.router
            }

            DesktopText {
                visible: passages.visible && results.visible
                text: "Issues"
                heading: true
                typeRole: DesktopTheme.text.subtitle
            }

            PageSearchResults {
                id: results
                width: parent.width
                visible: root.searching && kinds.issues
                words: root.queryText
                read: pagesRead
                router: root.router
            }

            Column {
                width: parent.width
                visible: !root.searching
                spacing: 16

                DesktopText {
                    text: "Continue reading"
                    heading: true
                    typeRole: DesktopTheme.text.subtitle
                }

                MediaStateView {
                    id: unfinishedState
                    width: parent.width
                    loading: unfinishedRead.loading || unfinishedBooksRead.loading
                    errorMessage: unfinishedRead.errorMessage || unfinishedBooksRead.errorMessage
                    loadingText: "Loading what you are reading…"
                    onRetryRequested: [unfinishedRead, unfinishedBooksRead].filter(read => read.errorMessage.length > 0).forEach(read => read.retry())
                }

                DesktopText {
                    id: nothingBegun
                    visible: !unfinishedState.active && root.begun.length === 0
                    text: "Nothing to continue yet."
                    color: DesktopTheme.color.mutedForeground
                }

                MusicCardRow {
                    id: unfinishedCards
                    objectName: "unfinishedCards"
                    width: parent.width
                    visible: !unfinishedState.active && root.begun.length > 0
                    items: root.begun
                    keyOf: entry => "continue:" + entry.publicId
                    delegate: UnfinishedCard {
                        entry: JSON.parse(model.json)
                        client: root.client
                        router: root.router
                    }
                }
            }

            CoverShelf {
                id: lastBooks
                width: parent.width
                visible: !root.searching && kinds.books
                title: "Recently added books"
                linkText: "All books"
                read: lastBooksRead
                loadingText: "Loading books…"
                emptyTitle: "No books yet"
                emptyDescription: "They appear here after a library scan."
                onLinked: root.router.navigate(BookRoutes.home)
                delegate: BookCard {
                    book: JSON.parse(model.json)
                    client: root.client
                    router: root.router
                }
            }

            Column {
                width: parent.width
                visible: !root.searching && kinds.issues
                spacing: 16

                RowLayout {
                    width: parent.width

                    DesktopText {
                        Layout.fillWidth: true
                        text: "Titles"
                        heading: true
                        typeRole: DesktopTheme.text.subtitle
                    }

                    DesktopButton {
                        objectName: "readingAllTitles"
                        text: "All titles"
                        size: "sm"
                        variant: "link"
                        onClicked: root.router.navigate(ReadingRoutes.titles)
                    }
                }

                MediaStateView {
                    id: titlesState
                    width: parent.width
                    loading: titlesRead.loading
                    errorMessage: titlesRead.errorMessage
                    empty: titlesRead.empty
                    emptyTitle: "No magazines, newspapers or comics yet"
                    emptyDescription: "They appear here after a library scan."
                    loadingText: "Loading titles…"
                    onRetryRequested: titlesRead.retry()
                }

                Flow {
                    width: parent.width
                    spacing: 16
                    visible: !titlesRead.loading && titlesRead.rows.length > 0

                    ArrowGroup {}

                    Repeater {
                        id: titleCards
                        model: DesktopRowModel { items: titlesRead.rows }
                        delegate: PublicationCard {
                            publication: JSON.parse(model.json)
                            router: root.router
                        }
                    }
                }
            }
        }
    }
}
