import QtQuick
import QtQuick.Shapes

/**
 * One translucent colour over some boxes, which are shares of this item. The boxes of tight lines reach into each other, and
 * as one path they are one area without darker stripes.
 */
Shape {
    id: root
    property var boxes: []
    property color color

    readonly property var areas: root.boxes.map(box => Qt.rect(box.left * root.width, box.top * root.height, box.width * root.width, box.height * root.height))

    visible: root.areas.length > 0

    ShapePath {
        strokeWidth: -1
        fillColor: root.color
        fillRule: ShapePath.WindingFill

        PathSvg { path: root.areas.map(area => "M" + area.x + " " + area.y + "h" + area.width + "v" + area.height + "h" + (-area.width) + "z").join("") }
    }
}
