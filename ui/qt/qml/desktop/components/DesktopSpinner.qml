import QtQuick
import Baander.DesktopTheme

/** Small rotating loading indicator. */
Item {
    id: root
    property bool running: true
    property color color: DesktopTheme.color.primary

    implicitWidth: 20
    implicitHeight: 20

    Rectangle {
        anchors.centerIn: parent
        width: root.width
        height: root.height
        radius: width / 2
        color: "transparent"
        border.width: 2
        border.color: DesktopTheme.color.muted

        Rectangle {
            width: 5
            height: 5
            radius: 2.5
            color: root.color
            anchors.horizontalCenter: parent.horizontalCenter
            anchors.top: parent.top
        }

        RotationAnimator on rotation {
            running: root.running && root.visible
            loops: Animation.Infinite
            from: 0
            to: 360
            duration: 900
        }
    }
}
