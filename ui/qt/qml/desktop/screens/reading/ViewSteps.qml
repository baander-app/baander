import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** Buttons in even columns below a heading that change one thing by steps. */
Column {
    id: root
    property string heading: ""
    /** Each with `label` and whether it is `possible`. */
    property var steps: []
    readonly property alias buttons: buttons

    signal pressed(int index)

    spacing: 8
    Accessible.role: Accessible.Grouping
    Accessible.name: root.heading

    DesktopText {
        text: root.heading
        typeRole: DesktopTheme.text.caption
        fontWeight: 500
        color: DesktopTheme.color.mutedForeground
        Accessible.ignored: true
    }

    EvenColumns {
        width: parent.width
        rowSpacing: root.spacing

        Repeater {
            id: buttons
            model: root.steps.length
            delegate: DesktopButton {
                required property int index
                readonly property var step: root.steps[index] || ({ label: "", possible: false })
                text: step.label
                enabled: step.possible === true
                Accessible.description: root.heading
                onClicked: root.pressed(index)
            }
        }
    }
}
