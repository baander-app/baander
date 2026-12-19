import QtQuick
import Baander.Desktop.Components
import Baander.DesktopTheme

Rectangle {
    id: root
    property string text: ""
    property string tone: "error"
    visible: text.length > 0
    width: parent ? parent.width : 0
    height: visible ? alertText.implicitHeight + 20 : 0
    radius: 8
    color: tone === "error" ? Qt.rgba(0.94, 0.27, 0.27, 0.12)
           : tone === "success" ? Qt.rgba(0.2, 0.83, 0.6, 0.12)
           : DesktopTheme.color.secondary
    border.width: 1
    border.color: tone === "error" ? Qt.rgba(0.94, 0.27, 0.27, 0.35) : DesktopTheme.color.border

    DesktopText {
        id: alertText
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.margins: 10
        text: root.text
        typeRole: DesktopTheme.text.bodySm
        color: root.tone === "error" ? DesktopTheme.color.destructive : DesktopTheme.color.foreground
        wrapMode: Text.WordWrap
        elide: Text.ElideNone
    }
}
