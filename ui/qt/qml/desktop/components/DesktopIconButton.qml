import QtQuick
import Baander.DesktopTheme

/** A square icon-only button with an automatic hover tooltip. */
DesktopButton {
    id: root
    property string tooltip: ""
    /** The key that does the same, which the tooltip names. */
    property string shortcut: ""
    property string accessibleName: ""
    /** In a rail of icons the tooltip shows at the keyboard focus too, and beside the button. */
    property bool inRail: false
    iconOnly: true
    text: accessibleName.length > 0 ? accessibleName : tooltip
    Accessible.description: root.tooltip !== root.text ? root.tooltip : root.shortcut

    /** Pressed since the pointer or the focus came: the label would lie on what that has opened. */
    property bool answered: false
    onClicked: root.answered = true
    onActiveFocusChanged: if (root.activeFocus && !hover.hovered) root.answered = false

    HoverHandler {
        id: hover
        onHoveredChanged: root.answered = false
    }

    DesktopTooltip {
        target: root
        beside: root.inRail
        shown: !root.answered && root.tooltip.length > 0 && (hover.hovered || root.inRail && DesktopKeys.showsFocus(root))
        text: root.shortcut.length > 0 ? root.tooltip + " (" + root.shortcut + ")" : root.tooltip
    }
}
