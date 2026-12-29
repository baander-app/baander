import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Tells of an issue whose last page was shown, or that the member has marked. */
Row {
    id: root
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
        text: "Read"
        Accessible.ignored: root.silent
        typeRole: DesktopTheme.text.caption
        color: DesktopTheme.color.mutedForeground
    }
}
