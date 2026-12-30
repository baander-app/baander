import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The shows and episodes that the general search finds. */
Column {
    id: root
    /** The `ClientRead` of `search.podcasts`. */
    required property var read
    property string words: ""
    property var client: null
    property var controller: null
    property var auth: null
    property var router: null

    readonly property var found: !root.read.loading && root.read.errorMessage.length === 0 && root.read.value
        ? root.read.value : ({ shows: [], episodes: [], message: "" })
    readonly property alias stateView: stateView
    readonly property alias showCards: showCards
    readonly property alias episodes: episodes
    readonly property alias message: message

    spacing: 14

    PodcastCorrections {
        id: podcastCorrections
        client: root.client
        auth: root.auth
    }

    MediaStateView {
        id: stateView
        width: parent.width
        loading: root.read.loading
        errorMessage: root.read.errorMessage
        empty: root.read.value !== null && root.read.total === 0
        emptyTitle: "Podcasts"
        emptyDescription: "No podcasts for “" + root.words + "”."
        loadingText: "Searching podcasts…"
        onRetryRequested: root.read.retry()
    }

    Column {
        width: parent.width
        spacing: 10
        visible: root.found.shows.length > 0

        SectionHeading {
            title: "Podcast shows"
            linkName: "searchAllShowsLink"
            linkText: "All matching shows"
            onLinked: root.router.navigate(PodcastRoutes.showsNamed(root.words))
        }

        Flow {
            width: parent.width
            spacing: 16

            ArrowGroup {}

            Repeater {
                id: showCards
                model: DesktopRowModel { items: root.found.shows }
                delegate: PodcastShowCard {
                    show: JSON.parse(model.json)
                    router: root.router
                    corrections: podcastCorrections
                }
            }
        }
    }

    Column {
        width: parent.width
        spacing: 10
        visible: root.found.episodes.length > 0

        SectionHeading { title: "Podcast episodes" }

        PodcastEpisodeList {
            id: episodes
            episodes: root.found.episodes
            namesShow: true
            client: root.client
            controller: root.controller
            router: root.router
            corrections: podcastCorrections
        }

        DesktopText {
            id: message
            objectName: "searchPodcastsMessage"
            width: parent.width
            visible: text.length > 0
            text: String(root.found.message || "")
            color: DesktopTheme.color.mutedForeground
            fit: "wrap"
        }
    }
}
