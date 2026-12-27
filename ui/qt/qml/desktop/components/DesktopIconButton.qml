import QtQuick
import Baander.DesktopTheme

/** A square icon-only button with an automatic hover tooltip. */
DesktopButton {
    id: root
    property string tooltip: ""
    /** The key that does the same, which the tooltip names. */
    property string shortcut: ""
    property string accessibleName: ""
    iconOnly: true
    text: accessibleName.length > 0 ? accessibleName : tooltip
    Accessible.description: root.tooltip !== root.text ? root.tooltip : root.shortcut

    /** Clicked since the pointer came: the label would lie on what the click has opened. */
    property bool answered: false
    onClicked: root.answered = true

    HoverHandler {
        id: hover
        onHoveredChanged: root.answered = false
    }

    DesktopTooltip {
        target: root
        shown: hover.hovered && !root.answered && root.tooltip.length > 0
        text: root.shortcut.length > 0 ? root.tooltip + " (" + root.shortcut + ")" : root.tooltip
    }
}
