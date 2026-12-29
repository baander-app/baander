import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The start page of magazines and newspapers: the issues that the member has begun, and the titles. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "reading.home"
    property string title: "Reading"

    readonly property alias unfinished: unfinishedRead
    readonly property alias titles: titlesRead
    readonly property alias unfinishedCards: unfinishedCards
    readonly property alias titleCards: titleCards
    readonly property alias unfinishedState: unfinishedState
    readonly property alias titlesState: titlesState
    readonly property alias nothingBegun: nothingBegun

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    ClientRead {
        id: unfinishedRead
        client: root.client
        name: "reading.continueReading"
        parameters: ({ limit: 50, dates: ReadingDates.words })
    }

    ClientRead {
        id: titlesRead
        client: root.client
        name: "reading.publications"
        parameters: ({ limit: 24, dates: ReadingDates.words })
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !unfinishedRead.loading && !titlesRead.loading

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
                        onClicked: root.router.navigate("/reading/publications")
                    }
                }

                MediaStateView {
                    id: titlesState
                    width: parent.width
                    loading: titlesRead.loading
                    errorMessage: titlesRead.errorMessage
                    empty: titlesRead.empty
                    emptyTitle: "No magazines or newspapers yet"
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
