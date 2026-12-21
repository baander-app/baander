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
    property color color
    property int size: 16
    property bool filled: false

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
            strokeWidth: 2
            fillColor: root.filled ? root.color : "transparent"
            capStyle: ShapePath.RoundCap
            joinStyle: ShapePath.RoundJoin
            PathSvg { path: root.path }
        }
    }
}
