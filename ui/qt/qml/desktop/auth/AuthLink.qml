import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

DesktopText {
    id: root
    property bool alignCenter: false
    signal clicked()
    typeRole: DesktopTheme.text.bodySm
    fontWeight: DesktopTheme.font.weightMedium
    color: DesktopTheme.color.accentText
    horizontalAlignment: alignCenter ? Text.AlignHCenter : Text.AlignLeft
    width: alignCenter && parent ? parent.width : implicitWidth
    activeFocusOnTab: true
    // The focus ring lies outside the text.
    clip: false

    Accessible.role: Accessible.Link
    Accessible.onPressAction: root.clicked()

    Keys.enabled: root.visible
    Keys.onPressed: event => {
        if (!DesktopKeys.activates(event)) return
        root.clicked()
        event.accepted = true
    }

    DesktopFocusRing { controlRadius: DesktopTheme.radius.sm }

    MouseArea {
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onClicked: root.clicked()
    }
}
