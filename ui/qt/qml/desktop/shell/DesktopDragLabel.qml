import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** What goes with the pointer while songs are dragged. Qt Quick tells the places below it where it is. */
Rectangle {
    id: root
    objectName: "desktopDragLabel"
    /** From the pointer, which would cover the label. */
    readonly property int offset: 14
    readonly property point place: root.parent.mapFromItem(null, DesktopSongDrag.position.x, DesktopSongDrag.position.y)

    x: root.place.x + root.offset
    y: root.place.y + root.offset + DesktopSongDrag.nudge
    width: Math.min(280, content.implicitWidth + 20)
    height: DesktopTheme.scaled(32)
    visible: DesktopSongDrag.active
    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.primary

    Drag.active: DesktopSongDrag.active
    Drag.keys: ["songs"]
    Drag.hotSpot: Qt.point(-root.offset, -root.offset)

    Component.onCompleted: DesktopSongDrag.label = root
    Component.onDestruction: {
        if (DesktopSongDrag.label !== root) return;
        DesktopSongDrag.end();
        DesktopSongDrag.label = null;
    }

    Shortcut {
        sequence: "Escape"
        enabled: DesktopSongDrag.active
        onActivated: DesktopSongDrag.cancel()
    }

    Row {
        id: content
        x: 10
        anchors.verticalCenter: parent.verticalCenter
        spacing: 6

        DesktopIcon {
            id: icon
            anchors.verticalCenter: parent.verticalCenter
            name: "music"
            size: 14
            color: DesktopTheme.color.primaryForeground
        }

        DesktopText {
            objectName: "desktopDragLabelText"
            anchors.verticalCenter: parent.verticalCenter
            width: Math.min(implicitWidth, 280 - 20 - icon.width - content.spacing)
            text: DesktopSongDrag.text
            typeRole: DesktopTheme.text.bodySm
            fontWeight: DesktopTheme.font.weightMedium
            color: DesktopTheme.color.primaryForeground
        }
    }
}
