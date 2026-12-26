import QtQuick
import QtQuick.Controls.Basic
import Baander.DesktopTheme
import Baander.Desktop.Components

/** A button that opens a list to choose any number of values from. The list stays open while values are chosen. */
DesktopButton {
    id: root
    property var values: []
    property var chosen: []
    /** The entry that stands for no choice, such as "All channels". */
    property string allText: ""

    signal picked(var chosen)

    text: root.chosen.length > 0 ? root.chosen.length + " selected" : root.allText
    iconName: "chevron-down"
    variant: "outline"
    Accessible.expandable: true
    Accessible.expanded: popup.opened
    onClicked: popup.opened ? popup.close() : popup.open()

    function pick(value, on) {
        root.picked(root.values.filter(name => name === value ? on : root.chosen.indexOf(name) >= 0))
    }

    DesktopPopup {
        id: popup
        accessibleName: root.allText
        y: root.height + 4
        width: Math.max(root.width, 220)
        height: Math.min(320, entries.implicitHeight + 2 * padding)
        padding: 8
        focus: true
        closePolicy: Popup.CloseOnEscape | Popup.CloseOnPressOutsideParent
        onClosed: root.forceActiveFocus()
        background: Rectangle {
            color: DesktopTheme.color.popover
            border.color: DesktopTheme.color.border
            border.width: 1
            radius: DesktopTheme.radius.xl
        }
        contentItem: DesktopScrollArea {
            Column {
                id: entries
                width: parent.width
                spacing: 4
                ArrowGroup {}
                Entry {
                    objectName: "checkMenuAll"
                    text: root.allText
                    on: root.chosen.length === 0
                    onToggled: root.picked([])
                }
                Repeater {
                    model: root.values
                    delegate: Entry {
                        objectName: "checkMenu-" + modelData
                        text: modelData
                        on: root.chosen.indexOf(modelData) >= 0
                        onToggled: checked => root.pick(modelData, checked)
                    }
                }
            }
        }
    }

    component Entry: DesktopCheckBox {
        id: entry
        property bool on: false
        width: parent ? parent.width : 0
        checked: entry.on
        // A toggle assigns `checked`, so it follows the choice again from here on.
        onToggled: entry.checked = Qt.binding(() => entry.on)
    }
}
