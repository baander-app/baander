import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Tile of a movie collection, franchise or genre: its artwork, name and number of movies. */
DesktopTile {
    id: root
    property var group: ({})
    property string iconName: "movies"
    accessibleName: [root.group.name ? String(root.group.name) : "Untitled", String(root.group.countText || "")].filter(part => part.length > 0).join(", ")

    width: 260
    height: DesktopTheme.scaled(76)
    hoveredSurface: DesktopTheme.color.hover

    Row {
        anchors.fill: parent
        anchors.margins: 10
        spacing: 10

        DesktopArtwork {
            width: 44
            height: 54
            radius: DesktopTheme.radius.sm
            source: root.group.posterUrl ? String(root.group.posterUrl) : ""
            iconName: root.iconName
            iconSize: 18
        }

        Column {
            width: Math.max(0, parent.width - 54)
            anchors.verticalCenter: parent.verticalCenter
            spacing: 2

            DesktopText {
                width: parent.width
                text: root.group.name ? String(root.group.name) : "Untitled"
                typeRole: DesktopTheme.text.bodySm
                fontWeight: 500
                color: DesktopTheme.color.foreground
                elide: Text.ElideRight
            }

            DesktopText {
                width: parent.width
                text: String(root.group.countText || "")
                typeRole: DesktopTheme.text.caption
                color: root.hovered ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }
        }
    }
}
