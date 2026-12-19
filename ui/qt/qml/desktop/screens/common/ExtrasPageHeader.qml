import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Page heading shared by the desktop extras screens. */
Item {
    id: root
    property string title: ""
    property string subtitle: ""
    property string iconName: ""
    implicitHeight: Math.max(iconBox.height, textColumn.implicitHeight)
    height: implicitHeight

    Row {
        id: row
        width: parent.width
        spacing: 14

        Rectangle {
            id: iconBox
            visible: root.iconName.length > 0
            width: 44
            height: 44
            radius: DesktopTheme.radius.lg
            color: DesktopTheme.color.secondary
            border.width: 1
            border.color: DesktopTheme.color.border
            anchors.verticalCenter: parent.verticalCenter
            DesktopIcon {
                anchors.centerIn: parent
                name: root.iconName
                size: 20
                color: DesktopTheme.color.foreground
            }
        }

        Column {
            id: textColumn
            width: Math.max(0, row.width - (iconBox.visible ? iconBox.width + row.spacing : 0))
            spacing: 4
            anchors.verticalCenter: parent.verticalCenter

            DesktopText {
                width: parent.width
                text: root.title
                typeRole: DesktopTheme.text.title
                color: DesktopTheme.color.foreground
                elide: Text.ElideRight
            }

            DesktopText {
                width: parent.width
                visible: root.subtitle.length > 0
                text: root.subtitle
                typeRole: DesktopTheme.text.bodySm
                color: DesktopTheme.color.mutedForeground
                wrapMode: Text.WordWrap
                elide: Text.ElideNone
            }
        }
    }
}
