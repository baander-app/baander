import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * An episode with its chapters, of which a press plays one, and its notes: beside each other where the page is wide, and
 * otherwise the notes below the chapters, which then take half of the window at most.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var auth: typeof desktopAuth !== "undefined" ? desktopAuth : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "podcasts.episode"

    readonly property string episodeId: String(root.params.publicId || "")
    readonly property var episode: episodeRead.value
    readonly property var shown: root.episode || ({})
    readonly property string title: root.shown.title || "Episode"
    readonly property var chapters: root.shown.chapters || []
    readonly property bool beside: root.width >= 768

    readonly property alias episodeRead: episodeRead
    readonly property alias header: header
    readonly property alias playButton: playButton
    readonly property alias detailsButton: detailsButton
    readonly property alias chapterList: chapterList
    readonly property alias notes: notes
    readonly property alias notesArea: notesArea
    readonly property alias stateView: stateView
    readonly property alias actions: actions

    focus: false
    anchors.fill: parent

    function focusInitial() { root.forceActiveFocus(); }

    function goBack() {
        if (root.router.canGoBack) root.router.back();
        else root.router.navigate(PodcastRoutes.home);
    }

    ClientRead {
        id: episodeRead
        client: root.client
        name: root.episodeId.length > 0 ? "podcasts.episode" : ""
        parameters: ({ episodeId: root.episodeId, dates: SystemDates.words })
        onChanged: chapterList.open()
    }

    PodcastCorrections {
        id: podcastCorrections
        client: root.client
        auth: root.auth
    }

    PodcastEpisodeActions {
        id: actions
        client: root.client
        controller: root.controller
        router: root.router
        episode: root.episode
        corrections: podcastCorrections
    }

    component PartTitle: DesktopText {
        heading: true
        typeRole: DesktopTheme.text.subtitle
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    MediaStateView {
        id: stateView
        x: DesktopTheme.layout.pageMargin
        y: DesktopTheme.layout.pageMargin
        width: parent.width - 2 * x
        loading: episodeRead.loading
        errorTitle: episodeRead.notFound ? "No longer there" : "Something went wrong"
        errorMessage: episodeRead.errorMessage
        retryText: episodeRead.notFound ? "" : "Try again"
        loadingText: "Loading episode…"
        onRetryRequested: episodeRead.retry()
    }

    DesktopTextLink {
        objectName: "episodeGoneLink"
        anchors.top: stateView.bottom
        anchors.horizontalCenter: parent.horizontalCenter
        visible: episodeRead.notFound
        text: "Podcasts"
        onClicked: root.router.navigate(PodcastRoutes.home)
    }

    DesktopPageHeader {
        id: header
        x: DesktopTheme.layout.pageMargin
        y: DesktopTheme.layout.pageMargin
        width: parent.width - 2 * x
        visible: !stateView.active && root.episode !== null
        backVisible: true
        artworkIcon: "podcasts"
        artworkSource: String(root.shown.coverUrl || "")
        artworkWhole: true
        title: String(root.shown.title || "")
        linkText: root.shown.show ? root.shown.show.title : ""
        subtitle: [root.shown.dateText, root.shown.progressText].filter(part => part).join(" · ")
        onLinkRequested: root.router.navigate(PodcastRoutes.show(root.shown.show.publicId))
        onBackRequested: root.goBack()
        onMenuRequested: (x, y) => actions.openMenu(header, x, y)

        DesktopButton {
            id: detailsButton
            objectName: "episodeDetails"
            text: "Details"
            size: "sm"
            variant: "ghost"
            onClicked: DesktopSelection.select("podcastEpisode", root.episodeId)
        }

        DesktopButton {
            id: playButton
            objectName: "episodePlay"
            text: actions.playText
            iconName: actions.playIcon
            size: "sm"
            variant: "primary"
            onClicked: actions.play()
        }
    }

    Item {
        id: parts
        x: DesktopTheme.layout.pageMargin
        y: header.y + header.height + 16
        width: parent.width - 2 * x
        height: Math.max(0, parent.height - y)
        visible: header.visible

        readonly property bool hasChapters: root.chapters.length > 0
        readonly property real half: (parts.width - 24) / 2

        PartTitle {
            id: chaptersTitle
            visible: parts.hasChapters
            text: "Chapters"
        }

        ChapterList {
            id: chapterList
            visible: parts.hasChapters
            y: chaptersTitle.height + 8
            width: root.beside ? parts.half : parts.width
            height: Math.min(list.contentHeight, root.beside ? parts.height - y : root.height / 2 - chaptersTitle.height)
            router: root.router
            ready: !episodeRead.loading
            chapters: root.chapters
            current: actions.chapter
            onChapterPressed: chapter => actions.playFrom(chapter.start)
        }

        PartTitle {
            id: notesTitle
            x: root.beside && parts.hasChapters ? parts.half + 24 : 0
            y: root.beside || !parts.hasChapters ? 0 : chapterList.y + chapterList.height + 16
            text: "Notes"
        }

        DesktopScrollArea {
            id: notesArea
            x: notesTitle.x
            y: notesTitle.y + notesTitle.height + 8
            width: parts.width - x
            height: Math.max(0, parts.height - y)
            // Without a link the text has no Tab stop of its own.
            readable: notes.addresses.length === 0
            Accessible.role: Accessible.Grouping
            Accessible.name: "Notes"

            Column {
                width: notesArea.availableWidth
                bottomPadding: 24

                PodcastNotes {
                    id: notes
                    width: parent.width
                    visible: notes.parts.length > 0
                    parts: root.shown.notes || []
                    typeRole: DesktopTheme.text.body
                }

                DesktopText {
                    objectName: "episodeWithoutNotes"
                    visible: notes.parts.length === 0
                    text: "This episode has no notes."
                    color: DesktopTheme.color.mutedForeground
                }
            }
        }
    }
}
