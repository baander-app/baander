import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Tells of an issue or a book that the member has come to the end of, or has marked so. */
Row {
    id: root
    property alias text: label.text
    /** Whether something around it tells a screen reader the same. */
    property bool silent: false

    spacing: 4

    DesktopIcon {
        anchors.verticalCenter: parent.verticalCenter
        name: "check"
        size: 14
        tone: "muted"
    }

    DesktopText {
        id: label
        Accessible.ignored: root.silent
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
    }
}
