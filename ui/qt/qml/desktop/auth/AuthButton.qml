import QtQuick
import Baander.Theme

Rectangle {
    id: root
    property string text: ""
    property bool primary: true
    property bool outline: false
    property alias mouseArea: mouse
    signal clicked()

    implicitHeight: 40
    height: 40
    width: parent ? parent.width : 160
    radius: 8
    color: primary ? (mouse.pressed ? Theme.color.primaryPressed : mouse.containsMouse ? Theme.color.primaryHover : Theme.color.primary)
                   : (mouse.pressed ? Theme.color.highlight : mouse.containsMouse ? Theme.color.muted : Theme.color.secondary)
    border.width: primary ? 0 : 1
    border.color: Theme.color.border
    opacity: enabled ? 1.0 : 0.5
    activeFocusOnTab: true

    Keys.onReturnPressed: if (enabled) root.clicked()
    Keys.onEnterPressed: if (enabled) root.clicked()
    Keys.onSpacePressed: if (enabled) root.clicked()

    Text {
        anchors.fill: parent
        anchors.leftMargin: 12
        anchors.rightMargin: 12
        verticalAlignment: Text.AlignVCenter
        horizontalAlignment: Text.AlignHCenter
        text: root.text
        color: root.primary ? Theme.color.primaryForeground : Theme.color.foreground
        font.family: Theme.font.ui
        font.pixelSize: 14
        font.weight: Font.DemiBold
        elide: Text.ElideRight
    }

    MouseArea {
        id: mouse
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: root.enabled ? Qt.PointingHandCursor : Qt.ArrowCursor
        onClicked: if (root.enabled) root.clicked()
    }
}
