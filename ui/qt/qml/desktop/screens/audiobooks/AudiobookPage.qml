import QtQuick
import QtQuick.Controls.Basic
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
    /** The chapters have been shown, so that another answer leaves the list where it is. */
    property bool opened: false
    /** The chapter to mark, or -1 for a book that was not begun. */
    readonly property int current: actions.isOpen ? actions.playing.chapterIndex
        : root.book && typeof root.book.chapterIndex === "number" ? root.book.chapterIndex : -1

    readonly property alias bookRead: bookRead
    readonly property alias header: header
    readonly property alias playButton: playButton
    readonly property alias detailsButton: detailsButton
    readonly property alias chapterList: list
    readonly property alias stateView: stateView
    readonly property alias actions: actions

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function goBack() {
        if (root.router.canGoBack) root.router.back();
        else root.router.navigate(AudiobookRoutes.books);
    }

    // Tab enters the list at its current row, which stays the member's own while they are in it.
    onCurrentChanged: if (!list.activeFocus && root.current >= 0) list.currentIndex = root.current

    function showCurrent() {
        list.currentIndex = root.current;
        list.positionViewAtIndex(Math.max(0, root.current - 2), ListView.Beginning);
    }

    ClientRead {
        id: bookRead
        client: root.client
        name: root.bookId.length > 0 ? "audiobooks.book" : ""
        parameters: ({ audiobookId: root.bookId })
        onChanged: {
            if (root.opened || root.chapters.length === 0) return;
            root.opened = true;
            // The page that Back leads to stands where it was left.
            if (root.current >= 0 && scroller.pending === null) Qt.callLater(root.showCurrent);
        }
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
            iconName: actions.isPlaying ? "pause" : "play"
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

    DesktopPageScrollArea {
        id: scroller
        x: DesktopTheme.layout.pageMargin
        y: header.y + header.height + 12
        width: parent.width - 2 * x
        height: Math.max(120, parent.height - y)
        visible: header.visible && root.chapters.length > 0
        router: root.router
        ready: !bookRead.loading

        contentItem: ListView {
            id: list
            Accessible.role: Accessible.List
            Accessible.name: "Chapters"
            boundsBehavior: Flickable.StopAtBounds
            highlightFollowsCurrentItem: false
            keyNavigationEnabled: false
            model: DesktopRowModel {
                items: root.chapters
                keyField: "number"
            }

            ArrowGroup { first: list.currentItem }

            /** For `DesktopPageScrollArea`: a view always has its current delegate. */
            function cardOf(key) {
                const index = root.chapters.findIndex(chapter => "chapter:" + chapter.number === key);
                if (index < 0 || index >= list.count) return null;
                list.currentIndex = index;
                return list.currentItem;
            }

            delegate: AudiobookChapterRow {
                required property int index
                required property var model
                readonly property string positionKey: "chapter:" + chapter.number
                width: ListView.view.width
                chapter: JSON.parse(model.json)
                current: index === root.current
                onPressed: actions.playFrom(chapter.start)
            }
        }
    }
}
