import QtQuick
import Baander.DesktopTheme

/** Artwork thumbnail with a muted fallback when the image is missing or fails to load. */
Rectangle {
    id: root
    property string source: ""
    property string iconName: "music"
    property int iconSize: 18

    implicitWidth: 48
    implicitHeight: 48
    radius: radius
    color: DesktopTheme.color.secondary
    clip: true

    readonly property bool hasImage: source.length > 0 && image.status === Image.Ready

    DesktopIcon {
        anchors.centerIn: parent
        visible: !root.hasImage
        name: root.iconName
        size: root.iconSize
        color: DesktopTheme.color.mutedForeground
    }

    Image {
        id: image
        anchors.fill: parent
        source: root.source
        visible: root.hasImage
        asynchronous: true
        cache: false
        fillMode: Image.PreserveAspectCrop
        smooth: true
    }
}
