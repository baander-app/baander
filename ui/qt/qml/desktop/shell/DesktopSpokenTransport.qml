import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The transport of a book or an episode: the previous and the next chapter at the ends, and the two skips beside play. */
Row {
    id: root
    /** The bar's DesktopPlaybackState, and what the client core says of `spoken`. */
    required property var playback
    required property var spoken

    readonly property alias playPauseButton: playPauseButton
    readonly property bool isLastChapter: root.playback.chapterStart + root.playback.chapterLength >= root.playback.duration

    signal skipBackRequested()
    signal skipForwardRequested()

    spacing: 8

    component SkipButton: DesktopIconButton {
        id: skip
        property int seconds: 0
        property string arrow: ""
        anchors.verticalCenter: parent ? parent.verticalCenter : undefined
        size: "icon"
        variant: "ghost"
        enabled: root.playback.duration > 0

        DesktopIcon {
            anchors.centerIn: parent
            name: skip.arrow
            size: 26
            strokeWidth: 1.5
            color: skip.foregroundColor
        }

        DesktopText {
            anchors.centerIn: parent
            anchors.verticalCenterOffset: 1
            text: String(skip.seconds)
            Accessible.ignored: true
            typeRole: DesktopTheme.text.caption
            fontWeight: DesktopTheme.font.weightSemiBold
            color: skip.foregroundColor
        }
    }

    DesktopIconButton {
        objectName: "spokenPreviousChapter"
        anchors.verticalCenter: parent.verticalCenter
        iconName: "previous"
        tooltip: "Previous chapter"
        size: "icon"
        variant: "ghost"
        enabled: root.playback.duration > 0
        onClicked: root.playback.playPrevious()
    }

    SkipButton {
        objectName: "spokenSkipBack"
        seconds: root.spoken.skipBack || 0
        arrow: "rotate-ccw"
        tooltip: "Back " + seconds + " seconds"
        onClicked: root.skipBackRequested()
    }

    DesktopButton {
        id: playPauseButton
        objectName: "spokenPlayPause"
        text: root.playback.playing ? "Pause" : "Play"
        iconOnly: true
        iconName: root.playback.playing ? "pause" : "play"
        variant: "secondary"
        size: "iconLg"
        onClicked: root.playback.togglePlayPause()

        DesktopTooltip {
            target: playPauseButton
            shown: playPauseButton.hovered
            text: playPauseButton.text
        }
    }

    SkipButton {
        objectName: "spokenSkipForward"
        seconds: root.spoken.skipForward || 0
        arrow: "rotate-cw"
        tooltip: "Forward " + seconds + " seconds"
        onClicked: root.skipForwardRequested()
    }

    DesktopIconButton {
        objectName: "spokenNextChapter"
        anchors.verticalCenter: parent.verticalCenter
        iconName: "next"
        tooltip: "Next chapter"
        size: "icon"
        variant: "ghost"
        enabled: !root.isLastChapter
        onClicked: root.playback.playNext()
    }
}
