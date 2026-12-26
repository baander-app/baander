import QtQuick
import Baander.DesktopTheme

/**
 * The ring around the control that holds the keyboard focus, as `DesktopKeys.showsFocus` tells. A gap parts it from the
 * control, because a filled one can have the colour of the ring.
 */
Rectangle {
    id: root
    objectName: "focusRing"
    property Item control: parent
    /** The corner radius of the control. */
    property real controlRadius: DesktopTheme.radius.md
    /** Lies on the edge of the control instead of around it, for a row whose list clips what is outside. */
    property bool inset: false
    readonly property real reach: root.inset ? 0 : DesktopTheme.focus.ringOffset + DesktopTheme.focus.ringWidth

    anchors.fill: parent
    anchors.margins: -root.reach
    z: 1000
    radius: root.controlRadius + root.reach
    color: "transparent"
    border.color: DesktopTheme.focus.ringColor
    border.width: DesktopTheme.focus.ringWidth
    visible: DesktopKeys.showsFocus(root.control)
}
