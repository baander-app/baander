import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The books, authors and series that the general search finds. */
Column {
    id: root
    /** The `ClientRead` of `search.audiobooks`. */
    required property var read
    property string words: ""
    property var client: null
    property var controller: null
    property var auth: null
    property var router: null

    readonly property var found: !root.read.loading && root.read.errorMessage.length === 0 && root.read.value
        ? root.read.value : ({ books: [], authors: [], series: [] })
    readonly property alias stateView: stateView
    readonly property alias bookCards: bookCards
    readonly property alias authors: authors
    readonly property alias series: series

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
                delegate: AudiobookGroupCard {
                    group: JSON.parse(model.json)
                    isAuthor: groups.isAuthors
                    router: root.router
                }
            }
        }
    }

    AudiobookCorrections {
        id: bookCorrections
        client: root.client
        auth: root.auth
    }

    MediaStateView {
        id: stateView
        width: parent.width
        loading: root.read.loading
        errorMessage: root.read.errorMessage
        empty: root.read.value !== null && root.read.total === 0
        emptyTitle: "Audiobooks"
        emptyDescription: "No audiobooks for “" + root.words + "”."
        loadingText: "Searching audiobooks…"
        onRetryRequested: root.read.retry()
    }

    Column {
        width: parent.width
        spacing: 10
        visible: root.found.books.length > 0

        SectionHeading {
            title: "Audiobooks"
            linkName: "searchAllAudiobooksLink"
            linkText: "All matching audiobooks"
            onLinked: root.router.navigate(AudiobookRoutes.booksNamed(root.words))
        }

        Flow {
            width: parent.width
            spacing: 16

            ArrowGroup {}

            Repeater {
                id: bookCards
                model: DesktopRowModel { items: root.found.books }
                delegate: AudiobookCard {
                    book: JSON.parse(model.json)
                    client: root.client
                    controller: root.controller
                    router: root.router
                    corrections: bookCorrections
                }
            }
        }
    }

    Groups {
        id: authors
        title: "Authors"
        isAuthors: true
        items: root.found.authors
    }

    Groups {
        id: series
        title: "Audiobook series"
        items: root.found.series
    }
}
