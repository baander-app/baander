import QtQuick
import Baander.DesktopTheme
import Baander.Desktop.Components

/** The size of the text on this computer. The font scale of the desktop already enlarges the whole window. */
Rectangle {
    id: root

    property var settings: null
    property bool saveFailed: false
    readonly property string savedSize: root.settings ? String(root.settings.textSize) : "100"

    implicitHeight: column.implicitHeight + 32
    height: implicitHeight
    radius: DesktopTheme.radius.lg
    color: DesktopTheme.color.card
    border.width: 1
    border.color: DesktopTheme.color.border

    Column {
        id: column
        x: 16
        y: 16
        width: parent.width - 32
        spacing: 10

        DesktopText {
            id: title
            width: parent.width
            text: "Text Size"
            typeRole: DesktopTheme.text.body
            fontWeight: DesktopTheme.font.weightMedium
            color: DesktopTheme.color.cardForeground
        }

        DesktopText {
            objectName: "settingsTextSizeNote"
            width: parent.width
            text: root.saveFailed ? "Unable to save the text size. Try again."
                : "Choose how large text is on this computer"
            typeRole: DesktopTheme.text.caption
            color: root.saveFailed ? DesktopTheme.color.destructive : DesktopTheme.color.mutedForeground
            fit: "wrap"
        }

        DesktopComboBox {
            id: sizes
            objectName: "settingsTextSize"
            accessibleName: title.text
            width: Math.min(280, parent.width)
            options: [
                { label: "Default", value: 100 },
                { label: "Large", value: 115 },
                { label: "Larger", value: 130 }
            ]
            value: root.savedSize
            onOptionSelected: value => {
                root.saveFailed = !root.settings.setTextSize(Number(value))
                sizes.value = Qt.binding(() => root.savedSize)
            }
        }
    }
}
