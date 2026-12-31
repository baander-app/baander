import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** What can be done with the selected songs of a list. It comes with the second song and lies below the list. */
Rectangle {
    id: root
    objectName: "musicSelectionBar"
    /** A `MusicSongSelection`. */
    required property var selection
    /** The room that the list leaves for it. */
    readonly property real room: root.visible ? root.height + 12 : 0
    readonly property bool compact: root.width < DesktopTheme.scaled(660)

    visible: root.selection.several
    implicitHeight: DesktopTheme.scaled(44)
    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.popover
    border.width: 1
    border.color: DesktopTheme.color.inputBoundary

    onVisibleChanged: {
        if (root.visible) DesktopSelection.bar = root;
        else DesktopKeys.leave(root, null);
    }

    Keys.onEscapePressed: root.selection.rows.clear()

    Accessible.role: Accessible.ToolBar
    Accessible.name: root.selection.text + " selected"

    DesktopAnnouncement { item: root; text: root.selection.text + " selected"; urgent: false }

    /** A word. In a compact bar, which has no room for the words, the `symbol` stands for it. */
    component Action: DesktopButton {
        property string symbol: ""
        size: "sm"
        variant: "ghost"
        iconOnly: root.compact
        iconName: root.compact ? symbol : ""
        anchors.verticalCenter: parent.verticalCenter

        DesktopTooltip {
            target: parent
            shown: root.compact && parent.hovered
            text: parent.text
        }
    }

    DesktopText {
        objectName: "musicSelectionText"
        anchors.left: parent.left
        anchors.leftMargin: 14
        anchors.right: actions.left
        anchors.rightMargin: 8
        anchors.verticalCenter: parent.verticalCenter
        text: root.selection.text
        Accessible.ignored: true
        typeRole: DesktopTheme.text.bodySm
        fontWeight: DesktopTheme.font.weightMedium
        color: DesktopTheme.color.popoverForeground
    }

    Row {
        id: actions
        anchors.right: parent.right
        anchors.rightMargin: 8
        height: parent.height
        spacing: 2

        ArrowGroup {}

        Action {
            objectName: "musicSelectionPlay"
            text: "Play"
            symbol: "play"
            enabled: root.selection.playable
            onClicked: MusicSongActions.play(root.selection, root.selection.songs())
        }

        Action {
            objectName: "musicSelectionQueue"
            text: "Add to queue"
            symbol: "queue"
            enabled: root.selection.playable
            onClicked: MusicSongActions.queue(root.selection, root.selection.songs(), "last")
        }

        Action {
            objectName: "musicSelectionPlaylist"
            text: "Add to playlist"
            symbol: "plus"
            onClicked: root.selection.choosePlaylist()
        }

        Action {
            objectName: "musicSelectionFavorite"
            text: root.selection.favorites ? "Remove from Favorites" : "Favorite"
            symbol: "favorites"
            onClicked: MusicSongActions.setFavorite(root.selection, root.selection.songs(), !root.selection.favorites)
        }

        Action {
            objectName: "musicSelectionRemove"
            visible: root.selection.removable
            text: "Remove"
            symbol: "trash"
            onClicked: root.selection.remove()
        }

        DesktopIconButton {
            objectName: "musicSelectionClear"
            anchors.verticalCenter: parent.verticalCenter
            iconName: "close"
            tooltip: "Clear selection"
            size: "iconSm"
            variant: "ghost"
            onClicked: root.selection.rows.clear()
        }
    }
}
