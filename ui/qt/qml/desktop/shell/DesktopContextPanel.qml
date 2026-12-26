import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Collapsible right context panel with Now Playing, Queue, Details and Lyrics tabs, driven by
 * DesktopPlaybackState from the shared AppController. Its left edge drags to resize it, and with the focus on
 * that edge Left and Right do.
 */
Rectangle {
    id: root
    Accessible.role: Accessible.Pane
    Accessible.name: "Context panel"

    property var controller: null
    property var client: null
    property bool isAdmin: false
    property string activeTab: "nowPlaying"
    property int panelWidth: DesktopTheme.layout.contextPanelWidth
    /** The width the page beside the panel leaves to it. */
    property int availableWidth: DesktopTheme.layout.contextPanelMaxWidth

    readonly property alias playbackState: playback
    readonly property var tabKeys: ["nowPlaying", "queue", "details", "lyrics"]
    property alias tabs: tabsBar
    property alias closeButton: closeButton
    property alias queueList: queueTab.list
    property alias nowPlayingArtwork: bigArtwork
    property alias nowPlayingTitle: bigTitle
    property alias nowPlayingArtist: bigArtist
    property alias lyricsScroll: lyricsTab.content
    property alias lyricsList: lyricsTab.list
    property alias lyricsErrorState: lyricsTab.errorState
    property alias lyricsEmptyState: lyricsTab.emptyState
    property alias lyricsLoadingIndicator: lyricsTab.loadingIndicator
    property alias details: detailsTab
    property alias detailsTitle: detailsTab.trackTitle
    property alias detailsArtist: detailsTab.trackArtist
    property alias detailsAlbum: detailsTab.trackAlbum
    property alias detailsSource: detailsTab.trackSource
    property alias detailsOutputMode: detailsTab.trackOutput
    property alias fullscreenLyricsButton: lyricsTab.fullscreenButton

    signal closeRequested()
    signal fullscreenLyricsRequested()
    signal navigateRequested(string path)
    /** The user has dragged the panel to this width. */
    signal resized(int width)

    implicitWidth: root.fitWidth(root.panelWidth)
    width: implicitWidth
    color: DesktopTheme.color.sidebar

    // In a narrow window the panel lies over the page, which must not react through it.
    MouseArea {
        anchors.fill: parent
        hoverEnabled: true
        acceptedButtons: Qt.AllButtons
        onWheel: wheel => wheel.accepted = true
    }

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

    function fitWidth(width) {
        const layout = DesktopTheme.layout;
        return Math.max(layout.contextPanelMinWidth, Math.min(width, layout.contextPanelMaxWidth, root.availableWidth));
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
            height: DesktopTheme.scaled(40)

            DesktopText {
                anchors.left: parent.left
                anchors.verticalCenter: parent.verticalCenter
                text: "Now Playing"
                heading: true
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
            onTabSelected: function(key) { root.activeTab = key }

            // select() assigns `currentKey`, which would end a plain binding.
            Binding {
                target: tabsBar
                property: "currentKey"
                value: root.activeTab
            }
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
                id: nowPlayingArea
                anchors.fill: parent
                readable: true
                Accessible.role: Accessible.Grouping
                Accessible.name: "Now Playing"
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
                        iconName: playback.artworkIcon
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

        // Songs that are dragged over another tab get to the queue.
        DropArea {
            objectName: "contextQueueReveal"
            anchors.fill: parent
            keys: ["songs"]
            onEntered: root.activeTab = "queue"
        }

        DesktopQueueView {
            id: queueTab
            objectName: "contextQueueTab"
            anchors.fill: parent
            visible: root.activeTab === "queue"
            client: root.client
            controller: root.controller
            playback: playback
        }

        DesktopDetailsView {
            id: detailsTab
            objectName: "contextDetailsTab"
            anchors.fill: parent
            visible: root.activeTab === "details"
            client: root.client
            controller: root.controller
            playback: playback
            isAdmin: root.isAdmin
            onNavigateRequested: path => root.navigateRequested(path)
        }

        DesktopLyricsView {
            id: lyricsTab
            objectName: "contextLyricsTab"
            anchors.fill: parent
            visible: root.activeTab === "lyrics"
            playback: playback
            onFullscreenRequested: root.fullscreenLyricsRequested()
        }
    }

    MouseArea {
        id: resizeHandle
        objectName: "contextPanelResize"
        anchors.left: parent.left
        anchors.top: parent.top
        anchors.bottom: parent.bottom
        width: 6
        hoverEnabled: true
        preventStealing: true
        cursorShape: Qt.SplitHCursor
        property real pressedX: 0
        property int pressedWidth: 0

        activeFocusOnTab: true
        Accessible.role: Accessible.Splitter
        Accessible.name: "Width of the panel"

        Keys.onPressed: event => {
            if (DesktopKeys.modified(event) || event.key !== Qt.Key_Left && event.key !== Qt.Key_Right) return;
            root.panelWidth = root.fitWidth(root.width + (event.key === Qt.Key_Left ? 24 : -24));
            root.resized(root.panelWidth);
            event.accepted = true;
        }

        onPressed: mouse => {
            resizeHandle.pressedX = resizeHandle.mapToGlobal(mouse.x, 0).x;
            resizeHandle.pressedWidth = root.width;
        }
        onPositionChanged: mouse => {
            if (!resizeHandle.pressed) return;
            const dragged = resizeHandle.pressedX - resizeHandle.mapToGlobal(mouse.x, 0).x;
            root.panelWidth = root.fitWidth(resizeHandle.pressedWidth + dragged);
        }
        onReleased: root.resized(root.panelWidth)

        Rectangle {
            width: 4
            height: parent.height
            visible: resizeHandle.containsMouse || resizeHandle.pressed || DesktopKeys.showsFocus(resizeHandle)
            color: DesktopKeys.showsFocus(resizeHandle) ? DesktopTheme.focus.ringColor : Qt.alpha(DesktopTheme.color.primary, 0.2)
        }
    }
}
