import QtQuick
import Baander.DesktopTheme

/** A Text item styled with one of DesktopTheme.text's roles. */
Text {
    id: root
    property QtObject typeRole: DesktopTheme.text.body

    color: DesktopTheme.color.foreground
    font.family: DesktopTheme.font.ui
    font.pixelSize: root.typeRole.size
    font.weight: root.typeRole.weight
    font.letterSpacing: root.typeRole.letterSpacing
    font.capitalization: root.typeRole.capitalization
    lineHeight: root.typeRole.lineHeight
    lineHeightMode: Text.ProportionalHeight
    verticalAlignment: Text.AlignVCenter
    elide: Text.ElideRight
    wrapMode: Text.NoWrap
}
