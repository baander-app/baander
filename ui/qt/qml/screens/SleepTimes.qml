import QtQuick
import Baander.Theme
import Baander.Components

/** When a book or an episode stops by itself. */
Flow {
    id: root
    property var minutes: []
    property bool hasChapters: false
    /** Minutes, 0 for none, and -1 for the end of the chapter. */
    property int chosen: 0

    signal selected(int minutes)

    function controls() {
        return Array.from({ length: times.count }, (_, index) => times.itemAt(index));
    }

    function focusInitial() {
        (root.controls().find(time => time.modelData === root.chosen) || times.itemAt(0)).forceActiveFocus();
    }

    spacing: Theme.space.sm

    Repeater {
        id: times
        model: [0, ...root.minutes, ...(root.hasChapters ? [-1] : [])]

        FocusButton {
            required property int modelData
            objectName: "sleep-" + modelData
            text: modelData === 0 ? "Off" : modelData < 0 ? "End of chapter" : modelData + " minutes"
            variant: modelData === root.chosen ? "primary" : "secondary"
            Accessible.role: Accessible.RadioButton
            Accessible.checkable: true
            Accessible.checked: modelData === root.chosen
            onActivated: root.selected(modelData)
        }
    }
}
