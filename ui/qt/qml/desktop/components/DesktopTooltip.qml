import QtQuick
import Baander.DesktopTheme

/**
 * A small hover label positioned below its target. Set `shown` from a HoverHandler or
 * MouseArea, or use DesktopIconButton which wires it from hover. The label is drawn in the
 * shell's window-level tooltip layer so labels over clipped regions such as the collapsed
 * sidebar are not cut off, while staying in the main window surface. Without the shell, as on the
 * sign-in pages, the window itself holds the label.
 */
Item {
    id: root
    property string text: ""
    property bool shown: false
    property Item target: parent
    /** Null while the label is hidden, as `label` is. */
    readonly property Item bubble: loader.item
    readonly property Item label: root.bubble ? root.bubble.label : null

    readonly property bool active: shown && text.length > 0
    readonly property Item host: {
        const candidate = DesktopTooltipLayer.host;
        const window = root.Window.window;
        if (candidate === null || candidate === undefined || window === null || window === undefined) return null;
        return candidate.visible && candidate.Window.window === window ? candidate : null;
    }
    readonly property Item overlayHost: root.host || (root.Window.window ? root.Window.window.contentItem : root)
    readonly property real availableWidth: root.overlayHost && root.overlayHost.width > 0
        ? Math.max(80, Math.min(304, root.overlayHost.width - 16)) : 304

    visible: root.active
    width: 0
    height: 0

    Loader {
        id: loader
        active: root.active
        sourceComponent: Rectangle {
            id: bubble
            readonly property alias label: label
            parent: root.overlayHost
            z: 2000
            width: Math.min(label.implicitWidth, root.availableWidth) + 16
            height: label.implicitHeight + 8
            radius: DesktopTheme.radius.md
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            x: {
                if (!root.target) return 0;
                const host = root.overlayHost;
                const point = root.target.mapToItem(host, 0, 0);
                const preferred = point.x + (root.target.width - width) / 2;
                const maxX = Math.max(8, host.width - width - 8);
                return Math.round(Math.max(8, Math.min(preferred, maxX)));
            }
            y: {
                if (!root.target) return 0;
                const host = root.overlayHost;
                const point = root.target.mapToItem(host, 0, 0);
                const below = point.y + root.target.height + 6;
                const above = point.y - height - 6;
                const preferred = below + height + 8 <= host.height ? below : above;
                const maxY = Math.max(8, host.height - height - 8);
                return Math.round(Math.max(8, Math.min(preferred, maxY)));
            }

            DesktopText {
                id: label
                anchors.centerIn: parent
                width: Math.min(implicitWidth, root.availableWidth)
                text: root.text
                Accessible.ignored: true
                typeRole: DesktopTheme.text.caption
                color: DesktopTheme.color.popoverForeground
                wrapMode: Text.Wrap
                elide: Text.ElideNone
            }
        }
    }
}
