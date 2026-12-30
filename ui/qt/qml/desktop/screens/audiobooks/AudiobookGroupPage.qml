import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The books of one author, those of each series together, or of one series in its order. The route says which. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    readonly property string routeName: root.isAuthor ? "audiobooks.author" : "audiobooks.seriesBooks"
    property bool selfNavigating: false
    readonly property bool isAuthor: root.route.startsWith(AudiobookRoutes.authors)
    readonly property string title: String(root.params.name || "")
    /** Who wrote the series, as its first book names them. */
    readonly property string byline: !root.isAuthor && booksRead.rows.length > 0 ? booksRead.rows[0].authorsText : ""

    readonly property alias books: booksRead
    readonly property alias cards: cards
    readonly property alias header: header
    readonly property alias stateView: stateView
    readonly property alias pager: pager

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function readRoute() { booksRead.page = Math.max(1, Math.floor(root.router ? Number(root.router.query.page) : 1) || 1); }

    function show(page) {
        booksRead.page = page;
        root.selfNavigating = true;
        try {
            root.router.navigate(root.router.path + (page > 1 ? "?page=" + page : ""));
        } finally {
            root.selfNavigating = false;
        }
    }

    Component.onCompleted: root.readRoute()

    ClientRead {
        id: booksRead
        client: root.client
        name: root.title.length > 0 ? "audiobooks.books" : ""
        parameters: root.isAuthor ? { author: root.title } : { series: root.title }
    }

    AudiobookCorrections {
        id: bookCorrections
        client: root.client
        auth: root.auth
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        function onRouteChanged() { if (!root.selfNavigating) root.readRoute(); }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !booksRead.loading

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: 24

            Column {
                width: parent.width
                spacing: 8

                DesktopBackLink {
                    objectName: "audiobooksBackToGroups"
                    text: root.isAuthor ? "All authors" : "All series"
                    path: root.isAuthor ? AudiobookRoutes.authors : AudiobookRoutes.series
                    router: root.router
                }

                DesktopPageHeader {
                    id: header
                    width: parent.width
                    title: root.title
                    subtitle: [root.byline, booksRead.rows.length > 0 ? booksRead.total + (booksRead.total === 1 ? " book" : " books") : ""]
                        .filter(part => part).join(" · ")
                }
            }

            MediaStateView {
                id: stateView
                width: parent.width
                loading: booksRead.loading
                errorMessage: booksRead.errorMessage
                empty: booksRead.empty
                emptyTitle: "No audiobooks"
                emptyDescription: root.isAuthor ? "No audiobook in your libraries is by this author." : "No audiobook in your libraries belongs to this series."
                loadingText: "Loading audiobooks…"
                onRetryRequested: booksRead.retry()
            }

            Flow {
                width: parent.width
                spacing: 16
                visible: !stateView.active

                ArrowGroup {}

                Repeater {
                    id: cards
                    model: DesktopRowModel { items: booksRead.rows }
                    delegate: AudiobookCard {
                        book: JSON.parse(model.json)
                        shows: root.isAuthor ? "series" : "place"
                        client: root.client
                        controller: root.controller
                        router: root.router
                        corrections: bookCorrections
                    }
                }
            }

            MediaPager {
                id: pager
                anchors.horizontalCenter: parent.horizontalCenter
                read: booksRead
                label: "Pages of audiobooks"
                onPageRequested: page => root.show(page)
            }
        }
    }
}
