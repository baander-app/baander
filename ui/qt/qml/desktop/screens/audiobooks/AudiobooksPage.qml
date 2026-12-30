import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Every book of the member's libraries, with a search, an order and pages. The route has all three. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "audiobooks.books"
    property bool selfNavigating: false
    property string title: "All audiobooks"
    property string queryText: ""
    property string sort: root.orders[0].value

    readonly property var orders: [
        { value: "title_asc", label: "Title" },
        { value: "author_asc", label: "Author" },
        { value: "added_desc", label: "Recently added" }
    ]

    readonly property alias books: booksRead
    readonly property alias cards: cards
    readonly property alias stateView: stateView
    readonly property alias searchField: searchField
    readonly property alias orderBox: orderBox
    readonly property alias pager: pager

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function readRoute() {
        const query = root.router ? root.router.query : {};
        root.queryText = query.q || "";
        root.sort = (root.orders.find(order => order.value === query.sort) || root.orders[0]).value;
        searchField.text = root.queryText;
        booksRead.page = fill.open(Math.max(1, Math.floor(Number(query.page)) || 1));
    }

    /** Shows this page of what the field asks for. */
    function show(page) {
        root.queryText = searchField.text.trim();
        booksRead.page = page;
        const parts = [];
        if (root.queryText.length > 0) parts.push("q=" + encodeURIComponent(root.queryText));
        if (root.sort !== root.orders[0].value) parts.push("sort=" + root.sort);
        if (page > 1) parts.push("page=" + page);
        root.selfNavigating = true;
        try {
            root.router.navigate(AudiobookRoutes.books + (parts.length > 0 ? "?" + parts.join("&") : ""));
        } finally {
            root.selfNavigating = false;
        }
    }

    Component.onCompleted: root.readRoute()

    ClientRead {
        id: booksRead
        client: root.client
        name: "audiobooks.books"
        parameters: ({ limit: fill.limit, q: root.queryText, sort: root.sort })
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

    DesktopPageFill {
        id: fill
        read: booksRead
        area: scroller
        router: root.router
    }

    DesktopPageScrollArea {
        id: scroller
        anchors.fill: parent
        router: root.router
        ready: !booksRead.loading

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
                    objectName: "audiobooksSearch"
                    width: 240
                    placeholderText: "Search audiobooks…"
                    onAccepted: root.show(1)
                }

                DesktopButton {
                    objectName: "audiobooksSearchButton"
                    text: "Search"
                    onClicked: root.show(1)
                }

                DesktopComboBox {
                    id: orderBox
                    objectName: "audiobooksOrder"
                    accessibleName: "Sort by"
                    width: 160
                    options: root.orders
                    value: root.sort
                    onOptionSelected: value => {
                        root.sort = value;
                        root.show(1);
                    }
                }
            }

            MediaStateView {
                id: stateView
                width: parent.width
                loading: booksRead.loading
                errorMessage: booksRead.errorMessage
                empty: booksRead.empty
                emptyTitle: root.queryText.length > 0 ? "No audiobook found" : "No audiobooks yet"
                emptyDescription: root.queryText.length > 0
                    ? "No audiobook has these words in its title, its series or the names of its authors and narrators."
                    : "They appear here after a library scan."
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
