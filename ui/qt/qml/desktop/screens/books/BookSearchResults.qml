import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The books, authors and series that the general search finds by name. */
Column {
    id: root
    /** The `ClientRead` of `search.books`. */
    required property var read
    property string words: ""
    property var client: null
    property var router: null

    readonly property var found: !root.read.loading && root.read.errorMessage.length === 0 && root.read.value
        ? root.read.value : ({ books: [], authors: [], series: [], message: "" })

    readonly property alias stateView: stateView
    readonly property alias message: message
    readonly property alias bookCards: bookCards
    readonly property alias authors: authors
    readonly property alias series: series
    readonly property alias insideLink: insideLink

    spacing: 14

    component Groups: Column {
        id: groups
        property alias title: heading.title
        property var items: []
        property bool isAuthors: false
        readonly property alias cards: cards
        width: root.width
        visible: groups.items.length > 0
        spacing: 10

        SectionHeading { id: heading }

        Flow {
            width: parent.width
            spacing: 16

            ArrowGroup {}

            Repeater {
                id: cards
                model: DesktopRowModel {
                    items: groups.items
                    keyField: "name"
                }
                delegate: BookGroupCard {
                    group: JSON.parse(model.json)
                    isAuthor: groups.isAuthors
                    router: root.router
                }
            }
        }
    }

    MediaStateView {
        id: stateView
        width: parent.width
        loading: root.read.loading
        errorMessage: root.read.errorMessage
        loadingText: "Searching books…"
        onRetryRequested: root.read.retry()
    }

    DesktopText {
        id: message
        objectName: "searchBooksMessage"
        width: parent.width
        visible: text.length > 0
        text: String(root.found.message || "")
        color: DesktopTheme.color.mutedForeground
        fit: "wrap"
    }

    Column {
        width: parent.width
        spacing: 10
        visible: root.found.books.length > 0

        SectionHeading {
            title: "Books"
            linkName: "searchAllBooksLink"
            linkText: "All matching books"
            onLinked: root.router.navigate(BookRoutes.booksNamed(root.words))
        }

        Flow {
            width: parent.width
            spacing: 16

            ArrowGroup {}

            Repeater {
                id: bookCards
                model: DesktopRowModel { items: root.found.books }
                delegate: BookCard {
                    book: JSON.parse(model.json)
                    client: root.client
                    router: root.router
                }
            }
        }
    }

    Groups {
        id: authors
        title: "Authors of books"
        isAuthors: true
        items: root.found.authors
    }

    Groups {
        id: series
        title: "Series of books"
        items: root.found.series
    }

    DesktopTextLink {
        id: insideLink
        objectName: "searchPassagesLink"
        visible: !stateView.active
        text: "Search inside the books"
        onClicked: root.router.navigate(ReadingRoutes.pagesWith(root.words))
    }
}
