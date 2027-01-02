import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The books of the member: those that they are reading, then authors, series and all titles. A search, the favorites alone and
 * another page show the titles by themselves. The route has all of that.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "books.books"
    property bool selfNavigating: false
    property string title: "Books"

    property string queryText: ""
    property bool lovedOnly: false
    property string sort: "title_asc"
    /** `{ value, label }` of each order, of which the first needs no place in the route. */
    readonly property var orders: [
        { value: "title_asc", label: "Title" },
        { value: "author_asc", label: "Author" },
        { value: "added_desc", label: "Recently added" }
    ]
    readonly property bool showsShelves: booksRead.page === 1 && root.queryText.length === 0 && !root.lovedOnly

    readonly property alias books: booksRead
    readonly property alias unfinished: unfinishedShelf
    readonly property alias authors: authorsShelf
    readonly property alias series: seriesShelf
    readonly property alias cards: cards
    readonly property alias stateView: stateView
    readonly property alias searchField: searchField
    readonly property alias favoritesButton: favoritesButton
    readonly property alias orderBox: orderBox
    readonly property alias pager: pager

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function readRoute() {
        const query = root.router ? root.router.query : {};
        root.queryText = query.q || "";
        root.lovedOnly = query.loved === "true";
        root.sort = (root.orders.find(order => order.value === query.sort) || root.orders[0]).value;
        searchField.text = root.queryText;
        booksRead.page = Math.max(1, Math.floor(Number(query.page)) || 1);
    }

    /** Shows this page of what the field and the tools ask for. */
    function show(page) {
        root.queryText = searchField.text.trim();
        booksRead.page = page;
        const parts = (root.queryText.length > 0 ? ["q=" + encodeURIComponent(root.queryText)] : [])
            .concat(root.lovedOnly ? ["loved=true"] : [], root.sort !== root.orders[0].value ? ["sort=" + root.sort] : [], page > 1 ? ["page=" + page] : []);
        root.selfNavigating = true;
        try {
            root.router.navigate(BookRoutes.home + (parts.length > 0 ? "?" + parts.join("&") : ""));
        } finally {
            root.selfNavigating = false;
        }
    }

    Component.onCompleted: root.readRoute()

    ClientRead {
        id: unfinishedRead
        client: root.client
        name: root.showsShelves ? "books.continueReading" : ""
        parameters: ({ limit: 50 })
    }

    ClientRead {
        id: authorsRead
        client: root.client
        name: root.showsShelves ? "books.authors" : ""
        parameters: ({ limit: 12 })
    }

    ClientRead {
        id: seriesRead
        client: root.client
        name: root.showsShelves ? "books.series" : ""
        parameters: ({ limit: 12 })
    }

    ClientRead {
        id: booksRead
        client: root.client
        name: "books.books"
        parameters: Object.assign({ q: root.queryText, sort: root.sort }, root.lovedOnly ? { loved: true } : {})
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        // The route of the page that comes next has no words for this one.
        function onRouteChanged() { if (!root.selfNavigating && root.router.path === BookRoutes.home) root.readRoute(); }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !booksRead.loading && !unfinishedRead.loading && !authorsRead.loading && !seriesRead.loading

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
                    objectName: "booksSearch"
                    width: 240
                    placeholderText: "Title, author or series"
                    onAccepted: root.show(1)
                }

                DesktopButton {
                    objectName: "booksSearchButton"
                    text: "Search"
                    onClicked: root.show(1)
                }
            }

            BookShelf {
                id: unfinishedShelf
                width: parent.width
                title: "Continue reading"
                read: unfinishedRead
                cards.keyOf: book => "continue:" + book.publicId
                delegate: BookCard {
                    book: JSON.parse(model.json)
                    continues: true
                    client: root.client
                    router: root.router
                }
            }

            BookShelf {
                id: authorsShelf
                width: parent.width
                title: "Authors"
                linkText: authorsRead.total > authorsRead.rows.length ? "All authors" : ""
                read: authorsRead
                keyField: "name"
                onLinked: root.router.navigate(BookRoutes.authors)
                delegate: BookGroupCard {
                    group: JSON.parse(model.json)
                    isAuthor: true
                    router: root.router
                }
            }

            BookShelf {
                id: seriesShelf
                width: parent.width
                title: "Series"
                linkText: seriesRead.total > seriesRead.rows.length ? "All series" : ""
                read: seriesRead
                keyField: "name"
                onLinked: root.router.navigate(BookRoutes.series)
                delegate: BookGroupCard {
                    group: JSON.parse(model.json)
                    router: root.router
                }
            }

            Column {
                width: parent.width
                spacing: 16

                Item {
                    width: parent.width
                    height: Math.max(heading.height, tools.height)

                    DesktopText {
                        id: heading
                        anchors.left: parent.left
                        anchors.right: tools.left
                        anchors.rightMargin: 16
                        anchors.verticalCenter: parent.verticalCenter
                        text: "All titles"
                        heading: true
                        typeRole: DesktopTheme.text.subtitle
                    }

                    Row {
                        id: tools
                        anchors.right: parent.right
                        spacing: 8

                        DesktopButton {
                            id: favoritesButton
                            objectName: "booksFavorites"
                            text: "Favorites"
                            variant: "ghost"
                            twoState: true
                            checked: root.lovedOnly
                            onClicked: {
                                root.lovedOnly = !root.lovedOnly;
                                root.show(1);
                            }
                        }

                        DesktopComboBox {
                            id: orderBox
                            objectName: "booksOrder"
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
                }

                MediaStateView {
                    id: stateView
                    width: parent.width
                    loading: booksRead.loading
                    errorMessage: booksRead.errorMessage
                    empty: booksRead.empty
                    emptyTitle: booksRead.value ? String(booksRead.value.message || "") : ""
                    loadingText: "Loading books…"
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
                        delegate: BookCard {
                            book: JSON.parse(model.json)
                            client: root.client
                            router: root.router
                        }
                    }
                }

                MediaPager {
                    id: pager
                    anchors.horizontalCenter: parent.horizontalCenter
                    read: booksRead
                    label: "Pages of books"
                    onPageRequested: page => root.show(page)
                }
            }
        }
    }
}
