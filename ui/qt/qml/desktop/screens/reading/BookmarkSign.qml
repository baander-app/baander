import QtQuick
import QtQuick.Shapes
import Baander.DesktopTheme

/** The ribbon that hangs from the upper edge of a bookmarked page. It has an edge of its own, because a page has any colour. */
Shape {
    id: root
    /** The sign of a page that has no bookmark yet. It shows on white and on black paper without hiding the page. */
    property bool faint: false
    /** The mouse is on it. */
    property bool lit: false
    /** How far the ends reach below the notch. */
    readonly property real notch: root.width * 0.4

    width: 20
    height: 32

    ShapePath {
        strokeColor: root.faint ? DesktopTheme.color.foreground : DesktopTheme.color.background
        strokeWidth: 2
        fillColor: !root.faint ? DesktopTheme.color.primary
            : root.lit ? Qt.alpha(DesktopTheme.color.primary, 0.6) : Qt.alpha(DesktopTheme.color.background, 0.45)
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
