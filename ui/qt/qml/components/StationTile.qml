import QtQuick
import Baander.Theme

/** A radio station on a card: the initial of its name, and beside that the name with its country and genres. */
Focusable {
    id: root
    /** An object with `title` and `subtitle`. */
    property var item: ({})
    property string title: root.item.title || ""
    property string subtitle: root.item.subtitle || ""
    property bool playing: false

    readonly property alias titleText: titleLabel

    radius: Theme.radius.lg
    implicitWidth: tileSize.width
    implicitHeight: tileSize.height
    width: implicitWidth
    height: implicitHeight

    TileSize { id: tileSize; kind: "station" }

    Accessible.role: Accessible.Button
    Accessible.name: [root.title, root.subtitle].filter(line => line.length > 0).join(", ")
    Accessible.description: root.playing ? "Playing" : ""
    Accessible.onPressAction: root.activated()

    Rectangle {
        anchors.fill: parent
        color: Theme.color.card
        radius: root.radius
    }

    ArtworkImage {
        id: mark
        x: Theme.space.md
        anchors.verticalCenter: parent.verticalCenter
        width: tileSize.pictureWidth
        height: tileSize.pictureHeight
        radius: Theme.radius.md
        standIn: NameLetters.initialOf(root.title)
    }

    Column {
        anchors.left: mark.right
        anchors.leftMargin: 24
        anchors.right: parent.right
        anchors.rightMargin: Theme.space.md
        anchors.verticalCenter: parent.verticalCenter

        TypeText {
            id: titleLabel
            width: parent.width
            text: root.title
            typeRole: Theme.text.body
            color: root.playing ? Theme.color.accentText : Theme.color.cardForeground
        }

        TypeText {
            width: parent.width
            visible: text.length > 0
            text: root.subtitle
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
        }
    }
}
