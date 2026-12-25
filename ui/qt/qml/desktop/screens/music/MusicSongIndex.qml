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

    /** Made when the pointer first comes. */
    readonly property Item playButton: playLoader.item
    readonly property bool offersPlay: !root.playing && root.available
        && (root.pointed || (root.playButton !== null && root.playButton.hovered))

    signal playRequested()

    onOffersPlayChanged: if (root.offersPlay) playLoader.active = true

    DesktopText {
        objectName: "musicSongNumber"
        visible: !root.playing && !root.offersPlay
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

    Loader {
        id: playLoader
        anchors.right: parent.right
        anchors.verticalCenter: parent.verticalCenter
        active: false
        visible: root.offersPlay
        sourceComponent: DesktopIconButton {
            objectName: "musicSongPlay"
            iconName: "play"
            tooltip: "Play " + root.songTitle
            size: "iconXs"
            variant: "ghost"
            activeFocusOnTab: false
            onClicked: root.playRequested()
        }
    }
}
