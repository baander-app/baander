import QtQuick
import Baander.DesktopTheme

/**
 * A small hover label positioned below its target. Set `shown` from a HoverHandler or
 * MouseArea, or use DesktopIconButton which wires it from hover.
 */
Rectangle {
    id: root
    property string text: ""
    property bool shown: false
    property Item target: parent

    visible: shown && text.length > 0
    z: 10000
    width: label.implicitWidth + 16
    height: label.implicitHeight + 8
    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.popover
    border.color: DesktopTheme.color.border
    border.width: 1
    x: target ? Math.round((target.width - width) / 2) : 0
    y: target ? target.height + 6 : 0

    DesktopText {
        id: label
        anchors.centerIn: parent
        text: root.text
        color: DesktopTheme.color.popoverForeground
        font.family: DesktopTheme.font.ui
        font.pixelSize: DesktopTheme.text.caption.size
        elide: Text.ElideNone
    }
}
