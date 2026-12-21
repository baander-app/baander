import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Dashboard/admin stat card with a label, large value and optional subtext. */
Rectangle {
    id: root

    property string label: ""
    property string value: "—"
    property string sub: ""
    property string accent: "default"
    readonly property alias valueText: valueLabel

    function accentColor() {
        switch (root.accent) {
        case "success": return DesktopTheme.color.success
        case "warning": return DesktopTheme.color.warning
        case "danger": return DesktopTheme.color.destructive
        case "info": return DesktopTheme.color.info
        default: return DesktopTheme.color.foreground
        }
    }

    implicitHeight: Math.max(92, cardColumn.implicitHeight + 28)
    height: implicitHeight
    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.border

    Column {
        id: cardColumn
        anchors.fill: parent
        anchors.margins: 14
        spacing: 4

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
            typeRole: DesktopTheme.text.title
            fontWeight: 600
            color: root.accentColor()
            elide: Text.ElideRight
        }

        DesktopText {
            width: parent.width
            visible: root.sub.length > 0
            text: root.sub
            typeRole: DesktopTheme.text.caption
            color: DesktopTheme.color.mutedForeground
            elide: Text.ElideRight
        }
    }
}
