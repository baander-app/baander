import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Words in a button that lies on the pages, above the lower bar of a reader, or stands in that bar. */
Rectangle {
    id: root
    readonly property alias button: label
    readonly property alias startText: start
    readonly property alias endingText: ending
    property string text: ""
    /** What follows the text and is never cut, such as a share of a book. */
    property string ending: ""
    /** It stands in a bar, and not on the pages. */
    property bool inBar: false
    /** The widest that it gets. */
    property real room: 0

    signal clicked()
    /** It has gone while it had the keys. */
    signal vanished()

    onVisibleChanged: if (!visible && label.activeFocus) root.vanished()

    width: Math.min(label.implicitWidth, root.room)
    height: label.height
    radius: DesktopTheme.radius.md
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.border

    DesktopButton {
        id: label
        width: parent.width
        text: root.text + root.ending
        size: "lg"
        variant: "ghost"
        onPaper: !root.inBar
        // It would cut the ending.
        foregroundOverride: root.ending.length > 0 ? "transparent" : null
        onClicked: root.clicked()

        Item {
            anchors.centerIn: parent
            width: ending.x + ending.width
            height: ending.height
            visible: root.ending.length > 0

            DesktopText {
                id: start
                width: Math.min(implicitWidth, Math.max(0, label.width - 2 * label.horizontalPadding - ending.implicitWidth))
                text: root.text
                typeRole: label.typeRole
                fontWeight: label.labelWeight
                Accessible.ignored: true
            }

            DesktopText {
                id: ending
                x: start.lineEnd
                text: root.ending
                typeRole: label.typeRole
                fontWeight: label.labelWeight
                Accessible.ignored: true
            }
        }
    }
}
