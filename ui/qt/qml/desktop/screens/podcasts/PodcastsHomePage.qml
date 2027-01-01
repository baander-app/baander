import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The start page of podcasts: the episodes to continue with, the newest ones of all shows, and the shows. */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "podcasts.home"
    property string title: "Podcasts"

    readonly property alias started: startedRead
    readonly property alias startedCards: startedCards
    readonly property alias startedState: startedState
    readonly property alias nothingStarted: nothingStarted
    readonly property alias newest: newestRead
    readonly property alias newestList: newestList
    readonly property alias newestState: newestState
    readonly property alias shows: showsShelf
    readonly property alias subscribeButton: subscribeButton
    readonly property alias subscribing: subscribing
    readonly property alias listLines: listLines

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    /** The button of the empty page goes with the first podcast, also while the dialog that it opened has the focus. */
    function leaveEmptyState() { if (!newestState.visible) DesktopKeys.leave(newestState, subscribeButton); }

    ClientRead {
        id: startedRead
        client: root.client
        name: "podcasts.continueListening"
        parameters: ({ dates: SystemDates.words })
    }

    ClientRead {
        id: newestRead
        client: root.client
        name: "podcasts.episodes"
        parameters: ({ limit: 20, dates: SystemDates.words })
    }

    ClientRead {
        id: showsRead
        client: root.client
        name: "podcasts.shows"
        parameters: ({ limit: 24, sort: "latest_desc" })
    }

    PodcastSubscribing {
        id: subscribing
        client: root.client
        auth: root.auth
        router: root.router
        onClosed: root.leaveEmptyState()
    }

    PodcastCorrections {
        id: podcastCorrections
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
        ready: !startedRead.loading && !newestRead.loading && !showsRead.loading

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: DesktopTheme.layout.sectionGap

            Column {
                width: parent.width
                spacing: 8

                DesktopPageHeader {
                    width: parent.width
                    title: root.title

                    DesktopButton {
                        id: subscribeButton
                        objectName: "podcastSubscribe"
                        visible: subscribing.offered
                        text: "Subscribe"
                        size: "sm"
                        variant: "primary"
                        onClicked: subscribing.start()
                    }
                }

                PodcastListLines {
                    id: listLines
                    width: parent.width
                    client: root.client
                    list: subscribing.list
                }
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
                    loadingText: "Loading the episodes you started…"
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
                    delegate: PodcastEpisodeCard {
                        episode: JSON.parse(model.json)
                        client: root.client
                        controller: root.controller
                        router: root.router
                        corrections: podcastCorrections
                    }
                }
            }

            Column {
                width: parent.width
                spacing: 16

                SectionHeading { title: "Newest episodes" }

                MediaStateView {
                    id: newestState
                    width: parent.width
                    loading: newestRead.loading
                    errorMessage: newestRead.errorMessage
                    empty: newestRead.empty
                    emptyTitle: "No podcasts yet"
                    emptyDescription: subscribing.emptyText
                    emptyActionText: subscribing.emptyActionText
                    loadingText: "Loading episodes…"
                    onVisibleChanged: root.leaveEmptyState()
                    onRetryRequested: newestRead.retry()
                    onEmptyActionRequested: subscribing.leadOn()
                }

                PodcastEpisodeList {
                    id: newestList
                    visible: !newestState.active
                    episodes: newestRead.rows
                    namesShow: true
                    client: root.client
                    controller: root.controller
                    router: root.router
                    corrections: podcastCorrections
                }
            }

            CoverShelf {
                id: showsShelf
                width: parent.width
                visible: !showsRead.empty
                title: "Shows"
                linkText: "All shows"
                read: showsRead
                loadingText: "Loading shows…"
                onLinked: root.router.navigate(PodcastRoutes.shows)
                delegate: PodcastShowCard {
                    show: JSON.parse(model.json)
                    router: root.router
                    corrections: podcastCorrections
                }
            }
        }
    }
}
