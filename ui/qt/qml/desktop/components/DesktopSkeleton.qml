import QtQuick
import Baander.DesktopTheme

/** Placeholder block with a subtle pulse while content loads; it holds still with reduced motion. */
Rectangle {
    id: root
    property bool animated: true

    implicitWidth: 120
    implicitHeight: 16
    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.muted
    opacity: 0.65

    SequentialAnimation on opacity {
        running: root.animated && root.visible && !DesktopTheme.reducedMotion
        loops: Animation.Infinite
        NumberAnimation { to: 0.35; duration: DesktopTheme.duration.slow * 3; easing.type: Easing.InOutQuad }
        NumberAnimation { to: 0.75; duration: DesktopTheme.duration.slow * 3; easing.type: Easing.InOutQuad }
    }
}
