import QtQuick
import Baander.Desktop.Components

/** Link that starts a line of a text column: a button without padding or fill, underlined under the pointer. */
DesktopButton {
    id: root
    variant: "link"
    size: "sm"
    alignment: Text.AlignLeft
    horizontalPaddingOverride: 0
    implicitWidth: root.contentWidth

    Binding { target: root.background; property: "visible"; value: false }
    Binding { target: root.label; property: "font.underline"; value: root.hovered }
}
