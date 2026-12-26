import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/**
 * Frameless desktop window title bar. The empty bar drags the window through the compositor;
 * double-clicking toggles maximize, and a right click or Alt+Space opens the window menu. On the left it
 * opens `menu`, the application menu that macOS shows at the top of the screen instead. The buttons minimize,
 * maximize or restore, and close the window, in the colors of the web title bar. `targetWindow` may be set
 * for tests; otherwise the containing Window is used.
 */
Rectangle {
    id: root
    property var targetWindow: null
    property var menu: null
    /** The buttons at each end from left to right: `minimize`, `maximize` and `close`. One in neither list is not shown. */
    property var leftButtons: []
    property var rightButtons: ["minimize", "maximize", "close"]
    /** The key that closes the window too, as the window menu shows it. */
    property string closeKey: ""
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
    property alias windowMenu: windowMenu
    property alias moveArea: moveArea
    property alias minimizeButton: minimizeButton
    property alias maximizeButton: maximizeButton
    property alias closeButton: closeButton

    signal fullScreenRequested()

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

    function runWindowCommand(id) {
        switch (id) {
        case "maximize": return root.toggleMaximize()
        case "minimize": return root.minimize()
        case "move": return moveArea.begin()
        case "fullScreen": return root.fullScreenRequested()
        case "close": return root.closeWindow()
        }
    }

    /** The place of a button in the bar. The menu button keeps the left corner. */
    function buttonX(name) {
        const left = root.leftButtons.indexOf(name)
        if (left >= 0) return (menuButton.visible ? menuButton.x + menuButton.width : 0) + 4 + left * closeButton.width
        return root.width - 4 - (root.rightButtons.length - root.rightButtons.indexOf(name)) * closeButton.width
    }

    function hasButton(name) {
        return root.leftButtons.indexOf(name) >= 0 || root.rightButtons.indexOf(name) >= 0
    }

    MouseArea {
        id: dragArea
        objectName: "desktopTitleBarDrag"
        anchors.fill: parent
        acceptedButtons: Qt.LeftButton | Qt.RightButton
        property point pressPoint: Qt.point(0, 0)
        property bool moveStarted: false
        onPressed: function(mouse) {
            if (mouse.button !== Qt.LeftButton) return
            dragArea.pressPoint = Qt.point(mouse.x, mouse.y)
            dragArea.moveStarted = false
        }
        onPositionChanged: function(mouse) {
            if (!(pressedButtons & Qt.LeftButton) || dragArea.moveStarted) return
            if (Math.abs(mouse.x - dragArea.pressPoint.x) < 4
                    && Math.abs(mouse.y - dragArea.pressPoint.y) < 4) return
            dragArea.moveStarted = true
            root.startMove()
        }
        onReleased: dragArea.moveStarted = false
        onCanceled: dragArea.moveStarted = false
        onClicked: function(mouse) {
            if (mouse.button === Qt.RightButton) windowMenu.showAt(mouse.x, mouse.y)
        }
        onDoubleClicked: function(mouse) {
            if (mouse.button === Qt.LeftButton) root.toggleMaximize()
        }
    }

    // Most desktops have a window menu or a launcher of their own on this key, and then it does not come here.
    Shortcut {
        sequence: "Alt+Space"
        enabled: root.visible
        onActivated: windowMenu.showAt(0, root.height)
    }

    DesktopMenu {
        id: windowMenu
        accessibleName: "Window menu"
        model: [
            { id: "maximize", label: root.maximized ? "Restore" : "Maximize" },
            { id: "minimize", label: "Minimize" },
            { id: "move", label: "Move" },
            { id: "fullScreen", label: "Full screen" },
            { separator: true },
            { id: "close", label: "Close", shortcut: root.closeKey }
        ]
        onTriggered: function(id) { root.runWindowCommand(id) }
    }

    // A Wayland compositor moves a window only while a button is down in it, and the click on Move has ended.
    MouseArea {
        id: moveArea
        objectName: "desktopTitleBarMove"
        parent: root.Window.contentItem
        anchors.fill: parent
        z: 1000
        visible: false
        hoverEnabled: true
        cursorShape: Qt.SizeAllCursor
        property Item focusBefore: null

        function begin() {
            moveArea.focusBefore = root.Window.activeFocusItem
            moveArea.visible = true
            moveArea.forceActiveFocus()
        }
        function end() {
            if (!moveArea.visible) return
            moveArea.visible = false
            if (moveArea.focusBefore) moveArea.focusBefore.forceActiveFocus()
        }

        onPressed: {
            root.startMove()
            moveArea.end()
        }
        onActiveFocusChanged: if (!moveArea.activeFocus) moveArea.end()
        Keys.onPressed: function(event) {
            moveArea.end()
            event.accepted = true
        }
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

    DesktopTitleBarButton {
        id: minimizeButton
        objectName: "desktopTitleBarMinimize"
        x: root.buttonX("minimize")
        visible: root.hasButton("minimize")
        dotColor: DesktopTheme.color.chart4
        signColor: root.darkSign
        iconName: "minimize"
        label: "Minimize"
        onClicked: root.minimize()
    }

    DesktopTitleBarButton {
        id: maximizeButton
        objectName: "desktopTitleBarMaximize"
        x: root.buttonX("maximize")
        visible: root.hasButton("maximize")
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
        x: root.buttonX("close")
        visible: root.hasButton("close")
        dotColor: DesktopTheme.color.destructive
        signColor: DesktopTheme.color.destructiveForeground
        iconName: "close"
        iconSize: 14
        label: "Close"
        onClicked: root.closeWindow()
    }
}
