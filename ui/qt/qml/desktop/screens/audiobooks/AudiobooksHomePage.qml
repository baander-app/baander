import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The start page of audiobooks: those that the member has begun, the ones added last, and some series and authors. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "audiobooks.home"
    property string title: "Audiobooks"

    readonly property alias started: startedRead
    readonly property alias startedCards: startedCards
    readonly property alias startedState: startedState
    readonly property alias nothingStarted: nothingStarted
    readonly property alias added: added
    readonly property alias series: seriesShelf
    readonly property alias authors: authorsShelf

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    ClientRead {
        id: startedRead
        client: root.client
        name: "audiobooks.continueListening"
    }

    ClientRead {
        id: addedRead
        client: root.client
        name: "audiobooks.books"
        parameters: ({ limit: 12, sort: "added_desc" })
    }

    ClientRead {
        id: seriesRead
        client: root.client
        name: "audiobooks.series"
        parameters: ({ limit: 12 })
    }

    ClientRead {
        id: authorsRead
        client: root.client
        name: "audiobooks.authors"
        parameters: ({ limit: 12 })
    }

    AudiobookCorrections {
        id: bookCorrections
        client: root.client
        auth: root.auth
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !startedRead.loading && !addedRead.loading && !seriesRead.loading && !authorsRead.loading

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: DesktopTheme.layout.sectionGap

            DesktopPageHeader {
                width: parent.width
                title: root.title
            }

            Column {
                width: parent.width
                spacing: 16

                SectionHeading { title: "Continue Listening" }

                MediaStateView {
                    id: startedState
                    width: parent.width
                    loading: startedRead.loading
                    errorMessage: startedRead.errorMessage
                    loadingText: "Loading the audiobooks you started…"
                    onRetryRequested: startedRead.retry()
                }

                DesktopText {
                    id: nothingStarted
                    visible: startedRead.empty
                    text: "Nothing to continue yet."
                    color: DesktopTheme.color.mutedForeground
                }

                MusicCardRow {
                    id: startedCards
                    width: parent.width
                    visible: !startedRead.loading && startedRead.rows.length > 0
                    items: startedRead.rows
                    delegate: AudiobookCard {
                        book: JSON.parse(model.json)
                        continues: true
                        client: root.client
                        controller: root.controller
                        router: root.router
                        corrections: bookCorrections
                    }
                }
            }

            AudiobookShelf {
                id: added
                width: parent.width
                title: "Recently added"
                linkText: "All audiobooks"
                read: addedRead
                loadingText: "Loading audiobooks…"
                emptyTitle: "No audiobooks yet"
                emptyDescription: "They appear here after a library scan."
                onLinked: root.router.navigate(AudiobookRoutes.books + "?sort=added_desc")
                delegate: AudiobookCard {
                    book: JSON.parse(model.json)
                    client: root.client
                    controller: root.controller
                    router: root.router
                    corrections: bookCorrections
                }
            }

            // Not every library has series, so a shelf of groups shows only what there is.
            AudiobookShelf {
                id: seriesShelf
                width: parent.width
                visible: seriesRead.errorMessage.length > 0 || seriesRead.rows.length > 0
                title: "Series"
                linkText: "All series"
                read: seriesRead
                keyField: "name"
                onLinked: root.router.navigate(AudiobookRoutes.series)
                delegate: AudiobookGroupCard {
                    group: JSON.parse(model.json)
                    router: root.router
                }
            }

            AudiobookShelf {
                id: authorsShelf
                width: parent.width
                visible: authorsRead.errorMessage.length > 0 || authorsRead.rows.length > 0
                title: "Authors"
                linkText: "All authors"
                read: authorsRead
                keyField: "name"
                onLinked: root.router.navigate(AudiobookRoutes.authors)
                delegate: AudiobookGroupCard {
                    group: JSON.parse(model.json)
                    isAuthor: true
                    router: root.router
                }
            }
        }
    }
}
