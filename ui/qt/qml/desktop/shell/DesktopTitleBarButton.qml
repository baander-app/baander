import QtQuick
import Baander.DesktopTheme

/**
 * Web-style window control: a circular dot whose click target is larger than the visible circle.
 * `label` supplies the accessible name and hover tooltip.
 */
Item {
    id: root
    property color dotColor: DesktopTheme.color.mutedForeground
    property string label: ""
    signal clicked()

    implicitWidth: 20
    implicitHeight: 32
    width: implicitWidth
    height: implicitHeight
    opacity: !root.enabled ? 0.5 : (mouse.containsMouse || mouse.pressed ? 0.8 : 1.0)

    Accessible.role: Accessible.Button
    Accessible.name: root.label
    Accessible.onPressAction: root.clicked()

    Rectangle {
        anchors.centerIn: parent
        width: 12
        height: 12
        radius: 6
        color: root.dotColor
        antialiasing: true
    }

    MouseArea {
        id: mouse
        anchors.fill: parent
        hoverEnabled: true
        acceptedButtons: Qt.LeftButton
        cursorShape: root.enabled ? Qt.PointingHandCursor : Qt.ArrowCursor
        onClicked: root.clicked()
    }
}
