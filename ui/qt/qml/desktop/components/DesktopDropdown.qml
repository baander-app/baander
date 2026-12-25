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
    /** The least width of the menu, which can be wider than the button. */
    property int menuWidth: 200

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
        accessibleName: root.label
        model: root.model
        width: Math.max(root.width, root.menuWidth)
        onTriggered: function(id) { root.triggered(id) }
    }
}
