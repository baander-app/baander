import QtQuick
import Baander.DesktopTheme

/** Stands at one end of the words that a finger has selected, below their line, and is dragged to select more or fewer. */
Item {
    id: root
    /** Where it stands, as the state of the reader has it: shares of the page. */
    property var end: null
    /** The page in the coordinates of the parent. */
    property rect page: Qt.rect(0, 0, 0, 0)
    property color color

    readonly property real stem: root.end ? root.end.height * root.page.height : 0

    /** `phase` is `down`, `move`, `up` or `cancel`, and the point lies in the parent. */
    signal dragged(string phase, real x, real y)

    visible: root.end !== null
    width: 44
    height: 44
    x: root.end ? root.page.x + root.end.x * root.page.width - width / 2 : 0
    y: root.end ? root.page.y + root.end.top * root.page.height + root.stem : 0

    Rectangle {
        anchors.horizontalCenter: parent.horizontalCenter
        y: -root.stem
        width: 2
        height: root.stem + 4
        color: root.color
    }

    Rectangle {
        anchors.horizontalCenter: parent.horizontalCenter
        y: 2
        width: 18
        height: 18
        radius: 9
        color: root.color
        border.width: 2
        border.color: DesktopTheme.color.background
    }

    ReaderTouch {
        anchors.fill: parent
        mouseEnabled: true
        maximumTouchPoints: 1
        onTouched: (phase, points) => {
            const point = points.length > 0 ? root.mapToItem(root.parent, points[0].x, points[0].y) : Qt.point(0, 0);
            root.dragged(phase, point.x, point.y);
        }
    }
}
