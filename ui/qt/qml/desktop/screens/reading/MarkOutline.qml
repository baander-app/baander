import QtQuick
import Baander.DesktopTheme

/** The outline around a word, with a second one in the other lightness, because no single colour shows on every photo. */
Rectangle {
    id: root
    /** The word, as shares of the parent. */
    property var box: ({ left: 0, top: 0, width: 0, height: 0 })
    property color edge

    x: root.box.left * parent.width - 2
    y: root.box.top * parent.height - 2
    width: root.box.width * parent.width + 4
    height: root.box.height * parent.height + 4
    radius: 3
    color: "transparent"
    border.width: 2

    Rectangle {
        anchors.fill: parent
        anchors.margins: -1
        radius: 4
        color: "transparent"
        border.width: 1
        border.color: root.edge
    }
}
