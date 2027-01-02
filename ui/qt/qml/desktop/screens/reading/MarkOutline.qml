import QtQuick
import Baander.DesktopTheme

/** The outline around a word, with a second one in the other lightness, because no single colour shows on every photo. */
Rectangle {
    id: root
    /** The word, as shares of the parent. */
    property var box: ({ left: 0, top: 0, width: 0, height: 0 })
    property color edge
    /** Somebody has stepped to it. */
    property bool chosen: false
    readonly property int line: root.chosen ? 3 : 2

    x: root.box.left * parent.width - root.line
    y: root.box.top * parent.height - root.line
    width: root.box.width * parent.width + 2 * root.line
    height: root.box.height * parent.height + 2 * root.line
    radius: 3
    color: "transparent"
    border.width: root.line

    Rectangle {
        anchors.fill: parent
        anchors.margins: -1
        radius: 4
        color: "transparent"
        border.width: 1
        border.color: root.edge
    }
}
