import QtQuick
import Baander.Theme

/**
 * A cover, poster, still or photo over the coloured tile that stands in for it: while it loads, when it fails and where
 * there is none. Four covers, as of a playlist, make a square of four, and of fewer the first stands alone.
 */
Rectangle {
    id: root
    property string source: ""
    property var sources: root.source.length > 0 ? [root.source] : []

    readonly property bool hasSource: root.sources.length > 0
    readonly property bool parted: root.sources.length >= 4
    readonly property alias image: single.image
    readonly property alias sizeRatio: single.sizeRatio
    readonly property alias quarters: quarters

    radius: Theme.radius.lg
    color: Theme.color.muted

    ServerPicture {
        id: single
        anchors.fill: parent
        source: root.parted ? "" : String(root.sources[0] || "")
        radius: root.radius
        topLeftRadius: root.topLeftRadius
        topRightRadius: root.topRightRadius
        bottomLeftRadius: root.bottomLeftRadius
        bottomRightRadius: root.bottomRightRadius
    }

    Repeater {
        id: quarters
        model: root.parted ? root.sources.slice(0, 4) : []

        ServerPicture {
            required property int index
            required property string modelData
            readonly property bool isLeft: index % 2 === 0
            readonly property bool isTop: index < 2
            /** The middle on a whole pixel, so that no line shows between two covers. */
            readonly property real middleX: Math.round(root.width / 2)
            readonly property real middleY: Math.round(root.height / 2)

            x: isLeft ? 0 : middleX
            y: isTop ? 0 : middleY
            width: isLeft ? middleX : root.width - middleX
            height: isTop ? middleY : root.height - middleY
            topLeftRadius: isLeft && isTop ? root.topLeftRadius : 0
            topRightRadius: !isLeft && isTop ? root.topRightRadius : 0
            bottomLeftRadius: isLeft && !isTop ? root.bottomLeftRadius : 0
            bottomRightRadius: !isLeft && !isTop ? root.bottomRightRadius : 0
            source: modelData
        }
    }
}
