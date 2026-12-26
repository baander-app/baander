import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme

/**
 * Vertically scrolling container. Declare the page content as children, usually a Column
 * with `width: scrollArea.availableWidth`; it scrolls when its height exceeds the view, and to
 * the control that Tab reaches. `readable` makes one without controls, such as a long text, a Tab stop of its own
 * with a focus ring.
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
    property bool readable: false
    readonly property alias flickableItem: root.contentItem

    activeFocusOnTab: root.readable && root.contentItem.contentHeight > root.height
    Keys.enabled: root.readable
    Keys.onUpPressed: root.moveBy(-DesktopTheme.scaled(48))
    Keys.onDownPressed: root.moveBy(DesktopTheme.scaled(48))

    function moveBy(step) {
        const view = root.contentItem
        view.contentY = Math.max(0, Math.min(view.contentHeight - view.height, view.contentY + step))
    }

    anchors.leftMargin: -root.bleed
    anchors.rightMargin: -root.bleed
    leftPadding: root.bleed
    rightPadding: root.bleed

    // Qt lets the view that it makes clip as well, which would cut the content off at the padding.
    Component.onCompleted: root.contentItem.clip = false

    DesktopFocusRing {
        parent: root
        control: root
        inset: true
    }

    FocusReveal {
        view: root.contentItem
        margin: DesktopTheme.focus.ringOffset + DesktopTheme.focus.ringWidth
    }
}
