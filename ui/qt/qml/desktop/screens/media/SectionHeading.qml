import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The heading of a part of a page, with a link to all that the part has some of. */
RowLayout {
    id: root
    property string title: ""
    /** Empty for a part that shows everything. */
    property string linkText: ""
    property alias linkName: link.objectName
    readonly property alias link: link

    signal linked()

    width: parent ? parent.width : 0
    spacing: 8

    DesktopText {
        Layout.fillWidth: true
        text: root.title
        heading: true
        typeRole: DesktopTheme.text.subtitle
    }

    DesktopButton {
        id: link
        visible: root.linkText.length > 0
        text: root.linkText
        variant: "link"
        size: "sm"
        onClicked: root.linked()
    }
}
