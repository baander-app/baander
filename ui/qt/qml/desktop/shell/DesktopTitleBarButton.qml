import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Window control: a round button with its sign, in a click target that is larger than the circle.
 * `label` supplies the accessible name and hover tooltip.
 */
Item {
    id: root
    property color dotColor: DesktopTheme.color.mutedForeground
    property color signColor: DesktopTheme.color.background
    property string iconName: ""
    /** The signs fill their squares unevenly; about 7 px of each should show. */
    property int iconSize: 12
    property string label: ""
    readonly property alias tooltip: tooltip
    signal clicked()

    implicitWidth: 28
    implicitHeight: 32
    width: implicitWidth
    height: implicitHeight
    opacity: !root.enabled ? 0.5 : 1

    Accessible.role: Accessible.Button
    Accessible.name: root.label
    Accessible.onPressAction: root.clicked()

    Rectangle {
        anchors.fill: parent
        anchors.margins: 2
        radius: DesktopTheme.radius.md
        color: mouse.pressed ? DesktopTheme.color.pressed : (mouse.containsMouse ? DesktopTheme.color.hover : "transparent")
    }

    Rectangle {
        anchors.centerIn: parent
        width: 16
        height: 16
        radius: 8
        color: root.dotColor
        antialiasing: true

        DesktopIcon {
            anchors.centerIn: parent
            name: root.iconName
            size: root.iconSize
            // 1.5 px at every size.
            strokeWidth: 36 / root.iconSize
            color: root.signColor
        }
    }

    MouseArea {
        id: mouse
        anchors.fill: parent
        hoverEnabled: true
        acceptedButtons: Qt.LeftButton
        cursorShape: root.enabled ? Qt.PointingHandCursor : Qt.ArrowCursor
        onClicked: root.clicked()
    }

    DesktopTooltip {
        id: tooltip
        target: root
        shown: mouse.containsMouse && !mouse.pressed
        text: root.label
    }
}
