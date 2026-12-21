import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Collapsible right context panel with Now Playing, Queue, Details and Lyrics tabs, all
 * driven by DesktopPlaybackState from the shared AppController.
 */
Rectangle {
    id: root
    property var controller: null
    property string activeTab: "nowPlaying"
    property int panelWidth: DesktopTheme.layout.contextPanelWidth

    readonly property alias playbackState: playback
    readonly property var tabKeys: ["nowPlaying", "queue", "details", "lyrics"]
    property alias tabs: tabsBar
    property alias closeButton: closeButton
    property alias queueList: queueList
    property alias nowPlayingArtwork: bigArtwork
    property alias nowPlayingTitle: bigTitle
    property alias nowPlayingArtist: bigArtist
    property alias lyricsScroll: lyricsScroll
    property alias lyricsErrorState: lyricsErrorState
    property alias lyricsEmptyState: lyricsEmptyState
    property alias lyricsLoadingIndicator: lyricsLoading
    property alias detailsTitle: detailsTitleValue
    property alias detailsArtist: detailsArtistValue
    property alias detailsAlbum: detailsAlbumValue
    property alias detailsSource: detailsSourceValue
    property alias detailsOutputMode: detailsOutputModeValue
    property alias fullscreenLyricsButton: lyricsFullscreenButton

    signal closeRequested()
    signal fullscreenLyricsRequested()

    implicitWidth: panelWidth
    width: panelWidth
    color: DesktopTheme.color.sidebar

    Rectangle {
        anchors.left: parent.left
        anchors.top: parent.top
        anchors.bottom: parent.bottom
        width: 1
        color: DesktopTheme.color.border
    }

    DesktopPlaybackState {
        id: playback
        controller: root.controller
    }

    function showTab(tab) {
        if (root.tabKeys.indexOf(tab) >= 0) root.activeTab = tab;
    }

    function focusTab(tab) {
        root.showTab(tab);
    }

    Column {
        id: topColumn
        anchors.top: parent.top
        x: 12
        width: Math.max(0, parent.width - 24)
        spacing: 0

        Item {
            width: parent.width
            height: 40

            DesktopText {
                anchors.left: parent.left
                anchors.verticalCenter: parent.verticalCenter
                text: "Now Playing"
                typeRole: DesktopTheme.text.label
                color: DesktopTheme.color.mutedForeground
            }

            DesktopIconButton {
                id: closeButton
                objectName: "contextPanelClose"
                anchors.right: parent.right
                anchors.rightMargin: 4
                anchors.verticalCenter: parent.verticalCenter
                iconName: "close"
                tooltip: "Close panel"
                size: "iconSm"
                variant: "ghost"
                onClicked: root.closeRequested()
            }
        }

        DesktopTabs {
            id: tabsBar
            objectName: "contextTabs"
            width: parent.width
            compact: true
            model: [
                { key: "nowPlaying", label: "Now Playing", icon: "music" },
                { key: "queue", label: "Queue", icon: "queue" },
                { key: "details", label: "Details", icon: "details" },
                { key: "lyrics", label: "Lyrics", icon: "lyrics" }
            ]
            currentKey: root.activeTab
            onTabSelected: function(key) { root.activeTab = key }
        }

        Rectangle {
            width: parent.width
            height: 1
            color: DesktopTheme.color.border
        }
    }

    Item {
        id: contentArea
        anchors.top: topColumn.bottom
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        anchors.topMargin: 8

        Item {
            id: nowPlayingTab
            objectName: "contextNowPlayingTab"
            anchors.fill: parent
            visible: root.activeTab === "nowPlaying"

            DesktopScrollArea {
                anchors.fill: parent
                Column {
                    x: 12
                    width: Math.max(0, parent.width - 24)
                    spacing: 10

                    Item { width: 1; height: 4 }

                    DesktopArtwork {
                        id: bigArtwork
                        anchors.horizontalCenter: parent.horizontalCenter
                        width: 140
                        height: 140
                        radius: DesktopTheme.radius.lg
                        source: playback.artworkSource
                        iconName: playback.videoActive ? "movies" : "music"
                        iconSize: 42
                    }

                    DesktopText {
                        id: bigTitle
                        objectName: "contextNowPlayingTitle"
                        width: parent.width
                        text: playback.title.length > 0 ? playback.title : "Nothing playing"
                        typeRole: DesktopTheme.text.subtitle
                        color: playback.title.length > 0 ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
                        horizontalAlignment: Text.AlignHCenter
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        id: bigArtist
                        objectName: "contextNowPlayingArtist"
                        width: parent.width
                        text: playback.artist
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        horizontalAlignment: Text.AlignHCenter
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    DesktopText {
                        width: parent.width
                        visible: playback.album.length > 0
                        text: playback.album
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        horizontalAlignment: Text.AlignHCenter
                        elide: Text.ElideRight
                    }

                    Flow {
                        width: parent.width
                        spacing: 6

                        DesktopBadge {
                            visible: playback.hasTrack && playback.sourceTitle.length > 0
                            width: Math.min(implicitWidth, parent.width)
                            text: playback.sourceTitle
                            variant: "default"
                        }

                        DesktopBadge {
                            visible: playback.hasTrack && playback.outputModeText.length > 0
                            width: Math.min(implicitWidth, parent.width)
                            text: playback.outputModeText
                            variant: playback.outputMode === "bit-perfect" ? "success" : "default"
                        }
                    }

                    Rectangle {
                        width: 1
                        height: 8
                        color: "transparent"
                    }
                }
            }
        }

        Item {
            id: queueTab
            objectName: "contextQueueTab"
            anchors.fill: parent
            visible: root.activeTab === "queue"

            Column {
                anchors.fill: parent
                anchors.margins: 8
                spacing: 6

                DesktopText {
                    x: 4
                    text: playback.queueCount + (playback.queueCount === 1 ? " track" : " tracks")
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }

                DesktopListView {
                    id: queueList
                    objectName: "contextQueueList"
                    width: parent.width
                    height: Math.max(0, parent.height - 24)
                    model: playback.queueTracks
                    spacing: 2
                    emptyTitle: "Queue is empty"
                    emptyDescription: "Play an album, playlist or song to fill the queue."
                    delegate: Component {
                        DesktopListRow {
                            width: ListView.view ? ListView.view.width : 240
                            height: implicitHeight
                            title: modelData && modelData.title !== undefined ? String(modelData.title)
                                : (modelData && modelData.name !== undefined ? String(modelData.name) : "Untitled")
                            subtitle: modelData && modelData.artistName !== undefined ? String(modelData.artistName)
                                : (modelData && modelData.subtitle !== undefined ? String(modelData.subtitle)
                                : (modelData && modelData.albumName !== undefined ? String(modelData.albumName) : ""))
                            iconName: index === playback.currentIndex ? "play" : "music"
                            selected: index === playback.currentIndex
                            trailingText: index === playback.currentIndex ? "Playing" : String(index + 1)
                            objectName: "contextQueueRow-" + index
                            onClicked: playback.playQueueIndex(index)
                        }
                    }
                }
            }
        }

        Item {
            id: detailsTab
            objectName: "contextDetailsTab"
            anchors.fill: parent
            visible: root.activeTab === "details"

            DesktopScrollArea {
                anchors.fill: parent
                Column {
                    x: 12
                    width: Math.max(0, parent.width - 24)
                    spacing: 12

                    Item { width: 1; height: 4 }

                    Column {
                        width: parent.width
                        spacing: 2
                        DesktopText {
                            text: "TITLE"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                        }
                        DesktopText {
                            id: detailsTitleValue
                            objectName: "contextDetailsTitle"
                            width: parent.width
                            text: playback.title.length > 0 ? playback.title : "—"
                            typeRole: DesktopTheme.text.body
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }

                    Column {
                        width: parent.width
                        spacing: 2
                        DesktopText {
                            text: "ARTIST"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                        }
                        DesktopText {
                            id: detailsArtistValue
                            objectName: "contextDetailsArtist"
                            width: parent.width
                            text: playback.artist.length > 0 ? playback.artist : "—"
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }

                    Column {
                        width: parent.width
                        spacing: 2
                        DesktopText {
                            text: "ALBUM"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                        }
                        DesktopText {
                            id: detailsAlbumValue
                            objectName: "contextDetailsAlbum"
                            width: parent.width
                            text: playback.album.length > 0 ? playback.album : "—"
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }

                    Column {
                        width: parent.width
                        spacing: 2
                        DesktopText {
                            text: "SOURCE"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                        }
                        DesktopText {
                            id: detailsSourceValue
                            objectName: "contextDetailsSource"
                            width: parent.width
                            text: playback.sourceTitle.length > 0 ? playback.sourceTitle : "—"
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                        }
                    }

                    Column {
                        width: parent.width
                        spacing: 2
                        DesktopText {
                            text: "OUTPUT"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                        }
                        DesktopText {
                            id: detailsOutputModeValue
                            objectName: "contextDetailsOutputMode"
                            width: parent.width
                            text: playback.outputModeText.length > 0 ? playback.outputModeText : "—"
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                        }
                    }

                    Column {
                        width: parent.width
                        spacing: 2
                        DesktopText {
                            text: "QUEUE"
                            typeRole: DesktopTheme.text.label
                            color: DesktopTheme.color.mutedForeground
                        }
                        DesktopText {
                            width: parent.width
                            text: playback.queueCount > 0 && playback.currentIndex >= 0
                                ? (playback.currentIndex + 1) + " of " + playback.queueCount
                                : (playback.queueCount + " tracks")
                            typeRole: DesktopTheme.text.bodySm
                            color: DesktopTheme.color.foreground
                        }
                    }
                }
            }
        }

        Item {
            id: lyricsTab
            objectName: "contextLyricsTab"
            anchors.fill: parent
            visible: root.activeTab === "lyrics"

            DesktopButton {
                id: lyricsFullscreenButton
                objectName: "contextLyricsFullscreenButton"
                anchors.right: parent.right
                anchors.top: parent.top
                anchors.margins: 8
                z: 20
                text: "Fullscreen"
                iconName: "fullscreen"
                size: "sm"
                variant: "outline"
                onClicked: root.fullscreenLyricsRequested()
            }

            Item {
                id: lyricsLoading
                anchors.centerIn: parent
                width: 120
                height: 64
                visible: playback.lyricsState === "loading"
                Column {
                    anchors.centerIn: parent
                    spacing: 8
                    DesktopSpinner { anchors.horizontalCenter: parent.horizontalCenter; width: 20; height: 20 }
                    DesktopText {
                        anchors.horizontalCenter: parent.horizontalCenter
                        text: "Loading lyrics…"
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                }
            }

            DesktopErrorState {
                id: lyricsErrorState
                objectName: "contextLyricsError"
                anchors.fill: parent
                anchors.margins: 16
                visible: playback.lyricsState === "error"
                title: "Lyrics unavailable"
                message: playback.lyricsError
                onRetryRequested: playback.reloadLyrics()
            }

            DesktopEmptyState {
                id: lyricsEmptyState
                objectName: "contextLyricsEmpty"
                anchors.fill: parent
                anchors.margins: 16
                visible: playback.lyricsState !== "loading" && playback.lyricsState !== "error" && !playback.hasLyrics
                iconName: "lyrics"
                title: playback.instrumental ? "Instrumental" : "No lyrics"
                description: playback.instrumental ? "This track has no lyrics."
                    : "Lyrics appear here when the current track has them."
            }

            DesktopScrollArea {
                id: lyricsScroll
                objectName: "contextLyricsScroll"
                anchors.fill: parent
                anchors.topMargin: 44
                visible: playback.lyricsState !== "loading" && playback.lyricsState !== "error" && playback.hasLyrics
                Column {
                    x: 12
                    width: Math.max(0, parent.width - 24)
                    spacing: 8

                    Item { width: 1; height: 8 }

                    DesktopText {
                        width: parent.width
                        text: playback.title
                        typeRole: DesktopTheme.text.label
                        color: DesktopTheme.color.mutedForeground
                        elide: Text.ElideRight
                    }

                    Repeater {
                        model: playback.lyricLines
                        delegate: DesktopText {
                            width: parent.width
                            text: playback.lyricLineText(modelData)
                            typeRole: index === playback.activeLyricIndex ? DesktopTheme.text.body : DesktopTheme.text.bodySm
                            fontWeight: index === playback.activeLyricIndex ? 600 : 400
                            color: index === playback.activeLyricIndex
                                ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
                            horizontalAlignment: Text.AlignHCenter
                            wrapMode: Text.WordWrap
                            elide: Text.ElideNone
                            objectName: "contextLyricLine-" + index
                        }
                    }

                    DesktopText {
                        width: parent.width
                        visible: playback.lyricLines.length === 0 && playback.plainLyrics.length > 0
                        text: playback.plainLyrics
                        typeRole: DesktopTheme.text.bodySm
                        color: DesktopTheme.color.mutedForeground
                        horizontalAlignment: Text.AlignHCenter
                        wrapMode: Text.WordWrap
                        elide: Text.ElideNone
                    }

                    Item { width: 1; height: 12 }
                }
            }
        }
    }
}
