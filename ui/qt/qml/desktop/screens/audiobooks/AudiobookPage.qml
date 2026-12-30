import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * A book with its chapters, of which a press plays one. It opens at the chapter where the member stopped, and marks the one
 * that plays while the player has the book open.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "audiobooks.book"

    readonly property string bookId: String(root.params.publicId || "")
    readonly property var book: bookRead.value
    readonly property string title: root.book ? root.book.title : "Audiobook"
    readonly property var chapters: root.book ? root.book.chapters : []

    readonly property alias bookRead: bookRead
    readonly property alias header: header
    readonly property alias playButton: playButton
    readonly property alias detailsButton: detailsButton
    readonly property alias chapterList: chapterList
    readonly property alias stateView: stateView
    readonly property alias actions: actions

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function goBack() {
        if (root.router.canGoBack) root.router.back();
        else root.router.navigate(AudiobookRoutes.books);
    }

    ClientRead {
        id: bookRead
        client: root.client
        name: root.bookId.length > 0 ? "audiobooks.book" : ""
        parameters: ({ audiobookId: root.bookId })
        onChanged: chapterList.open()
    }

    AudiobookCorrections {
        id: bookCorrections
        client: root.client
        auth: root.auth
    }

    AudiobookActions {
        id: actions
        client: root.client
        controller: root.controller
        router: root.router
        book: root.book
        corrections: bookCorrections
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
        loadingText: "Loading audiobook…"
        onRetryRequested: bookRead.retry()
    }

    DesktopTextLink {
        objectName: "audiobookGoneLink"
        anchors.top: stateView.bottom
        anchors.horizontalCenter: parent.horizontalCenter
        visible: bookRead.notFound
        text: "All audiobooks"
        onClicked: root.router.navigate(AudiobookRoutes.books)
    }

    DesktopPageHeader {
        id: header
        x: DesktopTheme.layout.pageMargin
        y: DesktopTheme.layout.pageMargin
        width: parent.width - 2 * x
        visible: !stateView.active && root.book !== null
        readonly property var book: root.book || ({})
        readonly property var authors: header.book.authors || []
        backVisible: true
        artworkIcon: "audiobook"
        artworkSource: String(header.book.coverUrl || "")
        artworkWhole: true
        title: String(header.book.title || "")
        linkText: header.authors.length === 1 ? header.authors[0] : ""
        subtitle: [header.authors.length > 1 ? header.book.authorsText : "", header.book.progressText].filter(part => part).join(" · ")
        onLinkRequested: root.router.navigate(AudiobookRoutes.author(header.authors[0]))
        onBackRequested: root.goBack()
        onMenuRequested: (x, y) => actions.openMenu(header, x, y)

        DesktopButton {
            id: detailsButton
            objectName: "audiobookDetails"
            text: "Details"
            size: "sm"
            variant: "ghost"
            onClicked: DesktopSelection.select("audiobook", root.bookId)
        }

        DesktopButton {
            id: playButton
            objectName: "audiobookPlay"
            text: actions.playText
            iconName: actions.playIcon
            size: "sm"
            variant: "primary"
            onClicked: actions.play()
        }
    }

    DesktopText {
        objectName: "audiobookNoChapters"
        x: DesktopTheme.layout.pageMargin
        anchors.top: header.bottom
        anchors.topMargin: 16
        visible: header.visible && root.chapters.length === 0
        text: "This audiobook has no chapters."
        color: DesktopTheme.color.mutedForeground
    }

    ChapterList {
        id: chapterList
        x: DesktopTheme.layout.pageMargin
        y: header.y + header.height + 12
        width: parent.width - 2 * x
        height: Math.max(120, parent.height - y)
        visible: header.visible && root.chapters.length > 0
        router: root.router
        ready: !bookRead.loading
        chapters: root.chapters
        current: actions.chapter
        onChapterPressed: chapter => actions.playFrom(chapter.start)
    }
}
