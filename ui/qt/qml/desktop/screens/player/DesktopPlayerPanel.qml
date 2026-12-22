import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A card above the player's controls: a title, a close button and content that scrolls. */
FocusScope {
    id: root
    property string title: ""
    property real maximumHeight: 480
    default property alias content: body.data
    readonly property alias closeButton: closeControl
    readonly property int padding: DesktopTheme.space.md

    signal closeRequested()

    width: 416
    height: Math.min(root.maximumHeight, body.y + scroller.y + body.height + root.padding)

    Rectangle {
        anchors.fill: parent
        radius: DesktopTheme.radius.md
        color: DesktopTheme.color.popover
        border.width: 1
        border.color: DesktopTheme.color.border
    }

    // Keeps clicks and the wheel from reaching the player behind the card.
    MouseArea {
        anchors.fill: parent
        hoverEnabled: true
        onWheel: function(wheel) { wheel.accepted = true; }
    }

    DesktopText {
        x: root.padding
        anchors.verticalCenter: closeControl.verticalCenter
        width: closeControl.x - x - DesktopTheme.space.sm
        text: root.title
        typeRole: DesktopTheme.text.subtitle
        color: DesktopTheme.color.popoverForeground
    }

    DesktopIconButton {
        id: closeControl
        objectName: "desktopPlayerPanelClose"
        x: root.width - width - DesktopTheme.space.sm
        y: DesktopTheme.space.sm
        iconName: "close"
        tooltip: "Close panel"
        variant: "ghost"
        size: "iconSm"
        onClicked: root.closeRequested()
    }

    DesktopScrollArea {
        id: scroller
        x: root.padding
        y: closeControl.y + closeControl.height + DesktopTheme.space.sm
        width: root.width - 2 * root.padding
        height: root.height - y - root.padding

        Column {
            id: body
            width: scroller.availableWidth
            spacing: DesktopTheme.space.md
        }
    }
}
