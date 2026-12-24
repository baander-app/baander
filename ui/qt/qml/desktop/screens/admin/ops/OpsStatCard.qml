import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Dashboard/admin stat card with a label, large value and optional subtext. A card with a `link` is a button that emits
 * `activated()`; an `errorText` takes the place of the subtext and offers a retry.
 */
Rectangle {
    id: root

    property string label: ""
    property string value: "—"
    property string sub: ""
    property string accent: "default"
    /** Draws the border in the accent color. */
    property bool outlined: false
    /** The route the card stands for. */
    property string link: ""
    property string errorText: ""
    readonly property alias valueText: valueLabel

    signal activated()
    signal retryRequested()

    function accentColor() {
        switch (root.accent) {
        case "success": return DesktopTheme.color.success
        case "warning": return DesktopTheme.color.warning
        case "danger": return DesktopTheme.color.destructive
        case "info": return DesktopTheme.color.info
        default: return DesktopTheme.color.foreground
        }
    }

    readonly property color captionColor: cardMouse.containsMouse
        ? DesktopTheme.color.stateMutedForeground : DesktopTheme.color.mutedForeground

    implicitHeight: Math.max(92, cardColumn.implicitHeight + 28)
    height: implicitHeight
    radius: DesktopTheme.radius.lg
    color: cardMouse.containsMouse ? DesktopTheme.color.hover : DesktopTheme.color.card
    border.width: 1
    border.color: root.outlined ? root.accentColor() : DesktopTheme.color.border
    activeFocusOnTab: root.link.length > 0

    Keys.enabled: root.link.length > 0
    Keys.onPressed: event => {
        if (event.key !== Qt.Key_Return && event.key !== Qt.Key_Enter && event.key !== Qt.Key_Space) return
        event.accepted = true
        root.activated()
    }

    MouseArea {
        id: cardMouse
        anchors.fill: parent
        enabled: root.link.length > 0
        hoverEnabled: enabled
        cursorShape: enabled ? Qt.PointingHandCursor : Qt.ArrowCursor
        onClicked: {
            root.forceActiveFocus()
            root.activated()
        }
    }

    Column {
        id: cardColumn
        anchors.fill: parent
        anchors.margins: 14
        spacing: 4

        DesktopText {
            width: parent.width - (linkArrow.visible ? linkArrow.width + 8 : 0)
            text: root.label
            typeRole: DesktopTheme.text.caption
            color: root.captionColor
            elide: Text.ElideRight
        }

        DesktopText {
            id: valueLabel
            width: parent.width
            text: root.value
            typeRole: DesktopTheme.text.title
            fontWeight: 600
            color: root.accentColor()
            elide: Text.ElideRight
        }

        DesktopText {
            readonly property string shown: root.errorText.length > 0 ? root.errorText : root.sub
            width: parent.width
            visible: shown.length > 0
            text: shown
            typeRole: DesktopTheme.text.caption
            color: root.errorText.length === 0 ? root.captionColor
                : (cardMouse.containsMouse ? DesktopTheme.color.stateDestructive : DesktopTheme.color.destructive)
            elide: Text.ElideRight
        }

        DesktopButton {
            visible: root.errorText.length > 0
            text: "Retry"
            size: "sm"
            variant: "ghost"
            onClicked: root.retryRequested()
        }
    }

    DesktopIcon {
        id: linkArrow
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.margins: 14
        visible: root.link.length > 0
        name: "chevron-right"
        size: 14
        tone: "muted"
    }

    Rectangle {
        anchors.fill: parent
        anchors.margins: -DesktopTheme.focus.ringOffset
        z: 1000
        radius: root.radius + DesktopTheme.focus.ringOffset
        color: "transparent"
        border.width: DesktopTheme.focus.ringWidth
        border.color: DesktopTheme.focus.ringColor
        visible: root.activeFocus
    }
}
