import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Tile of a movie collection, franchise or genre: its artwork, name and number of movies. */
DesktopTile {
    id: root
    property var group: ({})
    property string iconName: "movies"

    readonly property int movieCount: Number(root.group.count) || 0

    width: 260
    height: 76
    hoveredSurface: DesktopTheme.color.highlight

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
                text: root.movieCount + (root.movieCount === 1 ? " movie" : " movies")
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.mutedForeground
                elide: Text.ElideRight
            }
        }
    }
}
