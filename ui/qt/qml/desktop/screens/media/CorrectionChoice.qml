import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** One of several items of a `group`, of which a correction takes one. */
DesktopListRow {
    id: root
    property string group: ""

    implicitHeight: DesktopTheme.scaled(root.subtitle.length > 0 ? 48 : 32)
    iconName: root.selected ? "check" : ""
    Accessible.role: Accessible.RadioButton
    Accessible.description: root.group
    Accessible.checkable: true
    Accessible.checked: root.selected
}
