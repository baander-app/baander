import QtQuick
import Baander.Theme

Text {
    id: root
    property bool alignCenter: false
    signal clicked()
    color: Theme.color.accentText
    font.family: Theme.font.ui
    font.pixelSize: 13
    font.weight: Font.Medium
    horizontalAlignment: alignCenter ? Text.AlignHCenter : Text.AlignLeft
    width: alignCenter && parent ? parent.width : implicitWidth
    textFormat: Text.PlainText

    MouseArea {
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onClicked: root.clicked()
    }
}
