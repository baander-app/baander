import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The speed that all episodes of a show play at, or the member's default one, behind a button that says it. */
DesktopButton {
    id: root
    /** Null for the default speed. */
    property var speed: null
    property real defaultSpeed: 1

    readonly property real shown: root.speed === null ? root.defaultSpeed : root.speed
    readonly property alias panel: panel
    readonly property alias control: control
    readonly property alias resetButton: resetButton

    /** With null the show takes the default speed again. */
    signal chosen(var speed)

    objectName: "showSpeed"
    text: "Speed: " + control.format(root.shown)
    iconName: "speed"
    variant: "ghost"
    Accessible.expandable: true
    Accessible.expanded: panel.opened
    onClicked: panel.opened ? panel.close() : panel.open()

    DesktopPopup {
        id: panel
        objectName: "showSpeedPanel"
        accessibleName: "Speed of this show"
        y: root.height + 8
        width: 340
        margins: 8
        padding: 16
        focus: true
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.lg
        }

        contentItem: Column {
            spacing: 12

            DesktopText {
                text: "Speed of this show"
                heading: true
                fontWeight: 600
                color: DesktopTheme.color.popoverForeground
            }

            DesktopSpeedControl {
                id: control
                width: parent.width
                accessibleName: "Speed of this show"
                value: root.shown
                onChosen: rate => root.chosen(rate)
            }

            DesktopButton {
                id: resetButton
                objectName: "showSpeedReset"
                visible: root.speed !== null
                text: "Use the default speed, " + control.format(root.defaultSpeed)
                size: "sm"
                variant: "ghost"
                onClicked: root.chosen(null)
            }
        }
    }
}
