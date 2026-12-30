import QtQuick
import Baander.Theme

/** The line around what has the focus, with a gap between them, so that it also shows beside a picture of its own colour. */
Item {
    id: ring
    property Item target: parent
    property real radius: 0
    property int offset: Theme.focus.ringOffset
    readonly property color ringColor: Theme.focus.ringColor
    readonly property int strokeWidth: Theme.focus.ringWidth
    readonly property bool shown: target !== null && target.activeFocus
    readonly property int extent: ring.offset + ring.strokeWidth

    visible: shown
    x: -ring.extent
    y: -ring.extent
    width: target !== null ? target.width + 2 * ring.extent : 0
    height: target !== null ? target.height + 2 * ring.extent : 0
    z: 1000

    Rectangle {
        anchors.fill: parent
        color: "transparent"
        border.color: ring.ringColor
        border.width: ring.strokeWidth
        radius: ring.radius + ring.extent
        antialiasing: true
    }
}
