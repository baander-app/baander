import QtQuick
import Baander.DesktopTheme

/** Accent on the left edge of the card or row whose item the context panel shows. */
Item {
    id: root
    /** Corner radius of the card or row. */
    property real radius: 0

    objectName: "selectionMark"
    anchors.left: parent.left
    width: 3
    height: parent.height
    clip: true

    // The clipped edge of a rectangle as wide as the card follows the card's rounded corners.
    Rectangle {
        width: root.parent.width
        height: root.height
        radius: root.radius
        color: DesktopTheme.color.primary
    }
}
