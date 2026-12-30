import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Goes through the pages of a list. It is not there while the list has only one. */
Row {
    id: root
    /** The `ClientRead` of the list. */
    required property var read
    /** Says what the pages are of. */
    property string label: ""

    readonly property alias previousButton: previousButton
    readonly property alias nextButton: nextButton

    signal pageRequested(int page)

    visible: root.read.pages > 1 && !root.read.loading
    spacing: 8
    Accessible.role: Accessible.Grouping
    Accessible.name: root.label

    DesktopButton {
        id: previousButton
        text: "Previous"
        size: "sm"
        variant: "outline"
        enabled: root.read.page > 1
        onClicked: root.pageRequested(root.read.page - 1)
    }

    DesktopText {
        anchors.verticalCenter: parent.verticalCenter
        text: root.read.page + " / " + root.read.pages
        typeRole: DesktopTheme.text.monoSm
        color: DesktopTheme.color.mutedForeground
    }

    DesktopButton {
        id: nextButton
        text: "Next"
        size: "sm"
        variant: "outline"
        enabled: root.read.page < root.read.pages
        onClicked: root.pageRequested(root.read.page + 1)
    }
}
