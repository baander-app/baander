import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Every title of the member's libraries by name, with a search and pages. The route has the words and the page. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "reading.publications"
    property bool selfNavigating: false
    property string title: "All titles"
    property string queryText: ""

    readonly property alias titles: titlesRead
    readonly property alias cards: cards
    readonly property alias stateView: stateView
    readonly property alias searchField: searchField
    readonly property alias pager: pager

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function readRoute() {
        const query = root.router ? root.router.query : {};
        root.queryText = query.q || "";
        searchField.text = root.queryText;
        titlesRead.page = fill.open(Math.max(1, Math.floor(Number(query.page)) || 1));
    }

    /** Shows this page of what the field asks for. */
    function show(page) {
        root.queryText = searchField.text.trim();
        titlesRead.page = page;
        const parts = (root.queryText.length > 0 ? ["q=" + encodeURIComponent(root.queryText)] : []).concat(page > 1 ? ["page=" + page] : []);
        root.selfNavigating = true;
        try {
            root.router.navigate("/reading/publications" + (parts.length > 0 ? "?" + parts.join("&") : ""));
        } finally {
            root.selfNavigating = false;
        }
    }

    Component.onCompleted: root.readRoute()

    ClientRead {
        id: titlesRead
        client: root.client
        name: "reading.publications"
        parameters: ({ limit: fill.limit, q: root.queryText, dates: SystemDates.words })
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

    DesktopPageFill {
        id: fill
        read: titlesRead
        area: scroller
        router: root.router
        cellHeight: 340
    }

    DesktopPageScrollArea {
        id: scroller
        anchors.fill: parent
        router: root.router
        ready: !titlesRead.loading

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: 24

            DesktopPageHeader {
                width: parent.width
                title: root.title

                DesktopTextField {
                    id: searchField
                    objectName: "readingSearch"
                    width: 240
                    placeholderText: "Search titles…"
                    onAccepted: root.show(1)
                }

                DesktopButton {
                    objectName: "readingSearchButton"
                    text: "Search"
                    onClicked: root.show(1)
                }
            }

            MediaStateView {
                id: stateView
                width: parent.width
                loading: titlesRead.loading
                errorMessage: titlesRead.errorMessage
                empty: titlesRead.empty
                emptyTitle: root.queryText.length > 0 ? "No title has this name" : "No magazines, newspapers or comics yet"
                emptyDescription: root.queryText.length > 0 ? "" : "They appear here after a library scan."
                loadingText: "Loading titles…"
                onRetryRequested: titlesRead.retry()
            }

            Flow {
                width: parent.width
                spacing: 16
                visible: !titlesRead.loading && titlesRead.rows.length > 0

                ArrowGroup {}

                Repeater {
                    id: cards
                    model: DesktopRowModel { items: titlesRead.rows }
                    delegate: PublicationCard {
                        publication: JSON.parse(model.json)
                        router: root.router
                    }
                }
            }

            MediaPager {
                id: pager
                anchors.horizontalCenter: parent.horizontalCenter
                read: titlesRead
                label: "Pages of titles"
                onPageRequested: page => root.show(page)
            }
        }
    }
}
