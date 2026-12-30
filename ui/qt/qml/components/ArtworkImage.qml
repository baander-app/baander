import QtQuick
import Baander.Theme

/**
 * A cover, poster, still or photo over a coloured tile. Where there is none and when it fails, the tile shows `standIn`.
 * Four covers, as of a playlist, make a square of four, and of fewer the first stands alone.
 */
Rectangle {
    id: root
    property string source: ""
    property var sources: root.source.length > 0 ? [root.source] : []
    /** One or two characters, as a rule the initial of the name. */
    property string standIn: ""
    /** A key of LucideIcons that stands there in place of `standIn`. */
    property string icon: ""
    /** See ServerPicture. */
    property real cropY: 0.5
    property bool whole: false

    readonly property bool hasSource: root.sources.length > 0
    readonly property bool parted: root.sources.length >= 4
    readonly property alias image: single.image
    readonly property alias sizeRatio: single.sizeRatio
    readonly property alias quarters: quarters
    readonly property alias standInText: standInLabel

    radius: Theme.radius.lg
    color: Theme.color.muted

    readonly property bool bare: !root.parted && (!root.hasSource || single.failed)

    Icon {
        anchors.centerIn: parent
        visible: root.bare && root.icon.length > 0
        name: root.icon
        size: Math.round(Math.min(root.width, root.height) / 3)
        color: Theme.color.mutedForeground
    }

    TypeText {
        id: standInLabel
        anchors.centerIn: parent
        visible: text.length > 0 && root.bare && root.icon.length === 0
        text: root.standIn
        typeRole: root.height >= Theme.space.xl3 ? Theme.text.hero : root.height >= Theme.row.listHeight ? Theme.text.title : Theme.text.body
        color: Theme.color.mutedForeground
    }

    ServerPicture {
        id: single
        anchors.fill: parent
        drawnScale: TvCanvas.factor
        cropY: root.cropY
        whole: root.whole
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

            drawnScale: TvCanvas.factor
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
