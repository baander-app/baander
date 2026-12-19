import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * A small hover label positioned below its target. Set `shown` from a HoverHandler or
 * MouseArea, or use DesktopIconButton which wires it from hover. Implemented as a Popup so
 * labels over clipped regions such as the collapsed sidebar are not cut off.
 */
Popup {
    id: root
    property string text: ""
    property bool shown: false
    property Item target: parent

    readonly property bool active: shown && text.length > 0

    visible: root.active
    modal: false
    focus: false
    // Basic's modeless popup overlay dims the whole window; tooltips must float alone.
    Overlay.modeless: Item {}
    padding: 0
    closePolicy: Popup.NoAutoClose
    width: label.implicitWidth + 16
    height: label.implicitHeight + 8
    x: target ? Math.round((target.width - width) / 2) : 0
    y: target ? target.height + 6 : 0

    background: Rectangle {
        radius: DesktopTheme.radius.md
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
    }

    contentItem: DesktopText {
        id: label
        text: root.text
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.popoverForeground
        elide: Text.ElideNone
    }
}
