import QtQuick
import Baander.Desktop.Components

/** Buttons for a range that ends now. */
Flow {
    id: root
    /** Rows of `{label, hours}`. */
    property var presets: []
    /** The hours of the range that is shown; 0 for one that was typed. */
    property int hours: 0

    signal picked(int hours)

    spacing: 4

    ArrowGroup {}

    Repeater {
        model: root.presets
        delegate: DesktopButton {
            objectName: "rangePreset-" + modelData.hours
            text: modelData.label
            size: "sm"
            variant: "ghost"
            twoState: true
            checked: root.hours === modelData.hours
            onClicked: root.picked(modelData.hours)
        }
    }
}
