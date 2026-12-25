import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** One bar of a horizontal bar chart. */
RowLayout {
    id: root
    objectName: "opsBar"
    property string label: ""
    property string valueText: ""
    /** Length of the bar, from 0 to 1. */
    property real fraction: 0
    property color barColor: DesktopTheme.color.chart1
    property real labelWidth: DesktopTheme.scaled(72)

    spacing: 10

    DesktopText {
        Layout.preferredWidth: root.labelWidth
        text: root.label
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
        elide: Text.ElideRight
    }

    Rectangle {
        Layout.fillWidth: true
        implicitHeight: 12
        radius: DesktopTheme.radius.sm
        color: DesktopTheme.color.muted

        Rectangle {
            width: parent.width * Math.max(0, Math.min(1, root.fraction))
            height: parent.height
            radius: parent.radius
            color: root.barColor
        }
    }

    DesktopText {
        Layout.preferredWidth: DesktopTheme.scaled(56)
        horizontalAlignment: Text.AlignRight
        text: root.valueText
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.foreground
    }
}
