import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Why pages are missing, in their place, with a button that asks for them again where that makes sense. */
Rectangle {
    id: root
    /** One page or a whole sheet, as the state of the reader has it. */
    property var place: ({})
    /** Whether it is in sight, and not ready beside the shown pages. */
    property bool shown: false

    readonly property string text: String(root.place.problemText || "")
    readonly property alias retryButton: retryButton

    signal retryRequested()

    visible: root.text.length > 0
    color: DesktopTheme.color.card

    Column {
        anchors.centerIn: parent
        width: Math.max(0, Math.min(320, parent.width - 32))
        spacing: 16

        DesktopErrorText {
            width: parent.width
            text: root.text
            failed: root.shown
            typeRole: DesktopTheme.text.body
            horizontalAlignment: Text.AlignHCenter
        }

        DesktopButton {
            id: retryButton
            objectName: "readerRetryPage"
            anchors.horizontalCenter: parent.horizontalCenter
            visible: root.place.mayRetry === true
            text: "Retry"
            Accessible.name: String(root.place.retryLabel || "")
            Accessible.ignored: !root.shown || !retryButton.visible
            variant: "ghost"
            onClicked: root.retryRequested()
        }
    }
}
