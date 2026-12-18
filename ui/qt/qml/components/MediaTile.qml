import QtQuick
import Baander.Theme

Focusable {
    id: root
    property string title: ""
    property string subtitle: ""
    property string kind: "poster"
    property color artworkColor: Theme.color.muted

    readonly property int tileWidth: kind === "wide" ? Theme.tile.wideWidth
        : kind === "square" ? Theme.tile.squareWidth : Theme.tile.posterWidth
    readonly property int tileHeight: kind === "wide" ? Theme.tile.wideHeight
        : kind === "square" ? Theme.tile.squareHeight : Theme.tile.posterHeight

    radius: Theme.radius.lg
    implicitWidth: tileWidth
    implicitHeight: tileHeight
    width: implicitWidth
    height: implicitHeight

    Rectangle {
        anchors.fill: parent
        color: root.artworkColor
        radius: Theme.radius.lg
    }

    Rectangle {
        id: caption
        anchors.left: parent.left
        anchors.right: parent.right
        anchors.bottom: parent.bottom
        height: Math.min(root.height, Theme.space.xl2)
        color: Theme.color.card
        radius: Theme.radius.lg

        Column {
            anchors.fill: parent
            anchors.leftMargin: Theme.space.sm
            anchors.rightMargin: Theme.space.sm
            anchors.topMargin: Theme.space.xs
            anchors.bottomMargin: Theme.space.xs
            spacing: 0

            TypeText {
                width: parent.width
                text: root.title
                typeRole: Theme.text.bodySm
                color: Theme.color.foreground
                elide: Text.ElideRight
            }

            TypeText {
                width: parent.width
                visible: text.length > 0
                text: root.subtitle
                typeRole: Theme.text.caption
                color: Theme.color.mutedForeground
                elide: Text.ElideRight
            }
        }
    }
}
