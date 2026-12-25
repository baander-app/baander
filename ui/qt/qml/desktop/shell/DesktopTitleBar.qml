import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Frameless desktop window title bar. The empty bar drags the window through the compositor;
 * double-clicking toggles maximize. On the left it opens `menu`, the application menu that macOS
 * shows at the top of the screen instead. The right-hand buttons minimize, maximize or restore, and
 * close the window, in the colors of the web title bar. `targetWindow` may be set for tests; otherwise the
 * containing Window is used.
 */
Rectangle {
    id: root
    property var targetWindow: null
    property var menu: null
    readonly property var hostWindow: root.targetWindow !== null && root.targetWindow !== undefined
        ? root.targetWindow
        : root.Window.window
    readonly property bool maximized: root.hostWindow !== null && root.hostWindow !== undefined
        && (root.hostWindow.visibility === Window.Maximized
            || root.hostWindow.visibility === Window.FullScreen)

    /** The darker of the bar's two colors, which the violet and blue buttons need in every mood. */
    readonly property color darkSign: DesktopTheme.color.sidebar.hslLightness < DesktopTheme.color.sidebarForeground.hslLightness
        ? DesktopTheme.color.sidebar : DesktopTheme.color.sidebarForeground

    property alias dragArea: dragArea
    property alias menuButton: menuButton
    property alias menuPopup: menuPopup
    property alias minimizeButton: minimizeButton
    property alias maximizeButton: maximizeButton
    property alias closeButton: closeButton

    implicitWidth: 320
    implicitHeight: 32
    color: DesktopTheme.color.sidebar

    function minimize() {
        if (!root.hostWindow) return
        if (typeof root.hostWindow.showMinimized === "function") root.hostWindow.showMinimized()
    }

    function toggleMaximize() {
        if (!root.hostWindow) return
        if (root.maximized) {
            if (typeof root.hostWindow.showNormal === "function") root.hostWindow.showNormal()
        } else if (typeof root.hostWindow.showMaximized === "function") {
            root.hostWindow.showMaximized()
        }
    }

    function closeWindow() {
        if (!root.hostWindow) return
        if (typeof root.hostWindow.close === "function") root.hostWindow.close()
    }

    function startMove() {
        if (!root.hostWindow) return false
        if (typeof root.hostWindow.startSystemMove !== "function") return false
        return root.hostWindow.startSystemMove() === true
    }

    MouseArea {
        id: dragArea
        objectName: "desktopTitleBarDrag"
        anchors.fill: parent
        acceptedButtons: Qt.LeftButton
        property point pressPoint: Qt.point(0, 0)
        property bool moveStarted: false
        onPressed: function(mouse) {
            if (mouse.button !== Qt.LeftButton) return
            dragArea.pressPoint = Qt.point(mouse.x, mouse.y)
            dragArea.moveStarted = false
        }
        onPositionChanged: function(mouse) {
            if (!pressed || dragArea.moveStarted) return
            if (Math.abs(mouse.x - dragArea.pressPoint.x) < 4
                    && Math.abs(mouse.y - dragArea.pressPoint.y) < 4) return
            dragArea.moveStarted = true
            root.startMove()
        }
        onReleased: dragArea.moveStarted = false
        onCanceled: dragArea.moveStarted = false
        onDoubleClicked: root.toggleMaximize()
    }

    DesktopIconButton {
        id: menuButton
        objectName: "desktopTitleBarMenu"
        anchors.left: parent.left
        anchors.leftMargin: 6
        anchors.verticalCenter: parent.verticalCenter
        visible: root.menu !== null
        size: "iconXs"
        horizontalPaddingOverride: 0
        variant: "ghost"
        iconName: "menu"
        accessibleName: "Menu"
        onClicked: menuPopup.showAt(0, menuButton.height + 4)

        DesktopMenu {
            id: menuPopup
            accessibleName: "Menu"
            model: root.menu !== null ? root.menu.entries : []
            onTriggered: function(id) { root.menu.trigger(id) }
        }
    }

    Row {
        anchors.right: parent.right
        anchors.rightMargin: 4
        anchors.verticalCenter: parent.verticalCenter
        spacing: 0

        DesktopTitleBarButton {
            id: minimizeButton
            objectName: "desktopTitleBarMinimize"
            dotColor: DesktopTheme.color.chart4
            signColor: root.darkSign
            iconName: "minimize"
            label: "Minimize"
            onClicked: root.minimize()
        }

        DesktopTitleBarButton {
            id: maximizeButton
            objectName: "desktopTitleBarMaximize"
            dotColor: DesktopTheme.color.chart3
            signColor: root.darkSign
            iconName: root.maximized ? "restore" : "maximize"
            iconSize: root.maximized ? 10 : 8
            label: root.maximized ? "Restore" : "Maximize"
            onClicked: root.toggleMaximize()
        }

        DesktopTitleBarButton {
            id: closeButton
            objectName: "desktopTitleBarClose"
            dotColor: DesktopTheme.color.destructive
            signColor: DesktopTheme.color.destructiveForeground
            iconName: "close"
            iconSize: 14
            label: "Close"
            onClicked: root.closeWindow()
        }
    }
}
