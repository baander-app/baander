import QtQuick
import QtQuick.Window
import Baander.DesktopTheme

/** Artwork thumbnail with a muted fallback when the image is missing or fails to load. */
Rectangle {
    id: root
    property string source: ""
    property string iconName: "music"
    property int iconSize: 18

    readonly property alias imageItem: image
    readonly property size decodedSize: Qt.size(
        Math.max(1, Math.round(width * Screen.devicePixelRatio)),
        Math.max(1, Math.round(height * Screen.devicePixelRatio)))

    implicitWidth: 48
    implicitHeight: 48
    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.secondary
    clip: true

    readonly property string resolvedSource: (typeof desktopApi !== "undefined" && desktopApi !== null
        && typeof desktopApi.imageSource === "function")
        ? String(desktopApi.imageSource(root.source)) : root.source
    readonly property bool hasImage: resolvedSource.length > 0 && image.status === Image.Ready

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
        source: root.resolvedSource
        sourceSize: root.width > 0 && root.height > 0 ? root.decodedSize : Qt.size(0, 0)
        visible: root.hasImage
        asynchronous: true
        cache: true
        fillMode: Image.PreserveAspectCrop
        smooth: true
    }
}
