import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The member's bookmarks and highlights, the newest change first, with a filter and pages. Those in books have a tab of their
 * own when there are issues to read as well. The route has the tab, the words and the page.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "reading.bookmarks"
    property bool selfNavigating: false
    property string title: "Bookmarks"
    property string queryText: ""
    /** The tab that the route asks for. */
    property string askedTab: "issues"
    readonly property string tab: !kinds.books ? "issues" : !kinds.issues ? "books" : root.askedTab

    readonly property alias marks: marksRead
    readonly property alias rows: rows
    readonly property alias menu: markMenu.menu
    readonly property alias stateView: stateView
    readonly property alias message: message
    readonly property alias filterField: filterField
    readonly property alias pager: pager
    readonly property alias tabs: tabs

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function readRoute() {
        const query = root.router ? root.router.query : {};
        root.queryText = query.q || "";
        root.askedTab = query.in === "books" ? "books" : "issues";
        filterField.text = root.queryText;
        marksRead.page = Math.max(1, Math.floor(Number(query.page)) || 1);
    }

    /** Shows this page of what the field asks for. */
    function show(page) {
        root.queryText = filterField.text.trim();
        marksRead.page = page;
        root.selfNavigating = true;
        try {
            root.router.navigate(ReadingRoutes.bookmarksWith(root.queryText, page, kinds.issues && root.tab === "books"));
        } finally {
            root.selfNavigating = false;
        }
    }

    function showTab(tab) {
        root.askedTab = tab;
        root.show(1);
    }

    function openMark(mark) {
        root.router.navigate(mark.bookId ? BookRoutes.readerAt(mark.bookId, mark.place) : ReadingRoutes.issuePage(mark.issueId, mark.openPage));
    }

    Component.onCompleted: root.readRoute()

    ReadingKinds {
        id: kinds
        client: root.client
    }

    ClientRead {
        id: marksRead
        client: root.client
        name: root.tab === "books" ? "books.allMarks" : "reading.allMarks"
        parameters: ({ q: root.queryText, dates: SystemDates.words, keys: true })
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        // The route of the page that comes next has no words for this one.
        function onRouteChanged() { if (!root.selfNavigating && root.router.path === ReadingRoutes.bookmarks) root.readRoute(); }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !marksRead.loading

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: 24

            DesktopPageHeader {
                width: parent.width
                title: root.title

                DesktopTextField {
                    id: filterField
                    objectName: "readingMarksFilter"
                    width: 240
                    placeholderText: "Words in passages and notes"
                    onAccepted: root.show(1)
                }

                DesktopButton {
                    objectName: "readingMarksFilterButton"
                    text: "Filter"
                    onClicked: root.show(1)
                }
            }

            DesktopTabs {
                id: tabs
                objectName: "readingMarksTabs"
                visible: kinds.issues && kinds.books
                Accessible.name: "Where the bookmarks are"
                model: [{ key: "issues", label: "Issues" }, { key: "books", label: "Books" }]
                onTabSelected: key => root.showTab(key)

                Binding {
                    target: tabs
                    property: "currentKey"
                    value: root.tab
                }
            }

            MediaStateView {
                id: stateView
                width: parent.width
                loading: marksRead.loading
                errorMessage: marksRead.errorMessage
                loadingText: "Loading your bookmarks…"
                onRetryRequested: marksRead.retry()
            }

            DesktopText {
                id: message
                objectName: "readingMarksMessage"
                width: parent.width
                visible: text.length > 0 && !stateView.active
                text: marksRead.value ? marksRead.value.message || "" : ""
                color: DesktopTheme.color.mutedForeground
                fit: "wrap"

                DesktopAnnouncement {
                    item: message
                    text: message.text
                    urgent: false
                }
            }

            Column {
                x: -8
                width: Math.min(parent.width + 16, DesktopTheme.scaled(960))
                visible: !stateView.active
                spacing: 2

                ArrowGroup {}

                Repeater {
                    id: rows
                    model: DesktopRowModel {
                        items: marksRead.rows
                        keyField: "key"
                    }
                    delegate: MarkRow {
                        width: parent.width
                        mark: JSON.parse(model.json)
                        namesSource: true
                        positionKey: "mark:" + model.key
                        onOpened: root.openMark(mark)
                        onMenuRequested: (source, x, y) => markMenu.show(mark, source, x, y)
                    }
                }
            }

            MediaPager {
                id: pager
                anchors.horizontalCenter: parent.horizontalCenter
                read: marksRead
                label: "Pages of bookmarks"
                onPageRequested: page => root.show(page)
            }
        }
    }

    MarkMenu {
        id: markMenu
        onOpened: mark => root.openMark(mark)
    }
}
