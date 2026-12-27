import QtQuick
import QtQuick.Window
import Baander.Theme

Item {
    id: root
    property string source: ""
    property int radius: Theme.radius.lg
    readonly property bool hasSource: source.length > 0
    readonly property real pixelRatio: Window.window ? Window.window.devicePixelRatio : Screen.devicePixelRatio
    /** The server gives pictures only for the credentials of the member. */
    readonly property string memberSource: typeof desktopClient !== "undefined" && desktopClient !== null
        && typeof desktopClient.imageSource === "function"
        ? String(desktopClient.imageSource(root.source)) : root.source
    /** Qt multiplies the size it asks of an image provider by the pixel ratio itself, and measures that image in the window's pixels. */
    readonly property real sizeRatio: root.memberSource.startsWith("image:") ? 1 : root.pixelRatio
    property alias image: artwork

    Rectangle {
        anchors.fill: parent
        radius: root.radius
        color: Theme.color.muted
    }

    Image {
        id: artwork
        objectName: "artworkImage"
        anchors.fill: parent
        source: root.memberSource
        sourceSize: root.width > 0 && root.height > 0
            ? Qt.size(Math.round(root.width * root.sizeRatio), Math.round(root.height * root.sizeRatio)) : Qt.size(0, 0)
        fillMode: Image.PreserveAspectCrop
        asynchronous: true
        smooth: true
        cache: false
        visible: status === Image.Ready
    }

    Rectangle {
        anchors.fill: parent
        visible: !root.hasSource || artwork.status === Image.Error
        radius: root.radius
        color: Theme.color.secondary
    }
}
