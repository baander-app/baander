import QtQuick
import Baander.Theme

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
           : Theme.color.secondary
    border.width: 1
    border.color: tone === "error" ? Qt.rgba(0.94, 0.27, 0.27, 0.35) : Theme.color.border

    Text {
        id: alertText
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.top: parent.top
        anchors.margins: 10
        text: root.text
        color: root.tone === "error" ? Theme.color.destructive : Theme.color.foreground
        font.family: Theme.font.ui
        font.pixelSize: 13
        wrapMode: Text.WordWrap
    }
}
