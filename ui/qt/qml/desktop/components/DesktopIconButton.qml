import QtQuick
import Baander.DesktopTheme

/** A square icon-only button with an automatic hover tooltip. */
DesktopButton {
    id: root
    property string tooltip: ""
    property string accessibleName: ""
    iconOnly: true
    text: accessibleName.length > 0 ? accessibleName : tooltip

    HoverHandler {
        id: hover
    }

    DesktopTooltip {
        target: root
        shown: hover.hovered && root.tooltip.length > 0
        text: root.tooltip
    }
}
