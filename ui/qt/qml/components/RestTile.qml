import QtQuick
import Baander.Theme

/** Ends a row of tiles of which a part could not be read: why, and the way to ask for it again. */
Focusable {
    id: root
    /** The shape of the tiles before it, see TileSize. */
    property string kind: "poster"
    property string text: ""

    readonly property alias label: label

    TileSize { id: tileSize; kind: root.kind }

    radius: Theme.radius.lg
    width: tileSize.width
    height: tileSize.station ? tileSize.height : tileSize.pictureHeight
    focusRing.offset: tileSize.ringOffset

    Accessible.role: Accessible.Button
    Accessible.name: "Try again"
    Accessible.description: root.text
    Accessible.onPressAction: root.activated()

    Rectangle {
        anchors.fill: parent
        color: Theme.color.card
        radius: root.radius
    }

    Column {
        anchors.verticalCenter: parent.verticalCenter
        x: Theme.space.md
        width: parent.width - 2 * x

        TypeText {
            id: label
            readonly property int room: Math.floor((root.height - action.height - 2 * Theme.space.xs) / label.lineHeight)
            width: parent.width
            text: root.text
            typeRole: Theme.text.bodySm
            color: Theme.color.mutedForeground
            wrapMode: Text.Wrap
            maximumLineCount: Math.max(1, label.room)
        }

        TypeText {
            id: action
            width: parent.width
            text: "Try again"
            fontWeight: Theme.font.weightSemiBold
            color: Theme.color.cardForeground
        }
    }
}
