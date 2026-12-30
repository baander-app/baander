import QtQuick
import QtQuick.Shapes
import Baander.Theme

/** A Lucide icon, drawn from the same table as the desktop's icons. `name` is a key of that table. */
Item {
    id: root
    property string name: ""
    property color color: Theme.color.foreground
    property int size: Theme.space.lg
    /** Play and pause are filled where they start or stop something. */
    property bool filled: false

    readonly property bool known: LucideIcons.has(root.name)

    implicitWidth: root.size
    implicitHeight: root.size

    Shape {
        width: 24
        height: 24
        preferredRendererType: Shape.CurveRenderer
        transform: Scale { xScale: root.size / 24; yScale: root.size / 24 }

        ShapePath {
            strokeColor: root.color
            strokeWidth: 2
            fillColor: root.filled ? root.color : "transparent"
            capStyle: ShapePath.RoundCap
            joinStyle: ShapePath.RoundJoin

            PathSvg { path: LucideIcons.pathFor(root.name) }
        }
    }
}
