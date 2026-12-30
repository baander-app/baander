import QtQuick
import QtQuick.Layouts
import Baander.DesktopTheme

/**
 * How fast a book plays: a slider with a button for each single step, and the speeds that are chosen most. Bind `value`;
 * `chosen(real)` has the new one.
 */
Column {
    id: root
    property real value: 1
    property real slowest: 0.5
    property real fastest: 3
    property string accessibleName: "Speed"

    readonly property real step: 0.05
    readonly property var favourites: [1, 1.25, 1.5, 1.75, 2]
    readonly property real shown: slider.pressed ? root.rounded(slider.control.value) : root.value
    readonly property alias slider: slider

    signal chosen(real rate)

    spacing: 12

    function rounded(rate) { return Math.round(rate * 20) / 20 }
    function format(rate) { return Number(rate.toFixed(2)) + "×" }
    function choose(rate) {
        const next = Math.max(root.slowest, Math.min(root.fastest, root.rounded(rate)))
        if (next !== root.value) root.chosen(next)
    }

    RowLayout {
        width: parent.width
        spacing: 8

        DesktopIconButton {
            objectName: "speedSlower"
            iconName: "minimize"
            tooltip: "Slower"
            variant: "ghost"
            size: "icon"
            enabled: root.enabled && root.value > root.slowest
            onClicked: root.choose(root.value - root.step)
        }

        DesktopSlider {
            id: slider
            objectName: "speedSlider"
            Layout.fillWidth: true
            accessibleName: root.accessibleName
            valueText: root.format(root.shown)
            from: root.slowest
            to: root.fastest
            stepSize: root.step
            value: root.value
            onCommitted: rate => { if (!slider.canceled) root.choose(rate) }
        }

        DesktopIconButton {
            objectName: "speedFaster"
            iconName: "plus"
            tooltip: "Faster"
            variant: "ghost"
            size: "icon"
            enabled: root.enabled && root.value < root.fastest
            onClicked: root.choose(root.value + root.step)
        }

        DesktopText {
            objectName: "speedValue"
            Layout.preferredWidth: DesktopTheme.scaled(48)
            text: root.format(root.shown)
            typeRole: DesktopTheme.text.timecode
            color: DesktopTheme.color.foreground
            horizontalAlignment: Text.AlignRight
        }
    }

    RowLayout {
        width: parent.width
        spacing: 4

        Repeater {
            model: root.favourites

            DesktopButton {
                required property real modelData
                objectName: "speed-" + modelData
                Layout.fillWidth: true
                Layout.preferredWidth: 1
                text: root.format(modelData)
                typeRoleOverride: DesktopTheme.text.monoSm
                horizontalPaddingOverride: 2
                size: "sm"
                twoState: true
                checked: modelData === root.value
                onClicked: root.choose(modelData)
            }
        }
    }
}
