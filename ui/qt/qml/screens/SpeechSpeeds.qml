import QtQuick
import Baander.Theme
import Baander.Components

/** The speeds of a book or an episode: a step slower or faster, and the ones that are chosen most. */
Column {
    id: root
    property real rate: 1
    property real slowest: 0.5
    property real fastest: 3
    /** How a speed is written. */
    property var textOf: rate => String(rate)
    /** The client core rounds a speed to a twentieth. */
    readonly property real step: 0.05

    signal chosen(real rate)

    function controls() {
        return [slower, faster, ...Array.from({ length: most.count }, (_, index) => most.itemAt(index))];
    }

    function focusInitial() {
        const index = most.model.indexOf(root.rate);
        (index < 0 ? faster : most.itemAt(index)).forceActiveFocus();
    }

    spacing: Theme.space.sm

    Row {
        spacing: Theme.space.sm

        FocusButton {
            id: slower
            objectName: "speedSlower"
            width: Theme.row.listHeight
            text: "Slower"
            icon: "minimize"
            iconOnly: true
            repeats: true
            onActivated: if (root.rate > root.slowest) root.chosen(Math.max(root.slowest, root.rate - root.step))
        }

        TypeText {
            width: 160
            height: slower.height
            text: root.textOf(root.rate)
            typeRole: Theme.text.subtitle
            horizontalAlignment: Text.AlignHCenter
        }

        FocusButton {
            id: faster
            objectName: "speedFaster"
            width: Theme.row.listHeight
            text: "Faster"
            icon: "plus"
            iconOnly: true
            repeats: true
            onActivated: if (root.rate < root.fastest) root.chosen(Math.min(root.fastest, root.rate + root.step))
        }
    }

    Flow {
        width: root.width
        spacing: 12

        Repeater {
            id: most
            model: [1, 1.25, 1.5, 1.75, 2]

            FocusButton {
                required property real modelData
                readonly property bool isChosen: Math.abs(modelData - root.rate) < 0.001
                objectName: "speed-" + modelData
                horizontalPadding: 16
                width: 120
                text: root.textOf(modelData)
                variant: isChosen ? "primary" : "secondary"
                Accessible.role: Accessible.RadioButton
                Accessible.checkable: true
                Accessible.checked: isChosen
                onActivated: root.chosen(modelData)
            }
        }
    }
}
