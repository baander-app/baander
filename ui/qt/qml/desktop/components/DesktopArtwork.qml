import QtQuick
import QtQuick.Shapes
import QtQuick.Window
import Baander.DesktopTheme

/** Artwork thumbnail with a muted fallback when the image is missing or fails to load. */
Rectangle {
    id: root
    property string source: ""
    property string iconName: "music"
    property int iconSize: 18

    readonly property alias imageItem: image
    readonly property real pixelRatio: Window.window ? Window.window.devicePixelRatio : Screen.devicePixelRatio
    /** Qt multiplies the size it asks of an image provider by the pixel ratio itself, and measures that image in the window's pixels. */
    readonly property real sizeRatio: root.resolvedSource.startsWith("image:") ? 1 : root.pixelRatio
    readonly property size decodedSize: Qt.size(
        Math.max(1, Math.round(width * root.sizeRatio)),
        Math.max(1, Math.round(height * root.sizeRatio)))

    implicitWidth: 48
    implicitHeight: 48
    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.secondary

    readonly property string resolvedSource: typeof desktopClient !== "undefined" && desktopClient !== null
        && typeof desktopClient.imageSource === "function"
        ? String(desktopClient.imageSource(root.source)) : root.source
    readonly property bool hasImage: resolvedSource.length > 0 && image.status === Image.Ready
    readonly property bool hasRoundCorner: Math.max(root.topLeftRadius, root.topRightRadius, root.bottomLeftRadius, root.bottomRightRadius) > 0
    /** `clip` cuts to a rectangle, so a shape filled with the image rounds the corners. The software renderer cannot fill one. */
    readonly property bool rounded: root.hasRoundCorner && GraphicsInfo.api !== GraphicsInfo.Software

    DesktopIcon {
        anchors.centerIn: parent
        visible: !root.hasImage
        name: root.iconName
        size: root.iconSize
        tone: "muted"
    }

    Image {
        id: image
        anchors.fill: parent
        source: root.resolvedSource
        sourceSize: root.width > 0 && root.height > 0 ? root.decodedSize : Qt.size(0, 0)
        visible: root.hasImage && !root.rounded
        asynchronous: true
        cache: true
        fillMode: Image.PreserveAspectCrop
        clip: true
        smooth: true
    }

    Shape {
        anchors.fill: parent
        visible: root.hasImage && root.rounded
        preferredRendererType: Shape.CurveRenderer

        ShapePath {
            // Without a transform, a device pixel shows one pixel of the image, starting at its corner.
            readonly property real scaling: image.implicitWidth > 0
                ? image.paintedWidth / image.implicitWidth * root.sizeRatio : 1
            strokeWidth: -1
            fillItem: image
            fillTransform: PlanarTransform.fromAffineMatrix(scaling, 0, 0, scaling,
                (image.width - image.paintedWidth) / 2, (image.height - image.paintedHeight) / 2)

            PathRectangle {
                width: root.width
                height: root.height
                radius: root.radius
                topLeftRadius: root.topLeftRadius
                topRightRadius: root.topRightRadius
                bottomLeftRadius: root.bottomLeftRadius
                bottomRightRadius: root.bottomRightRadius
            }
        }
    }
}
