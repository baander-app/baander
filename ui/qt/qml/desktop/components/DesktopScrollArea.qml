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

    /**
     * How far the area reaches past its place at both sides, where the content keeps its own place. Cards at the edge
     * need 8 px for their background and focus ring, unless the page's margin is inside the area.
     */
    property real bleed: 0
    readonly property alias flickableItem: root.contentItem

    anchors.leftMargin: -root.bleed
    anchors.rightMargin: -root.bleed
    leftPadding: root.bleed
    rightPadding: root.bleed

    // Qt lets the view that it makes clip as well, which would cut the content off at the padding.
    Component.onCompleted: root.contentItem.clip = false

    FocusReveal {
        view: root.contentItem
        margin: DesktopTheme.focus.ringOffset + DesktopTheme.focus.ringWidth
    }
}
