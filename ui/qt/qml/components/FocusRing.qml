import QtQuick
import Baander.Theme

Item {
    id: ring
    property Item target: parent
    property real radius: 0
    readonly property color ringColor: Theme.focus.ringColor
    readonly property int strokeWidth: Theme.focus.ringWidth
    readonly property bool shown: target !== null && target.activeFocus

    visible: shown
    x: target !== null ? -Theme.focus.ringOffset : 0
    y: target !== null ? -Theme.focus.ringOffset : 0
    width: target !== null ? target.width + 2 * Theme.focus.ringOffset : 0
    height: target !== null ? target.height + 2 * Theme.focus.ringOffset : 0
    z: 1000

    Rectangle {
        anchors.fill: parent
        color: "transparent"
        border.color: ring.ringColor
        border.width: ring.strokeWidth
        radius: ring.radius + Theme.focus.ringOffset
        antialiasing: true
    }
}
