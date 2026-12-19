import QtQuick
import Baander.DesktopTheme

/** Compact status/count badge; variants: default, primary, success, warning, danger, info, outline. */
Rectangle {
    id: root
    property string text: ""
    property string variant: "default"

    readonly property color backgroundColor: {
        switch (variant) {
        case "primary": return DesktopTheme.color.primary
        case "success": return DesktopTheme.color.success
        case "warning": return DesktopTheme.color.warning
        case "danger": return DesktopTheme.color.destructive
        case "info": return DesktopTheme.color.info
        case "outline": return "transparent"
        default: return DesktopTheme.color.secondary
        }
    }
    readonly property color foregroundColor: {
        switch (variant) {
        case "primary": return DesktopTheme.color.primaryForeground
        case "success": return DesktopTheme.color.successForeground
        case "warning": return DesktopTheme.color.warningForeground
        case "danger": return DesktopTheme.color.destructiveForeground
        case "info": return DesktopTheme.color.infoForeground
        case "outline": return DesktopTheme.color.foreground
        default: return DesktopTheme.color.secondaryForeground
        }
    }

    implicitWidth: badgeText.implicitWidth + 14
    implicitHeight: 20
    radius: 10
    color: backgroundColor
    border.width: variant === "outline" ? 1 : 0
    border.color: DesktopTheme.color.border

    DesktopText {
        id: badgeText
        anchors.centerIn: parent
        text: root.text
        color: root.foregroundColor
        font.family: DesktopTheme.font.ui
        font.pixelSize: DesktopTheme.text.caption.size
        font.weight: 500
    }
}
