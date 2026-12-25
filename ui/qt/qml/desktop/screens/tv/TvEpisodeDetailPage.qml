import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * TV episode detail with play/resume, watched action, intro-segment hint and credits. The watched
 * button and the action menu share the state of one `DesktopVideoMenu`.
 */
FocusScope {
    id: root
    property var controller: typeof appController !== "undefined" ? appController : null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var router: null
    property var params: ({})
    property string route: ""
    property string routeName: "tv.episode"
    property string title: root.displayTitle

    readonly property alias episode: episodeRead.value
    readonly property alias loading: episodeRead.loading
    readonly property alias notFound: episodeRead.notFound
    readonly property string errorMessage: root.notFound ? "" : episodeRead.errorMessage
    readonly property alias credits: creditsRead.rows
    readonly property alias introSegments: introRead.rows

    readonly property string episodeId: root.param("publicId")
    readonly property bool hasEpisode: root.episode !== null && root.episode !== undefined
    readonly property string seriesPublicId: root.hasEpisode && root.episode.seriesPublicId
        ? String(root.episode.seriesPublicId) : ""
    readonly property string seriesName: root.hasEpisode && root.episode.seriesName
        ? String(root.episode.seriesName) : "TV series"
    readonly property string displayTitle: root.notFound ? "Episode unavailable"
        : (root.hasEpisode ? root.episode.displayName : "Episode")
    readonly property var videos: root.hasEpisode && root.episode.videos ? root.episode.videos : []
    readonly property var selectedVideo: root.hasEpisode
        ? root.videos.find(video => video.publicId === root.episode.playsVideoId) || null : null
    readonly property bool resumable: root.hasEpisode && root.episode.resumes
    readonly property bool isWatched: videoMenu.isWatched
    readonly property real progressFraction: root.hasEpisode && root.episode.progress
        ? Math.max(0, Math.min(1, Number(root.episode.progress))) : 0
    readonly property string metadataText: root.hasEpisode ? root.episode.placeLine : ""
    readonly property string overviewText: root.hasEpisode && root.episode.overview
        ? String(root.episode.overview) : ""
    readonly property bool empty: !root.loading && root.errorMessage.length === 0
        && (root.notFound || !root.hasEpisode)
    readonly property string emptyText: root.notFound ? "This episode is unavailable."
        : "Could not load this episode."

    readonly property alias stateView: stateViewItem
    readonly property alias playButton: playButtonItem
    readonly property alias watchedButton: watchedButtonItem
    readonly property alias menu: videoMenu
    readonly property alias image: stillArt
    readonly property alias creditsList: creditsListControl

    focus: false
    anchors.fill: parent

    function param(name) {
        if (!root.params || root.params[name] === undefined) return "";
        return String(root.params[name]);
    }

    function focusInitial() { root.forceActiveFocus(); }

    function encode(value) {
        return encodeURIComponent(String(value === undefined || value === null ? "" : value));
    }

    function navigate(path) {
        if (root.router && typeof root.router.navigate === "function") root.router.navigate(path);
    }

    function reload() {
        episodeRead.retry();
        introRead.retry();
        creditsRead.retry();
    }

    function playEpisode() { videoMenu.play(); }

    function toggleWatched() { videoMenu.markWatched(!root.isWatched); }

    function backToSeries() {
        if (root.seriesPublicId.length > 0) {
            root.navigate("/tv/series/" + root.encode(root.seriesPublicId));
        } else {
            root.navigate("/tv/shows");
        }
    }

    function openPerson(publicId) {
        if (!publicId) return;
        root.navigate("/people/" + root.encode(publicId));
    }

    ClientRead {
        id: episodeRead
        client: root.client
        name: "series.episode"
        parameters: ({ episodeId: root.episodeId })
        held: videoMenu.busy
    }

    Connections {
        target: root.controller
        ignoreUnknownSignals: true
        function onPlayerOpenChanged() { if (root.controller.playerOpen !== true) episodeRead.playerClosed(); }
    }

    ClientRead {
        id: creditsRead
        client: root.client
        name: "series.episodeCredits"
        parameters: ({ episodeId: root.episodeId })
    }

    ClientRead {
        id: introRead
        client: root.client
        name: "series.introSegments"
        parameters: ({ episodeId: root.episodeId, videoId: root.selectedVideo ? root.selectedVideo.publicId : "" })
        active: root.selectedVideo !== null
    }

    DesktopVideoMenu {
        id: videoMenu
        client: root.client
        controller: root.controller
        router: root.router
        kind: "episode"
        item: root.episode
        showOpenDetails: false
        onChanged: episodeRead.refresh()
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopPageScrollArea {
        anchors.fill: parent
        router: root.router
        ready: !episodeRead.loading && !creditsRead.loading

        Column {
            x: DesktopTheme.layout.pageMargin
            y: DesktopTheme.layout.pageMargin
            width: Math.max(0, parent.width - 2 * x)
            spacing: 16

            DesktopTextLink {
                objectName: "episodeBackButton"
                text: root.hasEpisode ? root.seriesName : "TV shows"
                iconName: "chevron-left"
                onClicked: root.backToSeries()
            }

            MediaStateView {
                id: stateViewItem
                width: parent.width
                loading: root.loading
                errorMessage: root.errorMessage
                empty: root.empty
                emptyTitle: "Episode unavailable"
                emptyDescription: root.emptyText
                loadingText: "Loading title…"
                onRetryRequested: root.reload()
            }

            Column {
                width: parent.width
                spacing: DesktopTheme.layout.sectionGap
                visible: root.hasEpisode && !root.loading && root.errorMessage.length === 0

                Item {
                    id: episodeHeaderArea
                    objectName: "episodeHeaderArea"
                    width: parent.width
                    height: episodeHeaderRow.height

                RowLayout {
                    id: episodeHeaderRow
                    width: parent.width
                    spacing: 20

                    Rectangle {
                        Layout.preferredWidth: Math.min(320, Math.max(140, parent.width * 0.45))
                        Layout.preferredHeight: Math.round(Layout.preferredWidth * 9 / 16)
                        Layout.alignment: Qt.AlignTop
                        radius: DesktopTheme.radius.lg
                        color: DesktopTheme.color.muted
                        clip: true

                        DesktopArtwork {
                            id: stillArt
                            anchors.fill: parent
                            source: root.episode && root.episode.stillUrl
                                ? String(root.episode.stillUrl) : ""
                            iconName: "tv"
                            iconSize: 32
                        }
                    }

                    Column {
                        Layout.fillWidth: true
                        Layout.minimumWidth: 0
                        Layout.alignment: Qt.AlignTop
                        spacing: 10

                        DesktopText {
                            width: parent.width
                            Accessible.role: Accessible.Heading
                            text: root.displayTitle
                            typeRole: DesktopTheme.text.title
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        DesktopText {
                            width: parent.width
                            visible: text.length > 0
                            text: root.metadataText
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.mutedForeground
                            elide: Text.ElideRight
                        }

                        DesktopText {
                            width: parent.width
                            text: root.overviewText
                            visible: text.length > 0
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.cardForeground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }

                        Flow {
                            width: parent.width
                            spacing: 10

                            DesktopButton {
                                id: playButtonItem
                                objectName: "episodePlayButton"
                                text: root.resumable ? "Resume" : "Play"
                                iconName: "play"
                                variant: "primary"
                                size: "md"
                                enabled: videoMenu.playable
                                onClicked: root.playEpisode()
                            }

                            DesktopButton {
                                id: watchedButtonItem
                                objectName: "episodeWatchedButton"
                                text: root.isWatched ? "Mark as unwatched" : "Mark as watched"
                                iconName: root.isWatched ? "close" : "check"
                                variant: "secondary"
                                size: "md"
                                enabled: !videoMenu.busy
                                onClicked: root.toggleWatched()
                            }

                            DesktopButton {
                                objectName: "episodeDownloadButton"
                                visible: videoMenu.download.available
                                text: "Download…"
                                iconName: "download"
                                variant: "secondary"
                                size: "md"
                                onClicked: videoMenu.trigger("download")
                            }

                            DesktopIconButton {
                                id: menuButtonItem
                                objectName: "episodeMenuButton"
                                iconName: "more"
                                tooltip: "Options for " + root.displayTitle
                                variant: "ghost"
                                enabled: !videoMenu.busy
                                onClicked: videoMenu.openAt(menuButtonItem, 0, menuButtonItem.height + 4)
                            }
                        }

                        DesktopText {
                            width: parent.width
                            visible: root.isWatched
                            text: "Watched"
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.success
                        }

                        Rectangle {
                            width: Math.min(300, parent.width)
                            height: 6
                            radius: 3
                            visible: !root.isWatched && root.progressFraction > 0
                            color: DesktopTheme.color.muted

                            Rectangle {
                                width: parent.width * root.progressFraction
                                height: parent.height
                                radius: 3
                                color: DesktopTheme.color.primary
                            }
                        }

                        DesktopText {
                            width: parent.width
                            visible: root.introSegments.length > 0
                            text: "Skip Intro is available during playback."
                            typeRole: DesktopTheme.text.caption
                            color: DesktopTheme.color.mutedForeground
                        }

                        DesktopMetadataAttribution {
                            objectName: "episodeAttribution"
                            width: parent.width
                            provider: root.hasEpisode ? String(root.episode.metadataSource || "") : ""
                        }
                    }
                    }

                    Keys.onPressed: event => {
                        if (!DesktopKeys.opensMenu(event)) return;
                        videoMenu.openAt(episodeHeaderArea, episodeHeaderArea.width / 2, episodeHeaderArea.height / 2);
                        event.accepted = true;
                    }

                    MouseArea {
                        id: episodeHeaderContextArea
                        anchors.fill: parent
                        acceptedButtons: Qt.RightButton
                        // Below the buttons, which leave this one to it and show a hand.
                        z: -1
                        onPressed: function(mouse) {
                            if (mouse.button !== Qt.RightButton) return;
                            videoMenu.openAt(episodeHeaderArea, mouse.x, mouse.y);
                            mouse.accepted = true;
                        }
                    }
                }

                DesktopCreditsList {
                    id: creditsListControl
                    width: parent.width
                    read: creditsRead
                    onPersonRequested: function(publicId) { root.openPerson(publicId); }
                }
            }

            Item { width: 1; height: 24 }
        }
    }
}
