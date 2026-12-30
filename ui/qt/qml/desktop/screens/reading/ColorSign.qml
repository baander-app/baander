import QtQuick

/** The colour of a highlight as a round sign: its fill as it is without a page below, in its line. */
Rectangle {
    id: root
    /** The `fill` and the `line` of the colour, or null. */
    property var ink: null

    height: width
    radius: width / 2
    color: root.ink ? Qt.alpha(root.ink.fill, 1) : "transparent"
    border.width: 1
    border.color: root.ink ? root.ink.line : "transparent"
}
