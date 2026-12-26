import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Fullscreen lyrics and visualizer overlay opened from the desktop shell. Synced lines
 * highlight and center on the shared lyrics model; clicking a timed line seeks the music
 * engine. The visualizer in the background follows the measured signal.
 */
FocusScope {
    id: root
    property var controller: null
    property var client: typeof desktopClient !== "undefined" ? desktopClient : null
    property var model: null
    property var playback: playbackProjection

    readonly property var effectiveModel: root.model !== null ? root.model : fallbackModel
    readonly property var effectivePlayback: playbackProjection
    readonly property alias titleText: titleLabel
    readonly property alias artistText: artistLabel
    readonly property alias albumText: albumLabel
    readonly property alias lyricsList: syncedList
    readonly property alias lyricsScroll: plainScroll
    readonly property alias errorState: lyricsError
    readonly property alias emptyState: lyricsEmpty
    readonly property alias loadingState: lyricsLoading
    readonly property alias closeButton: closeButton
    readonly property alias visualizer: backgroundVisualizer
    readonly property alias modeRepeater: modeRepeater
    readonly property alias playPauseButton: playPauseButton
    readonly property alias previousButton: previousButton
    readonly property alias nextButton: nextButton
    readonly property alias progressSlider: progressSlider
    readonly property alias positionLabel: positionLabel
    readonly property alias durationLabel: durationLabel

    signal closeRequested()

    anchors.fill: parent
    focus: true

    EqualizerPlayback {
        id: playbackProjection
        controller: root.controller
    }

    EqualizerModel {
        id: fallbackModel
        client: root.client
    }

    function focusInitial() {
        root.forceActiveFocus();
    }

    function seekToLine(index) {
        const lines = root.effectivePlayback.lyricLines;
        if (index < 0 || index >= lines.length) return;
        const timestamp = root.effectivePlayback.lyricLineTimestamp(lines[index]);
        if (timestamp >= 0) root.effectivePlayback.seekTo(timestamp);
    }

    function centerActiveLine() {
        if (syncedList.count <= 0 || syncedList.activeFocus) return;
        const active = root.effectivePlayback.activeLyricIndex;
        const index = Math.max(0, Math.min(syncedList.count - 1, active >= 0 ? active : 0));
        syncedList.positionViewAtIndex(index, ListView.Center);
    }

    onVisibleChanged: {
        if (root.visible) {
            root.forceActiveFocus();
            Qt.callLater(root.centerActiveLine);
        }
    }

    Accessible.role: Accessible.Dialog
    Accessible.name: "Full-screen lyrics"
    Accessible.focusable: true

    TabFence {
        scope: root
        active: root.visible
    }

    Keys.onEscapePressed: function(event) {
        root.closeRequested();
        event.accepted = true;
    }

    Rectangle {
        anchors.fill: parent
        color: DesktopTheme.color.background
    }

    DesktopVisualizer {
        id: backgroundVisualizer
        objectName: "lyricsFullscreenVisualizer"
        anchors.fill: parent
        opacity: 0.48
        model: root.effectiveModel
        controller: root.controller
        playback: root.effectivePlayback
        compact: true
        active: root.visible
    }

    Rectangle {
        anchors.fill: parent
        color: Qt.rgba(DesktopTheme.color.background.r, DesktopTheme.color.background.g,
                       DesktopTheme.color.background.b, 0.5)
    }

    // Top bar
    Item {
        id: topBar
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        height: DesktopTheme.scaled(72)

        Column {
            anchors.left: parent.left
            anchors.leftMargin: 28
            anchors.right: modeButtons.left
            anchors.rightMargin: 16
            anchors.verticalCenter: parent.verticalCenter
            spacing: 2

            DesktopText {
                id: titleLabel
                objectName: "lyricsFullscreenTitle"
                width: parent.width
                text: root.effectivePlayback.title.length > 0 ? root.effectivePlayback.title : "Nothing playing"
                heading: true
                typeRole: DesktopTheme.text.subtitle
                color: DesktopTheme.color.foreground
                elide: Text.ElideRight
            }

            DesktopText {
                id: artistLabel
                objectName: "lyricsFullscreenArtist"
                width: parent.width
                text: root.effectivePlayback.artist
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }

            DesktopText {
                id: albumLabel
                objectName: "lyricsFullscreenAlbum"
                width: parent.width
                visible: root.effectivePlayback.album.length > 0
                text: root.effectivePlayback.album
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }
        }

        Row {
            id: modeButtons
            anchors.right: closeButton.left
            anchors.rightMargin: 12
            anchors.verticalCenter: parent.verticalCenter
            spacing: 4

            Repeater {
                id: modeRepeater
                objectName: "lyricsFullscreenModeRepeater"
                model: root.effectiveModel.visualizerModes
                delegate: DesktopButton {
                    readonly property string modeId: String(modelData.value)
                    objectName: "lyricsFullscreenMode-" + modeId
                    text: String(modelData.label)
                    size: "sm"
                    variant: "ghost"
                    twoState: true
                    checked: root.effectiveModel.visualizerMode === modeId
                    onClicked: root.effectiveModel.setVisualizerMode(modeId)
                }
            }
        }

        DesktopButton {
            id: closeButton
            objectName: "lyricsFullscreenCloseButton"
            anchors.right: parent.right
            anchors.rightMargin: 24
            anchors.verticalCenter: parent.verticalCenter
            text: "Exit"
            iconName: "close"
            size: "sm"
            variant: "outline"
            onClicked: root.closeRequested()
        }
    }

    Rectangle {
        id: topDivider
        anchors.top: topBar.bottom
        anchors.left: parent.left
        anchors.right: parent.right
        height: 1
        color: DesktopTheme.color.border
    }

    // Lyrics area
    Item {
        id: lyricsArea
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: topDivider.bottom
        anchors.bottom: transport.top

        Item {
            id: lyricsLoading
            objectName: "lyricsFullscreenLoading"
            anchors.centerIn: parent
            width: 180
            height: 72
            visible: root.effectivePlayback.lyricsState === "loading"
            Column {
                anchors.centerIn: parent
                spacing: 8
                DesktopSpinner {
                    anchors.horizontalCenter: parent.horizontalCenter
                    width: 22
                    height: 22
                }
                DesktopText {
                    anchors.horizontalCenter: parent.horizontalCenter
                    text: "Loading lyrics…"
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                }
            }
        }

        DesktopErrorState {
            id: lyricsError
            objectName: "lyricsFullscreenError"
            anchors.fill: parent
            anchors.margins: 32
            visible: root.effectivePlayback.lyricsState === "error"
            title: "Lyrics unavailable"
            message: root.effectivePlayback.lyricsError
            onRetryRequested: root.effectivePlayback.reloadLyrics()
        }

        DesktopEmptyState {
            id: lyricsEmpty
            objectName: "lyricsFullscreenEmpty"
            anchors.centerIn: parent
            width: Math.min(parent.width - 64, 460)
            visible: root.effectivePlayback.lyricsState !== "loading"
                && root.effectivePlayback.lyricsState !== "error"
                && !root.effectivePlayback.hasLyrics
            iconName: "lyrics"
            title: root.effectivePlayback.instrumental ? "Instrumental" : "No lyrics available"
            description: root.effectivePlayback.instrumental ? "This track has no lyrics."
                : "Lyrics appear here when the current track has them."
        }

        DesktopLyricList {
            id: syncedList
            objectName: "lyricsFullscreenList"
            anchors.fill: parent
            anchors.leftMargin: 24
            anchors.rightMargin: 24
            visible: root.effectivePlayback.lyricsState !== "loading"
                && root.effectivePlayback.lyricsState !== "error"
                && root.effectivePlayback.lyricLines.length > 0
            spacing: 8
            model: root.effectivePlayback.lyricLines
            activeIndex: root.effectivePlayback.activeLyricIndex
            onLineActivated: index => root.seekToLine(index)
            onFocusLost: Qt.callLater(root.centerActiveLine)

            header: Item { width: syncedList.width; height: Math.max(24, syncedList.height / 2 - 60) }
            footer: Item { width: syncedList.width; height: Math.max(24, syncedList.height / 2 - 60) }
            delegate: Item {
                readonly property bool active: index === root.effectivePlayback.activeLyricIndex
                readonly property real timestamp: root.effectivePlayback.lyricLineTimestamp(modelData)
                width: syncedList.width
                height: lineLabel.implicitHeight + 18

                Accessible.role: Accessible.ListItem
                Accessible.name: lineLabel.text
                Accessible.focusable: true
                Accessible.selectable: true
                Accessible.selected: active
                Accessible.onPressAction: root.seekToLine(index)

                DesktopFocusRing { inset: true }

                Rectangle {
                    anchors.centerIn: parent
                    width: parent.active ? Math.min(lineLabel.implicitWidth + 48, parent.width) : 0
                    height: parent.height
                    radius: DesktopTheme.radius.md
                    color: Qt.rgba(DesktopTheme.color.primary.r, DesktopTheme.color.primary.g,
                                   DesktopTheme.color.primary.b, 0.12)
                }

                DesktopText {
                    id: lineLabel
                    objectName: "lyricsFullscreenLine-" + index
                    anchors.centerIn: parent
                    width: Math.min(parent.width - 40, 900)
                    text: root.effectivePlayback.lyricLineText(modelData).length > 0
                        ? root.effectivePlayback.lyricLineText(modelData) : "\u00A0"
                    typeRole: parent.active ? DesktopTheme.text.title : DesktopTheme.text.subtitle
                    fontWeight: parent.active ? 600 : 500
                    color: parent.active ? DesktopTheme.color.foreground
                        : (index < root.effectivePlayback.activeLyricIndex
                            ? DesktopTheme.color.mutedForeground : DesktopTheme.color.mutedForeground)
                    opacity: parent.active ? 1.0 : (index < root.effectivePlayback.activeLyricIndex ? 0.55 : 0.35)
                    horizontalAlignment: Text.AlignHCenter
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }

                MouseArea {
                    anchors.fill: parent
                    enabled: parent.timestamp >= 0
                    cursorShape: enabled ? Qt.PointingHandCursor : Qt.ArrowCursor
                    onClicked: root.seekToLine(index)
                }
            }
            Connections {
                target: root.effectivePlayback
                ignoreUnknownSignals: true
                function onActiveLyricIndexChanged() { Qt.callLater(root.centerActiveLine) }
                function onLyricLinesChanged() { Qt.callLater(root.centerActiveLine) }
            }
        }

        DesktopScrollArea {
            id: plainScroll
            objectName: "lyricsFullscreenPlainScroll"
            anchors.fill: parent
            visible: root.effectivePlayback.lyricsState !== "loading"
                && root.effectivePlayback.lyricsState !== "error"
                && root.effectivePlayback.lyricLines.length === 0
                && root.effectivePlayback.plainLyrics.trim().length > 0
            readable: true
            Accessible.role: Accessible.StaticText
            Accessible.name: root.effectivePlayback.plainLyrics

            DesktopFocusRing {
                parent: plainScroll
                control: plainScroll
                inset: true
            }

            Item {
                width: plainScroll.availableWidth
                implicitHeight: Math.max(plainScroll.availableHeight, plainText.implicitHeight + 64)

                DesktopText {
                    id: plainText
                    objectName: "lyricsFullscreenPlainText"
                    anchors.centerIn: parent
                    width: Math.min(parent.width - 96, 720)
                    text: root.effectivePlayback.plainLyrics
                    typeRole: DesktopTheme.text.subtitle
                    color: DesktopTheme.color.foreground
                    horizontalAlignment: Text.AlignHCenter
                    wrapMode: Text.WordWrap
                    elide: Text.ElideNone
                }
            }
        }
    }

    // Transport
    Rectangle {
        id: transport
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        height: DesktopTheme.scaled(112)
        color: Qt.rgba(DesktopTheme.color.background.r, DesktopTheme.color.background.g,
                       DesktopTheme.color.background.b, 0.35)

        Rectangle {
            anchors.left: parent.left
            anchors.right: parent.right
            anchors.top: parent.top
            height: 1
            color: DesktopTheme.color.border
        }

        Column {
            anchors.centerIn: parent
            width: Math.min(parent.width - 48, 760)
            spacing: 12

            Row {
                width: parent.width
                spacing: 10

                DesktopText {
                    id: positionLabel
                    objectName: "lyricsFullscreenPosition"
                    width: DesktopTheme.scaled(44)
                    text: root.effectivePlayback.formatTime(root.effectivePlayback.position)
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    horizontalAlignment: Text.AlignRight
                    anchors.verticalCenter: parent.verticalCenter
                }

                DesktopSlider {
                    id: progressSlider
                    objectName: "lyricsFullscreenProgress"
                    accessibleName: "Position"
                    valueText: root.effectivePlayback.formatTime(root.effectivePlayback.position) + " of " + root.effectivePlayback.formatTime(root.effectivePlayback.duration)
                    width: Math.max(80, parent.width - 30 - DesktopTheme.scaled(88))
                    height: 22
                    from: 0
                    to: root.effectivePlayback.duration > 0 ? root.effectivePlayback.duration : 1
                    value: Math.max(0, Math.min(root.effectivePlayback.duration > 0 ? root.effectivePlayback.duration : 1,
                        root.effectivePlayback.position))
                    stepSize: 0.1
                    enabled: root.effectivePlayback.hasTrack && root.effectivePlayback.duration > 0
                    onCommitted: function(value) { root.effectivePlayback.seekTo(value) }
                    anchors.verticalCenter: parent.verticalCenter
                }

                DesktopText {
                    id: durationLabel
                    objectName: "lyricsFullscreenDuration"
                    width: DesktopTheme.scaled(44)
                    text: root.effectivePlayback.formatTime(root.effectivePlayback.duration)
                    typeRole: DesktopTheme.text.caption
                    color: DesktopTheme.color.mutedForeground
                    anchors.verticalCenter: parent.verticalCenter
                }
            }

            Row {
                anchors.horizontalCenter: parent.horizontalCenter
                spacing: 10

                DesktopIconButton {
                    id: previousButton
                    objectName: "lyricsFullscreenPrevious"
                    iconName: "previous"
                    tooltip: "Previous"
                    size: "iconSm"
                    variant: "ghost"
                    enabled: root.effectivePlayback.hasTrack
                    onClicked: root.effectivePlayback.playPrevious()
                }

                DesktopButton {
                    id: playPauseButton
                    objectName: "lyricsFullscreenPlayPause"
                    text: root.effectivePlayback.playing ? "Pause" : "Play"
                    iconOnly: true
                    iconName: root.effectivePlayback.playing ? "pause" : "play"
                    variant: "primary"
                    size: "iconLg"
                    enabled: root.effectivePlayback.hasTrack
                    onClicked: root.effectivePlayback.togglePlayPause()
                }

                DesktopIconButton {
                    id: nextButton
                    objectName: "lyricsFullscreenNext"
                    iconName: "next"
                    tooltip: "Next"
                    size: "iconSm"
                    variant: "ghost"
                    enabled: root.effectivePlayback.hasTrack
                    onClicked: root.effectivePlayback.playNext()
                }
            }
        }
    }
}
