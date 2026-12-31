import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Words in a button that lies on the pages, above the lower bar of a reader. */
Rectangle {
    id: root
    property alias button: label
    property string text: ""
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
        text: root.text
        size: "lg"
        variant: "ghost"
        onClicked: root.clicked()
    }
}
