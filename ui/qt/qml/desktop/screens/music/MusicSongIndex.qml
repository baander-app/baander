import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The number of a song row, a marker while the song plays, and a play button under the pointer. */
Item {
    id: root
    property string number: ""
    property string songTitle: ""
    property bool available: true
    property bool playing: false
    /** Whether the pointer is on the row. */
    property bool pointed: false

    readonly property alias playButton: playButton

    signal playRequested()

    DesktopText {
        objectName: "musicSongNumber"
        visible: !root.playing && !playButton.visible
        anchors.right: parent.right
        anchors.rightMargin: 8
        anchors.verticalCenter: parent.verticalCenter
        text: root.number
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
    }

    DesktopIcon {
        objectName: "musicPlayingMark"
        visible: root.playing
        anchors.right: parent.right
        anchors.rightMargin: 8
        anchors.verticalCenter: parent.verticalCenter
        name: "play"
        size: 10
        filled: true
        color: DesktopTheme.color.accentText
    }

    DesktopIconButton {
        id: playButton
        objectName: "musicSongPlay"
        visible: !root.playing && root.available && (root.pointed || playButton.hovered)
        anchors.right: parent.right
        anchors.verticalCenter: parent.verticalCenter
        iconName: "play"
        tooltip: "Play " + root.songTitle
        size: "iconXs"
        variant: "ghost"
        activeFocusOnTab: false
        onClicked: root.playRequested()
    }
}
