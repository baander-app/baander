import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Bottom now-playing bar bound to the shared PlaybackQueue, MusicEngine and VideoPlaybackEngine
 * through DesktopPlaybackState. The centre display holds the footer's recessed well; queue,
 * lyrics, context and fullscreen buttons sit beside the volume control. A radio station has its state
 * and a Stop button in place of the position.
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
    property alias destinationMenu: destinationMenu
    property alias radioStatus: radioStatus
    property alias stopRadioButton: stopRadioButton

    signal queueRequested()
    signal lyricsRequested()
    signal fullscreenRequested()
    signal contextToggleRequested()

    implicitHeight: DesktopTheme.layout.nowPlayingBarHeight
    height: implicitHeight
    color: DesktopTheme.color.card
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

    Connections {
        target: playback.session
        // An open menu shows the reason itself.
        function onFailed(message) { if (!destinationMenu.menu.opened) DesktopToasts.error(message) }
    }

    Connections {
        target: playback.party
        function onMessage(text, kind) { DesktopToasts.show(text, kind) }
        function onRefused(reason, message) { DesktopToasts.error(message) }
        function onPendingStartChanged() {
            const title = String(playback.party.pendingStart.title || "")
            if (title.length > 0) DesktopToasts.show("Leave the party to play " + title + ".", "info")
        }
    }

    function togglePlayPause() { playback.togglePlayPause() }
    function playPrevious() { playback.playPrevious() }
    function playNext() { playback.playNext() }
    function seekTo(seconds) { playback.seekTo(seconds) }
    function setVolume(level) { playback.setVolume(level) }
    function toggleMute() { playback.toggleMute() }

    Item {
        anchors.horizontalCenter: parent.horizontalCenter
        width: Math.min(parent.width, 1216)
        height: parent.height

        RowLayout {
            anchors.fill: parent
            anchors.topMargin: 6
            anchors.bottomMargin: 8
            anchors.leftMargin: 24
            anchors.rightMargin: 24
            spacing: 24

            Row {
                Layout.alignment: Qt.AlignVCenter
                spacing: 8

                DesktopIconButton {
                    id: shuffleButton
                    objectName: "desktopShuffleButton"
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "shuffle"
                    tooltip: playback.shuffle ? "Shuffle: on" : "Shuffle: off"
                    accessibleName: "Shuffle"
                    size: "icon"
                    variant: playback.shuffle ? "secondary" : "ghost"
                    enabled: !playback.videoActive && !playback.remoteVideo && !playback.radio
                    onClicked: playback.toggleShuffle()
                }

                DesktopIconButton {
                    id: previousButton
                    objectName: "desktopPreviousButton"
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "previous"
                    tooltip: "Previous"
                    size: "icon"
                    variant: "ghost"
                    enabled: playback.hasTrack && !playback.videoActive && !playback.remoteVideo && !playback.radio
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
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "next"
                    tooltip: "Next"
                    size: "icon"
                    variant: "ghost"
                    enabled: playback.hasTrack && !playback.videoActive && !playback.remoteVideo && !playback.radio
                    onClicked: root.playNext()
                }

                DesktopIconButton {
                    id: repeatButton
                    objectName: "desktopRepeatButton"
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: playback.repeat === "one" ? "repeat-one" : "repeat"
                    tooltip: playback.repeat === "one" ? "Repeat: this song"
                        : (playback.repeat === "all" ? "Repeat: the queue" : "Repeat: off")
                    accessibleName: "Repeat"
                    size: "icon"
                    variant: playback.repeat !== "off" ? "secondary" : "ghost"
                    enabled: !playback.videoActive && !playback.remoteVideo && !playback.radio
                    onClicked: playback.toggleRepeat()
                }
            }

            Rectangle {
                id: well
                Layout.fillWidth: true
                Layout.minimumWidth: 260
                Layout.maximumWidth: 640
                Layout.fillHeight: true
                radius: DesktopTheme.radius.lg
                color: DesktopTheme.color.muted
                // The well's shallow inset face and faint lower lip use one rounded
                // gradient so the bottom shading cannot seam or spill past the corners.
                gradient: Gradient {
                    GradientStop { position: 0.0; color: Qt.darker(DesktopTheme.color.muted, 1.35) }
                    GradientStop { position: 0.18; color: DesktopTheme.color.muted }
                    GradientStop { position: 0.86; color: DesktopTheme.color.muted }
                    GradientStop { position: 1.0; color: Qt.lighter(DesktopTheme.color.muted, 1.08) }
                }

                RowLayout {
                    anchors.fill: parent
                    anchors.leftMargin: 16
                    anchors.rightMargin: 16
                    anchors.topMargin: 6
                    anchors.bottomMargin: 6
                    spacing: 16

                    DesktopArtwork {
                        id: artwork
                        objectName: "nowPlayingArtwork"
                        Layout.preferredWidth: 48
                        Layout.preferredHeight: 48
                        Layout.alignment: Qt.AlignVCenter
                        source: playback.artworkSource
                        iconName: playback.artworkIcon
                        iconSize: 18
                    }

                    ColumnLayout {
                        Layout.fillWidth: true
                        Layout.alignment: Qt.AlignVCenter
                        spacing: 0

                        DesktopText {
                            id: titleLabel
                            objectName: "nowPlayingTitle"
                            Layout.fillWidth: true
                            text: playback.title.length > 0 ? playback.title : "Nothing playing"
                            typeRole: DesktopTheme.text.bodySm
                            fontWeight: 500
                            color: playback.title.length > 0 ? DesktopTheme.color.foreground : DesktopTheme.color.mutedForeground
                            horizontalAlignment: Text.AlignHCenter
                            elide: Text.ElideRight
                        }

                        DesktopText {
                            id: artistLabel
                            objectName: "nowPlayingArtist"
                            Layout.fillWidth: true
                            text: playback.errorText.length > 0 ? playback.errorText
                                : (playback.artist.length > 0 ? playback.artist
                                : (playback.hasTrack ? "" : "Pick something to play"))
                            typeRole: DesktopTheme.text.caption
                            color: playback.errorText.length > 0 ? DesktopTheme.color.destructive
                                : DesktopTheme.color.mutedForeground
                            horizontalAlignment: Text.AlignHCenter
                            elide: Text.ElideRight
                        }

                        RowLayout {
                            id: progressRow
                            visible: !playback.radio
                            Layout.fillWidth: true
                            Layout.preferredHeight: 18
                            spacing: 12

                            DesktopText {
                                id: positionLabelItem
                                objectName: "nowPlayingPosition"
                                Layout.preferredWidth: playback.recovering ? implicitWidth : 42
                                text: playback.recovering ? "Reconnecting…" : playback.formatTime(playback.position)
                                typeRole: DesktopTheme.text.timecode
                                color: DesktopTheme.color.mutedForeground
                                horizontalAlignment: Text.AlignRight
                            }

                            DesktopSlider {
                                id: progressSlider
                                objectName: "nowPlayingProgress"
                                Layout.fillWidth: true
                                Layout.preferredHeight: 18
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
                                Layout.preferredWidth: 42
                                text: playback.formatTime(playback.duration)
                                typeRole: DesktopTheme.text.timecode
                                color: DesktopTheme.color.mutedForeground
                            }
                        }

                        DesktopText {
                            id: radioStatus
                            objectName: "nowPlayingRadioStatus"
                            visible: playback.radio
                            Layout.fillWidth: true
                            Layout.preferredHeight: 18
                            text: DesktopRadio.statusText
                            typeRole: DesktopTheme.text.label
                            color: DesktopRadio.state === "failed" ? DesktopTheme.color.destructive
                                : (DesktopRadio.state === "playing" ? DesktopTheme.color.accentText
                                : DesktopTheme.color.mutedForeground)
                            horizontalAlignment: Text.AlignHCenter
                        }
                    }

                    DesktopIconButton {
                        id: stopRadioButton
                        objectName: "nowPlayingRadioStop"
                        visible: playback.radio
                        Layout.alignment: Qt.AlignVCenter
                        iconName: "stop"
                        tooltip: "Stop radio"
                        size: "icon"
                        variant: "ghost"
                        onClicked: DesktopRadio.stop()
                    }
                }
            }

            Row {
                Layout.alignment: Qt.AlignVCenter
                spacing: 4

                DesktopIconButton {
                    id: volumeButton
                    objectName: "desktopVolumeButton"
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: playback.muted ? "mute" : "volume"
                    tooltip: playback.muted ? "Unmute" : "Mute"
                    size: "icon"
                    variant: "ghost"
                    onClicked: root.toggleMute()
                }

                DesktopSlider {
                    id: volumeSlider
                    objectName: "desktopVolumeSlider"
                    anchors.verticalCenter: parent.verticalCenter
                    width: 80
                    height: 20
                    from: 0
                    to: 1
                    stepSize: 0.01
                    value: playback.volume
                    onCommitted: function(value) { playback.setVolume(value) }
                }

                Item { width: 4; height: 1 }

                DesktopPlaybackDestinationMenu {
                    id: destinationMenu
                    objectName: "desktopDestinationButton"
                    anchors.verticalCenter: parent.verticalCenter
                    size: "icon"
                    variant: playback.remote ? "secondary" : "ghost"
                    session: playback.session
                }

                DesktopIconButton {
                    id: queueButton
                    objectName: "desktopQueueButton"
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "queue"
                    tooltip: "Queue"
                    size: "icon"
                    variant: "ghost"
                    onClicked: root.queueRequested()
                }

                DesktopIconButton {
                    id: lyricsButton
                    objectName: "desktopLyricsButton"
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "lyrics"
                    tooltip: "Lyrics"
                    size: "icon"
                    variant: "ghost"
                    onClicked: root.lyricsRequested()
                }

                DesktopIconButton {
                    id: contextButton
                    objectName: "desktopContextPanelButton"
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "expand"
                    tooltip: "Now playing panel"
                    size: "icon"
                    variant: "ghost"
                    onClicked: root.contextToggleRequested()
                }

                DesktopIconButton {
                    id: fullscreenButton
                    objectName: "desktopFullscreenButton"
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "fullscreen"
                    tooltip: "Full screen"
                    size: "icon"
                    variant: "ghost"
                    onClicked: root.fullscreenRequested()
                }
            }
        }
    }
}
