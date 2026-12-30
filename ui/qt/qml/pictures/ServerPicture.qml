import QtQuick
import QtQuick.Shapes
import QtQuick.Window

/**
 * A cover, poster, still or photo that covers its item, decoded as large as it is shown and cut to the item's corners.
 * One that is shown `whole` leaves room beside it instead, and is cut only when it has the shape of the item.
 * It draws nothing before the picture has loaded and when it fails; the item that holds it draws what stands in for it.
 * The desktop's components and those of the TV mode both contain this file.
 */
Item {
    id: root
    property string source: ""
    property bool whole: false
    /** Which part of a picture shows that is too high for the item: how much of what is cut goes off its top. */
    property real cropY: 0.5
    /** How much larger than laid out the item is drawn, where something around it has a scale. */
    property real drawnScale: 1
    property real radius: 0
    property real topLeftRadius: root.radius
    property real topRightRadius: root.radius
    property real bottomLeftRadius: root.radius
    property real bottomRightRadius: root.radius

    readonly property alias image: picture
    readonly property bool ready: root.resolvedSource.length > 0 && picture.status === Image.Ready
    readonly property bool failed: picture.status === Image.Error
    readonly property real pixelRatio: Window.window ? Window.window.devicePixelRatio : Screen.devicePixelRatio
    /** The server gives pictures only for the credentials of the account in view. */
    readonly property string resolvedSource: typeof desktopClient !== "undefined" && desktopClient !== null
        && typeof desktopClient.imageSource === "function"
        ? String(desktopClient.imageSource(root.source)) : root.source
    /** Qt multiplies the size it asks of an image provider by the pixel ratio itself, and measures that image in the window's pixels. */
    readonly property real sizeRatio: root.resolvedSource.startsWith("image:") ? 1 : root.pixelRatio
    readonly property size decodedSize: Qt.size(
        Math.max(1, Math.round(width * root.sizeRatio * root.drawnScale)),
        Math.max(1, Math.round(height * root.sizeRatio * root.drawnScale)))
    readonly property bool hasRoundCorner: Math.max(root.topLeftRadius, root.topRightRadius, root.bottomLeftRadius, root.bottomRightRadius) > 0
    /** No room is left beside the picture, but for a line of less than a pixel. */
    readonly property bool covers: !root.whole || root.ready && root.width - picture.paintedWidth < 1 && root.height - picture.paintedHeight < 1
    /** `clip` cuts to a rectangle, so a shape filled with the image rounds the corners. The software renderer cannot fill one. */
    readonly property bool rounded: root.hasRoundCorner && root.covers && GraphicsInfo.api !== GraphicsInfo.Software

    Image {
        id: picture
        objectName: "artworkImage"
        anchors.fill: parent
        source: root.resolvedSource
        sourceSize: root.width > 0 && root.height > 0 ? root.decodedSize : Qt.size(0, 0)
        visible: root.ready && !root.rounded
        asynchronous: true
        cache: true
        fillMode: root.whole ? Image.PreserveAspectFit : Image.PreserveAspectCrop
        verticalAlignment: !root.whole && root.cropY < 0.5 ? Image.AlignTop : Image.AlignVCenter
        clip: true
        smooth: true
    }

    Shape {
        anchors.fill: parent
        visible: root.ready && root.rounded
        preferredRendererType: Shape.CurveRenderer

        ShapePath {
            // Without a transform, a device pixel shows one pixel of the image, starting at its corner.
            readonly property real scaling: picture.implicitWidth > 0
                ? picture.paintedWidth / picture.implicitWidth * root.sizeRatio : 1
            strokeWidth: -1
            fillItem: picture
            fillTransform: PlanarTransform.fromAffineMatrix(scaling, 0, 0, scaling,
                (picture.width - picture.paintedWidth) / 2, (picture.height - picture.paintedHeight) * (root.whole ? 0.5 : root.cropY))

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
