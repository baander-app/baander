import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** What a `DesktopLiveRead` shows besides its value: that it loads, or why it failed with a retry. */
Column {
    id: root
    property var read: null
    /** What is read, such as "monitor status". */
    property string subject: ""

    visible: root.read.loading || root.read.errorMessage.length > 0
    spacing: 8

    Row {
        visible: root.read.loading
        spacing: 8
        DesktopSpinner { width: 16; height: 16 }
        DesktopText {
            text: "Loading " + root.subject + "..."
            typeRole: DesktopTheme.text.bodySm
            color: DesktopTheme.color.mutedForeground
        }
    }

    OpsNotice {
        width: parent.width
        text: root.read.errorMessage.length > 0 ? "Failed to load " + root.subject + ": " + root.read.errorMessage : ""
        kind: "error"
        actionText: "Retry"
        onActionActivated: root.read.load()
    }
}
