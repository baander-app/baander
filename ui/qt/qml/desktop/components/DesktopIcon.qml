import QtQuick
import QtQuick.Shapes
import Baander.DesktopTheme

/**
 * Monochrome Lucide icon rendered from its 24x24 SVG path data. `name` picks the
 * Lucide icon (the generated table maps the desktop concept keys to Lucide names),
 * `size` is the square side, `color` the outline color and `strokeWidth` its weight.
 */
Item {
    id: root
    property string name: ""
    property color color
    property int size: 16
    property bool filled: false
    /** In the 24 units of the path. A sign of less than 14 px needs more than Lucide's 2 to be seen. */
    property real strokeWidth: 2

    implicitWidth: size
    implicitHeight: size

    readonly property string path: LucideIcons.pathFor(root.name)
    readonly property bool known: LucideIcons.has(root.name)
    /** Semantic color role; setting `color` explicitly still acts as an override. */
    property string tone: "default"
    readonly property color toneColor: {
        switch (root.tone) {
        case "muted": return DesktopTheme.color.mutedForeground
        case "accent": return DesktopTheme.color.accentText
        case "primary": return DesktopTheme.color.primary
        case "success": return DesktopTheme.color.success
        case "warning": return DesktopTheme.color.warning
        case "danger":
        case "destructive": return DesktopTheme.color.destructive
        case "info": return DesktopTheme.color.info
        case "onPrimary": return DesktopTheme.color.primaryForeground
        case "onDestructive": return DesktopTheme.color.destructiveForeground
        case "onSecondary": return DesktopTheme.color.secondaryForeground
        case "onHighlight": return DesktopTheme.color.highlightForeground
        case "popover": return DesktopTheme.color.popoverForeground
        default: return DesktopTheme.color.foreground
        }
    }
    color: root.toneColor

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
            strokeWidth: root.strokeWidth
            fillColor: root.filled ? root.color : "transparent"
            capStyle: ShapePath.RoundCap
            joinStyle: ShapePath.RoundJoin
            PathSvg { path: root.path }
        }
    }
}
