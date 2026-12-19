import QtQuick
import Baander.DesktopTheme

/** A button that opens a DesktopMenu below itself. */
Item {
    id: root
    property string label: ""
    property string iconName: ""
    property var model: []
    property string variant: "secondary"
    property string size: "md"

    readonly property alias button: trigger
    readonly property alias menu: menu

    signal triggered(string id)

    implicitWidth: trigger.implicitWidth
    implicitHeight: trigger.implicitHeight

    DesktopButton {
        id: trigger
        objectName: "dropdownButton"
        text: root.label
        iconName: root.iconName
        variant: root.variant
        size: root.size
        onClicked: {
            if (menu.opened) menu.close()
            else menu.showAt(0, trigger.height + 4)
        }
    }

    DesktopMenu {
        id: menu
        model: root.model
        width: Math.max(root.width, 200)
        onTriggered: function(id) { root.triggered(id) }
    }
}
