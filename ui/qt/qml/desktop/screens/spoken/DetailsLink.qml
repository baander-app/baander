import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A line of the details that leads to other pages: what it says of the names, such as "By", and the names as links. */
Flow {
    id: root
    property string label: ""
    property var names: []
    readonly property alias links: links

    signal chosen(string name)

    width: parent ? parent.width : 0
    visible: root.names.length > 0
    spacing: 6

    DesktopText {
        height: DesktopTheme.scaled(24)
        text: root.label
        typeRole: DesktopTheme.text.bodySm
    }

    Repeater {
        id: links
        model: root.names
        delegate: DesktopTextLink {
            required property string modelData
            width: Math.min(implicitWidth, root.width)
            height: DesktopTheme.scaled(24)
            text: modelData
            onClicked: root.chosen(modelData)
        }
    }
}
