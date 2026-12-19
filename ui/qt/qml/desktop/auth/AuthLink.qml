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
    textFormat: Text.PlainText
    elide: Text.ElideNone

    MouseArea {
        anchors.fill: parent
        hoverEnabled: true
        cursorShape: Qt.PointingHandCursor
        onClicked: root.clicked()
    }
}
