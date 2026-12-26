import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * The Lyrics tab. Synced lines seek when clicked, and the active line stays centred until the
 * user scrolls; four seconds after the last scroll it is centred again. With the focus on the lines, Up, Down, Home
 * and End choose one, Return seeks to it, and the list stays where it is.
 */
Item {
    id: root
    /** DesktopPlaybackState */
    property var playback: null

    readonly property alias content: content
    readonly property alias list: list
    readonly property alias errorState: errorState
    readonly property alias emptyState: emptyState
    readonly property alias loadingIndicator: loadingIndicator
    readonly property alias fullscreenButton: fullscreenButton
    readonly property bool synced: root.playback.lyricLines.length > 0

    signal fullscreenRequested()

    readonly property bool paused: scrollPause.running || list.activeFocus

    function centre() {
        if (root.paused || list.count === 0 || !root.visible) return;
        // The line that was active before has shrunk.
        list.forceLayout();
        list.positionViewAtIndex(Math.max(0, Math.min(list.count - 1, root.playback.activeLyricIndex)), ListView.Center);
    }

    function seekToLine(index) {
        const timestamp = root.playback.lyricLineTimestamp(root.playback.lyricLines[index]);
        // During a video the lines still belong to the queue's track, but a seek would move the video.
        if (timestamp < 0 || root.playback.videoActive) return;
        scrollPause.stop();
        root.playback.seekTo(timestamp);
    }

    onVisibleChanged: if (root.visible) {
        scrollPause.stop();
        Qt.callLater(root.centre);
    }

    Connections {
        target: root.playback
        function onActiveLyricIndexChanged() { Qt.callLater(root.centre); }
        function onLyricLinesChanged() {
            scrollPause.stop();
            Qt.callLater(root.centre);
        }
    }

    Timer {
        id: scrollPause
        interval: 4000
        // `running` changes after this signal.
        onTriggered: Qt.callLater(root.centre)
    }

    Column {
        x: 12
        anchors.verticalCenter: fullscreenButton.verticalCenter
        width: Math.max(0, fullscreenButton.x - 20)
        visible: content.visible

        DesktopText {
            width: parent.width
            text: root.playback.title
            typeRole: DesktopTheme.text.label
            color: DesktopTheme.color.mutedForeground
        }

        DesktopText {
            objectName: "contextLyricsStatus"
            width: parent.width
            text: !root.synced ? "Unsynced lyrics"
                : (root.paused ? "Scrolling paused"
                : list.count + (list.count === 1 ? " line synced" : " lines synced"))
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
        }
    }

    DesktopButton {
        id: fullscreenButton
        objectName: "contextLyricsFullscreenButton"
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.margins: 8
        text: "Fullscreen"
        iconName: "fullscreen"
        size: "sm"
        variant: "outline"
        onClicked: root.fullscreenRequested()
    }

    Item {
        id: loadingIndicator
        anchors.centerIn: parent
        width: 120
        height: 64
        visible: root.playback.lyricsState === "loading"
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
        id: errorState
        objectName: "contextLyricsError"
        anchors.fill: parent
        anchors.margins: 16
        visible: root.playback.lyricsState === "error"
        title: "Lyrics unavailable"
        message: root.playback.lyricsError
        onRetryRequested: root.playback.reloadLyrics()
    }

    DesktopEmptyState {
        id: emptyState
        objectName: "contextLyricsEmpty"
        anchors.fill: parent
        anchors.margins: 16
        visible: root.playback.lyricsState !== "loading" && root.playback.lyricsState !== "error" && !root.playback.hasLyrics
        iconName: "lyrics"
        title: root.playback.instrumental ? "Instrumental" : "No lyrics"
        description: root.playback.instrumental ? "This track has no lyrics."
            : "Lyrics appear here when the current track has them."
    }

    Item {
        id: content
        objectName: "contextLyricsScroll"
        anchors.fill: parent
        anchors.topMargin: 48
        visible: root.playback.lyricsState !== "loading" && root.playback.lyricsState !== "error" && root.playback.hasLyrics

        DesktopLyricList {
            id: list
            anchors.fill: parent
            anchors.leftMargin: 12
            anchors.rightMargin: 12
            visible: root.synced
            model: root.playback.lyricLines
            activeIndex: root.playback.activeLyricIndex
            onLineActivated: index => root.seekToLine(index)
            onFocusLost: Qt.callLater(root.centre)

            // The first and the last line can reach the middle too.
            header: Item { width: 1; height: list.height / 2 }
            footer: Item { width: 1; height: list.height / 2 }
            ScrollBar.vertical: ScrollBar {
                policy: ScrollBar.AsNeeded
                onPressedChanged: scrollPause.restart()
            }
            onMovementStarted: scrollPause.restart()
            onMovementEnded: scrollPause.restart()
            onHeightChanged: Qt.callLater(root.centre)

            delegate: Item {
                readonly property bool active: index === root.playback.activeLyricIndex
                readonly property real timestamp: root.playback.lyricLineTimestamp(modelData)

                width: ListView.view ? ListView.view.width : 240
                height: line.implicitHeight + 8

                Accessible.role: Accessible.ListItem
                Accessible.name: line.text
                Accessible.focusable: true
                Accessible.selectable: true
                Accessible.selected: active
                Accessible.onPressAction: root.seekToLine(index)

                DesktopFocusRing { inset: true }

                DesktopText {
                    id: line
                    objectName: "contextLyricLine-" + index
                    anchors.centerIn: parent
                    width: parent.width
                    text: root.playback.lyricLineText(modelData)
                    typeRole: parent.active ? DesktopTheme.text.body : DesktopTheme.text.bodySm
                    fontWeight: parent.active ? 600 : 400
                    color: parent.active || lineMouse.containsMouse
                        ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
                    horizontalAlignment: Text.AlignHCenter
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                MouseArea {
                    id: lineMouse
                    anchors.fill: parent
                    enabled: parent.timestamp >= 0 && !root.playback.videoActive
                    hoverEnabled: true
                    cursorShape: enabled ? Qt.PointingHandCursor : Qt.ArrowCursor
                    onClicked: root.seekToLine(index)
                }
            }
        }

        DesktopScrollArea {
            id: plainArea
            objectName: "contextPlainLyrics"
            anchors.fill: parent
            visible: !root.synced
            readable: true
            Accessible.role: Accessible.StaticText
            Accessible.name: root.playback.plainLyrics

            DesktopFocusRing {
                parent: plainArea
                control: plainArea
                inset: true
            }

            DesktopText {
                x: 12
                width: Math.max(0, content.width - 24)
                text: root.playback.plainLyrics
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                horizontalAlignment: Text.AlignHCenter
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }
    }
}
