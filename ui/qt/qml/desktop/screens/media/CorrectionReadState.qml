import QtQuick
import Baander.Desktop.Components

/** Says in the form of a correction that what it needs is on its way or did not come, with a button to ask again. */
Column {
    id: root
    /** The `ClientRead` that the form waits for. */
    required property var read
    property string loadingText: ""

    visible: root.read.loading || root.read.errorMessage.length > 0
    spacing: 8

    DesktopErrorText {
        width: parent.width
        failed: root.read.errorMessage.length > 0
        text: root.read.loading ? root.loadingText : root.read.errorMessage
    }

    DesktopButton {
        visible: root.read.errorMessage.length > 0
        text: "Retry"
        size: "sm"
        variant: "ghost"
        onClicked: root.read.retry()
    }
}
