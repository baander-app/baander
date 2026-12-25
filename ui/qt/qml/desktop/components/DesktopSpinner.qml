import QtQuick
import Baander.DesktopTheme

/** Small rotating loading indicator; with reduced motion it fades instead. */
Item {
    id: root
    property bool running: true
    property color color: DesktopTheme.color.primary
    /** The ring; the default disappears on a filled button. */
    property color trackColor: DesktopTheme.color.muted

    Accessible.role: Accessible.Animation
    Accessible.name: "Loading"

    implicitWidth: 20
    implicitHeight: 20

    Rectangle {
        objectName: "spinnerGlyph"
        anchors.centerIn: parent
        width: root.width
        height: root.height
        radius: width / 2
        color: "transparent"
        border.width: 2
        border.color: root.trackColor

        Rectangle {
            width: 5
            height: 5
            radius: 2.5
            color: root.color
            anchors.horizontalCenter: parent.horizontalCenter
            anchors.top: parent.top
        }

        RotationAnimator on rotation {
            objectName: "spinnerTurn"
            running: root.running && root.visible && !DesktopTheme.reducedMotion
            loops: Animation.Infinite
            from: 0
            to: 360
            duration: 900
        }

        SequentialAnimation on opacity {
            running: root.running && root.visible && DesktopTheme.reducedMotion
            loops: Animation.Infinite
            NumberAnimation { to: 0.4; duration: 900 }
            NumberAnimation { to: 1; duration: 900 }
        }
    }
}
