import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components
import Baander.Desktop.Screens

/**
 * Bottom now-playing bar bound to the shared PlaybackQueue, MusicEngine and VideoPlaybackEngine
 * through DesktopPlaybackState. The centre display holds the footer's recessed well; queue,
 * lyrics, context and fullscreen buttons sit beside the volume control. A radio station has its state
 * and a Stop button in place of the position. A book or an episode has a transport and a display of its own,
 * and speed, chapters and the sleep timer in place of the lyrics.
 */
Rectangle {
    id: root
    Accessible.role: Accessible.Pane
    Accessible.name: "Now playing"

    property var controller: null
    property var client: null
    /** PartyPresence of the shell. */
    property var partyPresence: null
    /** The tab the context panel shows, or empty while the panel is closed. */
    property string openTab: ""
    /** Too narrow for every button: the panel button stands for those that open one of the panel's tabs. */
    readonly property bool compact: root.width > 0 && root.width < DesktopTheme.scaled(960)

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
    property alias inviteButton: inviteButton
    property alias partyChip: partyChip
    readonly property Item spokenTransport: spokenTransport.item
    readonly property Item spokenDisplay: spokenDisplay.item
    readonly property Item spokenTools: spokenTools.item
    /** What the client core says of the book or the episode that is open. */
    property var spoken: spokenWatch.state || ({})
    /** The episode whose file the server gets, in place of an item that is open. */
    readonly property var getting: root.spoken.getting || null

    signal queueRequested()
    signal lyricsRequested()
    signal fullscreenRequested()
    signal contextToggleRequested()
    signal partyRequested(string partyId)
    signal equalizerRequested()

    implicitHeight: DesktopTheme.scaled(DesktopTheme.layout.nowPlayingBarHeight)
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

    ClientWatch {
        id: spokenWatch
        client: root.client
        name: "spoken"
        active: playback.spoken && root.client !== null
    }

    ClientActions { id: actions; client: root.client }

    Connections {
        target: playback.session
        // An open menu shows the reason itself.
        function onFailed(message) {
            if (destinationMenu.menu.opened) return
            if (!playback.session.overridable) return DesktopToasts.error(message)
            DesktopToasts.refused({ error: message, code: "" }, "Play here anyway", () => playback.session.playHereAnyway())
        }
    }

    Connections {
        target: playback.party
        function onMessage(text, kind) { DesktopToasts.show(text, kind) }
        function onRefused(reason, message) { DesktopToasts.error(message) }
    }

    /**
     * The position as the bar shows it. It follows once a pixel is reached, and stands still below a film, because each
     * change has the whole window drawn again and the player tells its position ten times a second. The keys step from it,
     * so it is exact while they can.
     */
    property real shownPosition: 0

    function followPosition() {
        if (!root.enabled) return
        const pixel = playback.duration / Math.max(1, progressSlider.width * Screen.devicePixelRatio)
        const isExact = progressSlider.control.activeFocus || playback.position === 0
        if (isExact || Math.abs(playback.position - root.shownPosition) >= pixel) root.shownPosition = playback.position
    }

    onEnabledChanged: root.followPosition()
    Component.onCompleted: root.followPosition()

    Connections {
        target: playback
        function onPositionChanged() { root.followPosition() }
        function onDurationChanged() { root.followPosition() }
    }

    Connections {
        target: progressSlider.control
        function onActiveFocusChanged() { root.followPosition() }
    }

    function sleep(minutes) {
        if (minutes > 0) actions.call("spoken.sleepAfter", { minutes: minutes })
        else actions.call(minutes < 0 ? "spoken.sleepAtChapterEnd" : "spoken.stayAwake")
    }

    function togglePlayPause() { playback.togglePlayPause() }
    function playPrevious() { playback.playPrevious() }
    function playNext() { playback.playNext() }
    function seekTo(seconds) { playback.seekTo(seconds) }
    function setVolume(level) { playback.setVolume(level) }
    function toggleMute() { playback.toggleMute() }

    /** The song that plays here, its position and the songs after it, as `party.start` takes them. */
    function songsForParty() {
        const song = track => ({ type: "song", id: String(track.publicId || track.songId || "") })
        const next = playback.currentIndex < 0 ? [] : playback.queueTracks.slice(playback.currentIndex + 1)
        return {
            current: song(playback.track),
            position: playback.position,
            queue: next.map(song).filter(item => item.id.length > 0)
        }
    }

    Item {
        anchors.horizontalCenter: parent.horizontalCenter
        // A book has more buttons, and two times beside its slider.
        width: Math.min(parent.width, playback.spoken ? 1400 : 1216)
        height: parent.height

        RowLayout {
            anchors.fill: parent
            anchors.topMargin: 6
            anchors.bottomMargin: 8
            anchors.leftMargin: root.compact ? 12 : 24
            anchors.rightMargin: root.compact ? 12 : 24
            spacing: root.compact ? 12 : 24

            Loader {
                id: spokenTransport
                Layout.alignment: Qt.AlignVCenter
                active: playback.spoken
                visible: active
                sourceComponent: DesktopSpokenTransport {
                    playback: root.playbackState
                    spoken: root.spoken
                    onSkipBackRequested: actions.call("spoken.skipBack")
                    onSkipForwardRequested: actions.call("spoken.skipForward")
                }
            }

            Row {
                visible: !playback.spoken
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
                    variant: "ghost"
                    twoState: true
                    checked: playback.shuffle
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
                    text: playback.playing ? "Pause" : "Play"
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
                    variant: "ghost"
                    twoState: true
                    checked: playback.repeat !== "off"
                    enabled: !playback.videoActive && !playback.remoteVideo && !playback.radio
                    onClicked: playback.toggleRepeat()
                }
            }

            Rectangle {
                id: well
                Layout.fillWidth: true
                Layout.minimumWidth: root.compact ? 180 : 260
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
                        visible: well.width >= (playback.spoken ? 400 : 260)
                        Layout.preferredWidth: 48
                        Layout.preferredHeight: 48
                        Layout.alignment: Qt.AlignVCenter
                        source: playback.artworkSource
                        iconName: playback.artworkIcon
                        iconSize: 18
                    }

                    Loader {
                        id: spokenDisplay
                        Layout.fillWidth: true
                        Layout.alignment: Qt.AlignVCenter
                        active: playback.spoken
                        visible: active
                        sourceComponent: DesktopSpokenDisplay {
                            playback: root.playbackState
                            // The menu of a narrow bar has the same entry.
                            canReturnToMusic: root.spoken.canReturnToMusic === true && root.spokenTools !== null && !root.spokenTools.collapsed
                            getting: root.getting
                            enabled: root.enabled
                            onMusicRequested: actions.call("spoken.returnToMusic")
                            onTryAgainRequested: actions.call("podcasts.tryAgain")
                            onCancelRequested: actions.call("spoken.stopGetting")
                        }
                    }

                    ColumnLayout {
                        visible: !playback.spoken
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
                                Layout.preferredWidth: playback.recovering ? implicitWidth : DesktopTheme.scaled(42)
                                text: playback.recovering ? "Reconnecting…" : playback.formatTime(playback.position)
                                typeRole: DesktopTheme.text.timecode
                                color: DesktopTheme.color.mutedForeground
                                horizontalAlignment: Text.AlignRight
                            }

                            DesktopSlider {
                                id: progressSlider
                                objectName: "nowPlayingProgress"
                                accessibleName: "Position"
                                valueText: playback.formatTime(playback.position) + " of " + playback.formatTime(playback.duration)
                                Layout.fillWidth: true
                                Layout.preferredHeight: 18
                                from: 0
                                to: playback.duration > 0 ? playback.duration : 1
                                value: Math.max(0, Math.min(root.playbackState.duration > 0 ? root.playbackState.duration : 1, root.shownPosition))
                                stepSize: 0.1
                                enabled: playback.hasTrack && playback.duration > 0
                                onCommitted: function(value) { playback.seekTo(value) }
                            }

                            DesktopText {
                                id: durationLabelItem
                                objectName: "nowPlayingDuration"
                                Layout.preferredWidth: DesktopTheme.scaled(42)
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
                    accessibleName: "Volume"
                    valueText: Math.round(playback.volume * 100) + " percent"
                    anchors.verticalCenter: parent.verticalCenter
                    width: root.compact ? 56 : 80
                    height: 20
                    from: 0
                    to: 1
                    stepSize: 0.01
                    value: playback.volume
                    onCommitted: function(value) { playback.setVolume(value) }
                }

                Loader {
                    id: spokenTools
                    anchors.verticalCenter: parent.verticalCenter
                    active: playback.spoken && root.getting === null
                    visible: active
                    sourceComponent: DesktopSpokenTools {
                        playback: root.playbackState
                        spoken: root.spoken
                        // Three buttons more would take the room that the slider and the times need.
                        collapsed: root.width < DesktopTheme.scaled(root.compact ? 860 : 1060)
                        onRateChosen: rate => actions.call("spoken.setRate", { rate: rate })
                        onChapterChosen: index => actions.call("spoken.playChapter", { chapter: index })
                        onSleepChosen: minutes => root.sleep(minutes)
                        onMusicRequested: actions.call("spoken.returnToMusic")
                    }
                }

                DesktopIconButton {
                    id: equalizerButton
                    objectName: "desktopEqualizerButton"
                    // The narrow bar has no room; the output menu leads to the equalizer at every width.
                    visible: !root.compact
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "equalizer"
                    tooltip: "Equalizer"
                    size: "icon"
                    variant: "ghost"
                    onClicked: root.equalizerRequested()
                }

                Item { width: 4; height: 1 }

                PartyChip {
                    id: partyChip
                    anchors.verticalCenter: parent.verticalCenter
                    party: root.partyPresence && !root.partyPresence.onScreen ? root.partyPresence.current : null
                    onClicked: root.partyRequested(partyChip.party.publicId)
                }

                PartyInviteButton {
                    id: inviteButton
                    anchors.verticalCenter: parent.verticalCenter
                    client: root.client
                    controller: root.controller
                    offered: playback.party !== null && playback.party.sessionId === "" && playback.trackId.length > 0
                        && !playback.remote && !playback.videoActive && !playback.radio
                    readPlayback: root.songsForParty
                    onEntered: partyId => root.partyRequested(partyId)
                    onRefused: answer => DesktopToasts.refused(answer)
                }

                DesktopPlaybackDestinationMenu {
                    id: destinationMenu
                    objectName: "desktopDestinationButton"
                    anchors.verticalCenter: parent.verticalCenter
                    size: "icon"
                    variant: "ghost"
                    checked: playback.remote
                    // It opens a menu, and its tooltip says where playback is.
                    twoState: false
                    session: playback.session
                    offersEqualizer: true
                    onEqualizerRequested: root.equalizerRequested()
                }

                DesktopIconButton {
                    id: queueButton
                    objectName: "desktopQueueButton"
                    visible: !root.compact
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "queue"
                    tooltip: "Queue"
                    size: "icon"
                    variant: "ghost"
                    twoState: true
                    checked: root.openTab === "queue"
                    onClicked: root.queueRequested()
                }

                DesktopIconButton {
                    id: lyricsButton
                    objectName: "desktopLyricsButton"
                    visible: !root.compact && !playback.spoken
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "lyrics"
                    tooltip: "Lyrics"
                    size: "icon"
                    variant: "ghost"
                    twoState: true
                    checked: root.openTab === "lyrics"
                    onClicked: root.lyricsRequested()
                }

                DesktopIconButton {
                    id: contextButton
                    objectName: "desktopContextPanelButton"
                    anchors.verticalCenter: parent.verticalCenter
                    iconName: "panel-right"
                    tooltip: "Now playing panel"
                    size: "icon"
                    variant: "ghost"
                    twoState: true
                    checked: root.openTab === "nowPlaying" || root.openTab === "details"
                        || (root.compact && root.openTab.length > 0)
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
