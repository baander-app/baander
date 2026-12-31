import QtQuick
import Baander.DesktopTheme

/** Artwork thumbnail with a muted fallback when the image is missing or fails to load. */
Rectangle {
    id: root
    property string source: ""
    /** The kind of thing whose picture is missing. Empty draws none. */
    property string iconName: "music"
    property int iconSize: 18
    /** Shows the whole picture with room beside it, instead of cutting it to the shape of the item. */
    property alias whole: picture.whole

    readonly property alias imageItem: picture.image
    readonly property alias sizeRatio: picture.sizeRatio
    readonly property alias decodedSize: picture.decodedSize
    readonly property alias hasImage: picture.ready
    readonly property alias hasRoundCorner: picture.hasRoundCorner
    readonly property alias covers: picture.covers

    implicitWidth: 48
    implicitHeight: 48
    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.secondary

    DesktopIcon {
        anchors.centerIn: parent
        visible: !root.hasImage && root.iconName.length > 0
        name: root.iconName
        size: root.iconSize
        tone: "muted"
    }

    ServerPicture {
        id: picture
        anchors.fill: parent
        source: root.source
        radius: root.radius
        topLeftRadius: root.topLeftRadius
        topRightRadius: root.topRightRadius
        bottomLeftRadius: root.bottomLeftRadius
        bottomRightRadius: root.bottomRightRadius
    }
}
