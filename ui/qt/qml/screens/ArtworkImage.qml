import QtQuick
import Baander.Theme

Item {
    id: root
    property string source: ""
    property int radius: Theme.radius.lg
    readonly property bool hasSource: source.length > 0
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
        source: root.source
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
