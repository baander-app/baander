import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * Vertically scrolling container. Declare the page content as children, usually a Column
 * with `width: scrollArea.availableWidth`; it scrolls when its height exceeds the view, and to
 * the control that Tab reaches.
 */
ScrollView {
    id: root
    clip: true
    contentWidth: availableWidth
    ScrollBar.horizontal.policy: ScrollBar.AlwaysOff
    ScrollBar.vertical.policy: ScrollBar.AsNeeded

    readonly property alias flickableItem: root.contentItem

    FocusReveal {
        view: root.contentItem
        margin: DesktopTheme.focus.ringOffset + DesktopTheme.focus.ringWidth
    }
}
