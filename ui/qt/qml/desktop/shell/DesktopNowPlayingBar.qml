import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Bottom now-playing bar bound to the shared PlaybackQueue, MusicEngine and VideoPlaybackEngine
 * through DesktopPlaybackState. Queue, lyrics and fullscreen buttons emit signals for the shell.
 */
Rectangle {
    id: root
    property var controller: null

    readonly property alias playbackState: playback
    property alias playPauseButton: playPauseButton
    property alias previousButton: previousButton
    property alias nextButton: nextButton
    property alias progressSlider: progressSlider
    property alias volumeSlider: volumeSlider
    property alias titleText: titleLabel
    property alias artistText: artistLabel
    property alias positionLabel: positionLabelItem
    property alias durationLabel: durationLabelItem
    property alias artworkImage: artwork
    property alias queueButton: queueButton
    property alias lyricsButton: lyricsButton
    property alias fullscreenButton: fullscreenButton
    property alias volumeButton: volumeButton
    property alias contextButton: contextButton

    signal queueRequested()
    signal lyricsRequested()
    signal fullscreenRequested()
    signal contextToggleRequested()

    implicitHeight: DesktopTheme.layout.nowPlayingBarHeight
    height: implicitHeight
    color: DesktopTheme.color.card
    border.color: DesktopTheme.color.border
    border.width: 0

    Rectangle {
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        height: 1
        color: DesktopTheme.color.border
    }

    DesktopPlaybackState {
        id: playback
        controller: root.controller
    }

    function togglePlayPause() { playback.togglePlayPause() }
    function playPrevious() { playback.playPrevious() }
    function playNext() { playback.playNext() }
    function seekTo(seconds) { playback.seekTo(seconds) }
    function setVolume(level) { playback.setVolume(level) }
    function toggleMute() { playback.toggleMute() }

    RowLayout {
        anchors.fill: parent
        anchors.leftMargin: 16
        anchors.rightMargin: 16
        anchors.topMargin: 8
        anchors.bottomMargin: 8
        spacing: 16

        Item {
            Layout.preferredWidth: 300
            Layout.minimumWidth: 190
            Layout.fillWidth: true
            Layout.maximumWidth: 380
            Layout.fillHeight: true

            Row {
                anchors.verticalCenter: parent.verticalCenter
                width: parent.width
                spacing: 10

                DesktopArtwork {
                    id: artwork
                    objectName: "nowPlayingArtwork"
                    width: 48
                    height: 48
                    source: playback.artworkSource
                    iconName: playback.videoActive ? "movies" : "music"
                }

                Column {
                    width: Math.max(0, parent.width - artwork.width - 10)
                    anchors.verticalCenter: parent.verticalCenter
                    spacing: 2

                    DesktopText {
                        id: titleLabel
                        objectName: "nowPlayingTitle"
                        width: parent.width
                        text: playback.title.length > 0 ? playback.title : "Nothing playing"
                        typeRole: DesktopTheme.text.bodySm
                        font.weight: 500
                        color: playback.title.length > 0 ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
                        elide: Text.ElideRight
                    }

                    DesktopText {
                        id: artistLabel
                        objectName: "nowPlayingArtist"
                        width: parent.width
                        text: playback.artist.length > 0 ? playback.artist
                            : (playback.hasTrack ? "" : "Pick something to play")
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        elide: Text.ElideRight
                    }
                }
            }
        }

        Item {
            Layout.fillWidth: true
            Layout.minimumWidth: 220
            Layout.preferredWidth: 520
            Layout.maximumWidth: 640
            Layout.fillHeight: true

            Column {
                anchors.centerIn: parent
                width: parent.width
                spacing: 2

                Row {
                    anchors.horizontalCenter: parent.horizontalCenter
                    spacing: 2

                    DesktopIconButton {
                        id: previousButton
                        objectName: "desktopPreviousButton"
                        iconName: "previous"
                        tooltip: "Previous"
                        size: "iconSm"
                        enabled: playback.hasTrack && !playback.videoActive
                        onClicked: root.playPrevious()
                    }

                    DesktopButton {
                        id: playPauseButton
                        objectName: "desktopPlayPauseButton"
                        iconOnly: true
                        iconName: playback.playing ? "pause" : "play"
                        variant: "secondary"
                        size: "iconLg"
                        enabled: playback.hasTrack
                        onClicked: root.togglePlayPause()
                        DesktopTooltip {
                            target: playPauseButton
                            shown: playPauseButton.hovered
                            text: playback.playing ? "Pause" : "Play"
                        }
                    }

                    DesktopIconButton {
                        id: nextButton
                        objectName: "desktopNextButton"
                        iconName: "next"
                        tooltip: "Next"
                        size: "iconSm"
                        enabled: playback.hasTrack && !playback.videoActive
                        onClicked: root.playNext()
                    }
                }

                Row {
                    id: progressRow
                    width: parent.width
                    spacing: 6

                    DesktopText {
                        id: positionLabelItem
                        objectName: "nowPlayingPosition"
                        width: 36
                        text: playback.formatTime(playback.position)
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                        horizontalAlignment: Text.AlignRight
                    }

                    DesktopSlider {
                        id: progressSlider
                        objectName: "nowPlayingProgress"
                        width: Math.max(40, progressRow.width - positionLabelItem.width - durationLabelItem.width - 12)
                        height: 20
                        from: 0
                        to: playback.duration > 0 ? playback.duration : 1
                        value: Math.max(0, Math.min(root.playbackState.duration > 0 ? root.playbackState.duration : 1, playback.position))
                        stepSize: 0.1
                        enabled: playback.hasTrack && playback.duration > 0
                        onCommitted: function(value) { playback.seekTo(value) }
                    }

                    DesktopText {
                        id: durationLabelItem
                        objectName: "nowPlayingDuration"
                        width: 36
                        text: playback.formatTime(playback.duration)
                        typeRole: DesktopTheme.text.caption
                        color: DesktopTheme.color.mutedForeground
                    }
                }
            }
        }

        Item {
            Layout.preferredWidth: 286
            Layout.minimumWidth: 240
            Layout.fillHeight: true

            Row {
            anchors.verticalCenter: parent.verticalCenter
            width: parent.width
            spacing: 4

            DesktopIconButton {
                id: volumeButton
                objectName: "desktopVolumeButton"
                anchors.verticalCenter: parent.verticalCenter
                iconName: playback.muted ? "mute" : "volume"
                tooltip: playback.muted ? "Unmute" : "Mute"
                size: "iconSm"
                onClicked: root.toggleMute()
            }

            DesktopSlider {
                id: volumeSlider
                objectName: "desktopVolumeSlider"
                anchors.verticalCenter: parent.verticalCenter
                width: 68
                height: 20
                from: 0
                to: 1
                stepSize: 0.01
                value: playback.volume
                onCommitted: function(value) { playback.setVolume(value) }
            }

            Item { width: 4; height: 1 }

            DesktopIconButton {
                id: queueButton
                objectName: "desktopQueueButton"
                anchors.verticalCenter: parent.verticalCenter
                iconName: "queue"
                tooltip: "Queue"
                size: "iconSm"
                variant: "ghost"
                onClicked: root.queueRequested()
            }

            DesktopIconButton {
                id: lyricsButton
                objectName: "desktopLyricsButton"
                anchors.verticalCenter: parent.verticalCenter
                iconName: "lyrics"
                tooltip: "Lyrics"
                size: "iconSm"
                variant: "ghost"
                onClicked: root.lyricsRequested()
            }

            DesktopIconButton {
                id: contextButton
                objectName: "desktopContextPanelButton"
                anchors.verticalCenter: parent.verticalCenter
                iconName: "expand"
                tooltip: "Now playing panel"
                size: "iconSm"
                variant: "ghost"
                onClicked: root.contextToggleRequested()
            }

            DesktopIconButton {
                id: fullscreenButton
                objectName: "desktopFullscreenButton"
                anchors.verticalCenter: parent.verticalCenter
                iconName: "fullscreen"
                tooltip: "Full screen"
                size: "iconSm"
                variant: "ghost"
                onClicked: root.fullscreenRequested()
            }
            }
        }
    }
}
