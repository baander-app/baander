import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The start page of magazines, newspapers and comics: the issues that the member has begun, and the titles. With words in the
 * route it shows the pages that have them instead, so that Back returns to them from the reader.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "reading.home"
    property bool selfNavigating: false
    property string title: "Reading"
    property string queryText: ""
    readonly property bool searching: root.queryText.length > 0

    readonly property alias unfinished: unfinishedRead
    readonly property alias titles: titlesRead
    readonly property alias searchField: searchField
    readonly property alias results: results
    readonly property alias unfinishedCards: unfinishedCards
    readonly property alias titleCards: titleCards
    readonly property alias unfinishedState: unfinishedState
    readonly property alias titlesState: titlesState
    readonly property alias nothingBegun: nothingBegun

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function readRoute() {
        root.queryText = root.router ? root.router.query.q || "" : "";
        searchField.text = root.queryText;
    }

    function search() {
        root.queryText = searchField.text.trim();
        root.selfNavigating = true;
        try {
            root.router.navigate(root.searching ? ReadingRoutes.pagesWith(root.queryText) : ReadingRoutes.home);
        } finally {
            root.selfNavigating = false;
        }
    }

    Component.onCompleted: root.readRoute()

    ClientRead {
        id: pagesRead
        client: root.client
        name: root.searching ? "reading.search" : ""
        parameters: ({ q: root.queryText, dates: SystemDates.words })
    }

    ClientRead {
        id: unfinishedRead
        client: root.client
        name: root.searching ? "" : "reading.continueReading"
        parameters: ({ limit: 50, dates: SystemDates.words })
    }

    ClientRead {
        id: titlesRead
        client: root.client
        name: root.searching ? "" : "reading.publications"
        parameters: ({ limit: 24, lovedFirst: true, dates: SystemDates.words })
    }

    Connections {
        target: root.router
        ignoreUnknownSignals: true
        // The route of the page that comes next has no words for this one.
        function onRouteChanged() { if (!root.selfNavigating && root.router.path === ReadingRoutes.home) root.readRoute(); }
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !pagesRead.loading && !unfinishedRead.loading && !titlesRead.loading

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
                    objectName: "readingPagesSearch"
                    width: 320
                    placeholderText: "Words on the pages"
                    onAccepted: root.search()
                }

                DesktopButton {
                    objectName: "readingPagesSearchButton"
                    text: "Search"
                    iconName: "search"
                    onClicked: root.search()
                }
            }

            PageSearchResults {
                id: results
                width: parent.width
                visible: root.searching
                words: root.queryText
                read: pagesRead
                router: root.router
            }

            Column {
                width: parent.width
                visible: !root.searching
                spacing: 16

                DesktopText {
                    text: "Continue Reading"
                    heading: true
                    typeRole: DesktopTheme.text.subtitle
                }

                MediaStateView {
                    id: unfinishedState
                    width: parent.width
                    loading: unfinishedRead.loading
                    errorMessage: unfinishedRead.errorMessage
                    loadingText: "Loading the issues you are reading…"
                    onRetryRequested: unfinishedRead.retry()
                }

                DesktopText {
                    id: nothingBegun
                    visible: unfinishedRead.empty
                    text: "Nothing to continue yet."
                    color: DesktopTheme.color.mutedForeground
                }

                MusicCardRow {
                    id: unfinishedCards
                    width: parent.width
                    visible: !unfinishedRead.loading && unfinishedRead.rows.length > 0
                    items: unfinishedRead.rows
                    delegate: IssueCard {
                        issue: JSON.parse(model.json)
                        continues: true
                        client: root.client
                        router: root.router
                    }
                }
            }

            Column {
                width: parent.width
                visible: !root.searching
                spacing: 16

                RowLayout {
                    width: parent.width

                    DesktopText {
                        Layout.fillWidth: true
                        text: "Titles"
                        heading: true
                        typeRole: DesktopTheme.text.subtitle
                    }

                    DesktopButton {
                        objectName: "readingAllTitles"
                        text: "All titles"
                        size: "sm"
                        variant: "link"
                        onClicked: root.router.navigate(ReadingRoutes.titles)
                    }
                }

                MediaStateView {
                    id: titlesState
                    width: parent.width
                    loading: titlesRead.loading
                    errorMessage: titlesRead.errorMessage
                    empty: titlesRead.empty
                    emptyTitle: "No magazines, newspapers or comics yet"
                    emptyDescription: "They appear here after a library scan."
                    loadingText: "Loading titles…"
                    onRetryRequested: titlesRead.retry()
                }

                Flow {
                    width: parent.width
                    spacing: 16
                    visible: !titlesRead.loading && titlesRead.rows.length > 0

                    ArrowGroup {}

                    Repeater {
                        id: titleCards
                        model: DesktopRowModel { items: titlesRead.rows }
                        delegate: PublicationCard {
                            publication: JSON.parse(model.json)
                            router: root.router
                        }
                    }
                }
            }
        }
    }
}
