import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Compact labelled value used in details panels and summary cards. */
Item {
    id: root

    property string label: ""
    property string value: ""
    property bool mono: false
    property color valueColor: DesktopTheme.color.foreground
    readonly property alias valueText: valueLabel

    implicitHeight: column.implicitHeight
    height: implicitHeight

    Column {
        id: column
        width: parent.width
        spacing: 2

        DesktopText {
            width: parent.width
            text: root.label
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }

        DesktopText {
            id: valueLabel
            width: parent.width
            text: root.value
            typeRole: DesktopTheme.text.bodySm
            color: root.valueColor
            font.family: root.mono ? DesktopTheme.font.mono : DesktopTheme.font.ui
            wrapMode: Text.WrapAnywhere
            elide: Text.ElideNone
        }
    }
}
