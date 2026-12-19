import QtQuick
import QtQuick.Shapes
import Baander.DesktopTheme

/**
 * Monochrome Lucide icon rendered from its 24x24 SVG path data. `name` picks the
 * Lucide icon (the generated table maps the desktop concept keys to Lucide names),
 * `size` is the square side and `color` the outline color.
 */
Item {
    id: root
    property string name: ""
    property color color: DesktopTheme.color.foreground
    property int size: 16
    property bool filled: false

    implicitWidth: size
    implicitHeight: size

    readonly property string path: LucideIcons.pathFor(root.name)
    readonly property bool known: LucideIcons.has(root.name)

    Shape {
        width: 24
        height: 24
        transform: Scale {
            origin.x: 0
            origin.y: 0
            xScale: root.size / 24
            yScale: root.size / 24
        }
        ShapePath {
            strokeColor: root.color
            strokeWidth: 2
            fillColor: root.filled ? root.color : "transparent"
            capStyle: ShapePath.RoundCap
            joinStyle: ShapePath.RoundJoin
            PathSvg { path: root.path }
        }
    }
}
