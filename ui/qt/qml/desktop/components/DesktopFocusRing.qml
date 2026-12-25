import QtQuick
import Baander.DesktopTheme

/** The ring around the control that holds the keyboard focus. */
Rectangle {
    id: root
    objectName: "focusRing"
    property Item control: parent
    /** The corner radius of the control. */
    property real controlRadius: DesktopTheme.radius.md

    anchors.fill: parent
    anchors.margins: -DesktopTheme.focus.ringOffset
    z: 1000
    radius: root.controlRadius + DesktopTheme.focus.ringOffset
    color: "transparent"
    border.color: DesktopTheme.focus.ringColor
    border.width: DesktopTheme.focus.ringWidth
    visible: root.control !== null && root.control.activeFocus
}
