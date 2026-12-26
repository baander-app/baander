import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

Rectangle {
    id: root
    property string text: ""
    property bool primary: true
    property bool outline: false
    property alias mouseArea: mouse
    signal clicked()

    implicitHeight: DesktopTheme.scaled(40)
    height: DesktopTheme.scaled(40)
    width: parent ? parent.width : 160
    radius: 8
    color: primary ? (mouse.pressed ? DesktopTheme.color.primaryPressed : mouse.containsMouse ? DesktopTheme.color.primaryHover : DesktopTheme.color.primary)
                   : (mouse.pressed ? DesktopTheme.color.pressed : mouse.containsMouse ? DesktopTheme.color.hover : DesktopTheme.color.secondary)
    border.width: primary ? 0 : 1
    border.color: DesktopTheme.color.border
    opacity: enabled ? 1.0 : 0.5
    activeFocusOnTab: true

    Accessible.role: Accessible.Button
    Accessible.name: root.text
    Accessible.onPressAction: if (root.enabled) root.clicked()

    // A button that hides while it has focus, such as "Try again", still receives the keys.
    Keys.enabled: root.visible
    Keys.onPressed: event => {
        // The Return held down since the form before this button must not press it.
        if (event.isAutoRepeat || !DesktopKeys.activates(event)) return
        root.clicked()
        event.accepted = true
    }

    DesktopText {
        anchors.fill: parent
        anchors.leftMargin: 12
        anchors.rightMargin: 12
        verticalAlignment: Text.AlignVCenter
        horizontalAlignment: Text.AlignHCenter
        text: root.text
        Accessible.ignored: true
        typeRole: DesktopTheme.text.body
        fontWeight: root.primary ? DesktopTheme.font.weightSemiBold : DesktopTheme.font.weightMedium
        color: root.primary ? DesktopTheme.color.primaryForeground : DesktopTheme.color.foreground
        elide: Text.ElideRight
    }

    MouseArea {
        id: mouse
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: root.enabled ? Qt.PointingHandCursor : Qt.ArrowCursor
        onClicked: if (root.enabled) root.clicked()
    }

    DesktopFocusRing { controlRadius: root.radius }
}
