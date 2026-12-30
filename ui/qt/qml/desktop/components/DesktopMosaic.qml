import QtQuick
import Baander.DesktopTheme

/** The covers that stand for a playlist: four of them in a square, or the first alone, or the icon without any. */
Item {
    id: root
    /** The covers' addresses, in the order in which they are read. */
    property var sources: []
    property string iconName: "music"
    property int iconSize: 18
    property real radius: DesktopTheme.radius.md
    /** Shows the one picture whole, as `DesktopArtwork` does. */
    property alias whole: single.whole

    readonly property bool parted: root.sources.length >= 4
    /** How many of the four have loaded. The icon stands in until the first one has. */
    property int loaded: 0
    /** The picture that fills it, or the icon. */
    readonly property alias single: single
    readonly property alias quarters: quarters

    implicitWidth: 48
    implicitHeight: 48

    DesktopArtwork {
        id: single
        anchors.fill: parent
        visible: !root.parted || root.loaded === 0
        radius: root.radius
        source: root.parted ? "" : String(root.sources[0] || "")
        iconName: root.iconName
        iconSize: root.iconSize
    }

    Repeater {
        id: quarters
        model: root.parted ? root.sources.slice(0, 4) : []

        DesktopArtwork {
            required property int index
            required property string modelData
            readonly property bool isLeft: index % 2 === 0
            readonly property bool isTop: index < 2
            /** The middle on a whole pixel, so that no line shows between two covers. */
            readonly property real middleX: Math.round(root.width / 2)
            readonly property real middleY: Math.round(root.height / 2)
            /** Once, also when the quarter goes with its picture. */
            property bool counted: false

            function count(now) {
                if (counted === now) return;
                counted = now;
                root.loaded += now ? 1 : -1;
            }

            visible: root.loaded > 0
            onHasImageChanged: count(hasImage)
            Component.onCompleted: count(hasImage)
            Component.onDestruction: count(false)

            x: isLeft ? 0 : middleX
            y: isTop ? 0 : middleY
            width: isLeft ? middleX : root.width - middleX
            height: isTop ? middleY : root.height - middleY
            radius: 0
            topLeftRadius: isLeft && isTop ? root.radius : 0
            topRightRadius: !isLeft && isTop ? root.radius : 0
            bottomLeftRadius: isLeft && !isTop ? root.radius : 0
            bottomRightRadius: !isLeft && !isTop ? root.radius : 0
            source: modelData
            iconName: ""
        }
    }
}
