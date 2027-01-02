import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A book with its chapters, of which a press opens one. What else is known of it stands in the context panel. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "books.book"
    readonly property string bookId: String(root.params.publicId || "")
    readonly property var book: bookRead.value
    readonly property string title: root.book ? root.book.title : "Book"

    readonly property alias bookRead: bookRead
    readonly property alias header: header
    readonly property alias readButton: readButton
    readonly property alias favoriteButton: favoriteButton
    readonly property alias detailsButton: detailsButton
    readonly property alias contents: contents
    readonly property alias stateView: stateView
    readonly property alias actions: actions

    focus: false
    anchors.fill: parent

    /** Whether the button "Read" has opened the book, which lies outside of what gives the focus back by itself. */
    property bool returnsToRead: false

    function focusInitial() {
        root.forceActiveFocus();
        root.returnToRead();
    }

    function returnToRead() {
        if (!root.returnsToRead || !readButton.visible || !root.activeFocus) return;
        root.returnsToRead = false;
        readButton.forceActiveFocus(Qt.BacktabFocusReason);
    }

    Component.onCompleted: root.returnsToRead = root.router !== null && root.router.recall("read") === true

    function goBack() {
        if (root.router.canGoBack) root.router.back();
        else root.router.navigate(BookRoutes.home);
    }

    ClientRead {
        id: bookRead
        client: root.client
        name: root.bookId.length > 0 ? "books.book" : ""
        parameters: ({ bookId: root.bookId })
    }

    BookActions {
        id: actions
        client: root.client
        router: root.router
        book: root.book
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    MediaStateView {
        id: stateView
        x: DesktopTheme.layout.pageMargin
        y: DesktopTheme.layout.pageMargin
        width: parent.width - 2 * x
        loading: bookRead.loading
        errorTitle: bookRead.notFound ? "No longer there" : "Something went wrong"
        errorMessage: bookRead.errorMessage
        retryText: bookRead.notFound ? "" : "Try again"
        loadingText: "Loading book…"
        onRetryRequested: bookRead.retry()
    }

    DesktopTextLink {
        objectName: "bookGoneLink"
        anchors.top: stateView.bottom
        anchors.horizontalCenter: parent.horizontalCenter
        visible: bookRead.notFound
        text: "All books"
        onClicked: root.router.navigate(BookRoutes.home)
    }

    DesktopPageHeader {
        id: header
        readonly property var book: root.book || ({})
        readonly property var authors: header.book.authors || []
        x: DesktopTheme.layout.pageMargin
        y: DesktopTheme.layout.pageMargin
        width: parent.width - 2 * x
        visible: !stateView.active && root.book !== null
        backVisible: true
        artworkIcon: "ebooks"
        artworkSource: String(header.book.coverUrl || "")
        artworkWhole: true
        title: String(header.book.title || "")
        linkText: header.authors.length === 1 ? header.authors[0] : ""
        subtitle: [header.authors.length > 1 ? header.book.authorsText : "", header.book.stateText].filter(part => part).join(" · ")
        onLinkRequested: root.router.navigate(BookRoutes.author(header.authors[0]))
        onBackRequested: root.goBack()
        onMenuRequested: (x, y) => actions.openMenu(header, x, y)

        DesktopButton {
            id: favoriteButton
            objectName: "bookFavorite"
            text: "Favorite"
            size: "sm"
            variant: "ghost"
            twoState: true
            checked: header.book.favorite === true
            enabled: !actions.busy
            onClicked: actions.switchFavorite()
        }

        DesktopButton {
            id: detailsButton
            objectName: "bookDetails"
            text: "Details"
            size: "sm"
            variant: "ghost"
            onClicked: DesktopSelection.select("book", root.bookId)
        }

        DesktopButton {
            id: readButton
            objectName: "bookRead"
            visible: actions.readable
            text: String(header.book.openText || "")
            size: "sm"
            variant: "primary"
            onClicked: {
                root.router.remember("read", true);
                actions.read();
            }
            onVisibleChanged: root.returnToRead()
        }
    }

    BookContents {
        id: contents
        x: DesktopTheme.layout.pageMargin - 16
        y: header.y + header.height + 12
        width: Math.min(parent.width - 2 * DesktopTheme.layout.pageMargin + 32, DesktopTheme.scaled(960))
        height: Math.max(120, parent.height - y)
        visible: header.visible
        router: root.router
        ready: !bookRead.loading
        chapters: root.book && actions.readable ? root.book.chapters : []
        sharesText: root.book ? root.book.sharesText || "" : ""
        message: actions.readable ? "This book has no list of its chapters." : "This book cannot be opened."
        onChapterPressed: chapter => {
            root.router.remember("read", false);
            root.router.navigate(BookRoutes.readerAt(root.bookId, chapter.place));
        }
    }
}
