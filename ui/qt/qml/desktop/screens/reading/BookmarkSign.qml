import QtQuick
import QtQuick.Shapes
import Baander.DesktopTheme

/** The ribbon that hangs from the upper edge of a bookmarked page. It has an edge of its own, because a page has any colour. */
Shape {
    id: root
    /** How far the ends reach below the notch. */
    readonly property real notch: root.width * 0.4

    width: 20
    height: 32

    ShapePath {
        strokeColor: DesktopTheme.color.background
        strokeWidth: 2
        fillColor: DesktopTheme.color.primary
        joinStyle: ShapePath.MiterJoin

        startX: 1
        startY: 0
        PathLine { x: root.width - 1; y: 0 }
        PathLine { x: root.width - 1; y: root.height - 2 }
        PathLine { x: root.width / 2; y: root.height - 2 - root.notch }
        PathLine { x: 1; y: root.height - 2 }
        PathLine { x: 1; y: 0 }
    }
}
