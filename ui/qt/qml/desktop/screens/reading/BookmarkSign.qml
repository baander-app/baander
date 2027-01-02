import QtQuick
import QtQuick.Shapes
import Baander.DesktopTheme

/**
 * The ribbon that hangs from the upper edge of a bookmarked page. It has an edge of its own, because a page has any colour.
 * Lines of writing on it say that the bookmark has a note.
 */
Item {
    id: root
    property bool noted: false
    /** Only its outline, on a page that has no bookmark yet. */
    property bool faint: false
    /** The mouse is on it. */
    property bool lit: false
    /** How far the ends reach below the notch. */
    readonly property real notch: root.width * 0.4
    /** As shares of the size on a page. */
    readonly property real across: root.width / 20
    readonly property real down: root.height / 32
    /** From its upper left corner round to it. */
    readonly property var outline: [[1, 0], [root.width - 1, 0], [root.width - 1, root.height - 2], [root.width / 2, root.height - 2 - root.notch], [1, root.height - 2], [1, 0]]
        .map(([x, y]) => Qt.point(x, y))

    width: 20
    height: 32

    // Each layer is a Shape of its own: in one Shape a path whose fill changes is drawn above the others from then on.
    Shape {
        anchors.fill: parent

        ShapePath {
            strokeColor: DesktopTheme.color.background
            strokeWidth: root.faint ? 4 : 2
            fillColor: !root.faint ? DesktopTheme.color.primary : root.lit ? Qt.alpha(DesktopTheme.color.primary, 0.6) : "transparent"
            joinStyle: ShapePath.MiterJoin
            PathPolyline { path: root.outline }
        }
    }

    // The outline lies on a wider line in the other tone, so that one of the two stands out from any paper.
    Shape {
        anchors.fill: parent
        visible: root.faint

        ShapePath {
            strokeColor: DesktopTheme.color.foreground
            strokeWidth: 1.5
            fillColor: "transparent"
            joinStyle: ShapePath.MiterJoin
            PathPolyline { path: root.outline }
        }
    }

    Shape {
        anchors.fill: parent
        visible: root.noted

        ShapePath {
            strokeColor: DesktopTheme.color.primaryForeground
            strokeWidth: 2 * root.across
            fillColor: "transparent"
            capStyle: ShapePath.RoundCap
            PathMultiline {
                paths: [[5.5, 14.5, 8], [5.5, 14.5, 13], [5.5, 11, 18]]
                    .map(([from, to, y]) => [Qt.point(from * root.across, y * root.down), Qt.point(to * root.across, y * root.down)])
            }
        }
    }
}
