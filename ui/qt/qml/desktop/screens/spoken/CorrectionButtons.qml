import QtQuick
import Baander.Desktop.Components

/** The corrections that the details of an item offer an administrator, each as a button. */
Flow {
    id: root
    /** `{ id, label }` of each. */
    property var choices: []
    readonly property alias buttons: buttons

    signal chosen(string id)

    width: parent ? parent.width : 0
    spacing: 8

    Repeater {
        id: buttons
        model: root.choices
        delegate: DesktopButton {
            required property var modelData
            objectName: "correction-" + modelData.id
            text: modelData.label
            size: "sm"
            variant: "outline"
            onClicked: root.chosen(modelData.id)
        }
    }
}
