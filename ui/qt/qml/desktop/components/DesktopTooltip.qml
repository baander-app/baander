import QtQuick
import Baander.DesktopTheme

/**
 * A small hover label positioned below its target. Set `shown` from a HoverHandler or
 * MouseArea, or use DesktopIconButton which wires it from hover. The label is drawn in the
 * shell's window-level tooltip layer so labels over clipped regions such as the collapsed
 * sidebar are not cut off, while staying in the main window surface.
 */
Item {
    id: root
    property string text: ""
    property bool shown: false
    property Item target: parent
    readonly property alias label: label

    readonly property bool active: shown && text.length > 0
    readonly property Item host: {
        const candidate = DesktopTooltipLayer.host;
        const window = root.Window.window;
        if (candidate === null || candidate === undefined || window === null || window === undefined) return null;
        return candidate.Window.window === window ? candidate : null;
    }
    readonly property Item overlayHost: root.host !== null && root.host !== undefined ? root.host : root
    readonly property real availableWidth: root.overlayHost && root.overlayHost.width > 0
        ? Math.max(80, Math.min(304, root.overlayHost.width - 16)) : 304
    property alias bubble: bubble

    visible: root.active
    width: 0
    height: 0

    Rectangle {
        id: bubble
        parent: root.overlayHost
        z: 2000
        visible: root.active
        width: Math.min(label.implicitWidth, root.availableWidth) + 16
        height: label.implicitHeight + 8
        radius: DesktopTheme.radius.md
        color: DesktopTheme.color.popover
        border.color: DesktopTheme.color.border
        border.width: 1
        x: {
            if (!root.active || !root.target) return 0;
            const host = root.overlayHost;
            const point = root.target.mapToItem(host, 0, 0);
            const preferred = point.x + (root.target.width - width) / 2;
            const maxX = Math.max(8, host.width - width - 8);
            return Math.round(Math.max(8, Math.min(preferred, maxX)));
        }
        y: {
            if (!root.active || !root.target) return 0;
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

    Component.onDestruction: {
        if (bubble && bubble.parent !== root) bubble.destroy();
    }
}
