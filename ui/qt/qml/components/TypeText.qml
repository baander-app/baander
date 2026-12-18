import QtQuick
import Baander.Theme

Text {
    id: root
    property QtObject typeRole: Theme.text.body

    color: Theme.color.foreground
    font.family: Theme.font.ui
    font.pixelSize: root.typeRole.size
    font.weight: root.typeRole.weight
    font.letterSpacing: root.typeRole.letterSpacing
    font.capitalization: root.typeRole.capitalization
    lineHeight: root.typeRole.lineHeight
    lineHeightMode: Text.ProportionalHeight
    wrapMode: Text.NoWrap
    elide: Text.ElideRight
    verticalAlignment: Text.AlignVCenter
}
