import QtQuick

/**
 * Edge and corner grips for a frameless window. Each grip asks the compositor to start a
 * system resize, keeping native resizing and cursor feedback on Wayland and X11. Grips hide
 * while the window is maximized or full-screen. `targetWindow` may be set for tests; otherwise
 * the containing Window is used.
 */
Item {
    id: root
    property var targetWindow: null
    property int gripSize: 6
    property int cornerSize: 12
    readonly property var hostWindow: root.targetWindow !== null && root.targetWindow !== undefined
        ? root.targetWindow
        : root.Window.window
    readonly property bool windowMaximized: root.hostWindow !== null && root.hostWindow !== undefined
        && (root.hostWindow.visibility === Window.Maximized
            || root.hostWindow.visibility === Window.FullScreen)

    visible: root.enabled && !root.windowMaximized

    function beginResize(edges) {
        if (!root.hostWindow) return false
        if (typeof root.hostWindow.startSystemResize !== "function") return false
        return root.hostWindow.startSystemResize(edges) === true
    }

    MouseArea {
        objectName: "desktopResizeLeft"
        anchors.left: parent.left
        y: root.cornerSize
        width: root.gripSize
        height: Math.max(0, parent.height - root.cornerSize * 2)
        cursorShape: Qt.SizeHorCursor
        onPressed: function(mouse) {
            if (mouse.button === Qt.LeftButton) root.beginResize(Qt.LeftEdge)
        }
    }

    MouseArea {
        objectName: "desktopResizeRight"
        anchors.right: parent.right
        y: root.cornerSize
        width: root.gripSize
        height: Math.max(0, parent.height - root.cornerSize * 2)
        cursorShape: Qt.SizeHorCursor
        onPressed: function(mouse) {
            if (mouse.button === Qt.LeftButton) root.beginResize(Qt.RightEdge)
        }
    }

    MouseArea {
        objectName: "desktopResizeTop"
        anchors.top: parent.top
        x: root.cornerSize
        width: Math.max(0, parent.width - root.cornerSize * 2)
        height: root.gripSize
        cursorShape: Qt.SizeVerCursor
        onPressed: function(mouse) {
            if (mouse.button === Qt.LeftButton) root.beginResize(Qt.TopEdge)
        }
    }

    MouseArea {
        objectName: "desktopResizeBottom"
        anchors.bottom: parent.bottom
        x: root.cornerSize
        width: Math.max(0, parent.width - root.cornerSize * 2)
        height: root.gripSize
        cursorShape: Qt.SizeVerCursor
        onPressed: function(mouse) {
            if (mouse.button === Qt.LeftButton) root.beginResize(Qt.BottomEdge)
        }
    }

    MouseArea {
        objectName: "desktopResizeTopLeft"
        anchors.left: parent.left
        anchors.top: parent.top
        width: root.cornerSize
        height: root.cornerSize
        cursorShape: Qt.SizeFDiagCursor
        onPressed: function(mouse) {
            if (mouse.button === Qt.LeftButton) root.beginResize(Qt.LeftEdge | Qt.TopEdge)
        }
    }

    MouseArea {
        objectName: "desktopResizeTopRight"
        anchors.right: parent.right
        anchors.top: parent.top
        width: root.cornerSize
        height: root.cornerSize
        cursorShape: Qt.SizeBDiagCursor
        onPressed: function(mouse) {
            if (mouse.button === Qt.LeftButton) root.beginResize(Qt.RightEdge | Qt.TopEdge)
        }
    }

    MouseArea {
        objectName: "desktopResizeBottomLeft"
        anchors.left: parent.left
        anchors.bottom: parent.bottom
        width: root.cornerSize
        height: root.cornerSize
        cursorShape: Qt.SizeBDiagCursor
        onPressed: function(mouse) {
            if (mouse.button === Qt.LeftButton) root.beginResize(Qt.LeftEdge | Qt.BottomEdge)
        }
    }

    MouseArea {
        objectName: "desktopResizeBottomRight"
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        width: root.cornerSize
        height: root.cornerSize
        cursorShape: Qt.SizeFDiagCursor
        onPressed: function(mouse) {
            if (mouse.button === Qt.LeftButton) root.beginResize(Qt.RightEdge | Qt.BottomEdge)
        }
    }
}
